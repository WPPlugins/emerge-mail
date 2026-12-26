<?php

namespace Emerge\Campaigns\Listeners;

use Emerge\Campaigns\Admin\Settings_Screen;
use Emerge\Campaigns\Campaigns\Bounce_Repository;
use Emerge\Campaigns\Campaigns\Send_Repository;
use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Bounce / complaint pipeline. Everything flows through one canonical action —
 * `emerge_campaigns_record_bounce` — which any mail/bounce plugin can fire and
 * which this class handles by:
 *
 *   1. reflecting the bounce onto the matching contact:
 *        hard      → STATUS_BOUNCED      (suppressed; hidden from the default list)
 *        complaint → STATUS_COMPLAINED   (suppressed)
 *        soft      → STATUS_SOFT_BOUNCED (marked, but still mailable — transient)
 *        other     → logged only, no status change
 *   2. running opt-in hard-bounce cleanup (Settings → Bounce handling): delete
 *      the linked WordPress user and/or reassign the address's anonymous
 *      comments to a fallback user. Both default off, guarded, and fail safe.
 *   3. appending the bounce to the log (ec_bounces) for the per-issue Activity
 *      "Bounces" tab, attributed to an issue best-effort (see record()).
 *   4. firing `emerge_campaigns_bounce_recorded` for downstream observers.
 *
 * The companion Emerge Mail plugin is just one adapter feeding that action:
 * `handle()` translates its `emerge_mail_bounce_received` payload and re-fires
 * the canonical action, so Emerge Mail and third-party bounces take an
 * identical path. No-op for Emerge Mail when it isn't installed — its action
 * simply never fires.
 */
final class Bounce_Listener {

	public function __construct(
		private ?Contact_Repository $contacts = null,
		private ?Bounce_Repository $bounces = null,
		private ?Send_Repository $sends = null,
	) {
		$this->contacts ??= new Contact_Repository();
		$this->bounces  ??= new Bounce_Repository();
		$this->sends    ??= new Send_Repository();
	}

	public function register(): void {
		// Emerge Mail is an adapter onto the canonical action, not a second path.
		add_action( 'emerge_mail_bounce_received', array( $this, 'handle' ), 10, 1 );
		add_action( 'emerge_campaigns_record_bounce', array( $this, 'record' ), 10, 1 );
	}

	/**
	 * Adapter: translate Emerge Mail's `emerge_mail_bounce_received` payload into
	 * the canonical shape and re-fire it through `emerge_campaigns_record_bounce`
	 * so it takes the exact same path as any other integration.
	 *
	 * @param mixed $bounce Emerge Mail bounce payload (array). Relevant keys:
	 *                      email, disposition ('hard'|'soft'|'complaint'),
	 *                      reason, message_id, client_ref (our echoed send ref).
	 */
	public function handle( $bounce ): void {
		if ( ! is_array( $bounce ) ) {
			return;
		}
		do_action(
			'emerge_campaigns_record_bounce',
			array(
				'email'      => (string) ( $bounce['email'] ?? '' ),
				'type'       => (string) ( $bounce['disposition'] ?? '' ),
				'reason'     => isset( $bounce['reason'] ) ? (string) $bounce['reason'] : null,
				'message_id' => isset( $bounce['message_id'] ) ? (string) $bounce['message_id'] : null,
				// Emerge Mail echoes back the X-Emerge-Mail-Ref header we set at
				// send time as `client_ref` → exact send→issue mapping.
				'token'      => (string) ( $bounce['client_ref'] ?? '' ),
				'source'     => 'emerge-mail',
				// Preserve the provider's raw payload for observers of
				// `emerge_campaigns_bounce_recorded`.
				'_raw'       => $bounce,
			)
		);
	}

	/**
	 * Canonical bounce handler. Any mail/bounce plugin can drive the full
	 * pipeline by firing:
	 *
	 *     do_action( 'emerge_campaigns_record_bounce', array(
	 *         'email'       => 'user@example.com',    // required
	 *         'type'        => 'hard',                // hard|soft|complaint|other
	 *         'reason'      => 'mailbox unavailable', // optional
	 *         'message_id'  => '<id@provider>',       // optional; dedupes retries
	 *         'occurred_at' => '2026-07-10 09:00:00', // optional; defaults to now
	 *         // Optional attribution hints, best first — omit and we map to the
	 *         // recipient's most recent send:
	 *         'token'       => '<per-send token>',    // exact send→issue map
	 *         'send_id'     => 0,
	 *         'campaign_id' => 0,
	 *     ) );
	 *
	 * A hard bounce suppresses the contact (and may trigger the opt-in cleanup),
	 * exactly as an Emerge Mail bounce does — the reporter is irrelevant. When
	 * the address isn't one of our contacts and can't be tied to a send, the
	 * call is a no-op.
	 *
	 * @param mixed $payload Bounce data (array). See above.
	 */
	public function record( $payload ): void {
		if ( ! is_array( $payload ) ) {
			return;
		}
		$email = isset( $payload['email'] ) ? sanitize_email( (string) $payload['email'] ) : '';
		if ( '' === $email || ! is_email( $email ) ) {
			return;
		}
		$type = Bounce_Repository::normalize_type( (string) ( $payload['type'] ?? $payload['disposition'] ?? '' ) );

		// Resolve the contact — an explicit id wins, else match on email.
		$contact_id = (int) ( $payload['contact_id'] ?? 0 );
		$contact    = $contact_id > 0 ? $this->contacts->find( $contact_id ) : null;
		if ( ! $contact ) {
			$contact = $this->contacts->find_by_email( $email );
		}
		if ( $contact ) {
			$contact_id = $contact->id;
		}

		// Attribution: explicit send/campaign win; else the per-send ref maps to
		// the exact send; else the recipient's most recent send. A bounce is an
		// address-level fact, so the fallback simply ties it to the last thing we
		// sent that address.
		$send_id     = (int) ( $payload['send_id'] ?? 0 );
		$campaign_id = (int) ( $payload['campaign_id'] ?? 0 );
		$client_ref  = (string) ( $payload['token'] ?? $payload['client_ref'] ?? '' );

		if ( $send_id <= 0 && '' !== $client_ref ) {
			$send = $this->sends->find_by_token( $client_ref );
			if ( $send ) {
				$send_id     = $send['id'];
				$campaign_id = $campaign_id > 0 ? $campaign_id : $send['campaign_id'];
				if ( $contact_id <= 0 ) {
					$contact_id = $send['contact_id'];
					$contact    = $this->contacts->find( $contact_id );
				}
			}
		}
		if ( $campaign_id <= 0 && $contact_id > 0 ) {
			$latest = $this->sends->find_latest_for_contact( $contact_id );
			if ( $latest ) {
				$send_id     = $send_id > 0 ? $send_id : $latest['id'];
				$campaign_id = $latest['campaign_id'];
			}
		}

		// Reflect onto the contact (status + opt-in cleanup).
		if ( $contact ) {
			$this->reflect_status( $contact, $type, $email );
		}

		// Log it — as long as there's something to anchor it to. A bounce for an
		// address we've neither stored nor sent to isn't ours to record.
		if ( $contact_id > 0 || $send_id > 0 || $campaign_id > 0 ) {
			$this->bounces->record(
				array(
					'send_id'     => $send_id,
					'campaign_id' => $campaign_id,
					'contact_id'  => $contact_id,
					'email'       => $email,
					'type'        => $type,
					'reason'      => isset( $payload['reason'] ) ? (string) $payload['reason'] : null,
					'message_id'  => isset( $payload['message_id'] ) ? (string) $payload['message_id'] : null,
					'source'      => (string) ( $payload['source'] ?? 'external' ),
					'occurred_at' => (string) ( $payload['occurred_at'] ?? '' ),
				)
			);
		}

		/**
		 * Fires after a bounce/complaint has been reflected onto a contact.
		 *
		 * @param int    $contact_id Affected contact id.
		 * @param string $type       'hard' | 'soft' | 'complaint' | 'other'.
		 * @param array  $payload    Reporter payload. For Emerge Mail, its raw
		 *                           provider payload (via the adapter's `_raw`).
		 */
		if ( $contact ) {
			do_action( 'emerge_campaigns_bounce_recorded', $contact->id, $type, $payload['_raw'] ?? $payload );
		}
	}

	/**
	 * Reflect a bounce type onto a contact's status. Soft bounces only mark a
	 * currently-subscribed contact, so we never downgrade an unsubscribed /
	 * hard-bounced / complained record back to "soft".
	 */
	private function reflect_status( Contact $contact, string $type, string $bounced_email ): void {
		switch ( $type ) {
			case Bounce_Repository::TYPE_HARD:
				$this->set_status( $contact, Contact::STATUS_BOUNCED );
				$this->run_hard_bounce_cleanup( $contact, $bounced_email );
				break;
			case Bounce_Repository::TYPE_COMPLAINT:
				$this->set_status( $contact, Contact::STATUS_COMPLAINED );
				break;
			case Bounce_Repository::TYPE_SOFT:
				if ( Contact::STATUS_SUBSCRIBED === $contact->status ) {
					$this->set_status( $contact, Contact::STATUS_SOFT_BOUNCED );
				}
				break;
			default:
				break; // 'other' / unknown → log only.
		}
	}

	private function set_status( Contact $contact, string $status ): void {
		if ( $contact->status === $status ) {
			return;
		}
		$this->contacts->update( $contact->id, array( 'status' => $status ) );
	}

	/**
	 * Opt-in hard-bounce cleanup, governed by a single setting. When enabled,
	 * the bounced address is purged from authorship two ways, both pointing at
	 * the reassign-user target:
	 *   - if a WordPress user still uses the address, that account is deleted
	 *     and its content reassigned (see maybe_delete_linked_user);
	 *   - any non-user (anonymous) comments left under the address are
	 *     reassigned to the target user.
	 * The reassign-user target is required for either action to run. A
	 * placeholder address (Contact::is_placeholder_address() — a login
	 * plugin's stand-in at a domain that takes no mail) skips the cleanup
	 * entirely: its bounce says nothing about the person.
	 */
	private function run_hard_bounce_cleanup( Contact $contact, string $bounced_email ): void {
		if ( '1' !== (string) get_option( Settings_Screen::OPTION_BOUNCE_DELETE_USER, '0' ) ) {
			return;
		}
		if ( Contact::is_placeholder_address( $bounced_email ) || Contact::is_placeholder_address( $contact->email ) ) {
			return;
		}
		$reassign_to = (int) get_option( Settings_Screen::OPTION_BOUNCE_REASSIGN_USER, 0 );

		$this->maybe_delete_linked_user( $contact, $bounced_email, $reassign_to );
		if ( $reassign_to > 0 ) {
			$this->reassign_anonymous_comments( $bounced_email, $reassign_to );
		}
	}

	/**
	 * Delete the WordPress user whose current email is the bounced address,
	 * with guards:
	 *   - find the user by the contact's source_id (wp_user contacts) or by
	 *     the bounced address, then require the account's CURRENT email to be
	 *     the bounced address (case-insensitive) — a member who has since
	 *     changed their email is never deleted for their old one;
	 *   - never delete administrators or anyone who can manage the site;
	 *   - require a valid, distinct fallback user to inherit content, else skip
	 *     (don't orphan/destroy posts);
	 *   - skip on multisite, where content reassignment on delete isn't available;
	 *   - the `emerge_mail_delete_bounced_user` filter can keep the account.
	 * Whatever happens here, the contact stays marked bounced.
	 */
	private function maybe_delete_linked_user( Contact $contact, string $bounced_email, int $reassign_to ): void {
		$user = null;
		if ( Contact::SOURCE_WP_USER === $contact->source && $contact->source_id ) {
			$user = get_user_by( 'id', (int) $contact->source_id );
		}
		if ( ! $user || ! self::same_address( (string) $user->user_email, $bounced_email ) ) {
			$user = get_user_by( 'email', $bounced_email );
		}
		if ( ! $user || ! self::same_address( (string) $user->user_email, $bounced_email ) ) {
			return;
		}
		// Never delete privileged accounts.
		if ( user_can( $user, 'manage_options' ) || in_array( 'administrator', (array) $user->roles, true ) ) {
			return;
		}
		// Require a valid, distinct fallback to inherit the user's content.
		$fallback = get_user_by( 'id', $reassign_to );
		if ( ! $fallback || (int) $fallback->ID === (int) $user->ID ) {
			return;
		}
		// Multisite delete can't reassign content in one call; skip to avoid
		// surprising data loss.
		if ( is_multisite() ) {
			return;
		}
		/**
		 * Filters whether a WordPress account whose email hard-bounced is
		 * deleted (Settings → Bounce handling). Return false to keep it; the
		 * contact stays marked bounced either way.
		 *
		 * @param bool     $delete Default true.
		 * @param \WP_User $user   The account about to be deleted.
		 * @param string   $email  The address that bounced.
		 */
		if ( ! apply_filters( 'emerge_mail_delete_bounced_user', true, $user, $bounced_email ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( (int) $user->ID, (int) $fallback->ID );
	}

	private static function same_address( string $a, string $b ): bool {
		$a = trim( $a );
		return '' !== $a && 0 === strcasecmp( $a, trim( $b ) );
	}

	/**
	 * Reassign the bounced address's *anonymous* comments (those not already
	 * tied to a registered user) to the fallback user, deriving the author
	 * name/email from that user. Registered-user comments are left untouched.
	 */
	private function reassign_anonymous_comments( string $email, int $target_user_id ): void {
		$target = get_user_by( 'id', $target_user_id );
		if ( ! $target ) {
			return;
		}
		$comments = get_comments(
			array(
				'author_email' => $email,
				'status'       => 'all',
				'number'       => 0,
			)
		);
		foreach ( $comments as $comment ) {
			if ( (int) $comment->user_id > 0 ) {
				continue; // Already owned by a registered user.
			}
			wp_update_comment(
				array(
					'comment_ID'           => (int) $comment->comment_ID,
					'user_id'              => (int) $target->ID,
					'comment_author'       => $target->display_name,
					'comment_author_email' => $target->user_email,
				)
			);
		}
	}
}
