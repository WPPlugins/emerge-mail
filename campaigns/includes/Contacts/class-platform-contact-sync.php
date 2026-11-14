<?php

namespace Emerge\Campaigns\Contacts;

use Emerge_Mail\Platform;
use Emerge_Mail\Platform_Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps this site's contacts and Emerge's in step, both ways, on Emerge
 * Mail's changes-feed schedule (Platform_Sync, every 10 minutes):
 *  - up: contacts added or changed here since the last run go to Emerge
 *    (subscribed / unsubscribed, names, and tags: their source's label and
 *    each static segment they're in — Emerge's segments) — the first run is
 *    the initial sync after switching to Emerge Mail. Addresses Emerge
 *    reports as suppressed are mirrored here.
 *  - down: an unsubscribe, bounce or complaint Emerge records (from a
 *    campaign's List-Unsubscribe, a bounce report…) arrives as
 *    `emerge_mail_contact_status_changed` and is applied to the local
 *    contact. Emerge is the master copy of who may be emailed.
 * Nothing runs while the site isn't connected to Emerge.
 */
class Platform_Contact_Sync {

	public const OPTION_CURSOR      = 'emerge_mail_campaigns_contacts_cursor';
	/** Every tag name pushed so far, to take back the ones a contact loses. */
	public const OPTION_PUSHED_TAGS = 'emerge_mail_campaigns_pushed_tags';
	/** Contacts pushed per run (in Emerge-sized batches). */
	private const MAX_PER_RUN = 5 * Platform::BATCH_SIZE;

	/**
	 * Local statuses that go up to Emerge. Orphaned contacts (their source
	 * no longer knows them) and local bounces and complaints stay here —
	 * only subscribe state goes up; Emerge holds its own bounce record.
	 */
	public const SYNCED_STATUSES = array( Contact::STATUS_SUBSCRIBED, Contact::STATUS_SOFT_BOUNCED, Contact::STATUS_UNSUBSCRIBED );

	/** Emerge status → local status. */
	private const FROM_PLATFORM = array(
		'unsubscribed' => Contact::STATUS_UNSUBSCRIBED,
		'bounced'      => Contact::STATUS_BOUNCED,
		'complained'   => Contact::STATUS_COMPLAINED,
	);

	public function __construct(
		private ?Contact_Repository $contacts = null,
	) {
		$this->contacts ??= new Contact_Repository();
	}

	public function register(): void {
		add_action( 'emerge_mail_contact_status_changed', array( $this, 'apply_status' ), 10, 2 );
		add_action( Platform_Sync::HOOK, array( $this, 'push' ), 20 );
	}

	private static function platform(): ?Platform {
		return \Emerge_Mail\Plugin::instance()->platform();
	}

	/**
	 * Emerge says this address may no longer be emailed — or, `subscribed`,
	 * that it lifted a bounce that rested on its own pre-send check (the
	 * domain takes mail again): only a bounce is undone here, never an
	 * unsubscribe or a complaint.
	 */
	public function apply_status( string $email, string $status ): void {
		if ( 'subscribed' === $status ) {
			$contact = '' !== $email ? $this->contacts->find_by_email( $email ) : null;
			if ( $contact && Contact::STATUS_BOUNCED === $contact->status ) {
				$this->contacts->update( $contact->id, array( 'status' => Contact::STATUS_SUBSCRIBED ) );
			}
			return;
		}
		$local = self::FROM_PLATFORM[ $status ] ?? '';
		if ( '' === $local || '' === $email ) {
			return;
		}
		$contact = $this->contacts->find_by_email( $email );
		if ( ! $contact || ! $contact->is_mailable() ) {
			return;
		}
		if ( Contact::STATUS_UNSUBSCRIBED === $local ) {
			$this->contacts->unsubscribe( $contact->id );
		} else {
			$this->contacts->update( $contact->id, array( 'status' => $local ) );
		}
	}

	/** Pushes contacts added or changed since the last run. */
	public function push(): void {
		$platform = self::platform();
		if ( ! $platform || ! $platform->is_linked() ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'emerge_mail_contacts';
		$moved = 0;
		while ( $moved < self::MAX_PER_RUN ) {
			[ $after_at, $after_id ] = self::cursor();
			// Only rows last changed before this second: updated_at has
			// one-second resolution, so a change landing in the same second
			// as the cursor could otherwise sort behind it and never go up.
			$sql = "SELECT id, email, status, first_name, last_name, source, updated_at FROM {$table} WHERE ( updated_at > %s OR ( updated_at = %s AND id > %d ) ) AND updated_at < %s ORDER BY updated_at ASC, id ASC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built above with placeholders only; values bound via prepare.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $after_at, $after_at, $after_id, current_time( 'mysql' ), Platform::BATCH_SIZE ), ARRAY_A );
			if ( empty( $rows ) ) {
				return;
			}

			$segment_tags = $this->segment_tags( array_map( static fn( $r ) => (int) $r['id'], $rows ) );
			$known_tags   = self::pushed_tags();
			$batch        = array();
			foreach ( $rows as $row ) {
				$status = (string) $row['status'];
				// Only SYNCED_STATUSES go up.
				if ( ! in_array( $status, self::SYNCED_STATUSES, true ) ) {
					continue;
				}
				if ( in_array( $status, array( Contact::STATUS_SUBSCRIBED, Contact::STATUS_SOFT_BOUNCED ), true ) ) {
					$status = 'subscribed';
				} elseif ( Contact::STATUS_UNSUBSCRIBED === $status ) {
					$status = 'unsubscribed';
				} else {
					continue;
				}
				$tags = $segment_tags[ (int) $row['id'] ] ?? array();
				$source_tag = self::source_tag( (string) $row['source'] );
				if ( '' !== $source_tag ) {
					$tags[] = $source_tag;
				}
				$tags       = array_values( array_unique( $tags ) );
				$known_tags = array_values( array_unique( array_merge( $known_tags, $tags ) ) );
				$batch[]    = array(
					'email'     => (string) $row['email'],
					'status'    => $status,
					'firstName' => (string) $row['first_name'],
					'lastName'  => (string) $row['last_name'],
					'segments'  => array(
						'add'    => $tags,
						// Tags this site has given out that the contact no
						// longer has (left a segment, segment renamed).
						'remove' => array_values( array_diff( self::pushed_tags(), $tags ) ),
					),
				);
			}

			if ( ! empty( $batch ) ) {
				$result = $platform->sync_contacts( $batch );
				if ( is_wp_error( $result ) ) {
					return; // Next run retries from the same cursor.
				}
				update_option( self::OPTION_PUSHED_TAGS, $known_tags, false );
				foreach ( (array) ( $result['suppressed'] ?? array() ) as $suppressed ) {
					$this->apply_status( (string) ( $suppressed['email'] ?? '' ), (string) ( $suppressed['status'] ?? '' ) );
				}
			}

			$last = end( $rows );
			update_option( self::OPTION_CURSOR, $last['updated_at'] . '|' . $last['id'], false );
			$moved += count( $rows );
		}
	}

	/**
	 * The tag a contact's source becomes in Emerge — the source's label
	 * ("WooCommerce customers"), an integration's own source name
	 * (e.g. "icft-video-store"), or none for contacts added by hand.
	 */
	public static function source_tag( string $source ): string {
		if ( '' === $source || Contact::SOURCE_MANUAL === $source ) {
			return '';
		}
		$labels = array(
			Contact::SOURCE_SUBSCRIBE => __( 'Subscribe form', 'emerge-mail' ),
			Contact::SOURCE_WEBHOOK   => __( 'Subscribe webhook', 'emerge-mail' ),
		);
		foreach ( \Emerge\Campaigns\Admin\Settings_Screen::available_sources() as $key => $info ) {
			$labels[ $key ] = (string) $info['label'];
		}
		return $labels[ $source ] ?? $source;
	}

	/**
	 * Static segment names per contact — each becomes a tag in Emerge.
	 *
	 * @param array<int, int> $contact_ids
	 * @return array<int, array<int, string>>
	 */
	private function segment_tags( array $contact_ids ): array {
		if ( empty( $contact_ids ) ) {
			return array();
		}
		global $wpdb;
		$members      = $wpdb->prefix . 'emerge_mail_segment_contacts';
		$segments     = $wpdb->prefix . 'emerge_mail_segments';
		$placeholders = implode( ',', array_fill( 0, count( $contact_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tables are $wpdb->prefix + literal suffixes; $placeholders is a static list of %d matching $contact_ids.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.contact_id, s.name FROM {$members} m JOIN {$segments} s ON s.id = m.segment_id WHERE s.type = 'static' AND m.contact_id IN ({$placeholders})", ...$contact_ids ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['contact_id'] ][] = (string) $row['name'];
		}
		return $out;
	}

	/** @return array<int, string> Every tag name this site has pushed. */
	private static function pushed_tags(): array {
		$tags = get_option( self::OPTION_PUSHED_TAGS, array() );
		return is_array( $tags ) ? array_values( array_map( 'strval', $tags ) ) : array();
	}

	/**
	 * @return array{0: string, 1: int} Last pushed (updated_at, id).
	 */
	private static function cursor(): array {
		$parts = explode( '|', (string) get_option( self::OPTION_CURSOR, '' ) );
		return array( '' !== ( $parts[0] ?? '' ) ? $parts[0] : '1970-01-01 00:00:00', (int) ( $parts[1] ?? 0 ) );
	}
}
