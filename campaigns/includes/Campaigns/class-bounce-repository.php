<?php

namespace Emerge\Campaigns\Campaigns;

defined( 'ABSPATH' ) || exit;

/**
 * Append-only bounce / complaint log (`ec_bounces`). One row per reported
 * bounce. Written by Bounce_Listener (from Emerge Mail's action and the public
 * `emerge_campaigns_record_bounce` action); read by the per-issue Activity
 * "Bounces" tab.
 *
 * A bounce is really a fact about an address, so attribution to a campaign is
 * best-effort: the listener stamps campaign_id / send_id when it can resolve
 * them (exact via a per-send ref, else the contact's most recent send), and
 * leaves them 0 for a contact-level bounce with no matching send.
 */
class Bounce_Repository {

	public const TYPE_HARD      = 'hard';
	public const TYPE_SOFT      = 'soft';
	public const TYPE_COMPLAINT = 'complaint';
	public const TYPE_OTHER     = 'other';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_bounces';
	}

	/**
	 * Coerce an arbitrary disposition/type string to one of our known buckets.
	 * Unknown values fall back to 'other' so integrations can push anything
	 * without us silently dropping it.
	 */
	public static function normalize_type( string $type ): string {
		$type = strtolower( trim( $type ) );
		return in_array( $type, array( self::TYPE_HARD, self::TYPE_SOFT, self::TYPE_COMPLAINT ), true )
			? $type
			: self::TYPE_OTHER;
	}

	/**
	 * Insert a bounce row. Idempotent when a message_id is supplied: a repeat
	 * webhook delivery of the same (message_id, type) is skipped so provider
	 * retries don't double-count. Returns the new row id, or 0 when skipped.
	 *
	 * @param array{send_id?:int, campaign_id?:int, contact_id?:int, email:string, type:string, reason?:?string, message_id?:?string, source?:string, occurred_at?:string} $data
	 */
	public function record( array $data ): int {
		global $wpdb;
		$table      = self::table();
		$message_id = isset( $data['message_id'] ) ? mb_substr( (string) $data['message_id'], 0, 191 ) : '';

		if ( '' !== $message_id ) {
			$type = self::normalize_type( (string) ( $data['type'] ?? '' ) );
			$sql  = "SELECT id FROM {$table} WHERE message_id = %s AND type = %s LIMIT 1"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %s placeholders only; $table is $wpdb->prefix + literal suffix; values bound via prepare.
			if ( null !== $wpdb->get_var( $wpdb->prepare( $sql, $message_id, $type ) ) ) {
				return 0;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; append-only log.
		$wpdb->insert(
			$table,
			array(
				'send_id'     => (int) ( $data['send_id'] ?? 0 ),
				'campaign_id' => (int) ( $data['campaign_id'] ?? 0 ),
				'contact_id'  => (int) ( $data['contact_id'] ?? 0 ),
				'email'       => mb_substr( (string) ( $data['email'] ?? '' ), 0, 191 ),
				'type'        => self::normalize_type( (string) ( $data['type'] ?? '' ) ),
				'reason'      => isset( $data['reason'] ) ? mb_substr( (string) $data['reason'], 0, 255 ) : null,
				'message_id'  => '' !== $message_id ? $message_id : null,
				'source'      => mb_substr( (string) ( $data['source'] ?? '' ), 0, 50 ),
				'occurred_at' => ! empty( $data['occurred_at'] ) ? (string) $data['occurred_at'] : current_time( 'mysql' ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Bounces attributed to one campaign/issue, newest first, limit-bounded.
	 *
	 * @return array<int, array{email:string, type:string, reason:?string, occurred_at:?string}>
	 */
	public function find_by_campaign( int $campaign_id, int $limit = 100 ): array {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT email, type, reason, occurred_at FROM {$table} WHERE campaign_id = %d ORDER BY id DESC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $campaign_id, max( 1, $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d placeholders only; $table is $wpdb->prefix + literal suffix; values bound via prepare.
		return is_array( $rows ) ? array_map(
			static fn( $r ) => array(
				'email'       => (string) ( $r['email'] ?? '' ),
				'type'        => (string) ( $r['type'] ?? '' ),
				'reason'      => isset( $r['reason'] ) ? ( $r['reason'] ?: null ) : null,
				'occurred_at' => isset( $r['occurred_at'] ) ? ( $r['occurred_at'] ?: null ) : null,
			),
			$rows
		) : array();
	}

	public function count_by_campaign( int $campaign_id ): int {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT COUNT(*) FROM {$table} WHERE campaign_id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with a %d placeholder only; $table is $wpdb->prefix + literal suffix; value bound via prepare.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $campaign_id ) );
	}
}
