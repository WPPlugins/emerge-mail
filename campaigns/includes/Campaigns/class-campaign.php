<?php

namespace Emerge\Campaigns\Campaigns;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable campaign value object. State transitions and counter updates
 * happen via Campaign_Repository / Campaign_Manager — never by mutating
 * this object.
 *
 * Status state machine:
 *   draft     → scheduled | sending | cancelled
 *   scheduled → sending   | cancelled
 *   sending   → paused    | sent      | failed   | cancelled
 *   paused    → sending   | cancelled
 *   sent      (terminal)
 *   failed    (terminal — every send errored)
 *   cancelled (terminal — admin stopped the campaign)
 */
final class Campaign {

	public const STATUS_DRAFT     = 'draft';
	public const STATUS_SCHEDULED = 'scheduled';
	public const STATUS_SENDING   = 'sending';
	public const STATUS_PAUSED    = 'paused';
	public const STATUS_SENT      = 'sent';
	public const STATUS_FAILED    = 'failed';
	public const STATUS_CANCELLED = 'cancelled';

	public const RECURRENCE_DAILY    = 'daily';
	public const RECURRENCE_WEEKLY   = 'weekly';
	// Bi-weekly = every second occurrence of the chosen weekday (an "alternate
	// Tuesday" cadence). Behaves like weekly but the sweep skips the off weeks;
	// the fortnight parity is anchored to the last send, so switching an
	// existing weekly series to bi-weekly needs no data migration.
	public const RECURRENCE_BIWEEKLY = 'biweekly';
	public const RECURRENCE_MONTHLY  = 'monthly';

	// UI "type" — a presentation split over the same underlying model, not a
	// stored column. A "newsletter" is a recurring parent (an ongoing series);
	// a "broadcast" is a one-off parent. Child sends (issues) are neither —
	// they're surfaced inside their parent newsletter, never as top-level rows.
	// See is_newsletter() / is_broadcast().
	public const TYPE_BROADCAST  = 'broadcast';
	public const TYPE_NEWSLETTER = 'newsletter';

	// Who created this campaign — a human via the Campaign/Newsletter edit
	// screens, or an Automation. SOURCE_MANUAL (the default) also covers a
	// "new post published" automation's campaigns (Automation_Launcher::launch()):
	// each is a genuine one-off broadcast event, same shape as a human-sent
	// campaign. SOURCE_AUTOMATION is reserved for the "new user registered"
	// trigger's persistent, ever-growing campaign
	// (the old per-signup welcome campaign), which would otherwise
	// dominate the dashboard widget's "latest issue" spotlight as a
	// perpetual "single incremental send" — see
	// Campaign_Repository::find_latest_sent_or_sending(). All of the above
	// still show up in the Broadcasts list like any other one-off (see
	// Campaign::is_broadcast()); `source` only affects that one widget query.
	public const SOURCE_MANUAL    = 'manual';
	public const SOURCE_AUTOMATION = 'automation';

	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly int $template_id,
		public readonly int $segment_id,
		public readonly string $from_name,
		public readonly string $from_email,
		public readonly string $status,
		public readonly ?string $scheduled_at,
		public readonly ?string $started_at,
		public readonly ?string $finished_at,
		public readonly int $total_count,
		public readonly int $sent_count,
		public readonly int $failed_count,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $recurrence = null,
		public readonly ?string $recurring_last_hash = null,
		public readonly ?string $recurring_last_sent_at = null,
		public readonly ?int $parent_campaign_id = null,
		// For weekly / bi-weekly: 0..6 (0=Sunday, matches `date('w')`).
		// For monthly: 1..31 (day-of-month; values > days_in_month fall back
		// to the last day of the month at sweep time).
		// For daily: ignored (null).
		public readonly ?int $recurrence_day = null,
		// Recurring series only: when true (default), the sweep spawns a new
		// issue only if the rendered template content changed since the last
		// send; when false, it sends on every scheduled occurrence regardless.
		public readonly bool $send_only_if_changed = true,
		// Recurring series only, and only meaningful alongside
		// send_only_if_changed: when true, an *unchanged* occurrence still
		// spawns an issue — but limited to contacts who haven't received any
		// issue of this series yet (new subscribers), instead of being skipped.
		public readonly bool $send_new_contacts_if_unchanged = false,
		public readonly string $source = self::SOURCE_MANUAL,
		// Emerge (the platform) sends the campaign: every round's platform
		// campaign id, comma-separated (the last is the current round's),
		// whether the current round has been launched, and the round number —
		// a recurring issue that gets new recipients after its round launched
		// sends them as a new round (Platform_Dispatcher).
		public readonly string $platform_id = '',
		public readonly bool $platform_launched = false,
		public readonly int $platform_round = 0,
		// The Emerge audience: a segment name or id, or AUDIENCE_ALL for every
		// subscribed contact. Emerge picks the recipients when it launches the
		// campaign (Platform_Dispatcher). Null on a campaign sent before
		// audiences moved to Emerge — those keep their local history.
		public readonly ?string $platform_segment = null,
		// The "new post published" automation that launched this campaign —
		// it goes out as a run of that automation in Emerge.
		public readonly int $automation_id = 0,
	) {}

	/** `platform_segment` value for "every subscribed contact in Emerge". */
	public const AUDIENCE_ALL = 'all';

	/** Whether Emerge picks this campaign's recipients (from platform_segment). */
	public function has_emerge_audience(): bool {
		return null !== $this->platform_segment && '' !== $this->platform_segment;
	}

	/** The current round's platform campaign id ('' before the first). */
	public function current_platform_id(): string {
		$ids = $this->platform_ids();
		return (string) end( $ids );
	}

	/**
	 * Every round's platform campaign id.
	 *
	 * @return array<int, string>
	 */
	public function platform_ids(): array {
		return array_values( array_filter( explode( ',', $this->platform_id ) ) );
	}

	public function is_recurring(): bool {
		return null !== $this->recurrence && '' !== $this->recurrence;
	}

	/**
	 * The parent campaign id that owns this send's unsubscribe scope, or
	 * null if this is a one-off (no recurring series to opt out of).
	 *
	 *   - Child campaign spawned by the sweeper: returns its parent_campaign_id.
	 *   - Original recurring parent's own first send: returns its own id.
	 *   - Plain one-off campaign: returns null.
	 *
	 * Used by Public_Endpoints to decide what to unsubscribe from, and by
	 * snapshot / send-time filtering to skip recipients already opted out of
	 * the series.
	 */
	public function target_parent_id(): ?int {
		if ( null !== $this->parent_campaign_id ) {
			return $this->parent_campaign_id;
		}
		return $this->is_recurring() ? $this->id : null;
	}

	/**
	 * Whether this campaign is the original "parent" of a recurring series
	 * (as opposed to a child campaign auto-spawned by the recurrence sweeper).
	 * Children carry a non-null `parent_campaign_id`; parents don't.
	 *
	 * Note: returns true for one-off sent campaigns too — being a "parent
	 * slot" is independent of whether recurrence is currently enabled. Pair
	 * with `recurrence_can_be_edited()` to gate UI affordances.
	 */
	public function is_recurring_parent(): bool {
		return null === $this->parent_campaign_id;
	}

	/**
	 * Whether this campaign belongs in the "Newsletters" surface: a parent
	 * (not a child issue) that either currently recurs or has recurred before.
	 * The `recurring_last_sent_at` fallback keeps a *stopped* series (recurrence
	 * cleared after it has sent at least once) classified as a newsletter
	 * instead of silently reappearing under Broadcasts.
	 */
	public function is_newsletter(): bool {
		return $this->is_recurring_parent()
			&& ( $this->is_recurring() || null !== $this->recurring_last_sent_at );
	}

	/**
	 * Whether this campaign belongs in the "Broadcasts" surface: a one-off
	 * parent that has never carried a recurrence. Child issues are neither a
	 * broadcast nor a newsletter — they live inside their parent.
	 */
	public function is_broadcast(): bool {
		return $this->is_recurring_parent() && ! $this->is_newsletter();
	}

	/**
	 * UI type bucket for this campaign — Campaign::TYPE_NEWSLETTER or
	 * TYPE_BROADCAST. (Child issues report as TYPE_NEWSLETTER's parent context
	 * via their parent; callers that hold a child should resolve the parent.)
	 */
	public function ui_type(): string {
		return $this->is_newsletter() ? self::TYPE_NEWSLETTER : self::TYPE_BROADCAST;
	}

	/**
	 * Whether the recurrence config (frequency + day) is editable post-send.
	 * True for any parent campaign not in a terminal-bad state. Lets users
	 * tune cadence, switch send day, or stop/restart the series cleanly
	 * after the first send without having to cancel and recreate.
	 *
	 * Child campaigns (`parent_campaign_id` set) stay fully locked — they're
	 * historical one-off snapshots.
	 */
	public function recurrence_can_be_edited(): bool {
		return $this->is_recurring_parent() && ! in_array(
			$this->status,
			array( self::STATUS_CANCELLED, self::STATUS_FAILED ),
			true
		);
	}

	public function is_terminal(): bool {
		return in_array(
			$this->status,
			array( self::STATUS_SENT, self::STATUS_FAILED, self::STATUS_CANCELLED ),
			true
		);
	}

	public function pending_count(): int {
		return max( 0, $this->total_count - $this->sent_count - $this->failed_count );
	}

	/**
	 * @return array<int, string>
	 */
	public static function statuses(): array {
		return array(
			self::STATUS_DRAFT,
			self::STATUS_SCHEDULED,
			self::STATUS_SENDING,
			self::STATUS_PAUSED,
			self::STATUS_SENT,
			self::STATUS_FAILED,
			self::STATUS_CANCELLED,
		);
	}

	/**
	 * @return array<int, string>
	 */
	public static function recurrences(): array {
		return array(
			self::RECURRENCE_DAILY,
			self::RECURRENCE_WEEKLY,
			self::RECURRENCE_BIWEEKLY,
			self::RECURRENCE_MONTHLY,
		);
	}

	/**
	 * Whether a recurrence frequency needs a day selector in the UI and a
	 * value in `recurrence_day`. Daily recurrences don't (they fire on the
	 * sweep cadence regardless of which day it is). Weekly and bi-weekly both
	 * pick a weekday; monthly picks a day-of-month.
	 */
	public static function recurrence_needs_day( string $recurrence ): bool {
		return self::RECURRENCE_WEEKLY === $recurrence
			|| self::RECURRENCE_BIWEEKLY === $recurrence
			|| self::RECURRENCE_MONTHLY === $recurrence;
	}

	/**
	 * Day-of-week labels for the weekly recurrence selector, keyed by
	 * `date('w')` index (0=Sunday … 6=Saturday).
	 *
	 * @return array<int, string>
	 */
	public static function weekday_labels(): array {
		// Use WP's localized weekday list so non-English sites get translations
		// without us shipping a duplicate string table.
		global $wp_locale;
		$labels = array();
		for ( $i = 0; $i <= 6; $i++ ) {
			$labels[ $i ] = isset( $wp_locale )
				? (string) $wp_locale->get_weekday( $i )
				: gmdate( 'l', strtotime( "Sunday +{$i} days" ) );
		}
		return $labels;
	}

	/**
	 * Coerce a posted recurrence_day to a valid value for the given recurrence
	 * frequency, or null if invalid / not applicable.
	 *   - Weekly: 0..6
	 *   - Monthly: 1..31
	 *   - Daily / unknown: null
	 *
	 * @param mixed $day
	 */
	public static function normalize_recurrence_day( ?string $recurrence, $day ): ?int {
		if ( null === $recurrence || ! is_numeric( $day ) ) {
			return null;
		}
		$d = (int) $day;
		return match ( $recurrence ) {
			self::RECURRENCE_WEEKLY, self::RECURRENCE_BIWEEKLY => ( $d >= 0 && $d <= 6 ) ? $d : null,
			self::RECURRENCE_MONTHLY => ( $d >= 1 && $d <= 31 ) ? $d : null,
			default                  => null,
		};
	}
}
