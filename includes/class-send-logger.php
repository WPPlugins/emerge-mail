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
		private readonly Soft_Bounce_Promoter $promoter,
	) {}

	public function register(): void {
		add_action( 'emerge_mail_after_send_attempt', array( $this, 'on_attempt' ), 10, 5 );
	}

	/**
	 * @param string         $connection_id Mailbox used for this attempt (may be '').
	 * @param Message        $message       Composed message.
	 * @param true|\WP_Error $result        Outcome.
	 * @param string         $message_id    Provider message id on success ('' otherwise).
	 */
	public function on_attempt( string $connection_id, Message $message, $result, string $message_id = '', string $sent_from = '' ): void {
		$is_success = ( true === $result );
		if ( ! $is_success && ! is_wp_error( $result ) ) {
			return;
		}

		// Email Emerge delivered is listed in Emerge (Messages) — the log here
		// keeps what only this site knows: errors, fallbacks, suppressions.
		if ( $is_success && Platform::CONNECTION_ID === $connection_id ) {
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
		if ( Platform::CONNECTION_ID === $connection_id ) {
			// Emerge isn't a stored connection; the platform reports which of
			// the account's senders it used.
			$provider = Platform::CONNECTION_ID;
			$mailbox  = $sent_from;
			$from     = $sent_from;
		} elseif ( '' !== $connection_id ) {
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

		// Caller-supplied correlation token (X-Emerge-Mail-Ref / Message-ID), if
		// any. Stored on the row so an async webhook bounce can echo it back to
		// the consumer after correlating to this send by provider message id.
		$client_ref = $message->client_ref();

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
		if ( '' !== $client_ref ) {
			$context['client_ref'] = $client_ref;
		}

		$this->log_store->record(
			$type,
			$to_email,
			$message->subject,
			$context,
			$severity,
			'' !== $connection_id ? $connection_id : null,
			// Provider message id — stored (not shown as a column) so a future
			// webhook receiver can map async bounce/complaint events back to
			// this row by the id the provider assigned at send time.
			'' !== $message_id ? $message_id : null,
			$provider,
			$mailbox,
			$from
		);

		// A synchronous recipient bounce (the provider rejected the address at
		// send time) is still a bounce — broadcast it through the same action as
		// async webhook bounces so consumers handle both identically. Provider-
		// side transport errors (`send.error.*`) are not recipient bounces and
		// are deliberately excluded.
		if ( ! $is_success && str_starts_with( $type, 'send.bounce.' ) ) {
			$disposition = self::disposition_for( $type );
			Bounce_Event::dispatch(
				array(
					'email'         => $to_email,
					'disposition'   => $disposition,
					'type'          => $type,
					'provider'      => $provider,
					'message_id'    => $message_id,
					'client_ref'    => $client_ref,
					'subject'       => $message->subject,
					'mailbox'       => $mailbox,
					'from'          => $from,
					'reason'        => (string) $result->get_error_message(),
					'connection_id' => '' !== $connection_id ? $connection_id : null,
					'event'         => (string) $result->get_error_code(),
					'source'        => 'send',
					'correlated'    => '' !== $connection_id,
				)
			);

			// A soft bounce may be the one that tips this recipient over the
			// repeated-soft threshold into a synthetic hard bounce.
			if ( 'soft' === $disposition ) {
				$this->promoter->maybe_promote(
					array(
						'email'         => $to_email,
						'subject'       => $message->subject,
						'provider'      => $provider,
						'mailbox'       => $mailbox,
						'from'          => $from,
						'connection_id' => '' !== $connection_id ? $connection_id : null,
						'client_ref'    => $client_ref,
					)
				);
			}
		}
	}

	/**
	 * Map an event-log bounce type to its coarse disposition. The classifier
	 * may return granular subtypes (e.g. `send.bounce.hard.user_unknown`), so
	 * match by prefix rather than exact constant.
	 */
	private static function disposition_for( string $type ): string {
		if ( Send_Event_Types::BOUNCE_COMPLAINT === $type ) {
			return 'complaint';
		}
		if ( str_starts_with( $type, 'send.bounce.hard' ) ) {
			return 'hard';
		}
		if ( str_starts_with( $type, 'send.bounce.soft' ) ) {
			return 'soft';
		}
		return '';
	}
}
