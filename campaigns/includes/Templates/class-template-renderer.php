<?php

namespace Emerge\Campaigns\Templates;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a Template + merge context into a sendable email triple
 * (subject, HTML body, plain-text body).
 *
 * Pipeline:
 *   1. Resolve the block-rendered HTML for the post content via
 *      `apply_filters('the_content', ...)` so Gutenberg blocks expand.
 *   2. Wrap the rendered HTML in the outer email shell
 *      (templates/email-wrapper.php).
 *   3. Inline the email-safe CSS (Email_Css) onto every matching element
 *      so Outlook / mobile clients that ignore <style> blocks still render
 *      correctly. Library: tijsverkoyen/css-to-inline-styles, bundled via
 *      Composer.
 *   4. Apply merge tags to the whole wrapped HTML and to the subject and
 *      preheader independently.
 *   5. Generate a plain-text fallback from the merged HTML.
 *
 * Inliner caching: the CssToInlineStyles instance is created on first use
 * and reused across every render() call on this Template_Renderer
 * instance — the dispatcher keeps one renderer for the lifetime of a batch
 * (~50 sends), so all 50 share the same inliner. The CSS string itself is
 * cached at the Email_Css static level so multiple renderers in one
 * request also share the resolved (post-filter) copy.
 *
 * Notes on intentional non-features:
 *   - No image proxying or absolute-URL rewriting beyond what core does.
 *   - No support for non-UTF-8 charsets. The wrapper hard-codes UTF-8;
 *     non-Latin sites are unaffected, exotic legacy encodings are not.
 */
class Template_Renderer {

	/**
	 * Lazy-initialized CSS inliner. Instantiated on first render() call
	 * that has CSS to apply; reused for every subsequent call on this
	 * instance (the dispatcher holds one renderer per run).
	 */
	private ?\TijsVerkoyen\CssToInlineStyles\CssToInlineStyles $css_inliner = null;

	public function __construct(
		private ?Merge_Tags $merge_tags = null,
	) {
		$this->merge_tags ??= new Merge_Tags();
	}

	/**
	 * Links are left as written: Emerge rewrites them for click tracking when
	 * it sends.
	 *
	 * @param array<string, string> $context Merge-tag values.
	 * @return array{subject: string, html: string, text: string, preheader: string}
	 */
	public function render( Template $template, array $context ): array {
		$body_html   = $this->render_post_content( $template );
		// Subject defaults to the template name (CPT title) when the meta
		// field is empty — same convention as WP_Post titles. Editors can
		// still type a richer, merge-tag-driven subject when they need to.
		$raw_subject = '' !== trim( $template->subject ) ? $template->subject : $template->name;
		$subject     = $this->merge_tags->apply( $raw_subject, $context );
		$preheader   = $this->merge_tags->apply( $template->preheader, $context );
		$wrapped     = $this->wrap( $body_html, $subject, $preheader );
		// Inline before merge tags fill in: the wrapper's <style> block is
		// static, and the inliner only touches HTML attributes (not text
		// nodes), so dynamic merge-tag values pass through untouched on the
		// next step.
		$inlined     = self::restore_encoded_tags( $this->inline_css( $wrapped ) );
		$merged_html = $this->merge_tags->apply( $inlined, $context );

		$plain = $this->html_to_text( $merged_html );

		return array(
			'subject'   => $subject,
			'html'      => $merged_html,
			'text'      => $plain,
			'preheader' => $preheader,
		);
	}

	/**
	 * Run the post content through `the_content` so Gutenberg blocks
	 * render. We temporarily clear the global `$post` and restore it after
	 * — keeps queries elsewhere (admin notices, etc.) from accidentally
	 * picking up the template post.
	 */
	private function render_post_content( Template $template ): string {
		$post = get_post( $template->id );
		if ( ! $post ) {
			return '';
		}
		$original_post = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		/** This filter is core WordPress; we intentionally run through it. */
		$rendered = apply_filters( 'the_content', $template->content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		wp_reset_postdata();
		if ( null !== $original_post ) {
			$GLOBALS['post'] = $original_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		return (string) $rendered;
	}

	/**
	 * Inline the email-safe stylesheet onto every matching element. Uses
	 * tijsverkoyen/css-to-inline-styles (the inliner used by Symfony
	 * Mailer). Fails open: if the library isn't loaded (e.g., vendor/
	 * missing) or the conversion throws, the un-inlined HTML is returned —
	 * better to ship a slightly uglier email than to fail the whole send.
	 *
	 * Per-instance inliner cache: instantiate once, reuse for every
	 * subsequent render() call. The CSS string itself is cached statically
	 * inside Email_Css so multiple renderers in one request share it.
	 */
	/**
	 * The inliner re-serializes the HTML through libxml, and older libxml
	 * (2.9.x, common on shared hosts) percent-encodes URL attributes:
	 * `href="{{unsubscribe_url}}"` comes out as `%7B%7Bunsubscribe_url%7D%7D`,
	 * which no merge step recognizes — the link ships dead. Put the tags back.
	 */
	/**
	 * Drops links left with an empty href — a {{view_in_browser_url}} or
	 * {{unsubscribe_url}} that has nothing to point at in this email — with
	 * the " · " separator beside each, so the footer doesn't show a link to
	 * nowhere or a stray dot.
	 */
	public static function strip_empty_links( string $html ): string {
		$link = '<a\b[^>]*\bhref=""[^>]*>[^<]*<\/a>';
		$sep  = '\s*(?:&nbsp;|\x{00A0})*·(?:&nbsp;|\x{00A0})*\s*';
		$html = (string) preg_replace( '/' . $link . $sep . '/u', '', $html );
		$html = (string) preg_replace( '/' . $sep . $link . '/u', '', $html );
		$html = (string) preg_replace( '/' . $link . '/u', '', $html );
		// …and the line break that followed them when the footer's whole
		// link row went.
		return (string) preg_replace( '/(<td\b[^>]*\bclass="emerge-footer"[^>]*>)\s*<br\s*\/?>/', '$1', $html );
	}

	public static function restore_encoded_tags( string $html ): string {
		return (string) preg_replace( '/%7B%7B\s*([a-z0-9_]+)\s*%7D%7D/i', '{{$1}}', $html );
	}

	private function inline_css( string $html ): string {
		$css = Email_Css::get();
		if ( '' === $css ) {
			return $html;
		}
		if ( null === $this->css_inliner ) {
			if ( ! class_exists( '\\TijsVerkoyen\\CssToInlineStyles\\CssToInlineStyles' ) ) {
				return $html;
			}
			$this->css_inliner = new \TijsVerkoyen\CssToInlineStyles\CssToInlineStyles();
		}
		try {
			return $this->css_inliner->convert( $html, $css );
		} catch ( \Throwable $e ) {
			return $html;
		}
	}

	private function wrap( string $body, string $subject, string $preheader ): string {
		/**
		 * Filters the full wrapped HTML before merge-tag processing.
		 * Implementations should return a complete `<html>...</html>`
		 * document. Receives the inner body that should be placed inside
		 * the shell.
		 *
		 * @param string|null $custom_html  Return non-null to replace the default shell entirely.
		 * @param string      $body         Inner body HTML (post content, already block-rendered).
		 * @param string      $subject      Merged subject line.
		 * @param string      $preheader    Merged preheader text.
		 */
		$custom = apply_filters( 'emerge_campaigns_email_wrapper', null, $body, $subject, $preheader );
		if ( is_string( $custom ) && '' !== $custom ) {
			return $custom;
		}

		// $body / $subject / $preheader are in scope from the method signature
		// and are consumed by the required template.
		ob_start();
		require EMERGE_CAMPAIGNS_PATH . 'templates/email-wrapper.php';
		return (string) ob_get_clean();
	}

	/**
	 * Convert HTML email body to a plain-text equivalent suitable for the
	 * multipart/alternative `text/plain` part. Rules:
	 *   - Replace `<br>` and block-level closers with newlines.
	 *   - Expand `<a href="X">Y</a>` to `Y (X)` so the URL is visible.
	 *   - Strip remaining tags and decode entities.
	 *   - Collapse runs of blank lines.
	 *
	 * Not a perfect inverse of the HTML — just legible enough for clients
	 * that fall back to text.
	 */
	private function html_to_text( string $html ): string {
		$text = preg_replace( '#<br\s*/?>#i', "\n", $html ) ?? $html;
		$text = preg_replace( '#</(p|div|h[1-6]|li|tr|blockquote)>#i', "\n\n", $text ) ?? $text;
		$text = preg_replace_callback(
			'#<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is',
			static function ( array $m ): string {
				$label = trim( wp_strip_all_tags( (string) $m[2] ) );
				$url   = (string) $m[1];
				if ( '' === $label || $label === $url ) {
					return $url;
				}
				return $label . ' (' . $url . ')';
			},
			$text
		);
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text ) ?? $text;
		return trim( $text );
	}
}
