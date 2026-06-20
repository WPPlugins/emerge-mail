<?php
/**
 * @var array<int, string> $enabled_keys
 */

defined( 'ABSPATH' ) || exit;

$emerge_definitions = Emerge_Mail\Suppression_Manager::definitions();
$emerge_categories  = Emerge_Mail\Suppression_Manager::categories();
$emerge_enabled_map = array_flip( $enabled_keys );

$emerge_grouped = array();
foreach ( $emerge_definitions as $emerge_key => $emerge_def ) {
	$emerge_grouped[ $emerge_def['category'] ][ $emerge_key ] = $emerge_def;
}
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Email Controls', 'emerge-mail' ); ?></h1>
	<p class="description">
		<?php
		esc_html_e(
			'Suppress WordPress notifications sent to you as the site admin or post editor. Each checkbox you tick stops that notification from being sent and records it in the Activity Log instead. End-user notifications such as password resets are not listed here — users need those.',
			'emerge-mail'
		);
		?>
	</p>

	<form method="post">
		<?php wp_nonce_field( 'emerge_mail_email_controls' ); ?>

		<?php foreach ( $emerge_categories as $emerge_cat_key => $emerge_cat_label ) : ?>
			<?php if ( empty( $emerge_grouped[ $emerge_cat_key ] ) ) { continue; } ?>
			<h2><?php echo esc_html( $emerge_cat_label ); ?></h2>
			<table class="form-table" role="presentation">
				<tbody>
					<?php foreach ( $emerge_grouped[ $emerge_cat_key ] as $emerge_key => $emerge_def ) : ?>
						<tr>
							<th scope="row">
								<label for="emerge_suppress_<?php echo esc_attr( sanitize_html_class( $emerge_key ) ); ?>">
									<?php echo esc_html( $emerge_def['label'] ); ?>
								</label>
							</th>
							<td>
								<label for="emerge_suppress_<?php echo esc_attr( sanitize_html_class( $emerge_key ) ); ?>">
									<input type="checkbox"
										id="emerge_suppress_<?php echo esc_attr( sanitize_html_class( $emerge_key ) ); ?>"
										name="emerge_suppress[]"
										value="<?php echo esc_attr( $emerge_key ); ?>"
										<?php checked( isset( $emerge_enabled_map[ $emerge_key ] ) ); ?> />
									<?php echo esc_html( $emerge_def['description'] ); ?>
								</label>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endforeach; ?>

		<?php submit_button( __( 'Save changes', 'emerge-mail' ), 'primary', 'emerge_mail_save_email_controls' ); ?>
	</form>

	<p class="description">
		<?php
		/* translators: %s: link to suppression log */
		$emerge_retention_text = __( 'Suppressed notifications are kept in the <a href="%s">Activity Log</a> for 10 days.', 'emerge-mail' );
		printf(
			wp_kses(
				$emerge_retention_text,
				array( 'a' => array( 'href' => array() ) )
			),
			esc_url( admin_url( 'admin.php?page=emerge-mail-log' ) )
		);
		?>
	</p>
</div>
