<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Message;

defined( 'ABSPATH' ) || exit;

class Mime_Builder {

	public static function build( Message $message ): string {
		$headers = self::top_headers( $message );
		$body    = self::body_lines( $message );

		if ( empty( $message->attachments ) ) {
			$raw = implode( "\r\n", array_merge( $headers, $body ) );
			/** This filter is documented below. */
			return (string) apply_filters( 'emerge_mail_built_mime', $raw, $message );
		}

		$boundary  = 'mixed_' . wp_generate_password( 16, false );
		$headers[] = 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';

		$lines   = $headers;
		$lines[] = '';
		$lines[] = '--' . $boundary;
		foreach ( $body as $line ) {
			$lines[] = $line;
		}
		foreach ( $message->attachments as $att ) {
			$contents = @file_get_contents( $att['path'] );
			if ( false === $contents ) {
				continue;
			}
			$filename = self::quote( $att['filename'] );
			$lines[]  = '--' . $boundary;
			$lines[]  = 'Content-Type: ' . $att['mime'] . '; name="' . $filename . '"';
			$lines[]  = 'Content-Disposition: attachment; filename="' . $filename . '"';
			$lines[]  = 'Content-Transfer-Encoding: base64';
			$lines[]  = '';
			$lines[]  = rtrim( chunk_split( base64_encode( $contents ), 76, "\r\n" ), "\r\n" );
		}
		$lines[] = '--' . $boundary . '--';

		$raw = implode( "\r\n", $lines );

		/**
		 * Filters the final RFC822 MIME string just before it's base64-encoded
		 * and sent to Gmail. Useful for adding DKIM signatures, List-Unsubscribe,
		 * X-Mailer, or any other top-level headers. (Microsoft Graph builds its
		 * payload as JSON and does not go through this filter.)
		 *
		 * @param string  $raw     Full RFC822 message.
		 * @param Message $message The normalized message that produced $raw.
		 */
		return (string) apply_filters( 'emerge_mail_built_mime', $raw, $message );
	}

	/**
	 * @return array<int, string>
	 */
	private static function top_headers( Message $message ): array {
		$lines = array();
		if ( null !== $message->from ) {
			$lines[] = 'From: ' . self::format_address( $message->from );
		}
		$lines[] = 'To: ' . self::format_list( $message->to );
		if ( ! empty( $message->cc ) ) {
			$lines[] = 'Cc: ' . self::format_list( $message->cc );
		}
		if ( ! empty( $message->bcc ) ) {
			$lines[] = 'Bcc: ' . self::format_list( $message->bcc );
		}
		if ( null !== $message->reply_to ) {
			$lines[] = 'Reply-To: ' . self::format_address( $message->reply_to );
		}
		$lines[] = 'Subject: ' . self::encode_header_value( $message->subject );
		foreach ( $message->headers as $key => $value ) {
			$lines[] = $key . ': ' . $value;
		}
		$lines[] = 'MIME-Version: 1.0';
		return $lines;
	}

	/**
	 * Returns the Content-Type line(s) and body content for the message body
	 * part (without top-level headers). Used as-is when there are no
	 * attachments, or as the first part of a multipart/mixed wrapper.
	 *
	 * @return array<int, string>
	 */
	private static function body_lines( Message $message ): array {
		$has_html = '' !== $message->html;
		$has_text = '' !== $message->text;
		$lines    = array();

		if ( $has_html && $has_text ) {
			$boundary = 'alt_' . wp_generate_password( 16, false );
			$lines[]  = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
			$lines[]  = '';
			$lines[]  = '--' . $boundary;
			$lines[]  = 'Content-Type: text/plain; charset=' . $message->charset;
			$lines[]  = '';
			$lines[]  = $message->text;
			$lines[]  = '--' . $boundary;
			$lines[]  = 'Content-Type: text/html; charset=' . $message->charset;
			$lines[]  = '';
			$lines[]  = $message->html;
			$lines[]  = '--' . $boundary . '--';
			return $lines;
		}

		if ( $has_html ) {
			$lines[] = 'Content-Type: text/html; charset=' . $message->charset;
			$lines[] = '';
			$lines[] = $message->html;
			return $lines;
		}

		$lines[] = 'Content-Type: text/plain; charset=' . $message->charset;
		$lines[] = '';
		$lines[] = $message->text;
		return $lines;
	}

	/**
	 * @param array{email: string, name?: string} $addr
	 */
	private static function format_address( array $addr ): string {
		if ( empty( $addr['name'] ) ) {
			return $addr['email'];
		}
		$name = (string) $addr['name'];
		if ( self::has_non_ascii( $name ) ) {
			return self::encode_header_value( $name ) . ' <' . $addr['email'] . '>';
		}
		return '"' . str_replace( '"', '\\"', $name ) . '" <' . $addr['email'] . '>';
	}

	/**
	 * Encode a header value as RFC 2047 if it contains non-ASCII bytes.
	 * Pure-ASCII strings pass through unchanged so simple headers stay
	 * readable on the wire.
	 */
	private static function encode_header_value( string $text ): string {
		if ( ! self::has_non_ascii( $text ) ) {
			return $text;
		}
		if ( function_exists( 'mb_encode_mimeheader' ) ) {
			$encoded = @mb_encode_mimeheader( $text, 'UTF-8', 'B', "\r\n" );
			if ( is_string( $encoded ) && '' !== $encoded ) {
				return $encoded;
			}
		}
		return '=?UTF-8?B?' . base64_encode( $text ) . '?=';
	}

	private static function has_non_ascii( string $text ): bool {
		return (bool) preg_match( '/[^\x20-\x7E]/', $text );
	}

	/**
	 * @param array<int, array{email: string, name?: string}> $addrs
	 */
	private static function format_list( array $addrs ): string {
		return implode( ', ', array_map( array( self::class, 'format_address' ), $addrs ) );
	}

	private static function quote( string $name ): string {
		return str_replace( array( '\\', '"', "\r", "\n" ), array( '\\\\', '\\"', '', '' ), $name );
	}
}
