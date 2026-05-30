<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Abstract_Mail_Provider;
use Emerge_Mail\Message;

defined( 'ABSPATH' ) || exit;

class Microsoft_Provider extends Abstract_Mail_Provider {

	public function get_provider_id(): string {
		return 'microsoft';
	}

	public function send( array $connection, Message $message ) {
		$connection = $this->ensure_fresh_connection( $connection );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$content = '' !== $message->html ? $message->html : $message->text;
		$content = $this->to_utf8( $content, $message->charset );

		$payload = array(
			'message' => array(
				'subject' => $this->to_utf8( $message->subject, $message->charset ),
				'body'    => array(
					'contentType' => '' !== $message->html ? 'HTML' : 'Text',
					'content'     => $content,
				),
				'toRecipients' => $this->recipients( $message->to ),
			),
			/**
			 * Filters whether Microsoft Graph saves the outbound message to the
			 * sender's Sent Items folder. Shared/automation mailboxes often want
			 * this disabled.
			 *
			 * @param bool                 $save       Default true.
			 * @param array<string, mixed> $connection The connection sending the message.
			 * @param Message              $message    The message being sent.
			 */
			'saveToSentItems' => (bool) apply_filters( 'emerge_mail_microsoft_save_to_sent', true, $connection, $message ),
		);

		if ( ! empty( $message->cc ) ) {
			$payload['message']['ccRecipients'] = $this->recipients( $message->cc );
		}
		if ( ! empty( $message->bcc ) ) {
			$payload['message']['bccRecipients'] = $this->recipients( $message->bcc );
		}
		if ( null !== $message->from ) {
			$payload['message']['from'] = array(
				'emailAddress' => $this->email_address( $message->from ),
			);
		}
		if ( null !== $message->reply_to ) {
			$payload['message']['replyTo'] = array(
				array( 'emailAddress' => $this->email_address( $message->reply_to ) ),
			);
		}
		if ( ! empty( $message->attachments ) ) {
			$atts = $this->graph_attachments( $message->attachments );
			if ( ! empty( $atts ) ) {
				$payload['message']['attachments'] = $atts;
			}
		}

		$endpoint = 'https://graph.microsoft.com/v1.0/me/sendMail';
		$args     = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_send_timeout', 30, 'microsoft' ),
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->access_token( $connection ),
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( $payload ),
		);

		/**
		 * Filters the wp_remote_post arguments before each outbound API call.
		 * Useful for setting a custom User-Agent, disabling SSL verification on
		 * staging, or routing through an outbound HTTP proxy.
		 *
		 * @param array<string, mixed> $args     wp_remote_post arguments.
		 * @param string               $provider Provider id ('gmail' or 'microsoft').
		 * @param string               $endpoint Full request URL.
		 */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'microsoft', $endpoint );

		$response = wp_remote_post( $endpoint, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 400 ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			$msg  = is_array( $body ) ? ( $body['error']['message'] ?? 'Graph error' ) : 'Graph error';
			if ( 401 === $code ) {
				return new \WP_Error( 'emerge_auth_expired', (string) $msg );
			}
			return new \WP_Error( 'emerge_microsoft', (string) $msg );
		}

		return array( 'provider_message_id' => 'graph-' . wp_generate_password( 8, false ) );
	}

	public function validate( array $connection ) {
		$connection = $this->ensure_fresh_connection( $connection );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$endpoint = 'https://graph.microsoft.com/v1.0/me';
		$args     = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_validate_timeout', 15, 'microsoft' ),
			'headers' => array( 'Authorization' => 'Bearer ' . $this->access_token( $connection ) ),
		);

		/** This filter is documented in the send() method above. */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'microsoft', $endpoint );

		$response = wp_remote_get( $endpoint, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( wp_remote_retrieve_response_code( $response ) >= 400 ) {
			return new \WP_Error( 'emerge_validate_failed', __( 'Microsoft token validation failed.', 'emerge-mail' ) );
		}

		return true;
	}

	/**
	 * @param array<int, array{email: string, name?: string}> $list
	 */
	private function recipients( array $list ): array {
		return array_map(
			fn( $addr ) => array( 'emailAddress' => $this->email_address( $addr ) ),
			$list
		);
	}

	/**
	 * @param array{email: string, name?: string} $addr
	 * @return array<string, string>
	 */
	private function email_address( array $addr ): array {
		$out = array( 'address' => $addr['email'] );
		if ( ! empty( $addr['name'] ) ) {
			$out['name'] = $addr['name'];
		}
		return $out;
	}

	/**
	 * Graph speaks JSON, which is UTF-8 over the wire. If the caller declared
	 * a different charset for their message body, transcode here so the JSON
	 * is well-formed and the recipient sees the right characters.
	 */
	private function to_utf8( string $body, string $charset ): string {
		if ( '' === $body || 0 === strcasecmp( $charset, 'UTF-8' ) ) {
			return $body;
		}
		if ( ! function_exists( 'mb_convert_encoding' ) ) {
			return $body;
		}
		$converted = @mb_convert_encoding( $body, 'UTF-8', $charset );
		return is_string( $converted ) ? $converted : $body;
	}

	/**
	 * Build Graph fileAttachment objects. Files that fail to read are skipped;
	 * oversized files are sent as-is and Graph rejects them (which triggers
	 * the mailer's fallback to default WordPress mail delivery).
	 *
	 * @param array<int, array{path: string, filename: string, mime: string}> $attachments
	 * @return array<int, array<string, string>>
	 */
	private function graph_attachments( array $attachments ): array {
		$out = array();
		foreach ( $attachments as $att ) {
			$contents = @file_get_contents( $att['path'] );
			if ( false === $contents ) {
				continue;
			}
			$out[] = array(
				'@odata.type'  => '#microsoft.graph.fileAttachment',
				'name'         => $att['filename'],
				'contentType'  => $att['mime'],
				'contentBytes' => base64_encode( $contents ),
			);
		}
		return $out;
	}
}
