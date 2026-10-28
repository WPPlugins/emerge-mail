<?php

namespace Emerge\Campaigns\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable analytics event. One row in `ec_events`.
 *
 * Three event types in v1: open (pixel hit), click (link redirect),
 * unsubscribe (recorded alongside the contact-status flip in
 * Public_Endpoints). Extending the catalog is a matter of registering a
 * new type constant and recording it from the right place — the table
 * schema is intentionally type-agnostic.
 */
final class Event {

	public const TYPE_OPEN        = 'open';
	public const TYPE_CLICK       = 'click';
	public const TYPE_UNSUBSCRIBE = 'unsubscribe';

	public function __construct(
		public readonly int $id,
		public readonly int $send_id,
		public readonly int $campaign_id,
		public readonly int $contact_id,
		public readonly string $type,
		public readonly ?string $url,
		public readonly ?string $user_agent,
		public readonly ?string $ip_hash,
		public readonly string $occurred_at,
	) {}

	/**
	 * @return array<int, string>
	 */
	public static function types(): array {
		return array( self::TYPE_OPEN, self::TYPE_CLICK, self::TYPE_UNSUBSCRIBE );
	}
}
