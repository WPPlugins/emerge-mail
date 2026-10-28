<?php
/**
 * Read-only list of the connected Emerge account's senders — the same table
 * as the site's own connections, without the editable columns. Senders are
 * added, enabled and reconnected in Emerge.
 *
 * @var array<string, mixed> $platform_account
 * @var array<string, array<string, bool>> $emerge_allowed_svg
 * @var string $emerge_send_icon
 */

defined( 'ABSPATH' ) || exit;

$emerge_platform_senders = (array) ( $platform_account['senders'] ?? array() );
$emerge_platform_links   = (array) ( $platform_account['links'] ?? array() );
// The primary sender only means something once there's a choice.
$emerge_show_primary = count( $emerge_platform_senders ) > 1;
?>
<h2><?php esc_html_e( 'Senders', 'emerge-mail' ); ?></h2>
<p class="description">
	<?php esc_html_e( 'Your site’s email goes out through these Emerge senders. Add, enable, reconnect or choose the primary one in Emerge.', 'emerge-mail' ); ?>
	<?php if ( ! empty( $emerge_platform_links['senders'] ) ) : ?>
		<a href="<?php echo esc_url( (string) $emerge_platform_links['senders'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Manage senders in Emerge', 'emerge-mail' ); ?></a>
	<?php endif; ?>
</p>
<table class="widefat striped emerge-senders-readonly">
	<thead>
		<tr>
			<th><?php esc_html_e( 'Enabled', 'emerge-mail' ); ?></th>
			<?php if ( $emerge_show_primary ) : ?>
				<th><?php esc_html_e( 'Primary', 'emerge-mail' ); ?></th>
			<?php endif; ?>
			<th><?php esc_html_e( 'Provider', 'emerge-mail' ); ?></th>
			<th><?php esc_html_e( 'Email', 'emerge-mail' ); ?></th>
			<th><?php esc_html_e( 'Status', 'emerge-mail' ); ?></th>
			<th><?php esc_html_e( 'From email', 'emerge-mail' ); ?></th>
			<th><?php esc_html_e( 'Last error', 'emerge-mail' ); ?></th>
			<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'emerge-mail' ); ?></span></th>
		</tr>
	</thead>
	<tbody>
		<?php if ( empty( $emerge_platform_senders ) ) : ?>
			<tr>
				<td colspan="8">
					<?php esc_html_e( 'No senders yet. Until you add one in Emerge, email uses WordPress’s default delivery.', 'emerge-mail' ); ?>
				</td>
			</tr>
		<?php endif; ?>
		<?php foreach ( $emerge_platform_senders as $emerge_sender ) : ?>
			<?php
			$emerge_sender_type   = (string) ( $emerge_sender['type'] ?? '' );
			$emerge_sender_name   = (string) ( $emerge_sender['name'] ?? '' );
			$emerge_sender_from   = (string) ( $emerge_sender['email'] ?? '' );
			$emerge_sender_box    = (string) ( $emerge_sender['mailbox'] ?? $emerge_sender_from );
			$emerge_sender_on     = ! empty( $emerge_sender['enabled'] );
			$emerge_sender_status = (string) ( $emerge_sender['status'] ?? '' );
			$emerge_sender_logo   = \Emerge_Mail\Providers\Provider_Factory::logo_svg( $emerge_sender_type );
			$emerge_badge_style   = match ( \Emerge_Mail\Providers\Provider_Factory::auth_type( $emerge_sender_type ) ) {
				'oauth'   => 'background:#dbeafe;color:#1e40af;',
				'api_key' => 'background:#fef3c7;color:#92400e;',
				'smtp'    => 'background:#e5e7eb;color:#374151;',
				default   => 'background:#f3f4f6;color:#6b7280;',
			};
			$emerge_last_err    = (string) ( $emerge_sender['lastError'] ?? '' );
			$emerge_last_err_at = ! empty( $emerge_sender['lastErrorAt'] ) ? (int) strtotime( (string) $emerge_sender['lastErrorAt'] ) : 0;
			?>
			<tr>
				<td>
					<input type="checkbox" disabled <?php checked( $emerge_sender_on ); ?> />
					<span class="screen-reader-text"><?php echo $emerge_sender_on ? esc_html__( 'Enabled', 'emerge-mail' ) : esc_html__( 'Disabled', 'emerge-mail' ); ?></span>
				</td>
				<?php if ( $emerge_show_primary ) : ?>
					<td>
						<input type="radio" disabled <?php checked( ! empty( $emerge_sender['primary'] ) ); ?> />
						<span class="screen-reader-text"><?php echo ! empty( $emerge_sender['primary'] ) ? esc_html__( 'Primary sender', 'emerge-mail' ) : ''; ?></span>
					</td>
				<?php endif; ?>
				<td>
					<span style="display:inline-flex;align-items:center;gap:8px;">
						<?php if ( '' !== $emerge_sender_logo ) : ?>
							<?php echo wp_kses( $emerge_sender_logo, $emerge_allowed_svg ); ?>
						<?php endif; ?>
						<span style="display:inline-flex;flex-direction:column;line-height:1.2;">
							<span><?php echo esc_html( \Emerge_Mail\Providers\Provider_Factory::display_name( $emerge_sender_type ) ); ?></span>
							<span style="font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;border-radius:3px;padding:1px 6px;margin-top:2px;align-self:flex-start;<?php echo esc_attr( $emerge_badge_style ); ?>">
								<?php echo esc_html( \Emerge_Mail\Providers\Provider_Factory::auth_type_label( $emerge_sender_type ) ); ?>
							</span>
						</span>
					</span>
				</td>
				<td>
					<?php if ( '' !== $emerge_sender_name && $emerge_sender_name !== $emerge_sender_box ) : ?>
						<strong><?php echo esc_html( $emerge_sender_name ); ?></strong>
						<br />
						<small style="color:#646970;"><?php echo esc_html( $emerge_sender_box ); ?></small>
					<?php else : ?>
						<?php echo esc_html( $emerge_sender_box ); ?>
					<?php endif; ?>
				</td>
				<td>
					<?php
					if ( ! $emerge_sender_on ) {
						echo '<span style="color:#646970;font-weight:600;">' . esc_html__( 'Disabled', 'emerge-mail' ) . '</span>';
					} elseif ( 'reauth_required' === $emerge_sender_status ) {
						printf(
							'<span style="color:#b32d2e;font-weight:600;" title="%s">%s</span>',
							esc_attr__( 'Reconnect this sender in Emerge to put it back in rotation.', 'emerge-mail' ),
							esc_html__( 'Expired', 'emerge-mail' )
						);
					} elseif ( 'error' === $emerge_sender_status ) {
						echo '<span style="color:#996600;font-weight:600;">' . esc_html__( 'Error', 'emerge-mail' ) . '</span>';
					} else {
						echo '<span style="color:#1a7f37;font-weight:600;">' . esc_html__( 'Active', 'emerge-mail' ) . '</span>';
					}
					?>
				</td>
				<td><?php echo esc_html( $emerge_sender_from ); ?></td>
				<td style="max-width: 240px;">
					<?php if ( '' !== $emerge_last_err && $emerge_last_err_at > 0 ) : ?>
						<span title="<?php echo esc_attr( $emerge_last_err ); ?>" style="color: #b32d2e;">
							<?php echo esc_html( mb_strimwidth( $emerge_last_err, 0, 80, '…' ) ); ?>
							<br />
							<small style="color: #646970;">
								<?php
								printf(
									/* translators: %s: human-readable time difference (e.g. "5 minutes") */
									esc_html__( '%s ago', 'emerge-mail' ),
									esc_html( human_time_diff( $emerge_last_err_at, time() ) )
								);
								?>
							</small>
						</span>
					<?php else : ?>
						<span style="color:#646970;">—</span>
					<?php endif; ?>
				</td>
				<td>
					<?php $emerge_test_id = \Emerge_Mail\Platform::CONNECTION_ID . ':' . (string) ( $emerge_sender['id'] ?? '' ); ?>
					<a class="button button-small emerge-icon-button"
						href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'emerge_mail_test_send', $emerge_test_id, menu_page_url( \Emerge_Mail\Admin::PAGE_SLUG, false ) ), 'emerge_mail_test_send_' . $emerge_test_id ) ); ?>"
						title="<?php esc_attr_e( 'Send a test email through this sender', 'emerge-mail' ); ?>"
						aria-label="<?php esc_attr_e( 'Send test', 'emerge-mail' ); ?>">
						<?php echo wp_kses( $emerge_send_icon, $emerge_allowed_svg ); ?>
					</a>
				</td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>
