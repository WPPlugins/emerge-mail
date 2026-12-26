<?php

namespace Emerge\Campaigns\Automations;

use Emerge\Campaigns\Admin\Admin_Menu;
use Emerge\Campaigns\Campaigns\Campaign;
use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;
use Emerge\Campaigns\Templates\Merge_Tags;
use Emerge\Campaigns\Templates\Template_Renderer;
use Emerge\Campaigns\Templates\Template_Repository;
use Emerge_Mail\Platform;

defined( 'ABSPATH' ) || exit;

/**
 * Each automation here is an automation in Emerge, triggered from WordPress
 * (its trigger shows as this site there):
 *  - "new user registered" is per person: the welcome email lives on the
 *    Emerge automation, and each signup enrolls the new user — in the
 *    background, so registration never waits on Emerge (enroll_welcome()).
 *  - "new post published" is a broadcast: each matching post is a run, its
 *    email sent to the automation's Emerge segment as a campaign linked to
 *    the automation (run(), from Platform_Dispatcher).
 * The Emerge automation is created on first use and updated (name, status,
 * welcome content, segment) every time it's used.
 */
final class Emerge_Automations {

	public const HOOK_WELCOME = 'emerge_mail_campaigns_welcome';
	/** Tries before a welcome enrollment is given up (Emerge unreachable). */
	private const MAX_ATTEMPTS = 5;

	public function __construct(
		private ?Automation_Repository $automations = null,
		private ?Contact_Repository $contacts = null,
		private ?Template_Repository $templates = null,
		private ?Merge_Tags $merge_tags = null,
		private ?Template_Renderer $renderer = null,
	) {
		$this->automations ??= new Automation_Repository();
		$this->contacts    ??= new Contact_Repository();
		$this->templates   ??= new Template_Repository();
		$this->merge_tags  ??= new Merge_Tags();
		$this->renderer    ??= new Template_Renderer( $this->merge_tags );
	}

	public function register(): void {
		add_action( self::HOOK_WELCOME, array( $this, 'enroll_welcome' ), 10, 3 );
	}

	private static function platform(): ?Platform {
		$platform = \Emerge_Mail\Plugin::instance()->platform();
		return $platform && $platform->is_linked() ? $platform : null;
	}


	/**
	 * Creates or updates the automation's Emerge counterpart; returns its id.
	 *
	 * @return string|\WP_Error
	 */
	public function sync( Automation $automation, Platform $platform ) {
		$payload = array(
			'externalId'  => 'automation-' . $automation->id,
			'name'        => $automation->name,
			'status'      => $automation->is_active() ? 'active' : 'paused',
			'externalUrl' => admin_url( 'admin.php?page=' . Admin_Menu::PAGE_AUTOMATION_EDIT . '&id=' . $automation->id ),
		);

		if ( Automation::TRIGGER_NEW_POST === $automation->trigger_type ) {
			if ( null === $automation->platform_segment ) {
				return new \WP_Error( 'emerge_mail_needs_segment', __( 'Choose an Emerge segment for this automation (Emerge Mail → Automation).', 'emerge-mail' ) );
			}
			$payload['mode']    = 'broadcast';
			$payload['segment'] = $automation->platform_segment;
		} else {
			$template = $this->templates->find( $automation->template_id );
			if ( ! $template ) {
				return new \WP_Error( 'emerge_mail_no_template', __( 'This automation’s template no longer exists.', 'emerge-mail' ) );
			}
			// The welcome is a one-time transactional email, not marketing:
			// Emerge sends it without List-Unsubscribe or a footer, marked
			// Auto-Submitted, and to people who unsubscribed from campaigns
			// too. The recipient's own tags stay for Emerge; there's no
			// per-person "view in browser" page, and no unsubscribe link.
			$context  = array_merge( $this->merge_tags->context_for_emerge_audience(), self::transactional_links() );
			$rendered = $this->renderer->render( $template, $context );
			// …so drop the footer's now-empty links (and their separators)
			// rather than send links that go nowhere.
			$rendered['html'] = Template_Renderer::strip_empty_links( $rendered['html'] );
			$payload += array(
				'transactional' => true,
				'subject'       => Merge_Tags::normalize_tags( $rendered['subject'] ),
				'html'          => Merge_Tags::normalize_tags( $rendered['html'] ),
				'fromName'      => '' !== $automation->from_name ? $automation->from_name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				// Blank leaves replies to the Emerge sender's own settings, as for
				// campaigns — not the admin email.
				'replyTo'       => $automation->from_email,
			);
		}

		$result = $platform->upsert_automation( $payload );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$platform_id = (string) ( $result['id'] ?? '' );
		self::remember( $automation->id, $platform_id );
		return $platform_id;
	}

	/**
	 * Merge values for a welcome email's footer links: none — it has no
	 * "view in browser" page and, being transactional, no unsubscribe link.
	 *
	 * @return array<string, string>
	 */
	public static function transactional_links(): array {
		return array(
			'view_in_browser_url' => '',
			'unsubscribe_url'     => '',
		);
	}

	/** Option mapping each automation to its Emerge automation's id. */
	private const OPTION_IDS = 'emerge_mail_campaigns_automation_ids';

	private static function remember( int $automation_id, string $platform_id ): void {
		$ids = (array) get_option( self::OPTION_IDS, array() );
		if ( '' !== $platform_id && ( $ids[ $automation_id ] ?? '' ) !== $platform_id ) {
			$ids[ $automation_id ] = $platform_id;
			update_option( self::OPTION_IDS, $ids, false );
		}
	}

	/**
	 * The automation as Emerge sees it — `status`, `stats` (enrolled, sent,
	 * uniqueOpens, uniqueClicks, runs) and `url` — cached for a minute; null
	 * before it first syncs, or while Emerge can't be reached.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function summary( int $automation_id ): ?array {
		$platform_id = (string) ( ( (array) get_option( self::OPTION_IDS, array() ) )[ $automation_id ] ?? '' );
		$platform    = self::platform();
		if ( '' === $platform_id || ! $platform ) {
			return null;
		}
		$key    = 'emerge_mail_campaigns_astatus_' . md5( $platform_id );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$summary = $platform->automation( $platform_id );
		if ( is_wp_error( $summary ) ) {
			return null;
		}
		set_transient( $key, $summary, MINUTE_IN_SECONDS );
		return $summary;
	}

	/**
	 * A "new post published" run: the campaign's rendered email goes to the
	 * automation's segment. Returns the run's campaign summary.
	 *
	 * @param array{subject: string, html: string} $rendered Normalized subject and HTML.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function run( Platform $platform, Automation $automation, Campaign $campaign, array $rendered ) {
		$automation_id = $this->sync( $automation, $platform );
		if ( is_wp_error( $automation_id ) ) {
			return $automation_id;
		}
		return $platform->run_automation(
			$automation_id,
			array(
				'externalId'      => 'campaign-' . $campaign->id . '-1',
				'name'            => $campaign->name,
				'subject'         => $rendered['subject'],
				'html'            => $rendered['html'],
				'fromName'        => '' !== $campaign->from_name ? $campaign->from_name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'replyTo'         => $campaign->from_email,
				'unsubscribeLink' => ! str_contains( $rendered['html'], '{{unsubscribe_url}}' ),
			)
		);
	}

	/** Enrolls the new user in the welcome automation shortly, off the signup request. */
	public static function queue_welcome( int $automation_id, int $contact_id, int $attempt = 1 ): void {
		$args  = array( $automation_id, $contact_id, $attempt );
		$delay = 1 === $attempt ? 0 : ( $attempt - 1 ) * 5 * MINUTE_IN_SECONDS;
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::HOOK_WELCOME, $args, 'emerge-mail' );
		} else {
			wp_schedule_single_event( time() + $delay, self::HOOK_WELCOME, $args );
		}
	}

	/**
	 * Enrolls a contact in a "new user registered" automation — Emerge sends
	 * them the welcome email once. Tried again later while Emerge can't be
	 * reached.
	 *
	 * @param mixed $automation_id
	 * @param mixed $contact_id
	 * @param mixed $attempt
	 */
	public function enroll_welcome( $automation_id, $contact_id, $attempt = 1 ): void {
		$automation = $this->automations->find( (int) $automation_id );
		$contact    = $this->contacts->find( (int) $contact_id );
		$platform   = self::platform();
		// A welcome is transactional: it still goes to someone who
		// unsubscribed from campaigns, never to a bounced or complained address.
		if ( ! $automation || ! $automation->is_active() || ! $contact || ! $contact->can_receive_transactional() || ! $platform
			|| Contact::is_placeholder_address( $contact->email ) ) {
			return;
		}

		$platform_id = $this->sync( $automation, $platform );
		$result      = is_wp_error( $platform_id )
			? $platform_id
			: $platform->enroll_automation(
				$platform_id,
				array(
					array(
						'email'     => strtolower( $contact->email ),
						'mergeData' => array(
							'first_name'   => $contact->first_name,
							'last_name'    => $contact->last_name,
							'display_name' => $contact->display_name(),
						),
					),
				)
			);

		if ( is_wp_error( $result ) && Platform::should_retry_elsewhere( $result ) && (int) $attempt < self::MAX_ATTEMPTS ) {
			self::queue_welcome( (int) $automation_id, (int) $contact_id, (int) $attempt + 1 );
		}
	}
}
