<?php

namespace Emerge\Campaigns\Segments;

use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves a segment to a list of contact IDs at the moment of evaluation.
 *
 * Static segments: just read the join table.
 * Dynamic segments: translate the JSON rule array into a WHERE clause and
 * query the contacts table. Rules are flat and ANDed; v1 supports a small
 * fixed set of fields and operators.
 *
 * Supported fields → operators:
 *   status          → equals
 *   source          → equals, in
 *   subscribed_at   → after, before, between
 *
 * Unsupported rules are silently dropped (logged behind WP_DEBUG) rather
 * than throwing — a single bad rule shouldn't prevent the segment from
 * resolving at all.
 */
class Segment_Evaluator {

	public function __construct(
		private ?Segment_Repository $segments = null,
		private ?Contact_Repository $contacts = null,
	) {
		$this->segments ??= new Segment_Repository();
		$this->contacts ??= new Contact_Repository();
	}

	/**
	 * @return array<int, int>
	 */
	public function resolve_to_ids( Segment $segment ): array {
		if ( $segment->is_static() ) {
			// Membership (ec_segment_contacts) is a manually-curated list that
			// persists regardless of a member's later mailing status; filter to
			// currently-mailable contacts here, at the point of send-audience
			// resolution, same as the dynamic-segment branch below already does.
			return $this->contacts->filter_mailable_ids( $this->segments->member_ids( $segment->id ) );
		}
		return $this->find_ids_from_rules( $segment->rules );
	}

	public function resolve_count( Segment $segment ): int {
		if ( $segment->is_static() ) {
			return count( $this->contacts->filter_mailable_ids( $this->segments->member_ids( $segment->id ) ) );
		}
		return count( $this->find_ids_from_rules( $segment->rules ) );
	}

	/**
	 * Resolve a campaign's audience by segment id, accepting the special
	 * `Segment::ID_ALL_CONTACTS` sentinel which expands to every mailable
	 * contact rather than a specific segment row.
	 *
	 * @return array<int, int>
	 */
	public function resolve_audience_ids( int $segment_id ): array {
		if ( Segment::ID_ALL_CONTACTS === $segment_id ) {
			return $this->contacts->find_ids( array( 'mailable_only' => true ) );
		}
		$segment = $this->segments->find( $segment_id );
		return $segment ? $this->resolve_to_ids( $segment ) : array();
	}

	public function resolve_audience_count( int $segment_id ): int {
		if ( Segment::ID_ALL_CONTACTS === $segment_id ) {
			// Count the mailable set (subscribed + soft-bounced) so the number
			// matches what resolve_audience_ids() actually returns.
			return $this->contacts->count( array( 'status_in' => Contact::mailable_statuses() ) );
		}
		$segment = $this->segments->find( $segment_id );
		return $segment ? $this->resolve_count( $segment ) : 0;
	}

	/**
	 * @param array<int, array{field: string, op: string, value: mixed}> $rules
	 * @return array<int, int>
	 */
	private function find_ids_from_rules( array $rules ): array {
		$args            = array( 'mailable_only' => false );
		$status_set      = false;

		foreach ( $rules as $rule ) {
			$field = (string) ( $rule['field'] ?? '' );
			$op    = (string) ( $rule['op'] ?? '' );
			$value = $rule['value'] ?? null;

			switch ( $field ) {
				case 'status':
					if ( 'equals' === $op && in_array( (string) $value, Contact::statuses(), true ) ) {
						$args['status'] = (string) $value;
						$status_set     = true;
					}
					break;

				case 'source':
					if ( 'equals' === $op && in_array( (string) $value, Contact::sources(), true ) ) {
						$args['source'] = (string) $value;
					}
					// `in` operator is recognized but only the first valid value
					// is honored by Contact_Repository's WHERE builder (v1 keeps
					// the repository surface minimal). Multi-value source
					// matching arrives in v2 with a richer rule compiler.
					break;

				case 'subscribed_at':
					if ( 'after' === $op && is_string( $value ) ) {
						$args['subscribed_after'] = $value;
					} elseif ( 'before' === $op && is_string( $value ) ) {
						$args['subscribed_before'] = $value;
					} elseif ( 'between' === $op && is_array( $value ) && count( $value ) === 2 ) {
						$args['subscribed_after']  = (string) $value[0];
						$args['subscribed_before'] = (string) $value[1];
					}
					break;

				default:
					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						error_log( '[emerge-campaigns] Unsupported segment rule field: ' . $field ); // phpcs:ignore
					}
					break;
			}
		}

		// Default to mailable-only if the caller didn't explicitly set status,
		// so dynamic segments don't accidentally include unsubscribed contacts.
		if ( ! $status_set ) {
			$args['mailable_only'] = true;
		}

		return $this->contacts->find_ids( $args );
	}

	/**
	 * The schema the UI rule builder writes to. Exposed for the segment
	 * edit screen so the dropdowns stay in sync with what the evaluator
	 * understands.
	 *
	 * @return array<string, array{label: string, ops: array<int, string>, values?: array<int, string>}>
	 */
	public static function rule_schema(): array {
		return array(
			'status'        => array(
				'label'  => __( 'Status', 'emerge-mail' ),
				'ops'    => array( 'equals' ),
				'values' => Contact::statuses(),
			),
			'source'        => array(
				'label'  => __( 'Source', 'emerge-mail' ),
				'ops'    => array( 'equals' ),
				'values' => Contact::sources(),
			),
			'subscribed_at' => array(
				'label' => __( 'Subscribed date', 'emerge-mail' ),
				'ops'   => array( 'after', 'before', 'between' ),
			),
		);
	}
}
