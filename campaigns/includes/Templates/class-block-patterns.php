<?php

namespace Emerge\Campaigns\Templates;

defined( 'ABSPATH' ) || exit;

/**
 * Registers a dedicated block-pattern category for email templates and
 * ships two starter layouts.
 *
 * Patterns are registered globally (WordPress core has no per-CPT
 * restriction mechanism for block patterns), but the category label makes
 * the intent obvious in the inserter so they don't get used by mistake on
 * regular posts.
 *
 * We do NOT restrict `allowed_block_types_all` for the ec_template post
 * type — by design, blocks like Query Loop are useful for newsletters
 * that want to pull in latest posts.
 */
class Block_Patterns {

	private const CATEGORY = 'emerge-campaigns-email';

	public function register(): void {
		add_action( 'init', array( $this, 'register_patterns' ), 11 );
	}

	public function register_patterns(): void {
		if ( ! function_exists( 'register_block_pattern_category' ) || ! function_exists( 'register_block_pattern' ) ) {
			return;
		}

		register_block_pattern_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Emerge email', 'emerge-mail' ),
				'description' => __( 'Layouts designed for Emerge Mail’s email templates.', 'emerge-mail' ),
			)
		);

		register_block_pattern( 'emerge-campaigns/newsletter', $this->newsletter_pattern() );
		register_block_pattern( 'emerge-campaigns/receipt', $this->receipt_pattern() );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function newsletter_pattern(): array {
		$content = '<!-- wp:heading {"level":1,"style":{"typography":{"fontSize":"28px"}}} -->'
			. '<h1 style="font-size:28px">' . esc_html__( 'This month at {{site_name}}', 'emerge-mail' ) . '</h1>'
			. '<!-- /wp:heading -->'
			. '<!-- wp:paragraph -->'
			. '<p>' . esc_html__( 'Hi {{first_name}}, here\'s what\'s new since we last wrote.', 'emerge-mail' ) . '</p>'
			. '<!-- /wp:paragraph -->'
			. '<!-- wp:separator -->'
			. '<hr class="wp-block-separator has-alpha-channel-opacity" />'
			. '<!-- /wp:separator -->'
			. '<!-- wp:heading {"level":2} -->'
			. '<h2>' . esc_html__( 'Latest posts', 'emerge-mail' ) . '</h2>'
			. '<!-- /wp:heading -->'
			. '<!-- wp:query {"queryId":0,"query":{"perPage":3,"pages":0,"offset":0,"postType":"post","order":"desc","orderBy":"date","inherit":false}} -->'
			. '<div class="wp-block-query">'
			. '<!-- wp:post-template -->'
			. '<!-- wp:post-title {"isLink":true} /-->'
			. '<!-- wp:post-excerpt /-->'
			. '<!-- /wp:post-template -->'
			. '</div>'
			. '<!-- /wp:query -->'
			. '<!-- wp:separator -->'
			. '<hr class="wp-block-separator has-alpha-channel-opacity" />'
			. '<!-- /wp:separator -->'
			. '<!-- wp:paragraph {"align":"center","style":{"typography":{"fontSize":"14px"}}} -->'
			. '<p class="has-text-align-center" style="font-size:14px">' . esc_html__( 'Thanks for reading. — The {{site_name}} team', 'emerge-mail' ) . '</p>'
			. '<!-- /wp:paragraph -->';

		return array(
			'title'       => __( 'Newsletter — Latest posts', 'emerge-mail' ),
			'description' => __( 'Greeting, the three most recent posts via Query Loop, signed-off footer line.', 'emerge-mail' ),
			'categories'  => array( self::CATEGORY ),
			'content'     => $content,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function receipt_pattern(): array {
		$content = '<!-- wp:heading {"level":1,"style":{"typography":{"fontSize":"24px"}}} -->'
			. '<h1 style="font-size:24px">' . esc_html__( 'Thanks for your order, {{first_name}}', 'emerge-mail' ) . '</h1>'
			. '<!-- /wp:heading -->'
			. '<!-- wp:paragraph -->'
			. '<p>' . esc_html__( 'We\'ve received your order and are getting it ready. Your details are below.', 'emerge-mail' ) . '</p>'
			. '<!-- /wp:paragraph -->'
			. '<!-- wp:heading {"level":3} -->'
			. '<h3>' . esc_html__( 'Order summary', 'emerge-mail' ) . '</h3>'
			. '<!-- /wp:heading -->'
			. '<!-- wp:table -->'
			. '<figure class="wp-block-table"><table>'
			. '<thead><tr><th>' . esc_html__( 'Item', 'emerge-mail' ) . '</th><th>' . esc_html__( 'Qty', 'emerge-mail' ) . '</th><th>' . esc_html__( 'Price', 'emerge-mail' ) . '</th></tr></thead>'
			. '<tbody><tr><td>' . esc_html__( 'Item name', 'emerge-mail' ) . '</td><td>1</td><td>$0.00</td></tr></tbody>'
			. '<tfoot><tr><td>' . esc_html__( 'Total', 'emerge-mail' ) . '</td><td></td><td>$0.00</td></tr></tfoot>'
			. '</table></figure>'
			. '<!-- /wp:table -->'
			. '<!-- wp:separator -->'
			. '<hr class="wp-block-separator has-alpha-channel-opacity" />'
			. '<!-- /wp:separator -->'
			. '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"left"}} -->'
			. '<div class="wp-block-buttons">'
			. '<!-- wp:button -->'
			. '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="{{site_url}}">' . esc_html__( 'View your order', 'emerge-mail' ) . '</a></div>'
			. '<!-- /wp:button -->'
			. '</div>'
			. '<!-- /wp:buttons -->'
			. '<!-- wp:paragraph {"style":{"typography":{"fontSize":"14px"}}} -->'
			. '<p style="font-size:14px">' . esc_html__( 'Questions? Just reply to this email.', 'emerge-mail' ) . '</p>'
			. '<!-- /wp:paragraph -->';

		return array(
			'title'       => __( 'Transactional — Order receipt', 'emerge-mail' ),
			'description' => __( 'Order-confirmation skeleton with a thank-you heading, table for line items, totals row, and a CTA button.', 'emerge-mail' ),
			'categories'  => array( self::CATEGORY ),
			'content'     => $content,
		);
	}
}
