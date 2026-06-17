<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

delete_option( 'emerge_oauth_base_url' );
delete_option( 'emerge_enabled' );
delete_option( 'emerge_transport_mode' );
delete_option( 'emerge_throttle_bulk' );
delete_option( 'emerge_ignore_from' );
delete_option( 'emerge_from_name' );
delete_option( 'emerge_reply_to_admin' );
delete_option( 'emerge_suppressions' );
delete_option( 'emerge_db_version' );
delete_option( 'emerge_encryption_key' );
delete_option( 'emerge_connections_enc' );
delete_option( 'emerge_rr_cursor' );
delete_option( 'emerge_usage_counters' );
delete_option( 'emerge_usage_last_sent_at' );

delete_transient( 'emerge_mail_bulk_state' );

wp_clear_scheduled_hook( 'emerge_maintain_tokens' );
wp_clear_scheduled_hook( 'emerge_mail_prune_event_log' );
wp_clear_scheduled_hook( 'emerge_usage_report' );
// Legacy hook (renamed in 1.1.0); clear in case an older WP-Cron entry still
// exists on a site that upgraded then uninstalled without ever booting 1.1.0.
wp_clear_scheduled_hook( 'emerge_prune_suppression_log' );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'emerge_maintain_tokens', array(), 'emerge-mail' );
	as_unschedule_all_actions( 'emerge_mail_prune_event_log', array(), 'emerge-mail' );
	as_unschedule_all_actions( 'emerge_usage_report', array(), 'emerge-mail' );
	as_unschedule_all_actions( 'emerge_prune_suppression_log', array(), 'emerge-mail' );
}

// Drop the current event-log table and the legacy table name (in case the
// 1.1.0 rename migration never ran on this site before uninstall).
foreach ( array( 'emerge_mail_event_log', 'emerge_suppression_log' ) as $emerge_suffix ) {
	$emerge_table = $wpdb->prefix . $emerge_suffix;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uninstall path: $emerge_table is built from $wpdb->prefix + a hard-coded suffix; DROP TABLE is the intent.
	$wpdb->query( "DROP TABLE IF EXISTS {$emerge_table}" );
}
