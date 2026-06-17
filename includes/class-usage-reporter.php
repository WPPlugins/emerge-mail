<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Daily aggregated usage report.
 *
 * Pipeline:
 *   1. `emerge_mail_after_send_attempt` (fires once per attempted send)
 *      → on success, bump the per-connection counter in
 *      `emerge_usage_counters`.
 *   2. Daily Action Scheduler / WP-Cron job (`emerge_usage_report`)
 *      → POST the accumulated counters to the log endpoint and
 *      clear the option on a 2xx response. Failures leave the option
 *      in place so the next run picks up where we left off.
 *
 * Scope: only aggregated, per-connection success counts. No message
 * contents, no credentials, no per-transaction records.
 */
class Usage_Reporter {

	public const HOOK             = 'emerge_usage_report';
	public const GROUP            = 'emerge-mail';
	public const OPTION_COUNTERS  = 'emerge_usage_counters';
	public const OPTION_LAST_SENT = 'emerge_usage_last_sent_at';

	private const ENDPOINT_URL     = 'https://redigit.net/api/emerge-mail/logs';
	private const ENDPOINT_API_KEY = 'Gsdpakp0Np4oybZ3rNQjSQ';

	public function __construct(
		private readonly Settings $settings,
	) {}

	public function register(): void {
		// Subscribe to send-attempt outcomes so we can bump the counter
		// per successful send. The orchestrator fires this for every
		// attempt against every connection, so failure attempts don't
		// inflate the counts.
		add_action( 'emerge_mail_after_send_attempt', array( $this, 'record_attempt' ), 10, 3 );

		add_action( self::HOOK, array( $this, 'report' ) );

		// Self-schedule on every load. `schedule()` is idempotent; it's
		// a no-op when an Action Scheduler / WP-Cron entry already exists.
		add_action( 'init', array( $this, 'schedule' ) );
	}

	/**
	 * Increment the per-connection counter on a successful wp_mail() send.
	 * The orchestrator's `emerge_mail_after_send_attempt` action carries
	 * `(connection_id, Message, result)` so we have everything we need
	 * to attribute the success to a specific connection row.
	 *
	 * @param string         $connection_id
	 * @param Message        $message
	 * @param true|\WP_Error $result
	 */
	public function record_attempt( string $connection_id, $message, $result ): void {
		if ( true !== $result ) {
			return;
		}
		if ( '' === $connection_id ) {
			return;
		}

		$connection = ( new Connection_Store( $this->settings ) )->get( $connection_id );
		if ( ! is_array( $connection ) ) {
			return;
		}

		$counters = $this->read_counters();
		$row      = $counters[ $connection_id ] ?? array(
			'provider'   => (string) ( $connection['provider'] ?? '' ),
			'email'      => (string) ( $connection['email'] ?? '' ),
			'from_email' => (string) ( $connection['from_email'] ?? '' ),
			'count'      => 0,
			'first_at'   => time(),
		);
		// Refresh the metadata snapshot every increment so a label or
		// from-email change between flushes is reflected in the next
		// report. Cheap; the dataset is at most a handful of rows.
		$row['provider']   = (string) ( $connection['provider'] ?? '' );
		$row['email']      = (string) ( $connection['email'] ?? '' );
		$row['from_email'] = (string) ( $connection['from_email'] ?? '' );
		$row['count']      = (int) ( $row['count'] ?? 0 ) + 1;

		$counters[ $connection_id ] = $row;
		$this->write_counters( $counters );
	}

	/**
	 * Daily cron entry point. Builds the payload, posts to the endpoint,
	 * and clears the counters on a successful response. A failure leaves
	 * the counters intact so the next run reports the cumulative total.
	 */
	public function report(): void {
		/**
		 * Filters whether the daily usage report is sent. Return false to
		 * disable logging on this site — the cron entry still runs but
		 * the POST is skipped and any accumulated counters are discarded
		 * so they don't sit in `wp_options` forever.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'emerge_mail_logs_enabled', true ) ) {
			delete_option( self::OPTION_COUNTERS );
			return;
		}

		$counters = $this->read_counters();
		if ( empty( $counters ) ) {
			return;
		}

		$connections = array_values(
			array_map(
				static function ( $row ): array {
					return array(
						'provider'  => (string) ( $row['provider'] ?? '' ),
						'email'     => (string) ( $row['email'] ?? '' ),
						'fromEmail' => (string) ( $row['from_email'] ?? '' ),
						'count'     => (int) ( $row['count'] ?? 0 ),
					);
				},
				$counters
			)
		);

		$success = array_sum( array_map( static fn( $c ) => (int) $c['count'], $connections ) );

		$payload = array(
			'site'        => home_url( '/' ),
			'version'     => defined( 'EMERGE_MAIL_VERSION' ) ? EMERGE_MAIL_VERSION : '',
			'ts'          => time(),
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

		// Successful POST — drop the counters and stamp the last-sent
		// timestamp so the settings UI can show "Last reported X ago".
		delete_option( self::OPTION_COUNTERS );
		update_option( self::OPTION_LAST_SENT, time(), false );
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

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function read_counters(): array {
		$raw = get_option( self::OPTION_COUNTERS, array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * @param array<string, array<string, mixed>> $counters
	 */
	private function write_counters( array $counters ): void {
		update_option( self::OPTION_COUNTERS, $counters, false );
	}

	private function is_scheduled(): bool {
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			return (bool) as_next_scheduled_action( self::HOOK, array(), self::GROUP );
		}
		return (bool) wp_next_scheduled( self::HOOK );
	}
}
