<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Abstract_Api_Key_Provider;
use Emerge_Mail\Message;
use Emerge_Mail\Webhook_Provider_Interface;

defined( 'ABSPATH' ) || exit;

/**
 * SendGrid v3 Mail Send.
 *
 * Auth: Bearer <SendGrid API key>.
 * Endpoint: POST https://api.sendgrid.com/v3/mail/send (always returns 202
 * with empty body on success).
 *
 * Validation: GET /v3/user/profile — confirms the key is live and has at
 * least "Mail Send" permission (which is enough; SendGrid keys with
 * insufficient scope 403 on send anyway).
 */
class SendGrid_Provider extends Abstract_Api_Key_Provider implements Webhook_Provider_Interface {

	public function get_provider_id(): string {
		return 'sendgrid';
	}

	/**
	 * SendGrid's Event Webhook posts a JSON array of event objects
	 * (https://docs.sendgrid.com/for-developers/tracking-events/event). The
	 * `sg_message_id` is `<X-Message-Id>.<recv suffix>`; the part before the
	 * first dot matches the id we store from the send response's X-Message-Id.
	 *
	 * @return array<int, array{email: string, disposition: string, message_id: string, reason: string, event: string}>
	 */
	public function parse_webhook( \WP_REST_Request $request ): array {
		$events = $request->get_json_params();
		if ( ! is_array( $events ) ) {
			return array();
		}

		$out = array();
		foreach ( $events as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$event = (string) ( $e['event'] ?? '' );
			$email = (string) ( $e['email'] ?? '' );

			$disposition = match ( $event ) {
				// `type` is 'bounce' (permanent) or 'blocked' (transient).
				'bounce'     => ( 'blocked' === (string) ( $e['type'] ?? '' ) ) ? 'soft' : 'hard',
				'dropped'    => 'hard',
				'deferred'   => 'soft',
				'spamreport' => 'complaint',
				default      => '',
			};
			if ( '' === $disposition || '' === $email ) {
				continue;
			}

			$mid = (string) ( $e['sg_message_id'] ?? '' );
			$dot = strpos( $mid, '.' );
			if ( false !== $dot ) {
				$mid = substr( $mid, 0, $dot );
			}

			$out[] = array(
				'email'       => $email,
				'disposition' => $disposition,
				'message_id'  => $mid,
				'reason'      => (string) ( $e['reason'] ?? '' ),
				'event'       => $event,
			);
		}

		return $out;
	}

	public function send( array $connection, Message $message ) {
		$api_key = $this->credential( $connection, 'api_key' );
		if ( '' === $api_key ) {
			return new \WP_Error( 'emerge_sendgrid', __( 'SendGrid API key missing on this connection.', 'emerge-mail' ) );
		}

		$payload = $this->build_payload( $connection, $message );

		$endpoint = 'https://api.sendgrid.com/v3/mail/send';
		$args     = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_send_timeout', 30, 'sendgrid' ),
			'headers' => array(
				'Authorization' => 'Bearer ' . $api_key,
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( $payload ),
		);

		/** This filter is documented in includes/providers/class-microsoft-provider.php */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'sendgrid', $endpoint );

		$response = wp_remote_post( $endpoint, $args );

		// SendGrid returns 202 Accepted with an empty body on success and
		// the message id only in the X-Message-Id header. Parse the
		// header explicitly because the JSON-parser fallback in the base
		// class can't pull it out of a body that isn't JSON.
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 400 ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			return $this->translate_error( $code, $body );
		}
		$id = (string) wp_remote_retrieve_header( $response, 'x-message-id' );
		return array(
			'provider_message_id' => '' !== $id ? $id : 'sendgrid-' . wp_generate_password( 12, false ),
		);
	}

	public function validate( array $connection ) {
		$api_key = $this->credential( $connection, 'api_key' );
		if ( '' === $api_key ) {
			return new \WP_Error( 'emerge_validate_failed', __( 'SendGrid API key missing.', 'emerge-mail' ) );
		}

		$endpoint = 'https://api.sendgrid.com/v3/user/profile';
		$args     = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_validate_timeout', 15, 'sendgrid' ),
			'headers' => array( 'Authorization' => 'Bearer ' . $api_key ),
		);

		/** This filter is documented in includes/providers/class-microsoft-provider.php */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'sendgrid', $endpoint );

		$response = wp_remote_get( $endpoint, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 400 ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			return new \WP_Error(
				'emerge_validate_failed',
				$this->extract_error_message( $body, __( 'SendGrid key validation failed.', 'emerge-mail' ) )
			);
		}
		return true;
	}

	/**
	 * @param array<string, mixed> $connection
	 * @return array<string, mixed>
	 */
	private function build_payload( array $connection, Message $message ): array {
		$personalization = array(
			'to' => array_map(
				fn( $addr ) => $this->address( $addr ),
				$message->to,
			),
		);
		if ( ! empty( $message->cc ) ) {
			$personalization['cc'] = array_map( fn( $addr ) => $this->address( $addr ), $message->cc );
		}
		if ( ! empty( $message->bcc ) ) {
			$personalization['bcc'] = array_map( fn( $addr ) => $this->address( $addr ), $message->bcc );
		}

		$from = $message->from ?? array( 'email' => (string) ( $connection['email'] ?? '' ) );

		$content = array();
		if ( '' !== $message->text ) {
			$content[] = array( 'type' => 'text/plain', 'value' => $message->text );
		}
		if ( '' !== $message->html ) {
			$content[] = array( 'type' => 'text/html', 'value' => $message->html );
		}
		if ( empty( $content ) ) {
			$content[] = array( 'type' => 'text/plain', 'value' => '' );
		}

		$payload = array(
			'personalizations' => array( $personalization ),
			'from'             => $this->address( $from ),
			'subject'          => $message->subject,
			'content'          => $content,
		);

		if ( null !== $message->reply_to ) {
			$payload['reply_to'] = $this->address( $message->reply_to );
		}
		if ( ! empty( $message->attachments ) ) {
			$payload['attachments'] = $this->attachments( $message->attachments );
		}

		return $payload;
	}

	/**
	 * @param array{email: string, name?: string} $addr
	 * @return array<string, string>
	 */
	private function address( array $addr ): array {
		$out = array( 'email' => (string) ( $addr['email'] ?? '' ) );
		if ( ! empty( $addr['name'] ) ) {
			$out['name'] = (string) $addr['name'];
		}
		return $out;
	}

	/**
	 * @param array<int, array{path: string, filename: string, mime: string}> $attachments
	 * @return array<int, array<string, string>>
	 */
	private function attachments( array $attachments ): array {
		$out = array();
		foreach ( $attachments as $att ) {
			$contents = @file_get_contents( $att['path'] );
			if ( false === $contents ) {
				continue;
			}
			$out[] = array(
				'content'  => base64_encode( $contents ),
				'filename' => $att['filename'],
				'type'     => $att['mime'],
			);
		}
		return $out;
	}

	/**
	 * @param mixed $body Decoded JSON body, or null.
	 */
	private function extract_error_message( $body, string $fallback ): string {
		if ( ! is_array( $body ) ) {
			return $fallback;
		}
		if ( isset( $body['errors'][0]['message'] ) ) {
			return (string) $body['errors'][0]['message'];
		}
		if ( isset( $body['error'] ) ) {
			return is_string( $body['error'] ) ? $body['error'] : $fallback;
		}
		return $fallback;
	}

	/**
	 * @param mixed $body Decoded JSON body, or null.
	 */
	private function translate_error( int $code, $body ): \WP_Error {
		$msg = $this->extract_error_message( $body, sprintf( 'SendGrid HTTP %d', $code ) );
		if ( 401 === $code || 403 === $code ) {
			return new \WP_Error( 'emerge_auth_expired', $msg );
		}
		return new \WP_Error( 'emerge_sendgrid', $msg );
	}
}
