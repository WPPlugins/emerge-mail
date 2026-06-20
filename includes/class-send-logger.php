<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Subscribes to `emerge_mail_after_send_attempt` and writes an event-log row
 * for every send attempt against a connection:
 *
 *   - Successful deliveries are logged as `send.success` (severity info).
 *   - Failures are classified by Bounce_Classifier into a provider-side
 *     `send.error.*` or a recipient-side `send.bounce.*`.
 *
 * The connection's provider, mailbox address, and From address are
 * denormalized onto each row so the Activity Log is self-contained — the
 * screen can display and filter by provider without joining the connection
 * store, and the row survives even if the connection is later deleted.
 */
class Send_Logger {

	public function __construct(
		private readonly Log_Store $log_store,
		private readonly Bounce_Classifier $classifier,
		private readonly Connection_Store $connections,
	) {}

	public function register(): void {
		add_action( 'emerge_mail_after_send_attempt', array( $this, 'on_attempt' ), 10, 3 );
	}

	/**
	 * @param string         $connection_id Mailbox used for this attempt (may be '').
	 * @param Message        $message       Composed message.
	 * @param true|\WP_Error $result        Outcome.
	 */
	public function on_attempt( string $connection_id, Message $message, $result ): void {
		$is_success = ( true === $result );
		if ( ! $is_success && ! is_wp_error( $result ) ) {
			return;
		}

		// Logging every successful send is high volume on busy sites. Let
		// them opt out while still capturing errors and bounces.
		if ( $is_success && ! apply_filters( 'emerge_mail_log_sends', true ) ) {
			return;
		}

		$to_email = '';
		if ( ! empty( $message->to ) && is_array( $message->to[0] ?? null ) ) {
			$to_email = (string) ( $message->to[0]['email'] ?? '' );
		}

		// Denormalize the connection's identity so each row stands alone.
		$provider = '';
		$mailbox  = '';
		$from     = '';
		if ( '' !== $connection_id ) {
			$conn = $this->connections->get( $connection_id );
			if ( is_array( $conn ) ) {
				$provider = (string) ( $conn['provider'] ?? '' );
				$mailbox  = (string) ( $conn['email'] ?? '' );
				$from     = (string) ( $conn['from_email'] ?? '' );
				if ( '' === $from ) {
					// No per-connection override — the mailbox address is the
					// effective From.
					$from = $mailbox;
				}
			}
		}

		if ( $is_success ) {
			$type     = Send_Event_Types::SENT;
			$severity = Log_Store::SEVERITY_INFO;
			$context  = array();
		} else {
			[ $type, $severity ] = $this->classifier->classify( $result );
			$context             = array(
				'error_code'    => (string) $result->get_error_code(),
				'error_message' => (string) $result->get_error_message(),
			);
			// Preserve provider-side data if the WP_Error carries any.
			$data = $result->get_error_data();
			if ( null !== $data ) {
				$context['data'] = $data;
			}
		}

		$this->log_store->record(
			$type,
			$to_email,
			$message->subject,
			$context,
			$severity,
			'' !== $connection_id ? $connection_id : null,
			null,
			$provider,
			$mailbox,
			$from
		);
	}
}
