<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Single emit-point for the bounce/complaint action.
 *
 * Bounces reach Emerge Mail two ways — synchronously, when a provider rejects a
 * recipient at send time (classified by {@see Send_Logger}), and asynchronously,
 * when a provider posts a later bounce/complaint to the webhook endpoint
 * ({@see Webhook_Controller}). Routing both through here guarantees downstream
 * consumers always receive the *same* payload shape no matter which path the
 * bounce took, and gives the action a single, documented contract.
 */
final class Bounce_Event {

	/**
	 * Action fired for every recipient bounce or spam complaint.
	 */
	public const ACTION = 'emerge_mail_bounce_received';

	/**
	 * Normalize the supplied data into the canonical payload and fire the
	 * action. Missing keys default to '' (or null for connection_id), so both
	 * call sites can pass only what they know.
	 *
	 * @param array{
	 *     email?: string,
	 *     disposition?: string,
	 *     type?: string,
	 *     provider?: string,
	 *     message_id?: string,
	 *     client_ref?: string,
	 *     subject?: string,
	 *     mailbox?: string,
	 *     from?: string,
	 *     reason?: string,
	 *     connection_id?: ?string,
	 *     event?: string,
	 *     source?: string,
	 *     correlated?: bool
	 * } $data
	 */
	public static function dispatch( array $data ): void {
		$connection_id = isset( $data['connection_id'] ) && '' !== (string) $data['connection_id']
			? (string) $data['connection_id']
			: null;

		/**
		 * Fires when a recipient bounce or spam complaint is recorded — both
		 * synchronous rejections (detected at send) and asynchronous provider
		 * webhooks/SNS notifications come through here with an identical shape.
		 *
		 * Downstream consumers (list hygiene, auto-suppression, CRM sync) can
		 * act on the failed recipient. To map the event back to your own send,
		 * set an `X-Emerge-Mail-Ref` (or `Message-ID`) header on the original
		 * wp_mail() call and read it back here as `client_ref`.
		 *
		 * @param array{
		 *     email: string,         Recipient that bounced / complained.
		 *     disposition: string,   'hard' | 'soft' | 'complaint'.
		 *     type: string,          Event-log type, e.g. 'send.bounce.hard'.
		 *     provider: string,      Provider slug (gmail, sendgrid, ...).
		 *     message_id: string,    Provider's own message id (best-effort).
		 *     client_ref: string,    Caller's correlation token, echoed verbatim ('' if none).
		 *     subject: string,       Original subject, where known.
		 *     mailbox: string,       Sending mailbox address, where known.
		 *     from: string,          Effective From address, where known.
		 *     reason: string,        Provider diagnostic / reason text.
		 *     connection_id: ?string Connection the send used, or null.
		 *     event: string,         Provider's raw event name.
		 *     source: string,        'webhook' (async) | 'send' (synchronous) | 'promotion' (derived from repeated soft bounces).
		 *     correlated: bool       Whether the bounce was tied back to a known send.
		 * } $bounce
		 */
		do_action(
			self::ACTION, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::ACTION is 'emerge_mail_bounce_received'.
			array(
				'email'         => (string) ( $data['email'] ?? '' ),
				'disposition'   => (string) ( $data['disposition'] ?? '' ),
				'type'          => (string) ( $data['type'] ?? '' ),
				'provider'      => (string) ( $data['provider'] ?? '' ),
				'message_id'    => (string) ( $data['message_id'] ?? '' ),
				'client_ref'    => (string) ( $data['client_ref'] ?? '' ),
				'subject'       => (string) ( $data['subject'] ?? '' ),
				'mailbox'       => (string) ( $data['mailbox'] ?? '' ),
				'from'          => (string) ( $data['from'] ?? '' ),
				'reason'        => (string) ( $data['reason'] ?? '' ),
				'connection_id' => $connection_id,
				'event'         => (string) ( $data['event'] ?? '' ),
				'source'        => (string) ( $data['source'] ?? '' ),
				'correlated'    => (bool) ( $data['correlated'] ?? false ),
			)
		);
	}
}
