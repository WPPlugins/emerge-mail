<?php

namespace Emerge\Campaigns\Contacts;

defined( 'ABSPATH' ) || exit;

/**
 * Manual contact additions from the admin UI. CSV import is stubbed for v2.
 *
 * The "explicit" consent basis is used here because an admin manually
 * adding a contact is making a deliberate decision; downstream tooling can
 * use this to differentiate manually-added contacts from implicit ones.
 */
class Contact_Importer {

	public function __construct(
		private ?Contact_Repository $contacts = null,
	) {
		$this->contacts ??= new Contact_Repository();
	}

	/**
	 * Add a single contact entered through the admin UI. Returns the
	 * created (or updated) contact id, or 0 if the email is invalid.
	 *
	 * @param array{email: string, first_name?: string, last_name?: string, status?: string} $data
	 */
	public function add( array $data ): int {
		return $this->contacts->upsert_by_email(
			array(
				'email'               => sanitize_email( (string) ( $data['email'] ?? '' ) ),
				'first_name'          => sanitize_text_field( (string) ( $data['first_name'] ?? '' ) ),
				'last_name'           => sanitize_text_field( (string) ( $data['last_name'] ?? '' ) ),
				'status'              => (string) ( $data['status'] ?? Contact::STATUS_SUBSCRIBED ),
				'source'              => Contact::SOURCE_MANUAL,
				'consent_basis'       => Contact::CONSENT_EXPLICIT,
				'consent_recorded_at' => current_time( 'mysql' ),
			)
		);
	}

	/**
	 * Stub for v2. Will parse a CSV upload and call add() per row inside
	 * an Action Scheduler batch so large imports don't block the UI.
	 *
	 * @return \WP_Error Always — feature not yet available.
	 */
	public function import_csv( string $path ): \WP_Error {
		// TODO: v2 — CSV import with header mapping, chunked via Action Scheduler.
		unset( $path );
		return new \WP_Error( 'emerge_campaigns_csv_unavailable', __( 'CSV import will be available in a future release.', 'emerge-mail' ) );
	}
}
