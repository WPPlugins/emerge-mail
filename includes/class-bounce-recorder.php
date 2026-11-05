<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Records a bounce or complaint Emerge reported for this site's email
 * (Platform_Sync): an Activity Log row, the `emerge_mail_bounce_received`
 * action (with the send's client_ref) for downstream consumers, and — for a
 * soft bounce — the repeated-soft-bounce check.
 *
 * Emerge only reports bounces of email this site sent through it, so each
 * one is the site's own; it keeps the subject and the caller's reference.
 */
class Bounce_Recorder {

	public function __construct(
		private readonly Log_Store $log_store,
		private readonly Soft_Bounce_Promoter $promoter,
	) {}

	/**
	 * @param array{email?: string, disposition?: string, message_id?: string, reason?: string, subject?: string, client_ref?: string} $event
	 */
	public function record( array $event ): bool {
		$disposition = (string) ( $event['disposition'] ?? '' );
		$email       = sanitize_email( (string) ( $event['email'] ?? '' ) );
		if ( '' === $email || ! in_array( $disposition, array( 'hard', 'soft', 'complaint' ), true ) ) {
			return false;
		}

		$provider   = Platform::CONNECTION_ID;
		$message_id = (string) ( $event['message_id'] ?? '' );
		$reason     = (string) ( $event['reason'] ?? '' );
		$subject    = (string) ( $event['subject'] ?? '' );
		$client_ref = (string) ( $event['client_ref'] ?? '' );
		$type       = match ( $disposition ) {
			'soft'      => Send_Event_Types::BOUNCE_SOFT,
			'complaint' => Send_Event_Types::BOUNCE_COMPLAINT,
			default     => Send_Event_Types::BOUNCE_HARD,
		};

		$context = array(
			'disposition'    => $disposition,
			'provider_event' => 'emerge/' . $disposition,
			'correlated'     => true,
		);
		if ( '' !== $reason ) {
			$context['reason'] = $reason;
		}

		$this->log_store->record(
			$type,
			$email,
			$subject,
			$context,
			Send_Event_Types::severity_for( $type ),
			null,
			'' !== $message_id ? $message_id : null,
			$provider
		);

		Bounce_Event::dispatch(
			array(
				'email'         => $email,
				'disposition'   => $disposition,
				'type'          => $type,
				'provider'      => $provider,
				'message_id'    => $message_id,
				'client_ref'    => $client_ref,
				'subject'       => $subject,
				'mailbox'       => '',
				'from'          => '',
				'reason'        => $reason,
				'connection_id' => null,
				'event'         => 'emerge/' . $disposition,
				'source'        => 'webhook',
				'correlated'    => true,
			)
		);

		// A soft bounce may tip this recipient over the repeated-soft
		// threshold into a synthetic hard bounce.
		if ( 'soft' === $disposition ) {
			$this->promoter->maybe_promote(
				array(
					'email'         => $email,
					'subject'       => $subject,
					'provider'      => $provider,
					'mailbox'       => '',
					'from'          => '',
					'connection_id' => null,
					'client_ref'    => $client_ref,
				)
			);
		}

		return true;
	}
}
