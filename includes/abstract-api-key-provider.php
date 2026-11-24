<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Base for "bring-your-own-key" providers — SendGrid, Mailgun, Amazon SES,
 * Brevo, Generic SMTP. These speak the same `Mail_Provider_Interface`
 * contract as the OAuth providers (Gmail / Microsoft) so the orchestrator
 * picks them up without any special-casing in the send loop.
 *
 * Key differences from {@see Abstract_Mail_Provider}:
 *  - No token lifecycle. `refresh_token()` returns a WP_Error so the
 *    orchestrator's auth-expired refresh-and-retry path is a no-op for
 *    these connections. A bad key needs operator action, not a refresh.
 *  - Credentials live in the `credentials` array on the connection row
 *    rather than `access_token` / `refresh_token`. {@see credentials()}
 *    gives subclasses a typed-ish accessor.
 *
 * Subclasses implement the two real methods: `send()` and `validate()`.
 */
abstract class Abstract_Api_Key_Provider implements Mail_Provider_Interface {

	public function __construct(
		protected readonly Settings $settings,
	) {}

	/**
	 * @param array<string, mixed> $connection
	 * @return array{access_token: string, refresh_token: string, expiry: int}|\WP_Error
	 */
	public function refresh_token( array $connection ) {
		// API-key providers don't rotate credentials on a schedule. A
		// validation failure means the key is wrong (revoked / typo /
		// permissions changed) — the operator has to fix it manually.
		// Returning a WP_Error here makes the orchestrator skip the
		// retry-after-refresh path cleanly for this connection type.
		return new \WP_Error(
			'emerge_no_refresh',
			__( 'API-key connections can’t be refreshed automatically. Connect Emerge and add this sender there to keep sending from it.', 'emerge-mail' )
		);
	}

	/**
	 * Read a credential field from the connection row, with the same
	 * defensive coercion the OAuth path uses for tokens.
	 *
	 * @param array<string, mixed> $connection
	 */
	protected function credential( array $connection, string $key, string $default = '' ): string {
		$creds = is_array( $connection['credentials'] ?? null ) ? $connection['credentials'] : array();
		return (string) ( $creds[ $key ] ?? $default );
	}

	/**
	 * @param array<string, mixed> $connection
	 * @return array<string, mixed>
	 */
	protected function credentials( array $connection ): array {
		return is_array( $connection['credentials'] ?? null ) ? $connection['credentials'] : array();
	}

	/**
	 * Standard error-from-HTTP-response shape used by the JSON-API
	 * providers (SendGrid / Mailgun / Brevo / SES). Maps 401/403 to
	 * `emerge_auth_expired` so the orchestrator marks the connection
	 * expired (instead of retrying with a refresh that can't help).
	 *
	 * @param array<string, mixed>|\WP_Error $response wp_remote_*  return.
	 * @param string                         $code_prefix Used as the second
	 *                                       segment of the WP_Error code
	 *                                       for any non-auth failure.
	 * @param callable|null                  $extract_message Optional callback
	 *                                       receiving the decoded body (or
	 *                                       null) and returning a message string.
	 * @return array{provider_message_id: string}|\WP_Error
	 */
	protected function parse_json_response( $response, string $code_prefix, ?callable $extract_message = null ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 ) {
			$msg = null !== $extract_message
				? (string) $extract_message( is_array( $body ) ? $body : null )
				: ( is_array( $body ) && isset( $body['message'] ) ? (string) $body['message'] : 'API error' );
			if ( 401 === $code || 403 === $code ) {
				return new \WP_Error( 'emerge_auth_expired', $msg );
			}
			return new \WP_Error( 'emerge_' . $code_prefix, $msg );
		}

		$id = '';
		if ( is_array( $body ) ) {
			$id = (string) ( $body['id'] ?? $body['messageId'] ?? $body['MessageId'] ?? '' );
		}
		if ( '' === $id ) {
			// Some providers (SendGrid 202, Mailgun) return the id in a
			// header or as text. Synthesize an id so the caller can still
			// correlate. Logging integrations get the real one via the
			// after-send-attempt hook on inspection of $response.
			$id = $code_prefix . '-' . wp_generate_password( 12, false );
		}
		return array( 'provider_message_id' => $id );
	}
}
