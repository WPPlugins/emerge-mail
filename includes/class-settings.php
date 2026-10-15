<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

class Settings {

	public const OPTION_ENC_KEY        = 'emerge_mail_encryption_key';
	public const OPTION_THROTTLE_BULK  = 'emerge_mail_throttle_bulk';
	public const OPTION_THROTTLE_MODE  = 'emerge_mail_throttle_mode';
	// Fallback "previous send" time for the bulk-only throttle, used only
	// when success logging is off — normally the Activity Log supplies it
	// (see Orchestrator::should_rotate()).
	public const OPTION_LAST_SEND_AT   = 'emerge_mail_last_send_at';
	public const OPTION_IGNORE_FROM    = 'emerge_mail_ignore_from';
	public const OPTION_FROM_NAME      = 'emerge_mail_from_name';
	public const OPTION_REPLY_TO_ADMIN = 'emerge_mail_reply_to_admin';
	public const OPTION_SUPPRESSIONS   = 'emerge_mail_suppressions';
	public const OPTION_SUPPRESS_BOUNCED = 'emerge_mail_suppress_bounced';
	public const OPTION_DB_VERSION     = 'emerge_mail_db_version';

	public function get_oauth_base_url(): string {
		return rtrim( EMERGE_MAIL_OAUTH_BASE_URL, '/' );
	}

	/** Throttle mode: rotate on every send (the original behaviour). */
	public const THROTTLE_MODE_ALWAYS = 'always';
	/** Throttle mode: rotate only during bursts — see Orchestrator::should_rotate(). */
	public const THROTTLE_MODE_BULK = 'bulk';

	public function is_throttle_enabled(): bool {
		return (bool) get_option( self::OPTION_THROTTLE_BULK, false );
	}

	/**
	 * When throttling applies. Defaults to "always" so sites that enabled
	 * throttle before the mode existed keep exactly the same behaviour.
	 */
	public function get_throttle_mode(): string {
		$mode = (string) get_option( self::OPTION_THROTTLE_MODE, self::THROTTLE_MODE_ALWAYS );
		return self::THROTTLE_MODE_BULK === $mode ? self::THROTTLE_MODE_BULK : self::THROTTLE_MODE_ALWAYS;
	}

	public function is_ignore_from_enabled(): bool {
		return (bool) get_option( self::OPTION_IGNORE_FROM, false );
	}

	public function is_reply_to_admin_enabled(): bool {
		return (bool) get_option( self::OPTION_REPLY_TO_ADMIN, false );
	}

	/**
	 * Whether to block sends to recipients with a recorded hard bounce or
	 * complaint (opt-in; off by default).
	 */
	public function is_bounce_suppression_enabled(): bool {
		return (bool) get_option( self::OPTION_SUPPRESS_BOUNCED, false );
	}

	/**
	 * Stored From name. Returns empty string when unset, in which case the
	 * caller should fall back to the site title.
	 */
	public function get_from_name(): string {
		return trim( (string) get_option( self::OPTION_FROM_NAME, '' ) );
	}

	/**
	 * @return array<int, string>
	 */
	public function get_suppressions(): array {
		$val = get_option( self::OPTION_SUPPRESSIONS, array() );
		if ( ! is_array( $val ) ) {
			return array();
		}
		return array_values( array_filter( $val, 'is_string' ) );
	}

	public function get_encryption_key(): string {
		$key = (string) get_option( self::OPTION_ENC_KEY, '' );
		if ( '' === $key ) {
			$key = Crypto::generate_key();
			update_option( self::OPTION_ENC_KEY, $key, false );
		}
		return $key;
	}

	public function crypto(): Crypto {
		return new Crypto( $this->get_encryption_key() );
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function update( array $data ): void {
		if ( array_key_exists( 'throttle_bulk', $data ) ) {
			update_option( self::OPTION_THROTTLE_BULK, (bool) $data['throttle_bulk'], false );
		}
		if ( array_key_exists( 'throttle_mode', $data ) ) {
			$mode = self::THROTTLE_MODE_BULK === $data['throttle_mode'] ? self::THROTTLE_MODE_BULK : self::THROTTLE_MODE_ALWAYS;
			update_option( self::OPTION_THROTTLE_MODE, $mode, false );
		}
		if ( array_key_exists( 'ignore_from', $data ) ) {
			update_option( self::OPTION_IGNORE_FROM, (bool) $data['ignore_from'], false );
		}
		if ( array_key_exists( 'reply_to_admin', $data ) ) {
			update_option( self::OPTION_REPLY_TO_ADMIN, (bool) $data['reply_to_admin'], false );
		}
		if ( array_key_exists( 'suppress_bounced', $data ) ) {
			update_option( self::OPTION_SUPPRESS_BOUNCED, (bool) $data['suppress_bounced'], false );
		}
		if ( array_key_exists( 'from_name', $data ) ) {
			$from_name = sanitize_text_field( (string) $data['from_name'] );
			update_option( self::OPTION_FROM_NAME, $from_name, false );
		}
		if ( array_key_exists( 'suppressions', $data ) && is_array( $data['suppressions'] ) ) {
			$allowed = array_keys( Suppression_Manager::definitions() );
			$clean   = array_values(
				array_unique(
					array_intersect(
						array_map( 'strval', $data['suppressions'] ),
						$allowed
					)
				)
			);
			update_option( self::OPTION_SUPPRESSIONS, $clean, false );
		}
	}
}
