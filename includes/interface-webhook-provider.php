<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by API-key providers that can report delivery failures back to
 * us via an inbound webhook (SendGrid, Mailgun, Brevo). OAuth providers
 * (Gmail / Microsoft), SMTP, and SES are out of scope — they either deliver
 * bounces as DSN messages into the mailbox or use a different (SNS) channel.
 *
 * The Webhook_Controller calls parse_webhook() with the raw REST request and
 * normalizes whatever provider-specific shape it returns into Activity Log
 * bounce rows + the `emerge_mail_bounce_received` action.
 */
interface Webhook_Provider_Interface {

	/**
	 * Translate a provider's inbound webhook request into a normalized list of
	 * bounce/complaint events. Non-bounce events (delivered, opened, etc.) are
	 * dropped — return only actionable failures.
	 *
	 * @return array<int, array{
	 *     email: string,
	 *     disposition: string,
	 *     message_id: string,
	 *     reason: string,
	 *     event: string
	 * }> Each `disposition` is one of 'hard', 'soft', or 'complaint'.
	 */
	public function parse_webhook( \WP_REST_Request $request ): array;
}
