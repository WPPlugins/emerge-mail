<?php

namespace Emerge\Campaigns\Subscribe;

defined( 'ABSPATH' ) || exit;

/**
 * `[emerge_subscribe]` shortcode. Accepts the same attribute set as the
 * block and the widget; all three resolve into `Subscribe_Renderer::render()`.
 *
 *   [emerge_subscribe]
 *   [emerge_subscribe heading="Get our weekly roundup" button="Sign me up"]
 *   [emerge_subscribe show_name="1" consent="By subscribing you agree to receive marketing emails."]
 */
final class Subscribe_Shortcode {

	public const TAG = 'emerge_campaigns_subscribe';

	// Pre-0.3.0 tag. Kept registered so `[emerge_subscribe]` already embedded
	// in published content keeps rendering. Prefer self::TAG in new content.
	public const LEGACY_TAG = 'emerge_subscribe';

	public function __construct(
		private ?Subscribe_Renderer $renderer = null,
	) {
		$this->renderer ??= new Subscribe_Renderer();
	}

	public function register(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
		add_shortcode( self::LEGACY_TAG, array( $this, 'render' ) );
	}

	/**
	 * @param array<string, mixed>|string $atts
	 */
	public function render( $atts = array() ): string {
		$atts = shortcode_atts( Subscribe_Renderer::defaults(), is_array( $atts ) ? $atts : array(), self::TAG );

		// Shortcode atts are all strings — convert booleans coming in as
		// "1" / "true" / "" so the renderer's `! empty()` check works.
		$atts['show_name'] = filter_var( $atts['show_name'], FILTER_VALIDATE_BOOLEAN );

		return $this->renderer->render( $atts );
	}
}
