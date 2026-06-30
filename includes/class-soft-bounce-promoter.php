<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Promotes a recipient that keeps soft-bouncing to a hard bounce.
 *
 * A soft bounce is transient (mailbox full, greylisting, temporary deferral),
 * so a single one must never suppress an address. But an address that soft-
 * bounces over and over with no successful delivery in between is effectively
 * dead: continuing to send wastes attempts and erodes sender reputation. Once
 * the consecutive-soft streak reaches the threshold, this records a synthetic
 * hard bounce (`send.bounce.hard.repeated_soft`) so it folds into the same
 * suppression + reporting machinery as any provider-reported hard bounce.
 *
 * "Consecutive" is the crux: the streak is counted since the recipient's last
 * `send.success` (see {@see Log_Store::consecutive_soft_count()}), so any
 * delivery resets it. A flaky-but-valid mailbox that mostly receives mail
 * never trips the threshold; only a persistently failing address does — which
 * keeps a temporarily-full inbox from locking a real user out of, say, a
 * password-reset email.
 */
class Soft_Bounce_Promoter {

	/**
	 * Consecutive soft bounces, with no delivery in between, at which a
	 * recipient is treated as hard-bounced. Conservative by design: the cost of
	 * a false promotion (a real user suppressed) outweighs a few extra attempts
	 * to a dead address. Tunable via `emerge_mail_soft_bounce_promotion_threshold`.
	 */
	public const DEFAULT_THRESHOLD = 5;

	public function __construct(
		private readonly Log_Store $log_store,
	) {}

	/**
	 * Given a soft bounce was just recorded for the supplied recipient, promote
	 * the address to a hard bounce when its consecutive-soft streak reaches the
	 * threshold. No-op when promotion is disabled, the streak is short, or the
	 * address already carries a hard bounce / complaint. Returns true when a
	 * promotion was recorded.
	 *
	 * @param array{
	 *     email?: string,
	 *     subject?: string,
	 *     provider?: string,
	 *     mailbox?: string,
	 *     from?: string,
	 *     connection_id?: ?string,
	 *     client_ref?: string
	 * } $context Inherited from the triggering soft bounce.
	 */
	public function maybe_promote( array $context ): bool {
		$email = sanitize_email( (string) ( $context['email'] ?? '' ) );
		if ( '' === $email ) {
			return false;
		}

		/**
		 * Number of consecutive soft bounces (with no successful delivery in
		 * between) at which a recipient is promoted to a hard bounce. Return 0
		 * (or less) to disable soft-to-hard promotion entirely.
		 *
		 * @param int    $threshold Default 5.
		 * @param string $email     Recipient under evaluation.
		 */
		$threshold = (int) apply_filters( 'emerge_mail_soft_bounce_promotion_threshold', self::DEFAULT_THRESHOLD, $email );
		if ( $threshold <= 0 ) {
			return false;
		}

		// Already hard / complained: nothing to promote, and this stops a fresh
		// hard row being written on every soft bounce once past the threshold.
		if ( $this->log_store->email_has_bounce( $email, array( Send_Event_Types::BOUNCE_HARD, Send_Event_Types::BOUNCE_COMPLAINT ) ) ) {
			return false;
		}

		$count = $this->log_store->consecutive_soft_count( $email );
		if ( $count < $threshold ) {
			return false;
		}

		$reason = sprintf(
			/* translators: %d: number of consecutive soft bounces. */
			__( 'Promoted to a hard bounce after %d consecutive soft bounces with no successful delivery in between.', 'emerge-mail' ),
			$count
		);

		$subject       = (string) ( $context['subject'] ?? '' );
		$provider      = (string) ( $context['provider'] ?? '' );
		$mailbox       = (string) ( $context['mailbox'] ?? '' );
		$from          = (string) ( $context['from'] ?? '' );
		$client_ref    = (string) ( $context['client_ref'] ?? '' );
		$connection_id = isset( $context['connection_id'] ) && '' !== (string) $context['connection_id']
			? (string) $context['connection_id']
			: null;

		$this->log_store->record(
			Send_Event_Types::BOUNCE_HARD_REPEATED_SOFT,
			$email,
			$subject,
			array(
				'disposition' => 'hard',
				'reason'      => $reason,
				'soft_count'  => $count,
				'promoted'    => true,
			),
			Log_Store::SEVERITY_ERROR,
			$connection_id,
			null,
			$provider,
			$mailbox,
			$from
		);

		// Broadcast through the shared dispatcher so a promotion delivers the
		// same payload shape as a provider-reported hard bounce. `source` is
		// 'promotion' so consumers can tell it's derived rather than directly
		// reported.
		Bounce_Event::dispatch(
			array(
				'email'         => $email,
				'disposition'   => 'hard',
				'type'          => Send_Event_Types::BOUNCE_HARD_REPEATED_SOFT,
				'provider'      => $provider,
				'message_id'    => '',
				'client_ref'    => $client_ref,
				'subject'       => $subject,
				'mailbox'       => $mailbox,
				'from'          => $from,
				'reason'        => $reason,
				'connection_id' => $connection_id,
				'event'         => 'repeated_soft',
				'source'        => 'promotion',
				'correlated'    => null !== $connection_id,
			)
		);

		return true;
	}
}
