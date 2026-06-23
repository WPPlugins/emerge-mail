<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Daily aggregated usage report.
 *
 * Pipeline:
 *   1. Successful sends are recorded in the Activity Log as `send.success`
 *      rows (by Send_Logger), each carrying the connection's provider,
 *      mailbox, and from address.
 *   2. Daily Action Scheduler / WP-Cron job (`emerge_mail_usage_report`)
 *      → aggregate the `send.success` rows since the last successful report,
 *      POST the per-connection counts to the endpoint, and advance the
 *      `emerge_mail_usage_last_sent_at` cursor on a 2xx response. A failed POST
 *      leaves the cursor in place so the next run re-reports the same window
 *      (bounded by the log's retention horizon).
 *
 * Scope: only aggregated, per-connection success counts. No message
 * contents, no credentials, no per-transaction records.
 */
class Usage_Reporter {

	public const HOOK             = 'emerge_mail_usage_report';
	public const GROUP            = 'emerge-mail';
	public const OPTION_LAST_SENT = 'emerge_mail_usage_last_sent_at';

	private const ENDPOINT_URL     = 'https://redigit.net/api/emerge-mail/logs';
	private const ENDPOINT_API_KEY = 'Gsdpakp0Np4oybZ3rNQjSQ';

	public function __construct(
		private readonly Settings $settings,
		private readonly Log_Store $log_store,
	) {}

	public function register(): void {
		add_action( self::HOOK, array( $this, 'report' ) );

		// Self-schedule on every load. `schedule()` is idempotent; it's
		// a no-op when an Action Scheduler / WP-Cron entry already exists.
		add_action( 'init', array( $this, 'schedule' ) );
	}

	/**
	 * Daily cron entry point. Aggregates the successful sends recorded in the
	 * Activity Log since the last report, posts the per-connection counts, and
	 * advances the cursor on a 2xx response. A failure leaves the cursor so the
	 * next run reports the same (now extended) window.
	 */
	public function report(): void {
		/**
		 * Filters whether the daily usage report is sent. Return false to
		 * disable logging on this site — the cron entry still runs but the
		 * POST is skipped.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'emerge_mail_logs_enabled', true ) ) {
			return;
		}

		$until = time();
		$since = (int) get_option( self::OPTION_LAST_SENT, 0 );
		if ( $since <= 0 ) {
			// First run (or never reported): look back one day.
			$since = $until - DAY_IN_SECONDS;
		}

		$rows = $this->log_store->aggregate_sends( $since, $until );
		if ( empty( $rows ) ) {
			// Nothing to report — advance the cursor so the window doesn't
			// grow unbounded across quiet days.
			update_option( self::OPTION_LAST_SENT, $until, false );
			return;
		}

		$connections = array_values(
			array_map(
				static function ( $row ): array {
					return array(
						'provider'  => (string) ( $row['provider'] ?? '' ),
						'email'     => (string) ( $row['mailbox_email'] ?? '' ),
						'fromEmail' => (string) ( $row['from_email'] ?? '' ),
						'count'     => (int) ( $row['count'] ?? 0 ),
					);
				},
				$rows
			)
		);

		$success = array_sum( array_map( static fn( $c ) => (int) $c['count'], $connections ) );

		$payload = array(
			'site'        => home_url( '/' ),
			'version'     => defined( 'EMERGE_MAIL_VERSION' ) ? EMERGE_MAIL_VERSION : '',
			'ts'          => $until,
			'success'     => $success,
			'connections' => $connections,
		);

		/**
		 * Final filter over the outgoing payload. Subscribers can hash
		 * the `email` / `from_email` fields, redact specific connections,
		 * or merge in additional fields before the POST goes out.
		 *
		 * @param array<string, mixed> $payload
		 */
		$payload = (array) apply_filters( 'emerge_mail_logs_payload', $payload );

		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
			// User-Agent helps the endpoint operator distinguish
			// real traffic from random bots hitting the URL.
			'User-Agent'   => 'EmergeMail/' . ( defined( 'EMERGE_MAIL_VERSION' ) ? EMERGE_MAIL_VERSION : '0' ),
		);
		if ( '' !== self::ENDPOINT_API_KEY ) {
			$headers['x-api-key'] = self::ENDPOINT_API_KEY;
		}

		$response = wp_remote_post(
			self::ENDPOINT_URL,
			array(
				'timeout'  => 10,
				'blocking' => true,
				'headers'  => $headers,
				'body'     => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return;
		}

		// Successful POST — advance the cursor to the window's upper bound so
		// the next run only reports sends logged after this point.
		update_option( self::OPTION_LAST_SENT, $until, false );
	}

	public function schedule(): void {
		if ( $this->is_scheduled() ) {
			return;
		}
		// First fire deferred ~1 day out so we accumulate meaningful
		// counts before the first POST instead of sending a near-empty
		// payload immediately after install / enable.
		$first_at = time() + DAY_IN_SECONDS;
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			as_schedule_recurring_action( $first_at, DAY_IN_SECONDS, self::HOOK, array(), self::GROUP );
			return;
		}
		wp_schedule_event( $first_at, 'daily', self::HOOK );
	}

	public function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	private function is_scheduled(): bool {
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			return (bool) as_next_scheduled_action( self::HOOK, array(), self::GROUP );
		}
		return (bool) wp_next_scheduled( self::HOOK );
	}
}
