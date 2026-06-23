<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Abstract_Mail_Provider;
use Emerge_Mail\Message;
use Emerge_Mail\Webhook_Provider_Interface;

defined( 'ABSPATH' ) || exit;

class Gmail_Provider extends Abstract_Mail_Provider implements Webhook_Provider_Interface {

	public function get_provider_id(): string {
		return 'gmail';
	}

	/**
	 * Gmail can't push webhooks — bounces come back as DSN messages in the
	 * mailbox. An external Apps Script (see admin/assets/gmail-bounce-forwarder.gs)
	 * reads and classifies them, then POSTs an Emerge-native payload here:
	 *
	 *   { "emerge_source": "gmail", "mailbox": "you@gmail.com",
	 *     "events": [ { "email", "disposition", "message_id", "reason" } ] }
	 *
	 * The events are already normalized, so this just validates and passes
	 * them through, tagging each with the reporting mailbox so the controller
	 * can correlate to the connection.
	 *
	 * @return array<int, array{email: string, disposition: string, message_id: string, reason: string, event: string, mailbox: string, subject: string}>
	 */
	public function parse_webhook( \WP_REST_Request $request ): array {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || empty( $body['events'] ) || ! is_array( $body['events'] ) ) {
			return array();
		}

		$mailbox = (string) ( $body['mailbox'] ?? '' );
		$out     = array();
		foreach ( $body['events'] as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$email       = (string) ( $e['email'] ?? '' );
			$disposition = (string) ( $e['disposition'] ?? '' );
			if ( '' === $email || ! in_array( $disposition, array( 'hard', 'soft', 'complaint' ), true ) ) {
				continue;
			}
			$out[] = array(
				'email'       => $email,
				'disposition' => $disposition,
				'message_id'  => (string) ( $e['message_id'] ?? '' ),
				'reason'      => (string) ( $e['reason'] ?? '' ),
				'event'       => (string) ( $e['event'] ?? 'gmail_dsn' ),
				'mailbox'     => $mailbox,
				'subject'     => (string) ( $e['subject'] ?? '' ),
			);
		}
		return $out;
	}

	public function send( array $connection, Message $message ) {
		$connection = $this->ensure_fresh_connection( $connection );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$raw = Mime_Builder::build( $message );

		// Stamp a Message-ID we control (unless the caller already set one) and
		// store it as the correlation id. Gmail's API id never appears in a
		// bounce, but the RFC Message-ID is quoted back in the DSN's original
		// headers — so this is what lets an inbound Gmail bounce link to its
		// send. Gmail preserves a Message-ID supplied on an API send.
		if ( preg_match( '/^Message-ID:\s*(<[^>]+>)/im', $raw, $m ) ) {
			$message_id = $m[1];
		} else {
			$message_id = sprintf( '<emerge-%s@%s>', wp_generate_uuid4(), self::message_id_host( $message ) );
			$needle     = 'MIME-Version: 1.0';
			$pos        = strpos( $raw, $needle );
			$raw        = ( false !== $pos )
				? substr_replace( $raw, 'Message-ID: ' . $message_id . "\r\n" . $needle, $pos, strlen( $needle ) )
				: 'Message-ID: ' . $message_id . "\r\n" . $raw;
		}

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

		$result = $this->parse_api_response( $response, 'gmail' );
		if ( is_array( $result ) ) {
			// Prefer our RFC Message-ID over Gmail's internal API id so bounce
			// DSNs (which only carry the Message-ID) can be correlated.
			$result['provider_message_id'] = $message_id;
		}
		return $result;
	}

	/**
	 * Host part for a generated Message-ID — the sender's domain when known,
	 * otherwise the site host.
	 */
	private static function message_id_host( Message $message ): string {
		$email = (string) ( $message->from['email'] ?? '' );
		$at    = strrpos( $email, '@' );
		if ( false !== $at ) {
			$host = substr( $email, $at + 1 );
			if ( '' !== $host ) {
				return $host;
			}
		}
		$host = wp_parse_url( (string) home_url(), PHP_URL_HOST );
		return is_string( $host ) && '' !== $host ? $host : 'localhost';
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
