<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Current `emerge_mail_` options, plus the bare `emerge_` names they were
// renamed from in 1.5.0 (a site uninstalling before that migration ever ran
// still has the old names), plus older legacy options.
foreach (
	array(
		'emerge_mail_throttle_bulk',
		'emerge_mail_throttle_mode',
		'emerge_mail_last_send_at',
		'emerge_mail_ignore_from',
		'emerge_mail_from_name',
		'emerge_mail_reply_to_admin',
		'emerge_mail_suppressions',
		'emerge_mail_suppress_bounced',
		'emerge_mail_db_version',
		'emerge_mail_encryption_key',
		'emerge_mail_connections_enc',
		'emerge_mail_rr_cursor',
		'emerge_mail_usage_last_sent_at',
		'emerge_mail_webhook_secret',
		'emerge_mail_platform_enc',
		'emerge_mail_platform_cursor',
		'emerge_mail_erased_addresses',
		// Pre-1.5.0 bare-prefix names (renamed) and older legacy options.
		'emerge_throttle_bulk',
		'emerge_ignore_from',
		'emerge_from_name',
		'emerge_reply_to_admin',
		'emerge_suppressions',
		'emerge_db_version',
		'emerge_encryption_key',
		'emerge_connections_enc',
		'emerge_rr_cursor',
		'emerge_usage_last_sent_at',
		'emerge_webhook_secret',
		'emerge_usage_counters',
		'emerge_oauth_base_url',
		'emerge_enabled',
		'emerge_transport_mode',
	) as $emerge_option
) {
	delete_option( $emerge_option );
}

delete_transient( 'emerge_mail_bulk_state' );
delete_transient( 'emerge_mail_platform_account' );
delete_transient( 'emerge_mail_platform_segments' );
delete_transient( 'emerge_mail_admin_success' );
delete_transient( 'emerge_mail_admin_error' );
// The "Connect Emerge" nudge's per-user dismissal (Admin::NUDGE_DISMISSED_META).
delete_metadata( 'user', 0, 'emerge_mail_connect_nudge_dismissed', '', true );

// Recurring jobs: current `emerge_mail_` hook names, the bare `emerge_` names
// they replaced in 1.5.0, and the 1.1.0-era prune hook.
$emerge_hooks = array(
	'emerge_mail_maintain_tokens',
	'emerge_mail_usage_report',
	'emerge_mail_prune_event_log',
	'emerge_mail_platform_sync',
	'emerge_maintain_tokens',
	'emerge_usage_report',
	'emerge_prune_suppression_log',
);
foreach ( $emerge_hooks as $emerge_hook ) {
	wp_clear_scheduled_hook( $emerge_hook );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( $emerge_hooks as $emerge_hook ) {
		as_unschedule_all_actions( $emerge_hook, array(), 'emerge-mail' );
	}
}

// Drop the current event-log table and the legacy table name (in case the
// 1.1.0 rename migration never ran on this site before uninstall).
foreach ( array( 'emerge_mail_event_log', 'emerge_suppression_log' ) as $emerge_suffix ) {
	$emerge_table = $wpdb->prefix . $emerge_suffix;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uninstall path: $emerge_table is built from $wpdb->prefix + a hard-coded suffix; DROP TABLE is the intent.
	$wpdb->query( "DROP TABLE IF EXISTS {$emerge_table}" );
}

// Newsletters & campaigns module (includes/class-campaigns-module.php). Its
// block-editor templates are ordinary posts and are left in place.
foreach ( array( 'automation_runs', 'automations', 'events', 'recurring_unsubscribes', 'sends', 'bounces', 'campaigns', 'segment_contacts', 'segments', 'contacts' ) as $emerge_suffix ) {
	$emerge_table = $wpdb->prefix . 'emerge_mail_' . $emerge_suffix;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uninstall path: $emerge_table is built from $wpdb->prefix + a hard-coded suffix; DROP TABLE is the intent.
	$wpdb->query( "DROP TABLE IF EXISTS {$emerge_table}" );
}
// Its options, and its transients with their expiry rows — including the
// subscribe form's rate-limit and result transients and admin notices, which
// keep the public `emerge_campaigns_` names.
$emerge_like = array();
foreach ( array( 'emerge_mail_campaigns_', '_transient_emerge_mail_campaigns_', '_transient_timeout_emerge_mail_campaigns_', '_transient_emerge_campaigns_', '_transient_timeout_emerge_campaigns_' ) as $emerge_prefix ) {
	$emerge_like[] = $wpdb->esc_like( $emerge_prefix ) . '%';
}
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall cleanup of our own option/transient rows; LIKE patterns bound via prepare.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $emerge_like ) );
foreach ( array( 'emerge_mail_campaigns_sync_contacts', 'emerge_mail_campaigns_send_batch', 'emerge_mail_campaigns_start_campaign', 'emerge_mail_campaigns_promote_scheduled', 'emerge_mail_campaigns_recurrence_sweep', 'emerge_mail_campaigns_recovery_sweep', 'emerge_mail_campaigns_welcome', 'emerge_mail_campaigns_push_segment_change' ) as $emerge_hook ) {
	wp_clear_scheduled_hook( $emerge_hook );
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		// By hook alone, so actions carrying a campaign id go too.
		as_unschedule_all_actions( $emerge_hook );
	}
}
