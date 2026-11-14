<?php
/**
 * The top of the Settings screen: a "Connect Emerge" card, or — once
 * connected — the Emerge account section (workspace, plan, usage).
 *
 * @var bool                      $platform_linked
 * @var array<string, mixed>|null $platform_account
 * @var string                    $platform_app_url
 * @var string                    $platform_connect_url
 * @var string                    $platform_connect_popup_url
 */

defined( 'ABSPATH' ) || exit;

$emerge_fmt = static fn( $n ) => null === $n ? __( 'Unlimited', 'emerge-mail' ) : number_format_i18n( (int) $n );
?>
<?php if ( ! $platform_linked ) : ?>
<div class="emerge-card">
	<div class="emerge-card-main">
		<h2><?php esc_html_e( 'Send through Emerge', 'emerge-mail' ); ?></h2>
		<p><?php esc_html_e( 'Connect a free Emerge account and your site’s email sends through your Emerge senders — Gmail, Microsoft 365, Amazon SES and more — with bounces, unsubscribes and suppression handled for you.', 'emerge-mail' ); ?></p>
		<ul class="emerge-card-perks">
			<li><?php esc_html_e( 'Up to 300 emails a day free', 'emerge-mail' ); ?></li>
			<li><?php esc_html_e( 'Newsletters and campaigns to your WordPress contacts', 'emerge-mail' ); ?></li>
			<li><?php esc_html_e( 'If Emerge can’t send an email, WordPress’s default mail still delivers it', 'emerge-mail' ); ?></li>
		</ul>
		<p>
			<a class="button button-primary"
				href="<?php echo esc_url( $platform_connect_url ); ?>"
				data-emerge-oauth-popup="<?php echo esc_url( $platform_connect_popup_url ); ?>">
				<?php esc_html_e( 'Connect Emerge', 'emerge-mail' ); ?>
			</a>
			<span class="description"><?php esc_html_e( 'Sign in or create a free account — takes about a minute.', 'emerge-mail' ); ?></span>
		</p>
	</div>
</div>
<?php else : ?>
	<?php
	$emerge_refresh_url    = wp_nonce_url( add_query_arg( 'emerge_mail_platform_refresh', '1', menu_page_url( \Emerge_Mail\Admin::PAGE_SLUG, false ) ), 'emerge_mail_platform_refresh' );
	$emerge_disconnect_url = wp_nonce_url( add_query_arg( 'emerge_mail_platform_disconnect', '1', menu_page_url( \Emerge_Mail\Admin::PAGE_SLUG, false ) ), 'emerge_mail_platform_disconnect' );
	$emerge_plan           = (array) ( $platform_account['plan'] ?? array() );
	$emerge_usage          = (array) ( $platform_account['usage'] ?? array() );
	$emerge_links          = (array) ( $platform_account['links'] ?? array() );
	?>
	<h2>
		<?php esc_html_e( 'Emerge account', 'emerge-mail' ); ?>
		<span class="emerge-pill"><?php esc_html_e( 'Connected', 'emerge-mail' ); ?></span>
	</h2>
	<?php if ( null === $platform_account ) : ?>
		<p class="description"><?php esc_html_e( 'Couldn’t load your Emerge account just now. Email still sends through Emerge.', 'emerge-mail' ); ?></p>
	<?php else : ?>
		<?php if ( ! empty( $platform_account['sendingPaused'] ) ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Sending is paused for this Emerge workspace. Until you resume it in Emerge, your site’s email falls back to its other mail delivery.', 'emerge-mail' ); ?></p></div>
		<?php elseif ( ! \Emerge_Mail\Platform::has_usable_sender( $platform_account ) ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php esc_html_e( 'Add a sender in Emerge to start sending through it. Until then, your site’s email uses its other mail delivery.', 'emerge-mail' ); ?>
				<?php if ( ! empty( $emerge_links['senders'] ) ) : ?>
					<a href="<?php echo esc_url( (string) $emerge_links['senders'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Add a sender', 'emerge-mail' ); ?></a>
				<?php endif; ?>
			</p></div>
		<?php endif; ?>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Workspace', 'emerge-mail' ); ?></th>
					<td><?php echo esc_html( (string) ( $platform_account['workspace'] ?? '' ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Plan', 'emerge-mail' ); ?></th>
					<td>
						<?php echo esc_html( (string) ( $emerge_plan['name'] ?? '' ) ); ?>
						<?php if ( ! empty( $emerge_links['billing'] ) ) : ?>
							&nbsp;<a href="<?php echo esc_url( (string) $emerge_links['billing'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo empty( $emerge_plan['paid'] ) ? esc_html__( 'Upgrade plan', 'emerge-mail' ) : esc_html__( 'Manage plan', 'emerge-mail' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last 24 hours', 'emerge-mail' ); ?></th>
					<td>
						<?php echo esc_html( number_format_i18n( (int) ( $emerge_usage['today'] ?? 0 ) ) . ' / ' . $emerge_fmt( $emerge_usage['dailyLimit'] ?? null ) ); ?>
						<?php if ( isset( $emerge_usage['campaignDailyLimit'], $emerge_usage['dailyLimit'] ) && (int) $emerge_usage['campaignDailyLimit'] < (int) $emerge_usage['dailyLimit'] ) : ?>
							<p class="description">
								<?php
								printf(
									/* translators: %s: number of emails campaigns may send in 24 hours */
									esc_html__( 'Campaigns can use %s — the rest is kept for site email and automations.', 'emerge-mail' ),
									esc_html( number_format_i18n( (int) $emerge_usage['campaignDailyLimit'] ) )
								);
								?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'This month', 'emerge-mail' ); ?></th>
					<td><?php echo esc_html( number_format_i18n( (int) ( $emerge_usage['month'] ?? 0 ) ) . ' / ' . $emerge_fmt( $emerge_usage['monthlyLimit'] ?? null ) ); ?></td>
				</tr>
			</tbody>
		</table>
	<?php endif; ?>
	<p>
		<a href="<?php echo esc_url( $emerge_refresh_url ); ?>"><?php echo null === $platform_account ? esc_html__( 'Try again', 'emerge-mail' ) : esc_html__( 'Refresh', 'emerge-mail' ); ?></a>
		&nbsp;|&nbsp;
		<a href="<?php echo esc_url( $emerge_disconnect_url ); ?>" class="emerge-card-danger"
			onclick="return window.confirm( '<?php echo esc_js( __( 'Disconnect Emerge? Your site’s email goes back to WordPress’s default mail.', 'emerge-mail' ) ); ?>' );">
			<?php esc_html_e( 'Disconnect', 'emerge-mail' ); ?>
		</a>
	</p>
<?php endif; ?>
