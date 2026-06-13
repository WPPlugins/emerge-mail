<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

class Admin {

	public const PAGE_SLUG          = 'emerge-mail';
	public const PAGE_SLUG_CONTROLS = 'emerge-mail-controls';
	public const PAGE_SLUG_LOG      = 'emerge-mail-log';
	public const SCREEN_ID          = 'toplevel_page_emerge-mail';
	public const RECENT_ERROR       = 24 * HOUR_IN_SECONDS;

	public function __construct(
		private readonly Settings $settings,
		private readonly Connection_Store $connections,
		private readonly OAuth_Client $oauth,
		private readonly Orchestrator $orchestrator,
		private readonly Log_Store $log_store,
	) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'admin_notices', array( $this, 'failure_notice' ) );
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
			__( 'Connections', 'emerge-mail' ),
			__( 'Connections', 'emerge-mail' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Email Controls', 'emerge-mail' ),
			__( 'Email Controls', 'emerge-mail' ),
			'manage_options',
			self::PAGE_SLUG_CONTROLS,
			array( $this, 'render_email_controls' )
		);
		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Activity Log', 'emerge-mail' ),
			__( 'Activity Log', 'emerge-mail' ),
			'manage_options',
			self::PAGE_SLUG_LOG,
			array( $this, 'render_log' )
		);
	}

	public function handle_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Scope to our own admin pages so we don't fire on POSTs/GETs from
		// unrelated plugin admin screens.
		if ( ! isset( $_GET['page'] ) || ! str_starts_with( (string) wp_unslash( $_GET['page'] ), 'emerge-mail' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( isset( $_POST['emerge_mail_save_settings'] ) ) {
			check_admin_referer( 'emerge_mail_settings' );

			$primary_id = isset( $_POST['emerge_primary_id'] )
				? sanitize_text_field( wp_unslash( $_POST['emerge_primary_id'] ) )
				: '';
			if ( '' !== $primary_id ) {
				$this->connections->set_primary( $primary_id );
			}

			if ( isset( $_POST['emerge_from_email'] ) && is_array( $_POST['emerge_from_email'] ) ) {
				$from_raw    = map_deep( wp_unslash( $_POST['emerge_from_email'] ), 'sanitize_text_field' );
				$from_emails = array();
				foreach ( (array) $from_raw as $id => $val ) {
					$from_emails[ sanitize_text_field( (string) $id ) ] = (string) $val;
				}
				$this->connections->set_from_emails( $from_emails );
			}

			$from_name = isset( $_POST['emerge_from_name'] )
				? sanitize_text_field( wp_unslash( $_POST['emerge_from_name'] ) )
				: '';

			$this->settings->update(
				array(
					'throttle_bulk'  => ! empty( $_POST['emerge_throttle_bulk'] ),
					'ignore_from'    => ! empty( $_POST['emerge_ignore_from'] ),
					'reply_to_admin' => ! empty( $_POST['emerge_reply_to_admin'] ),
					'from_name'      => $from_name,
				)
			);

			wp_safe_redirect( add_query_arg( 'updated', '1', menu_page_url( self::PAGE_SLUG, false ) ) );
			exit;
		}

		if ( isset( $_GET['emerge_mail_disconnect'] ) ) { // phpcs:ignore
			$id = sanitize_text_field( wp_unslash( $_GET['emerge_mail_disconnect'] ) );
			check_admin_referer( 'emerge_mail_disconnect_' . $id );
			$this->connections->delete( $id );
			set_transient( 'emerge_admin_success', __( 'Connection removed.', 'emerge-mail' ), 30 );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		if ( isset( $_POST['emerge_mail_save_email_controls'] ) ) {
			check_admin_referer( 'emerge_mail_email_controls' );
			$raw = isset( $_POST['emerge_suppress'] ) && is_array( $_POST['emerge_suppress'] )
				? array_map( 'strval', wp_unslash( $_POST['emerge_suppress'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated against allowlist in Settings::update().
				: array();
			$this->settings->update( array( 'suppressions' => (array) $raw ) );
			set_transient( 'emerge_admin_success', __( 'Email controls updated.', 'emerge-mail' ), 30 );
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
						'emerge_admin_success',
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
		}

		if ( isset( $_GET['emerge_mail_test_send'] ) ) { // phpcs:ignore
			$id = sanitize_text_field( wp_unslash( $_GET['emerge_mail_test_send'] ) );
			check_admin_referer( 'emerge_mail_test_send_' . $id );

			$to     = sanitize_email( (string) get_option( 'admin_email' ) );
			$result = '' !== $to
				? $this->orchestrator->send_test( $id, $to )
				: new \WP_Error( 'emerge_no_admin_email', __( 'Set an Administration Email Address in WordPress settings first.', 'emerge-mail' ) );

			if ( is_wp_error( $result ) ) {
				set_transient(
					'emerge_admin_error',
					sprintf(
						/* translators: %s: error message */
						__( 'Test email failed: %s', 'emerge-mail' ),
						$result->get_error_message()
					),
					30
				);
			} else {
				set_transient(
					'emerge_admin_success',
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

		foreach ( array( 'emerge_admin_error', 'emerge_admin_success' ) as $key ) {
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
			$bad[] = sprintf(
				'%s (%s)',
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

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$throttle_bulk  = $this->settings->is_throttle_enabled();
		$ignore_from    = $this->settings->is_ignore_from_enabled();
		$reply_to_admin = $this->settings->is_reply_to_admin_enabled();
		$from_name      = $this->settings->get_from_name();
		$site_name      = trim( (string) get_bloginfo( 'name' ) );
		$connections    = $this->connections->all();
		$gmail_url      = $this->oauth->authorize_url( 'gmail' );
		$ms_url         = $this->oauth->authorize_url( 'microsoft' );

		include EMERGE_MAIL_PATH . 'admin/views/settings.php';
	}

	public function render_email_controls(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$enabled_keys = $this->settings->get_suppressions();
		include EMERGE_MAIL_PATH . 'admin/views/email-controls.php';
	}

	public function render_log(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$list_table = new Log_List_Table( $this->log_store );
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
