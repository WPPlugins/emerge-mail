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
	 * Per-user flag set when the Emerge Campaigns cross-promo banner is
	 * dismissed. Dismissal is permanent (per user) — a soft companion-plugin
	 * tip shouldn't nag on a schedule.
	 */
	private const PROMO_DISMISSED_META = 'emerge_mail_campaigns_promo_dismissed';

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
		add_action( 'admin_notices', array( $this, 'campaigns_promo_notice' ) );
		add_action( 'wp_ajax_emerge_mail_dismiss_campaigns_promo', array( $this, 'ajax_dismiss_campaigns_promo' ) );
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
				// OAuth popup-bridge completion (see admin.js): the proxy posts
				// { code, state } from its own origin; we complete via admin-ajax.
				'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
				'oauthNonce'        => wp_create_nonce( 'emerge_mail_oauth' ),
				'oauthProxyOrigin'  => $this->oauth->proxy_origin(),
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
			__( 'Email Settings', 'emerge-mail' ),
			__( 'Email Settings', 'emerge-mail' ),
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
		if ( ! isset( $_GET['page'] ) || ! str_starts_with( sanitize_text_field( wp_unslash( $_GET['page'] ) ), 'emerge-mail' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( isset( $_POST['emerge_mail_save_settings'] ) ) {
			check_admin_referer( 'emerge_mail_settings' );

			$enabled_ids = isset( $_POST['emerge_enabled'] ) && is_array( $_POST['emerge_enabled'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['emerge_enabled'] ) )
				: array();
			$this->connections->set_enabled( $enabled_ids );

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

		if ( isset( $_POST['emerge_mail_connect_api_key'] ) ) {
			check_admin_referer( 'emerge_mail_connect_api_key' );
			$this->handle_connect_api_key();
			// handle_connect_api_key() always exits via redirect.
		}

		if ( isset( $_POST['emerge_mail_save_email_controls'] ) ) {
			check_admin_referer( 'emerge_mail_email_controls' );
			$raw = isset( $_POST['emerge_suppress'] ) && is_array( $_POST['emerge_suppress'] )
				? array_map( 'strval', wp_unslash( $_POST['emerge_suppress'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated against allowlist in Settings::update().
				: array();
			$this->settings->update(
				array(
					'suppressions'     => (array) $raw,
					'suppress_bounced' => ! empty( $_POST['emerge_mail_suppress_bounced'] ),
				)
			);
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

			$to     = sanitize_email( (string) get_option( 'admin_email' ) );
			$result = '' !== $to
				? $this->orchestrator->send_test( $id, $to )
				: new \WP_Error( 'emerge_no_admin_email', __( 'Set an Administration Email Address in WordPress settings first.', 'emerge-mail' ) );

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

	private function handle_connect_api_key(): void {
		// Nonce verified by the caller (check_admin_referer in handle_actions()).
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in caller.
		$provider = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( (string) $_POST['provider'] ) ) : '';
		if ( ! \Emerge_Mail\Providers\Provider_Factory::is_api_key_provider( $provider ) ) {
			set_transient( 'emerge_mail_admin_error', __( 'Unknown provider.', 'emerge-mail' ), 30 );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		// Honor the `emerge_mail_available_providers` filter. A provider
		// hidden from the connect UI must also be rejected here, otherwise
		// a hand-crafted POST could bypass the policy.
		if ( ! \Emerge_Mail\Providers\Provider_Factory::is_available( $provider ) ) {
			set_transient( 'emerge_mail_admin_error', __( 'That provider is not available on this site.', 'emerge-mail' ), 30 );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in caller.
		$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['label'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in caller.
		$from_email = isset( $_POST['from_email'] ) ? sanitize_email( wp_unslash( (string) $_POST['from_email'] ) ) : '';
		if ( '' === $from_email ) {
			set_transient( 'emerge_mail_admin_error', __( 'Please enter a valid From email address.', 'emerge-mail' ), 30 );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		$credentials = $this->collect_credentials_from_post( $provider );
		if ( is_wp_error( $credentials ) ) {
			set_transient( 'emerge_mail_admin_error', $credentials->get_error_message(), 30 );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		// Validate by calling the provider against a probe connection
		// before we persist anything. Bad credentials never make it into
		// the encrypted store.
		$factory = new \Emerge_Mail\Providers\Provider_Factory( $this->settings, $this->oauth );
		$probe   = $factory->make( $provider );
		if ( null === $probe ) {
			set_transient( 'emerge_mail_admin_error', __( 'Provider not available.', 'emerge-mail' ), 30 );
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		$probe_connection = array(
			'id'          => 'probe',
			'provider'    => $provider,
			'email'       => $from_email,
			'credentials' => $credentials,
		);
		$result = $probe->validate( $probe_connection );
		if ( is_wp_error( $result ) ) {
			set_transient(
				'emerge_mail_admin_error',
				sprintf(
					/* translators: %s: provider-specific validation error */
					__( 'Could not verify connection: %s', 'emerge-mail' ),
					$result->get_error_message()
				),
				30
			);
			wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
			exit;
		}

		$this->connections->upsert_api_key_connection(
			array(
				'provider'    => $provider,
				'email'       => $from_email,
				'credentials' => $credentials,
				'from_email'  => $from_email,
				'label'       => $label,
			)
		);

		set_transient(
			'emerge_mail_admin_success',
			sprintf(
				/* translators: %s: provider display name (e.g. SendGrid) */
				__( '%s connection added.', 'emerge-mail' ),
				\Emerge_Mail\Providers\Provider_Factory::display_name( $provider )
			),
			30
		);
		wp_safe_redirect( menu_page_url( self::PAGE_SLUG, false ) );
		exit;
	}

	/**
	 * Read and sanitize per-provider credential fields off $_POST. Returns
	 * an array shaped exactly as the provider classes expect to read it
	 * back via `credentials()`, or a WP_Error describing the first missing
	 * field. Nonce already verified by the caller.
	 *
	 * @return array<string, string>|\WP_Error
	 */
	private function collect_credentials_from_post( string $provider ) {
		// All field reads use wp_unslash + sanitize_text_field; the
		// provider-specific shape constraints (e.g. host is a domain,
		// port is an int 1-65535) are enforced inline below.
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in caller.

		switch ( $provider ) {
			case 'sendgrid':
			case 'brevo':
				$key = isset( $post['api_key'] ) ? sanitize_text_field( (string) $post['api_key'] ) : '';
				if ( '' === $key ) {
					return new \WP_Error( 'emerge_missing_field', __( 'API key is required.', 'emerge-mail' ) );
				}
				return array( 'api_key' => $key );

			case 'mailgun':
				$key    = isset( $post['api_key'] ) ? sanitize_text_field( (string) $post['api_key'] ) : '';
				$domain = isset( $post['domain'] ) ? sanitize_text_field( (string) $post['domain'] ) : '';
				$region = isset( $post['region'] ) ? sanitize_key( (string) $post['region'] ) : 'us';
				if ( '' === $key || '' === $domain ) {
					return new \WP_Error( 'emerge_missing_field', __( 'Mailgun API key and domain are required.', 'emerge-mail' ) );
				}
				return array(
					'api_key' => $key,
					'domain'  => $domain,
					'region'  => in_array( $region, array( 'us', 'eu' ), true ) ? $region : 'us',
				);

			case 'ses':
				$ak     = isset( $post['access_key_id'] ) ? sanitize_text_field( (string) $post['access_key_id'] ) : '';
				$sk     = isset( $post['secret_access_key'] ) ? sanitize_text_field( (string) $post['secret_access_key'] ) : '';
				$region = isset( $post['region'] ) ? sanitize_text_field( (string) $post['region'] ) : '';
				if ( '' === $ak || '' === $sk || '' === $region ) {
					return new \WP_Error( 'emerge_missing_field', __( 'Access key, secret, and region are all required.', 'emerge-mail' ) );
				}
				return array(
					'access_key_id'     => $ak,
					'secret_access_key' => $sk,
					'region'            => $region,
				);

			case 'smtp':
				$host       = isset( $post['host'] ) ? sanitize_text_field( (string) $post['host'] ) : '';
				$port       = isset( $post['port'] ) ? (int) $post['port'] : 0;
				$encryption = isset( $post['encryption'] ) ? sanitize_key( (string) $post['encryption'] ) : 'tls';
				$username   = isset( $post['username'] ) ? sanitize_text_field( (string) $post['username'] ) : '';
				// Password is the only field we deliberately don't run through
				// sanitize_text_field — it strips newlines and tags, which can
				// silently corrupt a perfectly valid SMTP password. Just unslash.
				$password   = isset( $post['password'] ) ? (string) $post['password'] : '';
				if ( '' === $host || $port < 1 || $port > 65535 ) {
					return new \WP_Error( 'emerge_missing_field', __( 'SMTP host and a valid port (1–65535) are required.', 'emerge-mail' ) );
				}
				return array(
					'host'       => $host,
					'port'       => (string) $port,
					'encryption' => in_array( $encryption, array( 'tls', 'ssl', 'none' ), true ) ? $encryption : 'tls',
					'username'   => $username,
					'password'   => $password,
				);
		}

		return new \WP_Error( 'emerge_missing_field', __( 'Unsupported provider.', 'emerge-mail' ) );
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
	 * Soft, dismissible cross-promo for the companion plugin Emerge Campaigns.
	 * Shown on the Dashboard and Emerge Mail's own pages, only to operators who
	 * don't already have Campaigns (installed or active), and only until the user
	 * dismisses it once. It describes what Campaigns is for — not a dependency.
	 */
	public function campaigns_promo_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! ( 'dashboard' === $screen->id || $this->is_emerge_screen( $screen->id ) ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::PROMO_DISMISSED_META, true ) ) {
			return;
		}
		if ( $this->campaigns_present() ) {
			return;
		}

		$nonce = wp_create_nonce( 'emerge_mail_dismiss_promo' );
		?>
		<div class="notice notice-info is-dismissible" data-emerge-promo="1">
			<p>
				<strong><?php esc_html_e( 'Send newsletters from WordPress with Emerge Campaigns', 'emerge-mail' ); ?></strong><br />
				<?php esc_html_e( 'When you also want to reach your audience — newsletters, announcements, and automated sequences — the companion plugin Emerge Campaigns builds contact lists, authors emails in the block editor, and sends them through your own mailbox.', 'emerge-mail' ); ?>
			</p>
			<p>
				<a href="https://wordpress.org/plugins/emerge-campaigns/" target="_blank" rel="noopener noreferrer" class="button button-secondary">
					<?php esc_html_e( 'Learn about Emerge Campaigns', 'emerge-mail' ); ?>
				</a>
			</p>
		</div>
		<script>
		( function () {
			var notice = document.querySelector( '.notice[data-emerge-promo]' );
			if ( ! notice ) { return; }
			// Persist the dismissal when the core X (added by common.js to
			// is-dismissible notices) is clicked. `ajaxurl` is a wp-admin global
			// available on every admin screen, so this works on the Dashboard too.
			notice.addEventListener( 'click', function ( e ) {
				if ( ! e.target || ! e.target.classList.contains( 'notice-dismiss' ) ) { return; }
				var body = new window.URLSearchParams();
				body.set( 'action', 'emerge_mail_dismiss_campaigns_promo' );
				body.set( '_wpnonce', '<?php echo esc_js( $nonce ); ?>' );
				window.fetch( window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } );
			} );
		} )();
		</script>
		<?php
	}

	/**
	 * AJAX: record that the current user dismissed the Campaigns promo banner.
	 */
	public function ajax_dismiss_campaigns_promo(): void {
		check_ajax_referer( 'emerge_mail_dismiss_promo' );
		if ( current_user_can( 'manage_options' ) ) {
			update_user_meta( get_current_user_id(), self::PROMO_DISMISSED_META, 1 );
		}
		wp_send_json_success();
	}

	/**
	 * Whether Emerge Campaigns is present on this site — active (its version
	 * constant is defined) or merely installed (its plugin folder exists). Used
	 * to hide the cross-promo from anyone who already has it.
	 */
	private function campaigns_present(): bool {
		if ( defined( 'EMERGE_CAMPAIGNS_VERSION' ) ) {
			return true;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $plugin_file ) {
			if ( str_starts_with( (string) $plugin_file, 'emerge-campaigns/' ) ) {
				return true;
			}
		}
		return false;
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$throttle_bulk    = $this->settings->is_throttle_enabled();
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

		include EMERGE_MAIL_PATH . 'admin/views/settings.php';
	}

	public function render_email_controls(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$enabled_keys           = $this->settings->get_suppressions();
		$emerge_suppress_bounced = $this->settings->is_bounce_suppression_enabled();

		// Bounce handling splits by how each connected provider reports:
		//  - direct-webhook providers (SendGrid/Mailgun/Brevo/SES) share one
		//    endpoint URL the operator pastes into the provider dashboard;
		//  - Gmail (OAuth) can't push, so it uses the Apps Script bridge that
		//    POSTs to the same URL.
		$emerge_webhook_providers = array();
		$emerge_gmail_connected   = false;
		foreach ( $this->connections->all() as $emerge_conn ) {
			$emerge_slug = (string) ( $emerge_conn['provider'] ?? '' );
			if ( '' === $emerge_slug ) {
				continue;
			}
			if ( Webhook_Controller::is_direct_webhook( $emerge_slug ) ) {
				$emerge_webhook_providers[ $emerge_slug ] = \Emerge_Mail\Providers\Provider_Factory::display_name( $emerge_slug );
			} elseif ( 'gmail' === $emerge_slug ) {
				$emerge_gmail_connected = true;
			}
		}

		$emerge_has_bounce_provider = ! empty( $emerge_webhook_providers ) || $emerge_gmail_connected;
		$emerge_webhook_url         = $emerge_has_bounce_provider ? Webhook_Controller::url() : '';

		// Apps Script source with the live endpoint URL injected, ready to copy.
		$emerge_gmail_script = '';
		if ( $emerge_gmail_connected ) {
			$emerge_script_tpl = (string) @file_get_contents( EMERGE_MAIL_PATH . 'admin/assets/gmail-bounce-forwarder.gs.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( '' !== $emerge_script_tpl ) {
				$emerge_gmail_script = str_replace( '__EMERGE_WEBHOOK_URL__', $emerge_webhook_url, $emerge_script_tpl );
			}
		}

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
