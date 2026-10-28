<?php

namespace Emerge\Campaigns\Automations;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable automation value object.
 *
 * `include_categories`/`exclude_categories` are flat int[] of `category` term
 * ids. `include_taxonomies`/`exclude_taxonomies` are
 * array<int, array{taxonomy: string, term_id: int}> covering every other
 * taxonomy registered on `post` (typically `post_tag` plus any custom ones).
 * An empty list for any of the four means "no restriction" — see
 * Post_Trigger::matches().
 */
final class Automation {

	public const TRIGGER_NEW_POST = 'new_post';
	public const TRIGGER_NEW_USER = 'new_user';

	public const STATUS_ACTIVE = 'active';
	public const STATUS_PAUSED = 'paused';

	/**
	 * @param array<int, int>                               $include_categories
	 * @param array<int, int>                                $exclude_categories
	 * @param array<int, array{taxonomy: string, term_id: int}> $include_taxonomies
	 * @param array<int, array{taxonomy: string, term_id: int}> $exclude_taxonomies
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $trigger_type,
		public readonly string $status,
		public readonly int $template_id,
		public readonly int $segment_id,
		public readonly string $from_name,
		public readonly string $from_email,
		public readonly array $include_categories,
		public readonly array $exclude_categories,
		public readonly array $include_taxonomies,
		public readonly array $exclude_taxonomies,
		public readonly int $run_count,
		public readonly ?string $last_triggered_at,
		public readonly string $created_at,
		public readonly string $updated_at,
		// The one persistent Campaign this automation sends through when its
		// trigger has no configurable audience (currently: TRIGGER_NEW_USER —
		// always "self"). Null until the automation's first firing, which
		// creates the campaign and stores its id back here; every later
		// firing appends its one recipient to this same campaign rather than
		// minting a new one per event. Unused/always null for TRIGGER_NEW_POST,
		// which mints a fresh campaign per firing (see Automation_Launcher).
		public readonly ?int $campaign_id = null,
		// "New post published": the Emerge segment (name or id) each run goes
		// to, or Campaign::AUDIENCE_ALL. Null on one carried over before
		// audiences moved to Emerge that couldn't be mapped — it asks for one.
		public readonly ?string $platform_segment = null,
	) {}

	/**
	 * @return array<int, string>
	 */
	public static function triggers(): array {
		return array( self::TRIGGER_NEW_POST, self::TRIGGER_NEW_USER );
	}

	/**
	 * @return array<int, string>
	 */
	public static function statuses(): array {
		return array( self::STATUS_ACTIVE, self::STATUS_PAUSED );
	}

	public function is_active(): bool {
		return self::STATUS_ACTIVE === $this->status;
	}
}
