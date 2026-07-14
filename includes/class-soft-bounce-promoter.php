<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Promotes a recipient that keeps soft-bouncing to a hard bounce.
 *
 * A soft bounce is transient (mailbox full, greylisting, temporary deferral),
 * so a single one must never suppress an address. But an address that soft-
 * bounces over and over is effectively dead: continuing to send wastes attempts
 * and erodes sender reputation. Once a recipient's soft bounces within a
 * trailing window reach the threshold, this records a synthetic hard bounce
 * (`send.bounce.hard.repeated_soft`) so it folds into the same suppression +
 * reporting machinery as any provider-reported hard bounce.
 *
 * The count is windowed rather than "since the last successful send" (see
 * {@see Log_Store::recent_soft_count()}): transports that accept-then-bounce —
 * the Gmail bridge, and any provider reporting async bounces — log a success at
 * relay-accept time before the soft DSN arrives, so a success-resets-the-streak
 * rule would never accumulate. A trailing window measures persistence directly,
 * and old bounces age out on their own, so a mailbox that recovers stops
 * tripping without manual intervention.
 */
class Soft_Bounce_Promoter {

	/**
	 * Soft bounces within {@see self::DEFAULT_WINDOW_DAYS} at which a recipient is
	 * treated as hard-bounced. Conservative by design: the cost of a false
	 * promotion (a real user suppressed) outweighs a few extra attempts to a dead
	 * address. Tunable via `emerge_mail_soft_bounce_promotion_threshold`.
	 */
	public const DEFAULT_THRESHOLD = 5;

	/**
	 * Trailing window, in days, over which soft bounces are counted toward
	 * promotion. Matches the soft-bounce log-retention period, so the count
	 * naturally reflects only bounces still on record. Tunable via
	 * `emerge_mail_soft_bounce_promotion_window_days`.
	 */
	public const DEFAULT_WINDOW_DAYS = 30;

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
		 * Number of soft bounces within the trailing window at which a recipient
		 * is promoted to a hard bounce. Return 0 (or less) to disable soft-to-hard
		 * promotion entirely.
		 *
		 * @param int    $threshold Default 5.
		 * @param string $email     Recipient under evaluation.
		 */
		$threshold = (int) apply_filters( 'emerge_mail_soft_bounce_promotion_threshold', self::DEFAULT_THRESHOLD, $email );
		if ( $threshold <= 0 ) {
			return false;
		}

		/**
		 * Trailing window, in days, over which soft bounces are counted toward
		 * promotion.
		 *
		 * @param int    $window_days Default 30.
		 * @param string $email       Recipient under evaluation.
		 */
		$window_days = (int) apply_filters( 'emerge_mail_soft_bounce_promotion_window_days', self::DEFAULT_WINDOW_DAYS, $email );

		// Already hard / complained: nothing to promote, and this stops a fresh
		// hard row being written on every soft bounce once past the threshold.
		if ( $this->log_store->email_has_bounce( $email, array( Send_Event_Types::BOUNCE_HARD, Send_Event_Types::BOUNCE_COMPLAINT ) ) ) {
			return false;
		}

		$count = $this->log_store->recent_soft_count( $email, $window_days );
		if ( $count < $threshold ) {
			return false;
		}

		$reason = sprintf(
			/* translators: 1: number of soft bounces, 2: window in days. */
			_n(
				'Promoted to a hard bounce after %1$d soft bounces in the past %2$d day.',
				'Promoted to a hard bounce after %1$d soft bounces in the past %2$d days.',
				$window_days,
				'emerge-mail'
			),
			$count,
			$window_days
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
