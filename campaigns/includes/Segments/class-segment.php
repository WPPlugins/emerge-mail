<?php

namespace Emerge\Campaigns\Segments;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable segment value object.
 *
 * `rules` is the parsed JSON for dynamic segments; for static segments it
 * is always an empty array (membership lives in the join table).
 *
 * The rule grammar is intentionally narrow in v1: a flat array of
 * { field, op, value } items, ANDed together. Supported fields and
 * operators are documented on Segment_Evaluator.
 */
final class Segment {

	public const TYPE_STATIC  = 'static';
	public const TYPE_DYNAMIC = 'dynamic';

	/**
	 * Sentinel segment id meaning "every mailable contact" — never resolves
	 * to a row in `ec_segments`. Used by campaigns whose Audience is set to
	 * "All contacts" so the dispatcher / Segment_Evaluator can short-circuit
	 * to a full subscribed-contacts list.
	 */
	public const ID_ALL_CONTACTS = 0;

	/**
	 * @param array<int, array{field: string, op: string, value: mixed}> $rules
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $description,
		public readonly string $type,
		public readonly array $rules,
		public readonly string $created_at,
		public readonly string $updated_at,
	) {}

	public function is_dynamic(): bool {
		return self::TYPE_DYNAMIC === $this->type;
	}

	public function is_static(): bool {
		return self::TYPE_STATIC === $this->type;
	}

	/**
	 * @return array<int, string>
	 */
	public static function types(): array {
		return array( self::TYPE_STATIC, self::TYPE_DYNAMIC );
	}
}
