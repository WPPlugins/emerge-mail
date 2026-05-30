<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Custom-table store for suppressed-notification log entries.
 *
 * Lives in its own table ({$wpdb->prefix}emerge_suppression_log) rather than
 * a CPT so log rows don't bloat wp_posts/wp_postmeta or interleave with
 * content auto-increment IDs. Pruned daily by the scheduler.
 */
class Log_Store {

	public const HOOK_PRUNE             = 'emerge_prune_suppression_log';
	public const RETENTION_DAYS_DEFAULT = 30;

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_suppression_log';
	}

	public static function create_table(): void {
		global $wpdb;
		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE $table (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at INT UNSIGNED NOT NULL,
			type VARCHAR(64) NOT NULL DEFAULT '',
			to_email VARCHAR(255) NOT NULL DEFAULT '',
			subject VARCHAR(255) NOT NULL DEFAULT '',
			context LONGTEXT NULL,
			PRIMARY KEY  (id),
			KEY idx_created (created_at),
			KEY idx_type (type)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	public static function drop_table(): void {
		global $wpdb;
		$table = self::table_name();
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Persist a suppressed-notification entry.
	 *
	 * @param array<string, mixed> $context Optional JSON-encodable detail.
	 */
	public function record( string $type, string $to_email, string $subject, array $context = array() ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; rows are append-only and not cached.
		$wpdb->insert(
			self::table_name(),
			array(
				'created_at' => time(),
				'type'       => substr( $type, 0, 64 ),
				'to_email'   => substr( (string) $to_email, 0, 255 ),
				'subject'    => substr( (string) $subject, 0, 255 ),
				'context'    => empty( $context ) ? null : wp_json_encode( $context ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * @param array{type?: string, per_page?: int, page?: int, orderby?: string, order?: string} $args
	 * @return array<int, array<string, mixed>>
	 */
	public function find( array $args = array() ): array {
		global $wpdb;
		$table    = self::table_name();
		$per_page = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;
		$orderby  = in_array( ( $args['orderby'] ?? '' ), array( 'created_at', 'type', 'to_email', 'subject' ), true )
			? $args['orderby']
			: 'created_at';
		$order    = 'asc' === strtolower( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';

		if ( ! empty( $args['type'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; $orderby is restricted to a fixed allowlist via in_array above; $order is either 'ASC' or 'DESC'.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE type = %s ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(string) $args['type'],
					$per_page,
					$offset
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; $orderby is restricted to a fixed allowlist via in_array above; $order is either 'ASC' or 'DESC'.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$per_page,
					$offset
				),
				ARRAY_A
			);
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param array{type?: string} $args
	 */
	public function count( array $args = array() ): int {
		global $wpdb;
		$table = self::table_name();
		if ( empty( $args['type'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table from $wpdb->prefix.
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table from $wpdb->prefix; type is sent through $wpdb->prepare.
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE type = %s", (string) $args['type'] ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	public function delete( int $id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; rows are not cached.
		return (int) $wpdb->delete( self::table_name(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * @param array<int, int> $ids
	 */
	public function delete_many( array $ids ): int {
		if ( empty( $ids ) ) {
			return 0;
		}
		global $wpdb;
		$ids          = array_map( 'absint', $ids );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$table        = self::table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a generated string of %d tokens; $ids are absint'd.
		$sql = $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ($placeholders)", $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql already prepared above.
		return (int) $wpdb->query( $sql );
	}

	public function purge_all(): int {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table from $wpdb->prefix.
		return (int) $wpdb->query( "TRUNCATE TABLE {$table}" );
	}

	/**
	 * Remove rows older than the retention horizon. Default 30 days; override
	 * via the `emerge_mail_log_retention_days` filter.
	 */
	public function prune(): int {
		global $wpdb;
		/** @var int $days */
		$days   = (int) apply_filters( 'emerge_mail_log_retention_days', self::RETENTION_DAYS_DEFAULT );
		$cutoff = time() - max( 1, $days ) * DAY_IN_SECONDS;
		$table  = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table from $wpdb->prefix; cutoff sent through $wpdb->prepare.
		return (int) $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %d", $cutoff ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}
}
