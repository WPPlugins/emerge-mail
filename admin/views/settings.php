<?php
/**
 * @var bool   $throttle_bulk
 * @var string $throttle_mode
 * @var bool   $ignore_from
 * @var bool   $reply_to_admin
 * @var string $from_name
 * @var string $site_name
 * @var array<int, array<string, mixed>> $connections
 * @var string $gmail_url
 * @var string $gmail_popup_url
 * @var string $ms_url
 * @var string $ms_popup_url
 * @var bool   $platform_linked
 * @var array<string, mixed>|null $platform_account
 * @var string $platform_app_url
 * @var string $platform_connect_url
 * @var string $platform_connect_popup_url
 * @var array<int, string> $enabled_keys
 * @var bool   $emerge_suppress_bounced
 * @var bool   $emerge_show_bounces  Connected to Emerge, or sending through a direct connection.
 */

defined( 'ABSPATH' ) || exit;

$emerge_has_connections = ! empty( $connections );

// Number of connections the user has enabled (missing flag = enabled). The
// Throttle toggle only has meaning with two or more in the pool, so it's hidden
// below that threshold.
$emerge_enabled_count = 0;
foreach ( $connections as $emerge_conn ) {
	if ( false !== ( $emerge_conn['enabled'] ?? true ) ) {
		++$emerge_enabled_count;
	}
}

// Action icons (Send / Trash / Reconnect) used on each connection row.
// Provider logos live in Provider_Factory::logo_svg() so they're shared
// between the connect buttons and the direct-connections table.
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

// Single allowed-tags spec covering both provider logos and action icons —
// pulled from the factory so adding/changing logos doesn't require editing
// the kses spec in two places.
$emerge_allowed_svg = \Emerge_Mail\Providers\Provider_Factory::allowed_logo_tags();


$emerge_definitions = Emerge_Mail\Suppression_Manager::definitions();
$emerge_enabled_map = array_flip( $enabled_keys );
$emerge_log_url     = admin_url( 'admin.php?page=' . Emerge_Mail\Admin::PAGE_SLUG_LOG );
$emerge_log_link    = '<a href="' . esc_url( $emerge_log_url ) . '">' . esc_html__( 'Activity Log', 'emerge-mail' ) . '</a>';
$emerge_link_kses   = array( 'a' => array( 'href' => array() ) );
$emerge_senders_url = is_array( $platform_account ) ? (string) ( ( (array) ( $platform_account['links'] ?? array() ) )['senders'] ?? '' ) : '';

?>
<div class="wrap">
	<h1>
		<?php esc_html_e( 'Settings', 'emerge-mail' ); ?>
		<a href="<?php echo esc_url( 'https://emerge-email.com/wp-mail/' ); ?>" target="_blank" rel="noopener noreferrer"
			class="page-title-action" style="margin-left: 12px;">
			<?php esc_html_e( 'Help &amp; docs', 'emerge-mail' ); ?>
		</a>
	</h1>

	<?php // Emerge account first: connect, or the connected workspace, plan and usage. ?>
	<?php include __DIR__ . '/emerge-card.php'; ?>

	<?php
	// Direct connections (Gmail, SMTP, SES… set up on the site itself) are
	// no longer supported and can't be added. A site that has some keeps
	// sending through them — as the fallback once Emerge is connected, or
	// on their own until it is — until they're removed in a later update.
	?>
	<?php // Only for sites still sending through them: once connected, Emerge sends and they're just a silent fallback. ?>
	<?php if ( $emerge_has_connections && ! $platform_linked ) : ?>
		<div class="notice notice-warning inline emerge-retire-note">
			<p>
				<strong><?php esc_html_e( 'Direct email connections are no longer supported', 'emerge-mail' ); ?></strong><br />
				<?php esc_html_e( 'Your site’s email still sends through the connections below, but they’ll stop working in a future update and new ones can’t be added. Connect Emerge above and add the same accounts as senders there — free for up to 300 emails a day.', 'emerge-mail' ); ?>
			</p>
		</div>
	<?php endif; ?>

	<?php // One form, one Save button for every section below. ?>
	<form method="post">
		<?php wp_nonce_field( 'emerge_mail_settings' ); ?>

		<?php if ( $emerge_has_connections && ! $platform_linked ) : ?>
			<input type="hidden" name="emerge_mail_connections_form" value="1" />
			<h2><?php esc_html_e( 'Your direct connections', 'emerge-mail' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Tick Enabled to include a connection when sending. Unchecked connections are kept but skipped — a quick way to take one out of rotation without disconnecting it. With failover, enabled connections are tried in order; with Throttle on, sends rotate across all enabled connections.', 'emerge-mail' ); ?>
			</p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Enabled', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'Provider', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'Email', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'Status', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'Label', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'From email', 'emerge-mail' ); ?></th>
						<th><?php esc_html_e( 'Last error', 'emerge-mail' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $connections as $emerge_conn ) : ?>
						<?php
						$emerge_conn_id    = (string) ( $emerge_conn['id'] ?? '' );
						$emerge_is_enabled = false !== ( $emerge_conn['enabled'] ?? true );
						?>
						<tr>
							<td>
								<label>
									<input type="checkbox" name="emerge_enabled[]"
										value="<?php echo esc_attr( $emerge_conn_id ); ?>"
										<?php checked( $emerge_is_enabled ); ?> />
									<span class="screen-reader-text"><?php esc_html_e( 'Enabled — include this connection when sending', 'emerge-mail' ); ?></span>
								</label>
							</td>
							<td>
								<?php
								$emerge_provider_id_for_row = (string) ( $emerge_conn['provider'] ?? '' );
								$emerge_row_logo            = \Emerge_Mail\Providers\Provider_Factory::logo_svg( $emerge_provider_id_for_row );
								$emerge_row_provider_name   = \Emerge_Mail\Providers\Provider_Factory::display_name( $emerge_provider_id_for_row );
								$emerge_row_auth_type       = \Emerge_Mail\Providers\Provider_Factory::auth_type( $emerge_provider_id_for_row );
								$emerge_row_auth_label      = \Emerge_Mail\Providers\Provider_Factory::auth_type_label( $emerge_provider_id_for_row );
								// Pill colors per auth type. Inline styles so we don't
								// have to extend admin.css for two new classes.
								$emerge_badge_style = match ( $emerge_row_auth_type ) {
									'oauth'   => 'background:#dbeafe;color:#1e40af;',
									'api_key' => 'background:#fef3c7;color:#92400e;',
									'smtp'    => 'background:#e5e7eb;color:#374151;',
									default   => 'background:#f3f4f6;color:#6b7280;',
								};
								?>
								<span style="display:inline-flex;align-items:center;gap:8px;">
									<?php if ( '' !== $emerge_row_logo ) : ?>
										<?php echo wp_kses( $emerge_row_logo, $emerge_allowed_svg ); ?>
									<?php endif; ?>
									<span style="display:inline-flex;flex-direction:column;line-height:1.2;">
										<span><?php echo esc_html( $emerge_row_provider_name ); ?></span>
										<span style="font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;border-radius:3px;padding:1px 6px;margin-top:2px;align-self:flex-start;<?php echo esc_attr( $emerge_badge_style ); ?>">
											<?php echo esc_html( $emerge_row_auth_label ); ?>
										</span>
									</span>
								</span>
							</td>
							<td>
								<?php
								$emerge_row_label = (string) ( $emerge_conn['label'] ?? '' );
								$emerge_row_email = (string) ( $emerge_conn['email'] ?? '' );
								if ( '' !== $emerge_row_label ) :
									?>
									<strong><?php echo esc_html( $emerge_row_label ); ?></strong>
									<br />
									<small style="color:#646970;"><?php echo esc_html( $emerge_row_email ); ?></small>
								<?php else : ?>
									<?php echo esc_html( $emerge_row_email ); ?>
								<?php endif; ?>
							</td>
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
								<input type="text"
									name="emerge_label[<?php echo esc_attr( $emerge_conn_id ); ?>]"
									value="<?php echo esc_attr( (string) ( $emerge_conn['label'] ?? '' ) ); ?>"
									placeholder="<?php esc_attr_e( 'Optional', 'emerge-mail' ); ?>"
									maxlength="80"
									style="width: 180px;" />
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
								<?php
								if ( 'expired' === ( $emerge_conn['status'] ?? '' ) ) :
									$emerge_provider_id = (string) ( $emerge_conn['provider'] ?? '' );
									if ( 'gmail' === $emerge_provider_id ) {
										$emerge_reconnect_href  = $gmail_url;
										$emerge_reconnect_popup = $gmail_popup_url;
									} elseif ( 'microsoft' === $emerge_provider_id ) {
										$emerge_reconnect_href  = $ms_url;
										$emerge_reconnect_popup = $ms_popup_url;
									} else {
										// API-key providers have no OAuth flow to redirect
										// to. The reconnect affordance re-validates the
										// stored key and lifts the row back to active if it
										// passes — useful when the failure was external (e.g.
										// a provider IP allowlist) and the key itself is
										// unchanged.
										$emerge_reconnect_href  = '';
										$emerge_reconnect_popup = '';
									}
									if ( '' !== $emerge_reconnect_href ) :
										?>
										<a class="button button-small emerge-icon-button"
											href="<?php echo esc_url( $emerge_reconnect_href ); ?>"
											data-emerge-oauth-popup="<?php echo esc_url( $emerge_reconnect_popup ); ?>"
											title="<?php esc_attr_e( 'Reconnect (sign in to the same mailbox to refresh tokens)', 'emerge-mail' ); ?>"
											aria-label="<?php esc_attr_e( 'Reconnect', 'emerge-mail' ); ?>">
											<?php echo wp_kses( $emerge_reconnect_icon, $emerge_allowed_svg ); ?>
										</a>
									<?php else : ?>
										<a class="button button-small emerge-icon-button"
											href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'emerge_mail_recheck', $emerge_conn_id, menu_page_url( 'emerge-mail', false ) ), 'emerge_mail_recheck_' . $emerge_conn_id ) ); ?>"
											title="<?php esc_attr_e( 'Re-check the saved key and reactivate if it is valid', 'emerge-mail' ); ?>"
											aria-label="<?php esc_attr_e( 'Re-check key', 'emerge-mail' ); ?>">
											<?php echo wp_kses( $emerge_reconnect_icon, $emerge_allowed_svg ); ?>
										</a>
									<?php
									endif;
								endif;
								?>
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
					'From email is optional. If set, it must be a sender that the provider has authorized for this account — a verified send-as alias for Gmail/Microsoft, a verified sender or domain for SendGrid / Mailgun / Amazon SES / Brevo, or whatever the SMTP server allows. Sends from an unauthorized address will be rejected by the provider.',
					'emerge-mail'
				);
				?>
			</p>
		<?php endif; ?>

		<?php if ( $platform_linked || $emerge_has_connections ) : ?>
		<input type="hidden" name="emerge_mail_sender_settings_fields" value="1" />
		<h2 id="sender-settings"><?php esc_html_e( 'Sender settings', 'emerge-mail' ); ?></h2>
		<?php if ( $platform_linked ) : ?>
			<p class="description">
				<?php esc_html_e( 'Your site’s email goes out through your Emerge senders. Add, enable or reconnect them, and choose how sends rotate between them, in Emerge.', 'emerge-mail' ); ?>
			</p>
		<?php endif; ?>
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
				<?php if ( $platform_linked ) : ?>
					<?php /* Rotation across senders is set in Emerge (Senders → Sender settings); the saved local preference is left untouched for when Emerge is disconnected. */ ?>
				<?php elseif ( $emerge_enabled_count >= 2 ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Throttle', 'emerge-mail' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'Throttle', 'emerge-mail' ); ?></span></legend>
							<label for="emerge_throttle_bulk">
								<input type="checkbox" id="emerge_throttle_bulk" name="emerge_throttle_bulk" value="1"
									data-emerge-reveal="emerge-throttle-mode"
									<?php checked( $throttle_bulk ); ?> />
								<?php esc_html_e( 'Throttle connections by rotating through all enabled connections instead of always sending through the first one.', 'emerge-mail' ); ?>
							</label>
						</fieldset>
						<fieldset id="emerge-throttle-mode" class="emerge-throttle-mode"<?php echo $throttle_bulk ? '' : ' hidden'; ?>>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'When to throttle', 'emerge-mail' ); ?></span></legend>
							<label for="emerge_throttle_mode_always">
								<input type="radio" id="emerge_throttle_mode_always" name="emerge_throttle_mode" value="<?php echo esc_attr( \Emerge_Mail\Settings::THROTTLE_MODE_ALWAYS ); ?>"
									<?php checked( $throttle_mode, \Emerge_Mail\Settings::THROTTLE_MODE_ALWAYS ); ?> />
								<?php esc_html_e( 'Always', 'emerge-mail' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Every email rotates to the next enabled connection.', 'emerge-mail' ); ?></p>
							<label for="emerge_throttle_mode_bulk">
								<input type="radio" id="emerge_throttle_mode_bulk" name="emerge_throttle_mode" value="<?php echo esc_attr( \Emerge_Mail\Settings::THROTTLE_MODE_BULK ); ?>"
									<?php checked( $throttle_mode, \Emerge_Mail\Settings::THROTTLE_MODE_BULK ); ?> />
								<?php esc_html_e( 'Only when bulk sending', 'emerge-mail' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Rotate only when emails go out in quick succession (less than 10 seconds apart), such as a loop, batch, or queue. Occasional emails keep using the first connection.', 'emerge-mail' ); ?></p>
						</fieldset>
					</td>
				</tr>
				<?php elseif ( $throttle_bulk ) : ?>
					<?php /* Toggle hidden — fewer than two enabled connections, where throttle has no effect. Preserve the saved preference so it returns intact once a second connection is enabled. */ ?>
				<tr style="display:none;">
					<td colspan="2">
						<input type="hidden" name="emerge_throttle_bulk" value="1" />
						<input type="hidden" name="emerge_throttle_mode" value="<?php echo esc_attr( $throttle_mode ); ?>" />
					</td>
				</tr>
				<?php endif; ?>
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
		<?php if ( $platform_linked ) : ?>
			<p>
				<?php if ( '' !== $emerge_senders_url ) : ?>
					<a class="button" href="<?php echo esc_url( $emerge_senders_url ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Manage senders in Emerge', 'emerge-mail' ); ?>
						<span aria-hidden="true">↗</span>
					</a>
				<?php endif; ?>
				<a class="button emerge-test-link" href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'emerge_mail_test_send', \Emerge_Mail\Platform::CONNECTION_ID, menu_page_url( \Emerge_Mail\Admin::PAGE_SLUG, false ) ), 'emerge_mail_test_send_' . \Emerge_Mail\Platform::CONNECTION_ID ) ); ?>">
					<?php esc_html_e( 'Send a test email', 'emerge-mail' ); ?>
				</a>
			</p>
		<?php endif; ?>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Newsletters & campaigns', 'emerge-mail' ); ?></h2>
		<?php $emerge_campaigns_on = Emerge_Mail\Campaigns_Module::is_enabled(); ?>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Newsletters & campaigns', 'emerge-mail' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'Newsletters & campaigns', 'emerge-mail' ); ?></span></legend>
							<?php if ( $platform_linked || $emerge_campaigns_on ) : ?>
								<?php // Read on save only while the box can change: newsletters send through Emerge, so turning them on needs a connection (turning off doesn't). ?>
								<input type="hidden" name="emerge_mail_campaigns_field" value="1" />
							<?php endif; ?>
							<label for="emerge_mail_campaigns_enabled">
								<input type="checkbox" id="emerge_mail_campaigns_enabled" name="emerge_mail_campaigns_enabled" value="1"
									<?php checked( $emerge_campaigns_on ); ?>
									<?php disabled( ! $platform_linked && ! $emerge_campaigns_on ); ?>
									<?php if ( $emerge_campaigns_on ) : ?>
									onchange="if ( ! this.checked && ! window.confirm( '<?php echo esc_js( __( 'Turn off newsletters & campaigns? Once you save, their screens are hidden and scheduled sends and the contact sync stop; your contacts and campaigns are kept for when you turn them back on.', 'emerge-mail' ) ); ?>' ) ) { this.checked = true; }"
									<?php endif; ?> />
								<?php esc_html_e( 'Enable newsletters & campaigns', 'emerge-mail' ); ?>
							</label>
							<p class="description">
								<?php
								if ( $emerge_campaigns_on ) {
									esc_html_e( 'Contacts, Templates, Automation and Campaigns are in the Emerge Mail menu; their settings are below.', 'emerge-mail' );
								} elseif ( ! $platform_linked ) {
									esc_html_e( 'Collect contacts from your site, build newsletters in the block editor, and send campaigns and automations through Emerge. Connect a free Emerge account above to turn them on.', 'emerge-mail' );
								} else {
									esc_html_e( 'Collect contacts from your site, build newsletters in the block editor, and send campaigns and automations through Emerge. Your contacts’ addresses and subscription status sync to your Emerge account.', 'emerge-mail' );
								}
								?>
							</p>
						</fieldset>
					</td>
				</tr>
			</tbody>
		</table>


		<input type="hidden" name="emerge_mail_suppress_fields" value="1" />
		<h2><?php esc_html_e( 'Suppress WordPress Admin notifications', 'emerge-mail' ); ?></h2>
		<p class="description">
			<?php
			echo wp_kses(
				sprintf(
					/* translators: %s: link to the Activity Log page, text "Activity Log". */
					__( 'Suppress WordPress notifications sent to you as the site admin or post editor. Each checkbox you tick stops that notification from being sent and records it in the %s instead.', 'emerge-mail' ),
					$emerge_log_link
				),
				$emerge_link_kses
			);
			?>
		</p>
		<table class="form-table" role="presentation">
			<tbody>
				<?php // One compact list, like Campaign contacts' "Sync from". ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Suppress', 'emerge-mail' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'Notifications to suppress', 'emerge-mail' ); ?></span></legend>
							<?php foreach ( $emerge_definitions as $emerge_key => $emerge_def ) : ?>
								<label style="display:block; margin-bottom:6px;">
									<input type="checkbox"
										name="emerge_suppress[]"
										value="<?php echo esc_attr( $emerge_key ); ?>"
										<?php checked( isset( $emerge_enabled_map[ $emerge_key ] ) ); ?> />
									<strong><?php echo esc_html( $emerge_def['label'] ); ?></strong>
									<span class="description"> — <?php echo esc_html( $emerge_def['description'] ); ?></span>
								</label>
							<?php endforeach; ?>
						</fieldset>
					</td>
				</tr>
			</tbody>
		</table>

		<?php
		// One place for bounces and complaints, whichever part handles them:
		// Emerge (collects them for everything it sends and stops sending to
		// those addresses), the contacts (newsletters module) and this site's
		// own wp_mail() guard, which only matters while email can go out
		// without Emerge — not connected, or falling back.
		$emerge_campaigns_on = Emerge_Mail\Campaigns_Module::is_loaded() && class_exists( '\\Emerge\\Campaigns\\Admin\\Settings_Screen' );
		?>
		<?php if ( $emerge_show_bounces ) : ?>
		<h2 id="bounces"><?php esc_html_e( 'Bounces & complaints', 'emerge-mail' ); ?></h2>
		<p class="description">
			<?php
			if ( $platform_linked ) {
				esc_html_e( 'Emerge collects bounces and spam complaints from all your senders and stops sending to those addresses. Each one is reported back here every few minutes and recorded in the Activity Log.', 'emerge-mail' );
			} else {
				echo wp_kses(
					sprintf(
						/* translators: %s: link to the Activity Log page, text "Activity Log". */
						__( 'Bounces and spam complaints your email connections report are recorded in the %s.', 'emerge-mail' ),
						$emerge_log_link
					),
					$emerge_link_kses
				);
			}
			if ( $emerge_campaigns_on ) {
				echo ' ';
				esc_html_e( 'The matching contact is updated too: hard bounces and complaints stop them being mailed and hide them from the default Contacts view; soft bounces are marked but kept mailable.', 'emerge-mail' );
			}
			?>
		</p>
		<p class="description">
			<?php
			echo wp_kses(
				$emerge_campaigns_on
					/* translators: 1: bounce action name, 2: record-bounce action name (both in code tags). */
					? sprintf( __( 'For developers: every bounce fires %1$s. Other plugins can report a bounce for a contact by firing %2$s with the recipient email and bounce type.', 'emerge-mail' ), '<code>emerge_mail_bounce_received</code>', '<code>emerge_campaigns_record_bounce</code>' )
					/* translators: %s: bounce action name in a code tag. */
					: sprintf( __( 'For developers: every bounce fires %s.', 'emerge-mail' ), '<code>emerge_mail_bounce_received</code>' ),
				array( 'code' => array() )
			);
			?>
		</p>
		<table class="form-table" role="presentation">
			<tbody>
				<?php if ( ! $platform_linked ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Undeliverable addresses', 'emerge-mail' ); ?></th>
					<td>
						<input type="hidden" name="emerge_mail_suppress_bounced_field" value="1" />
						<label for="emerge_mail_suppress_bounced">
							<input type="checkbox"
								id="emerge_mail_suppress_bounced"
								name="emerge_mail_suppress_bounced"
								value="1"
								<?php checked( $emerge_suppress_bounced ); ?> />
							<?php esc_html_e( 'Stop sending to addresses that have hard-bounced or filed a spam complaint', 'emerge-mail' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'When on, sending to a recipient with a recorded hard bounce or complaint is blocked: wp_mail() returns false and the reason is passed to the wp_mail_failed action.', 'emerge-mail' ); ?>
							<?php esc_html_e( 'Addresses that soft-bounce repeatedly within a short period are treated as hard bounces.', 'emerge-mail' ); ?>
						</p>
					</td>
				</tr>
				<?php endif; ?>
				<?php
				if ( $emerge_campaigns_on ) {
					\Emerge\Campaigns\Admin\Settings_Screen::render_bounce_rows();
				}
				?>
			</tbody>
		</table>
		<?php endif; ?>

		<?php
		/**
		 * Fires inside the Settings form, before its Save button — the
		 * newsletters module renders its sections (campaign contacts,
		 * subscribe forms) here; they save with the rest of the form.
		 */
		do_action( 'emerge_mail_settings_sections' );
		?>

		<?php submit_button( __( 'Save settings', 'emerge-mail' ), 'primary', 'emerge_mail_save_settings' ); ?>
	</form>

</div>
