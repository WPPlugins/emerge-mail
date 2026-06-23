<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Abstract_Api_Key_Provider;
use Emerge_Mail\Message;
use Emerge_Mail\Webhook_Provider_Interface;

defined( 'ABSPATH' ) || exit;

/**
 * Mailgun Messages API.
 *
 * Auth: Basic auth — username `api`, password = Mailgun API key.
 * Endpoint: POST https://api.mailgun.net/v3/{domain}/messages
 *   (or https://api.eu.mailgun.net/v3/{domain}/messages for EU accounts).
 *
 * Validation: GET https://api.mailgun.net/v3/domains/{domain} — fails on
 * unknown domain, wrong region, or wrong key.
 *
 * Uses multipart/form-data so attachments ride in the same request as
 * the body. PHP's wp_remote_post serializes arrays into multipart for us.
 */
class Mailgun_Provider extends Abstract_Api_Key_Provider implements Webhook_Provider_Interface {

	public function get_provider_id(): string {
		return 'mailgun';
	}

	/**
	 * Mailgun posts one event per request as JSON under `event-data`
	 * (https://documentation.mailgun.com/docs/mailgun/user-manual/events/).
	 * The stored send id is the Message-Id header stripped of angle brackets,
	 * matching `event-data.message.headers.message-id` after the same strip.
	 *
	 * @return array<int, array{email: string, disposition: string, message_id: string, reason: string, event: string}>
	 */
	public function parse_webhook( \WP_REST_Request $request ): array {
		$body = $request->get_json_params();
		$data = is_array( $body ) ? ( $body['event-data'] ?? null ) : null;
		if ( ! is_array( $data ) ) {
			return array();
		}

		$event = (string) ( $data['event'] ?? '' );
		$email = (string) ( $data['recipient'] ?? '' );

		$disposition = '';
		if ( 'failed' === $event ) {
			$disposition = ( 'temporary' === (string) ( $data['severity'] ?? '' ) ) ? 'soft' : 'hard';
		} elseif ( 'complained' === $event ) {
			$disposition = 'complaint';
		}
		if ( '' === $disposition || '' === $email ) {
			return array();
		}

		$mid = '';
		if ( isset( $data['message']['headers']['message-id'] ) ) {
			$mid = trim( (string) $data['message']['headers']['message-id'], '<>' );
		}

		$reason = (string) ( $data['reason'] ?? '' );
		if ( '' === $reason && isset( $data['delivery-status']['message'] ) ) {
			$reason = (string) $data['delivery-status']['message'];
		}

		return array(
			array(
				'email'       => $email,
				'disposition' => $disposition,
				'message_id'  => $mid,
				'reason'      => $reason,
				'event'       => $event,
			),
		);
	}

	public function send( array $connection, Message $message ) {
		$creds = $this->credentials( $connection );
		[ $api_key, $domain, $region ] = array(
			(string) ( $creds['api_key'] ?? '' ),
			(string) ( $creds['domain'] ?? '' ),
			(string) ( $creds['region'] ?? 'us' ),
		);
		if ( '' === $api_key || '' === $domain ) {
			return new \WP_Error( 'emerge_mailgun', __( 'Mailgun API key or domain missing on this connection.', 'emerge-mail' ) );
		}

		$endpoint = $this->base_url( $region ) . '/v3/' . rawurlencode( $domain ) . '/messages';

		// Mailgun accepts attachments only via multipart/form-data; for sends
		// without attachments we still use multipart to keep the codepath
		// consistent. PHPMailer-style array-with-curlfile handling for
		// wp_remote_post requires manual boundary construction.
		$boundary = wp_generate_password( 24, false );
		$body     = $this->build_multipart_body( $connection, $message, $boundary );

		$args = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_send_timeout', 30, 'mailgun' ),
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( 'api:' . $api_key ),
				'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
			),
			'body'    => $body,
		);

		/** This filter is documented in includes/providers/class-microsoft-provider.php */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'mailgun', $endpoint );

		$response = wp_remote_post( $endpoint, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code      = wp_remote_retrieve_response_code( $response );
		$body_dec  = json_decode( wp_remote_retrieve_body( $response ), true );
		$body_arr  = is_array( $body_dec ) ? $body_dec : array();
		if ( $code >= 400 ) {
			$msg = (string) ( $body_arr['message'] ?? sprintf( 'Mailgun HTTP %d', $code ) );
			if ( 401 === $code || 403 === $code ) {
				return new \WP_Error( 'emerge_auth_expired', $msg );
			}
			return new \WP_Error( 'emerge_mailgun', $msg );
		}
		$id = (string) ( $body_arr['id'] ?? '' );
		return array(
			'provider_message_id' => '' !== $id ? trim( $id, '<>' ) : 'mailgun-' . wp_generate_password( 12, false ),
		);
	}

	public function validate( array $connection ) {
		$creds = $this->credentials( $connection );
		[ $api_key, $domain, $region ] = array(
			(string) ( $creds['api_key'] ?? '' ),
			(string) ( $creds['domain'] ?? '' ),
			(string) ( $creds['region'] ?? 'us' ),
		);
		if ( '' === $api_key || '' === $domain ) {
			return new \WP_Error( 'emerge_validate_failed', __( 'Mailgun API key or domain missing.', 'emerge-mail' ) );
		}

		$endpoint = $this->base_url( $region ) . '/v3/domains/' . rawurlencode( $domain );
		$args     = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_validate_timeout', 15, 'mailgun' ),
			'headers' => array( 'Authorization' => 'Basic ' . base64_encode( 'api:' . $api_key ) ),
		);

		/** This filter is documented in includes/providers/class-microsoft-provider.php */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'mailgun', $endpoint );

		$response = wp_remote_get( $endpoint, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 400 ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			$msg  = is_array( $body ) ? (string) ( $body['message'] ?? __( 'Mailgun validation failed.', 'emerge-mail' ) ) : __( 'Mailgun validation failed.', 'emerge-mail' );
			return new \WP_Error( 'emerge_validate_failed', $msg );
		}
		return true;
	}

	private function base_url( string $region ): string {
		return 'eu' === strtolower( $region ) ? 'https://api.eu.mailgun.net' : 'https://api.mailgun.net';
	}

	/**
	 * Build a multipart/form-data body by hand. wp_remote_post's `body` array
	 * mode produces application/x-www-form-urlencoded, which can't carry
	 * attachments — so we serialize parts ourselves.
	 *
	 * @param array<string, mixed> $connection
	 */
	private function build_multipart_body( array $connection, Message $message, string $boundary ): string {
		$parts = array();

		$from = $message->from ?? array( 'email' => (string) ( $connection['email'] ?? '' ) );
		$parts[] = $this->field_part( $boundary, 'from', $this->format_address( $from ) );
		foreach ( $message->to as $addr ) {
			$parts[] = $this->field_part( $boundary, 'to', $this->format_address( $addr ) );
		}
		foreach ( $message->cc as $addr ) {
			$parts[] = $this->field_part( $boundary, 'cc', $this->format_address( $addr ) );
		}
		foreach ( $message->bcc as $addr ) {
			$parts[] = $this->field_part( $boundary, 'bcc', $this->format_address( $addr ) );
		}
		if ( null !== $message->reply_to ) {
			$parts[] = $this->field_part( $boundary, 'h:Reply-To', $this->format_address( $message->reply_to ) );
		}
		$parts[] = $this->field_part( $boundary, 'subject', $message->subject );
		if ( '' !== $message->text ) {
			$parts[] = $this->field_part( $boundary, 'text', $message->text );
		}
		if ( '' !== $message->html ) {
			$parts[] = $this->field_part( $boundary, 'html', $message->html );
		}
		foreach ( $message->headers as $name => $value ) {
			$parts[] = $this->field_part( $boundary, 'h:' . $name, (string) $value );
		}

		foreach ( $message->attachments as $att ) {
			$contents = @file_get_contents( $att['path'] );
			if ( false === $contents ) {
				continue;
			}
			$parts[] = $this->file_part( $boundary, 'attachment', $att['filename'], $att['mime'], $contents );
		}

		return implode( '', $parts ) . '--' . $boundary . "--\r\n";
	}

	private function field_part( string $boundary, string $name, string $value ): string {
		return sprintf(
			"--%s\r\nContent-Disposition: form-data; name=\"%s\"\r\n\r\n%s\r\n",
			$boundary,
			$name,
			$value
		);
	}

	private function file_part( string $boundary, string $name, string $filename, string $mime, string $contents ): string {
		return sprintf(
			"--%s\r\nContent-Disposition: form-data; name=\"%s\"; filename=\"%s\"\r\nContent-Type: %s\r\n\r\n%s\r\n",
			$boundary,
			$name,
			$filename,
			$mime,
			$contents
		);
	}

	/**
	 * @param array{email: string, name?: string} $addr
	 */
	private function format_address( array $addr ): string {
		$email = (string) ( $addr['email'] ?? '' );
		$name  = (string) ( $addr['name'] ?? '' );
		return '' !== $name ? sprintf( '%s <%s>', $name, $email ) : $email;
	}
}
