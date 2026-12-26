<?php

namespace Emerge\Campaigns\Campaigns;

use Emerge\Campaigns\Contacts\Contact_Repository;
use Emerge\Campaigns\Contacts\Unsubscribe_Repository;
use Emerge\Campaigns\Segments\Segment;
use Emerge\Campaigns\Segments\Segment_Evaluator;
use Emerge\Campaigns\Segments\Segment_Repository;
use Emerge\Campaigns\Templates\Merge_Tags;
use Emerge\Campaigns\Templates\Template_Renderer;
use Emerge\Campaigns\Templates\Template_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Owns campaign state transitions: schedule / start / pause / resume /
 * cancel. Platform_Dispatcher hands the recipients to Emerge — Campaign_Manager
 * just gets things into the right state and queues the next worker run.
 *
 * Start() does the segment → sends snapshot once and never again. If a
 * segment changes after start, the campaign sticks to the snapshot it
 * captured (mirrors how Mailchimp/Sendgrid handle this — surprise audience
 * shifts mid-send are worse than a stale segment).
 */
class Campaign_Manager {

	public const HOOK_START_CAMPAIGN    = 'emerge_mail_campaigns_start_campaign';
	public const HOOK_SEND_BATCH        = 'emerge_mail_campaigns_send_batch';
	public const HOOK_RECURRENCE_SWEEP  = 'emerge_mail_campaigns_recurrence_sweep';
	public const HOOK_RECOVERY_SWEEP    = 'emerge_mail_campaigns_recovery_sweep';

	/**
	 * How long a claimed send may stay in `sending` before the recovery sweep
	 * treats its worker as dead. Comfortably longer than a batch can live
	 * (a dispatch run is short; Action Scheduler gives up at 300s).
	 */
	public const STALE_CLAIM_SECONDS = 15 * MINUTE_IN_SECONDS;

	public function __construct(
		private ?Campaign_Repository $campaigns = null,
		private ?Send_Repository $sends = null,
		private ?Segment_Repository $segments = null,
		private ?Segment_Evaluator $evaluator = null,
		private ?Unsubscribe_Repository $unsubscribes = null,
	) {
		$this->campaigns    ??= new Campaign_Repository();
		$this->sends        ??= new Send_Repository();
		$this->segments     ??= new Segment_Repository();
		$this->evaluator    ??= new Segment_Evaluator( $this->segments );
		$this->unsubscribes ??= new Unsubscribe_Repository();
	}

	/**
	 * Move a draft to scheduled (with `scheduled_at` in the future) or
	 * directly to sending (when `scheduled_at` is empty / in the past).
	 *
	 * @param string|null $scheduled_at MySQL datetime in UTC (as stored by
	 *                                   Campaign_Edit_Screen::save), or null for "send now".
	 */
	public function schedule( Campaign $campaign, ?string $scheduled_at ): bool {
		if ( $campaign->is_terminal() ) {
			return false;
		}

		$ts = null === $scheduled_at ? 0 : self::utc_mysql_to_timestamp( $scheduled_at );
		if ( null === $scheduled_at || $ts <= time() ) {
			return $this->start( $campaign->id );
		}

		$this->campaigns->update(
			$campaign->id,
			array(
				'status'       => Campaign::STATUS_SCHEDULED,
				'scheduled_at' => $scheduled_at,
			)
		);

		// Re-fetch and queue a single-shot start action at the scheduled time.
		// The recurring `find_due_scheduled` sweep is the safety net for the
		// case where this scheduled action gets dropped (cron outage, etc.).
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				$ts,
				self::HOOK_START_CAMPAIGN,
				array( $campaign->id ),
				'emerge-mail'
			);
		} else {
			wp_schedule_single_event( $ts, self::HOOK_START_CAMPAIGN, array( $campaign->id ) );
		}

		return true;
	}

	/**
	 * Parse a stored UTC MySQL datetime into a unix timestamp without falling
	 * back to PHP's default timezone (which is only reliably UTC on some hosts).
	 */
	private static function utc_mysql_to_timestamp( string $mysql ): int {
		try {
			$dt = new \DateTimeImmutable( $mysql, new \DateTimeZone( 'UTC' ) );
		} catch ( \Throwable $e ) {
			return 0;
		}
		return (int) $dt->getTimestamp();
	}

	/**
	 * Promote a campaign to `sending`: resolve the segment to a contact
	 * list, snapshot it into `ec_sends`, stamp counters, queue the first
	 * batch.
	 *
	 * Idempotent — calling `start()` a second time on a campaign that's
	 * already sending is a no-op (besides re-queueing the worker in case
	 * the previous queue entry was lost).
	 */
	public function start( int $campaign_id ): bool {
		$campaign = $this->campaigns->find( $campaign_id );
		if ( ! $campaign || $campaign->is_terminal() ) {
			return false;
		}

		if ( Campaign::STATUS_SENDING !== $campaign->status && $campaign->has_emerge_audience() ) {
			// Emerge picks the recipients from the campaign's segment when the
			// dispatcher launches it there — nothing to snapshot here.
			$this->campaigns->update(
				$campaign_id,
				array(
					'status'     => Campaign::STATUS_SENDING,
					'started_at' => current_time( 'mysql' ),
				)
			);
		} elseif ( Campaign::STATUS_SENDING !== $campaign->status ) {
			// Resolve the campaign's audience. `resolve_audience_ids` accepts
			// the Segment::ID_ALL_CONTACTS sentinel and expands it to every
			// mailable contact; for a regular segment id it loads the segment
			// and falls back to FAILED if it's been deleted.
			if ( Segment::ID_ALL_CONTACTS !== $campaign->segment_id && ! $this->segments->find( $campaign->segment_id ) ) {
				$this->campaigns->update(
					$campaign_id,
					array(
						'status'      => Campaign::STATUS_FAILED,
						'finished_at' => current_time( 'mysql' ),
					)
				);
				return false;
			}

			// Placeholder addresses (Contact::is_placeholder_address()) never
			// make the audience — e.g. one made before it was flagged.
			$contact_ids = ( new Contact_Repository() )->without_placeholder_addresses( $this->evaluator->resolve_audience_ids( $campaign->segment_id ) );

			// Filter out recipients who've already opted out of this
			// recurring series. Children spawned by the sweeper inherit
			// their parent's opt-outs here; one-offs have no target parent
			// so this is a no-op.
			$target_parent_id = $campaign->target_parent_id();
			if ( null !== $target_parent_id && ! empty( $contact_ids ) ) {
				$opted_out = $this->unsubscribes->find_unsubscribed_contact_ids( $target_parent_id );
				if ( ! empty( $opted_out ) ) {
					$contact_ids = array_values( array_diff( $contact_ids, $opted_out ) );
				}
			}

			// Use the number of rows actually snapshotted as total_count, not
			// count( $contact_ids ): snapshot() dedupes (array_unique +
			// INSERT IGNORE on the (campaign_id, contact_id) unique key), so a
			// duplicate id in the audience would otherwise inflate total_count
			// to a number sent+failed can never reach. The snapshot is the
			// source of truth for what will actually be sent.
			$total = $this->sends->snapshot( $campaign_id, $contact_ids );

			$this->campaigns->update(
				$campaign_id,
				array(
					'status'      => Campaign::STATUS_SENDING,
					'started_at'  => current_time( 'mysql' ),
					'total_count' => $total,
				)
			);
		}

		$this->queue_batch( $campaign_id );
		return true;
	}

	public function pause( int $campaign_id ): bool {
		$campaign = $this->campaigns->find( $campaign_id );
		if ( ! $campaign || Campaign::STATUS_SENDING !== $campaign->status ) {
			return false;
		}
		$this->campaigns->update( $campaign_id, array( 'status' => Campaign::STATUS_PAUSED ) );
		return true;
	}

	public function resume( int $campaign_id ): bool {
		$campaign = $this->campaigns->find( $campaign_id );
		if ( ! $campaign || Campaign::STATUS_PAUSED !== $campaign->status ) {
			return false;
		}
		$this->campaigns->update( $campaign_id, array( 'status' => Campaign::STATUS_SENDING ) );
		$this->queue_batch( $campaign_id );
		return true;
	}

	public function cancel( int $campaign_id ): bool {
		$campaign = $this->campaigns->find( $campaign_id );
		if ( ! $campaign || $campaign->is_terminal() ) {
			return false;
		}
		$this->campaigns->update(
			$campaign_id,
			array(
				'status'      => Campaign::STATUS_CANCELLED,
				'finished_at' => current_time( 'mysql' ),
			)
		);
		return true;
	}

	/**
	 * Called by Platform_Dispatcher when a batch finishes and pending > 0; this
	 * keeps Action Scheduler chained without the worker having to know
	 * about hook names. Also called from start() and resume().
	 */
	public function queue_batch( int $campaign_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				self::HOOK_SEND_BATCH,
				array( $campaign_id ),
				'emerge-mail'
			);
		} else {
			wp_schedule_single_event( time() + 1, self::HOOK_SEND_BATCH, array( $campaign_id ) );
		}
	}

	/**
	 * Called by Platform_Dispatcher once `pending_count` hits zero. Decides the
	 * terminal state based on failure ratio: if everything failed mark the
	 * campaign as failed, otherwise mark it as sent (partial failures are
	 * surfaced in the UI via failed_count).
	 */
	public function finalize( int $campaign_id ): void {
		$campaign = $this->campaigns->find( $campaign_id );
		if ( ! $campaign || Campaign::STATUS_SENDING !== $campaign->status ) {
			return;
		}

		// Reconcile the cached counters against the actual ec_sends rows (the
		// source of truth) before finishing. A per-batch increment lost to a
		// crash or Action Scheduler retry can leave sent_count/failed_count
		// short of the rows actually processed; recomputing here guarantees
		// the finished campaign's numbers tally with total_count.
		// A campaign whose audience Emerge resolved has no local send rows —
		// its counts are the ones Emerge reported at launch (Platform_Dispatcher).
		$counts = $campaign->has_emerge_audience()
			? array(
				'total'  => $campaign->total_count,
				'sent'   => $campaign->sent_count,
				'failed' => $campaign->failed_count,
			)
			: $this->sends->status_counts( $campaign_id );

		$status = ( $counts['sent'] > 0 || 0 === $counts['total'] )
			? Campaign::STATUS_SENT
			: Campaign::STATUS_FAILED;

		$update = array(
			'status'       => $status,
			'finished_at'  => current_time( 'mysql' ),
			'sent_count'   => $counts['sent'],
			'failed_count' => $counts['failed'],
			'total_count'  => $counts['total'],
		);

		// If this is a recurring parent campaign on its first send, stamp
		// the rendered-content hash + last-sent timestamp so the sweeper has
		// a baseline to compare against on the next interval check.
		// (Child campaigns spawned by the sweeper have parent_campaign_id
		// set and are excluded — only the original parent tracks recurrence
		// state.)
		if ( $campaign->is_recurring() && null === $campaign->parent_campaign_id && Campaign::STATUS_SENT === $status ) {
			$hash = self::compute_template_content_hash( $campaign->template_id );
			if ( '' !== $hash ) {
				$update['recurring_last_hash']    = $hash;
				$update['recurring_last_sent_at'] = current_time( 'mysql', true );
			}
		}

		$this->campaigns->update( $campaign_id, $update );
	}

	/**
	 * Recurring sweep: promote any scheduled campaigns whose time has come.
	 * Safety net for missed single-shot actions.
	 */
	public function promote_due_scheduled(): void {
		foreach ( $this->campaigns->find_due_scheduled() as $campaign ) {
			$this->start( $campaign->id );
		}
	}

	/**
	 * Recovery sweep, per `sending` campaign:
	 *
	 *   1. Sends claimed by a worker that died before recording the outcome
	 *      (e.g. LiteSpeed killed the request after wp_mail() handed the
	 *      email over) become failed / `delivery_unknown` and are logged.
	 *      They are never put back to `pending`: the email may already have
	 *      been delivered, and a lost email beats a duplicate.
	 *   2. If pending sends remain and no `HOOK_SEND_BATCH` action is
	 *      scheduled or running, the broken chain is re-queued.
	 *   3. If nothing is pending or in flight, the campaign is finalized
	 *      (its last batch may have died before doing so).
	 *
	 * Idempotent and safe to run on every tick. If there's a healthy batch
	 * already queued (pending or in-progress), this leaves it alone.
	 */
	public function recover_stranded(): void {
		/**
		 * Filters how old (in seconds) a claimed-but-unresolved send must be
		 * before the recovery sweep resolves it as `delivery_unknown`.
		 *
		 * @param int $seconds Default 900 (15 minutes).
		 */
		$stale_after = max( 5 * MINUTE_IN_SECONDS, (int) apply_filters( 'emerge_campaigns_stale_claim_seconds', self::STALE_CLAIM_SECONDS ) );

		foreach ( $this->campaigns->find_sending() as $campaign ) {
			$unknown = $this->sends->resolve_stale_claims( $campaign->id, $stale_after );
			if ( ! empty( $unknown ) ) {
				$this->campaigns->increment_counts( $campaign->id, 0, count( $unknown ) );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operator-facing record of sends whose outcome is unknown; they are deliberately not retried.
				error_log(
					sprintf(
						'[emerge-campaigns] Campaign %d: %d send(s) were claimed but never recorded (worker killed mid-send); marked %s and not resent. Send ids: %s',
						$campaign->id,
						count( $unknown ),
						Send_Repository::ERROR_DELIVERY_UNKNOWN,
						implode( ', ', array_column( $unknown, 'id' ) )
					)
				);
				/**
				 * Fires when sends are resolved as `delivery_unknown`.
				 *
				 * @param int                                          $campaign_id
				 * @param array<int, array{id: int, contact_id: int}>  $sends
				 */
				do_action( 'emerge_campaigns_sends_delivery_unknown', $campaign->id, $unknown );
			}

			if ( $this->sends->pending_count( $campaign->id ) > 0 ) {
				if ( ! function_exists( 'as_has_scheduled_action' ) ) {
					// Without Action Scheduler we can't reliably introspect the
					// queue; WP-Cron fallback re-runs every tick anyway.
					continue;
				}
				if ( as_has_scheduled_action( self::HOOK_SEND_BATCH, array( $campaign->id ), 'emerge-mail' ) ) {
					continue;
				}
				$this->queue_batch( $campaign->id );
				continue;
			}

			// Waiting on Emerge: nothing is pending here, but it hasn't launched
			// there yet — its batch, or the retry after a temporary error, is
			// still due. Make sure one is coming rather than finish it as sent.
			if ( ! $campaign->platform_launched && ( $campaign->has_emerge_audience() || '' !== $campaign->current_platform_id() ) ) {
				if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK_SEND_BATCH, array( $campaign->id ), 'emerge-mail' ) ) {
					$this->queue_batch( $campaign->id );
				}
				continue;
			}

			if ( 0 === $this->sends->in_flight_count( $campaign->id ) ) {
				$this->finalize( $campaign->id );
			}
		}
	}

	/**
	 * Recurrence sweep: spawn a fresh child send for each recurring parent
	 * whose configured occurrence has come due (matching day, fire-time
	 * reached) AND whose template output has changed since the last send.
	 *
	 * Eligibility checks per parent:
	 *   (a) today's weekday/day-of-month matches `recurrence_day`
	 *       (no-op for daily recurrences)
	 *   (b) now ≥ today's fire time in WP timezone, derived from
	 *       `scheduled_at`'s time-of-day
	 *   (c) we haven't already fired this occurrence today
	 *       (`recurring_last_sent_at` < today's fire-time UTC)
	 *   (c2) for bi-weekly, today is an "on" week (see is_biweekly_on_week)
	 *   (d) rendered template content has changed since the last send
	 *
	 * Runs hourly via Action Scheduler. Worst-case lag between configured
	 * fire time and actual spawn is ~1h.
	 */
	public function process_recurrence_sweep(): void {
		$now_utc_ts = (int) current_time( 'timestamp', true );
		try {
			$now_local = ( new \DateTimeImmutable( '@' . $now_utc_ts ) )->setTimezone( wp_timezone() );
		} catch ( \Throwable $e ) {
			return;
		}

		foreach ( $this->campaigns->find_due_recurrences() as $parent ) {
			if ( ! $parent->is_recurring() || $parent->template_id <= 0 ) {
				continue;
			}

			// Save validation guarantees scheduled_at is set on any recurring
			// campaign; bail defensively if a row somehow ends up otherwise.
			if ( null === $parent->scheduled_at ) {
				continue;
			}

			// Need a prior send to have something to compare content against.
			// Brand-new parents get their baseline stamped in finalize() after
			// their own first send completes.
			if ( null === $parent->recurring_last_sent_at ) {
				continue;
			}
			$last_sent_ts = strtotime( $parent->recurring_last_sent_at . ' UTC' );
			if ( false === $last_sent_ts ) {
				continue;
			}

			// Weekday / day-of-month gate (no-op for daily).
			if ( ! $this->recurrence_day_matches_today( $parent ) ) {
				continue;
			}

			$fire_utc_ts = $this->today_fire_timestamp_utc( $parent->scheduled_at, $now_local );
			if ( $now_utc_ts < $fire_utc_ts ) {
				// Today's fire time hasn't arrived yet.
				continue;
			}
			if ( $last_sent_ts >= $fire_utc_ts ) {
				// We've already fired this occurrence.
				continue;
			}

			// Bi-weekly: the weekday matched, but we only fire on alternate weeks.
			// Skip the "off" weeks. See is_biweekly_on_week() for the parity model.
			if ( Campaign::RECURRENCE_BIWEEKLY === $parent->recurrence
				&& ! self::is_biweekly_on_week( $last_sent_ts, $fire_utc_ts ) ) {
				continue;
			}

			$current_hash = self::compute_template_content_hash( $parent->template_id );
			if ( '' === $current_hash ) {
				continue; // Can't render the template — skip defensively.
			}

			// Unchanged content and the "send only if changed" rule: skip this
			// occurrence. Otherwise (changed, or "send every occurrence") a fresh
			// issue goes to the whole audience.
			if ( $current_hash === $parent->recurring_last_hash && $parent->send_only_if_changed ) {
				continue;
			}

			// Changed content (or the "send every occurrence" rule): spawn a fresh
			// child issue that copies the parent's config but marks itself a
			// one-off (parent_campaign_id set, recurrence null) and starts now.
			$child_id = $this->campaigns->create(
				array(
					/* translators: 1: parent campaign name, 2: send date (YYYY-MM-DD) */
					'name'               => sprintf( __( '%1$s (recurring — %2$s)', 'emerge-mail' ), $parent->name, gmdate( 'Y-m-d' ) ),
					'template_id'        => $parent->template_id,
					'segment_id'         => $parent->segment_id,
					'platform_segment'   => $parent->platform_segment,
					'from_name'          => $parent->from_name,
					'from_email'         => $parent->from_email,
					'status'             => Campaign::STATUS_DRAFT,
					'parent_campaign_id' => $parent->id,
				)
			);

			if ( $child_id > 0 ) {
				$this->start( $child_id );
			}

			// Advance the baseline to the content that just went out.
			$this->campaigns->update(
				$parent->id,
				array(
					'recurring_last_hash'    => $current_hash,
					'recurring_last_sent_at' => current_time( 'mysql', true ),
				)
			);
		}
	}

	/**
	 * The next concrete occurrence (UTC MySQL datetime) of a recurrence at the
	 * given WP-timezone time-of-day. Newsletters collect only a time-of-day;
	 * the date of the first scheduled run is derived from the cadence so the
	 * sweep has a fire-time baseline and the first issue lands on a matching
	 * day. Returns null if the time can't be parsed.
	 *
	 * @param string   $recurrence Campaign::RECURRENCE_* value.
	 * @param int|null $day        Weekday 0-6 (weekly) or day-of-month 1-31 (monthly); ignored for daily.
	 * @param string   $time       'H:i' (seconds tolerated) in the WordPress timezone.
	 */
	public static function next_occurrence_utc( string $recurrence, ?int $day, string $time ): ?string {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})/', $time, $m ) ) {
			return null;
		}
		$hour = min( 23, (int) $m[1] );
		$min  = min( 59, (int) $m[2] );
		try {
			$now = new \DateTimeImmutable( 'now', wp_timezone() );
		} catch ( \Throwable $e ) {
			return null;
		}
		$candidate = $now->setTime( $hour, $min );

		switch ( $recurrence ) {
			case Campaign::RECURRENCE_DAILY:
				if ( $candidate <= $now ) {
					$candidate = $candidate->modify( '+1 day' );
				}
				break;
			case Campaign::RECURRENCE_WEEKLY:
			case Campaign::RECURRENCE_BIWEEKLY:
				// The first occurrence of a bi-weekly series is just the next
				// matching weekday (that send becomes the fortnight anchor); the
				// sweep enforces the alternate-week skip from then on.
				$target = ( null === $day ) ? (int) $now->format( 'w' ) : max( 0, min( 6, $day ) );
				// Walk forward up to a full week to the next future matching weekday.
				for ( $i = 0; $i <= 7; $i++ ) {
					$c = $now->modify( "+{$i} day" )->setTime( $hour, $min );
					if ( (int) $c->format( 'w' ) === $target && $c > $now ) {
						$candidate = $c;
						break;
					}
				}
				break;
			case Campaign::RECURRENCE_MONTHLY:
				$target = ( null === $day ) ? (int) $now->format( 'j' ) : max( 1, min( 31, $day ) );
				$candidate = self::next_monthly_candidate( $now, $target, $hour, $min );
				break;
			default:
				return null;
		}
		return $candidate->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Soonest future month occurrence of day-of-month $target at $hour:$min,
	 * clamping $target to each month's length (so "31" lands on the last day of
	 * a short month — matching the sweep's own clamp).
	 */
	private static function next_monthly_candidate( \DateTimeImmutable $now, int $target, int $hour, int $min ): \DateTimeImmutable {
		for ( $add = 0; $add <= 12; $add++ ) {
			$base          = $now->modify( "first day of +{$add} month" );
			$days_in_month = (int) $base->format( 't' );
			$c             = $base
				->setDate( (int) $base->format( 'Y' ), (int) $base->format( 'n' ), min( $target, $days_in_month ) )
				->setTime( $hour, $min );
			if ( $c > $now ) {
				return $c;
			}
		}
		return $now->modify( '+1 month' )->setTime( $hour, $min ); // Defensive; unreachable in practice.
	}

	/**
	 * Today's recurrence fire time as a UTC unix timestamp, derived from the
	 * parent's stored scheduled_at: take the time-of-day in WP timezone, apply
	 * it to today's date in WP timezone, then convert to UTC.
	 */
	private function today_fire_timestamp_utc( string $scheduled_at_utc, \DateTimeImmutable $now_local ): int {
		try {
			$sched_local = ( new \DateTimeImmutable( $scheduled_at_utc, new \DateTimeZone( 'UTC' ) ) )
				->setTimezone( wp_timezone() );
		} catch ( \Throwable $e ) {
			return PHP_INT_MAX; // Defensive: never "due" if parsing failed.
		}
		$fire_local = $now_local->setTime(
			(int) $sched_local->format( 'H' ),
			(int) $sched_local->format( 'i' ),
			0
		);
		return (int) $fire_local->setTimezone( new \DateTimeZone( 'UTC' ) )->getTimestamp();
	}

	/**
	 * Whether today's matching weekday is an "on" week for a bi-weekly series.
	 *
	 * The fortnight parity is anchored to the last actual send: an even number
	 * of whole weeks between the last send and today's fire time is an on week;
	 * an odd number is an off week (skip). Rounding to whole weeks absorbs the
	 * hourly sweep lag and DST shifts (a true fortnight is 14 days ± ~2h, which
	 * rounds cleanly to 2; a single week rounds to 1).
	 *
	 * Anchoring to the last send — rather than a fixed calendar epoch — is what
	 * makes two things work with no stored state or migration:
	 *   - `recurring_last_sent_at` only advances on weeks that actually fire, and
	 *     those are always a whole number of fortnights apart, so the parity
	 *     stays consistent even when an on week is skipped for unchanged content.
	 *   - Switching an existing weekly series to bi-weekly "just works": the next
	 *     issue lands two weeks after the last weekly send and alternates from
	 *     there.
	 */
	private static function is_biweekly_on_week( int $last_sent_ts, int $fire_utc_ts ): bool {
		if ( $fire_utc_ts <= $last_sent_ts ) {
			return false;
		}
		$weeks = (int) round( ( $fire_utc_ts - $last_sent_ts ) / ( 7 * DAY_IN_SECONDS ) );
		return $weeks >= 2 && 0 === $weeks % 2;
	}

	/**
	 * For weekly/monthly recurrences, check whether today (in the WordPress
	 * timezone) matches the configured day. Daily recurrences always match.
	 *
	 * Monthly recurrences configured for a day-of-month that doesn't exist in
	 * the current month (e.g. day 31 in February) fall back to the last day
	 * of that month so February sends still happen.
	 */
	private function recurrence_day_matches_today( Campaign $parent ): bool {
		$recurrence = (string) $parent->recurrence;
		if ( Campaign::RECURRENCE_DAILY === $recurrence ) {
			return true;
		}
		if ( ! Campaign::recurrence_needs_day( $recurrence ) ) {
			return false;
		}
		if ( null === $parent->recurrence_day ) {
			// Recurrence requires a day but none is configured — don't fire
			// silently. Surfaces a user mistake (UI requires picking one).
			return false;
		}

		$now_local = new \DateTimeImmutable( 'now', wp_timezone() );

		// Weekly and bi-weekly both gate on the weekday here; the alternate-week
		// skip for bi-weekly is applied separately in the sweep (it needs the
		// last-sent timestamp, which this weekday-only check doesn't see).
		if ( Campaign::RECURRENCE_WEEKLY === $recurrence || Campaign::RECURRENCE_BIWEEKLY === $recurrence ) {
			return (int) $now_local->format( 'w' ) === $parent->recurrence_day;
		}

		// Monthly: clamp to the last day of the current month so a
		// "send on the 31st" recurrence still fires in 30-day months.
		$days_in_month = (int) $now_local->format( 't' );
		$target_day    = min( $parent->recurrence_day, $days_in_month );
		return (int) $now_local->format( 'j' ) === $target_day;
	}

	/**
	 * SHA-256 of the rendered template HTML using a generic placeholder
	 * merge context (no specific contact). Captures changes in dynamic
	 * content like Query Loop block output, not just edits to the template
	 * post itself. Static + public because the edit screen also needs to
	 * call this when bootstrapping a baseline for a campaign whose
	 * recurrence is being enabled after the first send.
	 */
	public static function compute_template_content_hash( int $template_id ): string {
		$templates = new Template_Repository();
		$template  = $templates->find( $template_id );
		if ( ! $template ) {
			return '';
		}
		$merge_tags = new Merge_Tags();
		$renderer   = new Template_Renderer( $merge_tags );
		$context    = $merge_tags->context_for_test_send();
		$rendered   = $renderer->render( $template, $context );
		return hash( 'sha256', self::normalize_for_hash( (string) ( $rendered['html'] ?? '' ) ) );
	}

	/**
	 * Strip volatile, non-editorial noise from rendered HTML before hashing so
	 * the recurrence change-detector doesn't fire on changes the author never
	 * made. Without this, a recurring newsletter resends whenever any of the
	 * following shifts — none of which is a real content change:
	 *
	 *   - WordPress nonces (rotate on a ~12-24h tick — the classic "it sent
	 *     over the weekend" cause), in URL args, attributes, hidden inputs,
	 *     and inline JSON;
	 *   - per-render element ids from wp_unique_id() (and the ARIA attributes
	 *     that reference them), whose numeric suffix drifts when other code on
	 *     the request consumes the counter first;
	 *   - insignificant whitespace churn.
	 *
	 * Genuine dynamic-content changes (e.g. a Query Loop picking up a new post)
	 * still change the hash and still trigger a send — only the noise is removed.
	 */
	private static function normalize_for_hash( string $html ): string {
		// Nonces in URL query args: ?_wpnonce=abc123 / &_ajax_nonce=abc123 / &nonce=…
		$html = (string) preg_replace( '/\b(_wpnonce|_ajax_nonce|nonce)=[A-Za-z0-9]+/i', '$1=', $html );
		// Nonce-bearing attributes: nonce="…", data-nonce="…", data-wp-nonce="…".
		$html = (string) preg_replace( '/\b((?:data-)?(?:wp-)?nonce)=(["\'])[^"\']*\2/i', '$1=$2$2', $html );
		// Hidden nonce inputs — blank the value, keep the field shape.
		$html = (string) preg_replace_callback(
			'/<input\b[^>]*\bname=(["\'])(?:_wpnonce|_ajax_nonce)\1[^>]*>/i',
			static fn( $m ) => (string) preg_replace( '/\bvalue=(["\']).*?\1/i', 'value=""', $m[0] ),
			$html
		);
		// REST / Interactivity API inline JSON: "nonce":"…".
		$html = (string) preg_replace( '/("nonce"\s*:\s*")[^"]*"/i', '$1"', $html );
		// Per-render generated ids and the ARIA attributes referencing them —
		// drop only a trailing "-<digits>" so the prefix (the meaningful part)
		// is preserved and id/aria pairs stay consistent.
		$html = (string) preg_replace(
			'/\b(id|for|aria-controls|aria-labelledby|aria-describedby|aria-owns)=(["\'])([^"\']*?)-\d+\2/i',
			'$1=$2$3$2',
			$html
		);
		// Collapse insignificant whitespace.
		$html = (string) preg_replace( '/\s+/', ' ', $html );

		return $html;
	}
}
