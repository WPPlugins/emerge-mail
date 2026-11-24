<?php

namespace Emerge\Campaigns\Templates;

use Emerge\Campaigns\Contacts\Contact;

defined( 'ABSPATH' ) || exit;

/**
 * Mustache-style merge-tag processor.
 *
 * Syntax: `{{tag_name}}` (case-insensitive, whitespace inside braces is
 * tolerated). Unknown tags are left intact rather than replaced with empty
 * strings — that surfaces typos to the editor instead of silently dropping
 * personalization.
 *
 * Built-in tags:
 *   first_name, last_name, display_name, email
 *   site_name, site_url
 *   unsubscribe_url, view_in_browser_url, current_year
 *   post_title — the post that triggered a "new post published"
 *     automation's campaign; empty in every other email
 *
 * `unsubscribe_url` and `view_in_browser_url` resolve to placeholders in
 * v1 (Area 2). Real per-recipient URLs arrive in Area 3 once campaign
 * sends own their tokens.
 *
 * Custom tags can be registered via the `emerge_campaigns_merge_tags`
 * filter: receives the resolved context array, returns it with extra keys.
 */
class Merge_Tags {

	private const TAG_PATTERN = '/\{\{\s*([a-z0-9_]+)\s*\}\}/i';

	/**
	 * Replace every recognized `{{tag}}` in $text using $context.
	 *
	 * @param array<string, string> $context
	 */
	public function apply( string $text, array $context ): string {
		if ( '' === $text || ! str_contains( $text, '{{' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			self::TAG_PATTERN,
			static function ( array $m ) use ( $context ): string {
				$key = strtolower( $m[1] );
				return array_key_exists( $key, $context )
					? (string) $context[ $key ]
					: $m[0];
			},
			$text
		);
	}

	/**
	 * Lowercases every tag left in already-rendered text — campaign merge
	 * tags are case-insensitive, Emerge's lookup of the ones left for it to
	 * fill isn't.
	 */
	public static function normalize_tags( string $text ): string {
		return (string) preg_replace_callback(
			self::TAG_PATTERN,
			static fn( array $m ): string => '{{' . strtolower( $m[1] ) . '}}',
			$text
		);
	}

	/**
	 * Build a merge-tag context for a real recipient. Used by the campaign
	 * sender (Area 3) — each recipient gets a fresh context. When a
	 * per-send token is supplied (it always is for live sends), the
	 * `unsubscribe_url` and `view_in_browser_url` tags resolve to real
	 * tokenized URLs that hit the public endpoints; without a token they
	 * fall back to the generic stubs from `base_context()`.
	 *
	 * @param int $issue_number Sequence number within a recurring series.
	 *                          0 for one-offs (tag resolves to empty);
	 *                          >=1 for recurring sends. Computed once per
	 *                          campaign in the caller and passed in for
	 *                          every recipient, since it's identical
	 *                          across recipients of the same send.
	 * @return array<string, string>
	 */
	public function context_for_contact( Contact $contact, ?string $send_token = null, int $issue_number = 0 ): array {
		$context = $this->base_context();
		$context['first_name']   = $contact->first_name;
		$context['last_name']    = $contact->last_name;
		$context['display_name'] = $contact->display_name();
		$context['email']        = $contact->email;
		$context['issue_number'] = $issue_number > 0 ? (string) $issue_number : '';

		if ( null !== $send_token && '' !== $send_token ) {
			$context['unsubscribe_url']     = self::unsubscribe_url( $send_token );
			$context['view_in_browser_url'] = self::view_in_browser_url( $send_token );
			$context['tracking_pixel']      = self::tracking_pixel( $send_token );
		} else {
			// No token → no pixel rendered (resolves to empty in the wrapper).
			$context['tracking_pixel'] = '';
		}

		/**
		 * Filters the merge-tag context for a given contact. Third-party
		 * plugins can inject custom personalization fields by returning
		 * additional keys.
		 *
		 * @param array<string, string> $context
		 * @param Contact              $contact
		 */
		return (array) apply_filters( 'emerge_campaigns_merge_tags', $context, $contact );
	}

	public static function unsubscribe_url( string $token ): string {
		return add_query_arg( 'emerge_unsubscribe', $token, home_url( '/' ) );
	}

	public static function view_in_browser_url( string $token ): string {
		return add_query_arg( 'emerge_view', $token, home_url( '/' ) );
	}

	public static function open_pixel_url( string $token ): string {
		return add_query_arg( 'emerge_open', $token, home_url( '/' ) );
	}

	/**
	 * Returns the `<img>` markup that triggers the open-tracking pixel
	 * when fetched by the recipient's mail client. The 1×1 transparent
	 * gif is served by Tracking_Endpoints with cache-busting headers.
	 */
	public static function tracking_pixel( string $token ): string {
		return sprintf(
			'<img src="%s" width="1" height="1" alt="" style="display:block;border:0;width:1px;height:1px;" />',
			esc_url( self::open_pixel_url( $token ) )
		);
	}

	/**
	 * The context for rendering a campaign once for Emerge to send to an
	 * Emerge segment: the recipient-independent tags resolved now, and the
	 * recipient's own — {{first_name}}, {{display_name}}, {{email}},
	 * {{unsubscribe_url}}, {{view_in_browser_url}} — left for Emerge to fill
	 * from its contacts.
	 *
	 * @return array<string, string>
	 */
	public function context_for_emerge_audience( int $issue_number = 0 ): array {
		$context = $this->base_context();
		unset( $context['unsubscribe_url'], $context['view_in_browser_url'] );
		$context['tracking_pixel'] = '';
		$context['issue_number']   = $issue_number > 0 ? (string) $issue_number : '';
		return $context;
	}

	/**
	 * The context for rendering a campaign once for Emerge to send: the
	 * recipient-independent tags resolved now, the per-recipient ones left as
	 * `{{tag}}` for Emerge to fill from each recipient's merge data
	 * (Platform_Dispatcher). No tracking pixel — Emerge tracks opens itself.
	 *
	 * @return array<string, string>
	 */
	public function context_for_platform(): array {
		$context = $this->base_context();
		unset( $context['unsubscribe_url'], $context['view_in_browser_url'] );
		$context['tracking_pixel'] = '';
		return $context;
	}

	/**
	 * Tags from the campaign's triggering post — {{post_title}} — to merge
	 * over any context above. Empty for a campaign no post launched, so the
	 * tag keeps base_context()'s empty value.
	 *
	 * @return array<string, string>
	 */
	public function campaign_post_tags( int $campaign_id ): array {
		$post_id = ( new \Emerge\Campaigns\Automations\Automation_Repository() )->post_for_campaign( $campaign_id );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}
		return array( 'post_title' => wp_specialchars_decode( $post->post_title, ENT_QUOTES ) );
	}

	/**
	 * Build a merge-tag context for the test-send button on the template
	 * edit screen. Uses placeholder values so editors can see what merged
	 * output looks like without a real recipient.
	 *
	 * @return array<string, string>
	 */
	public function context_for_test_send(): array {
		$context = $this->base_context();
		$context['first_name']   = __( 'Test', 'emerge-mail' );
		$context['last_name']    = __( 'User', 'emerge-mail' );
		$context['display_name'] = __( 'Test User', 'emerge-mail' );
		$context['email']        = (string) get_option( 'admin_email' );
		// Placeholder issue number so previewers can see what a recurring
		// subject like "Newsletter #{{issue_number}}" will look like.
		//
		// NB: don't change this literal. `compute_template_content_hash()`
		// uses this context to derive the recurrence-baseline hash; rotating
		// the placeholder would shift the hash of every template that uses
		// {{issue_number}}, triggering one spurious child send per recurring
		// campaign on the next sweep after deploy.
		$context['issue_number'] = '1';
		// Same caution as issue_number: a fixed literal.
		$context['post_title'] = __( 'Example post title', 'emerge-mail' );

		/** This filter is documented in context_for_contact(). */
		return (array) apply_filters( 'emerge_campaigns_merge_tags', $context, null );
	}

	/**
	 * Tags that are independent of the recipient.
	 *
	 * @return array<string, string>
	 */
	private function base_context(): array {
		return array(
			'site_name'           => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'site_url'            => home_url( '/' ),
			'current_year'        => (string) gmdate( 'Y' ),
			// Filled by campaign_post_tags() for a "new post published"
			// automation's campaign; empty (not left as {{post_title}}) in
			// any other email.
			'post_title'          => '',
			// Used only when there is no per-send token (test sends,
			// previews). Live sends overwrite these in context_for_contact.
			'unsubscribe_url'     => home_url( '/?emerge_unsubscribe=preview' ),
			'view_in_browser_url' => home_url( '/?emerge_view=preview' ),
		);
	}

	/**
	 * Surface the known tags to the admin UI (template edit screen prints
	 * them as a clickable cheat-sheet so editors don't have to memorize
	 * names).
	 *
	 * @return array<string, string> map of tag => human label
	 */
	public function tag_catalog(): array {
		$catalog = array(
			'first_name'          => __( 'Recipient first name', 'emerge-mail' ),
			'last_name'           => __( 'Recipient last name', 'emerge-mail' ),
			'display_name'        => __( 'Recipient display name', 'emerge-mail' ),
			'email'               => __( 'Recipient email', 'emerge-mail' ),
			'site_name'           => __( 'Site title', 'emerge-mail' ),
			'site_url'            => __( 'Site URL', 'emerge-mail' ),
			'current_year'        => __( 'Current 4-digit year', 'emerge-mail' ),
			'unsubscribe_url'     => __( 'Unsubscribe link (per-send in campaigns)', 'emerge-mail' ),
			'view_in_browser_url' => __( 'View-in-browser link (per-send in campaigns)', 'emerge-mail' ),
			'issue_number'        => __( 'Issue number within a recurring series (empty for one-offs)', 'emerge-mail' ),
			'post_title'          => __( 'Title of the new post, in "New post published" automations (empty otherwise)', 'emerge-mail' ),
		);

		/**
		 * Filters the catalog of merge tags shown in the admin UI. Match
		 * any tags you add via `emerge_campaigns_merge_tags` here so
		 * editors can discover them.
		 *
		 * @param array<string, string> $catalog
		 */
		return (array) apply_filters( 'emerge_campaigns_merge_tag_catalog', $catalog );
	}
}
