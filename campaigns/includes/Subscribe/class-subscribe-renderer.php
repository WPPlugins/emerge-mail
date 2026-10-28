<?php

namespace Emerge\Campaigns\Subscribe;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Emerge Subscribe form HTML. Shared between the shortcode,
 * widget, and block render callback — all three entry points pass the
 * same attribute shape so the markup stays identical.
 *
 * The form works two ways:
 *   - Progressive enhancement: subscribe.js hijacks the submit, POSTs JSON
 *     to /wp-json/emerge-campaigns/v1/subscribe, renders the result inline
 *     with no page reload.
 *   - No-JS fallback: a classic POST to the current URL, processed by
 *     `Subscribe_Handler::maybe_handle()` on `init` and 302'd back with
 *     `?emerge_subscribed=1#emerge-subscribe` so the renderer can pull
 *     the result from a per-IP transient and surface it inline.
 *
 * Same nonce, same fields, same `process()` core — the transport differs.
 */
final class Subscribe_Renderer {

	public const STYLE_HANDLE  = 'emerge-campaigns-subscribe';
	public const SCRIPT_HANDLE = 'emerge-campaigns-subscribe';

	/**
	 * Registers the front-end stylesheet + script so the renderer can lazily
	 * enqueue them without re-registering every render. Called once from
	 * `Plugin::boot()`.
	 */
	public static function register_assets(): void {
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				wp_register_style(
					self::STYLE_HANDLE,
					EMERGE_CAMPAIGNS_URL . 'assets/css/subscribe.css',
					array(),
					EMERGE_CAMPAIGNS_VERSION
				);
				wp_register_script(
					self::SCRIPT_HANDLE,
					EMERGE_CAMPAIGNS_URL . 'assets/js/subscribe.js',
					array(),
					EMERGE_CAMPAIGNS_VERSION,
					array( 'in_footer' => true, 'strategy' => 'defer' )
				);
			}
		);
	}

	/**
	 * Default attributes. Used by the shortcode/block/widget to merge in
	 * caller-supplied overrides via `shortcode_atts` / `wp_parse_args`.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'heading'     => __( 'Subscribe to our newsletter', 'emerge-mail' ),
			'description' => __( 'Get our latest posts in your inbox.', 'emerge-mail' ),
			'button'      => __( 'Subscribe', 'emerge-mail' ),
			'placeholder' => __( 'you@example.com', 'emerge-mail' ),
			'show_name'   => false,
			'consent'     => '',
		);
	}

	/**
	 * @param array<string, mixed> $atts
	 */
	public function render( array $atts ): string {
		$atts      = wp_parse_args( $atts, self::defaults() );
		$show_name = ! empty( $atts['show_name'] );
		$consent   = trim( (string) $atts['consent'] );
		$handler   = new Subscribe_Handler();
		$result    = $handler->consume_result();
		$form_id   = 'emerge-subscribe-' . wp_unique_id();

		// Lazy-enqueue the stylesheet and script — only loaded on pages that
		// actually render a subscribe form. Safe to call after
		// `wp_enqueue_scripts` (shortcode/block render happens during template
		// output, well past the scripts hook); WordPress prints late-enqueued
		// assets in the footer if needed.
		wp_enqueue_style( self::STYLE_HANDLE );
		wp_enqueue_script( self::SCRIPT_HANDLE );

		// Settings consumed by subscribe.js — REST endpoint URL plus
		// button-state and error-fallback labels (translated server-side).
		// wp_add_inline_script + wp_json_encode gives us a single object
		// without polluting any 'data' globals.
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.emergeCampaignsSubscribe = ' . wp_json_encode(
				array(
					'restUrl'           => rest_url( Subscribe_Handler::REST_NAMESPACE . Subscribe_Handler::REST_ROUTE ),
					'submittingLabel'   => __( 'Subscribing…', 'emerge-mail' ),
					'successLabel'      => __( "Thanks — you're subscribed.", 'emerge-mail' ),
					'errorLabel'        => __( 'Something went wrong. Please try again.', 'emerge-mail' ),
					'networkErrorLabel' => __( 'Could not reach the server. Please check your connection and try again.', 'emerge-mail' ),
				)
			) . ';',
			'before'
		);

		ob_start();
		?>
		<div class="emerge-subscribe" id="emerge-subscribe">
			<?php if ( '' !== (string) $atts['heading'] ) : ?>
				<h3 class="emerge-subscribe__heading"><?php echo esc_html( (string) $atts['heading'] ); ?></h3>
			<?php endif; ?>

			<?php if ( '' !== (string) $atts['description'] ) : ?>
				<p class="emerge-subscribe__description"><?php echo esc_html( (string) $atts['description'] ); ?></p>
			<?php endif; ?>

			<?php if ( null !== $result ) : ?>
				<?php $this->render_result_notice( $handler, $result ); ?>
			<?php endif; ?>

			<form class="emerge-subscribe__form" method="post" id="<?php echo esc_attr( $form_id ); ?>">
				<?php wp_nonce_field( Subscribe_Handler::NONCE_ACTION, Subscribe_Handler::NONCE_NAME ); ?>
				<input type="hidden" name="<?php echo esc_attr( Subscribe_Handler::ACTION_PARAM ); ?>" value="1" />

				<?php if ( $show_name ) : ?>
					<div class="emerge-subscribe__row emerge-subscribe__row--names">
						<label class="emerge-subscribe__field">
							<span class="emerge-subscribe__label"><?php esc_html_e( 'First name', 'emerge-mail' ); ?></span>
							<input type="text"
								name="<?php echo esc_attr( Subscribe_Handler::FIRST_PARAM ); ?>"
								autocomplete="given-name"
								class="emerge-subscribe__input" />
						</label>
						<label class="emerge-subscribe__field">
							<span class="emerge-subscribe__label"><?php esc_html_e( 'Last name', 'emerge-mail' ); ?></span>
							<input type="text"
								name="<?php echo esc_attr( Subscribe_Handler::LAST_PARAM ); ?>"
								autocomplete="family-name"
								class="emerge-subscribe__input" />
						</label>
					</div>
				<?php endif; ?>

				<div class="emerge-subscribe__row">
					<label class="emerge-subscribe__field emerge-subscribe__field--email">
						<span class="emerge-subscribe__label screen-reader-text"><?php esc_html_e( 'Email address', 'emerge-mail' ); ?></span>
						<input type="email"
							name="<?php echo esc_attr( Subscribe_Handler::EMAIL_PARAM ); ?>"
							placeholder="<?php echo esc_attr( (string) $atts['placeholder'] ); ?>"
							autocomplete="email"
							required
							class="emerge-subscribe__input" />
					</label>
					<button type="submit" class="emerge-subscribe__button">
						<?php echo esc_html( (string) $atts['button'] ); ?>
					</button>
				</div>

				<?php /* Honeypot: visually hidden, ignored by humans, irresistible to bots. */ ?>
				<div class="emerge-subscribe__honeypot" aria-hidden="true">
					<label>
						<?php esc_html_e( 'Website (leave blank)', 'emerge-mail' ); ?>
						<input type="text"
							name="<?php echo esc_attr( Subscribe_Handler::HONEYPOT_PARAM ); ?>"
							tabindex="-1"
							autocomplete="off" />
					</label>
				</div>

				<?php if ( '' !== $consent ) : ?>
					<p class="emerge-subscribe__consent"><?php echo wp_kses_post( $consent ); ?></p>
				<?php endif; ?>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private function render_result_notice( Subscribe_Handler $handler, string $code ): void {
		[ $level, $message ] = $handler->result_copy( $code );
		printf(
			'<div class="emerge-subscribe__notice emerge-subscribe__notice--%1$s" role="status">%2$s</div>',
			esc_attr( $level ),
			esc_html( $message )
		);
	}
}
