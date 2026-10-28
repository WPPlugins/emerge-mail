<?php

namespace Emerge\Campaigns\Templates;

defined( 'ABSPATH' ) || exit;

/**
 * Thin facade over WP_Query so callers (campaign sender, REST endpoints,
 * etc.) get back Template value objects instead of WP_Post stdClass.
 *
 * No custom SQL — the CPT lives in wp_posts and we lean on core's query
 * cache.
 */
class Template_Repository {

	public function find( int $id ): ?Template {
		$post = get_post( $id );
		if ( ! $post || Template_Post_Type::POST_TYPE !== $post->post_type ) {
			return null;
		}
		return Template::from_post( $post );
	}

	/**
	 * @param array{status?: string|array<int,string>, per_page?: int, page?: int, search?: string} $args
	 * @return array<int, Template>
	 */
	public function find_many( array $args = array() ): array {
		$query = new \WP_Query(
			array(
				'post_type'      => Template_Post_Type::POST_TYPE,
				'post_status'    => $args['status'] ?? array( 'publish', 'draft' ),
				'posts_per_page' => (int) ( $args['per_page'] ?? 100 ),
				'paged'          => max( 1, (int) ( $args['page'] ?? 1 ) ),
				's'              => (string) ( $args['search'] ?? '' ),
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		return array_map( fn( \WP_Post $p ) => Template::from_post( $p ), $query->posts );
	}
}
