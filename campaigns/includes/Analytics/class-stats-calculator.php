<?php

namespace Emerge\Campaigns\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Aggregations over `ec_events` + `ec_sends` for the per-campaign and
 * per-contact dashboards.
 *
 * Numbers are computed on demand rather than denormalised; for v1
 * volumes the queries are cheap enough (single-table COUNTs against
 * indexed columns). If/when admins start running tens of thousands of
 * campaigns, this is the seam where a materialised rollup table goes.
 */
class Stats_Calculator {

	/**
	 * @return array{
	 *   total: int,
	 *   sent: int,
	 *   failed: int,
	 *   opens: int,
	 *   unique_opens: int,
	 *   clicks: int,
	 *   unique_clicks: int,
	 *   unsubscribes: int,
	 *   unique_unsubscribes: int,
	 *   open_rate: float,
	 *   click_rate: float
	 * }
	 */
	public function for_campaign( int $campaign_id ): array {
		global $wpdb;
		$events   = $wpdb->prefix . 'emerge_mail_events';
		$sends    = $wpdb->prefix . 'emerge_mail_sends';
		$campaigns = $wpdb->prefix . 'emerge_mail_campaigns';

		$campaign_sql = "SELECT total_count, sent_count, failed_count FROM {$campaigns} WHERE id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $campaigns is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $campaign_sql built immediately above with %d placeholder only; $campaigns is $wpdb->prefix + literal suffix; $campaign_id bound via prepare.
		$campaign_row = $wpdb->get_row(
			$wpdb->prepare( $campaign_sql, $campaign_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $campaign_sql built with %d placeholder only; value bound through prepare.
			ARRAY_A
		);
		if ( ! is_array( $campaign_row ) ) {
			return $this->empty_stats();
		}

		$type_sql = "SELECT type, COUNT(*) AS total, COUNT(DISTINCT send_id) AS uniq FROM {$events} WHERE campaign_id = %d GROUP BY type"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $events is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $type_sql built immediately above with %d placeholder only; $events is $wpdb->prefix + literal suffix; $campaign_id bound via prepare.
		$type_counts = $wpdb->get_results(
			$wpdb->prepare( $type_sql, $campaign_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $type_sql built with %d placeholder only; value bound through prepare.
			ARRAY_A
		);

		$by_type = array();
		foreach ( (array) $type_counts as $row ) {
			$by_type[ (string) $row['type'] ] = array(
				'total' => (int) $row['total'],
				'uniq'  => (int) $row['uniq'],
			);
		}

		// Sent through Emerge: its opens and clicks are recorded there.
		$platform = self::platform_counts( array( $campaign_id ) );

		$sent          = (int) $campaign_row['sent_count'];
		$unique_opens  = (int) ( $by_type[ Event::TYPE_OPEN ]['uniq'] ?? 0 ) + $platform['unique_opens'];
		$unique_clicks = (int) ( $by_type[ Event::TYPE_CLICK ]['uniq'] ?? 0 ) + $platform['unique_clicks'];

		return array(
			'total'         => (int) $campaign_row['total_count'],
			'sent'          => $sent,
			'failed'        => (int) $campaign_row['failed_count'],
			'opens'         => (int) ( $by_type[ Event::TYPE_OPEN ]['total'] ?? 0 ) + $platform['unique_opens'],
			'unique_opens'  => $unique_opens,
			'clicks'        => (int) ( $by_type[ Event::TYPE_CLICK ]['total'] ?? 0 ) + $platform['unique_clicks'],
			'unique_clicks' => $unique_clicks,
			// Total = every unsubscribe event; unique = distinct recipients. An
			// unsubscribe is a state, not a repeatable action, so the UI counts
			// unique people (a recipient can fire the event more than once).
			'unsubscribes'        => (int) ( $by_type[ Event::TYPE_UNSUBSCRIBE ]['total'] ?? 0 ),
			'unique_unsubscribes' => (int) ( $by_type[ Event::TYPE_UNSUBSCRIBE ]['uniq'] ?? 0 ),
			'open_rate'     => $sent > 0 ? round( $unique_opens / $sent * 100, 1 ) : 0.0,
			'click_rate'    => $sent > 0 ? round( $unique_clicks / $sent * 100, 1 ) : 0.0,
		);
	}

	/**
	 * Aggregated stats across a whole newsletter series — the parent's own send
	 * (issue #1) plus every child issue. Powers the Newsletters (hub) list, so
	 * each row summarizes the series rather than just the parent campaign.
	 *
	 * Two queries: one summing the campaigns' own counters, one rolling up
	 * events across every campaign in the series. Rates use the series-wide
	 * sent total as the denominator.
	 *
	 * @return array{issues:int, total:int, sent:int, failed:int, first_sent:?string, last_sent:?string, opens:int, unique_opens:int, clicks:int, unique_clicks:int, open_rate:float, click_rate:float}
	 */
	public function for_series( int $parent_id ): array {
		global $wpdb;
		$campaigns = $wpdb->prefix . 'emerge_mail_campaigns';
		$events    = $wpdb->prefix . 'emerge_mail_events';

		// A series = the parent (id) plus its children (parent_campaign_id).
		$agg_sql = "SELECT COUNT(*) AS issues, COALESCE(SUM(sent_count),0) AS sent, COALESCE(SUM(failed_count),0) AS failed, COALESCE(SUM(total_count),0) AS total, MIN(finished_at) AS first_sent, MAX(finished_at) AS last_sent FROM {$campaigns} WHERE id = %d OR parent_campaign_id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $campaigns is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $agg_sql built immediately above with %d placeholders only; $campaigns is $wpdb->prefix + literal suffix; values bound via prepare.
		$row = $wpdb->get_row( $wpdb->prepare( $agg_sql, $parent_id, $parent_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return $this->empty_series_stats();
		}

		$type_sql = "SELECT type, COUNT(*) AS total, COUNT(DISTINCT send_id) AS uniq FROM {$events} WHERE campaign_id IN ( SELECT id FROM {$campaigns} WHERE id = %d OR parent_campaign_id = %d ) GROUP BY type"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $events/$campaigns are $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $type_sql built immediately above with %d placeholders only; $events/$campaigns are $wpdb->prefix + literal suffix; values bound via prepare.
		$type_counts = $wpdb->get_results( $wpdb->prepare( $type_sql, $parent_id, $parent_id ), ARRAY_A );

		$by_type = array();
		foreach ( (array) $type_counts as $r ) {
			$by_type[ (string) $r['type'] ] = array(
				'total' => (int) $r['total'],
				'uniq'  => (int) $r['uniq'],
			);
		}

		$series_ids_sql = "SELECT id FROM {$campaigns} WHERE id = %d OR parent_campaign_id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $campaigns is $wpdb->prefix + literal suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $series_ids_sql built immediately above with %d placeholders only; values bound via prepare.
		$platform = self::platform_counts( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $series_ids_sql, $parent_id, $parent_id ) ) ) );

		$sent          = (int) $row['sent'];
		$unique_opens  = (int) ( $by_type[ Event::TYPE_OPEN ]['uniq'] ?? 0 ) + $platform['unique_opens'];
		$unique_clicks = (int) ( $by_type[ Event::TYPE_CLICK ]['uniq'] ?? 0 ) + $platform['unique_clicks'];

		return array(
			'issues'        => (int) $row['issues'],
			'total'         => (int) $row['total'],
			'sent'          => $sent,
			'failed'        => (int) $row['failed'],
			'first_sent'    => $row['first_sent'] ?: null,
			'last_sent'     => $row['last_sent'] ?: null,
			'opens'         => (int) ( $by_type[ Event::TYPE_OPEN ]['total'] ?? 0 ) + $platform['unique_opens'],
			'unique_opens'  => $unique_opens,
			'clicks'        => (int) ( $by_type[ Event::TYPE_CLICK ]['total'] ?? 0 ) + $platform['unique_clicks'],
			'unique_clicks' => $unique_clicks,
			'open_rate'     => $sent > 0 ? round( $unique_opens / $sent * 100, 1 ) : 0.0,
			'click_rate'    => $sent > 0 ? round( $unique_clicks / $sent * 100, 1 ) : 0.0,
		);
	}

	/**
	 * Unique opens and clicks Emerge recorded for these campaigns — the ones
	 * sent through it (every round of each; Platform_Dispatcher). Read from
	 * Emerge's campaign stats, cached a few minutes per platform campaign;
	 * zero while Emerge can't be reached. Emerge counts each recipient once,
	 * so these are both the unique and the total figures.
	 *
	 * @param array<int, int> $campaign_ids
	 * @return array{unique_opens: int, unique_clicks: int}
	 */
	public static function platform_counts( array $campaign_ids ): array {
		$counts = array(
			'unique_opens'  => 0,
			'unique_clicks' => 0,
		);
		$platform = \Emerge_Mail\Plugin::instance()->platform();
		if ( empty( $campaign_ids ) || ! $platform || ! $platform->is_linked() ) {
			return $counts;
		}
		global $wpdb;
		$table        = $wpdb->prefix . 'emerge_mail_campaigns';
		$placeholders = implode( ',', array_fill( 0, count( $campaign_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; $placeholders is a static-built string of %d tokens matching $campaign_ids.
		$lists = $wpdb->get_col( $wpdb->prepare( "SELECT platform_id FROM {$table} WHERE id IN ({$placeholders}) AND platform_id IS NOT NULL AND platform_id <> ''", ...$campaign_ids ) );
		foreach ( (array) $lists as $list ) {
			foreach ( array_filter( explode( ',', (string) $list ) ) as $platform_id ) {
				$key   = 'emerge_mail_campaigns_pstats_' . md5( $platform_id );
				$stats = get_transient( $key );
				if ( ! is_array( $stats ) ) {
					// A triggered automation's entry (Platform_Dispatcher) vs a campaign round.
					$is_automation = str_starts_with( $platform_id, \Emerge\Campaigns\Campaigns\Platform_Dispatcher::AUTOMATION_REF );
					$summary       = $is_automation
						? $platform->automation( substr( $platform_id, strlen( \Emerge\Campaigns\Campaigns\Platform_Dispatcher::AUTOMATION_REF ) ) )
						: $platform->campaign( $platform_id );
					if ( is_wp_error( $summary ) ) {
						continue;
					}
					$stats = (array) ( $summary['stats'] ?? array() );
					set_transient( $key, $stats, 5 * MINUTE_IN_SECONDS );
				}
				$counts['unique_opens']  += (int) ( $stats['uniqueOpens'] ?? 0 );
				$counts['unique_clicks'] += (int) ( $stats['uniqueClicks'] ?? 0 );
			}
		}
		return $counts;
	}

	/**
	 * @return array{issues:int, total:int, sent:int, failed:int, first_sent:?string, last_sent:?string, opens:int, unique_opens:int, clicks:int, unique_clicks:int, open_rate:float, click_rate:float}
	 */
	private function empty_series_stats(): array {
		return array(
			'issues'        => 0,
			'total'         => 0,
			'sent'          => 0,
			'failed'        => 0,
			'first_sent'    => null,
			'last_sent'     => null,
			'opens'         => 0,
			'unique_opens'  => 0,
			'clicks'        => 0,
			'unique_clicks' => 0,
			'open_rate'     => 0.0,
			'click_rate'    => 0.0,
		);
	}

	/**
	 * Per-contact sent history with per-row open/click rollups. Returns up
	 * to $limit rows newest first.
	 *
	 * @return array<int, array{campaign_id: int, campaign_name: string, status: string, sent_at: ?string, opens: int, clicks: int}>
	 */
	public function for_contact( int $contact_id, int $limit = 50 ): array {
		global $wpdb;
		$sends     = $wpdb->prefix . 'emerge_mail_sends';
		$campaigns = $wpdb->prefix . 'emerge_mail_campaigns';
		$events    = $wpdb->prefix . 'emerge_mail_events';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sends/$campaigns/$events are $wpdb->prefix + literal suffix.
		$sql = "SELECT s.campaign_id AS campaign_id, c.name AS campaign_name, s.status AS status, s.sent_at AS sent_at, COALESCE(SUM(CASE WHEN e.type = %s THEN 1 ELSE 0 END), 0) AS opens, COALESCE(SUM(CASE WHEN e.type = %s THEN 1 ELSE 0 END), 0) AS clicks FROM {$sends} s JOIN {$campaigns} c ON c.id = s.campaign_id LEFT JOIN {$events} e ON e.send_id = s.id WHERE s.contact_id = %d GROUP BY s.id, s.campaign_id, c.name, s.status, s.sent_at ORDER BY s.id DESC LIMIT %d";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %s/%d placeholders only; $sends/$campaigns/$events are $wpdb->prefix + literal suffix; user params bound via prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, Event::TYPE_OPEN, Event::TYPE_CLICK, $contact_id, max( 1, $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql built with %s/%d placeholders only; values bound through prepare.
			ARRAY_A
		);

		return is_array( $rows ) ? array_map(
			static fn( array $r ) => array(
				'campaign_id'   => (int) $r['campaign_id'],
				'campaign_name' => (string) $r['campaign_name'],
				'status'        => (string) $r['status'],
				'sent_at'       => isset( $r['sent_at'] ) ? ( $r['sent_at'] ?: null ) : null,
				'opens'         => (int) $r['opens'],
				'clicks'        => (int) $r['clicks'],
			),
			$rows
		) : array();
	}

	/**
	 * @return array{total: int, sent: int, failed: int, opens: int, unique_opens: int, clicks: int, unique_clicks: int, unsubscribes: int, unique_unsubscribes: int, open_rate: float, click_rate: float}
	 */
	private function empty_stats(): array {
		return array(
			'total'         => 0,
			'sent'          => 0,
			'failed'        => 0,
			'opens'         => 0,
			'unique_opens'  => 0,
			'clicks'        => 0,
			'unique_clicks' => 0,
			'unsubscribes'        => 0,
			'unique_unsubscribes' => 0,
			'open_rate'     => 0.0,
			'click_rate'    => 0.0,
		);
	}
}
