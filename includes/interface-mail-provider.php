<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Provider adapter for direct API sending from WordPress.
 */
interface Mail_Provider_Interface {

	public function get_provider_id(): string;

	/**
	 * @param array<string, mixed> $connection Connection row from Connection_Store.
	 * @return array{provider_message_id: string}|\WP_Error
	 */
	public function send( array $connection, Message $message );

	/**
	 * Refresh tokens via OAuth proxy; returns updated token fields.
	 *
	 * @param array<string, mixed> $connection
	 * @return array{access_token: string, refresh_token: string, expiry: int}|\WP_Error
	 */
	public function refresh_token( array $connection );

	/**
	 * @param array<string, mixed> $connection
	 * @return true|\WP_Error
	 */
	public function validate( array $connection );
}
