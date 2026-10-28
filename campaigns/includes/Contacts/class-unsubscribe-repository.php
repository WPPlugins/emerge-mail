<?php

namespace Emerge\Campaigns\Contacts;

defined( 'ABSPATH' ) || exit;

/**
 * Per-recurring-parent unsubscribe state.
 *
 * A row in `ec_recurring_unsubscribes` means: this contact has opted out of
 * everything spawned by this parent campaign (the original recurring parent's
 * own first send + every future child the sweeper creates). Global / sitewide
 * opt-outs are still tracked separately on `ec_contacts.status`.
 *
 * Read path is hot during campaign snapshot — `find_unsubscribed_contact_ids`
 * does one query and is then intersected in PHP, instead of a per-contact
 * point lookup. Write path is cold (one row per recipient opt-out click).
 */
class Unsubscribe_Repository {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_recurring_unsubscribes';
	}

	/**
	 * Mark this contact as opted out of the parent campaign series. Idempotent
	 * via the (contact_id, parent_campaign_id) primary key — repeat clicks
	 * silently re-affirm the existing row.
	 */
	public function record( int $contact_id, int $parent_campaign_id ): void {
		if ( $contact_id <= 0 || $parent_campaign_id <= 0 ) {
			return;
		}
		global $wpdb;
		$table = self::table();
		$sql   = "INSERT INTO {$table} (contact_id, parent_campaign_id, unsubscribed_at) VALUES (%d, %d, %s) ON DUPLICATE KEY UPDATE unsubscribed_at = unsubscribed_at"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; values bound via prepare.
		$wpdb->query( $wpdb->prepare( $sql, $contact_id, $parent_campaign_id, current_time( 'mysql', true ) ) );
	}

	public function is_unsubscribed( int $contact_id, int $parent_campaign_id ): bool {
		if ( $contact_id <= 0 || $parent_campaign_id <= 0 ) {
			return false;
		}
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT 1 FROM {$table} WHERE contact_id = %d AND parent_campaign_id = %d LIMIT 1"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d placeholders only; values bound via prepare.
		return null !== $wpdb->get_var( $wpdb->prepare( $sql, $contact_id, $parent_campaign_id ) );
	}

	/**
	 * All contact ids that have opted out of this parent. Used at snapshot
	 * time to filter the audience down before inserting `ec_sends` rows —
	 * one query instead of N point lookups.
	 *
	 * @return array<int, int>
	 */
	public function find_unsubscribed_contact_ids( int $parent_campaign_id ): array {
		if ( $parent_campaign_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT contact_id FROM {$table} WHERE parent_campaign_id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d placeholder only; value bound via prepare.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $parent_campaign_id ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Cumulative number of contacts that have opted out of this parent's
	 * recurring series (across the parent's own send and every child run).
	 * Surfaced read-only on the recurring parent's edit screen.
	 */
	public function count_unsubscribed( int $parent_campaign_id ): int {
		if ( $parent_campaign_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT COUNT(*) FROM {$table} WHERE parent_campaign_id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d placeholder only; value bound via prepare.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $parent_campaign_id ) );
	}
}
