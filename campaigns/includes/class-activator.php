<?php

namespace Emerge\Campaigns;

defined( 'ABSPATH' ) || exit;

/**
 * Activation handler. Runs once when the plugin is activated.
 *
 * Responsibilities:
 *  - Create / upgrade the three custom tables via dbDelta.
 *  - Stamp the current DB version into options.
 *  - Schedule the daily contact-sync job.
 *
 * dbDelta is finicky: it expects two-space-after-PRIMARY-KEY syntax and is
 * unreliable with ENUM / SET column types. We use VARCHAR(20) for the
 * enum-style columns (status, source, type) and validate them in PHP.
 */
final class Activator {

	public const DB_VERSION_OPTION = 'emerge_mail_campaigns_db_version';

	public static function activate(): void {
		self::create_tables();
		update_option( self::DB_VERSION_OPTION, EMERGE_CAMPAIGNS_VERSION, false );
		self::schedule_sync();
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$contacts              = $wpdb->prefix . 'emerge_mail_contacts';
		$segments              = $wpdb->prefix . 'emerge_mail_segments';
		$segment_members       = $wpdb->prefix . 'emerge_mail_segment_contacts';
		$campaigns             = $wpdb->prefix . 'emerge_mail_campaigns';
		$sends                 = $wpdb->prefix . 'emerge_mail_sends';
		$events                = $wpdb->prefix . 'emerge_mail_events';
		$bounces               = $wpdb->prefix . 'emerge_mail_bounces';
		$recurring_unsubs      = $wpdb->prefix . 'emerge_mail_recurring_unsubscribes';
		$automations           = $wpdb->prefix . 'emerge_mail_automations';
		$automation_runs       = $wpdb->prefix . 'emerge_mail_automation_runs';

		$sql_contacts = "CREATE TABLE $contacts (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			email VARCHAR(191) NOT NULL,
			first_name VARCHAR(100) NOT NULL DEFAULT '',
			last_name VARCHAR(100) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'subscribed',
			source VARCHAR(100) NOT NULL DEFAULT 'manual',
			source_id BIGINT UNSIGNED NULL,
			consent_basis VARCHAR(100) NOT NULL DEFAULT 'imported',
			consent_recorded_at DATETIME NULL,
			subscribed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			unsubscribed_at DATETIME NULL,
			meta LONGTEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_email (email),
			KEY idx_status (status),
			KEY idx_source (source, source_id),
			KEY idx_subscribed_at (subscribed_at)
		) $charset_collate;";

		$sql_segments = "CREATE TABLE $segments (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(191) NOT NULL,
			description TEXT NULL,
			type VARCHAR(20) NOT NULL DEFAULT 'static',
			rules LONGTEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_type (type)
		) $charset_collate;";

		$sql_segment_members = "CREATE TABLE $segment_members (
			segment_id BIGINT UNSIGNED NOT NULL,
			contact_id BIGINT UNSIGNED NOT NULL,
			added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (segment_id, contact_id),
			KEY idx_contact (contact_id)
		) $charset_collate;";

		$sql_campaigns = "CREATE TABLE $campaigns (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(191) NOT NULL,
			template_id BIGINT UNSIGNED NOT NULL,
			segment_id BIGINT UNSIGNED NOT NULL,
			from_name VARCHAR(191) NOT NULL DEFAULT '',
			from_email VARCHAR(191) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			scheduled_at DATETIME NULL,
			started_at DATETIME NULL,
			finished_at DATETIME NULL,
			total_count INT UNSIGNED NOT NULL DEFAULT 0,
			sent_count INT UNSIGNED NOT NULL DEFAULT 0,
			failed_count INT UNSIGNED NOT NULL DEFAULT 0,
			recurrence VARCHAR(20) NULL,
			recurrence_day TINYINT UNSIGNED NULL,
			recurring_last_hash CHAR(64) NULL,
			recurring_last_sent_at DATETIME NULL,
			send_only_if_changed TINYINT(1) NOT NULL DEFAULT 1,
			send_new_contacts_if_unchanged TINYINT(1) NOT NULL DEFAULT 0,
			parent_campaign_id BIGINT UNSIGNED NULL,
			source VARCHAR(20) NOT NULL DEFAULT 'manual',
			platform_id TEXT NULL,
			platform_launched TINYINT(1) NOT NULL DEFAULT 0,
			platform_round INT UNSIGNED NOT NULL DEFAULT 0,
			platform_segment VARCHAR(191) NULL,
			automation_id BIGINT UNSIGNED NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_status (status),
			KEY idx_scheduled (scheduled_at),
			KEY idx_recurrence (recurrence),
			KEY idx_parent (parent_campaign_id)
		) $charset_collate;";

		$sql_sends = "CREATE TABLE $sends (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_id BIGINT UNSIGNED NOT NULL,
			contact_id BIGINT UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			token VARCHAR(64) NOT NULL DEFAULT '',
			sent_at DATETIME NULL,
			claimed_at DATETIME NULL,
			error TEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_campaign_contact (campaign_id, contact_id),
			KEY idx_campaign_status (campaign_id, status),
			KEY idx_contact (contact_id),
			KEY idx_token (token)
		) $charset_collate;";

		// Recipients can opt out of a recurring campaign series without
		// being globally unsubscribed. Rows are keyed on (contact, parent
		// campaign): a child campaign spawned by the sweeper inherits its
		// parent's opt-outs at snapshot time. Global / sitewide opt-outs
		// still flip ec_contacts.status (handled separately).
		$sql_recurring_unsubs = "CREATE TABLE $recurring_unsubs (
			contact_id BIGINT UNSIGNED NOT NULL,
			parent_campaign_id BIGINT UNSIGNED NOT NULL,
			unsubscribed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (contact_id, parent_campaign_id),
			KEY idx_parent (parent_campaign_id)
		) $charset_collate;";

		$sql_events = "CREATE TABLE $events (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			send_id BIGINT UNSIGNED NOT NULL,
			campaign_id BIGINT UNSIGNED NOT NULL,
			contact_id BIGINT UNSIGNED NOT NULL,
			type VARCHAR(20) NOT NULL,
			url VARCHAR(2048) NULL,
			user_agent VARCHAR(255) NULL,
			ip_hash CHAR(64) NULL,
			occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_send_type (send_id, type),
			KEY idx_campaign_type (campaign_id, type),
			KEY idx_contact_type (contact_id, type),
			KEY idx_occurred (occurred_at)
		) $charset_collate;";

		// Bounce / complaint log. One append-only row per reported bounce,
		// attributed to a send (and thus a campaign/issue) when we can — exactly
		// via a per-send ref echoed back by the mail layer, else heuristically to
		// the contact's most recent send. Rows with campaign_id 0 are contact-
		// level bounces we couldn't tie to an issue. Fed by Emerge Mail's
		// `emerge_mail_bounce_received` action and the public
		// `emerge_campaigns_record_bounce` action (any integrator). See
		// Bounce_Repository / Bounce_Listener.
		$sql_bounces = "CREATE TABLE $bounces (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			send_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			campaign_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			contact_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			email VARCHAR(191) NOT NULL DEFAULT '',
			type VARCHAR(20) NOT NULL DEFAULT '',
			reason VARCHAR(255) NULL,
			message_id VARCHAR(191) NULL,
			source VARCHAR(50) NOT NULL DEFAULT '',
			occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_campaign (campaign_id),
			KEY idx_contact (contact_id),
			KEY idx_email (email),
			KEY idx_message (message_id)
		) $charset_collate;";

		// Automation: a saved trigger ("new post published", optionally filtered
		// by category/taxonomy, or "new user registered") that fires a
		// template+segment send with no human involved — see
		// Automations\Post_Trigger / Automations\User_Trigger. Term-list columns
		// mirror the segments table's `rules` column: LONGTEXT, JSON-encoded,
		// nullable, decoded/validated in PHP rather than constrained in SQL.
		// `campaign_id` is only used by "new user registered" automations: the
		// one persistent campaign that every firing appends its single
		// recipient to (from before welcome emails moved onto Emerge automations — Emerge_Automations) — always
		// NULL for "new post published", which mints a fresh campaign per post.
		$sql_automations = "CREATE TABLE $automations (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(191) NOT NULL,
			trigger_type VARCHAR(20) NOT NULL DEFAULT 'new_post',
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			template_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			segment_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			from_name VARCHAR(191) NOT NULL DEFAULT '',
			from_email VARCHAR(191) NOT NULL DEFAULT '',
			include_categories LONGTEXT NULL,
			exclude_categories LONGTEXT NULL,
			include_taxonomies LONGTEXT NULL,
			exclude_taxonomies LONGTEXT NULL,
			campaign_id BIGINT UNSIGNED NULL DEFAULT NULL,
			platform_segment VARCHAR(191) NULL,
			run_count INT UNSIGNED NOT NULL DEFAULT 0,
			last_triggered_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_status (status),
			KEY idx_trigger (trigger_type)
		) $charset_collate;";

		// One row per (automation, post) that has actually fired, so a post
		// that triggers transition_post_status more than once (quick-edit,
		// REST, some meta-save flows) can never fire the same automation
		// twice. See Automation_Repository::try_record_run().
		$sql_automation_runs = "CREATE TABLE $automation_runs (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			automation_id BIGINT UNSIGNED NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL,
			campaign_id BIGINT UNSIGNED NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_automation_post (automation_id, post_id)
		) $charset_collate;";

		dbDelta( $sql_contacts );
		dbDelta( $sql_segments );
		dbDelta( $sql_segment_members );
		dbDelta( $sql_campaigns );
		dbDelta( $sql_sends );
		dbDelta( $sql_events );
		dbDelta( $sql_bounces );
		dbDelta( $sql_recurring_unsubs );
		dbDelta( $sql_automations );
		dbDelta( $sql_automation_runs );
	}

	private static function schedule_sync(): void {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			if ( ! as_has_scheduled_action( Plugin::SYNC_HOOK ) ) {
				as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, Plugin::SYNC_HOOK, array(), 'emerge-mail' );
			}
			return;
		}
		if ( ! wp_next_scheduled( Plugin::SYNC_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Plugin::SYNC_HOOK );
		}
	}
}
