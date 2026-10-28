<?php

namespace Emerge\Campaigns\Templates;

defined( 'ABSPATH' ) || exit;

/**
 * Email-safe CSS that gets inlined into every rendered template.
 *
 * Targets the Gutenberg block defaults that look broken in email when the
 * theme stylesheet isn't loaded (Query Loop bullets, list spacing, column
 * layouts that collapse without flexbox support, etc.). Intentionally NOT
 * a port of the WP core block library — that's ~50KB+ and most of it is
 * irrelevant to a 600px-wide email column.
 *
 * Override the entire stylesheet with the `emerge_campaigns_inline_css`
 * filter. Returning an empty string disables inlining entirely.
 *
 * Caching: the post-filter string is memoized at the static level so every
 * Template_Renderer in a request reads from one resolved copy. Filters never
 * change mid-request in any realistic scenario; flush_cache() exists for
 * tests / dev tooling that need to swap the filter mid-execution.
 */
final class Email_Css {

	private static ?string $cached = null;

	public static function get(): string {
		if ( null !== self::$cached ) {
			return self::$cached;
		}
		/**
		 * Filters the email-safe CSS inlined into every rendered template.
		 * Return a CSS string; return empty to disable inlining.
		 *
		 * @param string $css
		 */
		self::$cached = (string) apply_filters( 'emerge_campaigns_inline_css', self::default_css() );
		return self::$cached;
	}

	public static function flush_cache(): void {
		self::$cached = null;
	}

	/**
	 * Curated stylesheet. Kept as a method (not a const) so heredoc
	 * indentation reads cleanly under PHPCS without needing to fight const
	 * expression parsing.
	 */
	private static function default_css(): string {
		return <<<'CSS'
/* ----- Query Loop block ----- */
/* Strip default <ul> bullets / indentation that mail clients fall back to
   when the theme CSS isn't loaded. */
.wp-block-post-template,
.wp-block-post-template.is-layout-flow,
.wp-block-post-template-is-layout-flow {
	list-style: none;
	padding: 0;
	margin: 0 0 16px 0;
}
.wp-block-post-template > li,
.wp-block-post {
	list-style: none;
	margin: 0 0 24px 0;
	padding: 0;
}

/* ----- Post title (inside Query Loop) ----- */
.wp-block-post-title {
	margin: 0 0 6px 0;
	font-size: 18px;
	line-height: 1.3;
	font-weight: 600;
}
.wp-block-post-title a {
	color: #1f2937;
	text-decoration: none;
}

/* ----- Post excerpt / date / author ----- */
.wp-block-post-excerpt,
.wp-block-post-excerpt__excerpt {
	margin: 0 0 8px 0;
	font-size: 15px;
	line-height: 1.5;
	color: #374151;
}
.wp-block-post-date,
.wp-block-post-author-name {
	display: inline-block;
	margin: 0 8px 0 0;
	font-size: 13px;
	color: #6b7280;
}

/* ----- Featured image ----- */
.wp-block-post-featured-image {
	margin: 0 0 12px 0;
}
.wp-block-post-featured-image img {
	max-width: 100%;
	height: auto;
	display: block;
}

/* ----- List block ----- */
.wp-block-list {
	margin: 0 0 16px 0;
	padding-left: 20px;
}

/* ----- Separator ----- */
.wp-block-separator,
hr.wp-block-separator {
	border: 0;
	border-top: 1px solid #e5e7eb;
	margin: 24px 0;
	height: 0;
}

/* ----- Columns: fall back to stacked since Outlook ignores flex/grid ----- */
.wp-block-columns {
	display: block;
}
.wp-block-column {
	display: block;
	width: 100%;
}

/* ----- Button block ----- */
.wp-block-button {
	margin: 0 0 16px 0;
}
.wp-block-button__link {
	display: inline-block;
	padding: 12px 24px;
	background: #2563eb;
	color: #ffffff;
	text-decoration: none;
	border-radius: 6px;
	font-weight: 500;
}

/* ----- Image block ----- */
.wp-block-image {
	margin: 0 0 16px 0;
}
.wp-block-image img {
	max-width: 100%;
	height: auto;
	display: block;
}

/* ----- Headings ----- */
h1, h2, h3, h4, h5, h6 {
	margin: 16px 0 8px 0;
	line-height: 1.3;
	color: #111827;
}
CSS;
	}
}
