<?php

namespace Emerge\Campaigns\Contacts;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable contact value object. Constructed from a DB row by
 * Contact_Repository::hydrate(); never instantiated directly by callers
 * outside that repository.
 */
final class Contact {

	public const STATUS_SUBSCRIBED   = 'subscribed';
	public const STATUS_UNSUBSCRIBED = 'unsubscribed';
	// Permanent delivery failure (invalid mailbox, domain doesn't exist).
	// Terminal and suppressed: excluded from sends and hidden from the default
	// contacts view, like STATUS_ORPHANED.
	public const STATUS_BOUNCED      = 'bounced';
	// Transient delivery failure (mailbox full, greylisting, temporary reject).
	// Marked for visibility but still mailable — soft bounces often clear on
	// their own, so we keep trying rather than suppress on the first one.
	public const STATUS_SOFT_BOUNCED = 'soft_bounced';
	public const STATUS_COMPLAINED   = 'complained';
	// Set by the sync job when the contact's origin record disappears
	// (e.g., the WP user account got deleted). Distinct from `unsubscribed`
	// because the recipient didn't opt out — we did. Resurrected back to
	// `subscribed` automatically by `Contact_Repository::upsert_by_email`
	// if a sync from any enabled source re-finds the same email.
	public const STATUS_ORPHANED     = 'orphaned';

	public const SOURCE_WP_USER               = 'wp_user';
	public const SOURCE_WC_ORDER              = 'wc_order';
	public const SOURCE_COMMENT               = 'comment';
	// Addresses written inside comment / review text (not the commenter's own).
	public const SOURCE_COMMENT_CONTENT       = 'comment_content';
	public const SOURCE_JETPACK_FEEDBACK      = 'jetpack_feedback';
	public const SOURCE_JETPACK_SUBSCRIPTIONS = 'jetpack_subscriptions';
	public const SOURCE_MAILPOET              = 'mailpoet';
	public const SOURCE_NEWSLETTER_PLUGIN     = 'newsletter_plugin';
	public const SOURCE_CF7_FLAMINGO          = 'cf7_flamingo';
	public const SOURCE_GRAVITY               = 'gravity_forms';
	public const SOURCE_EDD                   = 'edd_customer';
	public const SOURCE_MANUAL                = 'manual';
	// Self-subscription via the Emerge Subscribe form (shortcode / block /
	// widget). Inserted with no source_id, so the daily sync's
	// orphan-stale-records pass leaves these contacts alone.
	public const SOURCE_SUBSCRIBE             = 'emerge_subscribe';
	// Subscription pushed in from an external system via the authenticated
	// webhook (`/wp-json/emerge-campaigns/v1/webhook/subscribe`). Like
	// SOURCE_SUBSCRIBE it carries no source_id, so the sync's
	// orphan-stale-records pass leaves these contacts alone. Kept distinct
	// from SOURCE_SUBSCRIBE so webhook-originated contacts are reportable and
	// segmentable separately from on-site form sign-ups.
	public const SOURCE_WEBHOOK               = 'webhook';

	public const CONSENT_EXPLICIT             = 'explicit';
	public const CONSENT_LEGITIMATE_INTEREST  = 'legitimate_interest';
	public const CONSENT_IMPORTED             = 'imported';

	/**
	 * @param array<string, mixed> $meta
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $email,
		public readonly string $first_name,
		public readonly string $last_name,
		public readonly string $status,
		public readonly string $source,
		public readonly ?int $source_id,
		public readonly string $consent_basis,
		public readonly ?string $consent_recorded_at,
		public readonly string $subscribed_at,
		public readonly ?string $unsubscribed_at,
		public readonly array $meta,
		public readonly string $created_at,
		public readonly string $updated_at,
	) {}

	public function display_name(): string {
		$name = trim( $this->first_name . ' ' . $this->last_name );
		return '' !== $name ? $name : $this->email;
	}

	/**
	 * Whether an address is a placeholder — a stand-in some login plugins
	 * give accounts that shared no email (e.g. a social login), at a domain
	 * that takes no mail. Other plugins say so through the
	 * `emerge_mail_is_placeholder_address` filter. A placeholder never
	 * becomes a contact, never goes to Emerge or into a campaign audience,
	 * is never enrolled in an automation, and its bounces never trigger the
	 * hard-bounce cleanup.
	 */
	public static function is_placeholder_address( string $email ): bool {
		$email = trim( $email );
		if ( '' === $email ) {
			return false;
		}
		/**
		 * Filters whether an email address is a placeholder rather than a
		 * real mailbox.
		 *
		 * @param bool   $is_placeholder Default false.
		 * @param string $email          The address.
		 */
		return (bool) apply_filters( 'emerge_mail_is_placeholder_address', false, $email );
	}

	public function is_mailable(): bool {
		return in_array( $this->status, self::mailable_statuses(), true );
	}

	/**
	 * Whether a transactional email (the "new user registered" welcome) may
	 * go to this contact: unlike a campaign, also after they unsubscribed
	 * from marketing — never to an address that hard-bounced or complained.
	 */
	public function can_receive_transactional(): bool {
		return in_array( $this->status, array( self::STATUS_SUBSCRIBED, self::STATUS_SOFT_BOUNCED, self::STATUS_UNSUBSCRIBED ), true );
	}

	/**
	 * Statuses a campaign may send to. Subscribed plus soft-bounced — a soft
	 * bounce is transient, so those contacts stay in the audience. Hard
	 * bounces, complaints, unsubscribes, and orphans are excluded.
	 *
	 * @return array<int, string>
	 */
	public static function mailable_statuses(): array {
		return array(
			self::STATUS_SUBSCRIBED,
			self::STATUS_SOFT_BOUNCED,
		);
	}

	/**
	 * @return array<int, string>
	 */
	public static function statuses(): array {
		return array(
			self::STATUS_SUBSCRIBED,
			self::STATUS_UNSUBSCRIBED,
			self::STATUS_BOUNCED,
			self::STATUS_SOFT_BOUNCED,
			self::STATUS_COMPLAINED,
			self::STATUS_ORPHANED,
		);
	}

	/**
	 * Option holding sources registered by other plugins through
	 * `emerge_campaigns_add_to_segment` (Integrations\Segment_Actions).
	 */
	public const INTEGRATION_SOURCES_OPTION = 'emerge_mail_campaigns_integration_sources';
	private const MAX_INTEGRATION_SOURCES   = 50;

	/**
	 * Built-in sources plus any registered by integrations.
	 *
	 * @return array<int, string>
	 */
	public static function sources(): array {
		return array_values( array_unique( array_merge( self::builtin_sources(), self::integration_sources() ) ) );
	}

	/**
	 * @return array<int, string>
	 */
	public static function integration_sources(): array {
		$stored = get_option( self::INTEGRATION_SOURCES_OPTION, array() );
		return is_array( $stored ) ? array_values( array_filter( array_map( 'sanitize_key', $stored ) ) ) : array();
	}

	/**
	 * Normalize an integration-supplied source key and remember it so it's a
	 * valid source from now on. Returns '' when it can't be used.
	 */
	public static function register_integration_source( string $source ): string {
		$source = substr( sanitize_key( $source ), 0, 100 );
		if ( '' === $source || in_array( $source, self::sources(), true ) ) {
			return $source;
		}
		$registered = self::integration_sources();
		if ( count( $registered ) >= self::MAX_INTEGRATION_SOURCES ) {
			return '';
		}
		$registered[] = $source;
		update_option( self::INTEGRATION_SOURCES_OPTION, $registered, true );
		return $source;
	}

	/**
	 * @return array<int, string>
	 */
	private static function builtin_sources(): array {
		return array(
			self::SOURCE_WP_USER,
			self::SOURCE_WC_ORDER,
			self::SOURCE_COMMENT,
			self::SOURCE_COMMENT_CONTENT,
			self::SOURCE_JETPACK_FEEDBACK,
			self::SOURCE_JETPACK_SUBSCRIPTIONS,
			self::SOURCE_MAILPOET,
			self::SOURCE_NEWSLETTER_PLUGIN,
			self::SOURCE_CF7_FLAMINGO,
			self::SOURCE_GRAVITY,
			self::SOURCE_EDD,
			self::SOURCE_MANUAL,
			self::SOURCE_SUBSCRIBE,
			self::SOURCE_WEBHOOK,
		);
	}
}
