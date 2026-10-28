<?php

namespace Emerge\Campaigns\Subscribe;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `emerge-campaigns/subscribe` block via block.json. The
 * editor UI is a tiny ServerSideRender preview + Inspector controls
 * (see `blocks/subscribe/index.js`). All actual form output is rendered
 * server-side through `Subscribe_Renderer` so the markup is identical
 * to what the shortcode and widget produce.
 */
final class Subscribe_Block {

	public const BLOCK_NAME = 'emerge-campaigns/subscribe';

	public function __construct(
		private ?Subscribe_Renderer $renderer = null,
	) {
		$this->renderer ??= new Subscribe_Renderer();
	}

	public function register(): void {
		add_action( 'init', array( $this, 'register_block' ) );
	}

	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		register_block_type(
			EMERGE_CAMPAIGNS_PATH . 'blocks/subscribe',
			array(
				'render_callback' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	public function render( array $attributes ): string {
		return $this->renderer->render(
			array(
				'heading'     => isset( $attributes['heading'] ) ? (string) $attributes['heading'] : Subscribe_Renderer::defaults()['heading'],
				'description' => isset( $attributes['description'] ) ? (string) $attributes['description'] : Subscribe_Renderer::defaults()['description'],
				'button'      => isset( $attributes['button'] ) ? (string) $attributes['button'] : Subscribe_Renderer::defaults()['button'],
				'show_name'   => ! empty( $attributes['showName'] ),
				'consent'     => isset( $attributes['consent'] ) ? (string) $attributes['consent'] : '',
			)
		);
	}
}
