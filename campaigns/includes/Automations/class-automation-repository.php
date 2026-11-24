<?php

namespace Emerge\Campaigns\Automations;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD for automations + the run-log used to make triggering idempotent.
 */
class Automation_Repository {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_automations';
	}

	public static function runs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_automation_runs';
	}

	public function find( int $id ): ?Automation {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; $id bound via prepare.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function create( array $data ): int {
		global $wpdb;
		$now = current_time( 'mysql' );

		$insert = array(
			'name'               => sanitize_text_field( (string) ( $data['name'] ?? '' ) ),
			'trigger_type'       => $this->normalize_trigger( (string) ( $data['trigger_type'] ?? Automation::TRIGGER_NEW_POST ) ),
			'status'             => $this->normalize_status( (string) ( $data['status'] ?? Automation::STATUS_ACTIVE ) ),
			'template_id'        => absint( $data['template_id'] ?? 0 ),
			'segment_id'         => absint( $data['segment_id'] ?? 0 ),
			'from_name'          => sanitize_text_field( (string) ( $data['from_name'] ?? '' ) ),
			'from_email'         => sanitize_email( (string) ( $data['from_email'] ?? '' ) ),
			'include_categories' => $this->encode_ids( $data['include_categories'] ?? array() ),
			'exclude_categories' => $this->encode_ids( $data['exclude_categories'] ?? array() ),
			'include_taxonomies' => $this->encode_pairs( $data['include_taxonomies'] ?? array() ),
			'exclude_taxonomies' => $this->encode_pairs( $data['exclude_taxonomies'] ?? array() ),
			'campaign_id'        => ! empty( $data['campaign_id'] ) ? absint( $data['campaign_id'] ) : null,
			'platform_segment'   => isset( $data['platform_segment'] ) && '' !== (string) $data['platform_segment'] ? mb_substr( (string) $data['platform_segment'], 0, 191 ) : null,
			'created_at'         => $now,
			'updated_at'         => $now,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->insert( self::table(), $insert );
		return (int) $wpdb->insert_id;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function update( int $id, array $data ): bool {
		if ( empty( $data ) ) {
			return false;
		}

		$update = array();
		if ( isset( $data['name'] ) ) {
			$update['name'] = sanitize_text_field( (string) $data['name'] );
		}
		if ( isset( $data['trigger_type'] ) ) {
			$update['trigger_type'] = $this->normalize_trigger( (string) $data['trigger_type'] );
		}
		if ( isset( $data['status'] ) ) {
			$update['status'] = $this->normalize_status( (string) $data['status'] );
		}
		if ( array_key_exists( 'template_id', $data ) ) {
			$update['template_id'] = absint( $data['template_id'] );
		}
		if ( array_key_exists( 'segment_id', $data ) ) {
			$update['segment_id'] = absint( $data['segment_id'] );
		}
		if ( isset( $data['from_name'] ) ) {
			$update['from_name'] = sanitize_text_field( (string) $data['from_name'] );
		}
		if ( isset( $data['from_email'] ) ) {
			$update['from_email'] = sanitize_email( (string) $data['from_email'] );
		}
		if ( array_key_exists( 'include_categories', $data ) ) {
			$update['include_categories'] = $this->encode_ids( $data['include_categories'] );
		}
		if ( array_key_exists( 'exclude_categories', $data ) ) {
			$update['exclude_categories'] = $this->encode_ids( $data['exclude_categories'] );
		}
		if ( array_key_exists( 'include_taxonomies', $data ) ) {
			$update['include_taxonomies'] = $this->encode_pairs( $data['include_taxonomies'] );
		}
		if ( array_key_exists( 'exclude_taxonomies', $data ) ) {
			$update['exclude_taxonomies'] = $this->encode_pairs( $data['exclude_taxonomies'] );
		}
		if ( array_key_exists( 'campaign_id', $data ) ) {
			$update['campaign_id'] = ! empty( $data['campaign_id'] ) ? absint( $data['campaign_id'] ) : null;
		}
		if ( array_key_exists( 'platform_segment', $data ) ) {
			$update['platform_segment'] = '' !== (string) $data['platform_segment'] ? mb_substr( (string) $data['platform_segment'], 0, 191 ) : null;
		}
		$update['updated_at'] = current_time( 'mysql' );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->update( self::table(), $update, array( 'id' => $id ) );
	}

	public function delete( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->delete( self::runs_table(), array( 'automation_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Paginated list for the admin list table.
	 *
	 * @param array{search?: string, status?: string, per_page?: int, page?: int, orderby?: string, order?: string} $args
	 * @return array<int, Automation>
	 */
	public function find_many( array $args = array() ): array {
		global $wpdb;
		$table              = self::table();
		[ $where, $params ] = $this->build_where( $args );
		$per_page           = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$page               = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset             = ( $page - 1 ) * $per_page;
		$orderby            = in_array( $args['orderby'] ?? '', array( 'name', 'status', 'created_at', 'last_triggered_at' ), true )
			? $args['orderby']
			: 'created_at';
		$order              = 'asc' === strtolower( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';

		$params[] = $per_page;
		$params[] = $offset;

		$sql = "SELECT * FROM {$table} WHERE {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table from $wpdb->prefix; $where built from %s/%d placeholders; $orderby allowlisted; $order in {ASC,DESC}.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %s/%d placeholders only; $params count matches dynamically (built from same $args in build_where).
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $params ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %s/%d placeholders only; values bound through prepare.
			ARRAY_A
		);
		return is_array( $rows ) ? array_map( fn( $r ) => $this->hydrate( $r ), $rows ) : array();
	}

	/**
	 * @param array{search?: string, status?: string} $args
	 */
	public function count( array $args = array() ): int {
		global $wpdb;
		$table              = self::table();
		[ $where, $params ] = $this->build_where( $args );
		if ( empty( $params ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; $where is '1=1'.
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; $where built from %s/%d placeholders matching $params.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) );
	}

	/** The automation whose ongoing ("new user registered") campaign this is. */
	public function find_by_campaign( int $campaign_id ): ?Automation {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; value bound via prepare.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE campaign_id = %d LIMIT 1", $campaign_id ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * @return array<int, Automation>
	 */
	public function find_active_by_trigger( string $trigger_type ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; values bound via prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s AND trigger_type = %s",
				Automation::STATUS_ACTIVE,
				$trigger_type
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? array_map( fn( $r ) => $this->hydrate( $r ), $rows ) : array();
	}

	/**
	 * Records that an automation fired for a post. Returns true the first
	 * time this (automation, post) pair is recorded, false on any later
	 * attempt — callers use this to skip a duplicate trigger rather than
	 * sending the campaign a second time.
	 */
	public function try_record_run( int $automation_id, int $post_id, int $campaign_id = 0 ): bool {
		global $wpdb;
		$table = self::runs_table();
		$sql   = "INSERT IGNORE INTO {$table} (automation_id, post_id, campaign_id, created_at) VALUES (%d, %d, %d, %s)";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; values bound via prepare.
		$wpdb->query( $wpdb->prepare( $sql, $automation_id, $post_id, $campaign_id, current_time( 'mysql' ) ) );
		if ( 1 !== (int) $wpdb->rows_affected ) {
			return false;
		}

		$this->bump_run_stats( $automation_id );
		return true;
	}

	/**
	 * Notes which campaign a recorded run launched, so the campaign can find
	 * the post that triggered it (post_for_campaign(), for {{post_title}}).
	 */
	public function set_run_campaign( int $automation_id, int $post_id, int $campaign_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->update( self::runs_table(), array( 'campaign_id' => $campaign_id ), array( 'automation_id' => $automation_id, 'post_id' => $post_id ) );
	}

	/**
	 * The post whose publishing launched this campaign ("new post published"
	 * automations), or 0 — any other campaign, or one launched before 2.5.0.
	 */
	public function post_for_campaign( int $campaign_id ): int {
		if ( $campaign_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		$table = self::runs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; value bound via prepare.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE campaign_id = %d LIMIT 1", $campaign_id ) );
	}

	/**
	 * Bumps `run_count`/`last_triggered_at` without touching the post-keyed
	 * `automation_runs` idempotency table — used for the manual "Send now"
	 * action, which has no triggering post and is intentionally repeatable
	 * (unlike the automatic trigger, it isn't gated by try_record_run()).
	 */
	public function bump_run_stats( int $automation_id ): void {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; values bound via prepare.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET run_count = run_count + 1, last_triggered_at = %s WHERE id = %d",
				current_time( 'mysql' ),
				$automation_id
			)
		);
		// phpcs:enable
	}

	// --- Helpers ---

	/**
	 * @param array<string, mixed> $args
	 * @return array{0:string, 1:array<int, mixed>}
	 */
	private function build_where( array $args ): array {
		$clauses = array();
		$params  = array();
		if ( ! empty( $args['search'] ) ) {
			global $wpdb;
			$like      = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$clauses[] = 'name LIKE %s';
			$params[]  = $like;
		}
		if ( ! empty( $args['status'] ) ) {
			$clauses[] = 'status = %s';
			$params[]  = $this->normalize_status( (string) $args['status'] );
		}
		return array(
			empty( $clauses ) ? '1=1' : implode( ' AND ', $clauses ),
			$params,
		);
	}

	private function normalize_trigger( string $trigger_type ): string {
		return in_array( $trigger_type, Automation::triggers(), true ) ? $trigger_type : Automation::TRIGGER_NEW_POST;
	}

	private function normalize_status( string $status ): string {
		return in_array( $status, Automation::statuses(), true ) ? $status : Automation::STATUS_ACTIVE;
	}

	/**
	 * @param mixed $ids
	 */
	private function encode_ids( $ids ): ?string {
		if ( is_string( $ids ) ) {
			$decoded = json_decode( $ids, true );
			$ids     = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $ids ) ) {
			return null;
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		return empty( $ids ) ? null : wp_json_encode( $ids );
	}

	/**
	 * @param mixed $pairs
	 */
	private function encode_pairs( $pairs ): ?string {
		if ( is_string( $pairs ) ) {
			$decoded = json_decode( $pairs, true );
			$pairs   = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $pairs ) ) {
			return null;
		}
		$clean = array();
		foreach ( $pairs as $pair ) {
			if ( ! is_array( $pair ) || empty( $pair['taxonomy'] ) || empty( $pair['term_id'] ) ) {
				continue;
			}
			$clean[] = array(
				'taxonomy' => sanitize_key( (string) $pair['taxonomy'] ),
				'term_id'  => absint( $pair['term_id'] ),
			);
		}
		return empty( $clean ) ? null : wp_json_encode( $clean );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate( array $row ): Automation {
		$decode_ids = static function ( $raw ): array {
			if ( empty( $raw ) ) {
				return array();
			}
			$decoded = json_decode( (string) $raw, true );
			return is_array( $decoded ) ? array_map( 'intval', $decoded ) : array();
		};
		$decode_pairs = static function ( $raw ): array {
			if ( empty( $raw ) ) {
				return array();
			}
			$decoded = json_decode( (string) $raw, true );
			if ( ! is_array( $decoded ) ) {
				return array();
			}
			$pairs = array();
			foreach ( $decoded as $pair ) {
				if ( ! is_array( $pair ) || empty( $pair['taxonomy'] ) || empty( $pair['term_id'] ) ) {
					continue;
				}
				$pairs[] = array(
					'taxonomy' => (string) $pair['taxonomy'],
					'term_id'  => (int) $pair['term_id'],
				);
			}
			return $pairs;
		};

		return new Automation(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['name'] ?? '' ),
			(string) ( $row['trigger_type'] ?? Automation::TRIGGER_NEW_POST ),
			(string) ( $row['status'] ?? Automation::STATUS_ACTIVE ),
			(int) ( $row['template_id'] ?? 0 ),
			(int) ( $row['segment_id'] ?? 0 ),
			(string) ( $row['from_name'] ?? '' ),
			(string) ( $row['from_email'] ?? '' ),
			$decode_ids( $row['include_categories'] ?? null ),
			$decode_ids( $row['exclude_categories'] ?? null ),
			$decode_pairs( $row['include_taxonomies'] ?? null ),
			$decode_pairs( $row['exclude_taxonomies'] ?? null ),
			(int) ( $row['run_count'] ?? 0 ),
			! empty( $row['last_triggered_at'] ) ? (string) $row['last_triggered_at'] : null,
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			! empty( $row['campaign_id'] ) ? (int) $row['campaign_id'] : null,
			isset( $row['platform_segment'] ) && '' !== (string) $row['platform_segment'] ? (string) $row['platform_segment'] : null,
		);
	}
}
