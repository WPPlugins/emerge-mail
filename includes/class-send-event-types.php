<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Catalog of `send.error.*` and `send.bounce.*` event types.
 *
 * Mirrors the role `Suppression_Manager::definitions()` plays for the
 * `suppression.*` namespace — provides labels/categories so the admin
 * list table can render human-readable strings and build its filter
 * dropdown. Held in a separate file from the Pro classifier so the
 * core list table (always loaded) can reference labels even when the
 * Pro module hasn't been activated yet.
 */
class Send_Event_Types {

	public const CAT_SEND        = 'send';
	public const CAT_SEND_ERROR  = 'send_error';
	public const CAT_SEND_BOUNCE = 'send_bounce';

	public const SENT = 'send.success';

	public const ERR_QUOTA_EXCEEDED      = 'send.error.quota_exceeded';
	public const ERR_AUTH_EXPIRED        = 'send.error.auth_expired';
	public const ERR_AUTH_REVOKED        = 'send.error.auth_revoked';
	public const ERR_PROVIDER_UNAVAILABLE = 'send.error.provider_unavailable';
	public const ERR_CLIENT_ERROR        = 'send.error.client_error';
	public const ERR_NO_CONNECTIONS      = 'send.error.no_connections';
	public const ERR_UNKNOWN              = 'send.error.unknown';

	public const BOUNCE_HARD_INVALID_RECIPIENT = 'send.bounce.hard.invalid_recipient';
	public const BOUNCE_HARD_USER_UNKNOWN      = 'send.bounce.hard.user_unknown';
	public const BOUNCE_SOFT_MAILBOX_FULL      = 'send.bounce.soft.mailbox_full';
	public const BOUNCE_COMPLAINT              = 'send.bounce.complaint';

	// Generic hard/soft buckets used for asynchronous provider webhook
	// bounces, where the report tells us permanent-vs-temporary but not the
	// precise sub-reason the synchronous classifier can infer.
	public const BOUNCE_HARD = 'send.bounce.hard';
	public const BOUNCE_SOFT = 'send.bounce.soft';

	// Synthetic hard bounce written when a recipient's soft bounces within the
	// trailing window cross the promotion threshold (see Soft_Bounce_Promoter). A
	// `hard` subtype, so it joins the suppression set like any other hard bounce.
	public const BOUNCE_HARD_REPEATED_SOFT = 'send.bounce.hard.repeated_soft';

	/**
	 * @return array<string, array{category: string, label: string, severity: string}>
	 */
	public static function definitions(): array {
		/**
		 * Filters the catalog of send-event types known to Emerge Mail.
		 * Third-party classifiers can register additional types here.
		 *
		 * @param array<string, array{category: string, label: string, severity: string}> $defs
		 */
		return (array) apply_filters( 'emerge_mail_send_event_definitions', self::core_definitions() );
	}

	/**
	 * @return array<string, array{category: string, label: string, severity: string}>
	 */
	private static function core_definitions(): array {
		return array(
			self::SENT                            => array(
				'category' => self::CAT_SEND,
				'label'    => __( 'Delivered', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_INFO,
			),
			self::ERR_QUOTA_EXCEEDED              => array(
				'category' => self::CAT_SEND_ERROR,
				'label'    => __( 'Provider quota exceeded', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_WARNING,
			),
			self::ERR_AUTH_EXPIRED                => array(
				'category' => self::CAT_SEND_ERROR,
				'label'    => __( 'OAuth token expired', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_ERROR,
			),
			self::ERR_AUTH_REVOKED                => array(
				'category' => self::CAT_SEND_ERROR,
				'label'    => __( 'OAuth access revoked', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_ERROR,
			),
			self::ERR_PROVIDER_UNAVAILABLE        => array(
				'category' => self::CAT_SEND_ERROR,
				'label'    => __( 'Provider unavailable', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_ERROR,
			),
			self::ERR_CLIENT_ERROR                => array(
				'category' => self::CAT_SEND_ERROR,
				'label'    => __( 'Provider client error', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_WARNING,
			),
			self::ERR_NO_CONNECTIONS              => array(
				'category' => self::CAT_SEND_ERROR,
				'label'    => __( 'No mail connections available', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_ERROR,
			),
			self::ERR_UNKNOWN                     => array(
				'category' => self::CAT_SEND_ERROR,
				'label'    => __( 'Unclassified send error', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_ERROR,
			),
			self::BOUNCE_HARD_INVALID_RECIPIENT   => array(
				'category' => self::CAT_SEND_BOUNCE,
				'label'    => __( 'Bounce — invalid recipient address', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_ERROR,
			),
			self::BOUNCE_HARD_USER_UNKNOWN        => array(
				'category' => self::CAT_SEND_BOUNCE,
				'label'    => __( 'Bounce — recipient does not exist', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_ERROR,
			),
			self::BOUNCE_SOFT_MAILBOX_FULL        => array(
				'category' => self::CAT_SEND_BOUNCE,
				'label'    => __( 'Bounce — recipient mailbox full', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_WARNING,
			),
			self::BOUNCE_COMPLAINT                => array(
				'category' => self::CAT_SEND_BOUNCE,
				'label'    => __( 'Recipient marked as spam', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_ERROR,
			),
			self::BOUNCE_HARD                     => array(
				'category' => self::CAT_SEND_BOUNCE,
				'label'    => __( 'Bounce — hard (permanent)', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_ERROR,
			),
			self::BOUNCE_SOFT                     => array(
				'category' => self::CAT_SEND_BOUNCE,
				'label'    => __( 'Bounce — soft (temporary)', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_WARNING,
			),
			self::BOUNCE_HARD_REPEATED_SOFT       => array(
				'category' => self::CAT_SEND_BOUNCE,
				'label'    => __( 'Bounce — repeated soft (treated as hard)', 'emerge-mail' ),
				'severity' => Log_Store::SEVERITY_ERROR,
			),
		);
	}

	/**
	 * @return array<string, string>
	 */
	public static function categories(): array {
		return array(
			self::CAT_SEND        => __( 'Sent mail', 'emerge-mail' ),
			self::CAT_SEND_ERROR  => __( 'Send errors', 'emerge-mail' ),
			self::CAT_SEND_BOUNCE => __( 'Bounces', 'emerge-mail' ),
		);
	}

	/**
	 * Severity associated with a type, falling back to error for anything
	 * not in the catalog (so unknown send-side events err on the side of
	 * being visible).
	 */
	public static function severity_for( string $type ): string {
		$defs = self::definitions();
		return isset( $defs[ $type ]['severity'] )
			? (string) $defs[ $type ]['severity']
			: Log_Store::SEVERITY_ERROR;
	}
}
