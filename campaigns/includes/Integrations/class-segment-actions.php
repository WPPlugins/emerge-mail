<?php

namespace Emerge\Campaigns\Integrations;

use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;
use Emerge\Campaigns\Segments\Segment_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Public actions that let other plugins tag contacts — each tag is a segment
 * in Emerge (synced as a contact tag):
 *
 *   do_action( 'emerge_campaigns_add_to_segment', string $email, string|int $segment, array $contact = array() );
 *   do_action( 'emerge_campaigns_remove_from_segment', string $email, string|int $segment );
 *
 * $segment is the tag name (created on first use), or — as before — the id
 * of an existing static segment here.
 *
 * Adding upserts the contact by email (optional $contact keys: first_name,
 * last_name, source) with the same "legitimate interest" consent basis as
 * the WordPress-user sync, then adds the membership. It never changes an
 * existing contact's status — someone who unsubscribed, bounced or
 * complained stays that way (they're still added to the segment, and still
 * excluded from sends). Both actions are idempotent. A missing segment id, a
 * dynamic segment, or an invalid email, is logged and otherwise ignored.
 *
 * A `source` the plugin doesn't know (e.g. 'icft-video-store') is stored as
 * given and registered as an integration source, so it shows up in the
 * Contacts source filter and segment rules (Contact::sources()).
 */
final class Segment_Actions {

	public const ACTION_ADD    = 'emerge_campaigns_add_to_segment';
	public const ACTION_REMOVE = 'emerge_campaigns_remove_from_segment';

	public function __construct(
		private ?Contact_Repository $contacts = null,
		private ?Segment_Repository $segments = null,
	) {
		$this->contacts ??= new Contact_Repository();
		$this->segments ??= new Segment_Repository();
	}

	public function register(): void {
		add_action( self::ACTION_ADD, array( $this, 'add' ), 10, 3 );
		add_action( self::ACTION_REMOVE, array( $this, 'remove' ), 10, 2 );
	}

	/**
	 * @param mixed $email
	 * @param mixed $segment Tag name, or a static segment's id.
	 * @param mixed $contact Optional first_name, last_name, source.
	 */
	public function add( $email, $segment = 0, $contact = array() ): void {
		$email      = sanitize_email( (string) $email );
		$segment_id = $this->resolve( $segment, true );
		if ( ! $this->static_segment_ok( $segment_id, $email, self::ACTION_ADD ) ) {
			return;
		}
		$contact = is_array( $contact ) ? $contact : array();

		$data = array(
			'email'         => $email,
			'consent_basis' => Contact::CONSENT_LEGITIMATE_INTEREST,
		);
		// Only non-empty names: an empty value would blank an existing name.
		foreach ( array( 'first_name', 'last_name' ) as $key ) {
			$value = isset( $contact[ $key ] ) ? sanitize_text_field( (string) $contact[ $key ] ) : '';
			if ( '' !== $value ) {
				$data[ $key ] = $value;
			}
		}
		$source = isset( $contact['source'] ) ? Contact::register_integration_source( (string) $contact['source'] ) : '';
		if ( '' !== $source ) {
			$data['source'] = $source;
		}

		$contact_id = $this->contacts->upsert_by_email( $data );
		if ( $contact_id <= 0 ) {
			return;
		}
		$this->segments->add_member( $segment_id, $contact_id );
		self::sync_soon();
	}

	/**
	 * @param mixed $email
	 * @param mixed $segment Tag name, or a static segment's id.
	 */
	public function remove( $email, $segment = 0 ): void {
		$email      = sanitize_email( (string) $email );
		$segment_id = $this->resolve( $segment, false );
		if ( 0 === $segment_id && is_string( $segment ) && ! ctype_digit( $segment ) ) {
			return; // A tag nobody has yet — nothing to remove.
		}
		if ( ! $this->static_segment_ok( $segment_id, $email, self::ACTION_REMOVE ) ) {
			return;
		}
		$existing = $this->contacts->find_by_email( $email );
		if ( $existing ) {
			$this->segments->remove_member( $segment_id, $existing->id );
			self::sync_soon();
		}
	}

	/**
	 * Pushes the change to Emerge on the next cron tick rather than at the
	 * next 10-minute sync — a purchase tagged now can be emailed now.
	 */
	private static function sync_soon(): void {
		if ( ! wp_next_scheduled( \Emerge_Mail\Platform_Sync::HOOK, array( 'now' ) ) ) {
			wp_schedule_single_event( time(), \Emerge_Mail\Platform_Sync::HOOK, array( 'now' ) );
		}
	}

	/**
	 * A numeric value is a segment id; anything else a tag name, looked up
	 * (and, when adding, created as a static segment) by name.
	 *
	 * @param mixed $segment
	 */
	private function resolve( $segment, bool $create ): int {
		if ( is_int( $segment ) || ( is_string( $segment ) && ctype_digit( $segment ) ) ) {
			return (int) $segment;
		}
		$name = is_string( $segment ) ? trim( sanitize_text_field( $segment ) ) : '';
		if ( '' === $name ) {
			return 0;
		}
		$existing = $this->segments->find_by_name( $name );
		if ( $existing ) {
			return $existing->id;
		}
		return $create ? $this->segments->create( array( 'name' => $name, 'type' => \Emerge\Campaigns\Segments\Segment::TYPE_STATIC ) ) : 0;
	}

	private function static_segment_ok( int $segment_id, string $email, string $action ): bool {
		$problem = null;
		if ( '' === $email || ! is_email( $email ) ) {
			$problem = 'invalid email';
		} else {
			$segment = $segment_id > 0 ? $this->segments->find( $segment_id ) : null;
			if ( ! $segment ) {
				$problem = 'segment not found';
			} elseif ( ! $segment->is_static() ) {
				$problem = 'segment is dynamic (membership is rule-based)';
			}
		}
		if ( null === $problem ) {
			return true;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Integration misconfiguration notice for the site operator.
		error_log( sprintf( '[emerge-campaigns] %s ignored for segment %d: %s.', $action, $segment_id, $problem ) );
		return false;
	}
}
