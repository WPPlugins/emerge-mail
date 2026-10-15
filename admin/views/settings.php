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
// between the connect buttons and the Senders table.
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

$emerge_available_providers = \Emerge_Mail\Providers\Provider_Factory::available_provider_ids();

// Provider-specific help-link URLs surfaced on each connect form so first
// time operators know where to find / verify the credentials they're being
// asked to paste.
$emerge_provider_help = array(
	'sendgrid' => 'https://app.sendgrid.com/settings/api_keys',
	'mailgun'  => 'https://app.mailgun.com/app/account/security/api_keys',
	'ses'      => 'https://docs.aws.amazon.com/ses/latest/dg/smtp-credentials.html',
	'brevo'    => 'https://app.brevo.com/settings/keys/api',
	'smtp'     => 'https://wordpress.org/documentation/article/email-from-wordpress/',
);

$emerge_provider_sender_help = array(
	'sendgrid' => 'https://app.sendgrid.com/settings/sender_auth',
	'mailgun'  => 'https://app.mailgun.com/app/sending/domains',
	'ses'      => 'https://docs.aws.amazon.com/ses/latest/dg/creating-identities.html',
	'brevo'    => 'https://app.brevo.com/senders/list',
);
?>
<div class="wrap">
	<h1>
		<?php esc_html_e( 'Emerge Mail', 'emerge-mail' ); ?>
		<a href="<?php echo esc_url( 'https://emerge-email.com/wp-mail/' ); ?>" target="_blank" rel="noopener noreferrer"
			class="page-title-action" style="margin-left: 12px;">
			<?php esc_html_e( 'Help &amp; docs', 'emerge-mail' ); ?>
		</a>
	</h1>

	<h2><?php esc_html_e( 'Connect email accounts', 'emerge-mail' ); ?></h2>
	<p class="description">
		<?php esc_html_e( 'Sign in with Gmail or Microsoft for OAuth-managed delivery, or paste credentials from your existing SendGrid, Mailgun, Amazon SES, Brevo, or any SMTP server. All connections share the same routing, failover, and From-email overrides.', 'emerge-mail' ); ?>
	</p>
	<p class="emerge-connect-buttons">
		<?php
		foreach ( $emerge_available_providers as $emerge_provider_id ) :
			$emerge_provider_name = \Emerge_Mail\Providers\Provider_Factory::display_name( $emerge_provider_id );
			$emerge_provider_logo = \Emerge_Mail\Providers\Provider_Factory::logo_svg( $emerge_provider_id );
			if ( 'gmail' === $emerge_provider_id ) :
				?>
				<a class="button emerge-provider-button"
					href="<?php echo esc_url( $gmail_url ); ?>"
					data-emerge-oauth-popup="<?php echo esc_url( $gmail_popup_url ); ?>">
					<?php echo wp_kses( $emerge_provider_logo, $emerge_allowed_svg ); ?>
					<span><?php echo esc_html( $emerge_provider_name ); ?></span>
				</a>
				<?php
			elseif ( 'microsoft' === $emerge_provider_id ) :
				?>
				<a class="button emerge-provider-button"
					href="<?php echo esc_url( $ms_url ); ?>"
					data-emerge-oauth-popup="<?php echo esc_url( $ms_popup_url ); ?>">
					<?php echo wp_kses( $emerge_provider_logo, $emerge_allowed_svg ); ?>
					<span><?php echo esc_html( $emerge_provider_name ); ?></span>
				</a>
				<?php
			else :
				?>
				<button type="button"
					class="button emerge-provider-button"
					data-emerge-toggle-form="emerge-connect-<?php echo esc_attr( $emerge_provider_id ); ?>">
					<?php echo wp_kses( $emerge_provider_logo, $emerge_allowed_svg ); ?>
					<span><?php echo esc_html( $emerge_provider_name ); ?></span>
				</button>
				<?php
			endif;
		endforeach;
		?>
	</p>

	<?php
	foreach ( $emerge_available_providers as $emerge_provider_id ) :
		if ( ! \Emerge_Mail\Providers\Provider_Factory::is_api_key_provider( $emerge_provider_id ) ) {
			continue;
		}
		$emerge_provider_name    = \Emerge_Mail\Providers\Provider_Factory::display_name( $emerge_provider_id );
		$emerge_key_docs_url     = $emerge_provider_help[ $emerge_provider_id ] ?? '';
		$emerge_sender_docs_url  = $emerge_provider_sender_help[ $emerge_provider_id ] ?? '';
		?>
		<form method="post"
			id="emerge-connect-<?php echo esc_attr( $emerge_provider_id ); ?>"
			class="emerge-connect-form"
			style="display:none;">
			<?php wp_nonce_field( 'emerge_mail_connect_api_key' ); ?>
			<input type="hidden" name="emerge_mail_connect_api_key" value="1" />
			<input type="hidden" name="provider" value="<?php echo esc_attr( $emerge_provider_id ); ?>" />

			<h3 style="margin-bottom: 8px;">
				<?php
				/* translators: %s: provider display name (e.g. SendGrid) */
				printf( esc_html__( 'Connect %s', 'emerge-mail' ), esc_html( $emerge_provider_name ) );
				?>
			</h3>
			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $emerge_provider_id ); ?>_label"><?php esc_html_e( 'Label', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="text" id="<?php echo esc_attr( $emerge_provider_id ); ?>_label" name="label" class="regular-text" maxlength="80" placeholder="<?php
								/* translators: %s: provider display name (e.g. SendGrid) — used as a placeholder hint for an optional connection nickname */
								echo esc_attr( sprintf( __( '%s – Marketing', 'emerge-mail' ), $emerge_provider_name ) );
							?>" />
							<p class="description"><?php esc_html_e( 'Optional nickname for this connection. Helpful when you have more than one of the same provider — shown as the row identity in the Senders table.', 'emerge-mail' ); ?></p>
						</td>
					</tr>

					<?php if ( 'sendgrid' === $emerge_provider_id || 'brevo' === $emerge_provider_id ) : ?>
						<tr>
							<th scope="row"><label for="<?php echo esc_attr( $emerge_provider_id ); ?>_api_key"><?php esc_html_e( 'API key', 'emerge-mail' ); ?></label></th>
							<td>
								<input type="password" id="<?php echo esc_attr( $emerge_provider_id ); ?>_api_key" name="api_key" class="regular-text" required autocomplete="off" />
								<p class="description">
									<?php
									if ( 'sendgrid' === $emerge_provider_id ) {
										esc_html_e( 'Needs Mail Send permission.', 'emerge-mail' );
									} else {
										esc_html_e( 'Use a v3 API key.', 'emerge-mail' );
									}
									if ( '' !== $emerge_key_docs_url ) {
										echo ' ';
										printf(
											'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
											esc_url( $emerge_key_docs_url ),
											esc_html__( 'Where do I find this?', 'emerge-mail' )
										);
									}
									?>
								</p>
							</td>
						</tr>
					<?php elseif ( 'mailgun' === $emerge_provider_id ) : ?>
						<tr>
							<th scope="row"><label for="mailgun_api_key"><?php esc_html_e( 'API key', 'emerge-mail' ); ?></label></th>
							<td>
								<input type="password" id="mailgun_api_key" name="api_key" class="regular-text" required autocomplete="off" />
								<p class="description">
									<?php esc_html_e( 'Use the Private API key.', 'emerge-mail' ); ?>
									<?php if ( '' !== $emerge_key_docs_url ) : ?>
										<a href="<?php echo esc_url( $emerge_key_docs_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Where do I find this?', 'emerge-mail' ); ?></a>
									<?php endif; ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="mailgun_domain"><?php esc_html_e( 'Sending domain', 'emerge-mail' ); ?></label></th>
							<td>
								<input type="text" id="mailgun_domain" name="domain" class="regular-text" required placeholder="mg.example.com" />
								<p class="description">
									<?php esc_html_e( 'A verified domain in your Mailgun account.', 'emerge-mail' ); ?>
									<?php if ( '' !== $emerge_sender_docs_url ) : ?>
										<a href="<?php echo esc_url( $emerge_sender_docs_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Verify a domain →', 'emerge-mail' ); ?></a>
									<?php endif; ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="mailgun_region"><?php esc_html_e( 'Region', 'emerge-mail' ); ?></label></th>
							<td>
								<select id="mailgun_region" name="region">
									<option value="us"><?php esc_html_e( 'US (api.mailgun.net)', 'emerge-mail' ); ?></option>
									<option value="eu"><?php esc_html_e( 'EU (api.eu.mailgun.net)', 'emerge-mail' ); ?></option>
								</select>
							</td>
						</tr>
					<?php elseif ( 'ses' === $emerge_provider_id ) : ?>
						<tr>
							<th scope="row"><label for="ses_access_key_id"><?php esc_html_e( 'Access key ID', 'emerge-mail' ); ?></label></th>
							<td><input type="text" id="ses_access_key_id" name="access_key_id" class="regular-text" required autocomplete="off" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="ses_secret_access_key"><?php esc_html_e( 'Secret access key', 'emerge-mail' ); ?></label></th>
							<td>
								<input type="password" id="ses_secret_access_key" name="secret_access_key" class="regular-text" required autocomplete="off" />
								<p class="description">
									<?php esc_html_e( 'IAM user / role with the ses:SendEmail and ses:GetAccount permissions.', 'emerge-mail' ); ?>
									<?php if ( '' !== $emerge_key_docs_url ) : ?>
										<a href="<?php echo esc_url( $emerge_key_docs_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'IAM setup guide →', 'emerge-mail' ); ?></a>
									<?php endif; ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="ses_region"><?php esc_html_e( 'Region', 'emerge-mail' ); ?></label></th>
							<td>
								<input type="text" id="ses_region" name="region" class="regular-text" required placeholder="us-east-1" />
								<p class="description">
									<?php esc_html_e( 'The AWS region where your SES identity is verified (e.g. us-east-1, eu-west-1).', 'emerge-mail' ); ?>
									<?php if ( '' !== $emerge_sender_docs_url ) : ?>
										<a href="<?php echo esc_url( $emerge_sender_docs_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Verify an identity →', 'emerge-mail' ); ?></a>
									<?php endif; ?>
								</p>
							</td>
						</tr>
					<?php elseif ( 'smtp' === $emerge_provider_id ) : ?>
						<tr>
							<th scope="row"><label for="smtp_host"><?php esc_html_e( 'Host', 'emerge-mail' ); ?></label></th>
							<td><input type="text" id="smtp_host" name="host" class="regular-text" required placeholder="smtp.example.com" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="smtp_port"><?php esc_html_e( 'Port', 'emerge-mail' ); ?></label></th>
							<td>
								<input type="number" id="smtp_port" name="port" min="1" max="65535" class="small-text" value="587" required />
								<p class="description"><?php esc_html_e( 'Typically 587 for STARTTLS, 465 for SSL, 25 for unencrypted (not recommended).', 'emerge-mail' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="smtp_encryption"><?php esc_html_e( 'Encryption', 'emerge-mail' ); ?></label></th>
							<td>
								<select id="smtp_encryption" name="encryption">
									<option value="tls" selected><?php esc_html_e( 'STARTTLS', 'emerge-mail' ); ?></option>
									<option value="ssl"><?php esc_html_e( 'SSL', 'emerge-mail' ); ?></option>
									<option value="none"><?php esc_html_e( 'None (not recommended)', 'emerge-mail' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="smtp_username"><?php esc_html_e( 'Username', 'emerge-mail' ); ?></label></th>
							<td><input type="text" id="smtp_username" name="username" class="regular-text" autocomplete="off" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="smtp_password"><?php esc_html_e( 'Password', 'emerge-mail' ); ?></label></th>
							<td>
								<input type="password" id="smtp_password" name="password" class="regular-text" autocomplete="off" />
								<p class="description"><?php esc_html_e( 'Leave both username and password blank for unauthenticated relay.', 'emerge-mail' ); ?></p>
							</td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $emerge_provider_id ); ?>_from_email"><?php esc_html_e( 'From email', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="email" id="<?php echo esc_attr( $emerge_provider_id ); ?>_from_email" name="from_email" class="regular-text" required placeholder="you@example.com" />
							<p class="description">
								<?php esc_html_e( 'A verified sender address with this provider. Outbound mail will use this as the From header.', 'emerge-mail' ); ?>
								<?php if ( '' !== $emerge_sender_docs_url && 'mailgun' !== $emerge_provider_id && 'ses' !== $emerge_provider_id ) : ?>
									<a href="<?php echo esc_url( $emerge_sender_docs_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Verify a sender →', 'emerge-mail' ); ?></a>
								<?php endif; ?>
							</p>
						</td>
					</tr>
				</tbody>
			</table>
			<p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Add connection', 'emerge-mail' ); ?></button>
				<button type="button" class="button" data-emerge-toggle-form="emerge-connect-<?php echo esc_attr( $emerge_provider_id ); ?>"><?php esc_html_e( 'Cancel', 'emerge-mail' ); ?></button>
			</p>
		</form>
	<?php endforeach; ?>

	<form method="post">
		<?php wp_nonce_field( 'emerge_mail_settings' ); ?>

		<?php if ( $emerge_has_connections ) : ?>
			<h2><?php esc_html_e( 'Senders', 'emerge-mail' ); ?></h2>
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
										// unchanged. If the key is genuinely bad, paste a
										// fresh one via the Connect form below.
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
				<?php if ( $emerge_enabled_count >= 2 ) : ?>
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
		<?php submit_button( __( 'Save settings', 'emerge-mail' ), 'primary', 'emerge_mail_save_settings' ); ?>
	</form>
</div>
