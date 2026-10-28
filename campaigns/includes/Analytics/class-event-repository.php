<?php

namespace Emerge\Campaigns\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Writes and reads `ec_events`. Aggregations live in Stats_Calculator —
 * this class is just CRUD + a couple of contact-history queries.
 */
class Event_Repository {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_events';
	}

	/**
	 * @param array{send_id: int, campaign_id: int, contact_id: int, type: string, url?: string|null, user_agent?: string|null, ip_hash?: string|null} $data
	 */
	public function record( array $data ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; append-only event log.
		$wpdb->insert(
			self::table(),
			array(
				'send_id'     => (int) $data['send_id'],
				'campaign_id' => (int) $data['campaign_id'],
				'contact_id'  => (int) $data['contact_id'],
				'type'        => (string) $data['type'],
				'url'         => isset( $data['url'] ) ? mb_substr( (string) $data['url'], 0, 2048 ) : null,
				'user_agent'  => isset( $data['user_agent'] ) ? mb_substr( (string) $data['user_agent'], 0, 255 ) : null,
				'ip_hash'     => isset( $data['ip_hash'] ) ? (string) $data['ip_hash'] : null,
				'occurred_at' => current_time( 'mysql' ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Latest events of one type for a campaign, joined to contacts so the
	 * per-issue Activity tabs (Opens / Clicks / Unsubscribes) can show "who
	 * and when" without a second query. Newest first, limit-bounded.
	 *
	 * @return array<int, array{email: string, url: ?string, user_agent: ?string, occurred_at: ?string}>
	 */
	public function find_by_campaign( int $campaign_id, string $type, int $limit = 100 ): array {
		global $wpdb;
		$events   = self::table();
		$contacts = $wpdb->prefix . 'emerge_mail_contacts';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $events/$contacts are $wpdb->prefix + literal suffix.
		$sql = "SELECT c.email AS email, e.url AS url, e.user_agent AS user_agent, e.occurred_at AS occurred_at FROM {$events} e LEFT JOIN {$contacts} c ON c.id = e.contact_id WHERE e.campaign_id = %d AND e.type = %s ORDER BY e.id DESC LIMIT %d";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $events/$contacts are $wpdb->prefix + literal suffix; user params bound via prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $campaign_id, $type, max( 1, $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %d/%s placeholders only; values bound through prepare.
			ARRAY_A
		);
		return is_array( $rows ) ? array_map(
			static fn( $r ) => array(
				'email'       => (string) ( $r['email'] ?? '' ),
				'url'         => isset( $r['url'] ) ? ( $r['url'] ?: null ) : null,
				'user_agent'  => isset( $r['user_agent'] ) ? ( $r['user_agent'] ?: null ) : null,
				'occurred_at' => isset( $r['occurred_at'] ) ? ( $r['occurred_at'] ?: null ) : null,
			),
			$rows
		) : array();
	}

	/**
	 * One row per distinct recipient for a campaign/type — the recipient's most
	 * recent event of that type. For state-like events (unsubscribes) where a
	 * recipient may fire the event more than once, this collapses the log to
	 * unique people, newest activity first.
	 *
	 * @return array<int, array{email: string, url: ?string, user_agent: ?string, occurred_at: ?string}>
	 */
	public function find_unique_recipients_by_campaign( int $campaign_id, string $type, int $limit = 100 ): array {
		global $wpdb;
		$events   = self::table();
		$contacts = $wpdb->prefix . 'emerge_mail_contacts';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $events/$contacts are $wpdb->prefix + literal suffix.
		$sql = "SELECT c.email AS email, MAX(e.occurred_at) AS occurred_at FROM {$events} e LEFT JOIN {$contacts} c ON c.id = e.contact_id WHERE e.campaign_id = %d AND e.type = %s GROUP BY e.contact_id, c.email ORDER BY occurred_at DESC LIMIT %d";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $events/$contacts are $wpdb->prefix + literal suffix; user params bound via prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $campaign_id, $type, max( 1, $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %d/%s placeholders only; values bound through prepare.
			ARRAY_A
		);
		return is_array( $rows ) ? array_map(
			static fn( $r ) => array(
				'email'       => (string) ( $r['email'] ?? '' ),
				'url'         => null,
				'user_agent'  => null,
				'occurred_at' => isset( $r['occurred_at'] ) ? ( $r['occurred_at'] ?: null ) : null,
			),
			$rows
		) : array();
	}

	/**
	 * Latest events for a contact (across all campaigns), used by the
	 * per-contact send-history panel. Limited to keep payloads bounded.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function find_for_contact( int $contact_id, int $limit = 100 ): array {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT * FROM {$table} WHERE contact_id = %d ORDER BY id DESC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d placeholders only; $table is $wpdb->prefix + literal suffix; user params bound via prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $contact_id, max( 1, $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %d placeholders only; values bound through prepare.
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}
}
