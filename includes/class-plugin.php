<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?self $instance = null;

	/** Set at boot — the campaigns module sends through it (Platform). */
	private ?Platform $platform = null;
	private ?Token_Scheduler $token_scheduler = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** This site's Emerge connection — null before boot (plugins_loaded). */
	public function platform(): ?Platform {
		return $this->platform;
	}

	public function init(): void {
		$this->load_dependencies();
		add_action( 'plugins_loaded', array( $this, 'boot' ) );
	}

	private function load_dependencies(): void {
		require_once EMERGE_MAIL_PATH . 'includes/class-crypto.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-settings.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-pkce.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-oauth-client.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-connection-store.php';
		require_once EMERGE_MAIL_PATH . 'includes/interface-mail-provider.php';
		require_once EMERGE_MAIL_PATH . 'includes/abstract-mail-provider.php';
		require_once EMERGE_MAIL_PATH . 'includes/abstract-api-key-provider.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-message.php';
		require_once EMERGE_MAIL_PATH . 'includes/providers/class-mime-builder.php';
		require_once EMERGE_MAIL_PATH . 'includes/providers/class-gmail-provider.php';
		require_once EMERGE_MAIL_PATH . 'includes/providers/class-microsoft-provider.php';
		require_once EMERGE_MAIL_PATH . 'includes/providers/class-sendgrid-provider.php';
		require_once EMERGE_MAIL_PATH . 'includes/providers/class-mailgun-provider.php';
		require_once EMERGE_MAIL_PATH . 'includes/providers/class-ses-provider.php';
		require_once EMERGE_MAIL_PATH . 'includes/providers/class-brevo-provider.php';
		require_once EMERGE_MAIL_PATH . 'includes/providers/class-smtp-provider.php';
		require_once EMERGE_MAIL_PATH . 'includes/providers/class-provider-factory.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-orchestrator.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-platform.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-mailer.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-recipient-suppressor.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-token-scheduler.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-event.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-log-store.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-send-event-types.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-bounce-event.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-soft-bounce-promoter.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-suppression-manager.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-log-list-table.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-admin.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-bounce-classifier.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-send-logger.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-bounce-recorder.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-platform-sync.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-privacy.php';
	}

	public function boot(): void {
		$settings    = new Settings();
		$connections = new Connection_Store( $settings );
		$oauth       = new OAuth_Client( $settings );
		$platform    = new Platform( $settings );
		$platform->register();
		$this->platform = $platform;

		$providers    = new Providers\Provider_Factory( $settings, $oauth );
		$log_store    = new Log_Store();
		$orchestrator = new Orchestrator( $settings, $connections, $providers, $log_store );
		$suppressor   = new Recipient_Suppressor( $settings, $log_store );
		$promoter     = new Soft_Bounce_Promoter( $log_store );

		( new Mailer( $settings, $orchestrator, $suppressor, $platform ) )->register();
		$this->token_scheduler = new Token_Scheduler( $settings, $connections, $providers, $platform );
		$this->token_scheduler->register();
		( new Suppression_Manager( $settings, $log_store ) )->register();
		( new Admin( $settings, $connections, $oauth, $orchestrator, $log_store, $platform ) )->register();

		( new Send_Logger( $log_store, new Bounce_Classifier(), $connections, $promoter ) )->register();
		( new Platform_Sync( $platform, new Bounce_Recorder( $log_store, $promoter ) ) )->register();
		( new Privacy( $platform ) )->register();

		add_action( Log_Store::HOOK_PRUNE, array( $log_store, 'prune' ) );

		$this->maybe_run_migrations();
		$this->ensure_log_prune_scheduled();
	}

	private function maybe_run_migrations(): void {
		// The namespaced db-version option is absent on (a) fresh installs —
		// already handled by on_activation(), which writes it — and (b) pre-1.5.0
		// sites still using the bare `emerge_` footprint names. For (b), rename
		// every option/cron footprint to the `emerge_mail_` prefix in place
		// before reading the version, so the db-version key itself migrates and
		// the gated migrations below see the true prior version.
		$stored = get_option( Settings::OPTION_DB_VERSION, false );
		if ( false === $stored ) {
			self::migrate_footprint_names();
			$stored = get_option( Settings::OPTION_DB_VERSION, false );
		}
		$stored = ( false === $stored ) ? '0' : (string) $stored;

		if ( version_compare( $stored, EMERGE_MAIL_VERSION, '<' ) ) {
			Log_Store::create_table();

			// 1.0.0 → 1.1.0: suppression type strings moved into the new
			// `suppression.*` namespace. Rewrite the user's stored
			// suppression option so their settings survive the rename.
			if ( version_compare( $stored, '1.1.0', '<' ) ) {
				$this->migrate_suppressions_option();
			}

			// 1.5.0: the daily usage report is now derived from the Activity
			// Log instead of a dedicated counter option. Drop the orphaned
			// option so it doesn't linger in wp_options. Gated on < 1.5.0 so
			// sites on 1.4.0 (which still wrote the counter) get cleaned.
			if ( version_compare( $stored, '1.5.0', '<' ) ) {
				delete_option( 'emerge_usage_counters' );
			}

			// 2.0.0: the daily usage report to redigit.net is gone (Emerge
			// counts what it sends). Clear its schedule and cursor.
			if ( version_compare( $stored, '2.0.0', '<' ) ) {
				foreach ( array( 'emerge_mail_usage_report', 'emerge_usage_report' ) as $hook ) {
					wp_clear_scheduled_hook( $hook );
					if ( function_exists( 'as_unschedule_all_actions' ) ) {
						as_unschedule_all_actions( $hook, array(), 'emerge-mail' );
					}
				}
				delete_option( 'emerge_mail_usage_last_sent_at' );
			}

			// 2.2.0: the inbound bounce webhook (direct providers' webhooks and
			// the Gmail bridge script) is gone — Emerge reports bounces of the
			// email it sends. Drop its URL secret.
			if ( version_compare( $stored, '2.2.0', '<' ) ) {
				delete_option( 'emerge_mail_webhook_secret' );
			}

			// 2.6.1: a site connected to Emerge drops its direct Gmail and
			// Microsoft connections (Token_Scheduler::retire_proxy_connections()).
			if ( version_compare( $stored, '2.6.1', '<' ) && $this->token_scheduler ) {
				$this->token_scheduler->retire_proxy_connections();
			}

			update_option( Settings::OPTION_DB_VERSION, EMERGE_MAIL_VERSION, false );
		}
	}

	/**
	 * One-time rename of the plugin's public footprints from the bare `emerge_`
	 * prefix to `emerge_mail_`, so they can't collide with sibling "emerge"
	 * plugins (e.g. Campaigns) or third-party plugins. Renames wp_options in
	 * place — connections, the encryption key, settings, the round-robin cursor
	 * and the webhook secret all carry over — and clears the
	 * old recurring cron hooks (the schedulers re-register the new names on
	 * `init`). Idempotent: every step is guarded, so a half-finished run (e.g.
	 * interrupted by a fatal) simply resumes on the next load.
	 */
	private static function migrate_footprint_names(): void {
		$option_renames = array(
			'emerge_encryption_key'     => Settings::OPTION_ENC_KEY,
			'emerge_throttle_bulk'      => Settings::OPTION_THROTTLE_BULK,
			'emerge_ignore_from'        => Settings::OPTION_IGNORE_FROM,
			'emerge_from_name'          => Settings::OPTION_FROM_NAME,
			'emerge_reply_to_admin'     => Settings::OPTION_REPLY_TO_ADMIN,
			'emerge_suppressions'       => Settings::OPTION_SUPPRESSIONS,
			'emerge_connections_enc'    => Connection_Store::OPTION_CONNECTIONS,
			'emerge_rr_cursor'          => Connection_Store::OPTION_RR_CURSOR,
			'emerge_webhook_secret'     => 'emerge_mail_webhook_secret',
			// Rename the db-version key LAST: until it lands under the new name,
			// maybe_run_migrations() still sees "not migrated" and re-runs this,
			// so an interrupted rename is self-healing.
			'emerge_db_version'         => Settings::OPTION_DB_VERSION,
		);
		foreach ( $option_renames as $old => $new ) {
			self::rename_option( $old, $new );
		}

		// WP-Cron / Action Scheduler recurring events keyed by the old hook
		// names. Clear them; Token_Scheduler re-registers under the new hook
		// name on `init` (its schedule() is a no-op when an entry exists).
		foreach ( array( 'emerge_maintain_tokens', 'emerge_usage_report' ) as $old_hook ) {
			wp_clear_scheduled_hook( $old_hook );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $old_hook, array(), 'emerge-mail' );
			}
		}
	}

	/**
	 * Move a single wp_options row from $old to $new, preserving its value and
	 * non-autoloaded storage. No-op when the old key is absent; never clobbers
	 * an existing value already under the new key.
	 */
	private static function rename_option( string $old, string $new ): void {
		if ( $old === $new ) {
			return;
		}
		$sentinel = '__emerge_mail_absent__';
		$value    = get_option( $old, $sentinel );
		if ( $sentinel === $value ) {
			return;
		}
		if ( $sentinel === get_option( $new, $sentinel ) ) {
			update_option( $new, $value, false );
		}
		delete_option( $old );
	}

	/**
	 * Maps the stored suppression option from pre-1.1.0 type keys
	 * (`comments.*`, `updates.*`, `user_account.*`, `new_user.*`) into the
	 * new `suppression.*` namespace. Idempotent — values that already use
	 * the new prefix pass through unchanged.
	 */
	private function migrate_suppressions_option(): void {
		$current = get_option( Settings::OPTION_SUPPRESSIONS, array() );
		if ( ! is_array( $current ) || empty( $current ) ) {
			return;
		}
		$map = Suppression_Manager::legacy_type_map();
		$migrated = array();
		foreach ( $current as $value ) {
			if ( ! is_string( $value ) ) {
				continue;
			}
			$migrated[] = $map[ $value ] ?? $value;
		}
		$migrated = array_values( array_unique( $migrated ) );
		if ( $migrated !== $current ) {
			update_option( Settings::OPTION_SUPPRESSIONS, $migrated, false );
		}
	}

	private function ensure_log_prune_scheduled(): void {
		if ( ! wp_next_scheduled( Log_Store::HOOK_PRUNE ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Log_Store::HOOK_PRUNE );
		}
	}

	/** Stops the campaigns module's scheduled jobs; its data stays. */
	public static function on_deactivation(): void {
		if ( Campaigns_Module::is_loaded() && class_exists( '\\Emerge\\Campaigns\\Deactivator' ) ) {
			\Emerge\Campaigns\Deactivator::deactivate();
		}
	}

	public static function on_activation(): void {
		if ( ! class_exists( '\\Emerge_Mail\\Log_Store' ) ) {
			require_once EMERGE_MAIL_PATH . 'includes/class-log-store.php';
		}
		Log_Store::create_table();
		// Reactivating a pre-1.5.0 install (deactivate → update files →
		// reactivate) must rename the bare `emerge_` footprints here, before we
		// stamp the namespaced db-version below — otherwise boot() would see the
		// new version key already present and skip the rename, orphaning the
		// encryption key and stored connections.
		self::migrate_footprint_names();
		update_option( Settings::OPTION_DB_VERSION, EMERGE_MAIL_VERSION, false );
		if ( ! wp_next_scheduled( Log_Store::HOOK_PRUNE ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Log_Store::HOOK_PRUNE );
		}
	}
}
