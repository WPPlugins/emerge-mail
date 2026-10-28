<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Abstract_Api_Key_Provider;
use Emerge_Mail\Message;
use Emerge_Mail\Webhook_Provider_Interface;

defined( 'ABSPATH' ) || exit;

/**
 * Amazon SES v2 — SendEmail action.
 *
 * Auth: AWS Signature V4 (HMAC-SHA256), computed per-request.
 * Endpoint: POST https://email.{region}.amazonaws.com/v2/email/outbound-emails
 *
 * The Sigv4 signing here is self-contained — no AWS SDK dependency. That
 * keeps the plugin lightweight (no Composer require, no version conflicts
 * with other plugins that ship the AWS SDK at different versions). The
 * SES v2 API is one POST with a JSON body, so a hand-rolled signer is
 * tractable: canonicalize headers, build a string-to-sign, derive a
 * signing key from the region/date/service, HMAC.
 *
 * Validation: SES doesn't expose a no-op "ping" endpoint, so the
 * connect-time check sends a real signed request to `GetAccount` (free,
 * idempotent). Auth/region/permissions errors surface here before the
 * connection is saved.
 */
class SES_Provider extends Abstract_Api_Key_Provider implements Webhook_Provider_Interface {

	public function get_provider_id(): string {
		return 'ses';
	}

	/**
	 * SES reports bounces and complaints through Amazon SNS, not a plain
	 * webhook. The operator subscribes our endpoint URL to an SNS topic that
	 * SES publishes to. SNS posts a `text/plain` JSON envelope, so we read the
	 * raw body rather than the parsed JSON params, and the actual SES event is
	 * a JSON string nested in the envelope's `Message`.
	 *
	 * Two envelope types matter:
	 *  - `SubscriptionConfirmation` — confirm once by GETting `SubscribeURL`
	 *    (SSRF-guarded to AWS hosts). No bounce events to emit.
	 *  - `Notification` — the SES Bounce/Complaint/Delivery event.
	 *
	 * The SES event's `mail.messageId` matches the MessageId we store at send,
	 * so bounces correlate to the original row. Identity notifications and
	 * configuration-set event destinations are both handled (notificationType
	 * vs eventType).
	 *
	 * @return array<int, array{email: string, disposition: string, message_id: string, reason: string, event: string}>
	 */
	public function parse_webhook( \WP_REST_Request $request ): array {
		$envelope = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $envelope ) ) {
			return array();
		}

		$type = (string) ( $envelope['Type'] ?? '' );
		if ( 'SubscriptionConfirmation' === $type ) {
			$this->confirm_sns_subscription( (string) ( $envelope['SubscribeURL'] ?? '' ) );
			return array();
		}
		if ( 'Notification' !== $type ) {
			return array();
		}

		$event = json_decode( (string) ( $envelope['Message'] ?? '' ), true );
		if ( ! is_array( $event ) ) {
			return array();
		}

		$kind = (string) ( $event['notificationType'] ?? $event['eventType'] ?? '' );
		$mid  = (string) ( $event['mail']['messageId'] ?? '' );
		$out  = array();

		if ( 'Bounce' === $kind && isset( $event['bounce'] ) && is_array( $event['bounce'] ) ) {
			$bounce      = $event['bounce'];
			$bounce_type = (string) ( $bounce['bounceType'] ?? '' );
			// SES: 'Permanent' is a hard bounce; 'Transient' / 'Undetermined'
			// are temporary.
			$disposition = ( 'Permanent' === $bounce_type ) ? 'hard' : 'soft';
			$subtype     = (string) ( $bounce['bounceSubType'] ?? '' );
			foreach ( (array) ( $bounce['bouncedRecipients'] ?? array() ) as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$email = (string) ( $r['emailAddress'] ?? '' );
				if ( '' === $email ) {
					continue;
				}
				$out[] = array(
					'email'       => $email,
					'disposition' => $disposition,
					'message_id'  => $mid,
					'reason'      => (string) ( $r['diagnosticCode'] ?? $subtype ),
					'event'       => 'Bounce/' . $bounce_type,
				);
			}
		} elseif ( 'Complaint' === $kind && isset( $event['complaint'] ) && is_array( $event['complaint'] ) ) {
			$complaint = $event['complaint'];
			$reason    = (string) ( $complaint['complaintFeedbackType'] ?? '' );
			foreach ( (array) ( $complaint['complainedRecipients'] ?? array() ) as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$email = (string) ( $r['emailAddress'] ?? '' );
				if ( '' === $email ) {
					continue;
				}
				$out[] = array(
					'email'       => $email,
					'disposition' => 'complaint',
					'message_id'  => $mid,
					'reason'      => $reason,
					'event'       => 'Complaint',
				);
			}
		}

		return $out;
	}

	/**
	 * Confirm an SNS HTTPS subscription by fetching its one-time SubscribeURL.
	 * SSRF-guarded: only ever request genuine AWS SNS confirmation URLs.
	 */
	private function confirm_sns_subscription( string $subscribe_url ): void {
		if ( '' === $subscribe_url ) {
			return;
		}
		$host = (string) wp_parse_url( $subscribe_url, PHP_URL_HOST );
		if ( '' === $host || ! preg_match( '/(^|\.)amazonaws\.com$/i', $host ) ) {
			return;
		}
		wp_remote_get( $subscribe_url, array( 'timeout' => 15 ) );
	}

	public function send( array $connection, Message $message ) {
		$creds = $this->credentials( $connection );
		[ $access_key, $secret_key, $region ] = array(
			(string) ( $creds['access_key_id'] ?? '' ),
			(string) ( $creds['secret_access_key'] ?? '' ),
			(string) ( $creds['region'] ?? '' ),
		);
		if ( '' === $access_key || '' === $secret_key || '' === $region ) {
			return new \WP_Error( 'emerge_ses', __( 'Amazon SES access key, secret, or region missing on this connection.', 'emerge-mail' ) );
		}

		$payload = $this->build_payload( $connection, $message );
		$body    = (string) wp_json_encode( $payload );

		$host     = sprintf( 'email.%s.amazonaws.com', $region ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The Amazon SES API endpoint the message is sent to, not a hosted asset.
		$path     = '/v2/email/outbound-emails';
		$endpoint = 'https://' . $host . $path;

		$headers = $this->sign( 'POST', $host, $path, '', $body, $access_key, $secret_key, $region );
		$headers['Content-Type'] = 'application/json';

		$args = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_send_timeout', 30, 'ses' ),
			'headers' => $headers,
			'body'    => $body,
		);

		/** This filter is documented in includes/providers/class-microsoft-provider.php */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'ses', $endpoint );

		$response = wp_remote_post( $endpoint, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code     = wp_remote_retrieve_response_code( $response );
		$body_dec = json_decode( wp_remote_retrieve_body( $response ), true );
		$body_arr = is_array( $body_dec ) ? $body_dec : array();
		if ( $code >= 400 ) {
			$msg = (string) ( $body_arr['message'] ?? $body_arr['Message'] ?? sprintf( 'SES HTTP %d', $code ) );
			// SES surfaces auth problems as 403 + "The security token included
			// in the request is invalid" / "Signature does not match" — both
			// indistinguishable from "key was rotated", so treat as auth-expired.
			if ( 401 === $code || 403 === $code ) {
				return new \WP_Error( 'emerge_auth_expired', $msg );
			}
			return new \WP_Error( 'emerge_ses', $msg );
		}
		$id = (string) ( $body_arr['MessageId'] ?? '' );
		return array(
			'provider_message_id' => '' !== $id ? $id : 'ses-' . wp_generate_password( 12, false ),
		);
	}

	public function validate( array $connection ) {
		$creds = $this->credentials( $connection );
		[ $access_key, $secret_key, $region ] = array(
			(string) ( $creds['access_key_id'] ?? '' ),
			(string) ( $creds['secret_access_key'] ?? '' ),
			(string) ( $creds['region'] ?? '' ),
		);
		if ( '' === $access_key || '' === $secret_key || '' === $region ) {
			return new \WP_Error( 'emerge_validate_failed', __( 'Amazon SES access key, secret, or region missing.', 'emerge-mail' ) );
		}

		$host     = sprintf( 'email.%s.amazonaws.com', $region ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- The Amazon SES API endpoint used to validate the credentials, not a hosted asset.
		$path     = '/v2/email/account';
		$endpoint = 'https://' . $host . $path;

		$headers = $this->sign( 'GET', $host, $path, '', '', $access_key, $secret_key, $region );

		$args = array(
			'timeout' => (int) apply_filters( 'emerge_mail_http_validate_timeout', 15, 'ses' ),
			'headers' => $headers,
		);

		/** This filter is documented in includes/providers/class-microsoft-provider.php */
		$args = apply_filters( 'emerge_mail_http_request_args', $args, 'ses', $endpoint );

		$response = wp_remote_get( $endpoint, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 400 ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			$msg  = is_array( $body ) ? (string) ( $body['message'] ?? $body['Message'] ?? __( 'SES validation failed.', 'emerge-mail' ) ) : __( 'SES validation failed.', 'emerge-mail' );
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

		$destination = array(
			'ToAddresses' => array_map( fn( $addr ) => $this->format_address( $addr ), $message->to ),
		);
		if ( ! empty( $message->cc ) ) {
			$destination['CcAddresses'] = array_map( fn( $addr ) => $this->format_address( $addr ), $message->cc );
		}
		if ( ! empty( $message->bcc ) ) {
			$destination['BccAddresses'] = array_map( fn( $addr ) => $this->format_address( $addr ), $message->bcc );
		}

		$body_content = array();
		if ( '' !== $message->text ) {
			$body_content['Text'] = array( 'Data' => $message->text, 'Charset' => 'UTF-8' );
		}
		if ( '' !== $message->html ) {
			$body_content['Html'] = array( 'Data' => $message->html, 'Charset' => 'UTF-8' );
		}
		if ( empty( $body_content ) ) {
			$body_content['Text'] = array( 'Data' => '', 'Charset' => 'UTF-8' );
		}

		$payload = array(
			'FromEmailAddress' => $this->format_address( $from ),
			'Destination'      => $destination,
			'Content'          => array(
				'Simple' => array(
					'Subject' => array( 'Data' => $message->subject, 'Charset' => 'UTF-8' ),
					'Body'    => $body_content,
				),
			),
		);

		if ( null !== $message->reply_to ) {
			$payload['ReplyToAddresses'] = array( $this->format_address( $message->reply_to ) );
		}

		// Attachments require switching to the Raw content variant (full
		// MIME). SES Simple doesn't support attachments. Skip the switch
		// here and let the existing wp_mail flow handle the rare attachment
		// case via the fallback path. Users with heavy attachment needs
		// should pair SES with a templated approach instead.
		return $payload;
	}

	/**
	 * @param array{email: string, name?: string} $addr
	 */
	private function format_address( array $addr ): string {
		$email = (string) ( $addr['email'] ?? '' );
		$name  = (string) ( $addr['name'] ?? '' );
		return '' !== $name ? sprintf( '%s <%s>', $name, $email ) : $email;
	}

	/**
	 * Compute Sigv4 headers for an AWS HTTPS request.
	 *
	 * Reference: https://docs.aws.amazon.com/IAM/latest/UserGuide/create-signed-request.html
	 *
	 * @return array<string, string>
	 */
	private function sign(
		string $method,
		string $host,
		string $path,
		string $query,
		string $body,
		string $access_key,
		string $secret_key,
		string $region
	): array {
		$service   = 'ses';
		$timestamp = gmdate( 'Ymd\THis\Z' );
		$date      = gmdate( 'Ymd' );
		$payload_h = hash( 'sha256', $body );

		$canonical_headers = sprintf(
			"host:%s\nx-amz-content-sha256:%s\nx-amz-date:%s\n",
			$host,
			$payload_h,
			$timestamp
		);
		$signed_headers = 'host;x-amz-content-sha256;x-amz-date';

		$canonical_request = implode(
			"\n",
			array(
				$method,
				$path,
				$query,
				$canonical_headers,
				$signed_headers,
				$payload_h,
			)
		);

		$credential_scope = sprintf( '%s/%s/%s/aws4_request', $date, $region, $service );
		$string_to_sign   = implode(
			"\n",
			array(
				'AWS4-HMAC-SHA256',
				$timestamp,
				$credential_scope,
				hash( 'sha256', $canonical_request ),
			)
		);

		$k_date    = hash_hmac( 'sha256', $date, 'AWS4' . $secret_key, true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', $service, $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );
		$signature = hash_hmac( 'sha256', $string_to_sign, $k_signing );

		$authorization = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			$access_key,
			$credential_scope,
			$signed_headers,
			$signature
		);

		return array(
			'Host'                 => $host,
			'X-Amz-Content-Sha256' => $payload_h,
			'X-Amz-Date'           => $timestamp,
			'Authorization'        => $authorization,
		);
	}
}
