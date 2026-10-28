<?php

namespace Emerge\Campaigns\Segments;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD for segments + membership operations for static segments.
 */
class Segment_Repository {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_segments';
	}

	public static function members_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_segment_contacts';
	}

	public function find( int $id ): ?Segment {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; $id bound via prepare.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** The first segment with this name (case-insensitive), if any. */
	public function find_by_name( string $name ): ?Segment {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; $name bound via prepare.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE LOWER(name) = LOWER(%s) ORDER BY id ASC LIMIT 1", $name ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function create( array $data ): int {
		global $wpdb;
		$now = current_time( 'mysql' );

		$insert = array(
			'name'        => sanitize_text_field( (string) ( $data['name'] ?? '' ) ),
			'description' => wp_kses_post( (string) ( $data['description'] ?? '' ) ),
			'type'        => $this->normalize_type( (string) ( $data['type'] ?? Segment::TYPE_STATIC ) ),
			'rules'       => $this->encode_rules( $data['rules'] ?? array() ),
			'created_at'  => $now,
			'updated_at'  => $now,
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
			// The name is the members' tag in Emerge — re-push them.
			$this->touch_contacts( $this->member_ids( $id ) );
		}
		if ( isset( $data['description'] ) ) {
			$update['description'] = wp_kses_post( (string) $data['description'] );
		}
		if ( isset( $data['type'] ) ) {
			$update['type'] = $this->normalize_type( (string) $data['type'] );
		}
		if ( array_key_exists( 'rules', $data ) ) {
			$update['rules'] = $this->encode_rules( $data['rules'] ?? array() );
		}
		$update['updated_at'] = current_time( 'mysql' );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->update( self::table(), $update, array( 'id' => $id ) );
	}

	public function delete( int $id ): bool {
		global $wpdb;
		// Its members lose its tag in Emerge.
		$this->touch_contacts( $this->member_ids( $id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->delete( self::members_table(), array( 'segment_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
	}

	public function duplicate( int $id ): int {
		$original = $this->find( $id );
		if ( ! $original ) {
			return 0;
		}
		/* translators: %s: original segment name */
		$copied_name = sprintf( __( '%s (copy)', 'emerge-mail' ), $original->name );
		$new_id      = $this->create(
			array(
				'name'        => $copied_name,
				'description' => $original->description,
				'type'        => $original->type,
				'rules'       => $original->rules,
			)
		);

		if ( $new_id > 0 && $original->is_static() ) {
			foreach ( $this->member_ids( $original->id ) as $contact_id ) {
				$this->add_member( $new_id, $contact_id );
			}
		}
		return $new_id;
	}

	/**
	 * Paginated list for the admin list table.
	 *
	 * @param array{search?: string, type?: string, per_page?: int, page?: int, orderby?: string, order?: string} $args
	 * @return array<int, Segment>
	 */
	public function find_many( array $args = array() ): array {
		global $wpdb;
		$table              = self::table();
		[ $where, $params ] = $this->build_where( $args );
		$per_page           = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$page               = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset             = ( $page - 1 ) * $per_page;
		$orderby            = in_array( $args['orderby'] ?? '', array( 'name', 'type', 'created_at', 'updated_at' ), true )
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
	 * @param array{search?: string, type?: string} $args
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

	// --- Static-segment membership ---

	public function add_member( int $segment_id, int $contact_id ): bool {
		global $wpdb;
		$table = self::members_table();
		$sql   = "INSERT IGNORE INTO {$table} (segment_id, contact_id, added_at) VALUES (%d, %d, %s)";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; values bound via prepare.
		$wpdb->query( $wpdb->prepare( $sql, $segment_id, $contact_id, current_time( 'mysql' ) ) );
		$this->touch_contacts( array( $contact_id ) );
		return true;
	}

	public function remove_member( int $segment_id, int $contact_id ): bool {
		global $wpdb;
		$this->touch_contacts( array( $contact_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->delete(
			self::members_table(),
			array(
				'segment_id' => $segment_id,
				'contact_id' => $contact_id,
			),
			array( '%d', '%d' )
		);
	}

	/**
	 * Replace the entire member list for a static segment in one shot.
	 *
	 * @param array<int, int> $contact_ids
	 */
	public function set_members( int $segment_id, array $contact_ids ): void {
		global $wpdb;
		// Those leaving the segment lose its tag in Emerge.
		$this->touch_contacts( $this->member_ids( $segment_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->delete( self::members_table(), array( 'segment_id' => $segment_id ), array( '%d' ) );
		foreach ( array_values( array_unique( array_map( 'absint', $contact_ids ) ) ) as $cid ) {
			if ( $cid > 0 ) {
				$this->add_member( $segment_id, $cid );
			}
		}
	}

	/**
	 * @return array<int, int>
	 */
	public function member_ids( int $segment_id ): array {
		global $wpdb;
		$table = self::members_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; $segment_id bound via prepare.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT contact_id FROM {$table} WHERE segment_id = %d", $segment_id ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * @return array<int, int> The segment IDs that the given contact belongs to (static membership only).
	 */
	public function segments_for_contact( int $contact_id ): array {
		global $wpdb;
		$table = self::members_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; $contact_id bound via prepare.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT segment_id FROM {$table} WHERE contact_id = %d", $contact_id ) );
		return array_map( 'intval', (array) $ids );
	}

	// --- Helpers ---

	/**
	 * Marks contacts as changed so the next sync to Emerge
	 * (Platform_Contact_Sync) pushes their segment tags again.
	 *
	 * @param array<int, int> $contact_ids
	 */
	private function touch_contacts( array $contact_ids ): void {
		$contact_ids = array_values( array_filter( array_map( 'absint', $contact_ids ) ) );
		if ( empty( $contact_ids ) ) {
			return;
		}
		global $wpdb;
		$contacts = $wpdb->prefix . 'emerge_mail_contacts';
		foreach ( array_chunk( $contact_ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $contacts is $wpdb->prefix + literal suffix; $placeholders is a static list of %d matching $chunk.
			$wpdb->query( $wpdb->prepare( "UPDATE {$contacts} SET updated_at = %s WHERE id IN ({$placeholders})", current_time( 'mysql' ), ...$chunk ) );
		}
	}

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
			$clauses[] = '( name LIKE %s OR description LIKE %s )';
			$params[]  = $like;
			$params[]  = $like;
		}
		if ( ! empty( $args['type'] ) ) {
			$clauses[] = 'type = %s';
			$params[]  = $this->normalize_type( (string) $args['type'] );
		}
		return array(
			empty( $clauses ) ? '1=1' : implode( ' AND ', $clauses ),
			$params,
		);
	}

	private function normalize_type( string $type ): string {
		return in_array( $type, Segment::types(), true ) ? $type : Segment::TYPE_STATIC;
	}

	/**
	 * @param array<int, array{field: string, op: string, value: mixed}>|string $rules
	 */
	private function encode_rules( $rules ): ?string {
		if ( is_string( $rules ) ) {
			$decoded = json_decode( $rules, true );
			$rules   = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $rules ) || empty( $rules ) ) {
			return null;
		}
		return wp_json_encode( $rules );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate( array $row ): Segment {
		$rules = array();
		if ( ! empty( $row['rules'] ) ) {
			$decoded = json_decode( (string) $row['rules'], true );
			if ( is_array( $decoded ) ) {
				$rules = $decoded;
			}
		}
		return new Segment(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['name'] ?? '' ),
			(string) ( $row['description'] ?? '' ),
			(string) ( $row['type'] ?? Segment::TYPE_STATIC ),
			$rules,
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
		);
	}
}
