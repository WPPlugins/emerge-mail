<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

abstract class Abstract_Mail_Provider implements Mail_Provider_Interface {

	public function __construct(
		protected readonly Settings $settings,
		protected readonly OAuth_Client $oauth,
	) {}

	public function refresh_token( array $connection ) {
		$provider = (string) ( $connection['provider'] ?? '' );
		$refresh  = (string) ( $connection['refresh_token'] ?? '' );
		if ( '' === $refresh ) {
			return new \WP_Error( 'emerge_no_refresh', __( 'Missing refresh token.', 'emerge-mail' ) );
		}
		return $this->oauth->refresh_tokens( $provider, $refresh );
	}

	protected function access_token( array $connection ): string {
		return (string) ( $connection['access_token'] ?? '' );
	}

	protected function is_expired( array $connection ): bool {
		$expiry = (int) ( $connection['expiry'] ?? 0 );
		/**
		 * Filters the safety buffer applied to per-send expiry checks. If the
		 * token is set to expire within this many seconds it is considered
		 * expired and refreshed before the send proceeds. Should usually be
		 * smaller than `emerge_mail_token_refresh_lead_time` so the scheduler
		 * does most of the work.
		 *
		 * @param int $seconds Buffer in seconds. Default 60.
		 */
		$buffer = (int) apply_filters( 'emerge_mail_token_expiry_buffer_seconds', 60 );
		return $expiry > 0 && $expiry < time() + max( 0, $buffer );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function ensure_fresh_connection( array $connection ) {
		if ( ! $this->is_expired( $connection ) ) {
			return $connection;
		}
		$refreshed = $this->refresh_token( $connection );
		if ( is_wp_error( $refreshed ) ) {
			return $refreshed;
		}
		return ( new Connection_Store( $this->settings ) )->update_tokens( $connection, $refreshed );
	}
}
