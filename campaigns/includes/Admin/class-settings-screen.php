<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Plugin;
use Emerge\Campaigns\Subscribe\Subscribe_Handler;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin-wide settings screen. Holds the per-hour send cap and the contact
 * source toggles. New options should follow the same `emerge_campaigns_<key>`
 * naming and be surfaced as form-table rows.
 */
class Settings_Screen {

	public const OPTION_SOURCES               = 'emerge_mail_campaigns_contact_sources';
	// Bounce handling (hard bounces, consumed from Emerge Mail). Both off/none
	// by default. OPTION_BOUNCE_REASSIGN_USER doubles as the fallback owner for
	// a deleted user's content (see Bounce_Listener).
	public const OPTION_BOUNCE_DELETE_USER    = 'emerge_mail_campaigns_bounce_delete_user';
	public const OPTION_BOUNCE_REASSIGN_USER  = 'emerge_mail_campaigns_bounce_reassign_user';

	/**
	 * The contact sources the sync job knows how to pull from. Keyed by the
	 * source identifier used in the database. `available` is true when the
	 * underlying integration is actually wired up on this site (e.g. the
	 * relevant plugin is active) — checkboxes for unavailable sources are
	 * rendered disabled so users can see what's possible without being able
	 * to toggle them on.
	 *
	 * @return array<string, array{label: string, description: string, available: bool, unavailable_note: string}>
	 */
	public static function available_sources(): array {
		return array(
			Contact::SOURCE_WP_USER           => array(
				'label'            => __( 'WordPress users', 'emerge-mail' ),
				'description'      => __( 'Every registered user with a valid email address.', 'emerge-mail' ),
				'available'        => true,
				'unavailable_note' => '',
			),
			Contact::SOURCE_COMMENT           => array(
				'label'            => __( 'Comment authors & WooCommerce reviewers', 'emerge-mail' ),
				'description'      => __( 'Email addresses left on comments — including pending and spam — and (if WooCommerce is active) product reviews of any status.', 'emerge-mail' ),
				'available'        => true,
				'unavailable_note' => '',
			),
			Contact::SOURCE_WC_ORDER          => array(
				'label'            => __( 'WooCommerce customers', 'emerge-mail' ),
				'description'      => __( 'Distinct billing emails from past orders.', 'emerge-mail' ),
				'available'        => function_exists( 'wc_get_orders' ),
				'unavailable_note' => __( 'Requires the WooCommerce plugin.', 'emerge-mail' ),
			),
			Contact::SOURCE_EDD               => array(
				'label'            => __( 'Easy Digital Downloads customers', 'emerge-mail' ),
				'description'      => __( 'Customer records from EDD purchases.', 'emerge-mail' ),
				'available'        => function_exists( 'edd_get_customers' ),
				'unavailable_note' => __( 'Requires the Easy Digital Downloads plugin.', 'emerge-mail' ),
			),
			Contact::SOURCE_JETPACK_FEEDBACK  => array(
				'label'            => __( 'Jetpack contact form submissions', 'emerge-mail' ),
				'description'      => __( 'Email addresses entered into Jetpack / Jetpack Forms contact forms.', 'emerge-mail' ),
				'available'        => post_type_exists( 'feedback' ),
				'unavailable_note' => __( 'Requires Jetpack or the Jetpack Forms plugin.', 'emerge-mail' ),
			),
			Contact::SOURCE_JETPACK_SUBSCRIPTIONS => array(
				'label'            => __( 'Jetpack Subscriptions', 'emerge-mail' ),
				'description'      => __( 'Locally stored subscribers from the Jetpack Subscriptions module. Explicit opt-in. Note: email-only subscribers that confirmed via WordPress.com are stored on WP.com and not included.', 'emerge-mail' ),
				// `Jetpack_Subscriptions` is defined by Jetpack's subscriptions
				// module only when that module is turned on — so this is a precise
				// "module active" probe, not just "Jetpack installed".
				'available'        => class_exists( '\Jetpack_Subscriptions' ),
				'unavailable_note' => __( 'Requires Jetpack with the Subscriptions module active (Jetpack → Settings → Discussion → Jetpack Subscriptions).', 'emerge-mail' ),
			),
			Contact::SOURCE_CF7_FLAMINGO      => array(
				'label'            => __( 'Contact Form 7 submissions', 'emerge-mail' ),
				'description'      => __( 'Submissions saved by Flamingo, the official Contact Form 7 companion plugin.', 'emerge-mail' ),
				'available'        => class_exists( '\Flamingo_Inbound_Message' ),
				'unavailable_note' => __( 'Requires Contact Form 7 + Flamingo.', 'emerge-mail' ),
			),
			Contact::SOURCE_GRAVITY           => array(
				'label'            => __( 'Gravity Forms entries', 'emerge-mail' ),
				'description'      => __( 'Email fields from entries across every active Gravity Forms form.', 'emerge-mail' ),
				'available'        => class_exists( '\GFAPI' ),
				'unavailable_note' => __( 'Requires the Gravity Forms plugin.', 'emerge-mail' ),
			),
			Contact::SOURCE_MAILPOET          => array(
				'label'            => __( 'MailPoet subscribers', 'emerge-mail' ),
				'description'      => __( 'Confirmed subscribers from a MailPoet newsletter list. Explicit opt-in.', 'emerge-mail' ),
				'available'        => class_exists( '\MailPoet\API\API' ),
				'unavailable_note' => __( 'Requires the MailPoet plugin.', 'emerge-mail' ),
			),
			Contact::SOURCE_NEWSLETTER_PLUGIN => array(
				'label'            => __( 'The Newsletter Plugin subscribers', 'emerge-mail' ),
				'description'      => __( 'Confirmed subscribers from the Newsletter plugin (Stefano Lissa). Explicit opt-in.', 'emerge-mail' ),
				'available'        => class_exists( '\Newsletter' ),
				'unavailable_note' => __( 'Requires the Newsletter plugin.', 'emerge-mail' ),
			),
		);
	}

	/**
	 * Source identifiers the user has enabled. Default — when the option has
	 * never been saved — is "all available" (opt-out rather than opt-in).
	 *
	 * @return array<int, string>
	 */
	public static function enabled_sources(): array {
		$stored = get_option( self::OPTION_SOURCES, null );
		if ( null === $stored ) {
			return array_keys( self::available_sources() );
		}
		$allowed = array_keys( self::available_sources() );
		return array_values( array_intersect( $allowed, (array) $stored ) );
	}

	public function handle_actions(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		// Scope to the page these settings render on (Emerge Mail's Settings)
		// so we don't fire on POSTs/GETs from unrelated admin screens.
		if ( ! isset( $_GET['page'] ) || Admin_Menu::SETTINGS_PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( ! isset( $_POST['emerge_campaigns_save_settings'] ) ) {
			return;
		}
		check_admin_referer( 'emerge_campaigns_settings' );

		$allowed = array_keys( self::available_sources() );
		$posted  = isset( $_POST['contact_sources'] ) && is_array( $_POST['contact_sources'] )
			? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['contact_sources'] ) )
			: array();
		$sources = array_values( array_intersect( $allowed, $posted ) );
		update_option( self::OPTION_SOURCES, $sources, false );

		if ( isset( $_POST['subscribe_form'] ) ) {
			update_option( Subscribe_Handler::OPTION_EMERGE_FORM, sanitize_text_field( wp_unslash( (string) $_POST['subscribe_form'] ) ), false );
		}

		set_transient( 'emerge_campaigns_success', __( 'Campaign settings saved.', 'emerge-mail' ), 30 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::SETTINGS_PAGE ) . '#campaigns-settings' );
		exit;
	}

	/**
	 * The contact-side bounce options — rows for the form-table in Emerge
	 * Mail's "Bounces & complaints" section, saved by save_bounce_fields()
	 * with the rest of that form.
	 */
	public static function render_bounce_rows(): void {
		$bounce_delete_user   = '1' === (string) get_option( self::OPTION_BOUNCE_DELETE_USER, '0' );
		$bounce_reassign_user = (int) get_option( self::OPTION_BOUNCE_REASSIGN_USER, 0 );
		$reassign_user_obj    = $bounce_reassign_user > 0 ? get_user_by( 'id', $bounce_reassign_user ) : null;
		$reassign_value       = $reassign_user_obj ? $reassign_user_obj->user_login : '';
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'On a hard bounce', 'emerge-mail' ); ?></th>
			<td>
				<input type="hidden" name="emerge_mail_campaign_bounce_fields" value="1" />
				<label>
					<input type="checkbox" name="bounce_delete_user" value="1" <?php checked( $bounce_delete_user ); ?> />
					<?php esc_html_e( 'Delete the linked WordPress user and reassign this address’s comments', 'emerge-mail' ); ?>
				</label>
				<p class="description">
					<?php esc_html_e( 'When a hard-bounced address maps to a WordPress user, delete that account (administrators and anyone who can manage the site are never deleted; not applied on multisite). Either way, any non-user comments left under the bounced address are reassigned to the user below. The reassign user must be set — otherwise nothing happens.', 'emerge-mail' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="bounce_reassign_user"><?php esc_html_e( 'Reassign content & comments to', 'emerge-mail' ); ?></label>
			</th>
			<td>
				<input type="text" class="regular-text" name="bounce_reassign_user" id="bounce_reassign_user" value="<?php echo esc_attr( $reassign_value ); ?>" placeholder="<?php esc_attr_e( 'username or user ID', 'emerge-mail' ); ?>" />
				<p class="description">
					<?php esc_html_e( 'Enter a username or numeric user ID. The action above reassigns the bounced address’s comments to this user (author name and email derived from them) and makes them the owner of any deleted user’s content. Required for the action above to run.', 'emerge-mail' ); ?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Saves render_bounce_rows()'s fields. The caller has verified the nonce
	 * and capability (Emerge Mail's settings form).
	 */
	public static function save_bounce_fields(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by the caller.
		if ( empty( $_POST['emerge_mail_campaign_bounce_fields'] ) ) {
			return;
		}
		update_option( self::OPTION_BOUNCE_DELETE_USER, isset( $_POST['bounce_delete_user'] ) ? '1' : '0', false );
		// Accept a username/login or a numeric user id; resolve to a real,
		// existing user id. Anything that doesn't resolve clears the setting.
		$reassign_raw = isset( $_POST['bounce_reassign_user'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['bounce_reassign_user'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		update_option( self::OPTION_BOUNCE_REASSIGN_USER, self::resolve_user_id( $reassign_raw ), false );
	}

	/**
	 * Resolve a free-text reference (numeric user id, login, or email) to an
	 * existing user id. Returns 0 when the value is empty or doesn't match a
	 * real user.
	 */
	private static function resolve_user_id( string $value ): int {
		$value = trim( $value );
		if ( '' === $value ) {
			return 0;
		}
		// Numeric → treat as a user id.
		if ( ctype_digit( $value ) ) {
			$user = get_user_by( 'id', (int) $value );
			return $user ? (int) $user->ID : 0;
		}
		// Otherwise try email, then login.
		$user = is_email( $value ) ? get_user_by( 'email', $value ) : false;
		if ( ! $user ) {
			$user = get_user_by( 'login', $value );
		}
		return $user ? (int) $user->ID : 0;
	}

	/**
	 * The Campaigns sections of Emerge Mail's Settings page (Contacts,
	 * Webhook / API) — each saves on its own. Bounce options are part of
	 * Emerge Mail's own "Bounces & complaints" section (render_bounce_rows()).
	 */
	public function render_sections(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		$enabled = self::enabled_sources();
		?>
		<div id="campaigns-settings">
			<?php
			foreach ( array( 'emerge_campaigns_success', 'emerge_campaigns_error' ) as $notice_key ) {
				$notice = get_transient( $notice_key );
				if ( $notice ) {
					delete_transient( $notice_key );
					printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', str_contains( $notice_key, 'error' ) ? 'notice-error' : 'notice-success', esc_html( (string) $notice ) );
				}
			}
			?>

			<form method="post">
				<?php wp_nonce_field( 'emerge_campaigns_settings' ); ?>

				<h2><?php esc_html_e( 'Campaign contacts', 'emerge-mail' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Sources the daily sync job pulls contacts from. Unchecked sources are skipped — existing contacts from a disabled source are kept, but no new contacts are imported from it.', 'emerge-mail' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'Sync from', 'emerge-mail' ); ?></th>
							<td>
								<fieldset>
									<legend class="screen-reader-text"><span><?php esc_html_e( 'Contact sources', 'emerge-mail' ); ?></span></legend>
									<?php
									foreach ( self::available_sources() as $key => $info ) :
										$is_checked   = in_array( $key, $enabled, true );
										$is_available = (bool) $info['available'];
										?>
										<label style="display:block; margin-bottom:6px;">
											<input type="checkbox"
												<?php if ( $is_available ) : ?>name="contact_sources[]"<?php endif; ?>
												value="<?php echo esc_attr( $key ); ?>"
												<?php checked( $is_checked ); ?>
												<?php disabled( ! $is_available ); ?> />
											<?php
											// Preserve the saved-enabled state across saves when the
											// source is currently unavailable (plugin deactivated).
											if ( ! $is_available && $is_checked ) :
												?>
												<input type="hidden" name="contact_sources[]" value="<?php echo esc_attr( $key ); ?>" />
											<?php endif; ?>
											<strong><?php echo esc_html( $info['label'] ); ?></strong>
											<span class="description"> — <?php echo esc_html( $info['description'] ); ?></span>
											<?php if ( ! $is_available && '' !== $info['unavailable_note'] ) : ?>
												<br />
												<em class="description" style="color:#8a6d3b;"><?php echo esc_html( $info['unavailable_note'] ); ?></em>
											<?php endif; ?>
										</label>
									<?php endforeach; ?>
								</fieldset>
							</td>
						</tr>
					</tbody>
				</table>

				<?php $this->render_subscribe_forms_rows(); ?>

				<?php submit_button( __( 'Save campaign settings', 'emerge-mail' ), 'primary', 'emerge_campaigns_save_settings' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * "Subscribe forms": where the site's subscribe forms (block, shortcode,
	 * widget) send signups — an Emerge form (its double opt-in and segment
	 * apply), or contacts here, pushed to Emerge with the "Subscribe form" tag.
	 */
	private function render_subscribe_forms_rows(): void {
		$platform = \Emerge_Mail\Plugin::instance()->platform();
		if ( ! $platform || ! $platform->is_linked() ) {
			return;
		}
		$forms   = $platform->forms();
		$current = (string) get_option( Subscribe_Handler::OPTION_EMERGE_FORM, '' );
		?>
		<h2><?php esc_html_e( 'Subscribe forms', 'emerge-mail' ); ?></h2>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row"><label for="emerge_subscribe_form"><?php esc_html_e( 'Send signups to', 'emerge-mail' ); ?></label></th>
					<td>
						<?php if ( is_wp_error( $forms ) ) : ?>
							<input type="hidden" name="subscribe_form" value="<?php echo esc_attr( $current ); ?>" />
							<p class="description"><?php esc_html_e( 'Couldn’t load your Emerge forms just now — reload to try again.', 'emerge-mail' ); ?></p>
						<?php else : ?>
							<select id="emerge_subscribe_form" name="subscribe_form">
								<option value=""><?php esc_html_e( 'Contacts here (tagged “Subscribe form” in Emerge)', 'emerge-mail' ); ?></option>
								<?php foreach ( $forms as $form ) : ?>
									<option value="<?php echo esc_attr( (string) $form['id'] ); ?>" <?php selected( $current, (string) $form['id'] ); ?>>
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: Emerge form name, 2: "double opt-in" or "single opt-in", 3: segment */
												__( 'Emerge form: %1$s (%2$s%3$s)', 'emerge-mail' ),
												(string) $form['name'],
												empty( $form['doubleOptIn'] ) ? __( 'single opt-in', 'emerge-mail' ) : __( 'double opt-in', 'emerge-mail' ),
												empty( $form['segment'] ) ? '' : ' → ' . (string) $form['segment']
											)
										);
										?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">
								<?php
								printf(
									/* translators: %s: link to Forms in Emerge */
									esc_html__( 'Your subscribe block, shortcode and widget keep their look; with an Emerge form chosen, each signup goes to it — its confirmation email (double opt-in) and segment apply, and the contact lives in Emerge. %s', 'emerge-mail' ),
									'<a href="' . esc_url( $platform->app_url() . '/dashboard/contacts?tab=forms' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Manage forms in Emerge', 'emerge-mail' ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL and label escaped inline.
								);
								?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}
}
