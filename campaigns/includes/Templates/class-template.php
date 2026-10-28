<?php

namespace Emerge\Campaigns\Templates;

defined( 'ABSPATH' ) || exit;

/**
 * Lightweight wrapper around a WP_Post of type `ec_template`. We keep a
 * dedicated value object (rather than just passing WP_Post around) so
 * downstream callers (renderer, future Area 3 campaign-sender) don't need
 * to know about post meta keys.
 */
final class Template {

	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $content,
		public readonly string $subject,
		public readonly string $preheader,
		public readonly string $status,
		public readonly string $updated_at,
	) {}

	public static function from_post( \WP_Post $post ): self {
		return new self(
			(int) $post->ID,
			(string) $post->post_title,
			(string) $post->post_content,
			(string) get_post_meta( $post->ID, Template_Post_Type::META_SUBJECT, true ),
			(string) get_post_meta( $post->ID, Template_Post_Type::META_PREHEADER, true ),
			(string) $post->post_status,
			(string) $post->post_modified,
		);
	}

	public function is_published(): bool {
		return 'publish' === $this->status;
	}
}
