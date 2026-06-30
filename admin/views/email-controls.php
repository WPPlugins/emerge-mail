<?php
/**
 * @var array<int, string> $enabled_keys
 */

defined( 'ABSPATH' ) || exit;

$emerge_definitions = Emerge_Mail\Suppression_Manager::definitions();
$emerge_enabled_map = array_flip( $enabled_keys );
$emerge_log_url     = admin_url( 'admin.php?page=' . Emerge_Mail\Admin::PAGE_SLUG_LOG );
$emerge_log_link    = '<a href="' . esc_url( $emerge_log_url ) . '">' . esc_html__( 'Activity Log', 'emerge-mail' ) . '</a>';
$emerge_link_kses   = array( 'a' => array( 'href' => array() ) );
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Email Settings', 'emerge-mail' ); ?></h1>

	<form method="post">
		<?php wp_nonce_field( 'emerge_mail_email_controls' ); ?>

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
				<?php foreach ( $emerge_definitions as $emerge_key => $emerge_def ) : ?>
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

		<h2><?php esc_html_e( 'Bounce handling', 'emerge-mail' ); ?></h2>
		<p class="description">
			<?php
			echo wp_kses(
				sprintf(
					/* translators: %s: link to the Activity Log page, text "Activity Log". */
					__( 'Choose what Emerge Mail does when a recipient hard-bounces or files a spam complaint. Uses locally stored data in the %s.', 'emerge-mail' ),
					$emerge_log_link
				),
				$emerge_link_kses
			);
			?>
		</p>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Undeliverable addresses', 'emerge-mail' ); ?></th>
					<td>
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
							<?php esc_html_e( 'Addresses that soft-bounce repeatedly with no successful delivery in between are treated as hard bounces.', 'emerge-mail' ); ?>
						</p>
					</td>
				</tr>
			</tbody>
		</table>

		<?php submit_button( __( 'Save changes', 'emerge-mail' ), 'primary', 'emerge_mail_save_email_controls' ); ?>
	</form>

	<h2><?php esc_html_e( 'Bounce reporting', 'emerge-mail' ); ?></h2>
	<p class="description">
		<?php esc_html_e( 'How providers report bounces and spam complaints back to your site. Each one is recorded in the Activity Log, classified as a hard or soft bounce (or a complaint), and the bounce action fires for downstream consumers.', 'emerge-mail' ); ?>
	</p>

	<?php if ( ! $emerge_has_bounce_provider ) : ?>
		<p class="description">
			<?php esc_html_e( 'Connect a SendGrid, Mailgun, Brevo, Amazon SES, or Gmail account to enable bounce reporting.', 'emerge-mail' ); ?>
		</p>
	<?php else : ?>
		<?php
		$emerge_icon_kses = array(
			'svg'    => array(
				'width'           => true,
				'height'          => true,
				'viewbox'         => true,
				'fill'            => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
				'aria-hidden'     => true,
				'focusable'       => true,
			),
			'rect'   => array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'ry'     => true,
			),
			'path'   => array( 'd' => true ),
			'circle' => array(
				'cx' => true,
				'cy' => true,
				'r'  => true,
			),
		);
		$emerge_copy_icon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
			. '<rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>'
			. '<path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>';
		$emerge_view_icon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
			. '<path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"></path>'
			. '<circle cx="12" cy="12" r="3"></circle></svg>';
		?>

		<?php if ( ! empty( $emerge_webhook_providers ) ) : ?>
			<h3><?php esc_html_e( 'Webhook providers', 'emerge-mail' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'Paste this URL into the webhook / event settings of your provider. One endpoint handles SendGrid, Mailgun, Brevo, and Amazon SES — it detects the provider from the payload.', 'emerge-mail' ); ?>
			</p>
			<p>
				<input type="text"
					id="emerge-webhook-url"
					class="large-text code"
					style="max-width: 32rem;"
					value="<?php echo esc_attr( $emerge_webhook_url ); ?>"
					readonly />
				<button type="button"
					class="button emerge-icon-button"
					data-emerge-copy-target="emerge-webhook-url"
					title="<?php esc_attr_e( 'Copy webhook URL', 'emerge-mail' ); ?>"
					aria-label="<?php esc_attr_e( 'Copy webhook URL', 'emerge-mail' ); ?>">
					<?php echo wp_kses( $emerge_copy_icon, $emerge_icon_kses ); ?>
				</button>
			</p>
			<p class="description">
				<?php
				printf(
					/* translators: %s: comma-separated list of connected provider names */
					esc_html__( 'Active for your connected provider(s): %s.', 'emerge-mail' ),
					esc_html( implode( ', ', $emerge_webhook_providers ) )
				);
				?>
			</p>
			<?php if ( isset( $emerge_webhook_providers['ses'] ) ) : ?>
				<p class="description">
					<?php esc_html_e( 'Amazon SES reports via SNS rather than a direct webhook: create an SNS topic with an HTTPS subscription to this URL, then point your SES bounce + complaint notifications (identity settings or a configuration set) at that topic. The subscription confirms automatically.', 'emerge-mail' ); ?>
				</p>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( '' !== $emerge_gmail_script ) : ?>
			<h3><?php esc_html_e( 'Gmail', 'emerge-mail' ); ?></h3>
			<p class="description">
				<?php
				echo wp_kses(
					__( 'Gmail can\'t send webhooks — bounces arrive as messages in the mailbox. A small Google Apps Script reads them and forwards them here. <a href="https://script.google.com/home/projects/create" target="_blank" rel="noopener noreferrer">Create a project at script.google.com</a>, paste the script below (your secret URL is already embedded), then run the emergeSetup function once and approve the permissions — it installs a 15-minute trigger automatically.', 'emerge-mail' ),
					array(
						'a' => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				);
				?>
			</p>
			<p id="emerge-gmail-script-wrap" style="display: none;">
				<textarea id="emerge-gmail-script" rows="10" class="large-text code" readonly style="font-family: monospace; white-space: pre;"><?php echo esc_textarea( $emerge_gmail_script ); ?></textarea>
			</p>
			<p>
				<button type="button"
					class="button emerge-script-button"
					data-emerge-toggle-script="emerge-gmail-script-wrap"
					data-emerge-show-label="<?php esc_attr_e( 'View script', 'emerge-mail' ); ?>"
					data-emerge-hide-label="<?php esc_attr_e( 'Hide script', 'emerge-mail' ); ?>"
					aria-expanded="false"
					aria-controls="emerge-gmail-script-wrap">
					<?php echo wp_kses( $emerge_view_icon, $emerge_icon_kses ); ?>
					<span class="emerge-toggle-label"><?php esc_html_e( 'View script', 'emerge-mail' ); ?></span>
				</button>
				<button type="button"
					class="button emerge-script-button"
					data-emerge-copy-target="emerge-gmail-script">
					<?php echo wp_kses( $emerge_copy_icon, $emerge_icon_kses ); ?>
					<span><?php esc_html_e( 'Copy script', 'emerge-mail' ); ?></span>
				</button>
			</p>
		<?php endif; ?>

		<p class="description">
			<?php esc_html_e( 'Treat the endpoint URL as secret — it includes a token that authorizes it. If it leaks, rotate it by deleting the "emerge_mail_webhook_secret" option.', 'emerge-mail' ); ?>
		</p>
	<?php endif; ?>
</div>
