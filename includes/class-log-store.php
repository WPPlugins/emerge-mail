<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Custom-table store for plugin event log entries — the single Activity Log
 * capturing suppressions, send errors, bounces, and successful sends through
 * connected mailboxes.
 *
 * Lives in its own table ({$wpdb->prefix}emerge_mail_event_log) rather than
 * a CPT so log rows don't bloat wp_posts/wp_postmeta or interleave with
 * content auto-increment IDs. Pruned daily by the scheduler.
 *
 * The `type` column follows a `category.subcategory[.detail]` dot
 * convention. See `Event` for the namespace catalog.
 */
class Log_Store {

	public const HOOK_PRUNE             = 'emerge_mail_prune_event_log';

	/**
	 * Default retention horizon for routine rows (sends, soft bounces, errors,
	 * suppression notices). A debugging/audit window; override via the
	 * `emerge_mail_log_retention_days` filter. Hard bounces and complaints are
	 * kept far longer — see BOUNCE_RETENTION_DAYS_DEFAULT.
	 */
	public const RETENTION_DAYS_DEFAULT = 30;

	/**
	 * Retention horizon for hard bounces and complaints. These are the
	 * recipient-suppression signal and a near-permanent fact (an invalid
	 * mailbox doesn't become valid), so they outlive the general window —
	 * otherwise a dead address would be retried every general-retention cycle,
	 * producing repeat bounces that hurt sender reputation. Override via the
	 * `emerge_mail_bounce_retention_days` filter.
	 */
	public const BOUNCE_RETENTION_DAYS_DEFAULT = 365;

	public const SEVERITY_INFO    = 'info';
	public const SEVERITY_WARNING = 'warning';
	public const SEVERITY_ERROR   = 'error';

	/**
	 * Suffix of the previous table name (`{prefix}emerge_suppression_log`).
	 * Detected and renamed in place on first boot after upgrade.
	 */
	private const LEGACY_TABLE_SUFFIX = 'emerge_suppression_log';

	/**
	 * Old prune hook name; retired when the table renamed. Unscheduled in
	 * the migration to avoid an orphan WP-Cron entry.
	 */
	private const LEGACY_PRUNE_HOOK = 'emerge_prune_suppression_log';

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_event_log';
	}

	public static function create_table(): void {
		global $wpdb;
		self::maybe_migrate_legacy_table();

		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE $table (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at INT UNSIGNED NOT NULL,
			type VARCHAR(64) NOT NULL DEFAULT '',
			severity VARCHAR(16) NOT NULL DEFAULT 'info',
			to_email VARCHAR(255) NOT NULL DEFAULT '',
			subject VARCHAR(255) NOT NULL DEFAULT '',
			connection_id VARCHAR(64) NULL,
			message_id VARCHAR(255) NULL,
			provider VARCHAR(32) NOT NULL DEFAULT '',
			mailbox_email VARCHAR(255) NOT NULL DEFAULT '',
			from_email VARCHAR(255) NOT NULL DEFAULT '',
			context LONGTEXT NULL,
			PRIMARY KEY  (id),
			KEY idx_created (created_at),
			KEY idx_type (type),
			KEY idx_severity (severity),
			KEY idx_provider (provider),
			KEY idx_to_email (to_email(191))
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		// Rename existing rows that used the pre-namespace type strings
		// (`comments.*`, `updates.*`, `user_account.*`, `new_user.*`) into
		// the new `suppression.*` namespace. One-time UPDATE, gated by the
		// presence of any unprefixed row so it's idempotent.
		self::maybe_rename_legacy_types();
	}

	/**
	 * Renames `{prefix}emerge_suppression_log` to `{prefix}emerge_mail_event_log`
	 * on first run after the 1.1.0 upgrade. Skips silently when the new table
	 * already exists or the old one doesn't.
	 */
	private static function maybe_migrate_legacy_table(): void {
		global $wpdb;
		$new_table = self::table_name();
		$legacy    = $wpdb->prefix . self::LEGACY_TABLE_SUFFIX;

		if ( $new_table === $legacy ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- INFORMATION_SCHEMA introspection.
		$legacy_exists = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s', DB_NAME, $legacy )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- INFORMATION_SCHEMA introspection.
		$new_exists = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s', DB_NAME, $new_table )
		);

		if ( $legacy_exists > 0 && 0 === $new_exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Migration rename: both names built from $wpdb->prefix + fixed suffixes.
			$wpdb->query( "RENAME TABLE {$legacy} TO {$new_table}" );
		}

		// Old prune hook may still be on the WP-Cron schedule; unschedule
		// it so it doesn't fire with no handler attached after the rename.
		wp_clear_scheduled_hook( self::LEGACY_PRUNE_HOOK );
	}

	/**
	 * One-time rename of existing rows: the suppression entries used to
	 * be stored under `comments.*`, `updates.*`, `user_account.*`,
	 * `new_user.*`. They now live under `suppression.*`. Gated by the
	 * presence of any unprefixed row so we don't pay the UPDATE cost on
	 * already-migrated sites.
	 */
	private static function maybe_rename_legacy_types(): void {
		global $wpdb;
		$table = self::table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix + literal; no user input.
		$pending = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$table} WHERE type LIKE 'comments.%' OR type LIKE 'updates.%' OR type LIKE 'user_account.%' OR type LIKE 'new_user.%'"
		);
		// phpcs:enable
		if ( $pending <= 0 ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; the UPDATE has no user input.
		$wpdb->query(
			"UPDATE {$table}
			 SET type = CONCAT('suppression.', type)
			 WHERE type LIKE 'comments.%'
			    OR type LIKE 'updates.%'
			    OR type LIKE 'user_account.%'
			    OR type LIKE 'new_user.%'"
		);
		// phpcs:enable
	}

	public static function drop_table(): void {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix + literal.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	/**
	 * Persist an event entry. Fires `emerge_mail_event_logged` with the
	 * hydrated Event after a successful insert.
	 *
	 * @param array<string, mixed> $context Optional JSON-encodable detail.
	 */
	public function record(
		string $type,
		string $to_email,
		string $subject,
		array $context = array(),
		string $severity = self::SEVERITY_INFO,
		?string $connection_id = null,
		?string $message_id = null,
		string $provider = '',
		string $mailbox_email = '',
		string $from_email = ''
	): void {
		global $wpdb;
		$created_at = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; rows are append-only and not cached.
		$inserted = $wpdb->insert(
			self::table_name(),
			array(
				'created_at'    => $created_at,
				'type'          => substr( $type, 0, 64 ),
				'severity'      => self::normalize_severity( $severity ),
				'to_email'      => substr( (string) $to_email, 0, 255 ),
				'subject'       => substr( (string) $subject, 0, 255 ),
				'connection_id' => null === $connection_id ? null : substr( $connection_id, 0, 64 ),
				'message_id'    => null === $message_id ? null : substr( $message_id, 0, 255 ),
				'provider'      => substr( $provider, 0, 32 ),
				'mailbox_email' => substr( $mailbox_email, 0, 255 ),
				'from_email'    => substr( $from_email, 0, 255 ),
				'context'       => empty( $context ) ? null : wp_json_encode( $context ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( false === $inserted ) {
			return;
		}

		$id    = (int) $wpdb->insert_id;
		$event = new Event(
			$id,
			$created_at,
			$type,
			self::normalize_severity( $severity ),
			(string) $to_email,
			(string) $subject,
			$connection_id,
			$message_id,
			$provider,
			$mailbox_email,
			$from_email,
			$context,
		);

		/**
		 * Fires after a new event-log row is written. Receives the fully
		 * hydrated Event so subscribers don't need to re-query the DB.
		 * Use `$event->type_starts_with('send.bounce.hard.')` to filter
		 * by namespace.
		 *
		 * @param Event $event
		 */
		do_action( 'emerge_mail_event_logged', $event );
	}

	private static function normalize_severity( string $severity ): string {
		return in_array( $severity, array( self::SEVERITY_INFO, self::SEVERITY_WARNING, self::SEVERITY_ERROR ), true )
			? $severity
			: self::SEVERITY_INFO;
	}

	/**
	 * @param array{type?: string, severity?: string, provider?: string, search?: string, per_page?: int, page?: int, orderby?: string, order?: string} $args
	 * @return array<int, array<string, mixed>>
	 */
	public function find( array $args = array() ): array {
		global $wpdb;
		$table    = self::table_name();
		$per_page = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;
		$orderby  = in_array( ( $args['orderby'] ?? '' ), array( 'created_at', 'type', 'severity', 'to_email', 'subject', 'provider' ), true )
			? $args['orderby']
			: 'created_at';
		$order    = 'asc' === strtolower( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';

		[ $where, $params ] = $this->build_where( $args );
		$params[]           = $per_page;
		$params[]           = $offset;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; $orderby restricted via allowlist; $order is 'ASC'/'DESC'; $where + user params bound via prepare (placeholders live inside the interpolated $where, so the static count looks off).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param array{type?: string, severity?: string, provider?: string, search?: string} $args
	 */
	public function count( array $args = array() ): int {
		global $wpdb;
		$table              = self::table_name();
		[ $where, $params ] = $this->build_where( $args );

		if ( empty( $params ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; $where is a static '1=1' in this branch.
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; placeholders live inside the interpolated $where, so the static check sees none; user params bound via prepare.
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params )
		);
		// phpcs:enable
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array{0:string, 1:array<int, mixed>}
	 */
	private function build_where( array $args ): array {
		$clauses = array();
		$params  = array();

		if ( ! empty( $args['type'] ) ) {
			// Allow prefix-match (`send.bounce.`) so callers can scope by
			// namespace without enumerating every leaf type.
			$type = (string) $args['type'];
			if ( str_ends_with( $type, '.' ) ) {
				$clauses[] = 'type LIKE %s';
				global $wpdb;
				$params[] = $wpdb->esc_like( $type ) . '%';
			} else {
				$clauses[] = 'type = %s';
				$params[]  = $type;
			}
		}
		if ( ! empty( $args['severity'] ) ) {
			$clauses[] = 'severity = %s';
			$params[]  = self::normalize_severity( (string) $args['severity'] );
		}
		if ( ! empty( $args['provider'] ) ) {
			$clauses[] = 'provider = %s';
			$params[]  = (string) $args['provider'];
		}
		if ( ! empty( $args['search'] ) ) {
			// Substring match on the recipient address (uses the to_email index
			// as a prefix scan; a leading wildcard still filters correctly).
			global $wpdb;
			$clauses[] = 'to_email LIKE %s';
			$params[]  = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
		}

		return array(
			empty( $clauses ) ? '1=1' : implode( ' AND ', $clauses ),
			$params,
		);
	}

	/**
	 * Distinct provider slugs present in the log, for building the
	 * provider-filter dropdown. Empty providers (suppressions) are excluded.
	 *
	 * @return array<int, string>
	 */
	public function distinct_providers(): array {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; no user input.
		$rows = $wpdb->get_col( "SELECT DISTINCT provider FROM {$table} WHERE provider <> '' ORDER BY provider ASC" );
		return is_array( $rows ) ? array_map( 'strval', $rows ) : array();
	}

	/**
	 * Aggregate successful sends in the window (since, until], grouped by the
	 * connection identity (provider + mailbox + from). Feeds the daily usage
	 * report, which used to read a dedicated counter option — now it's derived
	 * straight from the log's `send.success` rows.
	 *
	 * @return array<int, array{provider: string, mailbox_email: string, from_email: string, count: int}>
	 */
	public function aggregate_sends( int $since, int $until ): array {
		global $wpdb;
		$table = self::table_name();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; values bound via prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT provider, mailbox_email, from_email, COUNT(*) AS cnt
				 FROM {$table}
				 WHERE type = %s AND created_at > %d AND created_at <= %d
				 GROUP BY provider, mailbox_email, from_email",
				Send_Event_Types::SENT,
				$since,
				$until
			),
			ARRAY_A
		);
		// phpcs:enable
		if ( ! is_array( $rows ) ) {
			return array();
		}
		return array_map(
			static function ( $r ): array {
				return array(
					'provider'      => (string) ( $r['provider'] ?? '' ),
					'mailbox_email' => (string) ( $r['mailbox_email'] ?? '' ),
					'from_email'    => (string) ( $r['from_email'] ?? '' ),
					'count'         => (int) ( $r['cnt'] ?? 0 ),
				);
			},
			$rows
		);
	}

	/**
	 * Find the most recent successful-send row carrying a given provider
	 * message id. Used to correlate an inbound webhook bounce back to the
	 * original send so the bounce row inherits its connection / subject /
	 * mailbox / from. Returns null when there's no match.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find_by_message_id( string $message_id ): ?array {
		if ( '' === $message_id ) {
			return null;
		}
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; values bound via prepare.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE message_id = %s AND type = %s ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$message_id,
				Send_Event_Types::SENT
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Fetch a single row by id, or null when it doesn't exist.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find_by_id( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		global $wpdb;
		$table = self::table_name();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; id bound via prepare.
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Undo a soft-to-hard promotion for $email: remove the synthetic
	 * `send.bounce.hard.repeated_soft` row(s), which lifts suppression, and
	 * delete just the single most recent soft bounce. That drops the windowed
	 * soft count below the threshold so the address can send again, while leaving
	 * the rest of the bounce history intact and granting one more delivery attempt
	 * before it could be re-promoted — margin for a recipient that has recovered.
	 * Returns the number of rows removed.
	 */
	public function reset_soft_promotion( string $email ): int {
		$email = trim( $email );
		if ( '' === $email ) {
			return 0;
		}
		global $wpdb;
		$table   = self::table_name();
		$deleted = 0;

		// 1. Remove the synthetic hard promotion(s) — this is what lifts
		//    suppression for the address.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; values bound via prepare.
		$deleted += (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE to_email = %s AND type = %s",
				$email,
				Send_Event_Types::BOUNCE_HARD_REPEATED_SOFT
			)
		);

		// 2. Drop only the latest soft bounce, so the consecutive-soft streak
		//    falls one below the threshold rather than resetting to zero.
		$soft_like = $wpdb->esc_like( Send_Event_Types::BOUNCE_SOFT ) . '%';
		$deleted  += (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE to_email = %s AND type LIKE %s ORDER BY id DESC LIMIT 1",
				$email,
				$soft_like
			)
		);
		// phpcs:enable

		return $deleted;
	}

	/**
	 * Find the most recent successful-send row to a given recipient, optionally
	 * narrowed by the sending mailbox and original subject. Backs bounce
	 * correlation for transports that can't round-trip a provider message id —
	 * notably the Gmail bridge, whose DSNs carry only the recipient, mailbox,
	 * and original subject. Matching is gated on recipient (+ mailbox when
	 * known); the subject is a tiebreaker, not a filter, because DSN subject
	 * parsing is lossy. Returns null when nothing matches — i.e. the bounce is
	 * for mail we never sent through a connected mailbox.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find_sent( string $email, string $mailbox = '', string $subject = '' ): ?array {
		$email = trim( $email );
		if ( '' === $email ) {
			return null;
		}
		global $wpdb;
		$table = self::table_name();

		$clauses = array( 'type = %s', 'to_email = %s' );
		$params  = array( Send_Event_Types::SENT, $email );
		if ( '' !== $mailbox ) {
			$clauses[] = 'mailbox_email = %s';
			$params[]  = $mailbox;
		}
		$where = implode( ' AND ', $clauses );

		// Prefer the row whose subject matches the bounced message, then the
		// most recent send. The subject ranks results; it never excludes them.
		if ( '' !== $subject ) {
			$order    = 'ORDER BY ( subject = %s ) DESC, id DESC';
			$params[] = substr( $subject, 0, 255 );
		} else {
			$order = 'ORDER BY id DESC';
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $table from $wpdb->prefix; $where/$order are generated clause strings; all values bound via prepare.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where} {$order} LIMIT 1",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Number of soft bounces logged for $email within the trailing $window_days.
	 * Backs soft-to-hard promotion. Counts the generic `send.bounce.soft` type
	 * and its subtypes (e.g. `…soft.mailbox_full`).
	 *
	 * Deliberately window-based rather than "since the last successful send":
	 * transports that accept-then-bounce (notably the Gmail bridge, and any
	 * provider that reports async bounces) log a `send.success` at relay-accept
	 * time and the soft DSN arrives later, so a "reset on success" streak would
	 * never grow past one. A trailing window measures persistence directly — a
	 * mailbox that keeps producing soft DSNs is effectively dead regardless of
	 * interleaved accepts — and old bounces age out on their own.
	 */
	public function recent_soft_count( string $email, int $window_days ): int {
		$email = trim( $email );
		if ( '' === $email || $window_days <= 0 ) {
			return 0;
		}
		global $wpdb;
		$table = self::table_name();

		$since     = time() - ( $window_days * DAY_IN_SECONDS );
		$soft_like = $wpdb->esc_like( Send_Event_Types::BOUNCE_SOFT ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; values bound via prepare.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE to_email = %s AND created_at > %d AND type LIKE %s",
				$email,
				$since,
				$soft_like
			)
		);
		// phpcs:enable
	}

	/**
	 * When the most recent send attempt (success or provider error) was
	 * logged, if within the last $within_seconds — else null. Backs the
	 * "Only when bulk sending" throttle (Orchestrator::should_rotate()), which
	 * runs on every wp_mail() call, so it reads only a few-seconds slice of
	 * the `created_at` index. Bounce rows are excluded: webhook bounces arrive
	 * asynchronously and say nothing about when the site last sent.
	 */
	public function last_send_attempt_at( int $within_seconds ): ?int {
		global $wpdb;
		$table = self::table_name();

		$since      = time() - max( 1, $within_seconds );
		$error_like = $wpdb->esc_like( 'send.error.' ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; values bound via prepare.
		$last = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT created_at FROM {$table} WHERE created_at >= %d AND ( type = %s OR type LIKE %s ) ORDER BY created_at DESC LIMIT 1",
				$since,
				Send_Event_Types::SENT,
				$error_like
			)
		);
		// phpcs:enable
		return null === $last ? null : (int) $last;
	}

	/**
	 * Whether $email has any logged bounce of one of the given type prefixes.
	 * Backs the opt-in recipient-suppression check, so it must be cheap — it's
	 * an existence probe (`SELECT 1 ... LIMIT 1`) on the `to_email` index.
	 *
	 * @param array<int, string> $type_prefixes Event-log `type` prefixes, e.g.
	 *                                          `send.bounce.hard` (matches that
	 *                                          type and its subtypes).
	 */
	public function email_has_bounce( string $email, array $type_prefixes ): bool {
		$email = trim( $email );
		if ( '' === $email || empty( $type_prefixes ) ) {
			return false;
		}
		global $wpdb;
		$table   = self::table_name();
		$clauses = array();
		$params  = array( $email );
		foreach ( $type_prefixes as $prefix ) {
			$clauses[] = 'type LIKE %s';
			$params[]  = $wpdb->esc_like( (string) $prefix ) . '%';
		}
		$type_where = implode( ' OR ', $clauses );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; $type_where is generated `type LIKE %s` clauses; all values bound via prepare.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$table} WHERE to_email = %s AND ( {$type_where} ) LIMIT 1",
				$params
			)
		);
		// phpcs:enable
		return null !== $found;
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix.
		return (int) $wpdb->query( "TRUNCATE TABLE {$table}" );
	}

	/**
	 * Remove expired rows. Two horizons: hard bounces and complaints (the
	 * suppression signal) are kept for BOUNCE_RETENTION_DAYS_DEFAULT (365 days,
	 * `emerge_mail_bounce_retention_days`); everything else for
	 * RETENTION_DAYS_DEFAULT (30 days, `emerge_mail_log_retention_days`).
	 */
	public function prune(): int {
		global $wpdb;
		$table = self::table_name();

		/** @var int $days */
		$days   = (int) apply_filters( 'emerge_mail_log_retention_days', self::RETENTION_DAYS_DEFAULT );
		$cutoff = time() - max( 1, $days ) * DAY_IN_SECONDS;

		/** @var int $bounce_days */
		$bounce_days   = (int) apply_filters( 'emerge_mail_bounce_retention_days', self::BOUNCE_RETENTION_DAYS_DEFAULT );
		$bounce_cutoff = time() - max( 1, $bounce_days ) * DAY_IN_SECONDS;

		$hard_like     = $wpdb->esc_like( Send_Event_Types::BOUNCE_HARD ) . '%';
		$complaint_like = $wpdb->esc_like( Send_Event_Types::BOUNCE_COMPLAINT ) . '%';

		$deleted = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix; cutoffs and LIKE patterns bound via prepare.
		// Hard bounces + complaints on the long horizon.
		$deleted += (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < %d AND ( type LIKE %s OR type LIKE %s )",
				$bounce_cutoff,
				$hard_like,
				$complaint_like
			)
		);
		// Everything else on the general horizon.
		$deleted += (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < %d AND NOT ( type LIKE %s OR type LIKE %s )",
				$cutoff,
				$hard_like,
				$complaint_like
			)
		);
		// phpcs:enable

		return $deleted;
	}
}
