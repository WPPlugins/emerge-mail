<?php

namespace Emerge\Campaigns\Campaigns;

defined( 'ABSPATH' ) || exit;

class Campaign_Repository {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_campaigns';
	}

	public function find( int $id ): ?Campaign {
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
		$now    = current_time( 'mysql' );
		$insert = array(
			'name'                   => sanitize_text_field( (string) ( $data['name'] ?? '' ) ),
			'template_id'            => (int) ( $data['template_id'] ?? 0 ),
			'segment_id'             => (int) ( $data['segment_id'] ?? 0 ),
			'platform_segment'       => isset( $data['platform_segment'] ) && '' !== (string) $data['platform_segment'] ? mb_substr( (string) $data['platform_segment'], 0, 191 ) : null,
			'automation_id'          => ! empty( $data['automation_id'] ) ? absint( $data['automation_id'] ) : null,
			'from_name'              => sanitize_text_field( (string) ( $data['from_name'] ?? '' ) ),
			'from_email'             => sanitize_email( (string) ( $data['from_email'] ?? '' ) ),
			'status'                 => $this->normalize_status( (string) ( $data['status'] ?? Campaign::STATUS_DRAFT ) ),
			'scheduled_at'           => $data['scheduled_at'] ?? null,
			'recurrence'             => $this->normalize_recurrence( $data['recurrence'] ?? null ),
			'recurrence_day'         => Campaign::normalize_recurrence_day(
				$this->normalize_recurrence( $data['recurrence'] ?? null ),
				$data['recurrence_day'] ?? null
			),
			'recurring_last_hash'    => isset( $data['recurring_last_hash'] ) ? (string) $data['recurring_last_hash'] : null,
			'recurring_last_sent_at' => $data['recurring_last_sent_at'] ?? null,
			'send_only_if_changed'   => array_key_exists( 'send_only_if_changed', $data ) ? ( $data['send_only_if_changed'] ? 1 : 0 ) : 1,
			'send_new_contacts_if_unchanged' => array_key_exists( 'send_new_contacts_if_unchanged', $data ) ? ( $data['send_new_contacts_if_unchanged'] ? 1 : 0 ) : 0,
			'parent_campaign_id'     => isset( $data['parent_campaign_id'] ) ? (int) $data['parent_campaign_id'] : null,
			'source'                 => in_array( $data['source'] ?? '', array( Campaign::SOURCE_MANUAL, Campaign::SOURCE_AUTOMATION ), true )
				? $data['source']
				: Campaign::SOURCE_MANUAL,
			'created_at'             => $now,
			'updated_at'             => $now,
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
		// Pre-resolve recurrence so recurrence_day normalization in the same
		// payload sees the post-normalization value. If recurrence isn't being
		// updated here, fall back to the persisted one.
		$incoming_recurrence = array_key_exists( 'recurrence', $data )
			? $this->normalize_recurrence( $data['recurrence'] )
			: null;
		foreach ( $data as $key => $value ) {
			if ( in_array( $key, array( 'id', 'created_at' ), true ) ) {
				continue;
			}
			if ( 'status' === $key ) {
				$value = $this->normalize_status( (string) $value );
			}
			if ( 'name' === $key ) {
				$value = sanitize_text_field( (string) $value );
			}
			if ( 'from_name' === $key ) {
				$value = sanitize_text_field( (string) $value );
			}
			if ( 'from_email' === $key ) {
				$value = sanitize_email( (string) $value );
			}
			if ( 'recurrence' === $key ) {
				$value = $this->normalize_recurrence( $value );
			}
			if ( 'recurrence_day' === $key ) {
				$value = Campaign::normalize_recurrence_day( $incoming_recurrence, $value );
			}
			if ( 'send_only_if_changed' === $key || 'send_new_contacts_if_unchanged' === $key || 'platform_launched' === $key ) {
				$value = $value ? 1 : 0;
			}
			$update[ $key ] = $value;
		}
		$update['updated_at'] = current_time( 'mysql' );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->update( self::table(), $update, array( 'id' => $id ) );
	}

	/**
	 * Duplicate a campaign as a fresh draft. Copies the configuration
	 * (template, segment, from-name/email) but resets all sending state
	 * (status, counts, scheduled/started/finished timestamps). The new
	 * campaign has no `ec_sends` rows — those are only created when it
	 * actually starts sending.
	 */
	public function duplicate( int $id ): int {
		$original = $this->find( $id );
		if ( ! $original ) {
			return 0;
		}
		return $this->create(
			array(
				'name'        => sprintf( /* translators: %s: original campaign name */ __( '%s (copy)', 'emerge-mail' ), $original->name ),
				'template_id' => $original->template_id,
				'segment_id'  => $original->segment_id,
				'platform_segment' => $original->platform_segment,
				'from_name'   => $original->from_name,
				'from_email'  => $original->from_email,
				'status'      => Campaign::STATUS_DRAFT,
			)
		);
	}

	public function delete( int $id ): bool {
		global $wpdb;
		$sends = $wpdb->prefix . 'emerge_mail_sends';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; cascading delete.
		$wpdb->delete( $sends, array( 'campaign_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
	}

	public function increment_counts( int $id, int $sent_delta, int $failed_delta ): void {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; deltas bound via prepare.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET sent_count = sent_count + %d, failed_count = failed_count + %d, updated_at = %s WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$sent_delta,
				$failed_delta,
				current_time( 'mysql' ),
				$id
			)
		);
	}

	/**
	 * @param array{search?: string, status?: string, per_page?: int, page?: int, orderby?: string, order?: string} $args
	 * @return array<int, Campaign>
	 */
	public function find_many( array $args = array() ): array {
		global $wpdb;
		$table              = self::table();
		[ $where, $params ] = $this->build_where( $args );
		$per_page           = max( 1, (int) ( $args['per_page'] ?? 100 ) );
		$page               = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset             = ( $page - 1 ) * $per_page;
		$orderby            = in_array( $args['orderby'] ?? '', array( 'name', 'status', 'created_at', 'scheduled_at' ), true )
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

	/**
	 * Find scheduled campaigns whose `scheduled_at` is now or in the past
	 * and that haven't been started yet. Used by the periodic ticker that
	 * promotes due campaigns to `sending`.
	 *
	 * @return array<int, Campaign>
	 */
	public function find_due_scheduled(): array {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT * FROM {$table} WHERE status = %s AND scheduled_at IS NOT NULL AND scheduled_at <= %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// `scheduled_at` is stored in UTC, so compare against current UTC.
		// `current_time( 'mysql', true )` returns GMT regardless of WP's
		// configured timezone (the second arg flag).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %s placeholders only; $table is $wpdb->prefix + literal suffix; user params bound via prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, Campaign::STATUS_SCHEDULED, current_time( 'mysql', true ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %s placeholders only; values bound through prepare.
			ARRAY_A
		);
		return is_array( $rows ) ? array_map( fn( $r ) => $this->hydrate( $r ), $rows ) : array();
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
			$clauses[] = 'name LIKE %s';
			$params[]  = $like;
		}
		if ( ! empty( $args['status'] ) ) {
			$clauses[] = 'status = %s';
			$params[]  = $this->normalize_status( (string) $args['status'] );
		}
		// UI type filter — mirrors Campaign::is_newsletter() / is_broadcast()
		// in SQL. Both buckets exclude child issues (parent_campaign_id set).
		// Newsletter = currently recurring OR has recurred before (stopped
		// series stays a newsletter). Broadcast = the never-recurred remainder.
		if ( ! empty( $args['type'] ) ) {
			if ( Campaign::TYPE_NEWSLETTER === $args['type'] ) {
				$clauses[] = "parent_campaign_id IS NULL AND ( ( recurrence IS NOT NULL AND recurrence <> '' ) OR recurring_last_sent_at IS NOT NULL )";
			} elseif ( Campaign::TYPE_BROADCAST === $args['type'] ) {
				$clauses[] = "parent_campaign_id IS NULL AND ( recurrence IS NULL OR recurrence = '' ) AND recurring_last_sent_at IS NULL";
			}
		}
		return array(
			empty( $clauses ) ? '1=1' : implode( ' AND ', $clauses ),
			$params,
		);
	}

	private function normalize_status( string $status ): string {
		return in_array( $status, Campaign::statuses(), true ) ? $status : Campaign::STATUS_DRAFT;
	}

	/**
	 * Pass-through a valid recurrence string, otherwise null. Accepts either
	 * a string or null/'' from the caller.
	 *
	 * @param mixed $recurrence
	 */
	private function normalize_recurrence( $recurrence ): ?string {
		if ( ! is_string( $recurrence ) || '' === $recurrence ) {
			return null;
		}
		return in_array( $recurrence, Campaign::recurrences(), true ) ? $recurrence : null;
	}

	/**
	 * The issue number for this send within its recurring series. Used by
	 * the `{{issue_number}}` merge tag.
	 *
	 *   - One-off (not recurring, not a child) → 0 (caller resolves to '').
	 *   - Recurring parent's own first send → 1.
	 *   - Child campaign → 2 + count of older siblings (siblings with id
	 *     less than this one). Count-based — deleting an old child shifts
	 *     subsequent numbers down.
	 */
	public function recurrence_issue_number( Campaign $campaign ): int {
		if ( null === $campaign->parent_campaign_id ) {
			return $campaign->is_recurring() ? 1 : 0;
		}
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT COUNT(*) FROM {$table} WHERE parent_campaign_id = %d AND id < %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d placeholders only; values bound via prepare.
		$older = (int) $wpdb->get_var( $wpdb->prepare( $sql, $campaign->parent_campaign_id, $campaign->id ) );
		return 2 + $older;
	}

	/**
	 * All campaigns currently in `sending` status. Used by the recovery
	 * sweep to find chains whose follow-up Action Scheduler action died
	 * mid-flight (PHP timeout, OOM, fatal) and need a fresh batch queued
	 * to resume.
	 *
	 * @return array<int, Campaign>
	 */
	public function find_sending(): array {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT * FROM {$table} WHERE status = %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %s placeholder only; $table is $wpdb->prefix + literal suffix; user param bound via prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, Campaign::STATUS_SENDING ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %s placeholder only; value bound through prepare.
			ARRAY_A
		);
		return is_array( $rows ) ? array_map( fn( $r ) => $this->hydrate( $r ), $rows ) : array();
	}

	/**
	 * The most recently active issue — the campaign in `sending` or `sent`
	 * status whose send started last. Powers the dashboard "latest issue"
	 * performance widget. Ordered by `started_at` so a currently-sending or
	 * just-finished issue surfaces regardless of when it was created. Returns
	 * null when nothing has ever been sent (the widget then hides itself).
	 *
	 * Excludes campaigns tagged source = SOURCE_AUTOMATION — currently just
	 * the "new user registered" trigger's one persistent, ever-growing
	 * campaign (before welcome emails moved onto Emerge automations), which re-enters
	 * `sending` on every signup and would otherwise dominate this spotlight
	 * as a perpetual "single incremental send". A "new post published"
	 * automation's one-off campaigns (Automation_Launcher::launch()) are
	 * NOT excluded — each is a genuine broadcast event, same as a
	 * human-sent one, so it's fine for one of those to surface here.
	 */
	public function find_latest_sent_or_sending(): ?Campaign {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT * FROM {$table} WHERE status IN ( %s, %s ) AND source = %s ORDER BY started_at DESC, id DESC LIMIT 1"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %s placeholders only; $table is $wpdb->prefix + literal suffix; values bound via prepare.
		$row = $wpdb->get_row( $wpdb->prepare( $sql, Campaign::STATUS_SENDING, Campaign::STATUS_SENT, Campaign::SOURCE_MANUAL ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Recurring "parent" campaigns whose interval has elapsed since the last
	 * sent run. The sweeper rechecks template content and only spawns a new
	 * child send if the rendered output has changed.
	 *
	 * @return array<int, Campaign>
	 */
	public function find_due_recurrences(): array {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT * FROM {$table} WHERE recurrence IS NOT NULL AND recurrence <> '' AND parent_campaign_id IS NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above as a static query with zero parameters; $table is $wpdb->prefix + literal suffix.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? array_map( fn( $r ) => $this->hydrate( $r ), $rows ) : array();
	}

	/**
	 * Every send in a recurring series — the parent's own send (issue #1) plus
	 * every child issue — newest first, paginated. Powers the dedicated Issues
	 * screen. Issue numbers come from recurrence_issue_number() so they match
	 * the {{issue_number}} merge tag that went out in subject lines.
	 *
	 * @return array<int, Campaign>
	 */
	public function find_series_issues( int $parent_id, int $per_page = 50, int $page = 1 ): array {
		global $wpdb;
		$table  = self::table();
		$per    = max( 1, $per_page );
		$offset = max( 0, ( max( 1, $page ) - 1 ) * $per );
		$sql    = "SELECT * FROM {$table} WHERE id = %d OR parent_campaign_id = %d ORDER BY id DESC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- %d placeholders bound via prepare(); $table is $wpdb->prefix + literal.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $parent_id, $parent_id, $per, $offset ), ARRAY_A );
		return is_array( $rows ) ? array_map( fn( $r ) => $this->hydrate( $r ), $rows ) : array();
	}

	/**
	 * Total send count for a series (parent + children) — for Issues pagination.
	 */
	public function count_series_issues( int $parent_id ): int {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT COUNT(*) FROM {$table} WHERE id = %d OR parent_campaign_id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- %d placeholders bound via prepare(); $table is $wpdb->prefix + literal.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $parent_id, $parent_id ) );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydrate( array $row ): Campaign {
		return new Campaign(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['name'] ?? '' ),
			(int) ( $row['template_id'] ?? 0 ),
			(int) ( $row['segment_id'] ?? 0 ),
			(string) ( $row['from_name'] ?? '' ),
			(string) ( $row['from_email'] ?? '' ),
			(string) ( $row['status'] ?? Campaign::STATUS_DRAFT ),
			isset( $row['scheduled_at'] ) ? ( $row['scheduled_at'] ?: null ) : null,
			isset( $row['started_at'] ) ? ( $row['started_at'] ?: null ) : null,
			isset( $row['finished_at'] ) ? ( $row['finished_at'] ?: null ) : null,
			(int) ( $row['total_count'] ?? 0 ),
			(int) ( $row['sent_count'] ?? 0 ),
			(int) ( $row['failed_count'] ?? 0 ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			isset( $row['recurrence'] ) ? ( $row['recurrence'] ?: null ) : null,
			isset( $row['recurring_last_hash'] ) ? ( $row['recurring_last_hash'] ?: null ) : null,
			isset( $row['recurring_last_sent_at'] ) ? ( $row['recurring_last_sent_at'] ?: null ) : null,
			isset( $row['parent_campaign_id'] ) && null !== $row['parent_campaign_id'] ? (int) $row['parent_campaign_id'] : null,
			isset( $row['recurrence_day'] ) && null !== $row['recurrence_day'] ? (int) $row['recurrence_day'] : null,
			isset( $row['send_only_if_changed'] ) ? (bool) (int) $row['send_only_if_changed'] : true,
			isset( $row['send_new_contacts_if_unchanged'] ) ? (bool) (int) $row['send_new_contacts_if_unchanged'] : false,
			in_array( $row['source'] ?? '', array( Campaign::SOURCE_MANUAL, Campaign::SOURCE_AUTOMATION ), true )
				? $row['source']
				: Campaign::SOURCE_MANUAL,
			(string) ( $row['platform_id'] ?? '' ),
			! empty( $row['platform_launched'] ),
			(int) ( $row['platform_round'] ?? 0 ),
			isset( $row['platform_segment'] ) && '' !== (string) $row['platform_segment'] ? (string) $row['platform_segment'] : null,
			(int) ( $row['automation_id'] ?? 0 ),
		);
	}
}
