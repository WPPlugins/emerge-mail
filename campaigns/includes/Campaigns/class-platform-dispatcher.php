<?php

namespace Emerge\Campaigns\Campaigns;

use Emerge\Campaigns\Admin\Admin_Menu;
use Emerge\Campaigns\Automations\Automation_Repository;
use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;
use Emerge\Campaigns\Contacts\Unsubscribe_Repository;
use Emerge\Campaigns\Templates\Merge_Tags;
use Emerge\Campaigns\Templates\Template_Renderer;
use Emerge\Campaigns\Templates\Template_Repository;
use Emerge_Mail\Platform;

defined( 'ABSPATH' ) || exit;

/**
 * Sends a campaign through Emerge (the platform) — campaigns never go out
 * through wp_mail(). Replaces the per-recipient Send_Worker loop on the same
 * HOOK_SEND_BATCH; everything upstream (audience snapshot into sends,
 * scheduling, recurring issues, automations) is unchanged.
 *
 * One dispatch "round" of a campaign:
 *  1. render the template once — recipient-independent tags resolved, the
 *     per-recipient ones left as `{{tag}}` — and create the platform
 *     campaign (externalId `campaign-<id>-<round>`, so a retry updates it);
 *  2. hand its pending sends over in batches: each recipient goes up with
 *     its merge-tag values (first_name, unsubscribe_url, …) as merge data
 *     and the send is marked sent ("handed to Emerge"); addresses Emerge
 *     won't email come back skipped and are marked failed;
 *  3. once nothing is pending, launch it — Emerge sends through the
 *     workspace's senders, with its own tracking, bounce and unsubscribe
 *     handling — and finalize the local campaign.
 * A recurring issue that gets new recipients after its round launched
 * (send_new_contacts_if_unchanged) sends them as the next round.
 *
 * Opens, clicks, bounces and stats live on Emerge; unsubscribes and bounces
 * come back to the local contacts through Emerge Mail's changes feed
 * (Platform_Contact_Sync). The WordPress unsubscribe / view-in-browser links
 * in the template keep working — they're per-recipient merge values.
 */
class Platform_Dispatcher {

	/** Recipients per API call (Emerge's batch cap). */
	private const BATCH = Platform::BATCH_SIZE;
	/** Calls per dispatch run before handing over to the next run. */
	private const MAX_BATCHES_PER_RUN = 10;
	/** Retry delay when Emerge can't be reached. */
	private const RETRY_SECONDS = 5 * MINUTE_IN_SECONDS;

	public const ERROR_SKIPPED    = 'platform_skipped';
	/** platform_id entry for an Emerge automation (vs a campaign round's bare id). */
	public const AUTOMATION_REF   = 'automation:';
	public const NOTICE_TRANSIENT = 'emerge_mail_campaigns_platform_notice';

	public function __construct(
		private ?Campaign_Repository $campaigns = null,
		private ?Send_Repository $sends = null,
		private ?Contact_Repository $contacts = null,
		private ?Template_Repository $templates = null,
		private ?Template_Renderer $renderer = null,
		private ?Merge_Tags $merge_tags = null,
		private ?Campaign_Manager $manager = null,
		private ?Unsubscribe_Repository $unsubscribes = null,
		private ?Automation_Repository $automations = null,
	) {
		$this->campaigns    ??= new Campaign_Repository();
		$this->sends        ??= new Send_Repository();
		$this->contacts     ??= new Contact_Repository();
		$this->templates    ??= new Template_Repository();
		$this->merge_tags   ??= new Merge_Tags();
		$this->renderer     ??= new Template_Renderer( $this->merge_tags );
		$this->manager      ??= new Campaign_Manager( $this->campaigns, $this->sends );
		$this->unsubscribes ??= new Unsubscribe_Repository();
		$this->automations  ??= new Automation_Repository();
	}

	public function register(): void {
		add_action( Campaign_Manager::HOOK_START_CAMPAIGN, array( $this->manager, 'start' ) );
		add_action( Campaign_Manager::HOOK_SEND_BATCH, array( $this, 'process_batch' ) );
	}

	private static function platform(): ?Platform {
		return \Emerge_Mail\Plugin::instance()->platform();
	}

	public function process_batch( int $campaign_id ): void {
		$campaign = $this->campaigns->find( $campaign_id );
		if ( ! $campaign || Campaign::STATUS_SENDING !== $campaign->status ) {
			return;
		}

		$platform = self::platform();
		if ( ! $platform || ! $platform->is_linked() ) {
			// No Emerge connection — nothing can send it. Pause and say why;
			// resuming after connecting picks up exactly where it stopped.
			$this->pause_with_notice( $campaign, __( 'Connect Emerge (Emerge Mail → Settings) to send campaigns — they go out through your Emerge senders.', 'emerge-mail' ) );
			return;
		}

		$template = $this->templates->find( $campaign->template_id );
		if ( ! $template ) {
			// Template was deleted after snapshot — the campaign fails. Set
			// directly: finalize() would call a campaign with nothing counted
			// (every Emerge-segment one) "sent".
			$pending = $this->sends->pending_count( $campaign_id );
			$this->campaigns->increment_counts( $campaign_id, 0, $pending );
			$this->campaigns->update(
				$campaign_id,
				array(
					'status'      => Campaign::STATUS_FAILED,
					'finished_at' => current_time( 'mysql' ),
				)
			);
			return;
		}

		// A "new user registered" automation's old ongoing campaign: hand any
		// still-queued signups to the Emerge automation path.
		if ( Campaign::SOURCE_AUTOMATION === $campaign->source ) {
			$this->hand_off_welcomes( $campaign );
			return;
		}

		// Addressed to an Emerge segment: Emerge picks the recipients.
		if ( $campaign->has_emerge_audience() ) {
			$this->process_audience( $platform, $campaign, $template );
			return;
		}

		// A new round when there's no platform campaign yet, or the last one
		// already launched (new recipients appended to a finished issue).
		if ( '' === $campaign->current_platform_id() || $campaign->platform_launched ) {
			if ( 0 === $this->sends->pending_count( $campaign_id ) ) {
				$this->maybe_finalize( $campaign_id );
				return;
			}
			$created = $this->create_round( $platform, $campaign, $template );
			if ( is_wp_error( $created ) ) {
				$this->handle_error( $campaign, $created );
				return;
			}
			$campaign = $this->campaigns->find( $campaign_id );
		}

		$platform_id = $campaign->current_platform_id();
		$handed      = $this->hand_over(
			$campaign,
			self::BATCH,
			static fn( array $recipients ) => $platform->add_campaign_recipients( $platform_id, $recipients )
		);
		if ( ! $handed ) {
			return;
		}

		if ( $this->sends->pending_count( $campaign_id ) > 0 ) {
			$this->manager->queue_batch( $campaign_id );
			return;
		}

		// Everyone's handed over — launch the round.
		$launched = $platform->launch_campaign( $campaign->current_platform_id() );
		if ( is_wp_error( $launched ) && 'emerge_platform_no_recipients' !== $launched->get_error_code() && 'emerge_platform_not_draft' !== $launched->get_error_code() ) {
			$this->handle_error( $campaign, $launched );
			return;
		}
		$this->campaigns->update( $campaign_id, array( 'platform_launched' => true ) );
		delete_transient( self::NOTICE_TRANSIENT );
		$this->maybe_finalize( $campaign_id );
	}

	/**
	 * A campaign addressed to an Emerge segment: render it once — the
	 * recipient's own tags ({{first_name}}, {{unsubscribe_url}},
	 * {{view_in_browser_url}}…) left for Emerge to fill from its contacts —
	 * create it on Emerge for that segment, and launch it there. Emerge
	 * resolves the recipients and reports how many; nothing is kept per
	 * recipient here. A template without its own {{unsubscribe_url}} gets
	 * Emerge's unsubscribe footer.
	 *
	 * @param mixed $template
	 */
	private function process_audience( Platform $platform, Campaign $campaign, $template ): void {
		$issue    = $this->campaigns->recurrence_issue_number( $campaign );
		$rendered = $this->renderer->render( $template, array_merge( $this->merge_tags->context_for_emerge_audience( $issue ), $this->merge_tags->campaign_post_tags( $campaign->id ) ) );
		$html     = Merge_Tags::normalize_tags( $rendered['html'] );
		$subject  = Merge_Tags::normalize_tags( $rendered['subject'] );

		// Launched by a "new post published" automation: it goes out as a run
		// of that automation in Emerge.
		$automation = $campaign->automation_id > 0 ? $this->automations->find( $campaign->automation_id ) : null;
		if ( $automation ) {
			$launched = ( new \Emerge\Campaigns\Automations\Emerge_Automations() )->run(
				$platform,
				$automation,
				$campaign,
				array(
					'subject' => $subject,
					'html'    => $html,
				)
			);
			if ( ! is_wp_error( $launched ) ) {
				$this->campaigns->update( $campaign->id, array( 'platform_id' => (string) ( $launched['id'] ?? '' ) ) );
			}
		} else {
			$result = $platform->upsert_campaign(
				array(
					'externalId'      => 'campaign-' . $campaign->id . '-1',
					'name'            => $campaign->name,
					'subject'         => $subject,
					'html'            => $html,
					'fromName'        => '' !== $campaign->from_name ? $campaign->from_name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
					// Emerge sends from its sender's address; the campaign's own
					// email (the "Reply-to email" field) takes the replies.
					'replyTo'         => $campaign->from_email,
					'track'           => true,
					'unsubscribeLink' => ! str_contains( $html, '{{unsubscribe_url}}' ),
					'audience'        => Campaign::AUDIENCE_ALL === $campaign->platform_segment
						? array( 'all' => true )
						: array( 'segment' => (string) $campaign->platform_segment ),
				)
			);
			if ( is_wp_error( $result ) ) {
				$this->handle_error( $campaign, $result );
				return;
			}
			$platform_id = (string) ( $result['id'] ?? '' );
			$this->campaigns->update( $campaign->id, array( 'platform_id' => $platform_id ) );

			$launched = 'draft' === ( $result['status'] ?? 'draft' )
				? $platform->launch_campaign( $platform_id, null, true )
				: $result; // A retried run: it's already on its way.
		}
		$total    = 0;
		if ( is_wp_error( $launched ) ) {
			// Another run launched it first (overlapping batches) — that run
			// records the counts and finishes the campaign.
			if ( 'emerge_platform_not_draft' === $launched->get_error_code() ) {
				return;
			}
			// An empty audience isn't something a retry fixes — finish with 0.
			if ( 'emerge_platform_no_recipients' !== $launched->get_error_code() ) {
				$this->handle_error( $campaign, $launched );
				return;
			}
		} else {
			$total = (int) ( $launched['stats']['total'] ?? 0 );
		}

		$this->campaigns->update(
			$campaign->id,
			array(
				'platform_launched' => true,
				'total_count'       => $total,
				'sent_count'        => $total,
				'failed_count'      => 0,
			)
		);
		delete_transient( self::NOTICE_TRANSIENT );
		$this->manager->finalize( $campaign->id );
	}

	/**
	 * Hands this run's pending sends to Emerge in batches through `$send`
	 * (add campaign recipients, or enroll in an automation): each claimed
	 * send is checked locally first, then marked sent — or failed with the
	 * reason Emerge skipped it. Returns false when it stopped on an error
	 * (already handled: retry scheduled or campaign paused).
	 *
	 * @param callable(array<int, array{email: string, mergeData: array<string, string>}>): (array<string, mixed>|\WP_Error) $send
	 */
	private function hand_over( Campaign $campaign, int $batch_size, callable $send ): bool {
		$campaign_id      = $campaign->id;
		$issue_number     = $this->campaigns->recurrence_issue_number( $campaign );
		$post_tags        = $this->merge_tags->campaign_post_tags( $campaign->id );
		$target_parent_id = $campaign->target_parent_id();

		for ( $i = 0; $i < self::MAX_BATCHES_PER_RUN; $i++ ) {
			$rows = $this->sends->pick_pending( $campaign_id, $batch_size );
			if ( empty( $rows ) ) {
				break;
			}

			$recipients   = array();
			$send_ids     = array();
			$failed_delta = 0;
			foreach ( $rows as $row ) {
				$send_id = (int) $row['id'];
				if ( ! $this->sends->claim( $send_id ) ) {
					continue;
				}
				$contact = $this->contacts->find( (int) $row['contact_id'] );
				$reason  = '';
				if ( ! $contact ) {
					$reason = 'contact_missing';
				} elseif ( ! $contact->is_mailable() ) {
					$reason = 'contact_unsubscribed';
				} elseif ( null !== $target_parent_id && $this->unsubscribes->is_unsubscribed( $contact->id, $target_parent_id ) ) {
					$reason = 'contact_unsubscribed';
				} elseif ( ! is_email( $contact->email ) ) {
					$reason = 'invalid_email';
				} elseif ( Contact::is_placeholder_address( $contact->email ) ) {
					// Flagged after this campaign's audience was taken.
					$reason = 'placeholder_address';
				}
				if ( '' !== $reason ) {
					$this->sends->mark_failed( $send_id, $reason );
					++$failed_delta;
					continue;
				}

				$context = array_merge( $this->merge_tags->context_for_contact( $contact, (string) $row['token'], $issue_number ), $post_tags );
				unset( $context['tracking_pixel'] ); // Emerge tracks opens itself.
				$email              = strtolower( $contact->email );
				$send_ids[ $email ] = $send_id;
				$recipients[]       = array(
					'email'     => $email,
					'mergeData' => array_map( 'strval', $context ),
				);
			}

			$sent_delta = 0;
			if ( ! empty( $recipients ) ) {
				$result = $send( $recipients );
				if ( is_wp_error( $result ) ) {
					// Hand the claimed rows back so the next run retries them.
					foreach ( $send_ids as $send_id ) {
						$this->sends->release( $send_id );
					}
					$this->campaigns->increment_counts( $campaign_id, 0, $failed_delta );
					$this->handle_error( $campaign, $result );
					return false;
				}
				$skipped = array();
				foreach ( (array) ( $result['skipped'] ?? array() ) as $skip ) {
					$skipped[ strtolower( (string) ( $skip['email'] ?? '' ) ) ] = (string) ( $skip['status'] ?? '' );
				}
				foreach ( $send_ids as $email => $send_id ) {
					if ( isset( $skipped[ $email ] ) ) {
						$this->sends->mark_failed( $send_id, self::ERROR_SKIPPED . ':' . $skipped[ $email ] );
						++$failed_delta;
					} else {
						$this->sends->mark_sent( $send_id );
						++$sent_delta;
					}
				}
			}
			$this->campaigns->increment_counts( $campaign_id, $sent_delta, $failed_delta );
		}
		return true;
	}

	/**
	 * A "new user registered" automation's ongoing campaign, from before
	 * welcome emails moved onto Emerge automations: whoever is still queued
	 * on it is handed to the new path (Emerge_Automations — Emerge enrolls
	 * them), and the campaign finishes. New signups no longer come here.
	 */
	private function hand_off_welcomes( Campaign $campaign ): void {
		$automation = $this->automations->find_by_campaign( $campaign->id );
		for ( $i = 0; $i < self::MAX_BATCHES_PER_RUN; $i++ ) {
			$rows = $this->sends->pick_pending( $campaign->id, self::BATCH );
			if ( empty( $rows ) ) {
				break;
			}
			$sent = 0;
			foreach ( $rows as $row ) {
				if ( ! $this->sends->claim( (int) $row['id'] ) ) {
					continue;
				}
				if ( $automation ) {
					\Emerge\Campaigns\Automations\Emerge_Automations::queue_welcome( $automation->id, (int) $row['contact_id'] );
				}
				$this->sends->mark_sent( (int) $row['id'] );
				++$sent;
			}
			$this->campaigns->increment_counts( $campaign->id, $sent, 0 );
		}
		$this->maybe_finalize( $campaign->id );
	}

	/**
	 * @return true|\WP_Error
	 */
	private function create_round( Platform $platform, Campaign $campaign, $template ) {
		$rendered = $this->renderer->render( $template, array_merge( $this->merge_tags->context_for_platform(), $this->merge_tags->campaign_post_tags( $campaign->id ) ) );
		$round    = $campaign->platform_round + 1;

		$result = $platform->upsert_campaign(
			array(
				'externalId'      => 'campaign-' . $campaign->id . '-' . $round,
				'name'            => $round > 1 ? sprintf( '%s (%d)', $campaign->name, $round ) : $campaign->name,
				'subject'         => Merge_Tags::normalize_tags( $rendered['subject'] ),
				'html'            => Merge_Tags::normalize_tags( $rendered['html'] ),
				'fromName'        => '' !== $campaign->from_name ? $campaign->from_name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				// Emerge sends from its sender's address; the campaign's own
				// email (the "Reply-to email" field) takes the replies.
				'replyTo'         => $campaign->from_email,
				'track'           => true,
				// The template carries its own unsubscribe / view-in-browser
				// links (the WordPress preference center); Emerge still adds
				// the List-Unsubscribe header.
				'unsubscribeLink' => false,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$this->campaigns->update(
			$campaign->id,
			array(
				// A retried create returns the same campaign — list it once.
				'platform_id'       => implode( ',', array_unique( array_merge( $campaign->platform_ids(), array( (string) ( $result['id'] ?? '' ) ) ) ) ),
				'platform_launched' => false,
				'platform_round'    => $round,
			)
		);
		return true;
	}


	/**
	 * Emerge unreachable or busy → try again shortly; anything Emerge says
	 * won't change on retry (no sender, sending paused, not linked) → pause
	 * with the reason, so resuming after fixing it continues the campaign.
	 */
	private function handle_error( Campaign $campaign, \WP_Error $error ): void {
		if ( Platform::should_retry_elsewhere( $error ) && ! in_array( $error->get_error_code(), array( 'emerge_platform_no_sender', 'emerge_platform_sending_paused', 'emerge_platform_unlinked' ), true ) ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + self::RETRY_SECONDS, Campaign_Manager::HOOK_SEND_BATCH, array( $campaign->id ), 'emerge-mail' );
			} else {
				wp_schedule_single_event( time() + self::RETRY_SECONDS, Campaign_Manager::HOOK_SEND_BATCH, array( $campaign->id ) );
			}
			return;
		}
		$this->pause_with_notice(
			$campaign,
			sprintf(
				/* translators: %s: error message from Emerge */
				__( 'Emerge couldn’t send this campaign: %s Resume it once that’s fixed.', 'emerge-mail' ),
				$error->get_error_message()
			)
		);
	}

	private function pause_with_notice( Campaign $campaign, string $message ): void {
		$this->campaigns->update( $campaign->id, array( 'status' => Campaign::STATUS_PAUSED ) );
		set_transient(
			self::NOTICE_TRANSIENT,
			sprintf( '%s — %s', $campaign->name, $message ),
			DAY_IN_SECONDS
		);
	}

	/**
	 * Finalize once nothing is pending — unless another run still holds a
	 * claimed row (that run finalizes when it finishes).
	 */
	private function maybe_finalize( int $campaign_id ): void {
		if ( $this->sends->in_flight_count( $campaign_id ) > 0 ) {
			return;
		}
		$this->manager->finalize( $campaign_id );
	}
}
