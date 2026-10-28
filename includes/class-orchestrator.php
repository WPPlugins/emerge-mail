<?php

namespace Emerge_Mail;

use Emerge_Mail\Providers\Provider_Factory;

defined( 'ABSPATH' ) || exit;

class Orchestrator {

	/**
	 * How long to skip a connection after it logs an error. Successful sends
	 * clear `last_error`/`last_error_at`, so this only suppresses retries on
	 * connections that are still in a known-bad state. Errors here are most
	 * often provider quota/rate-limit exhaustion, which rarely recovers in
	 * minutes — so the window is an hour, long enough to ride out a depleted
	 * quota without permanently sidelining a connection after a transient blip.
	 * Tunable via the `emerge_mail_connection_cooldown_seconds` filter.
	 */
	public const COOLDOWN_AFTER_ERROR = HOUR_IN_SECONDS;

	/**
	 * Consecutive 401/403 failures an API-key connection may accrue before it's
	 * parked as `expired` (needs a new key). Below this, an auth error is
	 * treated like any transient failure — cooled down and retried — so a
	 * temporary provider auth blip recovers on its own instead of sidelining a
	 * still-valid key until someone clicks Reconnect. Tunable via the
	 * `emerge_mail_max_auth_failures` filter.
	 */
	public const MAX_AUTH_FAILURES = 3;

	/**
	 * "Only when bulk sending" throttle: a send that starts less than this
	 * many seconds after the previous one is treated as bulk and rotated.
	 * 10s, not ~1-2s: it must also catch *paced* bulk — senders that pause a
	 * few seconds between emails to respect provider limits (one every 5s is
	 * ~17k/day, far past a Gmail mailbox's daily cap) — not just tight loops,
	 * and the Activity Log's whole-second timestamps make a tiny window
	 * imprecise. Truly occasional mail (password resets, contact forms) is
	 * minutes apart; a site busy enough to send organically within 10s is
	 * effectively bulk anyway. Filterable via `emerge_mail_bulk_interval`.
	 */
	public const BULK_INTERVAL_SECONDS = 10;

	public function __construct(
		private readonly Settings $settings,
		private readonly Connection_Store $connections,
		private readonly Provider_Factory $providers,
		private readonly Log_Store $log_store,
	) {}

	/**
	 * Send the message. Picks the Active connection first; on failure (or if
	 * the Active connection is currently in cooldown), falls through to the
	 * next-priority connection that isn't in cooldown. When throttle applies
	 * (see should_rotate()), the initial pick is taken round-robin across all
	 * available connections instead, skipping any in cooldown.
	 *
	 * Returning a WP_Error lets the caller (Mailer) fall back to WordPress's
	 * default mail delivery.
	 *
	 * @return true|\WP_Error
	 */
	public function send( Message $message ) {
		$use_round_robin = $this->should_rotate();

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
	 * Whether this send rotates across connections. Throttle off: never.
	 * "Always": every send (the original behaviour). "Only when bulk
	 * sending": only when the previous send was under
	 * BULK_INTERVAL_SECONDS (filterable) ago — an isolated email (password reset,
	 * contact form) keeps using the first connection.
	 *
	 * "Previous send" comes from the Activity Log, which already records
	 * every attempt — no extra write per email, and it spans requests (cron
	 * batches, queue workers), which a static wouldn't. Its timestamps are
	 * whole seconds, so the interval is approximate (±1s) — ample for telling
	 * bulk from occasional mail. Sites that turn off
	 * success logging (`emerge_mail_log_sends`) have no such record, so they
	 * fall back to a non-autoloaded timestamp option written only here.
	 */
	private function should_rotate(): bool {
		if ( ! $this->settings->is_throttle_enabled() ) {
			return false;
		}
		if ( Settings::THROTTLE_MODE_BULK !== $this->settings->get_throttle_mode() ) {
			return true;
		}

		/**
		 * Seconds between sends below which mail counts as bulk for the
		 * "Only when bulk sending" throttle.
		 *
		 * @param int $seconds Default 10.
		 */
		$interval = max( 1, (int) apply_filters( 'emerge_mail_bulk_interval', self::BULK_INTERVAL_SECONDS ) );

		if ( apply_filters( 'emerge_mail_log_sends', true ) ) {
			$last = $this->log_store->last_send_attempt_at( $interval );
			return null !== $last && ( time() - $last ) < $interval;
		}

		$now  = microtime( true );
		$last = (float) get_option( Settings::OPTION_LAST_SEND_AT, 0 );
		update_option( Settings::OPTION_LAST_SEND_AT, $now, false );

		return $last > 0 && ( $now - $last ) < $interval;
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

		$message = self::test_message( $to_email, (string) ( $connection['email'] ?? '' ) );

		return $this->try_one( $connection, $message );
	}

	/**
	 * The fixed "test email" — shared with the Emerge connection's Send test.
	 *
	 * @param string $via Shown in the body: the mailbox (or "your Emerge senders").
	 */
	public static function test_message( string $to_email, string $via ): Message {
		$site_name = trim( (string) get_bloginfo( 'name' ) );

		$subject = sprintf(
			/* translators: %s: WordPress site title */
			__( '[%s] Emerge Mail test email', 'emerge-mail' ),
			'' !== $site_name ? $site_name : 'WordPress'
		);

		$text = sprintf(
			/* translators: %s: connected mailbox address */
			__( "This is a test email sent by Emerge Mail via %s.\n\nIf you received this, mail delivery from your WordPress site is working.", 'emerge-mail' ),
			$via
		);

		return new Message(
			null,
			array( array( 'email' => $to_email ) ),
			$subject,
			'',
			$text
		);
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
	 * Attempt to send via a single connection, including the auth-expired
	 * refresh-and-retry recovery path. Fires `emerge_mail_after_send_attempt`
	 * once per call, regardless of which branch the attempt took.
	 *
	 * @param array<string, mixed> $connection
	 * @return true|\WP_Error
	 */
	/**
	 * Provider message id from the most recent successful send via
	 * try_one_inner(). Captured here because try_one_inner() returns a plain
	 * `true` (the send loop only cares about success/failure), but the action
	 * below needs the id so logging can correlate the row to later
	 * provider webhooks (bounce/complaint events keyed by message id).
	 */
	private string $last_send_message_id = '';

	private function try_one( array $connection, Message $message ) {
		$id     = (string) ( $connection['id'] ?? '' );
		$result = $this->try_one_inner( $connection, $message, $id );

		$message_id = ( true === $result ) ? $this->last_send_message_id : '';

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
		 * @param string         $message_id    Provider-assigned message id on
		 *                                      success (empty string otherwise).
		 */
		do_action( 'emerge_mail_after_send_attempt', $id, $message, $result, $message_id );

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

		$this->last_send_message_id = '';

		$valid = $provider->validate( $connection );
		if ( is_wp_error( $valid ) ) {
			$this->connections->set_status( $id, 'expired' );
			return $this->record_failure( $id, $valid );
		}

		$for_send = $message->with_defaults_for_connection( $connection );

		$result = $provider->send( $connection, $for_send );
		if ( ! is_wp_error( $result ) ) {
			$this->last_send_message_id = (string) ( $result['provider_message_id'] ?? '' );
			$this->record_success( $id );
			return true;
		}

		if ( 'emerge_auth_expired' === $result->get_error_code() ) {
			// API-key providers have no refresh path. A 401/403 usually means
			// the key was rotated, revoked, or lost a permission — but it can
			// also be a transient provider auth blip (edge 403s, brief outages).
			// Don't sideline on the first failure: cool down and retry like any
			// other error, and only park as `expired` (needs a new key) once the
			// auth failures persist across attempts.
			if ( Providers\Provider_Factory::is_api_key_provider( (string) ( $connection['provider'] ?? '' ) ) ) {
				$fails = $this->connections->bump_auth_failures( $id );
				/** @var int $max */
				$max = (int) apply_filters( 'emerge_mail_max_auth_failures', self::MAX_AUTH_FAILURES );
				if ( $fails >= max( 1, $max ) ) {
					$this->connections->set_status( $id, 'expired' );
				}
				return $this->record_failure( $id, $result );
			}

			$refreshed = $provider->refresh_token( $connection );
			if ( ! is_wp_error( $refreshed ) ) {
				$updated = $this->connections->update_tokens( $connection, $refreshed );
				$retry   = $provider->send( $updated, $for_send );
				if ( ! is_wp_error( $retry ) ) {
					$this->last_send_message_id = (string) ( $retry['provider_message_id'] ?? '' );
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

		// A successful send is proof the connection works, so lift any sticky
		// `expired` state (e.g. an API key that was rotated/whitelisted and now
		// validates again). Without this, a connection parked as `expired` stays
		// stuck even after a passing Send-test, since clearing the error alone
		// doesn't touch status. Only write when it actually changes.
		$conn = $this->connections->get( $id );
		if ( is_array( $conn ) && 'active' !== (string) ( $conn['status'] ?? '' ) ) {
			$this->connections->set_status( $id, 'active' );
		}
	}

	private function record_failure( string $id, \WP_Error $error ): \WP_Error {
		if ( '' !== $id ) {
			$this->connections->set_error( $id, $error->get_error_message() );
		}
		return $error;
	}
}
