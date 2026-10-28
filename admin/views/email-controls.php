<?php
/**
 * @var array<int, string> $enabled_keys
 * @var bool               $platform_linked
 * @var bool               $emerge_suppress_bounced
 * @var bool               $emerge_show_bounces  Connected to Emerge, or a direct connection from before 2.0.
 */

defined( 'ABSPATH' ) || exit;

$emerge_definitions = Emerge_Mail\Suppression_Manager::definitions();
$emerge_enabled_map = array_flip( $enabled_keys );
$emerge_log_url     = admin_url( 'admin.php?page=' . Emerge_Mail\Admin::PAGE_SLUG_LOG );
$emerge_log_link    = '<a href="' . esc_url( $emerge_log_url ) . '">' . esc_html__( 'Activity Log', 'emerge-mail' ) . '</a>';
$emerge_link_kses   = array( 'a' => array( 'href' => array() ) );
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Settings', 'emerge-mail' ); ?></h1>

	<h2><?php esc_html_e( 'Newsletters & campaigns', 'emerge-mail' ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="emerge-campaigns-toggle">
		<?php wp_nonce_field( 'emerge_mail_campaigns_toggle' ); ?>
		<input type="hidden" name="action" value="emerge_mail_campaigns_toggle" />
		<?php if ( Emerge_Mail\Campaigns_Module::is_enabled() ) : ?>
			<input type="hidden" name="mode" value="disable" />
			<p>
				<?php esc_html_e( 'On — Contacts, Segments, Templates, Automation, Broadcasts and Newsletters are in the Emerge Mail menu; their settings are below.', 'emerge-mail' ); ?>
			</p>
			<?php
			$emerge_sync = Emerge_Mail\Campaigns_Module::contact_sync_progress();
			if ( null !== $emerge_sync ) :
				?>
				<p class="description">
					<?php
					echo $emerge_sync['synced'] >= $emerge_sync['total']
						? esc_html( sprintf( /* translators: %s: number of contacts */ __( 'Contact sync: all %s contacts are synced to Emerge.', 'emerge-mail' ), number_format_i18n( $emerge_sync['total'] ) ) )
						: esc_html( sprintf( /* translators: 1: contacts synced so far, 2: all contacts */ __( 'Contact sync: %1$s of %2$s contacts sent to Emerge so far — the rest go up every few minutes.', 'emerge-mail' ), number_format_i18n( $emerge_sync['synced'] ), number_format_i18n( $emerge_sync['total'] ) ) );
					?>
				</p>
			<?php endif; ?>
			<p>
				<button type="submit" class="button" onclick="return window.confirm( '<?php echo esc_js( __( 'Turn off newsletters & campaigns? Their screens are hidden and scheduled sends and the contact sync stop; your contacts and campaigns are kept for when you turn them back on.', 'emerge-mail' ) ); ?>' );"><?php esc_html_e( 'Turn off newsletters & campaigns', 'emerge-mail' ); ?></button>
			</p>
		<?php elseif ( ! $platform_linked ) : ?>
			<?php /* Newsletters send only through Emerge — they unlock once the site is connected. */ ?>
			<p class="description">
				<?php
				echo Emerge_Mail\Campaigns_Module::legacy_installed()
					? esc_html__( 'Your Emerge Campaigns contacts, templates and campaigns can move into Emerge Mail. Campaigns now send through Emerge, so connect it first — then switch here.', 'emerge-mail' )
					: esc_html__( 'Collect contacts from your site, build newsletters in the block editor, and send campaigns and automations through Emerge. Connect a free Emerge account to turn them on.', 'emerge-mail' );
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Emerge_Mail\Admin::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Connect Emerge', 'emerge-mail' ); ?></a>
			</p>
		<?php else : ?>
			<input type="hidden" name="mode" value="enable" />
			<p class="description">
				<?php
				echo Emerge_Mail\Campaigns_Module::legacy_installed()
					? esc_html__( 'Moves your Emerge Campaigns contacts, templates and campaigns into Emerge Mail and deactivates the Emerge Campaigns plugin. While your site is connected to Emerge, your contacts’ addresses and subscription status sync to your Emerge account.', 'emerge-mail' )
					: esc_html__( 'Collect contacts from your site, build newsletters in the block editor, and send campaigns and automations through Emerge. While your site is connected to Emerge, your contacts’ addresses and subscription status sync to your Emerge account.', 'emerge-mail' );
				?>
			</p>
			<p>
				<button type="submit" class="button button-primary">
					<?php
					echo Emerge_Mail\Campaigns_Module::legacy_installed()
						? esc_html__( 'Switch from Emerge Campaigns', 'emerge-mail' )
						: esc_html__( 'Turn on', 'emerge-mail' );
					?>
				</button>
			</p>
		<?php endif; ?>
	</form>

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

		<?php submit_button( __( 'Save changes', 'emerge-mail' ), 'primary', 'emerge_mail_save_email_controls' ); ?>
	</form>

	<?php
	/**
	 * Fires at the end of the Settings page — the campaigns module renders
	 * its sections (contacts, webhook) here.
	 */
	do_action( 'emerge_mail_settings_sections' );
	?>
</div>
