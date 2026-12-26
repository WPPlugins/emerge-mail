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
		/** A From name set without a From address (a `wp_mail_from_name`
		 * filter): used with the connection's own address. */
		public readonly string $from_name = '',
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
	 * @param array<string, mixed> $atts               wp_mail args.
	 * @param bool                 $apply_from_filters Apply `wp_mail_from` and
	 *                                                 `wp_mail_from_name` (off
	 *                                                 when the site ignores
	 *                                                 other plugins' From).
	 */
	public static function from_wp_mail( array $atts, bool $apply_from_filters = true ): self {
		$headers  = $atts['headers'] ?? array();
		$to       = self::parse_recipients( $atts['to'] ?? array() );
		$cc       = self::parse_recipient_list_header( $headers, 'Cc:' );
		$bcc      = self::parse_recipient_list_header( $headers, 'Bcc:' );
		$from     = self::parse_addr_header( $headers, 'From:' );
		$reply_to = self::parse_addr_header( $headers, 'Reply-To:' );
		$from_name = '';
		if ( $apply_from_filters ) {
			[ $from, $from_name ] = self::apply_from_filters( $from );
		}
		// Decided here, inside the caller's wp_mail() call, so filters it
		// attached for this one email are still in place (see content_type()).
		[ $content_type, $charset ] = self::content_type( $headers );
		$is_html                    = 'text/html' === $content_type;
		$body                       = (string) ( $atts['message'] ?? '' );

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
			$from_name,
		);
	}

	/**
	 * Apply core's `wp_mail_from` and `wp_mail_from_name` filters as wp_mail()
	 * does (wp-includes/pluggable.php): each gets the From header's value, or
	 * core's default — `wordpress@<site domain>` and "WordPress" — and has the
	 * last word. A filtered address is then used exactly like a From header
	 * (it isn't one Emerge Mail can send from unless it's the connection's or
	 * an alias); core's own defaults coming back unchanged mean "not set", so
	 * the connection's address and the From name setting apply as before.
	 *
	 * @param array{email: string, name?: string}|null $from From header, if any.
	 * @return array{0: array{email: string, name?: string}|null, 1: string}
	 *         The From to use, and a From name set without an address.
	 */
	private static function apply_from_filters( ?array $from ): array {
		$default_email = self::core_default_from_email();
		$default_name  = 'WordPress';
		$header_email  = (string) ( $from['email'] ?? '' );
		$header_name   = (string) ( $from['name'] ?? '' );

		/** Core WordPress filter, documented in wp-includes/pluggable.php. */
		$email = sanitize_email( (string) apply_filters( 'wp_mail_from', '' !== $header_email ? $header_email : $default_email ) );
		/** Core WordPress filter, documented in wp-includes/pluggable.php. */
		$name = trim( (string) apply_filters( 'wp_mail_from_name', '' !== $header_name ? $header_name : $default_name ) );

		if ( '' === $email || ( '' === $header_email && 0 === strcasecmp( $email, $default_email ) ) ) {
			$email = $header_email; // Unset, or left at core's default.
		}
		if ( '' === $header_name && $default_name === $name ) {
			$name = ''; // Left at core's default.
		}

		if ( '' === $email ) {
			return array( null, $name );
		}
		$out = array( 'email' => $email );
		if ( '' !== $name ) {
			$out['name'] = $name;
		}
		return array( $out, '' );
	}

	/** Core wp_mail()'s default From address: wordpress@ the site's domain. */
	private static function core_default_from_email(): string {
		$host = (string) wp_parse_url( network_home_url(), PHP_URL_HOST );
		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return '' !== $host ? 'wordpress@' . $host : '';
	}

	/**
	 * Plain-text alternative for an HTML email, for direct connections (Emerge
	 * derives its own the same way — emerge-webapp lib/senders/html-to-text.ts).
	 * Block elements become line breaks, links keep their URL, images and
	 * invisible markup are dropped. Only ever applied to an HTML body.
	 */
	public static function html_to_text( string $html, string $charset = 'UTF-8' ): string {
		$utf8 = 'UTF-8' === strtoupper( $charset );
		$u    = $utf8 ? 'u' : '';
		$enc  = in_array( strtoupper( $charset ), array( 'UTF-8', 'ISO-8859-1', 'ISO-8859-15', 'WINDOWS-1252', 'CP1252', 'WINDOWS-1251', 'CP1251', 'KOI8-R' ), true ) ? $charset : 'UTF-8';
		$dec  = static fn( string $t ): string => html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, $enc );

		$s = (string) preg_replace( '/<!--.*?-->/s' . $u, '', $html );
		$s = (string) preg_replace( '/<(head|style|script|title)\b[^>]*>.*?<\/\1>/is' . $u, '', $s );
		$s = (string) preg_replace( '/<img\b[^>]*>/i' . $u, '', $s );

		$s = (string) preg_replace_callback(
			'/<a\b[^>]*?href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is' . $u,
			static function ( array $m ) use ( $dec ): string {
				$label = trim( (string) preg_replace( '/\s+/', ' ', $dec( strip_tags( $m[3] ) ) ) );
				$url   = trim( $dec( $m[2] ) );
				if ( '' === $url || str_starts_with( $url, '#' ) || preg_match( '/^javascript:/i', $url ) ) {
					return $label;
				}
				if ( preg_match( '/^mailto:/i', $url ) ) {
					return '' !== $label ? $label : substr( $url, 7 );
				}
				return ( '' === $label || $label === $url ) ? $url : $label . ' (' . $url . ')';
			},
			$s
		);

		$s = (string) preg_replace( '/<br\s*\/?>/i', "\n", $s );
		$s = (string) preg_replace( '/<li\b[^>]*>/i', "\n- ", $s );
		$s = (string) preg_replace( '/<hr\b[^>]*>/i', "\n----------\n", $s );
		$s = (string) preg_replace( '/<\/?(p|div|h[1-6]|ul|ol|table|tr|blockquote|section|header|footer|article)\b[^>]*>/i', "\n\n", $s );
		$s = (string) preg_replace( '/<\/t[dh]>/i', ' ', $s );
		$s = $dec( strip_tags( $s ) );

		$space = $utf8 ? '/[ \t\f\v\x{00A0}]+/u' : '/[ \t\f\v]+/';
		$lines = array_map( static fn( string $line ): string => trim( (string) preg_replace( $space, ' ', $line ) ), explode( "\n", str_replace( "\r\n", "\n", $s ) ) );
		return trim( (string) preg_replace( '/\n{3,}/', "\n\n", implode( "\n", $lines ) ) );
	}

	/**
	 * Return a copy with site- and connection-aware defaults applied to any
	 * field the original wp_mail() call did not set explicitly:
	 *  - From: connection's mailbox address. The display name is a From name
	 *    set by `wp_mail_from_name`, else the user-configured "From name"
	 *    setting, falling back to the site title.
	 *  - Text: derived from the HTML when the email has none.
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
		$display_name   = '' !== $this->from_name ? $this->from_name : ( '' !== $configured ? $configured : $site_name );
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

		// An HTML-only email gets a plain-text part derived from it, as
		// Emerge's own senders do: some spam filters mark HTML-only mail down.
		// (A plugin's AltBody set in `phpmailer_init` never reaches us.)
		$text = $this->text;
		if ( '' === trim( $text ) && '' !== trim( $this->html ) ) {
			$text = self::html_to_text( $this->html, $this->charset );
		}

		return new self(
			$from,
			$this->to,
			$this->subject,
			$this->html,
			$text,
			$this->cc,
			$this->bcc,
			$reply_to,
			$this->headers,
			$this->attachments,
			$this->charset,
			$this->from_name,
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
	 * The email's content type and charset, decided as core wp_mail() does
	 * (wp-includes/pluggable.php): taken from a Content-Type header, without
	 * its parameters, defaulting to text/plain and the site's charset; then
	 * passed through `wp_mail_content_type` and `wp_mail_charset`, which have
	 * the last word — a plugin can make a header-less email HTML, or an HTML
	 * header plain text. Mailer short-circuits in `pre_wp_mail`, before core
	 * would apply them, so they're applied here. The body is never inspected:
	 * a plain-text email may contain `<https://…>` links.
	 *
	 * @param string|array<int, string> $headers
	 * @return array{0: string, 1: string} Lowercased content type, uppercased charset.
	 */
	private static function content_type( $headers ): array {
		$list         = is_array( $headers ) ? $headers : explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );
		$content_type = '';
		$charset      = '';
		foreach ( $list as $line ) {
			if ( ! str_contains( (string) $line, ':' ) ) {
				continue;
			}
			[ $name, $value ] = explode( ':', (string) $line, 2 );
			if ( 'content-type' !== strtolower( trim( $name ) ) ) {
				continue;
			}
			$parts        = explode( ';', $value );
			$content_type = trim( (string) array_shift( $parts ) );
			foreach ( $parts as $param ) {
				if ( preg_match( '/^\s*charset\s*=\s*"?([^";\s]+)"?/i', $param, $m ) ) {
					$charset = trim( $m[1] );
				}
			}
		}

		if ( '' === $content_type ) {
			$content_type = 'text/plain';
		}
		/** Core WordPress filter, documented in wp-includes/pluggable.php. */
		$content_type = strtolower( trim( (string) apply_filters( 'wp_mail_content_type', $content_type ) ) );

		if ( '' === $charset ) {
			$charset = (string) get_bloginfo( 'charset' );
		}
		/** Core WordPress filter, documented in wp-includes/pluggable.php. */
		$charset = strtoupper( trim( (string) apply_filters( 'wp_mail_charset', $charset ) ) );

		return array( $content_type, '' !== $charset ? $charset : 'UTF-8' );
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
