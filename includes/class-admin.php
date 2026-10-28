<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

class Admin {

	public const PAGE_SLUG          = 'emerge-mail';
	public const PAGE_SLUG_CONTROLS = 'emerge-mail-controls';
	public const PAGE_SLUG_LOG      = 'emerge-mail-log';
	public const SCREEN_ID          = 'toplevel_page_emerge-mail';
	public const RECENT_ERROR       = 24 * HOUR_IN_SECONDS;

	/**
	 * Per-user flag set when the "Connect Emerge" Dashboard nudge is
	 * dismissed. Dismissal is permanent (per user) — a soft tip shouldn't nag
	 * on a schedule.
	 */
	private const NUDGE_DISMISSED_META = 'emerge_mail_connect_nudge_dismissed';

	public function __construct(
		private readonly Settings $settings,
		private readonly Connection_Store $connections,
		private readonly OAuth_Client $oauth,
		private readonly Orchestrator $orchestrator,
		private readonly Log_Store $log_store,
		private readonly Platform $platform,
	) {}

	public function register(): void {
		// Priorities place the campaigns module's screens (Contacts…
		// Newsletters, admin_menu 10–15) between Senders and Activity Log.
		add_action( 'admin_menu', array( $this, 'add_menu' ), 9 );
		add_action( 'admin_menu', array( $this, 'add_menu_tail' ), 18 );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'admin_notices', array( $this, 'failure_notice' ) );
		add_action( 'admin_notices', array( $this, 'connect_nudge_notice' ) );
		add_action( 'admin_notices', array( $this, 'campaigns_switch_notice' ) );
		add_action( 'admin_post_emerge_mail_campaigns_toggle', array( $this, 'handle_campaigns_toggle' ) );
		add_action( 'wp_ajax_emerge_mail_dismiss_connect_nudge', array( $this, 'ajax_dismiss_connect_nudge' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter(
			'plugin_action_links_' . plugin_basename( EMERGE_MAIL_FILE ),
			array( $this, 'add_settings_action_link' )
		);
	}

	/**
	 * Enqueue admin CSS/JS. Loaded on our own settings pages and on the
	 * Plugins screen (the latter so the Deactivate-link confirm prompt works).
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		$on_emerge_screen = $this->is_emerge_screen( $hook_suffix );
		$on_plugins_page  = 'plugins.php' === $hook_suffix;

		if ( ! $on_emerge_screen && ! $on_plugins_page ) {
			return;
		}

		if ( $on_emerge_screen ) {
			wp_enqueue_style(
				'emerge-mail-admin',
				EMERGE_MAIL_URL . 'admin/assets/admin.css',
				array(),
				EMERGE_MAIL_VERSION
			);
		}

		wp_enqueue_script(
			'emerge-mail-admin',
			EMERGE_MAIL_URL . 'admin/assets/admin.js',
			array(),
			EMERGE_MAIL_VERSION,
			true
		);

		wp_localize_script(
			'emerge-mail-admin',
			'emergeMailAdmin',
			array(
				'basename'          => plugin_basename( EMERGE_MAIL_FILE ),
				'deactivateMessage' => __( "Deactivate Emerge Mail?\n\nwp_mail will revert to WordPress's default delivery. Your connected mailboxes are kept and will be used again if you reactivate the plugin.", 'emerge-mail' ),
			)
		);
	}

	/**
	 * Inject a "Settings" link at the front of our plugin row's action links
	 * on the Plugins screen.
	 *
	 * @param array<int|string, string> $links
	 * @return array<int|string, string>
	 */
	public function add_settings_action_link( array $links ): array {
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ),
			esc_html__( 'Settings', 'emerge-mail' )
		);
		array_unshift( $links, $settings );
		return $links;
	}

	public function add_menu(): void {
		add_menu_page(
			__( 'Emerge Mail', 'emerge-mail' ),
			__( 'Emerge Mail', 'emerge-mail' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-email-alt',
			85.1
		);
		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Senders', 'emerge-mail' ),
			__( 'Senders', 'emerge-mail' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/** Activity Log and Settings close the menu, after any module screens. */
	public function add_menu_tail(): void {
		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Activity Log', 'emerge-mail' ),
			__( 'Activity Log', 'emerge-mail' ),
			'manage_options',
			self::PAGE_SLUG_LOG,
			array( $this, 'render_log' )
		);
		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Settings', 'emerge-mail' ),
			__( 'Settings', 'emerge-mail' ),
			'manage_options',
			self::PAGE_SLUG_CONTROLS,
			array( $this, 'render_email_controls' )
		);
	}

	public function handle_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Scope to our own admin pages so we don't fire on POSTs/GETs from
		// unrelated plugin admin screens.
		if ( ! isset( $_GET['page'] ) || ! str_starts_with( sanitize_text_field( wp_unslash( $_GET['page'] ) ), 'emerge-mail' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( isset( $_POST['emerge_mail_save_settings'] ) ) {
			check_admin_referer( 'emerge_mail_settings' );

			// The connections table (and so its Enabled boxes) is only on the
			// form when Emerge isn't connected — don't read its absence as
			// "disable everything".
			if ( ! empty( $_POST['emerge_mail_connections_form'] ) ) {
				$enabled_ids = isset( $_POST['emerge_enabled'] ) && is_array( $_POST['emerge_enabled'] )
					? array_map( 'sanitize_text_field', wp_unslash( $_POST['emerge_enabled'] ) )
					: array();
				$this->connections->set_enabled( $enabled_ids );
			}

			if ( isset( $_POST['emerge_from_email'] ) && is_array( $_POST['emerge_from_email'] ) ) {
				$from_raw    = map_deep( wp_unslash( $_POST['emerge_from_email'] ), 'sanitize_text_field' );
				$from_emails = array();
				foreach ( (array) $from_raw as $id => $val ) {
					$from_emails[ sanitize_text_field( (string) $id ) ] = (string) $val;
				}
				$this->connections->set_from_emails( $from_emails );
			}

			if ( isset( $_POST['emerge_label'] ) && is_array( $_POST['emerge_label'] ) ) {
				$label_raw = map_deep( wp_unslash( $_POST['emerge_label'] ), 'sanitize_text_field' );
				$labels    = array();
				foreach ( (array) $label_raw as $id => $val ) {
					$labels[ sanitize_text_field( (string) $id ) ] = (string) $val;
				}
				$this->connections->set_labels( $labels );
			}

			$from_name = isset( $_POST['emerge_from_name'] )
				? sanitize_text_field( wp_unslash( $_POST['emerge_from_name'] ) )
				: '';

			$settings = array(
				'ignore_from'    => ! empty( $_POST['emerge_ignore_from'] ),
				'reply_to_admin' => ! empty( $_POST['emerge_reply_to_admin'] ),
				'from_name'      => $from_name,
			);
			// With Emerge connected, rotation is set in Emerge and the Throttle
			// field isn't shown — keep the saved preference as it is.
			if ( ! $this->platform->is_linked() ) {
				$settings['throttle_bulk'] = ! empty( $_POST['emerge_throttle_bulk'] );
				$settings['throttle_mode'] = isset( $_POST['emerge_throttle_mode'] )
					? sanitize_key( wp_unslash( $_POST['emerge_throttle_mode'] ) )
					: Settings::THROTTLE_MODE_ALWAYS;
			}
			$this->settings->update( $settings );

			wp_safe_redirect( add_query_arg( 'updated', '1', menu_page_url( self::PAGE_SLUG, false ) ) );
			exit;
		}

		if ( isset( $_GET['emerge_mail_platform_disconnect'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified just below.
			check_admin_referer( 'emerge_mail_platform_disconnect' );
			$this->platform->disconnect();
			set_transient(
				'emerge_mail_admin_success',
				empty( $this->connections->all() )
					? __( 'Disconnected from Emerge. Your site’s email now uses WordPress’s default mail delivery.', 'emerge-mail' )
					: __( 'Disconnected from Emerge. Your site’s email now uses the connections below.', 'emerge-mail' ),
				30
			);
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		if ( isset( $_GET['emerge_mail_platform_refresh'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified just below.
			check_admin_referer( 'emerge_mail_platform_refresh' );
			$this->platform->account( true );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		if ( isset( $_GET['emerge_mail_disconnect'] ) ) { // phpcs:ignore
			$id = sanitize_text_field( wp_unslash( $_GET['emerge_mail_disconnect'] ) );
			check_admin_referer( 'emerge_mail_disconnect_' . $id );
			$this->connections->delete( $id );
			set_transient( 'emerge_mail_admin_success', __( 'Connection removed.', 'emerge-mail' ), 30 );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		if ( isset( $_GET['emerge_mail_recheck'] ) ) { // phpcs:ignore
			$id = sanitize_text_field( wp_unslash( $_GET['emerge_mail_recheck'] ) );
			check_admin_referer( 'emerge_mail_recheck_' . $id );
			$this->handle_recheck( $id );
			// handle_recheck() always exits via redirect.
		}

		if ( isset( $_POST['emerge_mail_save_email_controls'] ) ) {
			check_admin_referer( 'emerge_mail_email_controls' );
			$raw = isset( $_POST['emerge_suppress'] ) && is_array( $_POST['emerge_suppress'] )
				? array_map( 'strval', wp_unslash( $_POST['emerge_suppress'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated against allowlist in Settings::update().
				: array();
			$update = array( 'suppressions' => (array) $raw );
			// The undeliverable-addresses box is only on the form while the
			// site isn't connected to Emerge — keep its value otherwise.
			if ( ! empty( $_POST['emerge_mail_suppress_bounced_field'] ) ) {
				$update['suppress_bounced'] = ! empty( $_POST['emerge_mail_suppress_bounced'] );
			}
			$this->settings->update( $update );
			// The contacts' bounce options (newsletters module) share the
			// "Bounces & complaints" section and this form.
			if ( Campaigns_Module::is_loaded() && class_exists( '\\Emerge\\Campaigns\\Admin\\Settings_Screen' ) ) {
				\Emerge\Campaigns\Admin\Settings_Screen::save_bounce_fields();
			}
			set_transient( 'emerge_mail_admin_success', __( 'Email settings updated.', 'emerge-mail' ), 30 );
			wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'admin.php?page=' . self::PAGE_SLUG_CONTROLS ) ) );
			exit;
		}

		if ( isset( $_GET['page'] ) && self::PAGE_SLUG_LOG === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$bulk_action = '';
			foreach ( array( 'action', 'action2' ) as $param ) {
				if ( ! isset( $_REQUEST[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					continue;
				}
				$candidate = sanitize_key( wp_unslash( $_REQUEST[ $param ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( '' === $candidate || '-1' === $candidate ) {
					continue;
				}
				$bulk_action = $candidate;
				break;
			}
			if ( 'delete' === $bulk_action ) {
				check_admin_referer( 'bulk-emerge_log_entries' );
				$ids = isset( $_REQUEST['entry'] ) && is_array( $_REQUEST['entry'] )
					? array_map( 'absint', wp_unslash( $_REQUEST['entry'] ) )
					: array();
				if ( ! empty( $ids ) ) {
					$deleted = $this->log_store->delete_many( $ids );
					set_transient(
						'emerge_mail_admin_success',
						sprintf(
							/* translators: %d: number of log entries deleted */
							_n( '%d log entry deleted.', '%d log entries deleted.', $deleted, 'emerge-mail' ),
							$deleted
						),
						30
					);
				}
				wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG_LOG ) );
				exit;
			}

			if ( isset( $_GET['emerge_mail_unmark'] ) ) {
				$id = absint( wp_unslash( $_GET['emerge_mail_unmark'] ) );
				check_admin_referer( 'emerge_mail_unmark_' . $id );

				$row      = $this->log_store->find_by_id( $id );
				$email    = is_array( $row ) ? (string) ( $row['to_email'] ?? '' ) : '';
				$is_promo = is_array( $row ) && Send_Event_Types::BOUNCE_HARD_REPEATED_SOFT === (string) ( $row['type'] ?? '' );

				if ( $is_promo && '' !== $email ) {
					$this->log_store->reset_soft_promotion( $email );
					set_transient(
						'emerge_mail_admin_success',
						sprintf(
							/* translators: %s: recipient email address */
							__( 'Reset the bounce promotion for %s — sending to this address is allowed again.', 'emerge-mail' ),
							$email
						),
						30
					);
				} else {
					set_transient( 'emerge_mail_admin_error', __( 'That bounce entry could not be reset.', 'emerge-mail' ), 30 );
				}

				wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG_LOG ) );
				exit;
			}
		}

		if ( isset( $_GET['emerge_mail_test_send'] ) ) { // phpcs:ignore
			$id = sanitize_text_field( wp_unslash( $_GET['emerge_mail_test_send'] ) );
			check_admin_referer( 'emerge_mail_test_send_' . $id );

			$to = sanitize_email( (string) get_option( 'admin_email' ) );
			if ( '' === $to ) {
				$result = new \WP_Error( 'emerge_no_admin_email', __( 'Set an Administration Email Address in WordPress settings first.', 'emerge-mail' ) );
			} elseif ( Platform::CONNECTION_ID === $id ) {
				$result = $this->platform->send( Orchestrator::test_message( $to, __( 'your Emerge senders', 'emerge-mail' ) ) );
			} elseif ( str_starts_with( $id, Platform::CONNECTION_ID . ':' ) ) {
				// One Emerge sender (the Senders table's row button).
				$result = $this->platform->test_sender( substr( $id, strlen( Platform::CONNECTION_ID ) + 1 ), $to );
			} else {
				$result = $this->orchestrator->send_test( $id, $to );
			}

			if ( is_wp_error( $result ) ) {
				set_transient(
					'emerge_mail_admin_error',
					sprintf(
						/* translators: %s: error message */
						__( 'Test email failed: %s', 'emerge-mail' ),
						$result->get_error_message()
					),
					30
				);
			} else {
				set_transient(
					'emerge_mail_admin_success',
					sprintf(
						/* translators: %s: recipient email address */
						__( 'Test email sent to %s.', 'emerge-mail' ),
						$to
					),
					30
				);
			}

			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}
	}

	public function notices(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! $this->is_emerge_screen( $screen->id ) ) {
			return;
		}

		foreach ( array( 'emerge_mail_admin_error', 'emerge_mail_admin_success' ) as $key ) {
			$msg = get_transient( $key );
			if ( ! $msg ) {
				continue;
			}
			delete_transient( $key );
			$class = str_contains( $key, 'error' ) ? 'notice-error' : 'notice-success';
			printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', esc_attr( $class ), esc_html( (string) $msg ) );
		}
	}

	/**
	 * Handle a "Connect" form submission for any of the API-key providers.
	 * Pulls the provider id from $_POST, sanitizes each credential field
	 * according to its shape, then runs the provider's `validate()` against
	 * the supplied credentials before persisting. A failed validation
	 * surfaces the provider's own error message inline and leaves the
	 * connection unsaved — same UX as a rejected OAuth flow.
	 *
	 * Always exits via wp_safe_redirect; never returns.
	 */
	/**
	 * Re-validate a connection's stored credentials and, if they check out,
	 * lift it back to active. Lets an operator clear a sticky "Expired" state
	 * without re-pasting an unchanged key — handy when the failure was external
	 * (e.g. a provider IP allowlist) and has since been fixed. OAuth providers
	 * reconnect through their own sign-in flow, so this is credential-based
	 * providers only.
	 */
	private function handle_recheck( string $id ): void {
		$connection = $this->connections->get( $id );
		if ( ! $connection ) {
			set_transient( 'emerge_mail_admin_error', __( 'Connection not found.', 'emerge-mail' ), 30 );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		$provider = (string) ( $connection['provider'] ?? '' );
		if ( 'oauth' === \Emerge_Mail\Providers\Provider_Factory::auth_type( $provider ) ) {
			set_transient( 'emerge_mail_admin_error', __( 'Use Reconnect to sign in again for this provider.', 'emerge-mail' ), 30 );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		$factory      = new \Emerge_Mail\Providers\Provider_Factory( $this->settings, $this->oauth );
		$provider_obj = $factory->make( $provider );
		if ( null === $provider_obj ) {
			set_transient( 'emerge_mail_admin_error', __( 'Provider not available.', 'emerge-mail' ), 30 );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		$result = $provider_obj->validate( $connection );
		if ( is_wp_error( $result ) ) {
			// Refresh the recorded error so the row reflects the latest probe,
			// and leave the status as-is (still expired).
			$this->connections->set_error( $id, $result->get_error_message() );
			set_transient(
				'emerge_mail_admin_error',
				sprintf(
					/* translators: %s: provider-specific validation error */
					__( 'Key check failed: %s', 'emerge-mail' ),
					$result->get_error_message()
				),
				30
			);
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		$this->connections->set_status( $id, 'active' );
		$this->connections->clear_error( $id );
		set_transient( 'emerge_mail_admin_success', __( 'Connection re-checked and reactivated.', 'emerge-mail' ), 30 );
		wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
		exit;
	}

	/**
	 * Persistent top-of-screen warning when a connection has failed recently.
	 * Suppressed on the Emerge Mail settings page itself (the table there
	 * already shows the same info per row).
	 */
	public function failure_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Limit the notice to WordPress's canonical "needs your attention"
		// surfaces — the dashboard page. On Emerge Mail's
		// own pages the failure is already visible inline in the connections
		// table, so a duplicate banner is redundant. Showing it everywhere
		// (the previous default) leaked into other plugins' admin screens,
		// which breaks the boundary that those plugins should be independent
		// of Emerge Mail.
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard' ), true ) ) {
			return;
		}

		$cutoff = time() - self::RECENT_ERROR;
		$bad    = array();
		foreach ( $this->connections->all() as $conn ) {
			if ( (int) ( $conn['last_error_at'] ?? 0 ) < $cutoff ) {
				continue;
			}
			if ( '' === (string) ( $conn['last_error'] ?? '' ) ) {
				continue;
			}
			// Several connections can share the same email (e.g. a Gmail OAuth
			// mailbox and a Brevo API key both sending as the same address), so
			// lead with the provider and auth type to disambiguate which one
			// actually failed.
			$provider = (string) ( $conn['provider'] ?? '' );
			$bad[]    = sprintf(
				'%s (%s) %s (%s)',
				esc_html( \Emerge_Mail\Providers\Provider_Factory::display_name( $provider ) ),
				esc_html( \Emerge_Mail\Providers\Provider_Factory::auth_type_label( $provider ) ),
				esc_html( (string) ( $conn['email'] ?? '' ) ),
				esc_html( (string) $conn['last_error'] )
			);
		}
		if ( empty( $bad ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
			esc_html__( 'Emerge Mail:', 'emerge-mail' ),
			wp_kses( implode( ' · ', $bad ), array() ),
			esc_url( menu_page_url( self::PAGE_SLUG, false ) ),
			esc_html__( 'Open settings', 'emerge-mail' )
		);
	}

	/**
	 * Nudge to connect Emerge, on the Dashboard only (Emerge Mail's own
	 * screens lead with the Emerge card already), until the site is
	 * connected: dismissible on a fresh site, a standing warning on one
	 * still sending through direct connections.
	 */
	public function connect_nudge_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || $this->platform->is_linked() ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'dashboard' !== $screen->id ) {
			return;
		}
		// Sites still on direct connections get a warning that stays until
		// they connect: 2.1 removes those connections.
		if ( ! empty( $this->connections->all() ) ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong><br />%s</p><p><a href="%s" class="button button-primary">%s</a></p></div>',
				esc_html__( 'Emerge Mail: direct email connections end in version 2.1', 'emerge-mail' ),
				esc_html__( 'Your site’s email sends through connections set up in Emerge Mail, which the next version removes — after that it would fall back to WordPress’s default mail. Connect a free Emerge account (up to 300 emails a day) and add the same accounts as senders there.', 'emerge-mail' ),
				esc_url( menu_page_url( self::PAGE_SLUG, false ) ),
				esc_html__( 'Connect Emerge', 'emerge-mail' )
			);
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::NUDGE_DISMISSED_META, true ) ) {
			return;
		}

		$nonce = wp_create_nonce( 'emerge_mail_dismiss_nudge' );
		?>
		<div class="notice notice-info is-dismissible" data-emerge-nudge="1">
			<p>
				<strong><?php esc_html_e( 'Emerge Mail: connect a free Emerge account', 'emerge-mail' ); ?></strong><br />
				<?php esc_html_e( 'Send your site’s email through Emerge — up to 300 emails a day free, with bounces, unsubscribes and newsletters handled for you. If Emerge can’t send an email, your site’s current mail delivery takes over.', 'emerge-mail' ); ?>
			</p>
			<p>
				<a href="<?php echo esc_url( menu_page_url( self::PAGE_SLUG, false ) ); ?>" class="button button-primary">
					<?php esc_html_e( 'Connect Emerge', 'emerge-mail' ); ?>
				</a>
			</p>
		</div>
		<script>
		( function () {
			var notice = document.querySelector( '.notice[data-emerge-nudge]' );
			if ( ! notice ) { return; }
			// Persist the dismissal when the core X (added by common.js to
			// is-dismissible notices) is clicked. `ajaxurl` is a wp-admin global
			// available on every admin screen, so this works on the Dashboard too.
			notice.addEventListener( 'click', function ( e ) {
				if ( ! e.target || ! e.target.classList.contains( 'notice-dismiss' ) ) { return; }
				var body = new window.URLSearchParams();
				body.set( 'action', 'emerge_mail_dismiss_connect_nudge' );
				body.set( '_wpnonce', '<?php echo esc_js( $nonce ); ?>' );
				window.fetch( window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } );
			} );
		} )();
		</script>
		<?php
	}

	/**
	 * AJAX: record that the current user dismissed the connect nudge.
	 */
	public function ajax_dismiss_connect_nudge(): void {
		check_ajax_referer( 'emerge_mail_dismiss_nudge' );
		if ( current_user_can( 'manage_options' ) ) {
			update_user_meta( get_current_user_id(), self::NUDGE_DISMISSED_META, 1 );
		}
		wp_send_json_success();
	}

	/**
	 * While the separate Emerge Campaigns plugin is installed and the
	 * campaigns module isn't on, offer the switch — on the Dashboard, the
	 * Plugins screen, and both plugins' own screens.
	 */
	public function campaigns_switch_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Not switched yet — or switched, and the old plugin was turned back
		// on (the module then stays off: only one of them may run).
		$reactivated = Campaigns_Module::is_enabled() && Campaigns_Module::legacy_active();
		$linked      = $this->platform->is_linked();
		if ( ! $reactivated && ( Campaigns_Module::is_enabled() || ! Campaigns_Module::legacy_installed() ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! (
			in_array( $screen->id, array( 'dashboard', 'plugins' ), true )
			|| $this->is_emerge_screen( $screen->id )
			|| str_contains( $screen->id, 'emerge-campaigns' )
		) ) {
			return;
		}
		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'Emerge Campaigns is now part of Emerge Mail', 'emerge-mail' ); ?></strong><br />
				<?php
				echo $reactivated
					? esc_html__( 'The Emerge Campaigns plugin is active again, so Emerge Mail’s Campaigns are paused — only one of them can run. Deactivate it to carry on with your contacts and campaigns in Emerge Mail.', 'emerge-mail' )
					: ( $linked
						? esc_html__( 'Switch to move your contacts, segments, templates, campaigns and automations into Emerge Mail. Emerge Campaigns is deactivated as part of the switch; your subscribe forms, blocks and the links in emails you’ve already sent keep working. Afterwards you can delete the Emerge Campaigns plugin.', 'emerge-mail' )
						: esc_html__( 'Campaigns now send through Emerge. Connect a free Emerge account, then switch: your contacts, segments, templates, campaigns and automations move into Emerge Mail, and your subscribe forms, blocks and the links in emails you’ve already sent keep working.', 'emerge-mail' ) );
				?>
			</p>
			<?php if ( ! $reactivated && ! $linked ) : ?>
				<p><a class="button button-primary" href="<?php echo esc_url( menu_page_url( self::PAGE_SLUG, false ) ); ?>"><?php esc_html_e( 'Connect Emerge', 'emerge-mail' ); ?></a></p>
			<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'emerge_mail_campaigns_toggle' ); ?>
				<input type="hidden" name="action" value="emerge_mail_campaigns_toggle" />
				<input type="hidden" name="mode" value="enable" />
				<p><button type="submit" class="button button-primary"><?php echo $reactivated ? esc_html__( 'Deactivate Emerge Campaigns', 'emerge-mail' ) : esc_html__( 'Switch to Emerge Mail', 'emerge-mail' ); ?></button></p>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Turns the campaigns module on (taking over from Emerge Campaigns if it's
	 * there — see Campaigns_Module) or off, from the switch notice or Email
	 * Settings.
	 */
	public function handle_campaigns_toggle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'emerge-mail' ) );
		}
		check_admin_referer( 'emerge_mail_campaigns_toggle' );
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';

		if ( 'enable' === $mode && ! $this->platform->is_linked() ) {
			set_transient( 'emerge_mail_admin_error', __( 'Connect Emerge first — newsletters and campaigns send through it.', 'emerge-mail' ), 30 );
		} elseif ( 'enable' === $mode ) {
			$had_legacy = Campaigns_Module::legacy_installed() || Campaigns_Module::has_legacy_tables();
			Campaigns_Module::enable();
			set_transient(
				'emerge_mail_admin_success',
				$had_legacy
					? __( 'Switched: your Emerge Campaigns contacts, templates and campaigns are now in Emerge Mail — Contacts, Templates, Broadcasts and Newsletters are in the Emerge Mail menu. You can delete the Emerge Campaigns plugin.', 'emerge-mail' )
					: __( 'Newsletters & campaigns are on — Contacts, Templates, Broadcasts and Newsletters are now in the Emerge Mail menu.', 'emerge-mail' ),
				30
			);
		} elseif ( 'disable' === $mode ) {
			Campaigns_Module::disable();
			set_transient( 'emerge_mail_admin_success', __( 'Newsletters & campaigns are off. Your contacts and campaigns are kept for when you turn them back on.', 'emerge-mail' ), 30 );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG_CONTROLS ) );
		exit;
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$throttle_bulk    = $this->settings->is_throttle_enabled();
		$throttle_mode    = $this->settings->get_throttle_mode();
		$ignore_from      = $this->settings->is_ignore_from_enabled();
		$reply_to_admin   = $this->settings->is_reply_to_admin_enabled();
		$from_name        = $this->settings->get_from_name();
		$site_name        = trim( (string) get_bloginfo( 'name' ) );
		$connections      = $this->connections->all();
		// Each provider gets two URLs: the no-popup variant is the
		// fallback href on the link element (used if JS is disabled or
		// the browser blocks the popup). The popup variant carries the
		// `emerge_mail_popup=1` flag so the callback renders the
		// self-closing completion page when JS opens it via window.open.
		$gmail_url        = $this->oauth->authorize_url( 'gmail' );
		$gmail_popup_url  = $this->oauth->authorize_url( 'gmail', true );
		$ms_url           = $this->oauth->authorize_url( 'microsoft' );
		$ms_popup_url     = $this->oauth->authorize_url( 'microsoft', true );
		$platform_linked  = $this->platform->is_linked();
		$platform_account = $platform_linked ? $this->platform->account() : null;
		$platform_app_url = $this->platform->app_url();
		$platform_connect_url       = $platform_linked ? '' : $this->platform->connect_url();
		$platform_connect_popup_url = $platform_linked ? '' : $this->platform->connect_url( true );

		include EMERGE_MAIL_PATH . 'admin/views/settings.php';
	}

	public function render_email_controls(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$enabled_keys           = $this->settings->get_suppressions();
		$platform_linked        = $this->platform->is_linked();
		$emerge_suppress_bounced = $this->settings->is_bounce_suppression_enabled();
		// Bounces only arrive from Emerge or a direct connection made before
		// 2.0 — with neither, the section has nothing to report or guard.
		$emerge_show_bounces    = $platform_linked || ! empty( $this->connections->all() );

		include EMERGE_MAIL_PATH . 'admin/views/email-controls.php';
	}

	public function render_log(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$list_table = new Log_List_Table( $this->log_store );
		// Filtered to this site's own email.
		$messages_url = '';
		if ( $this->platform->is_linked() ) {
			$account      = $this->platform->account();
			$site_url     = is_array( $account ) ? (string) ( $account['site']['url'] ?? '' ) : '';
			$messages_url = $this->platform->app_url() . '/dashboard/messages' . ( '' !== $site_url ? '?source=' . rawurlencode( $site_url ) : '' );
		}
		include EMERGE_MAIL_PATH . 'admin/views/event-log.php';
	}

	private function is_emerge_screen( string $screen_id ): bool {
		return in_array(
			$screen_id,
			array(
				self::SCREEN_ID,
				'emerge-mail_page_' . self::PAGE_SLUG_CONTROLS,
				'emerge-mail_page_' . self::PAGE_SLUG_LOG,
			),
			true
		);
	}
}
