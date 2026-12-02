<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Normalized outbound message from wp_mail() attributes.
 */
class Message {

	/**
	 * @param array{email: string, name?: string}|null $from
	 * @param array<int, array{email: string, name?: string}> $to
	 * @param array<int, array{email: string, name?: string}> $cc
	 * @param array<int, array{email: string, name?: string}> $bcc
	 * @param array{email: string, name?: string}|null $reply_to
	 * @param array<string, string> $headers
	 * @param array<int, array{path: string, filename: string, mime: string}> $attachments
	 */
	public function __construct(
		public readonly ?array $from,
		public readonly array $to,
		public readonly string $subject,
		public readonly string $html = '',
		public readonly string $text = '',
		public readonly array $cc = array(),
		public readonly array $bcc = array(),
		public readonly ?array $reply_to = null,
		public readonly array $headers = array(),
		public readonly array $attachments = array(),
		public readonly string $charset = 'UTF-8',
	) {}

	/**
	 * Case-insensitive lookup of a custom header carried on the message
	 * (everything except the reserved From/To/Cc/Bcc/Reply-To/Subject/
	 * Content-Type lines, which become typed fields). Returns '' when absent.
	 */
	public function header( string $name ): string {
		foreach ( $this->headers as $key => $value ) {
			if ( 0 === strcasecmp( (string) $key, $name ) ) {
				return (string) $value;
			}
		}
		return '';
	}

	/**
	 * The caller-supplied correlation reference for this message, if any. A
	 * consumer plugin that wants to map an async bounce back to its own record
	 * can set one of these headers on the wp_mail() call:
	 *
	 *   - `X-Emerge-Mail-Ref`  — a dedicated, side-effect-free token (preferred);
	 *   - `Message-ID`         — the message's RFC 5322 id (used as a fallback).
	 *
	 * Emerge Mail stores whichever is present on the send-log row and echoes it
	 * back verbatim on the `emerge_mail_bounce_received` action as `client_ref`,
	 * regardless of whether the underlying provider preserves it on the wire.
	 */
	public function client_ref(): string {
		$ref = trim( $this->header( 'X-Emerge-Mail-Ref' ) );
		if ( '' !== $ref ) {
			return $ref;
		}
		return trim( $this->header( 'Message-ID' ) );
	}

	/**
	 * @param array<string, mixed> $atts wp_mail args.
	 */
	public static function from_wp_mail( array $atts ): self {
		$headers  = $atts['headers'] ?? array();
		$to       = self::parse_recipients( $atts['to'] ?? array() );
		$cc       = self::parse_recipient_list_header( $headers, 'Cc:' );
		$bcc      = self::parse_recipient_list_header( $headers, 'Bcc:' );
		$from     = self::parse_addr_header( $headers, 'From:' );
		$reply_to = self::parse_addr_header( $headers, 'Reply-To:' );
		$is_html  = self::headers_indicate_html( $headers );
		$charset  = self::extract_charset( $headers );
		$body     = (string) ( $atts['message'] ?? '' );

		return new self(
			$from,
			$to,
			(string) ( $atts['subject'] ?? '' ),
			$is_html ? $body : '',
			// A plain-text body is sent as-is: stripping tags would also delete
			// WordPress's `<https://…>`-wrapped links (password-reset emails).
			$is_html ? '' : $body,
			$cc,
			$bcc,
			$reply_to,
			self::parse_custom_headers( $headers ),
			self::parse_attachments( $atts['attachments'] ?? array() ),
			$charset,
		);
	}

	/**
	 * Return a copy with site- and connection-aware defaults applied to any
	 * field the original wp_mail() call did not set explicitly:
	 *  - From: connection's mailbox address. The display name uses the
	 *    user-configured "From name" setting, falling back to the site title.
	 *  - Reply-To: WordPress admin email, only when the admin has opted in
	 *    AND the message's From address (a caller's own, or the mailbox's) differs.
	 *
	 * @param array<string, mixed> $connection
	 */
	public function with_defaults_for_connection( array $connection ): self {
		$conn_email     = sanitize_email( (string) ( $connection['email'] ?? '' ) );
		$custom_from    = sanitize_email( (string) ( $connection['from_email'] ?? '' ) );
		$effective_from = '' !== $custom_from ? $custom_from : $conn_email;
		$site_name      = trim( (string) get_bloginfo( 'name' ) );
		$configured     = trim( (string) get_option( Settings::OPTION_FROM_NAME, '' ) );
		$display_name   = '' !== $configured ? $configured : $site_name;
		$admin_email    = sanitize_email( (string) get_option( 'admin_email' ) );
		$reply_to_admin = (bool) get_option( Settings::OPTION_REPLY_TO_ADMIN, false );

		$from = $this->from;
		if ( null === $from && '' !== $effective_from ) {
			$from = array(
				'email' => $effective_from,
				'name'  => '' !== $display_name ? $display_name : $effective_from,
			);
		}

		// Compared with the From the message actually goes out with — a
		// caller's own From header wins over the mailbox address.
		$sent_from = sanitize_email( (string) ( $from['email'] ?? '' ) );
		$reply_to  = $this->reply_to;
		if (
			null === $reply_to
			&& $reply_to_admin
			&& '' !== $admin_email
			&& '' !== $sent_from
			&& 0 !== strcasecmp( $admin_email, $sent_from )
		) {
			$reply_to = array( 'email' => $admin_email );
		}

		return new self(
			$from,
			$this->to,
			$this->subject,
			$this->html,
			$this->text,
			$this->cc,
			$this->bcc,
			$reply_to,
			$this->headers,
			$this->attachments,
			$this->charset,
		);
	}

	/**
	 * Parse a list of recipient addresses. Accepts either an array of strings
	 * or a single string (which is split on commas while respecting double-
	 * quoted display names like "Doe, John" <john@x.com>).
	 *
	 * @param string|array<int, string> $raw
	 * @return array<int, array{email: string, name?: string}>
	 */
	private static function parse_recipients( $raw ): array {
		$list = is_array( $raw ) ? $raw : array( (string) $raw );
		$out  = array();
		foreach ( $list as $entry ) {
			foreach ( self::split_address_list( (string) $entry ) as $sub ) {
				$parsed = self::parse_address( $sub );
				if ( $parsed ) {
					$out[] = $parsed;
				}
			}
		}
		return $out;
	}

	/**
	 * Split a comma-separated address list, ignoring commas inside double quotes.
	 *
	 * @return array<int, string>
	 */
	private static function split_address_list( string $raw ): array {
		$result    = array();
		$current   = '';
		$in_quotes = false;
		$len       = strlen( $raw );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $raw[ $i ];
			if ( '"' === $ch ) {
				$in_quotes = ! $in_quotes;
				$current  .= $ch;
				continue;
			}
			if ( ',' === $ch && ! $in_quotes ) {
				$trimmed = trim( $current );
				if ( '' !== $trimmed ) {
					$result[] = $trimmed;
				}
				$current = '';
				continue;
			}
			$current .= $ch;
		}
		$trimmed = trim( $current );
		if ( '' !== $trimmed ) {
			$result[] = $trimmed;
		}
		return $result;
	}

	/**
	 * @return array{email: string, name?: string}|null
	 */
	private static function parse_address( string $raw ): ?array {
		if ( preg_match( '/^(.*)<(.+)>$/', $raw, $m ) ) {
			return array(
				'name'  => trim( $m[1], ' "' ),
				'email' => sanitize_email( $m[2] ),
			);
		}
		$email = sanitize_email( $raw );
		return $email ? array( 'email' => $email ) : null;
	}

	/**
	 * @param string|array<int, string> $headers
	 * @return array{email: string, name?: string}|null
	 */
	private static function parse_addr_header( $headers, string $name ): ?array {
		$list = is_array( $headers ) ? $headers : explode( "\n", (string) $headers );
		$len  = strlen( $name );
		foreach ( $list as $line ) {
			if ( 0 === stripos( (string) $line, $name ) ) {
				$parsed = self::parse_address( trim( substr( (string) $line, $len ) ) );
				if ( $parsed ) {
					return $parsed;
				}
			}
		}
		return null;
	}

	/**
	 * Collect every matching header (Cc/Bcc may appear more than once), and
	 * parse each as a comma-separated recipient list.
	 *
	 * @param string|array<int, string> $headers
	 * @return array<int, array{email: string, name?: string}>
	 */
	private static function parse_recipient_list_header( $headers, string $name ): array {
		$list = is_array( $headers ) ? $headers : explode( "\n", (string) $headers );
		$len  = strlen( $name );
		$out  = array();
		foreach ( $list as $line ) {
			if ( 0 === stripos( (string) $line, $name ) ) {
				$value = trim( substr( (string) $line, $len ) );
				foreach ( self::parse_recipients( $value ) as $r ) {
					$out[] = $r;
				}
			}
		}
		return $out;
	}

	/**
	 * @param string|array<int, string> $headers
	 * @return array<string, string>
	 */
	private static function parse_custom_headers( $headers ): array {
		$list     = is_array( $headers ) ? $headers : explode( "\n", (string) $headers );
		$reserved = array( 'from', 'to', 'cc', 'bcc', 'reply-to', 'content-type', 'subject' );
		$out      = array();
		foreach ( $list as $line ) {
			if ( ! str_contains( (string) $line, ':' ) ) {
				continue;
			}
			[ $key, $value ] = explode( ':', (string) $line, 2 );
			$key = trim( $key );
			if ( in_array( strtolower( $key ), $reserved, true ) ) {
				continue;
			}
			$out[ $key ] = trim( $value );
		}
		return $out;
	}

	/**
	 * @param string|array<int, string> $headers
	 */
	private static function headers_indicate_html( $headers ): bool {
		$list = is_array( $headers ) ? $headers : explode( "\n", (string) $headers );
		foreach ( $list as $line ) {
			if ( 0 === stripos( (string) $line, 'Content-Type:' ) && stripos( (string) $line, 'text/html' ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pull the charset off a Content-Type header (e.g. `text/html;
	 * charset=ISO-8859-1`). Falls back to WordPress's blog_charset (which is
	 * UTF-8 on any reasonable install) when no explicit charset is provided.
	 *
	 * @param string|array<int, string> $headers
	 */
	private static function extract_charset( $headers ): string {
		$list = is_array( $headers ) ? $headers : explode( "\n", (string) $headers );
		foreach ( $list as $line ) {
			if ( 0 !== stripos( (string) $line, 'Content-Type:' ) ) {
				continue;
			}
			if ( preg_match( '/charset\s*=\s*"?([^"\s;]+)"?/i', (string) $line, $m ) ) {
				return strtoupper( trim( $m[1] ) );
			}
		}
		$default = (string) get_option( 'blog_charset', 'UTF-8' );
		return strtoupper( '' !== $default ? $default : 'UTF-8' );
	}

	/**
	 * Accepts the same shapes as wp_mail's $attachments parameter:
	 *   - array of file paths
	 *   - array of [filename => path] (explicit attachment filename)
	 *   - a string of paths, one per line (as wp_mail() takes them), or
	 *     comma-separated
	 *
	 * @param mixed $attachments
	 * @return array<int, array{path: string, filename: string, mime: string}>
	 */
	private static function parse_attachments( $attachments ): array {
		if ( is_string( $attachments ) ) {
			// wp_mail() splits a string on newlines; commas are this plugin's
			// older extra — used only when the string isn't one file's path.
			$separator   = str_contains( $attachments, "\n" ) || is_readable( trim( $attachments ) ) ? "\n" : ',';
			$attachments = array_values( array_filter( array_map( 'trim', explode( $separator, str_replace( "\r\n", "\n", $attachments ) ) ) ) );
		}
		if ( ! is_array( $attachments ) ) {
			return array();
		}

		$out = array();
		foreach ( $attachments as $key => $file ) {
			$path = is_array( $file ) ? (string) ( $file[0] ?? '' ) : (string) $file;
			if ( '' === $path || ! is_readable( $path ) ) {
				continue;
			}
			$filename = is_string( $key ) && '' !== $key ? $key : basename( $path );
			$mime     = function_exists( 'mime_content_type' ) ? (string) mime_content_type( $path ) : '';
			$out[]    = array(
				'path'     => $path,
				'filename' => $filename,
				'mime'     => '' !== $mime ? $mime : 'application/octet-stream',
			);
		}
		return $out;
	}
}
