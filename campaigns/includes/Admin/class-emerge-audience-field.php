<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Campaigns\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * The Audience picker for campaigns, newsletters and "new post published"
 * automations: an Emerge segment, or every subscribed contact in Emerge —
 * Emerge picks the recipients when the email goes out. Posts as
 * `platform_segment` (a segment id, or Campaign::AUDIENCE_ALL).
 */
final class Emerge_Audience_Field {

	/**
	 * @param string                $current  The stored audience — a segment id or name (carried over), or AUDIENCE_ALL.
	 * @param array<string, string> $attrs    Extra attributes for the <select>.
	 */
	public static function render( string $current, bool $editable, array $attrs = array() ): void {
		$platform = \Emerge_Mail\Plugin::instance()->platform();
		$segments = $platform && $platform->is_linked() ? $platform->segments() : new \WP_Error( 'emerge_platform_unlinked', '' );
		if ( is_wp_error( $segments ) ) {
			echo '<p class="description">' . esc_html__( 'Couldn’t load your Emerge segments just now — reload to try again. Emails go to segments in your Emerge account.', 'emerge-mail' ) . '</p>';
			printf( '<input type="hidden" name="platform_segment" value="%s" />', esc_attr( $current ) );
			return;
		}
		$extra = '';
		foreach ( $attrs as $key => $value ) {
			$extra .= sprintf( ' %s="%s"', esc_attr( $key ), esc_attr( $value ) );
		}
		?>
		<select id="platform_segment" name="platform_segment" required<?php echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each attribute escaped above. ?> <?php disabled( ! $editable ); ?>>
			<option value=""><?php esc_html_e( '— select —', 'emerge-mail' ); ?></option>
			<option value="<?php echo esc_attr( Campaign::AUDIENCE_ALL ); ?>" <?php selected( $current, Campaign::AUDIENCE_ALL ); ?>>
				<?php esc_html_e( 'All subscribed contacts', 'emerge-mail' ); ?>
			</option>
			<?php foreach ( $segments as $seg ) : ?>
				<?php
				$seg_id   = (string) ( $seg['id'] ?? '' );
				$seg_name = (string) ( $seg['name'] ?? '' );
				// Carried over from before keeps its segment by name.
				$selected = '' !== $current && ( $current === $seg_id || $current === $seg_name );
				?>
				<option value="<?php echo esc_attr( $seg_id ); ?>" <?php selected( $selected ); ?>>
					<?php
					printf(
						/* translators: 1: segment name, 2: number of subscribed contacts */
						esc_html__( '%1$s — %2$s subscribed', 'emerge-mail' ),
						esc_html( $seg_name ),
						esc_html( number_format_i18n( (int) ( $seg['subscribed'] ?? 0 ) ) )
					);
					?>
				</option>
			<?php endforeach; ?>
		</select>
		<p class="description">
			<?php
			printf(
				/* translators: %s: link to segments in Emerge */
				esc_html__( 'Segments are kept in Emerge: contacts from your site are tagged with where they came from and the segments they’re in here. %s', 'emerge-mail' ),
				'<a href="' . esc_url( $platform->app_url() . '/dashboard/contacts?tab=segments' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Manage segments in Emerge', 'emerge-mail' ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL and label escaped inline.
			);
			?>
		</p>
		<?php
	}
}
