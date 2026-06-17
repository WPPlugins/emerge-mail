<?php

namespace Emerge_Mail;

use Emerge_Mail\Providers\Provider_Factory;

defined( 'ABSPATH' ) || exit;

class Orchestrator {

	/**
	 * How long to skip a connection after it logs an error. Successful sends
	 * clear `last_error`/`last_error_at`, so this only suppresses retries on
	 * connections that are still in a known-bad state.
	 */
	public const COOLDOWN_AFTER_ERROR = 10 * MINUTE_IN_SECONDS;

	/**
	 * Bulk-send detection threshold: this many consecutive sends, each less
	 * than 1 second after the previous, triggers throttle mode (round-robin
	 * across available connections) when the user has opted in.
	 */
	public const BULK_THRESHOLD       = 5;
	public const BULK_GAP_SECONDS     = 1.0;
	public const BULK_STATE_TRANSIENT = 'emerge_mail_bulk_state';

	public function __construct(
		private readonly Settings $settings,
		private readonly Connection_Store $connections,
		private readonly Provider_Factory $providers,
	) {}

	/**
	 * Send the message. Picks the Active connection first; on failure (or if
	 * the Active connection is currently in cooldown), falls through to the
	 * next-priority connection that isn't in cooldown. When throttle-on-bulk
	 * is enabled and a burst of sends is detected, the initial pick is taken
	 * round-robin across all available connections instead.
	 *
	 * Returning a WP_Error lets the caller (Mailer) fall back to WordPress's
	 * default mail delivery.
	 *
	 * @return true|\WP_Error
	 */
	public function send( Message $message ) {
		$use_round_robin = $this->settings->is_throttle_enabled() && $this->record_send_and_detect_bulk();

		$tried_ids = array();
		$errors    = array();

		while ( true ) {
			$connection = $this->pick_connection( $tried_ids, $use_round_robin, $message );
			if ( ! $connection ) {
				if ( empty( $tried_ids ) ) {
					return new \WP_Error( 'emerge_no_connections', __( 'No mail connections available.', 'emerge-mail' ) );
				}
				return new \WP_Error(
					'emerge_send_failed',
					implode( '; ', array_unique( $errors ) ) ?: __( 'All connections failed.', 'emerge-mail' )
				);
			}

			$result = $this->try_one( $connection, $message );
			if ( true === $result ) {
				return true;
			}

			$tried_ids[] = (string) ( $connection['id'] ?? '' );
			$errors[]    = $result->get_error_message();
		}
	}

	/**
	 * Send a fixed "test email" through a specific connection, bypassing the
	 * normal selection logic. Used by the admin "Send test" button.
	 *
	 * @return true|\WP_Error
	 */
	public function send_test( string $connection_id, string $to_email ) {
		$connection = $this->connections->get( $connection_id );
		if ( ! $connection ) {
			return new \WP_Error( 'emerge_unknown_connection', __( 'Connection not found.', 'emerge-mail' ) );
		}

		$site_name = trim( (string) get_bloginfo( 'name' ) );
		$mailbox   = (string) ( $connection['email'] ?? '' );

		$subject = sprintf(
			/* translators: %s: WordPress site title */
			__( '[%s] Emerge Mail test email', 'emerge-mail' ),
			'' !== $site_name ? $site_name : 'WordPress'
		);

		$text = sprintf(
			/* translators: %s: connected mailbox address */
			__( "This is a test email sent by Emerge Mail via %s.\n\nIf you received this, mail delivery from your WordPress site is working.", 'emerge-mail' ),
			$mailbox
		);

		$message = new Message(
			null,
			array( array( 'email' => $to_email ) ),
			$subject,
			'',
			$text
		);

		return $this->try_one( $connection, $message );
	}

	/**
	 * @param array<int, string> $tried_ids
	 * @return array<string, mixed>|null
	 */
	private function pick_connection( array $tried_ids, bool $use_round_robin, Message $message ): ?array {
		$excluded = array_values( array_unique( array_merge( $tried_ids, $this->ids_in_cooldown() ) ) );

		$picked = null;
		if ( $use_round_robin ) {
			$picked = $this->connections->next_round_robin( $excluded );
		}

		if ( null === $picked ) {
			foreach ( $this->connections->list_active() as $candidate ) {
				$id = (string) ( $candidate['id'] ?? '' );
				if ( '' === $id || in_array( $id, $excluded, true ) ) {
					continue;
				}
				$picked = $candidate;
				break;
			}
		}

		/**
		 * Filters the connection chosen for an outbound message. Returning null
		 * (or a connection whose id is in $tried_ids) ends the send loop with
		 * an "all connections failed" error.
		 *
		 * @param array<string, mixed>|null $picked    The connection the orchestrator picked, or null if none remain.
		 * @param Message                   $message   The message about to be sent.
		 * @param array<int, string>        $tried_ids Connection ids already attempted this call.
		 * @param array<int, string>        $excluded  Tried ids plus ids currently in cooldown.
		 */
		$picked = apply_filters( 'emerge_mail_pick_connection', $picked, $message, $tried_ids, $excluded );

		return is_array( $picked ) ? $picked : null;
	}

	/**
	 * @return array<int, string>
	 */
	private function ids_in_cooldown(): array {
		/**
		 * Filters how long a connection is skipped after it logs a send error.
		 *
		 * @param int $seconds Cooldown duration, in seconds.
		 */
		$cooldown = (int) apply_filters( 'emerge_mail_connection_cooldown_seconds', self::COOLDOWN_AFTER_ERROR );
		$cutoff   = time() - max( 0, $cooldown );
		$ids      = array();
		foreach ( $this->connections->all() as $conn ) {
			if (
				(int) ( $conn['last_error_at'] ?? 0 ) > $cutoff
				&& '' !== (string) ( $conn['last_error'] ?? '' )
			) {
				$ids[] = (string) ( $conn['id'] ?? '' );
			}
		}
		return $ids;
	}

	/**
	 * Updates the bulk-send counter and returns true once a burst is detected.
	 * Resets the counter whenever a send arrives more than the bulk-gap
	 * threshold after the previous one.
	 */
	private function record_send_and_detect_bulk(): bool {
		/**
		 * Filters the inter-message gap (in seconds, fractional allowed) that
		 * still counts as part of a burst.
		 *
		 * @param float $seconds Gap threshold in seconds.
		 */
		$gap = (float) apply_filters( 'emerge_mail_bulk_gap_seconds', self::BULK_GAP_SECONDS );

		/**
		 * Filters how many consecutive in-burst sends trigger throttle mode.
		 *
		 * @param int $count Number of sends required to enter throttle mode.
		 */
		$threshold = max( 1, (int) apply_filters( 'emerge_mail_bulk_threshold', self::BULK_THRESHOLD ) );

		$state = get_transient( self::BULK_STATE_TRANSIENT );
		if ( ! is_array( $state ) ) {
			$state = array(
				'last_at' => 0.0,
				'count'   => 0,
			);
		}

		$now  = microtime( true );
		$prev = (float) ( $state['last_at'] ?? 0 );

		if ( $prev > 0 && ( $now - $prev ) < $gap ) {
			$state['count'] = (int) ( $state['count'] ?? 0 ) + 1;
		} else {
			$state['count'] = 1;
		}
		$state['last_at'] = $now;

		set_transient( self::BULK_STATE_TRANSIENT, $state, 5 * MINUTE_IN_SECONDS );

		return $state['count'] >= $threshold;
	}

	/**
	 * Attempt to send via a single connection, including the auth-expired
	 * refresh-and-retry recovery path. Fires `emerge_mail_after_send_attempt`
	 * once per call, regardless of which branch the attempt took.
	 *
	 * @param array<string, mixed> $connection
	 * @return true|\WP_Error
	 */
	private function try_one( array $connection, Message $message ) {
		$id     = (string) ( $connection['id'] ?? '' );
		$result = $this->try_one_inner( $connection, $message, $id );

		/**
		 * Fires after each send attempt against a specific mailbox. The
		 * orchestrator may attempt several mailboxes per `wp_mail()` call —
		 * this hook fires once per attempt, not once per `wp_mail` call,
		 * so logging subscribers can correlate failures to the specific
		 * mailbox that produced them.
		 *
		 * @param string         $connection_id Mailbox the attempt ran against.
		 * @param Message        $message       Composed message that was sent.
		 * @param true|\WP_Error $result        Outcome of the attempt.
		 */
		do_action( 'emerge_mail_after_send_attempt', $id, $message, $result );

		return $result;
	}

	/**
	 * Original try_one body, kept as a helper so the single emit-point above
	 * can wrap every return path without repeating the action call.
	 *
	 * @param array<string, mixed> $connection
	 * @return true|\WP_Error
	 */
	private function try_one_inner( array $connection, Message $message, string $id ) {
		$provider = $this->providers->make( (string) ( $connection['provider'] ?? '' ) );
		if ( ! $provider ) {
			return $this->record_failure( $id, new \WP_Error( 'emerge_no_provider', __( 'Mail provider not available.', 'emerge-mail' ) ) );
		}

		$valid = $provider->validate( $connection );
		if ( is_wp_error( $valid ) ) {
			$this->connections->set_status( $id, 'expired' );
			return $this->record_failure( $id, $valid );
		}

		$for_send = $message->with_defaults_for_connection( $connection );

		$result = $provider->send( $connection, $for_send );
		if ( ! is_wp_error( $result ) ) {
			$this->record_success( $id );
			return true;
		}

		if ( 'emerge_auth_expired' === $result->get_error_code() ) {
			// API-key providers have no refresh path — a 401/403 means the
			// key was rotated, revoked, or never had the right permissions.
			// Mark expired immediately so the orchestrator stops re-trying
			// this connection until the operator reconnects with a new key.
			if ( Providers\Provider_Factory::is_api_key_provider( (string) ( $connection['provider'] ?? '' ) ) ) {
				$this->connections->set_status( $id, 'expired' );
				return $this->record_failure( $id, $result );
			}

			$refreshed = $provider->refresh_token( $connection );
			if ( ! is_wp_error( $refreshed ) ) {
				$updated = $this->connections->update_tokens( $connection, $refreshed );
				$retry   = $provider->send( $updated, $for_send );
				if ( ! is_wp_error( $retry ) ) {
					$this->record_success( $id );
					return true;
				}
				return $this->record_failure( $id, $retry );
			}
			$this->connections->set_status( $id, 'expired' );
		}

		return $this->record_failure( $id, $result );
	}

	private function record_success( string $id ): void {
		if ( '' === $id ) {
			return;
		}
		$this->connections->mark_used( $id );
		$this->connections->clear_error( $id );
	}

	private function record_failure( string $id, \WP_Error $error ): \WP_Error {
		if ( '' !== $id ) {
			$this->connections->set_error( $id, $error->get_error_message() );
		}
		return $error;
	}
}
