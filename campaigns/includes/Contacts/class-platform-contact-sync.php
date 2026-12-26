<?php

namespace Emerge\Campaigns\Contacts;

use Emerge_Mail\Platform;
use Emerge_Mail\Platform_Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps this site's contacts and Emerge's in step, both ways, on Emerge
 * Mail's changes-feed schedule (Platform_Sync, every 10 minutes):
 *  - up: contacts added or changed here since the last run go to Emerge
 *    (subscribed / unsubscribed, names, and — the first time a contact goes
 *    up — their source's label as a segment) — the first run is the initial
 *    sync after switching to Emerge Mail. Addresses Emerge reports as suppressed are mirrored here.
 *    Segment membership lives in Emerge: only membership added before the
 *    site was connected waits here, goes up once as additions, and is then
 *    cleared — later changes go straight to Emerge (Segment_Actions).
 *  - down: an unsubscribe, bounce or complaint Emerge records (from a
 *    campaign's List-Unsubscribe, a bounce report…) arrives as
 *    `emerge_mail_contact_status_changed` and is applied to the local
 *    contact. Emerge is the master copy of who may be emailed.
 * Nothing runs while the site isn't connected to Emerge.
 */
class Platform_Contact_Sync {

	public const OPTION_CURSOR      = 'emerge_mail_campaigns_contacts_cursor';
	/** Before 2.4.0: every segment name pushed, to take back ones a contact lost. */
	public const OPTION_PUSHED_TAGS = 'emerge_mail_campaigns_pushed_tags';
	/** Set once membership already in Emerge has been cleared here (2.4.0). */
	public const OPTION_SEGMENTS_IN_EMERGE = 'emerge_mail_campaigns_segments_in_emerge';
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
		// An unsubscribed contact still gets transactional email (the
		// welcome), so its bounce or complaint is recorded too.
		$suppressed_after_unsubscribe = $contact
			&& Contact::STATUS_UNSUBSCRIBED === $contact->status
			&& in_array( $local, array( Contact::STATUS_BOUNCED, Contact::STATUS_COMPLAINED ), true );
		if ( ! $contact || ( ! $contact->is_mailable() && ! $suppressed_after_unsubscribe ) ) {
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
		self::hand_segments_to_emerge();

		global $wpdb;
		$table = $wpdb->prefix . 'emerge_mail_contacts';
		$moved = 0;
		while ( $moved < self::MAX_PER_RUN ) {
			[ $after_at, $after_id ] = self::cursor();
			// Only rows last changed before this second: updated_at has
			// one-second resolution, so a change landing in the same second
			// as the cursor could otherwise sort behind it and never go up.
			$sql = "SELECT id, email, status, first_name, last_name, source, created_at, updated_at FROM {$table} WHERE ( updated_at > %s OR ( updated_at = %s AND id > %d ) ) AND updated_at < %s ORDER BY updated_at ASC, id ASC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal suffix.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built above with placeholders only; values bound via prepare.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $after_at, $after_at, $after_id, current_time( 'mysql' ), Platform::BATCH_SIZE ), ARRAY_A );
			if ( empty( $rows ) ) {
				return;
			}

			$segment_tags = $this->segment_tags( array_map( static fn( $r ) => (int) $r['id'], $rows ) );
			$batch        = array();
			$pushed_ids   = array();
			foreach ( $rows as $row ) {
				$status = (string) $row['status'];
				// Only SYNCED_STATUSES go up — and never a placeholder address
				// (a contact made before it was flagged one).
				if ( ! in_array( $status, self::SYNCED_STATUSES, true ) || Contact::is_placeholder_address( (string) $row['email'] ) ) {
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
				// The source's segment only on the contact's first trip up
				// (added since the last contact pushed). Emerge creates a
				// segment it's sent by name, so sending it with every change
				// put back a source segment deleted in Emerge.
				$source_tag = self::is_first_push( (string) $row['created_at'], (int) $row['id'], $after_at, $after_id ) ? self::source_tag( (string) $row['source'] ) : '';
				if ( '' !== $source_tag ) {
					$tags[] = $source_tag;
				}
				$pushed_ids[] = (int) $row['id'];
				$batch[]      = array(
					'email'     => (string) $row['email'],
					'status'    => $status,
					'firstName' => (string) $row['first_name'],
					'lastName'  => (string) $row['last_name'],
					// Additions only — never a removal, which would undo a
					// change made in Emerge.
					'segments'  => array( 'add' => array_values( array_unique( $tags ) ) ),
				);
			}

			if ( ! empty( $batch ) ) {
				$result = $platform->sync_contacts( $batch );
				if ( is_wp_error( $result ) ) {
					return; // Next run retries from the same cursor.
				}
				self::clear_local_membership( $pushed_ids );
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
	 * Whether a contact goes up for the first time: created after the last
	 * contact pushed (the cursor — its updated_at and id; the epoch before
	 * the first sync). A contact created in the cursor's second counts as new
	 * unless it is the cursor's own row.
	 */
	public static function is_first_push( string $created_at, int $id, string $cursor_at, int $cursor_id ): bool {
		$order = strcmp( $created_at, $cursor_at );
		return '' === $created_at || $order > 0 || ( 0 === $order && $id > $cursor_id );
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

	/**
	 * Membership that has reached Emerge isn't kept here: Emerge is where it
	 * changes from then on.
	 *
	 * @param array<int, int> $contact_ids
	 */
	private static function clear_local_membership( array $contact_ids ): void {
		global $wpdb;
		$members = $wpdb->prefix . 'emerge_mail_segment_contacts';
		foreach ( array_chunk( array_values( array_filter( array_map( 'absint', $contact_ids ) ) ), 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $members is $wpdb->prefix + literal suffix; $placeholders is a static list of %d matching $chunk.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$members} WHERE contact_id IN ({$placeholders})", ...$chunk ) );
		}
	}

	/**
	 * Once, on a site that was already connected before 2.4.0: membership
	 * the sync has already sent is in Emerge, so it's cleared here — kept,
	 * it would put back anyone later taken out of a segment in Emerge.
	 * Membership of contacts not yet sent stays and goes up with them.
	 */
	private static function hand_segments_to_emerge(): void {
		if ( get_option( self::OPTION_SEGMENTS_IN_EMERGE ) ) {
			return;
		}
		[ $after_at, $after_id ] = self::cursor();
		global $wpdb;
		$members  = $wpdb->prefix . 'emerge_mail_segment_contacts';
		$contacts = $wpdb->prefix . 'emerge_mail_contacts';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tables are $wpdb->prefix + literal suffixes; values bound via prepare.
		$wpdb->query( $wpdb->prepare( "DELETE m FROM {$members} m JOIN {$contacts} c ON c.id = m.contact_id WHERE c.updated_at < %s OR ( c.updated_at = %s AND c.id <= %d )", $after_at, $after_at, $after_id ) );
		delete_option( self::OPTION_PUSHED_TAGS );
		update_option( self::OPTION_SEGMENTS_IN_EMERGE, '1', false );
	}

	/**
	 * @return array{0: string, 1: int} Last pushed (updated_at, id).
	 */
	private static function cursor(): array {
		$parts = explode( '|', (string) get_option( self::OPTION_CURSOR, '' ) );
		return array( '' !== ( $parts[0] ?? '' ) ? $parts[0] : '1970-01-01 00:00:00', (int) ( $parts[1] ?? 0 ) );
	}
}
