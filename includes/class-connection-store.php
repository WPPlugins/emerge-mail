<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypted connection records in wp_options.
 */
class Connection_Store {

	public const OPTION_CONNECTIONS = 'emerge_mail_connections_enc';
	public const OPTION_RR_CURSOR   = 'emerge_mail_rr_cursor';

	public function __construct(
		private readonly Settings $settings,
	) {}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		$raw = (string) get_option( self::OPTION_CONNECTIONS, '' );
		if ( '' === $raw ) {
			return array();
		}
		try {
			$data = json_decode( $this->settings->crypto()->decrypt( $raw ), true );
			return is_array( $data ) ? $data : array();
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function list_active(): array {
		$list = array_filter(
			$this->all(),
			// Eligible to send = healthy AND user-enabled. A missing `enabled`
			// flag (pre-1.5.1 rows) counts as enabled, so upgrades don't silently
			// drop connections out of rotation.
			static fn( $c ) => ( $c['status'] ?? '' ) === 'active' && false !== ( $c['enabled'] ?? true )
		);
		usort(
			$list,
			static fn( $a, $b ) => ( (int) ( $a['priority'] ?? 0 ) ) <=> ( (int) ( $b['priority'] ?? 0 ) )
		);
		return array_values( $list );
	}

	public function get( string $id ): ?array {
		foreach ( $this->all() as $conn ) {
			if ( (string) ( $conn['id'] ?? '' ) === $id ) {
				return $conn;
			}
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $connection
	 * @param array{access_token?: string, refresh_token?: string, expiry?: int} $tokens
	 */
	public function update_tokens( array $connection, array $tokens ): array {
		$connections = $this->all();
		foreach ( $connections as $ix => $conn ) {
			if ( (string) ( $conn['id'] ?? '' ) !== (string) ( $connection['id'] ?? '' ) ) {
				continue;
			}
			if ( isset( $tokens['access_token'] ) ) {
				$connections[ $ix ]['access_token'] = (string) $tokens['access_token'];
			}
			if ( isset( $tokens['refresh_token'] ) ) {
				$connections[ $ix ]['refresh_token'] = (string) $tokens['refresh_token'];
			}
			if ( isset( $tokens['expiry'] ) ) {
				$connections[ $ix ]['expiry'] = (int) $tokens['expiry'];
			}
			$connections[ $ix ]['status'] = 'active';
			$this->persist( $connections );
			return $connections[ $ix ];
		}
		return $connection;
	}

	/**
	 * Record a failure on the connection. Used by the orchestrator so the
	 * admin UI can surface "this account failed N minutes ago, here's why"
	 * instead of mail silently disappearing to the default wp_mail path.
	 */
	public function set_error( string $id, string $message ): void {
		$connections = $this->all();
		foreach ( $connections as $ix => $conn ) {
			if ( (string) ( $conn['id'] ?? '' ) === $id ) {
				$connections[ $ix ]['last_error']    = (string) $message;
				$connections[ $ix ]['last_error_at'] = time();
				$this->persist( $connections );
				return;
			}
		}
	}

	public function clear_error( string $id ): void {
		$connections = $this->all();
		$changed     = false;
		foreach ( $connections as $ix => $conn ) {
			if ( (string) ( $conn['id'] ?? '' ) !== $id ) {
				continue;
			}
			if (
				'' !== (string) ( $conn['last_error'] ?? '' )
				|| 0 !== (int) ( $conn['last_error_at'] ?? 0 )
				|| 0 !== (int) ( $conn['auth_fail_count'] ?? 0 )
			) {
				$connections[ $ix ]['last_error']      = '';
				$connections[ $ix ]['last_error_at']   = 0;
				$connections[ $ix ]['auth_fail_count'] = 0;
				$changed                               = true;
			}
		}
		if ( $changed ) {
			$this->persist( $connections );
		}
	}

	/**
	 * Increment and return the consecutive auth-failure counter for a
	 * connection. The orchestrator uses this to distinguish a transient
	 * provider auth blip (ride it out via cooldown) from a genuinely dead key
	 * (park as `expired` once the count crosses a threshold). Reset by
	 * clear_error() on the next success.
	 */
	public function bump_auth_failures( string $id ): int {
		$connections = $this->all();
		foreach ( $connections as $ix => $conn ) {
			if ( (string) ( $conn['id'] ?? '' ) !== $id ) {
				continue;
			}
			$count                                 = (int) ( $conn['auth_fail_count'] ?? 0 ) + 1;
			$connections[ $ix ]['auth_fail_count'] = $count;
			$this->persist( $connections );
			return $count;
		}
		return 0;
	}

	/**
	 * Set the user-controlled `enabled` flag across all connections: those whose
	 * id is in $enabled_ids are enabled, the rest disabled. A disabled connection
	 * is kept and still shown, but excluded from all sending (failover and
	 * throttle) regardless of its health status — the way to take a mailbox out
	 * of rotation without disconnecting it.
	 *
	 * @param array<int, string> $enabled_ids
	 */
	public function set_enabled( array $enabled_ids ): void {
		$wanted      = array_flip( array_map( 'strval', $enabled_ids ) );
		$connections = $this->all();
		$changed     = false;
		foreach ( $connections as $ix => $conn ) {
			$id  = (string) ( $conn['id'] ?? '' );
			$new = isset( $wanted[ $id ] );
			$cur = false !== ( $conn['enabled'] ?? true );
			// Write when the value flips, or when the row predates the flag so
			// every row ends up with an explicit boolean after the first save.
			if ( $new !== $cur || ! array_key_exists( 'enabled', $conn ) ) {
				$connections[ $ix ]['enabled'] = $new;
				$changed                       = true;
			}
		}
		if ( $changed ) {
			$this->persist( $connections );
		}
	}

	/**
	 * Returns the next active connection in round-robin order, advancing the
	 * cursor past it. Excluded IDs are skipped without losing the cursor's
	 * place in the cycle.
	 *
	 * @param array<int, string> $exclude_ids
	 */
	public function next_round_robin( array $exclude_ids = array() ): ?array {
		$active = $this->list_active();
		if ( empty( $active ) ) {
			return null;
		}

		$exclude = array_flip( $exclude_ids );
		$count   = count( $active );
		$cursor  = (int) get_option( self::OPTION_RR_CURSOR, 0 );

		for ( $offset = 0; $offset < $count; $offset++ ) {
			$idx = ( $cursor + $offset ) % $count;
			$id  = (string) ( $active[ $idx ]['id'] ?? '' );
			if ( ! isset( $exclude[ $id ] ) ) {
				update_option( self::OPTION_RR_CURSOR, ( $idx + 1 ) % PHP_INT_MAX, false );
				return $active[ $idx ];
			}
		}

		return null;
	}

	/**
	 * Set the per-connection From email override for the given IDs. Pass an
	 * empty string to clear. Invalid email strings are sanitized to empty.
	 *
	 * @param array<string, string> $by_id Map of connection id => from_email.
	 */
	public function set_from_emails( array $by_id ): void {
		$connections = $this->all();
		$changed     = false;
		foreach ( $connections as $ix => $conn ) {
			$id = (string) ( $conn['id'] ?? '' );
			if ( ! array_key_exists( $id, $by_id ) ) {
				continue;
			}
			$new = sanitize_email( (string) $by_id[ $id ] );
			$cur = (string) ( $conn['from_email'] ?? '' );
			if ( $new !== $cur ) {
				$connections[ $ix ]['from_email'] = $new;
				$changed                          = true;
			}
		}
		if ( $changed ) {
			$this->persist( $connections );
		}
	}

	public function mark_used( string $id ): void {
		$connections = $this->all();
		foreach ( $connections as $ix => $conn ) {
			if ( (string) ( $conn['id'] ?? '' ) === $id ) {
				$connections[ $ix ]['last_used_at'] = time();
				$this->persist( $connections );
				return;
			}
		}
	}

	/**
	 * Compute the user-facing status for a connection. Folds the
	 * orchestrator's post-failure cooldown into the visible state
	 * so the connections UI can show why a send was routed elsewhere.
	 *
	 *  - `expired`  — token refresh failed and the connection is parked.
	 *                 Needs manual re-auth to re-enter the failover pool.
	 *  - `cooldown` — connection is `active` in storage but inside the
	 *                 post-error cooldown window; orchestrator is skipping it.
	 *  - `active`   — eligible for sending right now.
	 *  - anything else — pass through the stored value.
	 *
	 * @param array<string, mixed> $connection
	 */
	public static function effective_status( array $connection ): string {
		$stored = (string) ( $connection['status'] ?? '' );
		if ( 'active' !== $stored ) {
			return '' === $stored ? 'unknown' : $stored;
		}
		$err_at  = (int) ( $connection['last_error_at'] ?? 0 );
		$err_msg = (string) ( $connection['last_error'] ?? '' );
		if ( $err_at <= 0 || '' === $err_msg ) {
			return 'active';
		}
		$cooldown = (int) apply_filters( 'emerge_mail_connection_cooldown_seconds', Orchestrator::COOLDOWN_AFTER_ERROR );
		if ( ( time() - $err_at ) < $cooldown ) {
			return 'cooldown';
		}
		return 'active';
	}

	public function set_status( string $id, string $status ): void {
		$connections = $this->all();
		foreach ( $connections as $ix => $conn ) {
			if ( (string) ( $conn['id'] ?? '' ) === $id ) {
				$connections[ $ix ]['status'] = $status;
				$this->persist( $connections );
				return;
			}
		}
	}

	public function delete( string $id ): void {
		$this->persist(
			array_values(
				array_filter(
					$this->all(),
					static fn( $c ) => (string) ( $c['id'] ?? '' ) !== $id
				)
			)
		);
	}

	/**
	 * Update the human-friendly label for a connection. Pass an empty
	 * string to clear. Same pattern as `set_from_emails()`.
	 *
	 * @param array<string, string> $by_id Map of connection id => label.
	 */
	public function set_labels( array $by_id ): void {
		$connections = $this->all();
		$changed     = false;
		foreach ( $connections as $ix => $conn ) {
			$id = (string) ( $conn['id'] ?? '' );
			if ( ! array_key_exists( $id, $by_id ) ) {
				continue;
			}
			$new = sanitize_text_field( (string) $by_id[ $id ] );
			$cur = (string) ( $conn['label'] ?? '' );
			if ( $new !== $cur ) {
				$connections[ $ix ]['label'] = $new;
				$changed                     = true;
			}
		}
		if ( $changed ) {
			$this->persist( $connections );
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $connections
	 */
	private function persist( array $connections ): void {
		update_option(
			self::OPTION_CONNECTIONS,
			$this->settings->crypto()->encrypt( wp_json_encode( array_values( $connections ) ) ),
			false
		);
	}
}
