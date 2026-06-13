<?php
/**
 * @var bool   $throttle_bulk
 * @var bool   $ignore_from
 * @var bool   $reply_to_admin
 * @var string $from_name
 * @var string $site_name
 * @var array<int, array<string, mixed>> $connections
 * @var string $gmail_url
 * @var string $ms_url
 */

defined( 'ABSPATH' ) || exit;

$emerge_has_connections = ! empty( $connections );
$emerge_multi           = count( $connections ) > 1;

$emerge_primary_id = '';
if ( $emerge_has_connections ) {
	$emerge_min_priority = PHP_INT_MAX;
	foreach ( $connections as $emerge_conn ) {
		$emerge_p = (int) ( $emerge_conn['priority'] ?? 0 );
		if ( $emerge_p < $emerge_min_priority ) {
			$emerge_min_priority = $emerge_p;
			$emerge_primary_id   = (string) ( $emerge_conn['id'] ?? '' );
		}
	}
}

$emerge_google_logo = '<svg width="18" height="18" viewBox="0 0 18 18" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">'
	. '<path fill="#4285F4" d="M17.64 9.2c0-.63-.06-1.25-.16-1.84H9v3.49h4.84c-.21 1.13-.84 2.08-1.79 2.72v2.27h2.9c1.7-1.56 2.69-3.86 2.69-6.64z"/>'
	. '<path fill="#34A853" d="M9 18c2.43 0 4.47-.8 5.96-2.18l-2.9-2.27c-.81.54-1.83.86-3.06.86-2.36 0-4.36-1.59-5.07-3.72H.96v2.34A9 9 0 0 0 9 18z"/>'
	. '<path fill="#FBBC05" d="M3.93 10.7A5.4 5.4 0 0 1 3.63 9c0-.58.1-1.16.27-1.7V4.96H.96A9 9 0 0 0 0 9c0 1.45.35 2.83.96 4.04l2.97-2.34z"/>'
	. '<path fill="#EA4335" d="M9 3.58c1.32 0 2.5.46 3.44 1.35l2.58-2.58A8.99 8.99 0 0 0 9 0 9 9 0 0 0 .96 4.96l2.97 2.34A5.39 5.39 0 0 1 9 3.58z"/>'
	. '</svg>';

$emerge_ms_logo = '<svg width="18" height="18" viewBox="0 0 23 23" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">'
	. '<rect x="1" y="1" width="10" height="10" fill="#F25022"/>'
	. '<rect x="12" y="1" width="10" height="10" fill="#7FBA00"/>'
	. '<rect x="1" y="12" width="10" height="10" fill="#00A4EF"/>'
	. '<rect x="12" y="12" width="10" height="10" fill="#FFB900"/>'
	. '</svg>';

$emerge_send_icon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
	. '<line x1="22" y1="2" x2="11" y2="13"/>'
	. '<polygon points="22 2 15 22 11 13 2 9 22 2"/>'
	. '</svg>';

$emerge_trash_icon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
	. '<polyline points="3 6 5 6 21 6"/>'
	. '<path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>'
	. '<line x1="10" y1="11" x2="10" y2="17"/>'
	. '<line x1="14" y1="11" x2="14" y2="17"/>'
	. '</svg>';

$emerge_reconnect_icon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
	. '<polyline points="23 4 23 10 17 10"/>'
	. '<polyline points="1 20 1 14 7 14"/>'
	. '<path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>'
	. '</svg>';

$emerge_allowed_svg = array(
	'svg'      => array( 'width' => true, 'height' => true, 'viewbox' => true, 'xmlns' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true, 'focusable' => true ),
	'path'     => array( 'fill' => true, 'd' => true ),
	'rect'     => array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'fill' => true ),
	'line'     => array( 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true ),
	'polygon'  => array( 'points' => true ),
	'polyline' => array( 'points' => true ),
	'circle'   => array( 'cx' => true, 'cy' => true, 'r' => true, 'fill' => true ),
);
?>
<div class="wrap">
	<h1>
		<?php esc_html_e( 'Emerge Mail', 'emerge-mail' ); ?>
		<a href="<?php echo esc_url( 'https://emerge.redigit.net/' ); ?>" target="_blank" rel="noopener noreferrer"
			class="page-title-action" style="margin-left: 12px;">
			<?php esc_html_e( 'Help &amp; docs', 'emerge-mail' ); ?>
		</a>
	</h1>

	<h2><?php esc_html_e( 'Connect email accounts', 'emerge-mail' ); ?></h2>
	<p>
		<a class="button emerge-provider-button" href="<?php echo esc_url( $gmail_url ); ?>">
			<?php echo wp_kses( $emerge_google_logo, $emerge_allowed_svg ); ?>
			<span><?php esc_html_e( 'Connect Gmail', 'emerge-mail' ); ?></span>
		</a>
		<a class="button emerge-provider-button" href="<?php echo esc_url( $ms_url ); ?>">
			<?php echo wp_kses( $emerge_ms_logo, $emerge_allowed_svg ); ?>
			<span><?php esc_html_e( 'Connect Microsoft', 'emerge-mail' ); ?></span>
		</a>
	</p>

	<form method="post">
		<?php wp_nonce_field( 'emerge_mail_settings' ); ?>

		<?php if ( $emerge_has_connections ) : ?>
			<h2><?php esc_html_e( 'Connections', 'emerge-mail' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Active', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'Provider', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'Email', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'Status', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'From email', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'Last error', 'emerge-mail' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $connections as $emerge_conn ) : ?>
						<?php
						$emerge_conn_id    = (string) ( $emerge_conn['id'] ?? '' );
						$emerge_is_primary = $emerge_conn_id === $emerge_primary_id;
						?>
						<tr>
							<td>
								<?php if ( $emerge_multi ) : ?>
									<label>
										<input type="radio" name="emerge_primary_id"
											value="<?php echo esc_attr( $emerge_conn_id ); ?>"
											<?php checked( $emerge_is_primary ); ?> />
										<?php if ( $emerge_is_primary ) : ?>
											<span class="screen-reader-text"><?php esc_html_e( 'Active', 'emerge-mail' ); ?></span>
										<?php endif; ?>
									</label>
								<?php else : ?>
									<span aria-label="<?php esc_attr_e( 'Active', 'emerge-mail' ); ?>">&#9679;</span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( (string) ( $emerge_conn['provider'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $emerge_conn['email'] ?? '' ) ); ?></td>
							<td>
								<?php
								$emerge_eff = \Emerge_Mail\Connection_Store::effective_status( $emerge_conn );
								if ( 'active' === $emerge_eff ) {
									echo '<span style="color:#1a7f37;font-weight:600;">' . esc_html__( 'Active', 'emerge-mail' ) . '</span>';
								} elseif ( 'cooldown' === $emerge_eff ) {
									$emerge_cd_total     = (int) apply_filters( 'emerge_mail_connection_cooldown_seconds', \Emerge_Mail\Orchestrator::COOLDOWN_AFTER_ERROR );
									$emerge_cd_remaining = max( 0, $emerge_cd_total - ( time() - (int) ( $emerge_conn['last_error_at'] ?? 0 ) ) );
									$emerge_cd_minutes   = max( 1, (int) ceil( $emerge_cd_remaining / 60 ) );
									printf(
										'<span style="color:#996600;font-weight:600;" title="%s">%s</span>',
										esc_attr__( 'Skipped by the orchestrator until the cooldown expires.', 'emerge-mail' ),
										esc_html(
											sprintf(
												/* translators: %d: minutes remaining in cooldown */
												_n( 'Cooldown (%dm)', 'Cooldown (%dm)', $emerge_cd_minutes, 'emerge-mail' ),
												$emerge_cd_minutes
											)
										)
									);
								} elseif ( 'expired' === $emerge_eff ) {
									printf(
										'<span style="color:#b32d2e;font-weight:600;" title="%s">%s</span>',
										esc_attr__( 'Token refresh failed. Reconnect to put this mailbox back in the failover pool.', 'emerge-mail' ),
										esc_html__( 'Expired', 'emerge-mail' )
									);
								} else {
									echo esc_html( $emerge_eff );
								}
								?>
							</td>
							<td>
								<input type="email"
									name="emerge_from_email[<?php echo esc_attr( $emerge_conn_id ); ?>]"
									value="<?php echo esc_attr( (string) ( $emerge_conn['from_email'] ?? '' ) ); ?>"
									placeholder="<?php echo esc_attr( (string) ( $emerge_conn['email'] ?? '' ) ); ?>"
									style="width: 220px;" />
							</td>
							<td style="max-width: 240px;">
								<?php
								$emerge_last_err    = (string) ( $emerge_conn['last_error'] ?? '' );
								$emerge_last_err_at = (int) ( $emerge_conn['last_error_at'] ?? 0 );
								if ( '' !== $emerge_last_err && $emerge_last_err_at > 0 ) :
									$emerge_short = mb_strimwidth( $emerge_last_err, 0, 80, '…' );
									$emerge_when  = human_time_diff( $emerge_last_err_at, time() );
									?>
									<span title="<?php echo esc_attr( $emerge_last_err ); ?>" style="color: #b32d2e;">
										<?php echo esc_html( $emerge_short ); ?>
										<br />
										<small style="color: #646970;">
											<?php
											printf(
												/* translators: %s: human-readable time difference (e.g. "5 minutes") */
												esc_html__( '%s ago', 'emerge-mail' ),
												esc_html( $emerge_when )
											);
											?>
										</small>
									</span>
								<?php else : ?>
									<span style="color: #646970;">—</span>
								<?php endif; ?>
							</td>
							<td style="white-space: nowrap;">
								<?php if ( 'expired' === ( $emerge_conn['status'] ?? '' ) ) : ?>
									<?php
									$emerge_reconnect_url = ( 'gmail' === ( $emerge_conn['provider'] ?? '' ) ) ? $gmail_url : $ms_url;
									?>
									<a class="button button-small emerge-icon-button"
										href="<?php echo esc_url( $emerge_reconnect_url ); ?>"
										title="<?php esc_attr_e( 'Reconnect (sign in to the same mailbox to refresh tokens)', 'emerge-mail' ); ?>"
										aria-label="<?php esc_attr_e( 'Reconnect', 'emerge-mail' ); ?>">
										<?php echo wp_kses( $emerge_reconnect_icon, $emerge_allowed_svg ); ?>
									</a>
								<?php endif; ?>
								<a class="button button-small emerge-icon-button"
									href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'emerge_mail_test_send', $emerge_conn_id, menu_page_url( 'emerge-mail', false ) ), 'emerge_mail_test_send_' . $emerge_conn_id ) ); ?>"
									title="<?php esc_attr_e( 'Send test', 'emerge-mail' ); ?>"
									aria-label="<?php esc_attr_e( 'Send test', 'emerge-mail' ); ?>">
									<?php echo wp_kses( $emerge_send_icon, $emerge_allowed_svg ); ?>
								</a>
								<?php
								/* translators: %s: email */
								$emerge_disconnect_msg = sprintf( __( 'Disconnect %s? Stored tokens will be deleted.', 'emerge-mail' ), (string) ( $emerge_conn['email'] ?? '' ) );
								?>
								<a class="button button-small emerge-icon-button"
									href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'emerge_mail_disconnect', $emerge_conn_id, menu_page_url( 'emerge-mail', false ) ), 'emerge_mail_disconnect_' . $emerge_conn_id ) ); ?>"
									title="<?php esc_attr_e( 'Disconnect', 'emerge-mail' ); ?>"
									aria-label="<?php esc_attr_e( 'Disconnect', 'emerge-mail' ); ?>"
									data-emerge-confirm="<?php echo esc_attr( $emerge_disconnect_msg ); ?>">
									<?php echo wp_kses( $emerge_trash_icon, $emerge_allowed_svg ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description">
				<?php
				esc_html_e(
					'From email is optional. If set, it must be a verified send-as alias of the connected mailbox (Gmail: Settings → Accounts → Send mail as; Microsoft: Mail → Sync email → Manage or admin-configured aliases). Sends from an unauthorized address will be rejected by the provider and fall back to WordPress\'s default mail delivery.',
					'emerge-mail'
				);
				?>
			</p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Sender settings', 'emerge-mail' ); ?></h2>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row">
						<label for="emerge_from_name"><?php esc_html_e( 'From name', 'emerge-mail' ); ?></label>
					</th>
					<td>
						<input type="text"
							id="emerge_from_name"
							name="emerge_from_name"
							value="<?php echo esc_attr( $from_name ); ?>"
							placeholder="<?php echo esc_attr( $site_name ); ?>"
							class="regular-text" />
						<p class="description">
							<?php esc_html_e( 'Display name on outbound emails. Leave blank to use your site title.', 'emerge-mail' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Reply-To', 'emerge-mail' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'Reply-To', 'emerge-mail' ); ?></span></legend>
							<label for="emerge_reply_to_admin">
								<input type="checkbox" id="emerge_reply_to_admin" name="emerge_reply_to_admin" value="1"
									<?php checked( $reply_to_admin ); ?> />
								<?php esc_html_e( "Set Reply-To to your WordPress admin email when it differs from the sending mailbox, so replies aren't lost in an unattended inbox.", 'emerge-mail' ); ?>
							</label>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Bulk sending', 'emerge-mail' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'Bulk sending', 'emerge-mail' ); ?></span></legend>
							<label for="emerge_throttle_bulk">
								<input type="checkbox" id="emerge_throttle_bulk" name="emerge_throttle_bulk" value="1"
									<?php checked( $throttle_bulk ); ?> />
								<?php esc_html_e( 'Throttle connections when a burst of emails is detected by rotating through your connected mailboxes instead of using the Active one repeatedly.', 'emerge-mail' ); ?>
							</label>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'From header', 'emerge-mail' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'From header', 'emerge-mail' ); ?></span></legend>
							<label for="emerge_ignore_from">
								<input type="checkbox" id="emerge_ignore_from" name="emerge_ignore_from" value="1"
									<?php checked( $ignore_from ); ?> />
								<?php esc_html_e( "Ignore From email set by other plugins. Gmail and Microsoft reject any From address that isn't a verified alias of the connected mailbox, so any caller-supplied From is dropped and the connection's mailbox (or the From email override) is used instead.", 'emerge-mail' ); ?>
							</label>
						</fieldset>
					</td>
				</tr>
			</tbody>
		</table>
		<?php submit_button( __( 'Save settings', 'emerge-mail' ), 'primary', 'emerge_mail_save_settings' ); ?>
	</form>
</div>
