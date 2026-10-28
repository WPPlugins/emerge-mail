<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Brings back what Emerge recorded (app/api/wp/v1/changes):
 *  - bounces and complaints of mail this site sent through it — each goes
 *    through Webhook_Controller::record_bounce(), so it lands in the Activity
 *    Log against the original send and fires `emerge_mail_bounce_received`
 *    (with the send's client_ref) exactly like a provider webhook bounce;
 *  - contacts that stopped being subscribed on Emerge (unsubscribed from a
 *    campaign, bounced, complained) — fired as
 *    `emerge_mail_contact_status_changed` so local contact lists can follow;
 *    Emerge is the master copy of who may be emailed.
 *
 * Runs every few minutes, only while the site is connected to Emerge.
 */
class Platform_Sync {

	public const HOOK          = 'emerge_mail_platform_sync';
	public const OPTION_CURSOR = 'emerge_mail_platform_cursor';
	private const SCHEDULE     = 'emerge_mail_ten_minutes';
	// Pages per run — a backlog drains over a few runs instead of one long request.
	private const MAX_PAGES    = 5;

	public function __construct(
		private readonly Platform $platform,
		private readonly Webhook_Controller $webhooks,
	) {}

	public function register(): void {
		add_filter( 'cron_schedules', array( $this, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 10 minutes is intended.
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'schedule' ) );
	}

	/**
	 * @param array<string, array{interval: int, display: string}> $schedules
	 * @return array<string, array{interval: int, display: string}>
	 */
	public function add_schedule( array $schedules ): array {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 10 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 10 minutes (Emerge Mail)', 'emerge-mail' ),
		);
		return $schedules;
	}

	/** Keeps the job scheduled exactly while the site is connected. */
	public function schedule(): void {
		$scheduled = wp_next_scheduled( self::HOOK );
		if ( $this->platform->is_linked() && ! $scheduled ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		} elseif ( ! $this->platform->is_linked() && $scheduled ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	public function run(): void {
		if ( ! $this->platform->is_linked() ) {
			return;
		}
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$cursor  = (string) get_option( self::OPTION_CURSOR, '' );
			$changes = $this->platform->changes( $cursor );
			if ( is_wp_error( $changes ) ) {
				return; // Try again next run; the cursor hasn't moved.
			}

			foreach ( (array) ( $changes['bounces'] ?? array() ) as $bounce ) {
				if ( ! is_array( $bounce ) ) {
					continue;
				}
				$disposition = (string) ( $bounce['disposition'] ?? '' );
				$this->webhooks->record_bounce(
					Platform::CONNECTION_ID,
					array(
						'email'       => (string) ( $bounce['email'] ?? '' ),
						'disposition' => $disposition,
						'message_id'  => (string) ( $bounce['messageId'] ?? '' ),
						'reason'      => (string) ( $bounce['reason'] ?? '' ),
						'event'       => 'emerge/' . $disposition,
						// Emerge only reports bounces of this site's own email
						// and keeps its details (a sent row isn't logged here).
						'subject'     => (string) ( $bounce['subject'] ?? '' ),
						'client_ref'  => (string) ( $bounce['ref'] ?? '' ),
						'verified'    => true,
					)
				);
			}

			// Bounces of campaign email (sent by Emerge, so not in the Activity
			// Log): handed to the newsletters module's bounce pipeline, which
			// updates the contact, runs the opt-in user cleanup and logs it
			// against the issue. Campaign ids are `campaign-<id>-<round>`.
			foreach ( (array) ( $changes['campaignBounces'] ?? array() ) as $bounce ) {
				if ( ! is_array( $bounce ) || empty( $bounce['email'] ) ) {
					continue;
				}
				$campaign_id = preg_match( '/^campaign-(\d+)-/', (string) ( $bounce['campaign'] ?? '' ), $m ) ? (int) $m[1] : 0;
				$at          = strtotime( (string) ( $bounce['at'] ?? '' ) );
				/** Documented in Emerge\Campaigns\Listeners\Bounce_Listener::record(). */
				do_action(
					'emerge_campaigns_record_bounce',
					array(
						'email'       => sanitize_email( (string) $bounce['email'] ),
						'type'        => sanitize_key( (string) ( $bounce['disposition'] ?? '' ) ),
						'reason'      => (string) ( $bounce['reason'] ?? '' ),
						'campaign_id' => $campaign_id,
						'occurred_at' => $at ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $at ) ) : '',
						'source'      => 'emerge',
					)
				);
			}

			foreach ( (array) ( $changes['contacts'] ?? array() ) as $contact ) {
				if ( ! is_array( $contact ) || empty( $contact['email'] ) ) {
					continue;
				}
				/**
				 * Fires when Emerge reports a contact is no longer subscribed.
				 *
				 * @param string $email  The contact's address.
				 * @param string $status `unsubscribed`, `bounced` or `complained`.
				 * @param string $at     When it changed on Emerge (ISO 8601).
				 */
				do_action(
					'emerge_mail_contact_status_changed',
					sanitize_email( (string) $contact['email'] ),
					sanitize_key( (string) ( $contact['status'] ?? '' ) ),
					(string) ( $contact['at'] ?? '' )
				);
			}

			$next = (string) ( $changes['cursor'] ?? '' );
			if ( '' !== $next ) {
				update_option( self::OPTION_CURSOR, $next, false );
			}
			if ( empty( $changes['more'] ) ) {
				return;
			}
		}
	}
}
