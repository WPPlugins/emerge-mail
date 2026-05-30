<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Abstract_Mail_Provider;
use Emerge_Mail\Message;

defined( 'ABSPATH' ) || exit;

class Gmail_Provider extends Abstract_Mail_Provider {

	public function get_provider_id(): string {
		return 'gmail';
	}

	public function send( array $connection, Message $message ) {
		$connection = $this->ensure_fresh_connection( $connection );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$raw     = Mime_Builder::build( $message );
		$encoded = rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );

		$endpoint = 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send';
		$args     = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_send_timeout', 30, 'gmail' ),
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->access_token( $connection ),
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( array( 'raw' => $encoded ) ),
		);

		/** This filter is documented in includes/providers/class-microsoft-provider.php */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'gmail', $endpoint );

		$response = wp_remote_post( $endpoint, $args );

		return $this->parse_api_response( $response, 'gmail' );
	}

	public function validate( array $connection ) {
		$connection = $this->ensure_fresh_connection( $connection );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$endpoint = 'https://www.googleapis.com/oauth2/v2/userinfo';
		$args     = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_validate_timeout', 15, 'gmail' ),
			'headers' => array( 'Authorization' => 'Bearer ' . $this->access_token( $connection ) ),
		);

		/** This filter is documented in includes/providers/class-microsoft-provider.php */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'gmail', $endpoint );

		$response = wp_remote_get( $endpoint, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( wp_remote_retrieve_response_code( $response ) >= 400 ) {
			return new \WP_Error( 'emerge_validate_failed', __( 'Gmail token validation failed.', 'emerge-mail' ) );
		}

		return true;
	}

	/**
	 * @param array<string, mixed>|\WP_Error $response
	 * @return array{provider_message_id: string}|\WP_Error
	 */
	private function parse_api_response( $response, string $code_prefix ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 ) {
			$msg = is_array( $body ) ? ( $body['error']['message'] ?? 'API error' ) : 'API error';
			if ( 401 === $code ) {
				return new \WP_Error( 'emerge_auth_expired', (string) $msg );
			}
			return new \WP_Error( 'emerge_' . $code_prefix, (string) $msg );
		}

		return array( 'provider_message_id' => (string) ( $body['id'] ?? 'unknown' ) );
	}
}
