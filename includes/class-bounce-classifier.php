<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a provider WP_Error onto an event type from Send_Event_Types.
 *
 * V1 uses string-matching on the WP_Error code + message. It's imperfect
 * but actionable for the common cases (quota exceeded, invalid recipient,
 * mailbox full). Anything not matched falls into `send.error.unknown` —
 * still a useful signal, just with no specific subcategory.
 *
 * V2 will refactor the provider classes to surface structured error data
 * (HTTP status, provider error code) so this classifier can decide based
 * on response shape rather than string patterns.
 */
class Bounce_Classifier {

	/**
	 * Returns `[ $type, $severity ]` for the given send error.
	 *
	 * @return array{0:string, 1:string}
	 */
	public function classify( \WP_Error $error ): array {
		$code = $error->get_error_code();
		$msg  = (string) $error->get_error_message();

		// Orchestrator-level codes that map directly without scanning.
		$by_code = array(
			'emerge_auth_expired'  => Send_Event_Types::ERR_AUTH_EXPIRED,
			'emerge_no_provider'   => Send_Event_Types::ERR_PROVIDER_UNAVAILABLE,
			'emerge_no_connections' => Send_Event_Types::ERR_NO_CONNECTIONS,
			'emerge_validate_failed' => Send_Event_Types::ERR_AUTH_REVOKED,
			// Emerge (Platform) API error codes.
			'emerge_platform_quota_exceeded'  => Send_Event_Types::ERR_QUOTA_EXCEEDED,
			'emerge_platform_rate_limited'    => Send_Event_Types::ERR_QUOTA_EXCEEDED,
			'emerge_platform_sending_paused'  => Send_Event_Types::ERR_PROVIDER_UNAVAILABLE,
			'emerge_platform_unreachable'     => Send_Event_Types::ERR_PROVIDER_UNAVAILABLE,
			'emerge_platform_no_sender'       => Send_Event_Types::ERR_NO_CONNECTIONS,
			'emerge_platform_unlinked'        => Send_Event_Types::ERR_AUTH_REVOKED,
			// Emerge already holds a hard bounce or complaint for the address.
			'emerge_platform_suppressed'      => Send_Event_Types::BOUNCE_HARD_INVALID_RECIPIENT,
		);
		if ( ! isset( $by_code[ $code ] ) && str_starts_with( (string) $code, 'emerge_platform_invalid' ) ) {
			$type = Send_Event_Types::ERR_CLIENT_ERROR;
			return array( $type, Send_Event_Types::severity_for( $type ) );
		}
		if ( isset( $by_code[ $code ] ) ) {
			$type = $by_code[ $code ];
			return array( $type, Send_Event_Types::severity_for( $type ) );
		}

		// Hard bounces — recipient-side rejection of the address itself.
		// Patterns include SMTP RFC 5321 5.1.x reply codes plus the natural-
		// language phrasings used by Gmail, Microsoft Graph, SendGrid,
		// Mailgun, Brevo, and Amazon SES (`MessageRejected` / "Email address
		// is not verified" for sender-side bounces in sandbox accounts).
		if ( $this->matches_any( $msg, array(
			'/invalid.+(to|recipient).+header/i',
			'/malformed.+address/i',
			'/invalid email address/i',
			'/recipient address rejected/i',
			'/does not contain a valid address/i',  // SendGrid
			'/not a valid address/i',                // Mailgun
			'/email address is not verified/i',      // SES sandbox
			'/MessageRejected/',                     // SES
			'/Sandbox subdomains are for test/i',    // Mailgun free tier — invalid recipient unless allowlisted
			'/\b550[ -]5\.1\.[1-3]\b/',              // SMTP: address invalid / user unknown
			'/\b553\b/',                             // SMTP: requested action not taken — mailbox name not allowed
		) ) ) {
			$type = Send_Event_Types::BOUNCE_HARD_INVALID_RECIPIENT;
			return array( $type, Send_Event_Types::severity_for( $type ) );
		}

		if ( $this->matches_any( $msg, array(
			'/user.*(unknown|does not exist|not found)/i',
			'/no such (user|mailbox|recipient)/i',
			'/account.+does not exist/i',
			'/mailbox unavailable/i',
			'/\b550[ -]5\.1\.0\b/',                  // SMTP: addressing error / user unknown
		) ) ) {
			$type = Send_Event_Types::BOUNCE_HARD_USER_UNKNOWN;
			return array( $type, Send_Event_Types::severity_for( $type ) );
		}

		// Soft bounces — temporary recipient-side failures.
		if ( $this->matches_any( $msg, array(
			'/mailbox.+full/i',
			'/quota.+exceeded.+recipient/i',
			'/over quota/i',
			'/\b552[ -]5\.2\.2\b/',                  // SMTP: storage exceeded
			'/insufficient (system )?storage/i',
		) ) ) {
			$type = Send_Event_Types::BOUNCE_SOFT_MAILBOX_FULL;
			return array( $type, Send_Event_Types::severity_for( $type ) );
		}

		// Sender-side: quota / rate limit. The Gmail "daily user sending
		// quota exceeded" case is by far the most common production error;
		// SES surfaces this as `DailyQuotaExceeded` / `Throttling`, Brevo
		// as `credits_exhausted` / `rate_limit_reached`, Mailgun as the
		// free-tier sandbox warning.
		if ( $this->matches_any( $msg, array(
			'/quota.*exceeded/i',
			'/rate ?limit/i',
			'/daily.+(limit|quota)/i',
			'/too many requests/i',
			'/429/',
			'/DailyQuotaExceeded/',                  // SES
			'/Throttling(Exception)?/i',             // SES
			'/credits?_exhausted/i',                 // Brevo
			'/rate_limit_reached/i',                 // Brevo
			'/Maximum credits exceeded/i',           // SendGrid
			'/Free accounts are for test purposes/i',// Mailgun
		) ) ) {
			$type = Send_Event_Types::ERR_QUOTA_EXCEEDED;
			return array( $type, Send_Event_Types::severity_for( $type ) );
		}

		// Provider 5xx / outage. Includes the SES `AccountSendingPaused`
		// state (provider-side, not a real outage but functionally the
		// same — the connection can't send until the operator acts).
		if ( $this->matches_any( $msg, array(
			'/5\d\d/',
			'/service unavailable/i',
			'/internal (server )?error/i',
			'/temporarily unavailable/i',
			'/AccountSendingPaused/',                // SES
			'/\b421\b/',                             // SMTP: service not available, closing channel
		) ) ) {
			$type = Send_Event_Types::ERR_PROVIDER_UNAVAILABLE;
			return array( $type, Send_Event_Types::severity_for( $type ) );
		}

		// Generic 4xx that didn't match anything more specific. Less alarming
		// than ERR_UNKNOWN because we at least know it was a client error.
		if ( preg_match( '/4\d\d/', $msg ) ) {
			$type = Send_Event_Types::ERR_CLIENT_ERROR;
			return array( $type, Send_Event_Types::severity_for( $type ) );
		}

		$type = Send_Event_Types::ERR_UNKNOWN;
		return array( $type, Send_Event_Types::severity_for( $type ) );
	}

	/**
	 * @param array<int, string> $patterns
	 */
	private function matches_any( string $subject, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			if ( 1 === preg_match( $pattern, $subject ) ) {
				return true;
			}
		}
		return false;
	}
}
