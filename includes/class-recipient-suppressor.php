<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Opt-in delivery suppression.
 *
 * Once an address has a recorded hard bounce or spam complaint, continuing to
 * mail it just produces more failures (and, for complaints, hurts sender
 * reputation). When enabled, this blocks the send on the spot and surfaces a
 * clear error so the calling code can tell the user to use a different address.
 *
 * The list is derived live from the Activity Log — the same `send.bounce.*`
 * rows recorded by {@see Send_Logger} and {@see Webhook_Controller} — so there's
 * no second store to keep in sync. Enforcement is entirely local: the check is a
 * single indexed query on the log table, never a remote lookup. Because the log
 * is pruned on the retention horizon (10 days by default), suppression is
 * self-expiring: a hard-bounced address is retried once its bounce row ages out,
 * and re-suppressed if it bounces again.
 */
class Recipient_Suppressor {

	public const ERROR_CODE = 'emerge_mail_recipient_suppressed';

	public function __construct(
		private readonly Settings $settings,
		private readonly Log_Store $log_store,
	) {}

	public function is_active(): bool {
		return $this->settings->is_bounce_suppression_enabled();
	}

	/**
	 * Whether $email currently has a suppressing bounce on record. Always false
	 * when the feature is off.
	 */
	public function is_suppressed( string $email ): bool {
		if ( ! $this->is_active() ) {
			return false;
		}
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return false;
		}
		return $this->log_store->email_has_bounce( $email, $this->bounce_types() );
	}

	/**
	 * The first To recipient on the suppression list, or '' if none are. Only
	 * To recipients are checked — the transactional, one-recipient case this
	 * feature targets — so a stray Cc never blocks an otherwise-fine send.
	 *
	 * @param array<int, array{email?: string}|string> $recipients
	 */
	public function first_suppressed( array $recipients ): string {
		if ( ! $this->is_active() ) {
			return '';
		}
		foreach ( $recipients as $recipient ) {
			$email = is_array( $recipient ) ? (string) ( $recipient['email'] ?? '' ) : (string) $recipient;
			if ( '' !== $email && $this->is_suppressed( $email ) ) {
				return $email;
			}
		}
		return '';
	}

	/**
	 * User-facing message shown / returned when a send is blocked.
	 */
	public function message( string $email ): string {
		$default = __( "We're having trouble delivering email to this address. Please use a different email address.", 'emerge-mail' );

		/**
		 * Filters the message surfaced when a send is blocked because the
		 * recipient has a recorded hard bounce or complaint.
		 *
		 * @param string $message Default message.
		 * @param string $email   The suppressed recipient address.
		 */
		return (string) apply_filters( 'emerge_mail_suppressed_recipient_message', $default, $email );
	}

	/**
	 * Event-log type prefixes that count as "stop sending here".
	 *
	 * Hard bounces and complaints only by default. Soft bounces are transient
	 * (full mailbox, greylisting, a momentary provider issue); suppressing on
	 * them would permanently lock out addresses that are actually deliverable —
	 * and block their password-reset mail. Add `send.bounce.soft` through the
	 * filter only if you accept that trade-off.
	 *
	 * @return array<int, string>
	 */
	private function bounce_types(): array {
		/**
		 * Filters which bounce types suppress future delivery to an address.
		 * Values are matched as `type` prefixes against the event log.
		 *
		 * @param array<int, string> $types Default: hard bounces and complaints.
		 */
		$types = apply_filters(
			'emerge_mail_suppression_bounce_types',
			array( Send_Event_Types::BOUNCE_HARD, Send_Event_Types::BOUNCE_COMPLAINT )
		);
		return is_array( $types ) ? array_values( array_filter( array_map( 'strval', $types ) ) ) : array();
	}
}
