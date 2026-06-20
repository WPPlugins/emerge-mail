<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only value object passed to subscribers of `emerge_mail_event_logged`.
 *
 * Built by Log_Store after a successful row insert. Carries the full event
 * payload so subscribers don't need to re-query the database. The `context`
 * field is already JSON-decoded.
 *
 * Type naming convention: `category.subcategory[.detail]` dot notation.
 *   - `suppression.*` — a WordPress notification that was suppressed
 *     before reaching wp_mail (core behavior).
 *   - `send.success` — a message delivered through a connected mailbox.
 *   - `send.error.*` — provider-side failure (quota, auth, network).
 *   - `send.bounce.*` — recipient-side rejection (invalid address,
 *     mailbox full, etc.). Subdivided into `hard`, `soft`, `complaint`.
 */
final class Event {

	/**
	 * @param array<string, mixed> $context
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $created_at,
		public readonly string $type,
		public readonly string $severity,
		public readonly string $to_email,
		public readonly string $subject,
		public readonly ?string $connection_id,
		public readonly ?string $message_id,
		public readonly string $provider,
		public readonly string $mailbox_email,
		public readonly string $from_email,
		public readonly array $context,
	) {}

	/**
	 * Hydrate from a raw DB row. Tolerates missing keys so calls from older
	 * code paths that haven't been updated to the full schema still work.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function from_row( array $row ): self {
		$context = $row['context'] ?? null;
		if ( is_string( $context ) && '' !== $context ) {
			$decoded = json_decode( $context, true );
			$context = is_array( $decoded ) ? $decoded : array();
		} else {
			$context = is_array( $context ) ? $context : array();
		}

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(int) ( $row['created_at'] ?? 0 ),
			(string) ( $row['type'] ?? '' ),
			(string) ( $row['severity'] ?? 'info' ),
			(string) ( $row['to_email'] ?? '' ),
			(string) ( $row['subject'] ?? '' ),
			isset( $row['connection_id'] ) && '' !== $row['connection_id'] ? (string) $row['connection_id'] : null,
			isset( $row['message_id'] ) && '' !== $row['message_id'] ? (string) $row['message_id'] : null,
			(string) ( $row['provider'] ?? '' ),
			(string) ( $row['mailbox_email'] ?? '' ),
			(string) ( $row['from_email'] ?? '' ),
			$context,
		);
	}

	/**
	 * Convenience: does this event's type start with the given prefix?
	 * Subscribers commonly filter by namespace ("send.bounce.hard.").
	 */
	public function type_starts_with( string $prefix ): bool {
		return '' !== $prefix && 0 === strncmp( $this->type, $prefix, strlen( $prefix ) );
	}
}
