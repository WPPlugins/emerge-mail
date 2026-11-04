<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Analytics\Event;
use Emerge\Campaigns\Analytics\Event_Repository;
use Emerge\Campaigns\Analytics\Stats_Calculator;
use Emerge\Campaigns\Campaigns\Bounce_Repository;
use Emerge\Campaigns\Campaigns\Campaign;
use Emerge\Campaigns\Campaigns\Campaign_Manager;
use Emerge\Campaigns\Campaigns\Campaign_Repository;
use Emerge\Campaigns\Campaigns\Platform_Status;
use Emerge\Campaigns\Campaigns\Send_Repository;
use Emerge\Campaigns\Contacts\Unsubscribe_Repository;
use Emerge\Campaigns\Plugin;
use Emerge\Campaigns\Segments\Segment;
use Emerge\Campaigns\Segments\Segment_Repository;
use Emerge\Campaigns\Templates\Merge_Tags;
use Emerge\Campaigns\Templates\Template_Post_Type;
use Emerge\Campaigns\Templates\Template_Renderer;
use Emerge\Campaigns\Templates\Template_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Single-campaign view/edit screen plus URL action handlers for
 * save, send-now / schedule, pause, resume, cancel, delete.
 *
 * The screen is rendered by Admin_Menu::render_campaign_edit() — this
 * class just supplies render() and the admin_init handlers.
 */
class Campaign_Edit_Screen {

	private Campaign_Repository $campaigns;
	private Campaign_Manager $manager;
	private Template_Repository $templates;
	private Segment_Repository $segments;
	private Send_Repository $sends;
	private Unsubscribe_Repository $unsubscribes;
	private Template_Renderer $renderer;
	private Merge_Tags $merge_tags;
	private Stats_Calculator $stats;
	private Event_Repository $events;
	private Bounce_Repository $bounces;

	public function __construct() {
		$this->campaigns    = new Campaign_Repository();
		$this->manager      = new Campaign_Manager( $this->campaigns );
		$this->templates    = new Template_Repository();
		$this->segments     = new Segment_Repository();
		$this->sends        = new Send_Repository();
		$this->unsubscribes = new Unsubscribe_Repository();
		$this->merge_tags   = new Merge_Tags();
		$this->renderer     = new Template_Renderer( $this->merge_tags );
		$this->stats        = new Stats_Calculator();
		$this->events       = new Event_Repository();
		$this->bounces      = new Bounce_Repository();
	}

	public function handle_actions(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		// Scope to our own admin pages so we don't fire on POSTs/GETs from
		// unrelated plugin admin screens that happen to share a key name.
		if ( ! isset( $_GET['page'] ) || ! str_starts_with( sanitize_key( wp_unslash( $_GET['page'] ) ), 'emerge-campaigns' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( isset( $_POST['emerge_campaigns_save_campaign'] ) ) {
			check_admin_referer( 'emerge_campaigns_save_campaign' );
			$this->save();
		}

		if ( isset( $_POST['emerge_campaigns_save_recurrence'] ) ) {
			check_admin_referer( 'emerge_campaigns_save_recurrence', '_emerge_campaigns_recurrence_nonce' );
			$this->save_recurrence();
		}

		if ( isset( $_POST['emerge_campaigns_test_campaign'] ) ) {
			check_admin_referer( 'emerge_campaigns_test_campaign' );
			$this->send_test();
		}

		if ( isset( $_GET['emerge_campaigns_action'], $_GET['campaign'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$id     = absint( wp_unslash( $_GET['campaign'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$action = sanitize_key( wp_unslash( (string) $_GET['emerge_campaigns_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer( 'emerge_campaigns_action_' . $action . '_' . $id );

			// Return to wherever the action was triggered so the user stays in
			// context. A `newsletter` id (carried by pause/stop links inside a
			// newsletter's inline Issues list) returns to that newsletter's hub;
			// otherwise fall back to the originating Broadcasts / Newsletters list.
			$origin     = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$newsletter = isset( $_GET['newsletter'] ) ? absint( wp_unslash( (string) $_GET['newsletter'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( $newsletter > 0 ) {
				$return_url = admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . $newsletter );
			} elseif ( Admin_Menu::PAGE_CAMPAIGN_EDIT === $origin ) {
				// From the campaign's own status banner: stay on it.
				$return_url = admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . $id );
			} elseif ( Admin_Menu::PAGE_NEWSLETTERS === $origin ) {
				$return_url = admin_url( 'admin.php?page=' . Admin_Menu::PAGE_NEWSLETTERS );
			} else {
				$return_url = admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGNS );
			}

			switch ( $action ) {
				case 'pause':
				case 'resume':
					$paused = 'pause' === $action;
					if ( ! $this->pause_in_emerge( $id, $paused ) ) {
						$paused ? $this->manager->pause( $id ) : $this->manager->resume( $id );
						$this->success( $paused ? __( 'Campaign paused.', 'emerge-mail' ) : __( 'Campaign resumed.', 'emerge-mail' ) );
					}
					break;
				case 'cancel':
					$this->manager->cancel( $id );
					$this->success( __( 'Campaign cancelled.', 'emerge-mail' ) );
					break;
				case 'duplicate':
					$new_id = $this->campaigns->duplicate( $id );
					$this->success( __( 'Campaign duplicated.', 'emerge-mail' ) );
					wp_safe_redirect(
						admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . ( $new_id > 0 ? '&id=' . $new_id : '' ) )
					);
					exit;
				case 'delete':
					$this->campaigns->delete( $id );
					$this->success( __( 'Campaign deleted.', 'emerge-mail' ) );
					wp_safe_redirect( $return_url );
					exit;
				default:
					return;
			}
			wp_safe_redirect( $return_url );
			exit;
		}
	}

	/**
	 * A campaign already handed to Emerge is paused and resumed there.
	 * Returns false for one still on this site (the local pause applies).
	 */
	private function pause_in_emerge( int $id, bool $paused ): bool {
		$campaign = $this->campaigns->find( $id );
		if ( ! $campaign || Campaign::STATUS_SENT !== $campaign->status || null === Platform_Status::for_campaign( $campaign ) ) {
			return false;
		}
		$changed = Platform_Status::set_paused( $campaign, $paused );
		if ( is_wp_error( $changed ) ) {
			/* translators: %s: error message from Emerge */
			$this->error( sprintf( __( 'Emerge couldn’t do that: %s', 'emerge-mail' ), $changed->get_error_message() ) );
		} elseif ( 0 === $changed ) {
			$this->error( $paused ? __( 'Nothing to pause — Emerge has finished sending this campaign.', 'emerge-mail' ) : __( 'Nothing to resume — this campaign isn’t paused in Emerge.', 'emerge-mail' ) );
		} else {
			$this->success( $paused ? __( 'Campaign paused in Emerge.', 'emerge-mail' ) : __( 'Campaign resumed — Emerge carries on sending it.', 'emerge-mail' ) );
		}
		return true;
	}

	private function send_test(): void {
		// Nonce verified by caller (handle_actions) via check_admin_referer( 'emerge_campaigns_test_campaign' ).
		$id        = isset( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$recipient = isset( $_POST['test_recipient'] ) ? sanitize_email( wp_unslash( $_POST['test_recipient'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( $id <= 0 ) {
			$this->error( __( 'Save the campaign first before sending a test.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT ) );
			exit;
		}
		if ( '' === $recipient || ! is_email( $recipient ) ) {
			$this->error( __( 'Enter a valid email address to send a test to.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . $id ) );
			exit;
		}

		$campaign = $this->campaigns->find( $id );
		if ( ! $campaign ) {
			$this->error( __( 'Campaign not found.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGNS ) );
			exit;
		}

		$template = $this->templates->find( $campaign->template_id );
		if ( ! $template ) {
			$this->error( __( 'Pick a template before sending a test.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . $id ) );
			exit;
		}

		// Use the placeholder merge context but substitute the supplied test
		// recipient so {{email}} resolves correctly in the preview.
		$context          = $this->merge_tags->context_for_test_send();
		$context['email'] = $recipient;

		$rendered = $this->renderer->render( $template, $context );

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( '' !== $campaign->from_email ) {
			$from = '' !== $campaign->from_name
				? sprintf( '%s <%s>', $campaign->from_name, $campaign->from_email )
				: $campaign->from_email;
			$headers[] = 'From: ' . $from;
		}

		$ok = wp_mail(
			$recipient,
			sprintf( /* translators: %s: subject */ __( '[Test] %s', 'emerge-mail' ), $rendered['subject'] ),
			$rendered['html'],
			$headers
		);

		if ( $ok ) {
			$this->success( sprintf( /* translators: %s: recipient email */ __( 'Test email sent to %s.', 'emerge-mail' ), $recipient ) );
		} else {
			$this->error( __( 'Test email failed to send. Check your mailer configuration.', 'emerge-mail' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . $id ) );
		exit;
	}

	/**
	 * Map the "Recurrence rule" radio to the two stored flags. Returns
	 * [ send_only_if_changed, send_new_contacts_if_unchanged ] — the second
	 * is always off now (the "new contacts when unchanged" rule is gone).
	 *
	 *   always  → [ false, false ]  send every occurrence
	 *   changed → [ true,  false ]  skip unchanged occurrences (default)
	 *
	 * @return array{0: bool, 1: bool}
	 */
	private function recurrence_rule_flags(): array {
		// Nonce verified by the caller (handle_actions) before save()/save_recurrence().
		$rule = isset( $_POST['recurrence_rule'] ) ? sanitize_key( wp_unslash( (string) $_POST['recurrence_rule'] ) ) : 'changed'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return 'always' === $rule ? array( false, false ) : array( true, false );
	}

	private function save(): void {
		// Nonce verified by caller (handle_actions) via check_admin_referer( 'emerge_campaigns_save_campaign' ).
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$id              = isset( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0;
		$name            = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$template_id     = isset( $_POST['template_id'] ) ? absint( wp_unslash( $_POST['template_id'] ) ) : 0;
		// The audience is an Emerge segment id, or Campaign::AUDIENCE_ALL;
		// the dropdown's blank option submits as empty string.
		$platform_segment = isset( $_POST['platform_segment'] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_POST['platform_segment'] ) ), 0, 191 ) : '';
		$has_segment      = '' !== $platform_segment;
		$from_name       = isset( $_POST['from_name'] ) ? sanitize_text_field( wp_unslash( $_POST['from_name'] ) ) : '';
		$from_email      = isset( $_POST['from_email'] ) ? sanitize_email( wp_unslash( $_POST['from_email'] ) ) : '';
		$scheduled_at    = isset( $_POST['scheduled_at'] ) ? sanitize_text_field( wp_unslash( $_POST['scheduled_at'] ) ) : '';
		// Newsletters collect only a time-of-day (merged into the Cadence row);
		// broadcasts collect a full date+time via $scheduled_at above.
		$recurrence_time = isset( $_POST['recurrence_time'] ) ? sanitize_text_field( wp_unslash( $_POST['recurrence_time'] ) ) : '';
		$send_action     = isset( $_POST['send_action'] ) ? sanitize_key( wp_unslash( $_POST['send_action'] ) ) : 'save';
		$recurrence      = isset( $_POST['recurrence'] ) ? sanitize_key( wp_unslash( $_POST['recurrence'] ) ) : '';
		// Which surface the form was submitted from. Broadcasts never carry a
		// recurrence (the control isn't even rendered) — force it off so a
		// stray posted value can't turn one into a series.
		$campaign_type   = isset( $_POST['campaign_type'] ) ? sanitize_key( wp_unslash( $_POST['campaign_type'] ) ) : Campaign::TYPE_BROADCAST;
		if ( Campaign::TYPE_BROADCAST === $campaign_type ) {
			$recurrence = '';
		}
		// Two separate inputs (`recurrence_weekday` and `recurrence_monthday`)
		// — only the one relevant to the chosen recurrence is read. Keeping
		// them as distinct fields avoids the "monthly selector posts a day-of-
		// week" footgun if the JS show/hide ever fails.
		$recurrence_day  = null;
		if ( in_array( $recurrence, array( Campaign::RECURRENCE_WEEKLY, Campaign::RECURRENCE_BIWEEKLY ), true ) && isset( $_POST['recurrence_weekday'] ) ) {
			$recurrence_day = absint( wp_unslash( $_POST['recurrence_weekday'] ) );
		} elseif ( Campaign::RECURRENCE_MONTHLY === $recurrence && isset( $_POST['recurrence_monthday'] ) ) {
			$recurrence_day = absint( wp_unslash( $_POST['recurrence_monthday'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// On error, reopen the edit screen in the same mode: existing campaigns
		// by id, new ones carrying the type so the right controls reappear.
		$edit_qs = $id > 0 ? '&id=' . $id : '&type=' . $campaign_type;

		if ( '' === $name || $template_id <= 0 || ! $has_segment ) {
			$this->error( __( 'Name, template, and audience are all required.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . $edit_qs ) );
			exit;
		}

		// A brand-new newsletter must commit to a cadence — otherwise it has no
		// recurrence and no send history, so it would be indistinguishable from
		// a broadcast and land on the wrong list. (An existing series can be
		// paused; it stays a newsletter via its send history.)
		if ( Campaign::TYPE_NEWSLETTER === $campaign_type && $id <= 0 && ! in_array( $recurrence, Campaign::recurrences(), true ) ) {
			$this->error( __( 'Choose a sending cadence (daily, weekly, bi-weekly, or monthly) for the newsletter.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . $edit_qs ) );
			exit;
		}

		// A newsletter fires at a chosen time-of-day on its cadence — require it.
		if ( Campaign::TYPE_NEWSLETTER === $campaign_type
			&& in_array( $recurrence, Campaign::recurrences(), true )
			&& ! preg_match( '/^\d{1,2}:\d{2}/', $recurrence_time ) ) {
			$this->error( __( 'Set a send time for the newsletter — each issue fires at this time on the chosen cadence.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . $edit_qs ) );
			exit;
		}

		// Resolve the stored scheduled_at (UTC). Two input shapes:
		//   - Newsletter: a time-of-day only — derive the next concrete
		//     occurrence of the cadence so the sweep has a fire-time baseline.
		//   - Broadcast: an <input type="datetime-local"> posting a naive
		//     Y-m-d\TH:i in the WP timezone; convert to UTC for storage.
		$normalized_schedule = null;
		if ( Campaign::TYPE_NEWSLETTER === $campaign_type && in_array( $recurrence, Campaign::recurrences(), true ) ) {
			$normalized_schedule = Campaign_Manager::next_occurrence_utc( $recurrence, $recurrence_day, $recurrence_time );
		} elseif ( '' !== $scheduled_at ) {
			$local = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $scheduled_at, wp_timezone() );
			if ( ! $local ) {
				// Fall back to the more permissive parser if the browser sent a
				// slightly different shape (e.g. with seconds).
				try {
					$local = new \DateTimeImmutable( $scheduled_at, wp_timezone() );
				} catch ( \Throwable $e ) {
					$local = null;
				}
			}
			if ( $local ) {
				$normalized_schedule = $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
		}

		$normalized_recurrence = in_array( $recurrence, Campaign::recurrences(), true ) ? $recurrence : null;
		$data = array(
			'name'            => $name,
			'template_id'     => $template_id,
			'segment_id'      => \Emerge\Campaigns\Segments\Segment::ID_ALL_CONTACTS,
			'platform_segment' => $platform_segment,
			'from_name'       => $from_name,
			'from_email'      => $from_email,
			'scheduled_at'    => $normalized_schedule,
			'recurrence'      => $normalized_recurrence,
			// Repository normalizes the day against the recurrence type; sending
			// it always (even as null for daily / no recurrence) lets a switch
			// from weekly→daily clear the previously-stored weekday cleanly.
			'recurrence_day'  => $recurrence_day,
		);
		// Newsletter-only "Recurrence rule" radio (below Cadence). Broadcasts
		// don't render it; leave them at the harmless defaults.
		if ( Campaign::TYPE_NEWSLETTER === $campaign_type ) {
			[ $data['send_only_if_changed'], $data['send_new_contacts_if_unchanged'] ] = $this->recurrence_rule_flags();
		}

		if ( $id > 0 ) {
			$this->campaigns->update( $id, $data );
			$saved_id = $id;
		} else {
			$data['status'] = Campaign::STATUS_DRAFT;
			$saved_id       = $this->campaigns->create( $data );
		}

		$campaign = $this->campaigns->find( $saved_id );

		if ( 'send_now' === $send_action && $campaign ) {
			$this->manager->schedule( $campaign, null );
			$this->success( __( 'Campaign started — sending in batches.', 'emerge-mail' ) );
		} elseif ( 'schedule' === $send_action && $campaign && $normalized_schedule ) {
			$this->manager->schedule( $campaign, $normalized_schedule );
			$this->success( __( 'Campaign scheduled.', 'emerge-mail' ) );
		} else {
			$this->success( __( 'Campaign saved.', 'emerge-mail' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . max( 0, $saved_id ) ) );
		exit;
	}

	/**
	 * Recurrence-only save path for campaigns that have already sent (status
	 * not draft/scheduled). Editing the recurrence config on a sent parent
	 * lets users:
	 *   - Tune cadence without cancel + recreate
	 *   - Switch send day
	 *   - Stop the series cleanly (set recurrence to "")
	 *   - Re-enable recurrence on a previously one-off campaign (or one that
	 *     was stopped)
	 *
	 * Only `recurrence` and `recurrence_day` are touched. Template / audience /
	 * from / name stay locked because changing them mid-series would break
	 * cross-child reporting consistency and (for template) silently re-fire
	 * sends as the content-change hash would mismatch.
	 *
	 * When recurrence is being ENABLED on a sent campaign without a prior
	 * baseline (`recurring_last_sent_at` null), this also stamps the current
	 * template hash + finished_at so the sweep has something to compare
	 * against on its next interval check.
	 */
	private function save_recurrence(): void {
		// Nonce verified by caller (handle_actions).
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$id         = isset( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0;
		$recurrence = isset( $_POST['recurrence'] ) ? sanitize_key( wp_unslash( $_POST['recurrence'] ) ) : '';
		$time       = isset( $_POST['recurrence_time'] ) ? sanitize_text_field( wp_unslash( $_POST['recurrence_time'] ) ) : '';
		$day        = null;
		if ( in_array( $recurrence, array( Campaign::RECURRENCE_WEEKLY, Campaign::RECURRENCE_BIWEEKLY ), true ) && isset( $_POST['recurrence_weekday'] ) ) {
			$day = absint( wp_unslash( $_POST['recurrence_weekday'] ) );
		} elseif ( Campaign::RECURRENCE_MONTHLY === $recurrence && isset( $_POST['recurrence_monthday'] ) ) {
			$day = absint( wp_unslash( $_POST['recurrence_monthday'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$campaign = $id > 0 ? $this->campaigns->find( $id ) : null;
		if ( ! $campaign || ! $campaign->recurrence_can_be_edited() ) {
			$this->error( __( 'This campaign\'s recurrence cannot be edited.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . max( 0, $id ) ) );
			exit;
		}

		$normalized = in_array( $recurrence, Campaign::recurrences(), true ) ? $recurrence : null;

		// Enabling recurrence on a campaign without a stored scheduled_at
		// would leave the sweep with no fire time to align to. Block it and
		// nudge the user to edit the full campaign first. (Original drafts
		// always pass through save() which enforces the same rule.)
		if ( null !== $normalized && null === $campaign->scheduled_at ) {
			$this->error( __( 'This campaign has no Send time set, so a recurrence can\'t be attached. Recreate it as a fresh draft with a Send time, then enable recurrence.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . $id ) );
			exit;
		}
		[ $rule_changed, $rule_new ] = $this->recurrence_rule_flags();
		$update     = array(
			'recurrence'                     => $normalized,
			'recurrence_day'                 => $day,
			// "Recurrence rule" radio (mapped to the two stored flags).
			'send_only_if_changed'           => $rule_changed,
			'send_new_contacts_if_unchanged' => $rule_new,
		);

		// Let the fire time-of-day be tuned on a running series too: recompute
		// the scheduled_at baseline (its time-of-day is what the sweep fires on)
		// to the next matching occurrence at the chosen time.
		if ( null !== $normalized && preg_match( '/^\d{1,2}:\d{2}/', $time ) ) {
			$new_schedule = Campaign_Manager::next_occurrence_utc( $normalized, $day, $time );
			if ( $new_schedule ) {
				$update['scheduled_at'] = $new_schedule;
			}
		}

		if ( null === $normalized ) {
			// Stop: also clear the baseline so a future re-enable bootstraps
			// fresh (rather than comparing against a stale hash from a long-
			// ago send).
			$update['recurring_last_hash']    = null;
			$update['recurring_last_sent_at'] = null;
		} elseif ( null === $campaign->recurring_last_sent_at && Campaign::STATUS_SENT === $campaign->status ) {
			// Start / restart on a previously-sent campaign without a baseline.
			// Stamp the current rendered hash + the original send time so the
			// sweep treats "this is what we sent last" as the reference point.
			$hash = Campaign_Manager::compute_template_content_hash( $campaign->template_id );
			if ( '' !== $hash ) {
				$update['recurring_last_hash']    = $hash;
				$update['recurring_last_sent_at'] = $campaign->finished_at ?: current_time( 'mysql', true );
			}
		}

		$this->campaigns->update( $id, $update );

		if ( null === $normalized ) {
			$this->success( __( 'Recurrence stopped. No further sends will spawn from this campaign.', 'emerge-mail' ) );
		} elseif ( null === $campaign->recurrence ) {
			$this->success( __( 'Recurrence enabled. The sweep will spawn a fresh send the next time it fires on the configured day, if the template content has changed.', 'emerge-mail' ) );
		} else {
			$this->success( __( 'Recurrence updated.', 'emerge-mail' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . $id ) );
		exit;
	}

	public function render(): void {
		$id       = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$campaign = $id > 0 ? $this->campaigns->find( $id ) : null;

		// Which surface this edit screen is acting as. For an existing campaign
		// the campaign's own classification wins (a child issue belongs to the
		// Newsletters surface); for a new one it comes from the &type the "Add"
		// button carried (defaults to Broadcast).
		$is_child = $campaign && ! $campaign->is_recurring_parent();
		if ( $campaign ) {
			$type = ( $campaign->is_newsletter() || $is_child ) ? Campaign::TYPE_NEWSLETTER : Campaign::TYPE_BROADCAST;
		} else {
			$requested_type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( (string) $_GET['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$type           = Campaign::TYPE_NEWSLETTER === $requested_type ? Campaign::TYPE_NEWSLETTER : Campaign::TYPE_BROADCAST;
		}
		$is_newsletter = Campaign::TYPE_NEWSLETTER === $type;

		// Two faces of the newsletter parent, one URL:
		//   - Hub (default): a newsletter parent acts as a hub over its issues —
		//     recurrence config + the inline issues list, no per-issue stats.
		//   - Issue detail (&view=issue): the parent's *own* first send (issue #1)
		//     rendered like any issue — locked snapshot + Performance + Activity.
		// A child issue is always an issue-detail page.
		$parent_is_newsletter = $campaign && $campaign->is_newsletter();
		$view_as_issue        = isset( $_GET['view'] ) && 'issue' === sanitize_key( wp_unslash( (string) $_GET['view'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$is_hub               = $parent_is_newsletter && ! $view_as_issue;
		$as_issue             = $is_child || ( $parent_is_newsletter && $view_as_issue );

		// The cadence control is only meaningful when acting as the newsletter
		// hub — a brand-new newsletter, or an existing parent in hub view. A
		// child issue or the parent-as-issue view is a locked historical
		// snapshot, so showing a disabled cadence selector would just confuse.
		$show_cadence = $is_newsletter && ! $is_child && ! ( $parent_is_newsletter && $view_as_issue );

		$is_editable = ! $campaign || in_array( $campaign->status, array( Campaign::STATUS_DRAFT, Campaign::STATUS_SCHEDULED ), true );
		// Sent / sending / paused recurring parents stay editable for the
		// recurrence config alone — see Campaign::recurrence_can_be_edited().
		// Lets users tune cadence, switch day, or stop the series without
		// having to cancel and recreate. Suppressed in the parent-as-issue view,
		// where recurrence belongs to the hub, not this read-only issue page.
		$is_recurrence_editable     = $campaign && $campaign->recurrence_can_be_edited() && ! $as_issue;
		$recurrence_inputs_disabled = ! $is_editable && ! $is_recurrence_editable;
		$recurrence_only_mode       = ! $is_editable && $is_recurrence_editable;

		$templates_list = $this->templates->find_many(
			array(
				'status'   => array( 'publish', 'draft' ),
				'per_page' => 200,
			)
		);

		if ( $as_issue && $campaign ) {
			// Canonical 1-based issue number: parent's own send is #1, children
			// number from #2. Mirrors the inline issues list and {{issue_number}}.
			$issue_number = $is_child ? $this->campaigns->recurrence_issue_number( $campaign ) : 1;
			$heading      = 1 === $issue_number
				/* translators: %d: issue number (1 = the newsletter's original send). */
				? sprintf( __( 'Newsletter issue #%d · Original', 'emerge-mail' ), $issue_number )
				/* translators: %d: sequential issue number within the series. */
				: sprintf( __( 'Newsletter issue #%d', 'emerge-mail' ), $issue_number );
		} elseif ( $is_hub ) {
			$heading = __( 'Edit newsletter', 'emerge-mail' );
		} elseif ( $is_newsletter ) {
			$heading = $campaign ? __( 'Edit newsletter', 'emerge-mail' ) : __( 'Add newsletter', 'emerge-mail' );
		} else {
			$heading = $campaign ? __( 'Edit broadcast', 'emerge-mail' ) : __( 'Add broadcast', 'emerge-mail' );
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( $heading ) . '</h1>';

		// From an issue-detail page, offer a way back to the parent newsletter
		// hub (which holds the recurrence config and the full issues list).
		if ( $as_issue && $campaign ) {
			$hub_id = $is_child ? (int) $campaign->parent_campaign_id : (int) $campaign->id;
			printf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . $hub_id ) ),
				esc_html__( '← Back to newsletter', 'emerge-mail' )
			);
		}

		if ( $campaign ) {
			$this->render_status_banner( $campaign );
		}
		?>
		<form method="post">
			<?php wp_nonce_field( 'emerge_campaigns_save_campaign' ); ?>
			<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) ( $campaign->id ?? 0 ) ); ?>" />
			<input type="hidden" name="campaign_type" value="<?php echo esc_attr( $type ); ?>" />

			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><label for="name"><?php esc_html_e( 'Campaign name', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="text" id="name" name="name" required class="regular-text"
								value="<?php echo esc_attr( $campaign->name ?? '' ); ?>"
								<?php disabled( ! $is_editable ); ?> />
							<p class="description"><?php esc_html_e( 'Internal label, not shown to recipients.', 'emerge-mail' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="template_id"><?php esc_html_e( 'Template', 'emerge-mail' ); ?></label></th>
						<td>
							<select id="template_id" name="template_id" required <?php disabled( ! $is_editable ); ?>>
								<option value=""><?php esc_html_e( '— select —', 'emerge-mail' ); ?></option>
								<?php foreach ( $templates_list as $tpl ) : ?>
									<option value="<?php echo esc_attr( (string) $tpl->id ); ?>"
										<?php selected( (int) ( $campaign->template_id ?? 0 ), $tpl->id ); ?>>
										<?php echo esc_html( $tpl->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php
							printf(
								' <a href="%s">%s</a>',
								esc_url( admin_url( 'edit.php?post_type=' . Template_Post_Type::POST_TYPE ) ),
								esc_html__( 'Manage templates', 'emerge-mail' )
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="platform_segment"><?php esc_html_e( 'Audience', 'emerge-mail' ); ?></label></th>
						<td>
							<?php $this->render_audience_field( $campaign, $is_editable ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="from_name"><?php esc_html_e( 'From name (optional)', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="text" id="from_name" name="from_name" class="regular-text"
								value="<?php echo esc_attr( $campaign->from_name ?? '' ); ?>"
								placeholder="<?php echo esc_attr( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ); ?>"
								<?php disabled( ! $is_editable ); ?> />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="from_email"><?php esc_html_e( 'Reply-to email (optional)', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="email" id="from_email" name="from_email" class="regular-text"
								value="<?php echo esc_attr( $campaign->from_email ?? '' ); ?>"
								placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>"
								<?php disabled( ! $is_editable ); ?> />
							<p class="description"><?php esc_html_e( 'Campaigns go out from your Emerge sender’s address. Replies go to this address instead, when it’s set.', 'emerge-mail' ); ?></p>
						</td>
					</tr>
					<?php if ( ! $is_newsletter ) : // Broadcasts pick a one-off date+time; newsletters fold their time into Cadence below. ?>
					<tr>
						<th scope="row">
							<label for="scheduled_at"><?php esc_html_e( 'Send date, time (optional)', 'emerge-mail' ); ?></label>
						</th>
						<td>
							<input type="datetime-local" id="scheduled_at" name="scheduled_at"
								value="<?php echo esc_attr( $this->local_datetime_value( $campaign->scheduled_at ?? null ) ); ?>"
								<?php disabled( ! $is_editable ); ?> />
							<p class="description">
								<?php
								printf(
									/* translators: %s: WordPress-configured timezone, e.g. "Asia/Kolkata" or "UTC+5.5" */
									esc_html__( 'Interpreted in your WordPress timezone (%s — Settings → General → Timezone). Optional — leave blank and click "Send now" to start immediately, or pick a date and time and click "Save & schedule".', 'emerge-mail' ),
									'<code>' . esc_html( $this->timezone_label() ) . '</code>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html applied to timezone_label() above; only the <code> wrapper is raw markup.
								);
								?>
							</p>
						</td>
					</tr>
					<?php endif; ?>
					<?php if ( $show_cadence ) : // Cadence defines a newsletter; broadcasts never recur, so this row is hidden there. ?>
					<tr>
						<th scope="row"><label for="recurrence"><?php esc_html_e( 'Cadence', 'emerge-mail' ); ?></label></th>
						<td>
							<?php
							$current_recurrence = (string) ( $campaign->recurrence ?? '' );
							// A brand-new newsletter defaults to an actual cadence — a
							// newsletter that never recurs is just a broadcast.
							if ( ! $campaign && $is_newsletter ) {
								$current_recurrence = Campaign::RECURRENCE_WEEKLY;
							}
							$current_day        = $campaign->recurrence_day ?? null;
							// Defaults when the user has just switched recurrence type and
							// hasn't picked a day yet: today's weekday for weekly, today's
							// day-of-month for monthly. Computed in the WP timezone so it
							// matches what the user expects to see "right now".
							$now_local       = new \DateTimeImmutable( 'now', wp_timezone() );
							$default_weekday = (int) $now_local->format( 'w' );
							$default_monthday = (int) $now_local->format( 'j' );
							?>
							<?php
							$weekday_value = ( in_array( $current_recurrence, array( Campaign::RECURRENCE_WEEKLY, Campaign::RECURRENCE_BIWEEKLY ), true ) && null !== $current_day )
								? (int) $current_day
								: $default_weekday;
							$monthday_value = ( Campaign::RECURRENCE_MONTHLY === $current_recurrence && null !== $current_day )
								? (int) $current_day
								: $default_monthday;
							?>
							<select id="recurrence" name="recurrence" <?php disabled( $recurrence_inputs_disabled ); ?>>
								<option value="" <?php selected( $current_recurrence, '' ); ?>>
									<?php esc_html_e( 'Paused — stop sending new issues', 'emerge-mail' ); ?>
								</option>
								<option value="<?php echo esc_attr( Campaign::RECURRENCE_DAILY ); ?>" <?php selected( $current_recurrence, Campaign::RECURRENCE_DAILY ); ?>>
									<?php esc_html_e( 'Daily — resend if content changes', 'emerge-mail' ); ?>
								</option>
								<option value="<?php echo esc_attr( Campaign::RECURRENCE_WEEKLY ); ?>" <?php selected( $current_recurrence, Campaign::RECURRENCE_WEEKLY ); ?>>
									<?php esc_html_e( 'Weekly — resend if content changes', 'emerge-mail' ); ?>
								</option>
								<option value="<?php echo esc_attr( Campaign::RECURRENCE_BIWEEKLY ); ?>" <?php selected( $current_recurrence, Campaign::RECURRENCE_BIWEEKLY ); ?>>
									<?php esc_html_e( 'Bi-weekly (every 2 weeks) — resend if content changes', 'emerge-mail' ); ?>
								</option>
								<option value="<?php echo esc_attr( Campaign::RECURRENCE_MONTHLY ); ?>" <?php selected( $current_recurrence, Campaign::RECURRENCE_MONTHLY ); ?>>
									<?php esc_html_e( 'Monthly — resend if content changes', 'emerge-mail' ); ?>
								</option>
							</select>
							<span class="emerge-recurrence-weekday" style="margin-left:8px; <?php echo in_array( $current_recurrence, array( Campaign::RECURRENCE_WEEKLY, Campaign::RECURRENCE_BIWEEKLY ), true ) ? '' : 'display:none;'; ?>">
								<label for="recurrence_weekday" class="screen-reader-text"><?php esc_html_e( 'Day of week', 'emerge-mail' ); ?></label>
								<select id="recurrence_weekday" name="recurrence_weekday" <?php disabled( $recurrence_inputs_disabled ); ?>>
									<?php foreach ( Campaign::weekday_labels() as $day_index => $day_label ) : ?>
										<option value="<?php echo esc_attr( (string) $day_index ); ?>" <?php selected( $weekday_value, $day_index ); ?>>
											<?php echo esc_html( $day_label ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</span>
							<span class="emerge-recurrence-monthday" style="margin-left:8px; <?php echo Campaign::RECURRENCE_MONTHLY === $current_recurrence ? '' : 'display:none;'; ?>">
								<label for="recurrence_monthday" class="screen-reader-text"><?php esc_html_e( 'Day of month', 'emerge-mail' ); ?></label>
								<select id="recurrence_monthday" name="recurrence_monthday" <?php disabled( $recurrence_inputs_disabled ); ?>>
									<?php for ( $d = 1; $d <= 31; $d++ ) : ?>
										<option value="<?php echo esc_attr( (string) $d ); ?>" <?php selected( $monthday_value, $d ); ?>>
											<?php echo esc_html( (string) $d ); ?>
										</option>
									<?php endfor; ?>
								</select>
							</span>
							<span style="margin-left:8px;">
								<?php esc_html_e( 'at', 'emerge-mail' ); ?>
								<label for="recurrence_time" class="screen-reader-text"><?php esc_html_e( 'Time of day', 'emerge-mail' ); ?></label>
								<?php $recurrence_time_value = $this->local_time_value( $campaign->scheduled_at ?? null ); ?>
								<input type="time" id="recurrence_time" name="recurrence_time"
									value="<?php echo esc_attr( '' !== $recurrence_time_value ? $recurrence_time_value : '09:00' ); ?>"
									<?php disabled( $recurrence_inputs_disabled ); ?>
									<?php echo $show_cadence ? 'required' : ''; ?> />
							</span>
							<p class="description">
								<?php
								printf(
									/* translators: %s: WordPress-configured timezone, e.g. "Asia/Kolkata" or "UTC+5.5" */
									esc_html__( 'Each issue goes out at this time (%s — your WordPress timezone) on the cadence above. Ideal for newsletters built from dynamic content (e.g. a Query Loop of latest posts). Choose "Paused" above to stop sending new issues without losing the series.', 'emerge-mail' ),
									'<code>' . esc_html( $this->timezone_label() ) . '</code>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html applied to timezone_label() above; only the <code> wrapper is raw markup.
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Recurrence rule', 'emerge-mail' ); ?></th>
						<td>
							<?php
							// !send_only_if_changed → always; otherwise → changed (default).
							$rule  = $campaign && ! $campaign->send_only_if_changed ? 'always' : 'changed';
							$rules = array(
								'changed' => __( 'Send only when the content has changed since the last issue (skip unchanged occurrences).', 'emerge-mail' ),
								'always'  => __( 'Send on every scheduled occurrence, even when the content hasn\'t changed.', 'emerge-mail' ),
							);
							foreach ( $rules as $value => $label ) :
								?>
								<label style="display:block; margin-bottom:6px;">
									<input type="radio" name="recurrence_rule" value="<?php echo esc_attr( $value ); ?>" <?php checked( $rule, $value ); ?> <?php disabled( $recurrence_inputs_disabled ); ?> />
									<?php echo esc_html( $label ); ?>
								</label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'On each scheduled run the template is re-rendered and compared to the last issue; this rule decides whether an unchanged one still goes out.', 'emerge-mail' ); ?></p>
						</td>
					</tr>
					<?php endif; ?>
				</tbody>
			</table>

			<?php
			// Recurrence UI sync (show the right day selector, toggle Send
			// time required). Enqueued from a file rather than inlined so
			// WordPress can defer / cache / minify it via the standard
			// asset pipeline.
			wp_enqueue_script(
				'emerge-campaigns-campaign-edit',
				EMERGE_CAMPAIGNS_URL . 'assets/js/admin-campaign-edit.js',
				array(),
				EMERGE_CAMPAIGNS_VERSION,
				true
			);
			?>

			<?php if ( $is_editable ) : ?>
				<p>
					<button type="submit" name="send_action" value="save" class="button">
						<?php esc_html_e( 'Save draft', 'emerge-mail' ); ?>
					</button>
					<button type="submit" name="send_action" value="schedule" class="button button-secondary">
						<?php esc_html_e( 'Save &amp; schedule', 'emerge-mail' ); ?>
					</button>
					<button type="submit" name="send_action" value="send_now" class="button button-primary" data-emerge-confirm="<?php esc_attr_e( 'Start sending this campaign now? This cannot be undone (only paused or cancelled).', 'emerge-mail' ); ?>">
						<?php esc_html_e( 'Send now', 'emerge-mail' ); ?>
					</button>
				</p>
				<input type="hidden" name="emerge_campaigns_save_campaign" value="1" />
			<?php elseif ( $recurrence_only_mode ) : ?>
				<p class="description">
					<?php esc_html_e( 'This campaign has already started — the template, audience, and from fields are locked. The recurrence config can still be tuned (cadence, send day, or stop the series entirely).', 'emerge-mail' ); ?>
				</p>
				<p>
					<?php wp_nonce_field( 'emerge_campaigns_save_recurrence', '_emerge_campaigns_recurrence_nonce' ); ?>
					<button type="submit" name="emerge_campaigns_save_recurrence" value="1" class="button button-primary">
						<?php esc_html_e( 'Save recurrence', 'emerge-mail' ); ?>
					</button>
				</p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'This campaign has already started — fields are locked. Use the actions on the campaigns list to pause, resume, or cancel.', 'emerge-mail' ); ?></p>
			<?php endif; ?>
		</form>

		<?php if ( $campaign && $campaign->template_id > 0 ) : ?>
			<?php $this->render_test_send_section( $campaign ); ?>
		<?php endif; ?>

		<?php
		$has_send_activity = $campaign && in_array( $campaign->status, array( Campaign::STATUS_SENDING, Campaign::STATUS_PAUSED, Campaign::STATUS_SENT, Campaign::STATUS_FAILED ), true );
		?>

		<?php if ( $is_hub && $campaign ) : // Newsletter hub: after the preview, the inline issues list is the whole story. ?>
			<?php $this->render_issues_list_section( $campaign ); ?>
		<?php elseif ( $has_send_activity ) : // Issue detail / broadcast: performance + per-recipient activity tabs. ?>
			<?php $this->render_stats_section( $campaign ); ?>
			<?php
			// Sent through Emerge: the per-recipient lists live on its page in
			// Emerge (linked from the summary). Campaigns sent from this site
			// before Emerge keep their own lists here.
			if ( '' === $campaign->current_platform_id() ) {
				$this->render_activity_section( $campaign );
			}
			?>
		<?php endif; ?>
		<?php
		echo '</div>';
	}

	private function render_test_send_section( Campaign $campaign ): void {
		$default_recipient = (string) get_option( 'admin_email' );
		?>
		<h2 style="margin-top:32px;"><?php esc_html_e( 'Send to self (preview)', 'emerge-mail' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Sends a one-off rendering of this campaign to any address — last-mile QA before launch. Uses placeholder merge values.', 'emerge-mail' ); ?></p>
		<form method="post" style="margin-bottom: 24px;">
			<?php wp_nonce_field( 'emerge_campaigns_test_campaign' ); ?>
			<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $campaign->id ); ?>" />
			<input type="email" name="test_recipient" required
				value="<?php echo esc_attr( $default_recipient ); ?>"
				class="regular-text" placeholder="<?php esc_attr_e( 'recipient@example.com', 'emerge-mail' ); ?>" />
			<button type="submit" name="emerge_campaigns_test_campaign" value="1" class="button button-secondary">
				<?php esc_html_e( 'Send test', 'emerge-mail' ); ?>
			</button>
		</form>
		<?php
	}

	/**
	 * The campaign's summary. Sent through Emerge, the numbers are Emerge's
	 * and each links to the matching list on the campaign's page in Emerge,
	 * which owns the per-recipient detail.
	 */
	private function render_stats_section( Campaign $campaign ): void {
		$s   = $this->stats->for_campaign( $campaign->id );
		$url = (string) $s['url'];
		$in  = static function ( string $status = '' ) use ( $url ): string {
			if ( '' === $url ) {
				return '';
			}
			return sprintf(
				' &nbsp;<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
				esc_url( '' !== $status ? add_query_arg( 'status', $status, $url ) : $url ),
				esc_html__( 'View in Emerge ↗', 'emerge-mail' )
			);
		};
		$bounces = $s['via_emerge'] ? (int) $s['bounced'] : $this->bounces->count_by_campaign( $campaign->id );
		$rows    = array(
			array( __( 'Sent', 'emerge-mail' ), sprintf( /* translators: 1: sent, 2: total recipients */ __( '%1$s of %2$s', 'emerge-mail' ), number_format_i18n( $s['sent'] ), number_format_i18n( $s['total'] ) ), '' ),
		);
		if ( $s['queued'] > 0 ) {
			$rows[] = array( __( 'Waiting to send', 'emerge-mail' ), number_format_i18n( $s['queued'] ), 'queued' );
		}
		$rows[] = array( __( 'Opened', 'emerge-mail' ), sprintf( '%s · %s%%', number_format_i18n( $s['unique_opens'] ), number_format_i18n( $s['open_rate'], 1 ) ), $s['via_emerge'] ? 'all' : '' );
		$rows[] = array( __( 'Clicked', 'emerge-mail' ), sprintf( '%s · %s%%', number_format_i18n( $s['unique_clicks'] ), number_format_i18n( $s['click_rate'], 1 ) ), $s['via_emerge'] ? 'all' : '' );
		$rows[] = array( __( 'Bounced', 'emerge-mail' ), number_format_i18n( $bounces ), $bounces > 0 ? 'bounced' : '' );
		if ( $s['complained'] > 0 ) {
			$rows[] = array( __( 'Marked as spam', 'emerge-mail' ), number_format_i18n( $s['complained'] ), 'complained' );
		}
		$rows[] = array( __( 'Not sent', 'emerge-mail' ), number_format_i18n( $s['failed'] ), '' );
		if ( ! $campaign->has_emerge_audience() ) {
			$rows[] = array( __( 'Unsubscribed', 'emerge-mail' ), number_format_i18n( $s['unique_unsubscribes'] ), '' );
		}
		?>
		<h2 style="margin-top:32px;"><?php esc_html_e( 'Performance', 'emerge-mail' ); ?></h2>
		<table class="widefat striped" style="max-width:780px;">
			<tbody>
				<?php foreach ( $rows as [ $label, $value, $status ] ) : ?>
					<tr>
						<th scope="row" style="width:200px;"><?php echo esc_html( $label ); ?></th>
						<td>
							<strong><?php echo esc_html( $value ); ?></strong>
							<?php
							if ( '' !== $status && $s['via_emerge'] ) {
								echo $in( 'all' === $status ? '' : $status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from esc_url / esc_html above.
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description">
			<?php
			if ( $s['via_emerge'] ) {
				printf(
					/* translators: %s: link to the campaign in Emerge */
					esc_html__( 'Live from Emerge, which sends the campaign and records who opened, clicked and bounced — %s for every recipient’s status.', 'emerge-mail' ),
					'<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'open it in Emerge', 'emerge-mail' ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url / esc_html applied.
				);
			} elseif ( '' !== $campaign->current_platform_id() ) {
				esc_html_e( 'Couldn’t reach Emerge just now, so these are this site’s own numbers: how many it handed to Emerge. Reload in a minute to try again.', 'emerge-mail' );
			} else {
				esc_html_e( 'Opens are counted from a tracking image, so email apps that block images don’t register them.', 'emerge-mail' );
			}
			?>
		</p>
		<?php
	}

	/**
	 * The newsletter hub's inline issues list — the parent's own send (issue #1)
	 * plus every recurring child, immutable log-style. Replaces the old
	 * standalone Issues page: reached simply by opening the newsletter. Also
	 * surfaces the series-level opt-out total (a hub-level metric that has no
	 * per-issue home), distinct from the per-issue one-click unsubscribes shown
	 * in each issue's Activity tab.
	 */
	private function render_issues_list_section( Campaign $campaign ): void {
		$series_unsubs = $this->unsubscribes->count_unsubscribed( $campaign->id );

		$list_table = new Newsletter_Issues_List_Table( $campaign->id );
		$list_table->prepare_items();
		?>
		<h2 style="margin-top:32px;"><?php esc_html_e( 'Issues', 'emerge-mail' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Every send in this series — the original and each recurring issue. Sent issues are an immutable log; open one for its performance and activity.', 'emerge-mail' ); ?>
			<?php if ( $series_unsubs > 0 ) : ?>
				<br />
				<?php
				printf(
					/* translators: %s: number of contacts who opted out of the whole series. */
					esc_html__( 'Series unsubscribes: %s — contacts who opted out of this recurring series. They remain on your list but are excluded from every future run.', 'emerge-mail' ),
					'<strong>' . esc_html( number_format_i18n( $series_unsubs ) ) . '</strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html applied to the count; only the <strong> wrapper is raw markup.
				);
				?>
			<?php endif; ?>
		</p>
		<?php
		$list_table->display();
	}

	/**
	 * The Audience field: an Emerge segment, or every subscribed contact in
	 * Emerge — Emerge picks the recipients when the campaign goes out. A
	 * campaign sent before audiences moved to Emerge shows its local segment.
	 */
	private function render_audience_field( ?Campaign $campaign, bool $is_editable ): void {
		if ( $campaign && ! $campaign->has_emerge_audience() && ! $is_editable ) {
			$local = Segment::ID_ALL_CONTACTS === $campaign->segment_id ? null : $this->segments->find( $campaign->segment_id );
			echo esc_html( $local ? $local->name : __( 'All contacts', 'emerge-mail' ) );
			echo ' <span class="description">' . esc_html__( '(this site’s own segment)', 'emerge-mail' ) . '</span>';
			return;
		}

		Emerge_Audience_Field::render( $campaign ? (string) $campaign->platform_segment : '', $is_editable );
	}

	/**
	 * Per-recipient Activity for a campaign sent from this site before
	 * Emerge — Failed, Bounces, Opens, Clicks and Unsubscribes, from this
	 * site's own records. (Campaigns sent through Emerge link to its lists
	 * instead.)
	 *
	 * Tabs are toggled client-side (admin-campaign-edit.js); every pane is
	 * rendered up front, each capped at 100 newest rows.
	 */
	private function render_activity_section( Campaign $campaign ): void {
		$s            = $this->stats->for_campaign( $campaign->id );
		$failures     = $this->sends->find_failures( $campaign->id, 100 );
		$opens        = $this->events->find_by_campaign( $campaign->id, Event::TYPE_OPEN, 100 );
		$clicks       = $this->events->find_by_campaign( $campaign->id, Event::TYPE_CLICK, 100 );
		// Unsubscribes are collapsed to unique recipients (a recipient can fire
		// the event more than once) — each person once (latest), matching the
		// Performance table.
		$unsubscribes = $this->events->find_unique_recipients_by_campaign( $campaign->id, Event::TYPE_UNSUBSCRIBE, 100 );
		$bounce_rows  = $this->bounces->find_by_campaign( $campaign->id, 100 );
		$bounce_count = $this->bounces->count_by_campaign( $campaign->id );

		$tabs = array(
			'failed'       => sprintf( /* translators: %s: count */ __( 'Failed (%s)', 'emerge-mail' ), number_format_i18n( $s['failed'] ) ),
			'bounces'      => sprintf( /* translators: %s: count */ __( 'Bounces (%s)', 'emerge-mail' ), number_format_i18n( $bounce_count ) ),
			'opens'        => sprintf( /* translators: %s: count */ __( 'Opens (%s)', 'emerge-mail' ), number_format_i18n( $s['opens'] ) ),
			'clicks'       => sprintf( /* translators: %s: count */ __( 'Clicks (%s)', 'emerge-mail' ), number_format_i18n( $s['clicks'] ) ),
			'unsubscribes' => sprintf( /* translators: %s: count */ __( 'Unsubscribes (%s)', 'emerge-mail' ), number_format_i18n( $s['unique_unsubscribes'] ) ),
		);
		?>
		<h2 style="margin-top:32px;"><?php esc_html_e( 'Activity', 'emerge-mail' ); ?></h2>
		<nav class="nav-tab-wrapper emerge-activity-tabs">
			<?php $first = true; ?>
			<?php foreach ( $tabs as $key => $label ) : ?>
				<a href="#" class="nav-tab<?php echo $first ? ' nav-tab-active' : ''; ?>" data-emerge-tab="<?php echo esc_attr( $key ); ?>">
					<?php echo esc_html( $label ); ?>
				</a>
				<?php $first = false; ?>
			<?php endforeach; ?>
		</nav>

		<div class="emerge-activity-pane" data-emerge-pane="failed">
			<?php $this->render_failed_pane( $campaign, $failures ); ?>
		</div>
		<div class="emerge-activity-pane" data-emerge-pane="bounces" hidden>
			<?php $this->render_bounce_table( $bounce_rows ); ?>
		</div>
		<div class="emerge-activity-pane" data-emerge-pane="opens" hidden>
			<?php
			$this->render_event_table(
				$opens,
				array( 'recipient' => __( 'Recipient', 'emerge-mail' ), 'occurred_at' => __( 'Opened', 'emerge-mail' ), 'user_agent' => __( 'Client', 'emerge-mail' ) ),
				__( 'No opens recorded.', 'emerge-mail' )
			);
			?>
		</div>
		<div class="emerge-activity-pane" data-emerge-pane="clicks" hidden>
			<?php
			$this->render_event_table(
				$clicks,
				array( 'recipient' => __( 'Recipient', 'emerge-mail' ), 'occurred_at' => __( 'Clicked', 'emerge-mail' ), 'url' => __( 'Link', 'emerge-mail' ) ),
				__( 'No clicks recorded.', 'emerge-mail' )
			);
			?>
		</div>
		<div class="emerge-activity-pane" data-emerge-pane="unsubscribes" hidden>
			<?php
			$this->render_event_table(
				$unsubscribes,
				array( 'recipient' => __( 'Recipient', 'emerge-mail' ), 'occurred_at' => __( 'Unsubscribed', 'emerge-mail' ) ),
				__( 'No one-click unsubscribes recorded for this issue.', 'emerge-mail' )
			);
			?>
		</div>
		<p class="description" style="margin-top:12px;">
			<?php esc_html_e( 'Each list shows up to the 100 most recent, newest first.', 'emerge-mail' ); ?>
		</p>
		<?php
	}

	/**
	 * The Bounces tab body: per-recipient bounce log for this issue — recipient,
	 * type (hard / soft / complaint), and when it was recorded (Bounce_Listener).
	 *
	 * @param array<int, array{email:string, type:string, reason:?string, occurred_at:?string}> $rows
	 */
	private function render_bounce_table( array $rows ): void {
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'No bounces recorded for this issue.', 'emerge-mail' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Recipient', 'emerge-mail' ); ?></th>
					<th><?php esc_html_e( 'Type', 'emerge-mail' ); ?></th>
					<th><?php esc_html_e( 'Bounced', 'emerge-mail' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['email'] ?: '—' ); ?></td>
						<td>
							<?php echo esc_html( ucfirst( $row['type'] ?: '—' ) ); ?>
							<?php if ( ! empty( $row['reason'] ) ) : ?>
								<br /><span class="description"><?php echo esc_html( $row['reason'] ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $row['occurred_at'] ?? '—' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * The Failed tab body: who wasn't sent to, and why.
	 *
	 * @param array<int, array{email: string, error: string, sent_at: ?string}> $failures
	 */
	private function render_failed_pane( Campaign $campaign, array $failures ): void {
		if ( empty( $failures ) ) {
			echo '<p>' . esc_html__( 'No failed sends.', 'emerge-mail' ) . '</p>';
			return;
		}
		?>
		<p class="description">
			<?php
			printf(
				/* translators: %s: error reason codes */
				esc_html__( 'The error column is the recorded reason — common reasons: %s.', 'emerge-mail' ),
				'<code>contact_unsubscribed</code>, <code>contact_missing</code>, <code>invalid_email</code>, <code>platform_skipped</code>, <code>delivery_unknown</code>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static list of literal <code>-wrapped reason codes, no dynamic data.
			);
			?>
		</p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Recipient', 'emerge-mail' ); ?></th>
					<th><?php esc_html_e( 'Error', 'emerge-mail' ); ?></th>
					<th><?php esc_html_e( 'Attempted', 'emerge-mail' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $failures as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['email'] ?: '—' ); ?></td>
						<td><code><?php echo esc_html( $row['error'] ?: '—' ); ?></code></td>
						<td><?php echo esc_html( $row['sent_at'] ?? '—' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Generic per-recipient event table for the Opens / Clicks / Unsubscribes
	 * tabs. $columns maps a field key (recipient|occurred_at|url|user_agent) to
	 * its header label, in display order.
	 *
	 * @param array<int, array{email: string, url: ?string, user_agent: ?string, occurred_at: ?string}> $rows
	 * @param array<string, string>                                                                      $columns
	 */
	private function render_event_table( array $rows, array $columns, string $empty_message ): void {
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html( $empty_message ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<?php foreach ( $columns as $label ) : ?>
						<th><?php echo esc_html( $label ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<?php foreach ( array_keys( $columns ) as $field ) : ?>
							<td>
								<?php
								switch ( $field ) {
									case 'recipient':
										echo esc_html( $row['email'] ?: '—' );
										break;
									case 'url':
										echo '' !== (string) ( $row['url'] ?? '' )
											? '<code>' . esc_html( (string) $row['url'] ) . '</code>'
											: '—';
										break;
									case 'user_agent':
										echo esc_html( ( $row['user_agent'] ?? '' ) ?: '—' );
										break;
									case 'occurred_at':
									default:
										echo esc_html( ( $row['occurred_at'] ?? '' ) ?: '—' );
										break;
								}
								?>
							</td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * The campaign's status — Emerge's own once the campaign is handed over
	 * (sending at the workspace's speed, held, paused or sent) — with its
	 * progress, why Emerge paused it, and pause / resume.
	 */
	private function render_status_banner( Campaign $campaign ): void {
		$view   = Platform_Status::for_campaign( $campaign );
		$status = Platform_Status::display_status( $campaign, $view );
		$class  = match ( $status ) {
			Campaign::STATUS_SENDING, Campaign::STATUS_PAUSED => 'notice notice-warning',
			Campaign::STATUS_FAILED                           => 'notice notice-error',
			Campaign::STATUS_SENT                             => 'notice notice-success',
			default                                           => 'notice notice-info',
		};

		$parts = array();
		if ( null !== $view ) {
			$parts[] = sprintf(
				/* translators: 1: sent, 2: total recipients */
				__( '%1$s of %2$s sent', 'emerge-mail' ),
				number_format_i18n( $view['sent'] ),
				number_format_i18n( $view['total'] )
			);
			if ( $view['queued'] > 0 ) {
				/* translators: %s: recipients still to send */
				$parts[] = sprintf( __( '%s waiting', 'emerge-mail' ), number_format_i18n( $view['queued'] ) );
			}
			if ( $view['bounced'] > 0 ) {
				/* translators: %s: bounced recipients */
				$parts[] = sprintf( __( '%s bounced', 'emerge-mail' ), number_format_i18n( $view['bounced'] ) );
			}
		} elseif ( Platform_Status::STATUS_HANDED_OVER === $status ) {
			$parts[] = sprintf(
				/* translators: %s: recipients handed to Emerge */
				__( '%s handed to Emerge', 'emerge-mail' ),
				number_format_i18n( $campaign->sent_count )
			);
		} elseif ( 0 !== $campaign->total_count ) {
			// Still being handed over (or sent before Emerge): this site's count.
			// Opt-outs are split from the failed count so an unsubscribe doesn't
			// read as a delivery failure.
			$unsubscribed = $campaign->failed_count > 0 ? $this->sends->count_failures( $campaign->id, 'contact_unsubscribed' ) : 0;
			$parts[]      = sprintf(
				/* translators: 1: sent, 2: total, 3: unsubscribed, 4: failed */
				__( '%1$d / %2$d sent · %3$d unsubscribed · %4$d failed', 'emerge-mail' ),
				$campaign->sent_count,
				$campaign->total_count,
				$unsubscribed,
				max( 0, $campaign->failed_count - $unsubscribed )
			);
		}

		$note = '';
		if ( Platform_Status::STATUS_HANDED_OVER === $status ) {
			$note = __( 'This campaign is with Emerge, but its live status couldn’t be loaded just now. Reload in a minute to try again.', 'emerge-mail' );
		} elseif ( null !== $view && Campaign::STATUS_SENDING === $status ) {
			$note = __( 'Emerge is sending it at your workspace’s sending speed.', 'emerge-mail' );
		} elseif ( null !== $view && Campaign::STATUS_PAUSED === $status ) {
			$note = '' !== $view['paused_reason']
				/* translators: %s: why Emerge paused the campaign */
				? sprintf( __( 'Paused by Emerge: %s', 'emerge-mail' ), $view['paused_reason'] )
				: __( 'Paused in Emerge.', 'emerge-mail' );
		} elseif ( null !== $view && Campaign::STATUS_SCHEDULED === $status && null !== $view['scheduled_at'] ) {
			$when = strtotime( (string) $view['scheduled_at'] );
			/* translators: %s: date and time */
			$note = $when ? sprintf( __( 'Emerge sends it on %s.', 'emerge-mail' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $when ) ) : '';
		}

		$actions = array();
		if ( null !== $view && in_array( $status, array( Campaign::STATUS_SENDING, Campaign::STATUS_SCHEDULED, Campaign::STATUS_PAUSED ), true ) ) {
			$action    = Campaign::STATUS_PAUSED === $status ? 'resume' : 'pause';
			$actions[] = sprintf(
				'<a href="%s" class="button button-small">%s</a>',
				esc_url(
					wp_nonce_url(
						admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CAMPAIGN_EDIT . '&id=' . $campaign->id . '&emerge_campaigns_action=' . $action . '&campaign=' . $campaign->id ),
						'emerge_campaigns_action_' . $action . '_' . $campaign->id
					)
				),
				'resume' === $action ? esc_html__( 'Resume', 'emerge-mail' ) : esc_html__( 'Pause', 'emerge-mail' )
			);
		}
		if ( null !== $view && '' !== $view['url'] ) {
			$actions[] = sprintf(
				'<a href="%s" class="button button-small" target="_blank" rel="noopener noreferrer">%s</a>',
				esc_url( $view['url'] ),
				esc_html__( 'View in Emerge ↗', 'emerge-mail' )
			);
		}

		printf(
			'<div class="%1$s"><p><strong>%2$s</strong>%3$s%4$s</p>%5$s</div>',
			esc_attr( $class ),
			esc_html( sprintf( /* translators: %s: status */ __( 'Status: %s', 'emerge-mail' ), Platform_Status::label( $status ) ) ),
			$parts ? ' &nbsp; · &nbsp; ' . esc_html( implode( ' · ', $parts ) ) : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inline.
			'' !== $note ? '<br />' . esc_html( $note ) : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inline.
			$actions ? '<p>' . implode( ' ', $actions ) . '</p>' : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each action escaped above.
		);
	}

	/**
	 * Converts a stored UTC MySQL datetime back to the format expected by
	 * <input type="datetime-local">, in the WordPress-configured timezone.
	 * Round-trips cleanly with the parsing in save().
	 */
	private function local_datetime_value( ?string $mysql ): string {
		if ( ! $mysql ) {
			return '';
		}
		try {
			$utc = new \DateTimeImmutable( $mysql, new \DateTimeZone( 'UTC' ) );
		} catch ( \Throwable $e ) {
			return '';
		}
		return $utc->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i' );
	}

	/**
	 * The WP-timezone time-of-day (H:i) of a stored UTC datetime, for the
	 * newsletter Cadence time picker. Empty when unset.
	 */
	private function local_time_value( ?string $mysql ): string {
		if ( ! $mysql ) {
			return '';
		}
		try {
			$utc = new \DateTimeImmutable( $mysql, new \DateTimeZone( 'UTC' ) );
		} catch ( \Throwable $e ) {
			return '';
		}
		return $utc->setTimezone( wp_timezone() )->format( 'H:i' );
	}

	/**
	 * Human-friendly WordPress timezone label — the named zone, or a "UTC±X"
	 * fallback for sites configured with a bare offset. Raw (unescaped) —
	 * callers escape at output.
	 */
	private function timezone_label(): string {
		$tz_label = wp_timezone()->getName();
		if ( '' === $tz_label || preg_match( '/^[+-]?\d/', $tz_label ) ) {
			$gmt_off  = (float) get_option( 'gmt_offset', 0 );
			$tz_label = sprintf( 'UTC%s%g', $gmt_off >= 0 ? '+' : '', $gmt_off );
		}
		return $tz_label;
	}

	private function success( string $msg ): void {
		set_transient( 'emerge_campaigns_success', $msg, 30 );
	}

	private function error( string $msg ): void {
		set_transient( 'emerge_campaigns_error', $msg, 30 );
	}
}
