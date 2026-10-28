<?php

namespace Emerge\Campaigns\Campaigns;

defined( 'ABSPATH' ) || exit;

/**
 * Per-recipient send rows. One row per (campaign_id, contact_id) pair —
 * the UNIQUE index on that pair is what makes re-running a campaign safe:
 * the snapshot insert uses INSERT IGNORE, so retries and double-clicks
 * don't duplicate sends.
 *
 * The `token` column holds a single random hex string per send that's used
 * to build per-recipient unsubscribe and view-in-browser URLs (and, in
 * Area 4, open/click tracking). The token is generated when the send row
 * is created, not at render time.
 *
 * Lifecycle: pending → sending (claimed by one worker, see claim()) →
 * sent | failed. A row is claimed atomically before wp_mail() is called, and
 * nothing ever moves a `sending` row back to `pending`: if the worker dies
 * between handing the email to the transport and recording the outcome, the
 * row is resolved by resolve_stale_claims() as failed / `delivery_unknown`
 * instead of being resent. At worst a crash loses one email; it can never
 * deliver one twice.
 */
class Send_Repository {

	public const STATUS_PENDING = 'pending';
	public const STATUS_SENDING = 'sending';
	public const STATUS_SENT    = 'sent';
	public const STATUS_FAILED  = 'failed';

	/**
	 * Error recorded on a claimed row whose worker never reported back. The
	 * email may or may not have gone out, so it is never retried.
	 */
	public const ERROR_DELIVERY_UNKNOWN = 'delivery_unknown';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_sends';
	}

	/**
	 * Snapshot a list of contact ids into pending sends for a campaign.
	 * Idempotent: existing (campaign_id, contact_id) rows are ignored,
	 * so it's safe to re-snapshot if the segment changes.
	 *
	 * @param array<int, int> $contact_ids
	 * @return int Number of new rows inserted.
	 */
	public function snapshot( int $campaign_id, array $contact_ids ): int {
		$contact_ids = array_values( array_unique( array_map( 'absint', $contact_ids ) ) );
		if ( empty( $contact_ids ) ) {
			return 0;
		}

		global $wpdb;
		$table   = self::table();
		$now     = current_time( 'mysql' );
		$rows    = array();
		$inserts = 0;

		foreach ( array_chunk( $contact_ids, 200 ) as $chunk ) {
			$values       = array();
			$placeholders = array();
			foreach ( $chunk as $cid ) {
				if ( $cid <= 0 ) {
					continue;
				}
				$placeholders[] = '(%d, %d, %s, %s, %s)';
				$values[]       = $campaign_id;
				$values[]       = $cid;
				$values[]       = self::STATUS_PENDING;
				$values[]       = bin2hex( random_bytes( 16 ) );
				$values[]       = $now;
			}
			if ( empty( $placeholders ) ) {
				continue;
			}
			$sql = 'INSERT IGNORE INTO ' . $table . ' (campaign_id, contact_id, status, token, created_at) VALUES '
				. implode( ', ', $placeholders );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Multi-row bulk insert: $sql is a $wpdb->prefix table name + statically-built placeholder string; values bound through $wpdb->prepare.
			$inserts += (int) $wpdb->query( $wpdb->prepare( $sql, $values ) );
		}

		unset( $rows );
		return $inserts;
	}

	/**
	 * Pick the next batch of pending sends for a campaign. Used by the
	 * worker between dispatches.
	 *
	 * @return array<int, array<string, mixed>> Raw rows; the worker hydrates contacts itself.
	 */
	public function pick_pending( int $campaign_id, int $limit ): array {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT id, contact_id, token FROM {$table} WHERE campaign_id = %d AND status = %s ORDER BY id ASC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $table is $wpdb->prefix + literal suffix; user params bound via prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $campaign_id, self::STATUS_PENDING, max( 1, $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %d/%s placeholders only; values bound through prepare.
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Atomically claim a pending send for this worker. Only one process can
	 * win: the UPDATE matches the row only while it is still `pending`, so a
	 * second (concurrent or retried) batch that picked the same row gets 0
	 * affected rows and must skip it.
	 */
	public function claim( int $send_id ): bool {
		global $wpdb;
		$table = self::table();
		$sql   = "UPDATE {$table} SET status = %s, claimed_at = %s WHERE id = %d AND status = %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $table is $wpdb->prefix + literal suffix; values bound via prepare.
		$claimed = $wpdb->query( $wpdb->prepare( $sql, self::STATUS_SENDING, current_time( 'mysql', true ), $send_id, self::STATUS_PENDING ) );
		return 1 === (int) $claimed;
	}

	/**
	 * Hand a claimed send back to `pending` — its batch couldn't be handed to
	 * Emerge (Platform_Dispatcher), and the next run retries it. Safe: adding
	 * a recipient to an Emerge campaign twice is a no-op there.
	 */
	public function release( int $send_id ): void {
		global $wpdb;
		$table = self::table();
		$sql   = "UPDATE {$table} SET status = %s, claimed_at = NULL WHERE id = %d AND status = %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; values bound via prepare.
		$wpdb->query( $wpdb->prepare( $sql, self::STATUS_PENDING, $send_id, self::STATUS_SENDING ) );
	}

	/**
	 * Resolve sends claimed more than $older_than_seconds ago that never got
	 * an outcome (the worker was killed mid-send). They become failed /
	 * `delivery_unknown` — never `pending` — so they are not resent.
	 *
	 * @return array<int, array{id: int, contact_id: int}> The rows resolved.
	 */
	public function resolve_stale_claims( int $campaign_id, int $older_than_seconds ): array {
		global $wpdb;
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 0, $older_than_seconds ) );
		$sql    = "SELECT id, contact_id FROM {$table} WHERE campaign_id = %d AND status = %s AND ( claimed_at IS NULL OR claimed_at < %s )"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $table is $wpdb->prefix + literal suffix; values bound via prepare.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $campaign_id, self::STATUS_SENDING, $cutoff ), ARRAY_A );

		$resolved = array();
		$update   = "UPDATE {$table} SET status = %s, error = %s WHERE id = %d AND status = %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		foreach ( (array) $rows as $row ) {
			// Guarded on `sending` so a worker that reports back at the last
			// moment keeps its real outcome.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $update built above with %d/%s placeholders only; values bound via prepare.
			$changed = $wpdb->query( $wpdb->prepare( $update, self::STATUS_FAILED, self::ERROR_DELIVERY_UNKNOWN, (int) $row['id'], self::STATUS_SENDING ) );
			if ( 1 === (int) $changed ) {
				$resolved[] = array(
					'id'         => (int) $row['id'],
					'contact_id' => (int) $row['contact_id'],
				);
			}
		}
		return $resolved;
	}

	public function mark_sent( int $send_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->update(
			self::table(),
			array(
				'status'  => self::STATUS_SENT,
				'sent_at' => current_time( 'mysql' ),
				'error'   => null,
			),
			array( 'id' => $send_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Count failed sends for a campaign, optionally filtered by recorded
	 * error string.
	 */
	public function count_failures( int $campaign_id, ?string $error_filter = null ): int {
		global $wpdb;
		$table = self::table();
		if ( null === $error_filter ) {
			$sql = "SELECT COUNT(*) FROM {$table} WHERE campaign_id = %d AND status = %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $table is $wpdb->prefix + literal suffix; user params bound via prepare.
			return (int) $wpdb->get_var( $wpdb->prepare( $sql, $campaign_id, self::STATUS_FAILED ) );
		}
		$sql = "SELECT COUNT(*) FROM {$table} WHERE campaign_id = %d AND status = %s AND error = %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $table is $wpdb->prefix + literal suffix; user params bound via prepare.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $campaign_id, self::STATUS_FAILED, $error_filter ) );
	}

	public function mark_failed( int $send_id, string $error ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->update(
			self::table(),
			array(
				'status' => self::STATUS_FAILED,
				'error'  => mb_substr( $error, 0, 65000 ),
			),
			array( 'id' => $send_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Actual row counts per status for a campaign, straight from `ec_sends`
	 * (the source of truth). Used to reconcile the campaign's cached
	 * sent/failed/total counters at finalize, so a lost per-batch increment
	 * (crash or Action Scheduler retry between marking rows and bumping the
	 * counter) can't leave the totals failing to tally.
	 *
	 * @return array{sent:int, failed:int, pending:int, sending:int, total:int}
	 */
	public function status_counts( int $campaign_id ): array {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT status, COUNT(*) AS n FROM {$table} WHERE campaign_id = %d GROUP BY status"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with a %d placeholder only; $table is $wpdb->prefix + literal suffix; value bound via prepare.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $campaign_id ), ARRAY_A );

		$by_status = array(
			self::STATUS_SENT    => 0,
			self::STATUS_FAILED  => 0,
			self::STATUS_PENDING => 0,
			self::STATUS_SENDING => 0,
		);
		foreach ( (array) $rows as $row ) {
			$status = (string) ( $row['status'] ?? '' );
			if ( array_key_exists( $status, $by_status ) ) {
				$by_status[ $status ] = (int) ( $row['n'] ?? 0 );
			}
		}

		return array(
			'sent'    => $by_status[ self::STATUS_SENT ],
			'failed'  => $by_status[ self::STATUS_FAILED ],
			'pending' => $by_status[ self::STATUS_PENDING ],
			'sending' => $by_status[ self::STATUS_SENDING ],
			'total'   => array_sum( $by_status ),
		);
	}

	public function pending_count( int $campaign_id ): int {
		return $this->count_with_status( $campaign_id, self::STATUS_PENDING );
	}

	/**
	 * Sends currently claimed by a worker (in flight, or orphaned by a dead
	 * worker until resolve_stale_claims() picks them up). A campaign isn't
	 * finished while any remain.
	 */
	public function in_flight_count( int $campaign_id ): int {
		return $this->count_with_status( $campaign_id, self::STATUS_SENDING );
	}

	private function count_with_status( int $campaign_id, string $status ): int {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT COUNT(*) FROM {$table} WHERE campaign_id = %d AND status = %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $table is $wpdb->prefix + literal suffix; user params bound via prepare.
		return (int) $wpdb->get_var(
			$wpdb->prepare( $sql, $campaign_id, $status ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %d/%s placeholders only; values bound through prepare.
		);
	}

	/**
	 * Most recent failed sends for a campaign, joined to contacts so the
	 * UI can show "who failed and why" without a second query.
	 *
	 * @return array<int, array{email: string, error: string, sent_at: ?string}>
	 */
	public function find_failures( int $campaign_id, int $limit = 50 ): array {
		global $wpdb;
		$sends    = self::table();
		$contacts = $wpdb->prefix . 'emerge_mail_contacts';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sends/$contacts are $wpdb->prefix + literal suffix.
		$sql = "SELECT c.email AS email, s.error AS error, s.sent_at AS sent_at FROM {$sends} s LEFT JOIN {$contacts} c ON c.id = s.contact_id WHERE s.campaign_id = %d AND s.status = %s ORDER BY s.id DESC LIMIT %d";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $sends/$contacts are $wpdb->prefix + literal suffix; user params bound via prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $campaign_id, self::STATUS_FAILED, max( 1, $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %d/%s placeholders only; values bound through prepare.
			ARRAY_A
		);
		return is_array( $rows ) ? array_map(
			static fn( $r ) => array(
				'email'   => (string) ( $r['email'] ?? '' ),
				'error'   => (string) ( $r['error'] ?? '' ),
				'sent_at' => isset( $r['sent_at'] ) ? ( $r['sent_at'] ?: null ) : null,
			),
			$rows
		) : array();
	}

	/**
	 * The most recent send row for a contact (any campaign), used to attribute
	 * an incoming bounce to an issue when the bounce carries no exact per-send
	 * ref. Returns the newest attempted send — a bounce follows a delivery
	 * attempt, so pending rows are ignored.
	 *
	 * @return array{id: int, campaign_id: int, contact_id: int}|null
	 */
	public function find_latest_for_contact( int $contact_id ): ?array {
		if ( $contact_id <= 0 ) {
			return null;
		}
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT id, campaign_id, contact_id FROM {$table} WHERE contact_id = %d AND status <> %s ORDER BY id DESC LIMIT 1"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $contact_id, self::STATUS_PENDING ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $table is $wpdb->prefix + literal suffix; values bound via prepare.
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'id'          => (int) $row['id'],
			'campaign_id' => (int) $row['campaign_id'],
			'contact_id'  => (int) $row['contact_id'],
		);
	}

	/**
	 * Distinct contact ids that already have a send row in a newsletter series —
	 * the parent's own send plus every child issue. Used by the recurrence
	 * sweep's "send unchanged issues to new contacts only" path to exclude
	 * everyone who has already received an issue of the series.
	 *
	 * @return array<int, int>
	 */
	public function contact_ids_in_series( int $parent_id ): array {
		if ( $parent_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sends     = self::table();
		$campaigns = $wpdb->prefix . 'emerge_mail_campaigns';
		$sql       = "SELECT DISTINCT contact_id FROM {$sends} WHERE campaign_id IN ( SELECT id FROM {$campaigns} WHERE id = %d OR parent_campaign_id = %d )"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sends/$campaigns are $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d placeholders only; $sends/$campaigns are $wpdb->prefix + literal suffix; values bound via prepare.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $parent_id, $parent_id ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * @return array{id: int, contact_id: int, campaign_id: int, token: string}|null
	 */
	public function find_by_token( string $token ): ?array {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT id, contact_id, token, campaign_id FROM {$table} WHERE token = %s LIMIT 1"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %s placeholder only; $table is $wpdb->prefix + literal suffix; $token bound via prepare.
		$row = $wpdb->get_row(
			$wpdb->prepare( $sql, $token ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %s placeholder only; $token bound through prepare.
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'id'          => (int) $row['id'],
			'contact_id'  => (int) $row['contact_id'],
			'campaign_id' => (int) $row['campaign_id'],
			'token'       => (string) $row['token'],
		);
	}
}
