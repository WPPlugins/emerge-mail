<?php

namespace Emerge\Campaigns\Integrations;

use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;
use Emerge\Campaigns\Contacts\Platform_Contact_Sync;
use Emerge\Campaigns\Segments\Segment;
use Emerge\Campaigns\Segments\Segment_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Public actions that let other plugins put contacts in Emerge segments:
 *
 *   do_action( 'emerge_campaigns_add_to_segment', string $email, string|int $segment, array $contact = array() );
 *   do_action( 'emerge_campaigns_remove_from_segment', string $email, string|int $segment );
 *
 * $segment is the segment's name in Emerge (created there on first use), or
 * — as before — the id of a static segment kept on this site, standing for
 * its name.
 *
 * Emerge holds segment membership. While the site is connected, each add or
 * remove goes to Emerge once, in the background (HOOK_PUSH, retried while
 * Emerge can't be reached) — nothing is kept here, so a change made in
 * Emerge stays made. Before the site is connected, membership waits here
 * (the local segment tables) and goes up with the first contact sync, which
 * then clears it (Platform_Contact_Sync).
 *
 * Adding upserts the contact by email (optional $contact keys: first_name,
 * last_name, source) with the same "legitimate interest" consent basis as
 * the WordPress-user sync. It never changes an existing contact's status —
 * someone who unsubscribed, bounced or complained stays that way. Both
 * actions are idempotent. A missing or dynamic segment id, or an invalid
 * email, is logged and otherwise ignored.
 *
 * A `source` the plugin doesn't know (e.g. 'icft-video-store') is stored as
 * given and registered as an integration source, so it shows up in the
 * Contacts source filter and segment rules (Contact::sources()).
 */
final class Segment_Actions {

	public const ACTION_ADD    = 'emerge_campaigns_add_to_segment';
	public const ACTION_REMOVE = 'emerge_campaigns_remove_from_segment';
	/** Background push of one membership change to Emerge. */
	public const HOOK_PUSH = 'emerge_mail_campaigns_push_segment_change';

	/** Tries before a change is given up (Emerge unreachable). */
	private const MAX_ATTEMPTS = 5;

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
		add_action( self::HOOK_PUSH, array( $this, 'push_change' ), 10, 4 );
	}

	/**
	 * @param mixed $email
	 * @param mixed $segment Tag name, or a static segment's id.
	 * @param mixed $contact Optional first_name, last_name, source.
	 */
	public function add( $email, $segment = 0, $contact = array() ): void {
		$email = sanitize_email( (string) $email );
		$name  = $this->segment_name( $segment, $email, self::ACTION_ADD );
		if ( null === $name ) {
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
		if ( self::platform() ) {
			self::queue_push( $email, $name, 'add' );
			return;
		}
		// Not connected yet: it waits here for the first sync.
		$local = $this->segments->find_by_name( $name );
		if ( $local && ! $local->is_static() ) {
			return; // A rule segment of that name — Emerge would skip it too.
		}
		$segment_id = $local ? $local->id : $this->segments->create( array( 'name' => $name, 'type' => Segment::TYPE_STATIC ) );
		$this->segments->add_member( $segment_id, $contact_id );
	}

	/**
	 * @param mixed $email
	 * @param mixed $segment Segment name, or a static segment's id here.
	 */
	public function remove( $email, $segment = 0 ): void {
		$email = sanitize_email( (string) $email );
		$name  = $this->segment_name( $segment, $email, self::ACTION_REMOVE );
		if ( null === $name ) {
			return;
		}
		$existing = $this->contacts->find_by_email( $email );
		if ( ! $existing ) {
			return;
		}
		// A membership still waiting here (added before the site connected).
		$local = $this->segments->find_by_name( $name );
		if ( $local && $local->is_static() ) {
			$this->segments->remove_member( $local->id, $existing->id );
		}
		if ( self::platform() ) {
			self::queue_push( $email, $name, 'remove' );
		}
	}

	private static function platform(): ?\Emerge_Mail\Platform {
		$platform = \Emerge_Mail\Plugin::instance()->platform();
		return $platform && $platform->is_linked() ? $platform : null;
	}

	/** Sends the change to Emerge shortly, off the current request. */
	private static function queue_push( string $email, string $name, string $op, int $attempt = 1 ): void {
		$args  = array( strtolower( $email ), $name, $op, $attempt );
		$delay = 1 === $attempt ? 0 : ( $attempt - 1 ) * 5 * MINUTE_IN_SECONDS;
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::HOOK_PUSH, $args, 'emerge-mail' );
		} else {
			wp_schedule_single_event( time() + $delay, self::HOOK_PUSH, $args );
		}
	}

	/**
	 * Adds the contact to, or removes it from, the Emerge segment — with its
	 * names and subscribe state, so a contact Emerge doesn't have yet is
	 * created as it is here. A contact only kept here (bounced, complained,
	 * orphaned) isn't sent: it isn't in Emerge to be segmented.
	 *
	 * @param mixed $email
	 * @param mixed $name
	 * @param mixed $op      'add' or 'remove'.
	 * @param mixed $attempt
	 */
	public function push_change( $email, $name, $op, $attempt = 1 ): void {
		$platform = self::platform();
		$contact  = $this->contacts->find_by_email( (string) $email );
		if ( ! $platform || ! $contact || ! in_array( $contact->status, Platform_Contact_Sync::SYNCED_STATUSES, true ) || Contact::is_placeholder_address( $contact->email ) ) {
			return;
		}
		$result = $platform->sync_contacts(
			array(
				array(
					'email'     => strtolower( $contact->email ),
					'status'    => Contact::STATUS_UNSUBSCRIBED === $contact->status ? 'unsubscribed' : 'subscribed',
					'firstName' => $contact->first_name,
					'lastName'  => $contact->last_name,
					'segments'  => array( 'remove' === $op ? 'remove' : 'add' => array( (string) $name ) ),
				),
			)
		);
		if ( is_wp_error( $result ) && \Emerge_Mail\Platform::should_retry_elsewhere( $result ) && (int) $attempt < self::MAX_ATTEMPTS ) {
			self::queue_push( (string) $email, (string) $name, (string) $op, (int) $attempt + 1 );
		}
	}

	/**
	 * The segment's name: a name as given, or a static segment id here
	 * standing for its name. Null (and logged) when it can't be used.
	 *
	 * @param mixed $segment
	 */
	private function segment_name( $segment, string $email, string $action ): ?string {
		$problem = null;
		$name    = '';
		if ( '' === $email || ! is_email( $email ) ) {
			$problem = 'invalid email';
		} elseif ( is_int( $segment ) || ( is_string( $segment ) && ctype_digit( $segment ) ) ) {
			$local = (int) $segment > 0 ? $this->segments->find( (int) $segment ) : null;
			if ( ! $local ) {
				$problem = 'segment not found';
			} elseif ( ! $local->is_static() ) {
				$problem = 'segment is dynamic (membership is rule-based)';
			} else {
				$name = $local->name;
			}
		} else {
			$name = is_string( $segment ) ? trim( sanitize_text_field( $segment ) ) : '';
			if ( '' === $name ) {
				$problem = 'no segment name';
			}
		}
		if ( null === $problem ) {
			return $name;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Integration misconfiguration notice for the site operator.
		error_log( sprintf( '[emerge-campaigns] %s ignored for segment %s: %s.', $action, is_scalar( $segment ) ? (string) $segment : '?', $problem ) );
		return null;
	}
}
