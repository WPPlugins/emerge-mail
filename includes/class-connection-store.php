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
	 * @param array<string, mixed> $oauth Response from OAuth proxy token exchange.
	 */
	public function upsert_from_oauth( array $oauth ): array {
		$connections = $this->all();
		$id          = wp_generate_uuid4();
		$index       = null;

		foreach ( $connections as $ix => $conn ) {
			if (
				( $conn['provider'] ?? '' ) === ( $oauth['provider'] ?? '' ) &&
				( $conn['email'] ?? '' ) === ( $oauth['email'] ?? '' )
			) {
				$index = $ix;
				$id    = (string) ( $conn['id'] ?? $id );
				break;
			}
		}

		$existing = null !== $index ? $connections[ $index ] : array();

		// Re-consent doesn't always return a fresh refresh token (Google only
		// re-issues one with prompt=consent). Keep the stored token when the
		// exchange omits it, so a reconnect can't strip the connection's ability
		// to refresh silently later.
		$refresh_token = (string) ( $oauth['refresh_token'] ?? '' );
		if ( '' === $refresh_token ) {
			$refresh_token = (string) ( $existing['refresh_token'] ?? '' );
		}

		// Merge onto the existing row so user-set fields (From email, label,
		// enabled, priority) survive a reconnect/refresh — normalize_connection()
		// would otherwise reset anything not explicitly passed here.
		$record = $this->normalize_connection(
			array_merge(
				$existing,
				array(
					'id'              => $id,
					'provider'        => (string) ( $oauth['provider'] ?? '' ),
					'email'           => (string) ( $oauth['email'] ?? '' ),
					'access_token'    => (string) ( $oauth['access_token'] ?? '' ),
					'refresh_token'   => $refresh_token,
					'expiry'          => (int) strtotime( (string) ( $oauth['expires_at'] ?? '' ) ),
					'status'          => 'active',
					// A successful reconnect clears any prior error/park state.
					'last_error'      => '',
					'last_error_at'   => 0,
					'auth_fail_count' => 0,
					'priority'        => null !== $index
						? (int) ( $existing['priority'] ?? 0 )
						: count( $connections ),
				)
			)
		);

		if ( null !== $index ) {
			$connections[ $index ] = $record;
		} else {
			$connections[] = $record;
		}

		$this->persist( $connections );
		return $record;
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
	 * Mark the given connection as primary by giving it priority 0 and
	 * renumbering the rest as 1, 2, 3... preserving their relative order.
	 */
	public function set_primary( string $id ): bool {
		$connections = $this->all();
		$found       = false;
		foreach ( $connections as $conn ) {
			if ( (string) ( $conn['id'] ?? '' ) === $id ) {
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			return false;
		}

		usort(
			$connections,
			static fn( $a, $b ) => ( (int) ( $a['priority'] ?? 0 ) ) <=> ( (int) ( $b['priority'] ?? 0 ) )
		);

		$next = 1;
		foreach ( $connections as $ix => $conn ) {
			$connections[ $ix ]['priority'] = (string) ( $conn['id'] ?? '' ) === $id ? 0 : $next++;
		}

		$this->persist( array_values( $connections ) );
		return true;
	}

	public function get_primary(): ?array {
		$active = $this->list_active();
		return $active[0] ?? null;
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
	 * @param array<int, string> $exclude_ids
	 */
	public function get_random( array $exclude_ids = array() ): ?array {
		$active = $this->filter_active( $exclude_ids );
		if ( empty( $active ) ) {
			return null;
		}
		return $active[ array_rand( $active ) ];
	}

	/**
	 * @param array<int, string> $exclude_ids
	 */
	public function get_lru( array $exclude_ids = array() ): ?array {
		$active = $this->filter_active( $exclude_ids );
		if ( empty( $active ) ) {
			return null;
		}
		usort(
			$active,
			static fn( $a, $b ) => ( (int) ( $a['last_used_at'] ?? 0 ) ) <=> ( (int) ( $b['last_used_at'] ?? 0 ) )
		);
		return $active[0];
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
	 * @param array<int, string> $exclude_ids
	 * @return array<int, array<string, mixed>>
	 */
	private function filter_active( array $exclude_ids ): array {
		$active = $this->list_active();
		if ( empty( $exclude_ids ) ) {
			return $active;
		}
		$exclude = array_flip( $exclude_ids );
		return array_values(
			array_filter(
				$active,
				static fn( $c ) => ! isset( $exclude[ (string) ( $c['id'] ?? '' ) ] )
			)
		);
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
	 * Insert a connection backed by API-key (or SMTP) credentials rather than
	 * OAuth. The `credentials` array carries the provider-specific bundle
	 * (e.g. `api_key` for SendGrid/Brevo; `api_key + domain + region` for
	 * Mailgun; `access_key_id + secret_access_key + region` for SES;
	 * `host + port + encryption + username + password` for SMTP). It's
	 * stored alongside the connection row in the same encrypted blob —
	 * so existing crypto coverage extends to API keys without any new
	 * storage surface.
	 *
	 * `email` is the From address users want surfaced in the table and
	 * used as the default mailbox; for SMTP that often equals the SMTP
	 * username, for the API providers it's whatever verified sender the
	 * user wants associated with this connection.
	 *
	 * @param array<string, mixed> $row Provider, email, and credentials.
	 *                                  Optional: id (defaults to new UUID),
	 *                                  priority (appended to end if absent).
	 */
	public function upsert_api_key_connection( array $row ): array {
		$connections = $this->all();
		$id          = (string) ( $row['id'] ?? '' );
		$index       = null;

		if ( '' !== $id ) {
			foreach ( $connections as $ix => $conn ) {
				if ( (string) ( $conn['id'] ?? '' ) === $id ) {
					$index = $ix;
					break;
				}
			}
		}

		$record = $this->normalize_connection(
			array(
				'id'          => '' !== $id ? $id : wp_generate_uuid4(),
				'provider'    => (string) ( $row['provider'] ?? '' ),
				'email'       => (string) ( $row['email'] ?? '' ),
				'credentials' => is_array( $row['credentials'] ?? null ) ? $row['credentials'] : array(),
				'status'      => 'active',
				'priority'    => null !== $index
					? (int) ( $connections[ $index ]['priority'] ?? 0 )
					: count( $connections ),
				'from_email'  => sanitize_email( (string) ( $row['from_email'] ?? '' ) ),
				'label'       => (string) ( $row['label'] ?? '' ),
			)
		);

		if ( null !== $index ) {
			$connections[ $index ] = $record;
		} else {
			$connections[] = $record;
		}

		$this->persist( $connections );
		return $record;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function normalize_connection( array $row ): array {
		return array(
			'id'            => (string) ( $row['id'] ?? wp_generate_uuid4() ),
			'provider'      => (string) ( $row['provider'] ?? '' ),
			'email'         => (string) ( $row['email'] ?? '' ),
			'access_token'  => (string) ( $row['access_token'] ?? '' ),
			'refresh_token' => (string) ( $row['refresh_token'] ?? '' ),
			'expiry'        => (int) ( $row['expiry'] ?? 0 ),
			'status'        => (string) ( $row['status'] ?? 'active' ),
			// User-controlled inclusion in sending. Defaults to enabled so newly
			// connected mailboxes participate immediately.
			'enabled'       => array_key_exists( 'enabled', $row ) ? (bool) $row['enabled'] : true,
			'priority'      => (int) ( $row['priority'] ?? 0 ),
			'last_used_at'  => (int) ( $row['last_used_at'] ?? 0 ),
			'last_error'    => (string) ( $row['last_error'] ?? '' ),
			'last_error_at' => (int) ( $row['last_error_at'] ?? 0 ),
			// Consecutive auth-style failures (401/403) since the last success.
			// Lets the orchestrator ride out transient provider auth blips via
			// cooldown and only park a connection as `expired` once the failures
			// persist. Reset on any successful send.
			'auth_fail_count' => (int) ( $row['auth_fail_count'] ?? 0 ),
			'from_email'    => sanitize_email( (string) ( $row['from_email'] ?? '' ) ),
			// Optional operator-supplied nickname — disambiguates rows
			// when the site has multiple connections of the same provider
			// (e.g. two SendGrid accounts: "Marketing" vs "Transactional").
			// Falls back to email for display when blank.
			'label'         => sanitize_text_field( (string) ( $row['label'] ?? '' ) ),
			// API-key / SMTP credential bundle. Empty for OAuth connections
			// (which use access_token / refresh_token / expiry instead).
			// Lives inside the same encrypted blob as the rest of the row.
			'credentials'   => is_array( $row['credentials'] ?? null ) ? $row['credentials'] : array(),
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
