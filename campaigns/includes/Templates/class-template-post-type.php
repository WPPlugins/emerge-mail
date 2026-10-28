<?php

namespace Emerge\Campaigns\Templates;

use Emerge\Campaigns\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `emerge_campaigns_tpl` custom post type used to author email
 * templates with the standard WordPress block editor.
 *
 * The CPT is hidden from the main admin menu (`show_in_menu` => false) and
 * surfaced under the Emerge Campaigns top-level menu via a manual submenu
 * entry pointing at `edit.php?post_type=emerge_campaigns_tpl`. That gives us the
 * full out-of-the-box CPT admin (list table, block editor, revisions)
 * without writing a custom list-table class.
 *
 * Authoring fields:
 *   - post_title  → template name (admin label only; not sent in emails)
 *   - post_content → email body (block editor)
 *   - meta `_emerge_campaigns_subject` → outbound subject line, with merge
 *     tags. Rendered as a meta box above the editor (works in both block
 *     and classic editor contexts; no JS bundle required).
 */
class Template_Post_Type {

	// Prefixed with the plugin slug to avoid colliding with other plugins'
	// post types in the shared wp_posts registry. The 'ec_template' name used
	// before 0.3.0 is migrated to this value on upgrade (see Plugin::maybe_run_migrations).
	// Kept at 20 chars — WordPress's hard limit for post_type identifiers.
	public const POST_TYPE       = 'emerge_campaigns_tpl';
	public const META_SUBJECT    = '_emerge_campaigns_subject';
	public const META_PREHEADER  = '_emerge_campaigns_preheader';

	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'init', array( $this, 'register_meta' ) );
	}

	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'                  => __( 'Templates', 'emerge-mail' ),
					'singular_name'         => __( 'Template', 'emerge-mail' ),
					'add_new'               => __( 'Add new', 'emerge-mail' ),
					'add_new_item'          => __( 'Add new template', 'emerge-mail' ),
					'edit_item'             => __( 'Edit template', 'emerge-mail' ),
					'new_item'              => __( 'New template', 'emerge-mail' ),
					'view_item'             => __( 'View template', 'emerge-mail' ),
					'search_items'          => __( 'Search templates', 'emerge-mail' ),
					'not_found'             => __( 'No templates found.', 'emerge-mail' ),
					'not_found_in_trash'    => __( 'No templates found in Trash.', 'emerge-mail' ),
					'all_items'             => __( 'Templates', 'emerge-mail' ),
					'menu_name'             => __( 'Templates', 'emerge-mail' ),
					'name_admin_bar'        => __( 'Template', 'emerge-mail' ),
					'item_published'        => __( 'Template saved.', 'emerge-mail' ),
					'item_updated'          => __( 'Template updated.', 'emerge-mail' ),
				),
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => false,   // Surfaced under our top-level menu instead.
				'show_in_rest'        => true,    // Required for the block editor.
				'show_in_admin_bar'   => false,
				'show_in_nav_menus'   => false,
				'exclude_from_search' => true,
				'publicly_queryable'  => false,
				'has_archive'         => false,
				'rewrite'             => false,
				// Use default post capabilities — administrators have them
				// out of the box. Avoid remapping CPT caps onto manage_options
				// globally, which can interfere with how other plugins
				// resolve their own edit_posts / read_private_posts checks.
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
				'supports'            => array( 'title', 'editor', 'revisions', 'custom-fields' ),
			)
		);
	}

	public function register_meta(): void {
		register_post_meta(
			self::POST_TYPE,
			self::META_SUBJECT,
			array(
				'type'              => 'string',
				'description'       => __( 'Subject line for outbound emails. Merge tags allowed.', 'emerge-mail' ),
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => static function () {
					return current_user_can( Plugin::CAPABILITY );
				},
			)
		);

		register_post_meta(
			self::POST_TYPE,
			self::META_PREHEADER,
			array(
				'type'              => 'string',
				'description'       => __( 'Preview text shown in the inbox after the subject. Merge tags allowed.', 'emerge-mail' ),
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => static function () {
					return current_user_can( Plugin::CAPABILITY );
				},
			)
		);
	}
}
