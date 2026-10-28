<?php

namespace Emerge\Campaigns\Subscribe;

defined( 'ABSPATH' ) || exit;

/**
 * Classic widget wrapper for the Emerge Subscribe form. Surfaces in
 * Appearance → Widgets for themes that still use the classic widget UI.
 * Block-themed sites should use the block instead.
 */
final class Subscribe_Widget extends \WP_Widget {

	public function __construct() {
		parent::__construct(
			'emerge_campaigns_subscribe',
			__( 'Emerge Subscribe', 'emerge-mail' ),
			array(
				'description' => __( 'Email subscription form. Submissions are added to your Emerge Mail contacts.', 'emerge-mail' ),
				'classname'   => 'widget_emerge_campaigns_subscribe',
			)
		);
	}

	public static function register(): void {
		add_action(
			'widgets_init',
			static function (): void {
				register_widget( __CLASS__ );
			}
		);
	}

	/**
	 * @param array<string, mixed> $args
	 * @param array<string, mixed> $instance
	 */
	public function widget( $args, $instance ): void {
		$renderer = new Subscribe_Renderer();
		$html     = $renderer->render(
			array(
				'heading'     => isset( $instance['heading'] ) ? (string) $instance['heading'] : Subscribe_Renderer::defaults()['heading'],
				'description' => isset( $instance['description'] ) ? (string) $instance['description'] : Subscribe_Renderer::defaults()['description'],
				'button'      => isset( $instance['button'] ) ? (string) $instance['button'] : Subscribe_Renderer::defaults()['button'],
				'show_name'   => ! empty( $instance['show_name'] ),
				'consent'     => isset( $instance['consent'] ) ? (string) $instance['consent'] : '',
			)
		);

		// `before_widget` / `after_widget` come from the registered sidebar's
		// theme markup wrapper. The renderer's own heading replaces the more
		// common `before_title / title / after_title` pattern so the styling
		// matches block + shortcode placements.
		echo $args['before_widget'] ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Theme-supplied wrapper.
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Renderer escapes per field.
		echo $args['after_widget'] ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Theme-supplied wrapper.
	}

	/**
	 * @param array<string, mixed> $instance
	 */
	public function form( $instance ): void {
		$defaults = Subscribe_Renderer::defaults();
		$heading     = isset( $instance['heading'] ) ? (string) $instance['heading'] : (string) $defaults['heading'];
		$description = isset( $instance['description'] ) ? (string) $instance['description'] : (string) $defaults['description'];
		$button      = isset( $instance['button'] ) ? (string) $instance['button'] : (string) $defaults['button'];
		$show_name   = ! empty( $instance['show_name'] );
		$consent     = isset( $instance['consent'] ) ? (string) $instance['consent'] : '';
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'heading' ) ); ?>"><?php esc_html_e( 'Heading', 'emerge-mail' ); ?></label>
			<input class="widefat" type="text"
				id="<?php echo esc_attr( $this->get_field_id( 'heading' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'heading' ) ); ?>"
				value="<?php echo esc_attr( $heading ); ?>" />
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'description' ) ); ?>"><?php esc_html_e( 'Description', 'emerge-mail' ); ?></label>
			<textarea class="widefat" rows="2"
				id="<?php echo esc_attr( $this->get_field_id( 'description' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'description' ) ); ?>"><?php echo esc_textarea( $description ); ?></textarea>
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'button' ) ); ?>"><?php esc_html_e( 'Button label', 'emerge-mail' ); ?></label>
			<input class="widefat" type="text"
				id="<?php echo esc_attr( $this->get_field_id( 'button' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'button' ) ); ?>"
				value="<?php echo esc_attr( $button ); ?>" />
		</p>
		<p>
			<input type="checkbox"
				id="<?php echo esc_attr( $this->get_field_id( 'show_name' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'show_name' ) ); ?>"
				value="1" <?php checked( $show_name ); ?> />
			<label for="<?php echo esc_attr( $this->get_field_id( 'show_name' ) ); ?>"><?php esc_html_e( 'Ask for first / last name', 'emerge-mail' ); ?></label>
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'consent' ) ); ?>"><?php esc_html_e( 'Consent line (optional)', 'emerge-mail' ); ?></label>
			<textarea class="widefat" rows="2"
				id="<?php echo esc_attr( $this->get_field_id( 'consent' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'consent' ) ); ?>"><?php echo esc_textarea( $consent ); ?></textarea>
			<small><?php esc_html_e( 'Optional disclosure shown under the form. Basic HTML allowed.', 'emerge-mail' ); ?></small>
		</p>
		<?php
	}

	/**
	 * @param array<string, mixed> $new_instance
	 * @param array<string, mixed> $old_instance
	 * @return array<string, mixed>
	 */
	public function update( $new_instance, $old_instance ): array {
		return array(
			'heading'     => isset( $new_instance['heading'] ) ? sanitize_text_field( (string) $new_instance['heading'] ) : '',
			'description' => isset( $new_instance['description'] ) ? sanitize_text_field( (string) $new_instance['description'] ) : '',
			'button'      => isset( $new_instance['button'] ) ? sanitize_text_field( (string) $new_instance['button'] ) : '',
			'show_name'   => ! empty( $new_instance['show_name'] ),
			'consent'     => isset( $new_instance['consent'] ) ? wp_kses_post( (string) $new_instance['consent'] ) : '',
		);
	}
}
