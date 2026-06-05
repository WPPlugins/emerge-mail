<?php

namespace Emerge_Mail\Pro;

use Emerge_Mail\Log_Store;
use Emerge_Mail\Message;

defined( 'ABSPATH' ) || exit;

/**
 * Subscribes to `emerge_mail_after_send_attempt` and writes a row to the
 * event log for every failed send. The Bounce_Classifier decides whether
 * each failure is a provider-side `send.error.*` or a recipient-side
 * `send.bounce.*`.
 *
 * Successful sends are not logged (V1 keeps the log table focused on
 * problems, not full send history). A separate "send log" feature can be
 * added later if we want full per-message tracking.
 */
class Send_Error_Logger {

	public function __construct(
		private readonly Log_Store $log_store,
		private readonly Bounce_Classifier $classifier,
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
		if ( true === $result || ! is_wp_error( $result ) ) {
			return;
		}

		[ $type, $severity ] = $this->classifier->classify( $result );

		$to_email = '';
		if ( ! empty( $message->to ) && is_array( $message->to[0] ?? null ) ) {
			$to_email = (string) ( $message->to[0]['email'] ?? '' );
		}

		$context = array(
			'error_code'    => (string) $result->get_error_code(),
			'error_message' => (string) $result->get_error_message(),
		);
		// Preserve provider-side data if the WP_Error carries any. Stored
		// as JSON in the `context` column for later inspection.
		$data = $result->get_error_data();
		if ( null !== $data ) {
			$context['data'] = $data;
		}

		$this->log_store->record(
			$type,
			$to_email,
			$message->subject,
			$context,
			$severity,
			'' !== $connection_id ? $connection_id : null,
			null
		);
	}
}
