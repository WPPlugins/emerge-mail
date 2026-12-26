<?php

namespace Emerge\Campaigns\Contacts;

defined( 'ABSPATH' ) || exit;

/**
 * Every read/write against the contacts table goes through here. No SQL in
 * any other class. Methods return Contact value objects or primitive arrays,
 * never raw rows.
 *
 * Email is the de-facto primary key from the application's point of view
 * (the table also has a numeric id for foreign keys); upserts by email are
 * the most common write path so they have a dedicated method.
 */
class Contact_Repository {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_contacts';
	}

	public function find( int $id ): ?Contact {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; $id bound via prepare.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	public function find_by_email( string $email ): ?Contact {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; $email bound via prepare.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s", $email ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Insert a new contact or update the existing one matched by email.
	 * Returns the row id.
	 *
	 * Used by Contact_Sync (idempotent re-runs over WP users / WC orders)
	 * and Contact_Importer (manual additions). Never silently flips
	 * `unsubscribed` rows back to `subscribed` — once a user opts out, only
	 * an explicit admin action should re-enable them.
	 *
	 * A placeholder address (Contact::is_placeholder_address()) is refused —
	 * 0, as for an invalid one — and an existing contact with one isn't
	 * handed back, so no path creates, enrolls or segments it.
	 *
	 * @param array<string, mixed> $data
	 */
	public function upsert_by_email( array $data ): int {
		$email = sanitize_email( (string) ( $data['email'] ?? '' ) );
		if ( '' === $email || ! is_email( $email ) || Contact::is_placeholder_address( $email ) ) {
			return 0;
		}

		$existing = $this->find_by_email( $email );
		if ( $existing ) {
			// Only a non-empty name replaces the one on file — a source with
			// no name for this person (e.g. a guest order) doesn't blank it.
			$update = array();
			foreach ( array( 'first_name', 'last_name' ) as $key ) {
				$value = isset( $data[ $key ] ) ? (string) $data[ $key ] : '';
				if ( '' !== $value && $value !== $existing->{$key} ) {
					$update[ $key ] = $value;
				}
			}
			// Allow callers to refresh source linkage without changing it.
			if ( ! empty( $data['source'] ) && '' === $existing->source ) {
				$update['source']    = (string) $data['source'];
				$update['source_id'] = isset( $data['source_id'] ) ? (int) $data['source_id'] : null;
			}
			// Cross-source resurrection: if the contact was previously
			// orphaned (we flagged them as gone because their origin record
			// disappeared) and any sync now finds them again, flip back to
			// subscribed. Recipient-driven signals — unsubscribed, bounced,
			// complained — are still respected and never overridden here.
			if ( Contact::STATUS_ORPHANED === $existing->status ) {
				$update['status']          = Contact::STATUS_SUBSCRIBED;
				$update['unsubscribed_at'] = null;
			}
			// Nothing new: leave the row (and its updated_at, which decides
			// what's pushed to Emerge next) alone.
			if ( ! empty( $update ) ) {
				$this->update( $existing->id, $update );
			}
			return $existing->id;
		}

		// A new contact from anywhere but the background collectors (which
		// skip erased people — Contact_Sync::collect()) is someone signing
		// up again after an erasure: collectors may find them from now on.
		if ( class_exists( \Emerge_Mail\Privacy::class ) ) {
			\Emerge_Mail\Privacy::forget_erased( $email );
		}

		$now = current_time( 'mysql' );

		$insert = array(
			'email'               => $email,
			'first_name'          => (string) ( $data['first_name'] ?? '' ),
			'last_name'           => (string) ( $data['last_name'] ?? '' ),
			'status'              => $this->normalize_status( $data['status'] ?? Contact::STATUS_SUBSCRIBED ),
			'source'              => $this->normalize_source( $data['source'] ?? Contact::SOURCE_MANUAL ),
			'source_id'           => isset( $data['source_id'] ) ? (int) $data['source_id'] : null,
			'consent_basis'       => isset( $data['consent_basis'] ) ? (string) $data['consent_basis'] : Contact::CONSENT_IMPORTED,
			'consent_recorded_at' => $data['consent_recorded_at'] ?? null,
			'subscribed_at'       => $data['subscribed_at'] ?? $now,
			'meta'                => isset( $data['meta'] ) && is_array( $data['meta'] ) ? wp_json_encode( $data['meta'] ) : null,
			'created_at'          => $now,
			'updated_at'          => $now,
		);

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; append-only.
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
		foreach ( $data as $key => $value ) {
			if ( in_array( $key, array( 'id', 'created_at' ), true ) ) {
				continue;
			}
			if ( 'status' === $key ) {
				$value = $this->normalize_status( (string) $value );
			}
			if ( 'source' === $key ) {
				$value = $this->normalize_source( (string) $value );
			}
			if ( 'meta' === $key && is_array( $value ) ) {
				$value = wp_json_encode( $value );
			}
			$update[ $key ] = $value;
		}
		$update['updated_at'] = current_time( 'mysql' );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->update( self::table(), $update, array( 'id' => $id ) );
	}

	public function unsubscribe( int $id ): bool {
		return $this->update(
			$id,
			array(
				'status'          => Contact::STATUS_UNSUBSCRIBED,
				'unsubscribed_at' => current_time( 'mysql' ),
			)
		);
	}

	public function delete( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$deleted_contact = false !== $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );

		$members = $wpdb->prefix . 'emerge_mail_segment_contacts';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; cleanup join rows.
		$wpdb->delete( $members, array( 'contact_id' => $id ), array( '%d' ) );

		return $deleted_contact;
	}

	/**
	 * @param array<int, int> $ids
	 */
	public function delete_many( array $ids ): int {
		if ( empty( $ids ) ) {
			return 0;
		}
		$count = 0;
		foreach ( array_map( 'absint', $ids ) as $id ) {
			if ( $id > 0 && $this->delete( $id ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * @param array<int, int> $ids
	 */
	public function unsubscribe_many( array $ids ): int {
		$count = 0;
		foreach ( array_map( 'absint', $ids ) as $id ) {
			if ( $id > 0 && $this->unsubscribe( $id ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Force a contact back to `subscribed`, clearing any unsubscribe timestamp.
	 * The manual escape hatch for suppression applied in error — chiefly a
	 * `bounced` address that was a false positive, but also `unsubscribed`,
	 * `complained`, or `orphaned`. This is an explicit operator override, so
	 * unlike the sync's resurrection path it re-subscribes regardless of the
	 * current status.
	 */
	public function subscribe( int $id ): bool {
		return $this->update(
			$id,
			array(
				'status'          => Contact::STATUS_SUBSCRIBED,
				'unsubscribed_at' => null,
			)
		);
	}

	/**
	 * @param array<int, int> $ids
	 */
	public function subscribe_many( array $ids ): int {
		$count = 0;
		foreach ( array_map( 'absint', $ids ) as $id ) {
			if ( $id > 0 && $this->subscribe( $id ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Bulk flip status from `subscribed` to `orphaned` for the given ids.
	 * Only touches currently-subscribed rows — recipient-driven states
	 * (unsubscribed / bounced / complained) are never overridden, since
	 * those signals come from the recipient and outrank our own
	 * "the source record went away" inference.
	 *
	 * Chunked at 500 to stay within MySQL placeholder limits on the IN clause.
	 *
	 * @param array<int, int> $ids
	 * @return int Number of rows actually flipped.
	 */
	public function orphan_many( array $ids ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}
		global $wpdb;
		$table = self::table();
		$now   = current_time( 'mysql', true );
		$count = 0;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "UPDATE {$table} SET status = %s, updated_at = %s WHERE id IN ({$placeholders}) AND status = %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal; $placeholders is a static-built string of %d tokens matching $chunk count.
			$params       = array_merge( array( Contact::STATUS_ORPHANED, $now ), $chunk, array( Contact::STATUS_SUBSCRIBED ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %s/%d placeholders only; $params count matches dynamically (chunk + fixed args).
			$count       += (int) $wpdb->query( $wpdb->prepare( $sql, $params ) );
		}
		return $count;
	}

	/**
	 * Filtered, paginated list for the admin list table.
	 *
	 * @param array{status?: string, source?: string, search?: string, per_page?: int, page?: int, orderby?: string, order?: string} $args
	 * @return array<int, Contact>
	 */
	public function find_many( array $args = array() ): array {
		global $wpdb;
		$table = self::table();

		[ $where, $params ] = $this->build_where( $args );

		$per_page = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;
		$orderby  = $this->normalize_orderby( $args['orderby'] ?? '' );
		$order    = 'asc' === strtolower( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';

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
	 * @param array{status?: string, source?: string, search?: string} $args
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

	/**
	 * Returns the contact ids that a dynamic segment evaluator should send
	 * to. Always filters to subscribed contacts unless the caller asks
	 * otherwise. Used by Segment_Evaluator.
	 *
	 * @param array{status?: string, source?: string, subscribed_after?: string, subscribed_before?: string, mailable_only?: bool} $args
	 * @return array<int, int>
	 */
	public function find_ids( array $args = array() ): array {
		global $wpdb;
		$table   = self::table();
		$mailable = $args['mailable_only'] ?? true;
		if ( $mailable && empty( $args['status'] ) && empty( $args['status_in'] ) ) {
			$args['status_in'] = Contact::mailable_statuses();
		}
		[ $where, $params ] = $this->build_where( $args );

		if ( empty( $params ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; $where is '1=1'.
			$ids = $wpdb->get_col( "SELECT id FROM {$table} WHERE {$where}" );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; $where built from %s/%d placeholders matching $params.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE {$where}", $params ) );
		}
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Filters a list of contact ids down to those currently mailable
	 * (Contact::mailable_statuses()) — used to exclude unsubscribed/bounced/
	 * complained contacts from a static segment's membership at the point a
	 * send audience is resolved. Segment membership itself (the join table
	 * row) is untouched; this only filters what actually gets used to send.
	 *
	 * Chunked at 500 to stay within MySQL placeholder limits on the IN clause.
	 *
	 * @param array<int, int> $ids
	 * @return array<int, int>
	 */
	public function filter_mailable_ids( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		global $wpdb;
		$table    = self::table();
		$statuses = Contact::mailable_statuses();
		$mailable = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$id_placeholders     = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$status_placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			$sql                 = "SELECT id FROM {$table} WHERE id IN ({$id_placeholders}) AND status IN ({$status_placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal; both placeholder strings are generated %d/%s tokens matching $chunk/$statuses counts.
			$params              = array_merge( $chunk, $statuses );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d/%s placeholders only; $params count matches chunk + statuses.
			$rows                = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );
			if ( is_array( $rows ) ) {
				$mailable = array_merge( $mailable, array_map( 'intval', $rows ) );
			}
		}
		return $mailable;
	}

	/**
	 * The ids whose address isn't a placeholder (Contact::is_placeholder_address()),
	 * in their original order — for campaign audiences. Chunked like
	 * filter_mailable_ids().
	 *
	 * @param array<int, int> $ids
	 * @return array<int, int>
	 */
	public function without_placeholder_addresses( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) || ! has_filter( 'emerge_mail_is_placeholder_address' ) ) {
			return $ids;
		}
		global $wpdb;
		$table       = self::table();
		$placeholder = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$id_placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal; $id_placeholders is a static list of %d matching $chunk.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, email FROM {$table} WHERE id IN ({$id_placeholders})", ...$chunk ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				if ( Contact::is_placeholder_address( (string) $row['email'] ) ) {
					$placeholder[ (int) $row['id'] ] = true;
				}
			}
		}
		return array_values( array_filter( $ids, static fn( $id ) => ! isset( $placeholder[ $id ] ) ) );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array{0:string, 1:array<int, mixed>}
	 */
	private function build_where( array $args ): array {
		$clauses = array();
		$params  = array();
		if ( ! empty( $args['status'] ) ) {
			$clauses[] = 'status = %s';
			$params[]  = $this->normalize_status( (string) $args['status'] );
		}
		// Inclusive status set — e.g. the mailable set {subscribed, soft_bounced}.
		if ( ! empty( $args['status_in'] ) && is_array( $args['status_in'] ) ) {
			$in = array_values( array_unique( array_map( fn( $s ) => $this->normalize_status( (string) $s ), $args['status_in'] ) ) );
			$ph = implode( ', ', array_fill( 0, count( $in ), '%s' ) );
			$clauses[] = "status IN ( {$ph} )";
			array_push( $params, ...$in );
		}
		// Negated-status set — the list table hides orphaned + hard-bounced
		// contacts by default unless an explicit status filter is selected.
		// Accepts a single status or an array.
		if ( ! empty( $args['status_not'] ) ) {
			$not = is_array( $args['status_not'] ) ? $args['status_not'] : array( $args['status_not'] );
			$not = array_values( array_unique( array_map( fn( $s ) => $this->normalize_status( (string) $s ), $not ) ) );
			$ph  = implode( ', ', array_fill( 0, count( $not ), '%s' ) );
			$clauses[] = "status NOT IN ( {$ph} )";
			array_push( $params, ...$not );
		}
		if ( ! empty( $args['source'] ) ) {
			$clauses[] = 'source = %s';
			$params[]  = $this->normalize_source( (string) $args['source'] );
		}
		if ( ! empty( $args['subscribed_after'] ) ) {
			$clauses[] = 'subscribed_at >= %s';
			$params[]  = (string) $args['subscribed_after'];
		}
		if ( ! empty( $args['subscribed_before'] ) ) {
			$clauses[] = 'subscribed_at < %s';
			$params[]  = (string) $args['subscribed_before'];
		}
		if ( ! empty( $args['search'] ) ) {
			global $wpdb;
			$like      = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$clauses[] = '( email LIKE %s OR first_name LIKE %s OR last_name LIKE %s )';
			$params[]  = $like;
			$params[]  = $like;
			$params[]  = $like;
		}
		return array(
			empty( $clauses ) ? '1=1' : implode( ' AND ', $clauses ),
			$params,
		);
	}

	private function normalize_orderby( string $orderby ): string {
		return in_array( $orderby, array( 'email', 'first_name', 'last_name', 'status', 'source', 'subscribed_at', 'created_at' ), true )
			? $orderby
			: 'created_at';
	}

	private function normalize_status( string $status ): string {
		return in_array( $status, Contact::statuses(), true ) ? $status : Contact::STATUS_SUBSCRIBED;
	}

	private function normalize_source( string $source ): string {
		return in_array( $source, Contact::sources(), true ) ? $source : Contact::SOURCE_MANUAL;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate( array $row ): Contact {
		$meta = array();
		if ( ! empty( $row['meta'] ) ) {
			$decoded = json_decode( (string) $row['meta'], true );
			if ( is_array( $decoded ) ) {
				$meta = $decoded;
			}
		}
		return new Contact(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['email'] ?? '' ),
			(string) ( $row['first_name'] ?? '' ),
			(string) ( $row['last_name'] ?? '' ),
			(string) ( $row['status'] ?? Contact::STATUS_SUBSCRIBED ),
			(string) ( $row['source'] ?? Contact::SOURCE_MANUAL ),
			isset( $row['source_id'] ) && null !== $row['source_id'] ? (int) $row['source_id'] : null,
			(string) ( $row['consent_basis'] ?? Contact::CONSENT_IMPORTED ),
			isset( $row['consent_recorded_at'] ) ? ( $row['consent_recorded_at'] ?: null ) : null,
			(string) ( $row['subscribed_at'] ?? '' ),
			isset( $row['unsubscribed_at'] ) ? ( $row['unsubscribed_at'] ?: null ) : null,
			$meta,
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
		);
	}
}
