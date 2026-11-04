<?php

namespace Emerge\Campaigns\Campaigns;

use Emerge_Mail\Platform;

defined( 'ABSPATH' ) || exit;

/**
 * A campaign's real delivery status, read from Emerge.
 *
 * Once a campaign is handed to Emerge it's finished on this site (status
 * `sent`), but Emerge may still be sending it at the workspace's sending
 * speed, hold it for the daily limit, or pause it. This reads Emerge's own
 * status and stats for every round of the campaign, so the plugin shows
 * what's really happening and links to the campaign in Emerge for the
 * per-recipient lists.
 *
 * Summaries are cached per Emerge campaign: a minute while it's still
 * going out, ten minutes once it's sent (opens and clicks keep coming).
 * prime() fetches a whole list page's campaigns in one call.
 */
final class Platform_Status {

	private const CACHE_PREFIX = 'emerge_mail_campaigns_pstatus_';
	private const ACTIVE_TTL   = MINUTE_IN_SECONDS;
	private const SENT_TTL     = 10 * MINUTE_IN_SECONDS;
	/** Most ids per bulk call (Emerge's cap). */
	private const BULK_MAX = 100;

	/** Emerge statuses, most active first — a campaign shows its most active round's. */
	private const PRIORITY = array( 'sending', 'paused', 'scheduled', 'draft', 'sent' );

	/** Shown while Emerge has the campaign but can't be reached for its status. */
	public const STATUS_HANDED_OVER = 'handed_over';

	/** Set for a minute after Emerge couldn't be reached, so pages don't wait on it again. */
	private const DOWN_FLAG = 'emerge_mail_campaigns_pstatus_down';
	private const DOWN_TTL  = MINUTE_IN_SECONDS;

	/** @var array<string, array<string, mixed>> Summaries fetched this request. */
	private static array $memo = array();

	/**
	 * Fetch the Emerge summaries for these campaigns in as few calls as
	 * possible, so rendering a list doesn't make one call per row.
	 *
	 * @param array<int, Campaign> $campaigns
	 */
	public static function prime( array $campaigns ): void {
		$ids = array();
		foreach ( $campaigns as $campaign ) {
			foreach ( self::campaign_ids( $campaign ) as $id ) {
				if ( ! isset( self::$memo[ $id ] ) && ! is_array( get_transient( self::key( $id ) ) ) ) {
					$ids[ $id ] = true;
				}
			}
		}
		self::fetch( array_keys( $ids ) );
	}

	/**
	 * The campaign as Emerge sees it, across every round — or null when it
	 * wasn't sent through Emerge, or Emerge can't be reached right now.
	 *
	 * @return array{status: string, paused_reason: string, scheduled_at: ?string, total: int, sent: int, queued: int, delivered: int, failed: int, skipped: int, bounced: int, complained: int, unique_opens: int, unique_clicks: int, open_rate: float, click_rate: float, url: string, round_urls: array<int, string>}|null
	 */
	public static function for_campaign( Campaign $campaign ): ?array {
		return self::aggregate( array( $campaign ) );
	}

	/**
	 * Several campaigns' rounds as one — a newsletter series.
	 *
	 * @param array<int, Campaign> $campaigns
	 * @return array<string, mixed>|null Same shape as for_campaign().
	 */
	public static function aggregate( array $campaigns ): ?array {
		$ids = array();
		foreach ( $campaigns as $campaign ) {
			$ids = array_merge( $ids, self::campaign_ids( $campaign ) );
		}
		if ( empty( $ids ) ) {
			return null;
		}
		$summaries = self::summaries( $ids );
		if ( empty( $summaries ) ) {
			return null;
		}

		$view = array(
			'status'        => 'sent',
			'paused_reason' => '',
			'scheduled_at'  => null,
			'total'         => 0,
			'sent'          => 0,
			'queued'        => 0,
			'delivered'     => 0,
			'failed'        => 0,
			'skipped'       => 0,
			'bounced'       => 0,
			'complained'    => 0,
			'unique_opens'  => 0,
			'unique_clicks' => 0,
			'open_rate'     => 0.0,
			'click_rate'    => 0.0,
			'url'           => '',
			'round_urls'    => array(),
		);
		$rank = count( self::PRIORITY );
		foreach ( $ids as $id ) {
			$summary = $summaries[ $id ] ?? null;
			if ( ! is_array( $summary ) ) {
				continue;
			}
			$status = (string) ( $summary['status'] ?? 'sent' );
			$at     = array_search( $status, self::PRIORITY, true );
			if ( false !== $at && $at < $rank ) {
				$rank                  = $at;
				$view['status']        = $status;
				$view['paused_reason'] = (string) ( $summary['pausedReason'] ?? '' );
				$view['scheduled_at']  = isset( $summary['scheduledAt'] ) ? (string) $summary['scheduledAt'] : null;
			}
			$stats  = (array) ( $summary['stats'] ?? array() );
			$counts = (array) ( $stats['counts'] ?? array() );
			$view['total']         += (int) ( $stats['total'] ?? 0 );
			$view['sent']          += (int) ( $stats['sentOrBetter'] ?? 0 );
			$view['queued']        += (int) ( $counts['queued'] ?? 0 ) + (int) ( $counts['deferred'] ?? 0 );
			$view['delivered']     += (int) ( $counts['delivered'] ?? 0 );
			$view['failed']        += (int) ( $counts['failed'] ?? 0 );
			$view['skipped']       += (int) ( $counts['skipped'] ?? 0 );
			$view['bounced']       += (int) ( $counts['bounced'] ?? 0 );
			$view['complained']    += (int) ( $counts['complained'] ?? 0 );
			$view['unique_opens']  += (int) ( $stats['uniqueOpens'] ?? 0 );
			$view['unique_clicks'] += (int) ( $stats['uniqueClicks'] ?? 0 );
			$url                    = (string) ( $summary['url'] ?? '' );
			if ( '' !== $url ) {
				$view['round_urls'][] = $url;
				$view['url']          = $url; // The latest round's.
			}
		}
		if ( $view['sent'] > 0 ) {
			$view['open_rate']  = round( $view['unique_opens'] / $view['sent'] * 100, 1 );
			$view['click_rate'] = round( $view['unique_clicks'] / $view['sent'] * 100, 1 );
		}
		return $view;
	}

	/**
	 * The status to show for a campaign: Emerge's once it's been handed over,
	 * this site's before that.
	 *
	 * @param array<string, mixed>|null $view for_campaign()'s result.
	 */
	public static function display_status( Campaign $campaign, ?array $view ): string {
		if ( Campaign::STATUS_SENT === $campaign->status ) {
			if ( null !== $view ) {
				return (string) $view['status'];
			}
			if ( self::campaign_ids( $campaign ) ) {
				// Emerge has it, but its status couldn't be read just now.
				return self::STATUS_HANDED_OVER;
			}
		}
		return $campaign->status;
	}

	/** A human label for a display_status(). */
	public static function label( string $status ): string {
		$labels = array(
			Campaign::STATUS_DRAFT     => __( 'Draft', 'emerge-mail' ),
			Campaign::STATUS_SCHEDULED => __( 'Scheduled', 'emerge-mail' ),
			Campaign::STATUS_SENDING   => __( 'Sending', 'emerge-mail' ),
			Campaign::STATUS_PAUSED    => __( 'Paused', 'emerge-mail' ),
			Campaign::STATUS_SENT      => __( 'Sent', 'emerge-mail' ),
			Campaign::STATUS_FAILED    => __( 'Failed', 'emerge-mail' ),
			Campaign::STATUS_CANCELLED => __( 'Cancelled', 'emerge-mail' ),
			self::STATUS_HANDED_OVER   => __( 'Handed to Emerge', 'emerge-mail' ),
		);
		return $labels[ $status ] ?? ucfirst( $status );
	}

	/**
	 * Pause or resume the campaign's rounds that Emerge is sending (or has
	 * paused). Returns how many it changed.
	 *
	 * @return int|\WP_Error
	 */
	public static function set_paused( Campaign $campaign, bool $paused ) {
		$platform = self::platform();
		if ( ! $platform ) {
			return new \WP_Error( 'emerge_platform_unlinked', __( 'This site is not connected to Emerge.', 'emerge-mail' ) );
		}
		$from    = $paused ? array( 'sending', 'scheduled' ) : array( 'paused' );
		$changed = 0;
		foreach ( self::summaries( self::campaign_ids( $campaign ) ) as $id => $summary ) {
			if ( ! in_array( (string) ( $summary['status'] ?? '' ), $from, true ) ) {
				continue;
			}
			$result = $platform->pause_campaign( (string) $id, $paused );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			self::store( (string) $id, $result );
			++$changed;
		}
		return $changed;
	}

	/** Drop the cached summaries for a campaign, so the next read is fresh. */
	public static function forget( Campaign $campaign ): void {
		foreach ( self::campaign_ids( $campaign ) as $id ) {
			unset( self::$memo[ $id ] );
			delete_transient( self::key( $id ) );
		}
	}

	/**
	 * Emerge campaign ids for every round of a campaign. A welcome
	 * automation's entry (AUTOMATION_REF) isn't a campaign and is left out.
	 *
	 * @return array<int, string>
	 */
	private static function campaign_ids( Campaign $campaign ): array {
		return array_values(
			array_filter(
				$campaign->platform_ids(),
				static fn( string $id ): bool => ! str_starts_with( $id, Platform_Dispatcher::AUTOMATION_REF )
			)
		);
	}

	/**
	 * @param array<int, string> $ids
	 * @return array<string, array<string, mixed>> By id; missing when Emerge couldn't be reached.
	 */
	private static function summaries( array $ids ): array {
		$missing = array();
		foreach ( $ids as $id ) {
			if ( ! isset( self::$memo[ $id ] ) ) {
				$cached = get_transient( self::key( $id ) );
				if ( is_array( $cached ) ) {
					self::$memo[ $id ] = $cached;
				} else {
					$missing[] = $id;
				}
			}
		}
		self::fetch( $missing );
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( self::$memo[ $id ] ) ) {
				$out[ $id ] = self::$memo[ $id ];
			}
		}
		return $out;
	}

	/** @param array<int, string> $ids */
	private static function fetch( array $ids ): void {
		$platform = self::platform();
		if ( empty( $ids ) || ! $platform || get_transient( self::DOWN_FLAG ) ) {
			return;
		}
		foreach ( array_chunk( $ids, self::BULK_MAX ) as $chunk ) {
			$result = $platform->campaigns( $chunk );
			if ( is_wp_error( $result ) ) {
				// Unreachable: callers fall back to this site's status, and
				// nothing asks again for a minute — a list page doesn't wait
				// on Emerge once per row.
				set_transient( self::DOWN_FLAG, 1, self::DOWN_TTL );
				return;
			}
			foreach ( $result as $summary ) {
				self::store( (string) ( $summary['id'] ?? '' ), (array) $summary );
			}
		}
	}

	/** @param array<string, mixed> $summary */
	private static function store( string $id, array $summary ): void {
		if ( '' === $id ) {
			return;
		}
		$counts = (array) ( $summary['stats']['counts'] ?? array() );
		$done   = 'sent' === ( $summary['status'] ?? '' ) && 0 === (int) ( $counts['queued'] ?? 0 ) + (int) ( $counts['deferred'] ?? 0 );
		self::$memo[ $id ] = $summary;
		set_transient( self::key( $id ), $summary, $done ? self::SENT_TTL : self::ACTIVE_TTL );
	}

	private static function key( string $id ): string {
		return self::CACHE_PREFIX . md5( $id );
	}

	private static function platform(): ?Platform {
		$platform = \Emerge_Mail\Plugin::instance()->platform();
		return $platform && $platform->is_linked() ? $platform : null;
	}
}
