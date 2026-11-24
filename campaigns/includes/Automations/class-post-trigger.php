<?php

namespace Emerge\Campaigns\Automations;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * "New post published" automation trigger. Hooks the real WordPress
 * `transition_post_status` action to detect the publish transition, then
 * matches the post against every active `new_post` automation's category/
 * taxonomy include/exclude rules and, for each match, creates + starts a
 * broadcast campaign from that automation's template + segment.
 *
 * The actual matching (and the campaign launch) is deferred to `shutdown`
 * rather than done inline in `maybe_trigger()`. This matters because the
 * block editor publishes over the REST API, and WP_REST_Posts_Controller
 * calls wp_update_post() — which is what fires transition_post_status —
 * BEFORE it applies the request's category/tag selections via a separate
 * handle_terms() call. Matching immediately would see the post with no (or
 * stale) terms attached. The classic editor's form-POST path sets terms
 * before firing the status transition, so it isn't affected either way;
 * `shutdown` is the one point guaranteed to run after both paths have
 * finished, which is why it's used unconditionally rather than only for the
 * REST path.
 *
 * This is the same two-step "system creates a campaign, then starts it"
 * shape as Campaign_Manager::process_recurrence_sweep()'s child-campaign
 * creation — just fired from a different event than the recurrence sweep's
 * hourly cron.
 *
 * A post can opt out of every "new post published" automation via the
 * `META_KEY_SKIP` post meta (a "Skip automation trigger" checkbox in the
 * block editor's sidebar — see register_meta()/enqueue_editor_assets() and
 * assets/js/automation-post-meta.js). Checked in evaluate(), which already
 * runs on `shutdown` — the same ordering fix that makes category/tag
 * matching reliable also means the meta (saved by the same REST request,
 * after wp_update_post()) is read only once it's actually committed.
 */
final class Post_Trigger {

	public const META_KEY_SKIP = '_emerge_campaigns_skip_automation';

	/** @var array<int, int> Post IDs queued by maybe_trigger() for evaluation on shutdown. */
	private array $pending_post_ids = array();

	public function __construct(
		private ?Automation_Repository $automations = null,
		private ?Automation_Launcher $launcher = null,
	) {
		$this->automations ??= new Automation_Repository();
		$this->launcher    ??= new Automation_Launcher();
	}

	public function register(): void {
		add_action( 'transition_post_status', array( $this, 'maybe_trigger' ), 10, 3 );
		add_action( 'init', array( $this, 'register_meta' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ) );
	}

	public function register_meta(): void {
		register_post_meta(
			'post',
			self::META_KEY_SKIP,
			array(
				'type'              => 'boolean',
				'description'       => __( 'When true, publishing this post will not fire any "new post published" automation.', 'emerge-mail' ),
				'single'            => true,
				'default'           => false,
				'show_in_rest'      => true,
				'sanitize_callback' => 'rest_sanitize_boolean',
				// Post meta permission, not the plugin's admin-only CAPABILITY —
				// any user who can edit this specific post can toggle it, same as
				// any other post-editor sidebar control.
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			)
		);
	}

	/**
	 * Loads the "Skip automation trigger" sidebar checkbox — only on the
	 * standard `post` editor screen (v1 scope, matching maybe_trigger()'s
	 * `post`-only guard below).
	 */
	public function enqueue_editor_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->post_type ) {
			return;
		}
		$path = EMERGE_CAMPAIGNS_PATH . 'assets/js/automation-post-meta.js';
		$ver  = file_exists( $path ) ? (string) filemtime( $path ) : EMERGE_CAMPAIGNS_VERSION;
		wp_enqueue_script(
			'emerge-campaigns-automation-post-meta',
			EMERGE_CAMPAIGNS_URL . 'assets/js/automation-post-meta.js',
			array( 'wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n' ),
			$ver,
			true
		);
		wp_set_script_translations( 'emerge-campaigns-automation-post-meta', 'emerge-mail' );
	}

	public function maybe_trigger( string $new_status, string $old_status, WP_Post $post ): void {
		// A genuine publish transition only — not an edit to an already-published
		// post, which would otherwise refire every automation on every save.
		// This is also the single most common "why didn't it fire" surprise
		// when testing: re-publishing (clicking Update on) a post that was
		// ALREADY published is old_status=publish -> new_status=publish, which
		// is deliberately a no-op here. Testing needs a genuine draft/pending/
		// scheduled -> publish transition — e.g. a brand-new post, or an
		// existing one switched back to Draft first.
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}
		// v1 scope, per the feature request: standard posts only, no CPT support yet.
		if ( 'post' !== $post->post_type ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}

		if ( ! in_array( $post->ID, $this->pending_post_ids, true ) ) {
			$this->pending_post_ids[] = $post->ID;
		}
		if ( 1 === count( $this->pending_post_ids ) ) {
			add_action( 'shutdown', array( $this, 'process_pending' ) );
		}
	}

	/**
	 * Runs at the very end of the request — by now, whichever editor/API
	 * published the post has finished writing its category/tag selections.
	 */
	public function process_pending(): void {
		foreach ( $this->pending_post_ids as $post_id ) {
			$post = get_post( $post_id );
			if ( $post instanceof WP_Post ) {
				$this->evaluate( $post );
			}
		}
	}

	private function evaluate( WP_Post $post ): void {
		if ( get_post_meta( $post->ID, self::META_KEY_SKIP, true ) ) {
			return;
		}
		foreach ( $this->automations->find_active_by_trigger( Automation::TRIGGER_NEW_POST ) as $automation ) {
			if ( ! $this->matches( $automation, $post ) ) {
				continue;
			}
			// Idempotency: WordPress can invoke transition_post_status more than
			// once for what feels like a single publish (quick-edit, REST, some
			// meta-save flows). try_record_run() only returns true the first
			// time, so a re-fire never sends the campaign twice.
			if ( ! $this->automations->try_record_run( $automation->id, $post->ID ) ) {
				continue;
			}
			$this->launch( $automation, $post );
		}
	}

	private function matches( Automation $automation, WP_Post $post ): bool {
		if ( ! empty( $automation->include_categories ) && ! $this->has_any_category( $post->ID, $automation->include_categories ) ) {
			return false;
		}
		if ( ! empty( $automation->exclude_categories ) && $this->has_any_category( $post->ID, $automation->exclude_categories ) ) {
			return false;
		}
		if ( ! empty( $automation->include_taxonomies ) && ! $this->has_any_term( $post->ID, $automation->include_taxonomies ) ) {
			return false;
		}
		if ( ! empty( $automation->exclude_taxonomies ) && $this->has_any_term( $post->ID, $automation->exclude_taxonomies ) ) {
			return false;
		}
		return true;
	}

	/**
	 * @param array<int, int> $term_ids
	 */
	private function has_any_category( int $post_id, array $term_ids ): bool {
		return (bool) array_intersect( $term_ids, wp_get_post_categories( $post_id ) );
	}

	/**
	 * @param array<int, array{taxonomy: string, term_id: int}> $pairs
	 */
	private function has_any_term( int $post_id, array $pairs ): bool {
		$term_ids_by_taxonomy = array();
		foreach ( $pairs as $pair ) {
			$term_ids_by_taxonomy[ $pair['taxonomy'] ][] = $pair['term_id'];
		}
		foreach ( $term_ids_by_taxonomy as $taxonomy => $term_ids ) {
			$post_term_ids = wp_get_post_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_array( $post_term_ids ) && array_intersect( $term_ids, $post_term_ids ) ) {
				return true;
			}
		}
		return false;
	}

	private function launch( Automation $automation, WP_Post $post ): void {
		$this->launcher->launch( $automation, $post->post_title, $post->ID );
	}
}
