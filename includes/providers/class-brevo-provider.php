<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Abstract_Api_Key_Provider;
use Emerge_Mail\Message;
use Emerge_Mail\Webhook_Provider_Interface;

defined( 'ABSPATH' ) || exit;

/**
 * Brevo (formerly Sendinblue) Transactional Email v3.
 *
 * Auth: `api-key` request header (Brevo's own header, not Bearer).
 * Endpoint: POST https://api.brevo.com/v3/smtp/email
 *
 * Validation: GET /v3/account — returns the account profile when the
 * key is live.
 */
class Brevo_Provider extends Abstract_Api_Key_Provider implements Webhook_Provider_Interface {

	public function get_provider_id(): string {
		return 'brevo';
	}

	/**
	 * Brevo posts one transactional event per request as a flat JSON object
	 * (https://developers.brevo.com/docs/transactional-webhooks). The id field
	 * (`message-id`) matches the `messageId` returned at send time verbatim
	 * (brackets included), so it correlates directly.
	 *
	 * @return array<int, array{email: string, disposition: string, message_id: string, reason: string, event: string}>
	 */
	public function parse_webhook( \WP_REST_Request $request ): array {
		$e = $request->get_json_params();
		if ( ! is_array( $e ) ) {
			return array();
		}

		$event = (string) ( $e['event'] ?? '' );
		$email = (string) ( $e['email'] ?? '' );
		$mid   = (string) ( $e['message-id'] ?? $e['messageId'] ?? '' );
		$reason = (string) ( $e['reason'] ?? '' );

		$disposition = match ( $event ) {
			'hard_bounce', 'invalid_email'             => 'hard',
			'soft_bounce', 'blocked', 'deferred', 'error' => 'soft',
			'spam', 'complaint'                        => 'complaint',
			default                                    => '',
		};

		if ( '' === $disposition || '' === $email ) {
			return array();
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
		$api_key = $this->credential( $connection, 'api_key' );
		if ( '' === $api_key ) {
			return new \WP_Error( 'emerge_brevo', __( 'Brevo API key missing on this connection.', 'emerge-mail' ) );
		}

		$payload = $this->build_payload( $connection, $message );

		$endpoint = 'https://api.brevo.com/v3/smtp/email';
		$args     = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_send_timeout', 30, 'brevo' ),
			'headers' => array(
				'api-key'      => $api_key,
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode( $payload ),
		);

		/** This filter is documented in includes/providers/class-microsoft-provider.php */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'brevo', $endpoint );

		$response = wp_remote_post( $endpoint, $args );

		return $this->parse_json_response(
			$response,
			'brevo',
			static function ( $body ): string {
				if ( ! is_array( $body ) ) {
					return 'Brevo error';
				}
				return (string) ( $body['message'] ?? $body['code'] ?? 'Brevo error' );
			}
		);
	}

	public function validate( array $connection ) {
		$api_key = $this->credential( $connection, 'api_key' );
		if ( '' === $api_key ) {
			return new \WP_Error( 'emerge_validate_failed', __( 'Brevo API key missing.', 'emerge-mail' ) );
		}

		$endpoint = 'https://api.brevo.com/v3/account';
		$args     = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_validate_timeout', 15, 'brevo' ),
			'headers' => array(
				'api-key' => $api_key,
				'Accept'  => 'application/json',
			),
		);

		/** This filter is documented in includes/providers/class-microsoft-provider.php */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'brevo', $endpoint );

		$response = wp_remote_get( $endpoint, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 400 ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			$msg  = is_array( $body ) ? (string) ( $body['message'] ?? __( 'Brevo validation failed.', 'emerge-mail' ) ) : __( 'Brevo validation failed.', 'emerge-mail' );
			return new \WP_Error( 'emerge_validate_failed', $msg );
		}
		return true;
	}

	/**
	 * @param array<string, mixed> $connection
	 * @return array<string, mixed>
	 */
	private function build_payload( array $connection, Message $message ): array {
		$from = $message->from ?? array( 'email' => (string) ( $connection['email'] ?? '' ) );

		$payload = array(
			'sender'  => $this->address( $from ),
			'to'      => array_map( fn( $addr ) => $this->address( $addr ), $message->to ),
			'subject' => $message->subject,
		);
		if ( '' !== $message->html ) {
			$payload['htmlContent'] = $message->html;
		}
		if ( '' !== $message->text ) {
			$payload['textContent'] = $message->text;
		}
		if ( ! empty( $message->cc ) ) {
			$payload['cc'] = array_map( fn( $addr ) => $this->address( $addr ), $message->cc );
		}
		if ( ! empty( $message->bcc ) ) {
			$payload['bcc'] = array_map( fn( $addr ) => $this->address( $addr ), $message->bcc );
		}
		if ( null !== $message->reply_to ) {
			$payload['replyTo'] = $this->address( $message->reply_to );
		}
		if ( ! empty( $message->headers ) ) {
			$payload['headers'] = $message->headers;
		}
		if ( ! empty( $message->attachments ) ) {
			$payload['attachment'] = $this->attachments( $message->attachments );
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
				'content' => base64_encode( $contents ),
				'name'    => $att['filename'],
			);
		}
		return $out;
	}
}
