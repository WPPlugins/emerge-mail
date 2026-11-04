<?php

namespace Emerge\Campaigns\Analytics;

use Emerge\Campaigns\Campaigns\Campaign_Repository;
use Emerge\Campaigns\Campaigns\Platform_Status;

defined( 'ABSPATH' ) || exit;

/**
 * Campaign numbers for the plugin's summaries. Sent through Emerge, a
 * campaign's progress, opens and clicks come from Emerge (Platform_Status);
 * this site's own events — unsubscribes through its preference center, and
 * opens/clicks of campaigns sent before Emerge — are counted from
 * `emerge_mail_events`.
 *
 * Numbers are computed on demand rather than denormalised; for v1
 * volumes the queries are cheap enough (single-table COUNTs against
 * indexed columns). If/when admins start running tens of thousands of
 * campaigns, this is the seam where a materialised rollup table goes.
 */
class Stats_Calculator {

	/**
	 * One campaign's numbers — Emerge's when it was sent through Emerge
	 * (with_emerge()), plus this site's unsubscribe events.
	 *
	 * @return array{total: int, sent: int, failed: int, queued: int, bounced: int, complained: int, opens: int, unique_opens: int, clicks: int, unique_clicks: int, unsubscribes: int, unique_unsubscribes: int, open_rate: float, click_rate: float, via_emerge: bool, url: string}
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

		$local = array(
			'total'         => (int) $campaign_row['total_count'],
			'sent'          => (int) $campaign_row['sent_count'],
			'failed'        => (int) $campaign_row['failed_count'],
			'opens'         => (int) ( $by_type[ Event::TYPE_OPEN ]['total'] ?? 0 ),
			'unique_opens'  => (int) ( $by_type[ Event::TYPE_OPEN ]['uniq'] ?? 0 ),
			'clicks'        => (int) ( $by_type[ Event::TYPE_CLICK ]['total'] ?? 0 ),
			'unique_clicks' => (int) ( $by_type[ Event::TYPE_CLICK ]['uniq'] ?? 0 ),
		);
		$campaign = ( new Campaign_Repository() )->find( $campaign_id );
		$stats    = self::with_emerge( $local, $campaign ? Platform_Status::for_campaign( $campaign ) : null );

		// Total = every unsubscribe event; unique = distinct recipients. An
		// unsubscribe is a state, not a repeatable action, so the UI counts
		// unique people (a recipient can fire the event more than once).
		$stats['unsubscribes']        = (int) ( $by_type[ Event::TYPE_UNSUBSCRIBE ]['total'] ?? 0 );
		$stats['unique_unsubscribes'] = (int) ( $by_type[ Event::TYPE_UNSUBSCRIBE ]['uniq'] ?? 0 );
		return $stats;
	}

	/**
	 * Fold Emerge's numbers into this site's. Sent through Emerge, the
	 * campaign's real progress — sent, still queued, bounced — and its opens
	 * and clicks are Emerge's; this site only adds the recipients it didn't
	 * hand over (unsubscribed or invalid here) to the failed count.
	 *
	 * @param array<string, int>        $local
	 * @param array<string, mixed>|null $emerge Platform_Status view.
	 * @return array<string, mixed>
	 */
	private static function with_emerge( array $local, ?array $emerge ): array {
		$stats = $local + array(
			'queued'     => 0,
			'bounced'    => 0,
			'complained' => 0,
			'via_emerge' => false,
			'url'        => '',
		);
		if ( null !== $emerge ) {
			$stats['via_emerge']    = true;
			$stats['url']           = (string) $emerge['url'];
			$stats['total']         = (int) $emerge['total'] + $local['failed'];
			$stats['sent']          = (int) $emerge['sent'];
			$stats['queued']        = (int) $emerge['queued'];
			$stats['failed']        = $local['failed'] + (int) $emerge['failed'] + (int) $emerge['skipped'];
			$stats['bounced']       = (int) $emerge['bounced'];
			$stats['complained']    = (int) $emerge['complained'];
			// Emerge counts each recipient once.
			$stats['opens']         = $local['opens'] + (int) $emerge['unique_opens'];
			$stats['unique_opens']  = $local['unique_opens'] + (int) $emerge['unique_opens'];
			$stats['clicks']        = $local['clicks'] + (int) $emerge['unique_clicks'];
			$stats['unique_clicks'] = $local['unique_clicks'] + (int) $emerge['unique_clicks'];
		}
		$sent                = (int) $stats['sent'];
		$stats['open_rate']  = $sent > 0 ? round( $stats['unique_opens'] / $sent * 100, 1 ) : 0.0;
		$stats['click_rate'] = $sent > 0 ? round( $stats['unique_clicks'] / $sent * 100, 1 ) : 0.0;
		return $stats;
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
	 * @return array{issues:int, total:int, sent:int, failed:int, queued:int, bounced:int, complained:int, first_sent:?string, last_sent:?string, opens:int, unique_opens:int, clicks:int, unique_clicks:int, open_rate:float, click_rate:float, via_emerge:bool, url:string}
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
		$series_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $series_ids_sql, $parent_id, $parent_id ) ) );
		$repository = new Campaign_Repository();
		$series     = array_values( array_filter( array_map( array( $repository, 'find' ), $series_ids ) ) );

		$stats = self::with_emerge(
			array(
				'total'         => (int) $row['total'],
				'sent'          => (int) $row['sent'],
				'failed'        => (int) $row['failed'],
				'opens'         => (int) ( $by_type[ Event::TYPE_OPEN ]['total'] ?? 0 ),
				'unique_opens'  => (int) ( $by_type[ Event::TYPE_OPEN ]['uniq'] ?? 0 ),
				'clicks'        => (int) ( $by_type[ Event::TYPE_CLICK ]['total'] ?? 0 ),
				'unique_clicks' => (int) ( $by_type[ Event::TYPE_CLICK ]['uniq'] ?? 0 ),
			),
			Platform_Status::aggregate( $series )
		);
		$stats['issues']     = (int) $row['issues'];
		$stats['first_sent'] = $row['first_sent'] ?: null;
		$stats['last_sent']  = $row['last_sent'] ?: null;
		return $stats;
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
			'queued'        => 0,
			'bounced'       => 0,
			'complained'    => 0,
			'via_emerge'    => false,
			'url'           => '',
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
			'queued'        => 0,
			'bounced'       => 0,
			'complained'    => 0,
			'via_emerge'    => false,
			'url'           => '',
		);
	}
}
