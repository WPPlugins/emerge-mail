<?php

namespace Emerge\Campaigns\Automations;

use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * "New user registered" automation trigger. Hooks the real WordPress
 * `user_register` action and fires every active `new_user` automation for
 * the one person who just registered — there's no audience to configure
 * (always "self") and no category/taxonomy matching (there's nothing on a
 * user account to filter by in v1).
 *
 * Contact_Sync::sync_wp_users() (the plugin's normal WP-user-to-contact
 * import) only runs on a daily cron / throttled page-load / manual "Sync
 * now" — never on `user_register` itself — so a contact for the new user
 * would not exist yet when this fires. This trigger upserts the contact
 * itself, eagerly, using the same field mapping sync_wp_users() uses, so
 * the welcome email always has somewhere to send.
 */
final class User_Trigger {

	public function __construct(
		private ?Automation_Repository $automations = null,
		private ?Contact_Repository $contacts = null,
	) {
		$this->automations ??= new Automation_Repository();
		$this->contacts    ??= new Contact_Repository();
	}

	public function register(): void {
		add_action( 'user_register', array( $this, 'maybe_trigger' ) );
	}

	public function maybe_trigger( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return;
		}
		$email = sanitize_email( (string) $user->user_email );
		// A placeholder address (a login plugin's stand-in) can't receive the
		// welcome: no contact, no enrollment. Once the member sets a real
		// address, the regular WordPress-user sync adds them.
		if ( '' === $email || ! is_email( $email ) || Contact::is_placeholder_address( $email ) ) {
			return;
		}

		$contact_id = $this->contacts->upsert_by_email(
			array(
				'email'         => $email,
				'first_name'    => (string) $user->first_name,
				'last_name'     => (string) $user->last_name,
				'source'        => Contact::SOURCE_WP_USER,
				'source_id'     => $user_id,
				'consent_basis' => Contact::CONSENT_LEGITIMATE_INTEREST,
				'subscribed_at' => (string) $user->user_registered,
			)
		);
		if ( $contact_id <= 0 ) {
			return;
		}

		foreach ( $this->automations->find_active_by_trigger( Automation::TRIGGER_NEW_USER ) as $automation ) {
			// Idempotency: user_register normally fires once per account, but
			// this guards the same class of edge case Post_Trigger guards
			// against (a plugin/multisite flow re-invoking the hook).
			if ( ! $this->automations->try_record_run( $automation->id, $user_id ) ) {
				continue;
			}
			// Emerge sends the welcome: the new user is enrolled in the
			// automation there, in the background (Emerge_Automations).
			Emerge_Automations::queue_welcome( $automation->id, $contact_id );
		}
	}
}
