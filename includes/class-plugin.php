<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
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
		require_once EMERGE_MAIL_PATH . 'includes/class-mailer.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-token-scheduler.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-event.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-log-store.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-send-event-types.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-suppression-manager.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-log-list-table.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-usage-reporter.php';
		require_once EMERGE_MAIL_PATH . 'includes/class-admin.php';
		require_once EMERGE_MAIL_PATH . 'includes/Pro/class-pro-gate.php';
		require_once EMERGE_MAIL_PATH . 'includes/Pro/class-bounce-classifier.php';
		require_once EMERGE_MAIL_PATH . 'includes/Pro/class-send-error-logger.php';
	}

	public function boot(): void {
		$settings    = new Settings();
		$connections = new Connection_Store( $settings );
		$oauth       = new OAuth_Client( $settings );
		$oauth->register();

		$providers    = new Providers\Provider_Factory( $settings, $oauth );
		$orchestrator = new Orchestrator( $settings, $connections, $providers );
		$log_store    = new Log_Store();

		( new Mailer( $settings, $orchestrator ) )->register();
		( new Token_Scheduler( $settings, $connections, $providers ) )->register();
		( new Suppression_Manager( $settings, $log_store ) )->register();
		( new Usage_Reporter( $settings ) )->register();
		( new Admin( $settings, $connections, $oauth, $orchestrator, $log_store ) )->register();

		if ( Pro\Pro_Gate::is_enabled() ) {
			( new Pro\Send_Error_Logger( $log_store, new Pro\Bounce_Classifier() ) )->register();
		}

		add_action( Log_Store::HOOK_PRUNE, array( $log_store, 'prune' ) );

		$this->maybe_run_migrations();
		$this->ensure_log_prune_scheduled();
	}

	private function maybe_run_migrations(): void {
		$stored = (string) get_option( Settings::OPTION_DB_VERSION, '0' );
		if ( version_compare( $stored, EMERGE_MAIL_VERSION, '<' ) ) {
			Log_Store::create_table();

			// 1.0.0 → 1.1.0: suppression type strings moved into the new
			// `suppression.*` namespace. Rewrite the user's stored
			// suppression option so their settings survive the rename.
			if ( version_compare( $stored, '1.1.0', '<' ) ) {
				$this->migrate_suppressions_option();
			}

			update_option( Settings::OPTION_DB_VERSION, EMERGE_MAIL_VERSION, false );
		}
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

	public static function on_activation(): void {
		if ( ! class_exists( '\\Emerge_Mail\\Log_Store' ) ) {
			require_once EMERGE_MAIL_PATH . 'includes/class-log-store.php';
		}
		Log_Store::create_table();
		update_option( Settings::OPTION_DB_VERSION, EMERGE_MAIL_VERSION, false );
		if ( ! wp_next_scheduled( Log_Store::HOOK_PRUNE ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Log_Store::HOOK_PRUNE );
		}
	}
}
