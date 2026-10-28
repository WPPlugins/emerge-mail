<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Newsletters & campaigns — the former Emerge Campaigns plugin, now a module
 * of Emerge Mail (campaigns/). Off until enabled; its code keeps its own
 * namespace (Emerge\Campaigns) and boots exactly as the plugin did.
 *
 * Taking over from the Emerge Campaigns plugin ("switch"): the plugin is
 * deactivated, then its tables are RENAMED to Emerge Mail's names
 * (wp_emerge_campaigns_contacts → wp_emerge_mail_contacts, …) and its
 * settings copied under emerge_mail_campaigns_* names. Renaming rather than
 * sharing is deliberate: WordPress runs the *installed* plugin's
 * uninstall.php when it's deleted, and Emerge Campaigns ≤ 1.3.x drops every
 * wp_emerge_campaigns_* table and option — after the rename those no longer
 * exist, so deleting the old plugin, updated or not, loses nothing.
 * Everything else keeps its name — the template post type and its meta, the
 * subscribe block / shortcodes / widget, the REST routes forms post to, the
 * unsubscribe / preferences / view links in mail already sent, and the
 * public emerge_campaigns_* actions and filters.
 *
 * Only one of the two can run at a time: while the Emerge Campaigns plugin
 * is active the module stays off and offers the switch (both would register
 * the same block, post type and scheduled jobs).
 */
final class Campaigns_Module {

	public const OPTION_ENABLED = 'emerge_mail_campaigns_enabled';
	public const LEGACY_PLUGIN  = 'emerge-campaigns/emerge-campaigns.php';

	/**
	 * The module's schema version — Emerge\Campaigns\Plugin runs its
	 * migrations up to this (stored in emerge_mail_campaigns_db_version).
	 * Continues the Emerge Campaigns plugin's own numbering.
	 */
	public const VERSION = '1.7.0';

	/** Table suffixes taken over: wp_emerge_campaigns_<x> → wp_emerge_mail_<x>. */
	private const TABLES = array(
		'contacts',
		'segments',
		'segment_contacts',
		'campaigns',
		'sends',
		'events',
		'bounces',
		'recurring_unsubscribes',
		'automations',
		'automation_runs',
	);

	/** Settings taken over: emerge_campaigns_<x> → emerge_mail_campaigns_<x>. */
	private const OPTIONS = array(
		'db_version',
		'contact_sources',
		'integration_sources',
		'webhook_api_key',
		'bounce_delete_user',
		'bounce_reassign_user',
	);

	private static bool $loaded = false;

	/**
	 * Loads the module when it's enabled and the Emerge Campaigns plugin
	 * isn't running. Called from emerge-mail.php while plugins load.
	 */
	public static function load(): void {
		// The plugin loaded first (plugins load alphabetically) and owns
		// the shared names this request.
		if ( defined( 'EMERGE_CAMPAIGNS_VERSION' ) || ! self::is_enabled() ) {
			return;
		}

		define( 'EMERGE_CAMPAIGNS_VERSION', self::VERSION );
		define( 'EMERGE_CAMPAIGNS_FILE', EMERGE_MAIL_FILE );
		define( 'EMERGE_CAMPAIGNS_PATH', EMERGE_MAIL_PATH . 'campaigns/' );
		define( 'EMERGE_CAMPAIGNS_URL', EMERGE_MAIL_URL . 'campaigns/' );
		define( 'EMERGE_CAMPAIGNS_BASENAME', plugin_basename( EMERGE_MAIL_FILE ) );

		// Bundled Composer dependencies: the CSS inliner (autoloaded) and
		// Action Scheduler, whose loader registers this copy with the global
		// version registry — the highest bundled version across plugins
		// (WooCommerce, MailPoet…) wins at runtime.
		foreach ( array( 'vendor/autoload.php', 'vendor/woocommerce/action-scheduler/action-scheduler.php' ) as $file ) {
			if ( is_readable( EMERGE_MAIL_PATH . $file ) ) {
				require_once EMERGE_MAIL_PATH . $file;
			}
		}

		require_once EMERGE_CAMPAIGNS_PATH . 'includes/class-plugin.php';
		\Emerge\Campaigns\Plugin::instance()->init();
		self::$loaded = true;
	}

	public static function is_enabled(): bool {
		return (bool) get_option( self::OPTION_ENABLED, false );
	}

	public static function is_loaded(): bool {
		return self::$loaded;
	}

	/** Whether the separate Emerge Campaigns plugin is active. */
	public static function legacy_active(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( self::LEGACY_PLUGIN );
	}

	/** Whether the Emerge Campaigns plugin is installed (active or not). */
	public static function legacy_installed(): bool {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return array_key_exists( self::LEGACY_PLUGIN, get_plugins() );
	}

	/**
	 * Turns the module on, taking over from Emerge Campaigns first: the
	 * plugin is deactivated (its deactivation hook clears its scheduled
	 * jobs), then its tables and settings are adopted. Takes effect from the
	 * next request — the module boots on load.
	 */
	public static function enable(): void {
		if ( self::legacy_active() ) {
			deactivate_plugins( self::LEGACY_PLUGIN );
		}
		self::adopt_legacy_data();
		update_option( self::OPTION_ENABLED, 1, false );
		// Start the contact sync to Emerge now rather than at the next
		// 10-minute run (a distinct arg so WP-Cron doesn't treat it as a
		// duplicate of the recurring event).
		if ( ! wp_next_scheduled( Platform_Sync::HOOK, array( 'now' ) ) ) {
			wp_schedule_single_event( time(), Platform_Sync::HOOK, array( 'now' ) );
		}
	}

	/**
	 * Contact sync progress for the Settings page: contacts sent to Emerge
	 * so far, of all contacts. Null while the module isn't on or the site
	 * isn't connected.
	 *
	 * @return array{synced: int, total: int}|null
	 */
	public static function contact_sync_progress(): ?array {
		if ( ! self::$loaded || ! self::is_enabled() ) {
			return null;
		}
		$platform = Plugin::instance()->platform();
		if ( ! $platform || ! $platform->is_linked() ) {
			return null;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'emerge_mail_contacts';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + a hard-coded suffix.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$parts = explode( '|', (string) get_option( 'emerge_mail_campaigns_contacts_cursor', '' ) );
		if ( '' === ( $parts[0] ?? '' ) ) {
			return array( 'synced' => 0, 'total' => $total );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + a hard-coded suffix; values bound via prepare.
		$synced = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE updated_at < %s OR ( updated_at = %s AND id <= %d )", $parts[0], $parts[0], (int) ( $parts[1] ?? 0 ) ) );
		return array( 'synced' => $synced, 'total' => $total );
	}

	/**
	 * Turns the module off. Its data stays (under Emerge Mail's names) for
	 * when it's turned back on; its scheduled jobs stop.
	 */
	public static function disable(): void {
		if ( self::$loaded && class_exists( '\\Emerge\\Campaigns\\Deactivator' ) ) {
			\Emerge\Campaigns\Deactivator::deactivate();
		}
		update_option( self::OPTION_ENABLED, 0, false );
	}

	/**
	 * Moves Emerge Campaigns' tables and settings under Emerge Mail's names.
	 * Idempotent: a table is renamed only when the old one exists and the new
	 * one doesn't, a setting copied only when the new one is unset.
	 *
	 * @return array{tables: int, options: int}
	 */
	public static function adopt_legacy_data(): array {
		global $wpdb;
		$moved = array(
			'tables'  => 0,
			'options' => 0,
		);

		foreach ( self::TABLES as $suffix ) {
			$old = $wpdb->prefix . 'emerge_campaigns_' . $suffix;
			$new = $wpdb->prefix . 'emerge_mail_' . $suffix;
			if ( ! self::table_exists( $old ) ) {
				continue;
			}
			if ( ! self::table_exists( $new ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-time takeover; both names are $wpdb->prefix + a hard-coded suffix.
				$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" );
				++$moved['tables'];
			} elseif ( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$old}`" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $old is $wpdb->prefix + a hard-coded suffix.
				// Already taken over, and the old plugin was turned back on
				// and recreated its tables empty — tidy those away. One that
				// holds rows is left alone: never drop data.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $old is $wpdb->prefix + a hard-coded suffix.
				$wpdb->query( "DROP TABLE `{$old}`" );
			}
		}

		$absent = '__emerge_mail_absent__';
		foreach ( self::OPTIONS as $suffix ) {
			$value = get_option( 'emerge_campaigns_' . $suffix, $absent );
			if ( $absent !== $value && $absent === get_option( 'emerge_mail_campaigns_' . $suffix, $absent ) ) {
				update_option( 'emerge_mail_campaigns_' . $suffix, $value, false );
				++$moved['options'];
			}
		}

		return $moved;
	}

	/** Whether any of Emerge Campaigns' tables are still under its own names. */
	public static function has_legacy_tables(): bool {
		global $wpdb;
		foreach ( self::TABLES as $suffix ) {
			if ( self::table_exists( $wpdb->prefix . 'emerge_campaigns_' . $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema probe; value bound via prepare.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
