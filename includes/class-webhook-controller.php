<?php

namespace Emerge_Mail;

use Emerge_Mail\Providers\Provider_Factory;

defined( 'ABSPATH' ) || exit;

/**
 * Generic inbound webhook endpoint for bounce/complaint reporting from
 * API-key providers that support it (SendGrid, Mailgun, Brevo).
 *
 * One REST route per provider — `/<namespace>/webhook/<provider>` — guarded
 * by a per-site secret token in the URL. Each provider class parses its own
 * payload shape (via Webhook_Provider_Interface); this controller normalizes
 * the result into:
 *   - an Activity Log bounce row (hard / soft / complaint), correlated back to
 *     the original send (by provider message id, else by recipient + mailbox),
 *     and
 *   - the `emerge_mail_bounce_received` action for downstream consumers
 *     (e.g. list hygiene / auto-suppression in Emerge Campaigns).
 *
 * A bounce is only recorded when it correlates to a logged send — so the Gmail
 * bridge, which forwards every DSN in the mailbox, can't inject bounces for
 * mail not sent through Emerge Mail. The `emerge_mail_record_uncorrelated_bounces`
 * filter restores the record-everything behavior.
 *
 * Verification is a shared URL secret rather than each provider's native
 * signature scheme. It's provider-agnostic (Brevo doesn't sign at all) and
 * enough to stop drive-by POSTs; provider-native signature checks can be
 * layered on later without changing the route shape.
 */
class Webhook_Controller {

	public const REST_NAMESPACE = 'emerge-mail/v1';
	public const OPTION_SECRET  = 'emerge_mail_webhook_secret';

	/**
	 * Providers whose bounces reach this endpoint directly — the provider POSTs
	 * its own payload (SES via an SNS subscription, the rest as plain webhooks).
	 *
	 * @var array<int, string>
	 */
	public const DIRECT_WEBHOOK = array( 'sendgrid', 'mailgun', 'brevo', 'ses' );

	/**
	 * OAuth providers that can't push webhooks. Bounces arrive as DSN messages
	 * in the mailbox, so an external Apps Script bridge reads them and POSTs a
	 * normalized Emerge-native payload (`emerge_source`) to this same endpoint.
	 *
	 * @var array<int, string>
	 */
	public const BRIDGE = array( 'gmail' );

	/**
	 * Every provider the endpoint can ingest bounces for.
	 *
	 * @var array<int, string>
	 */
	public const SUPPORTED = array( 'sendgrid', 'mailgun', 'brevo', 'ses', 'gmail' );

	public function __construct(
		private readonly Provider_Factory $providers,
		private readonly Log_Store $log_store,
		private readonly Connection_Store $connections,
		private readonly Soft_Bounce_Promoter $promoter,
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'verify' ),
			)
		);
	}

	public static function is_supported( string $provider ): bool {
		return in_array( $provider, self::SUPPORTED, true );
	}

	public static function is_direct_webhook( string $provider ): bool {
		return in_array( $provider, self::DIRECT_WEBHOOK, true );
	}

	/**
	 * Per-site secret embedded in the webhook URL. Lazily generated on first
	 * read so the URL shown in Settings is stable.
	 */
	public static function secret(): string {
		$secret = (string) get_option( self::OPTION_SECRET, '' );
		if ( '' === $secret ) {
			$secret = wp_generate_password( 32, false );
			update_option( self::OPTION_SECRET, $secret, false );
		}
		return $secret;
	}

	/**
	 * The single webhook URL (including the secret token) to paste into any
	 * supported provider's dashboard. The provider is detected from the
	 * payload, so one URL serves them all.
	 */
	public static function url(): string {
		return add_query_arg(
			'token',
			rawurlencode( self::secret() ),
			rest_url( self::REST_NAMESPACE . '/webhook' )
		);
	}

	/**
	 * Gate every request on the shared secret. Returning false yields a 401
	 * before the callback runs.
	 */
	public function verify( \WP_REST_Request $request ): bool {
		$token = (string) $request->get_param( 'token' );
		return '' !== $token && hash_equals( self::secret(), $token );
	}

	/**
	 * @return \WP_REST_Response
	 */
	public function handle( \WP_REST_Request $request ) {
		$provider = $this->detect_provider( $request );
		if ( '' === $provider ) {
			// Unrecognized shape — ack with 200 so the provider doesn't retry
			// or auto-disable the endpoint, but record nothing.
			return new \WP_REST_Response( array( 'received' => 0 ), 200 );
		}

		$instance = $this->providers->make( $provider );
		if ( ! $instance instanceof Webhook_Provider_Interface ) {
			return new \WP_REST_Response( array( 'received' => 0 ), 200 );
		}

		$events   = $instance->parse_webhook( $request );
		$recorded = 0;
		foreach ( $events as $event ) {
			if ( is_array( $event ) && $this->record_bounce( $provider, $event ) ) {
				++$recorded;
			}
		}

		return new \WP_REST_Response( array( 'received' => $recorded ), 200 );
	}

	/**
	 * Identify which provider sent this webhook.
	 *
	 * The payload SHAPE is authoritative — we must parse according to the
	 * actual body structure, so that decides the parser. Request headers
	 * (User-Agent / provider-specific headers) are a secondary signal used
	 * to (a) fall back when the body is inconclusive and (b) flag a mismatch
	 * in debug logs. Headers are deliberately NOT an auth gate: providers
	 * revise User-Agents, and rejecting on a header miss would silently drop
	 * real bounces. The URL secret token is the gate.
	 */
	private function detect_provider( \WP_REST_Request $request ): string {
		$by_body   = $this->detect_from_body( $request );
		$by_header = $this->detect_from_headers( $request );

		if ( '' !== $by_body ) {
			if ( '' !== $by_header && $by_header !== $by_body && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( sprintf( '[emerge-mail] webhook provider mismatch: body=%s header=%s', $by_body, $by_header ) ); // phpcs:ignore
			}
			return $by_body;
		}

		// Body gave us nothing (empty/garbled) — trust the header hint.
		return $by_header;
	}

	/**
	 * Provider inferred from the payload shape. Each provider's body is
	 * structurally distinct, so this is unambiguous when the body parses.
	 */
	private function detect_from_body( \WP_REST_Request $request ): string {
		$decoded = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $decoded ) ) {
			return '';
		}

		// Emerge-native payload from a bridge (e.g. the Gmail Apps Script):
		// the source is declared explicitly, no shape-sniffing needed.
		if ( isset( $decoded['emerge_source'] ) ) {
			$source = (string) $decoded['emerge_source'];
			return self::is_supported( $source ) ? $source : '';
		}

		// Amazon SES arrives wrapped in an SNS envelope (Type + TopicArn).
		if ( isset( $decoded['Type'], $decoded['TopicArn'] ) ) {
			return 'ses';
		}
		// SendGrid posts a top-level JSON array of event objects.
		if ( self::is_list( $decoded ) ) {
			return 'sendgrid';
		}
		// Mailgun nests its payload under `event-data`.
		if ( isset( $decoded['event-data'] ) ) {
			return 'mailgun';
		}
		// Brevo posts a flat object with a string `event`.
		if ( isset( $decoded['event'] ) ) {
			return 'brevo';
		}

		return '';
	}

	/**
	 * Whether an array is a zero-indexed list. Hand-rolled because the native
	 * `array_is_list()` only exists from PHP 8.1 / WP 6.5, and the plugin
	 * supports WordPress 6.0. An empty array counts as a list (matches the
	 * native behavior), which keeps an empty SendGrid batch routing to SendGrid.
	 *
	 * @param array<mixed> $arr
	 */
	private static function is_list( array $arr ): bool {
		if ( array() === $arr ) {
			return true;
		}
		return array_keys( $arr ) === range( 0, count( $arr ) - 1 );
	}

	/**
	 * Provider inferred from request headers. Ordered by how well-documented
	 * the signal is:
	 *  - Amazon SNS sets `x-amz-sns-message-type` on every delivery and a
	 *    fixed User-Agent (documented).
	 *  - SendGrid's signed Event Webhook sends an `X-Twilio-Email-Event-
	 *    Webhook-Signature` header and a SendGrid User-Agent.
	 *  - Mailgun's User-Agent is observed but not formally documented; body
	 *    detection covers it regardless.
	 */
	private function detect_from_headers( \WP_REST_Request $request ): string {
		// Amazon SNS (Amazon SES).
		if ( '' !== (string) $request->get_header( 'x-amz-sns-message-type' ) ) {
			return 'ses';
		}
		// SendGrid signed Event Webhook.
		if ( '' !== (string) $request->get_header( 'x-twilio-email-event-webhook-signature' ) ) {
			return 'sendgrid';
		}

		$ua = strtolower( (string) $request->get_header( 'user-agent' ) );
		if ( '' === $ua ) {
			return '';
		}
		if ( false !== strpos( $ua, 'amazon simple notification service' ) ) {
			return 'ses';
		}
		if ( false !== strpos( $ua, 'sendgrid' ) ) {
			return 'sendgrid';
		}
		if ( false !== strpos( $ua, 'mailgun' ) ) {
			return 'mailgun';
		}

		return '';
	}

	/**
	 * Record one normalized bounce event and notify downstream consumers.
	 * Also used for bounces Emerge reports back for mail sent through it
	 * (Platform_Sync), so both paths produce the same log row and payload.
	 *
	 * @param array{email?: string, disposition?: string, message_id?: string, reason?: string, event?: string, mailbox?: string, subject?: string} $event
	 */
	public function record_bounce( string $provider, array $event ): bool {
		$disposition = (string) ( $event['disposition'] ?? '' );
		$email       = sanitize_email( (string) ( $event['email'] ?? '' ) );
		if ( '' === $email || ! in_array( $disposition, array( 'hard', 'soft', 'complaint' ), true ) ) {
			return false;
		}

		$message_id = (string) ( $event['message_id'] ?? '' );
		$reason     = (string) ( $event['reason'] ?? '' );

		$type = match ( $disposition ) {
			'hard'      => Send_Event_Types::BOUNCE_HARD,
			'soft'      => Send_Event_Types::BOUNCE_SOFT,
			'complaint' => Send_Event_Types::BOUNCE_COMPLAINT,
			default     => Send_Event_Types::BOUNCE_HARD,
		};
		$severity = Send_Event_Types::severity_for( $type );

		// Correlate the bounce back to the original send, in order of confidence:
		//  1. the send row sharing this provider message id (carries connection,
		//     subject, mailbox, From, client_ref);
		//  2. otherwise the most recent logged send to this recipient (+ mailbox
		//     / subject) — covers bridges (Gmail) that can't echo a message id.
		$origin = '' !== $message_id ? $this->log_store->find_by_message_id( $message_id ) : null;
		if ( null === $origin ) {
			$origin = $this->log_store->find_sent(
				$email,
				(string) ( $event['mailbox'] ?? '' ),
				(string) ( $event['subject'] ?? '' )
			);
		}

		// Only record bounces for mail we actually sent: require a correlated
		// send row in the Activity Log. This drops inbox noise the Gmail bridge
		// forwards (DSNs for messages not sent through Emerge Mail) and stray
		// posts to the webhook URL. Sites that want every reported bounce can
		// opt back in via the filter.
		// Emerge reports only bounces of email this site sent through it, and
		// the sent row isn't logged here for those — no correlation needed.
		if ( null === $origin && empty( $event['verified'] ) ) {
			/**
			 * Whether to record a bounce that can't be correlated to a logged
			 * send. Default false — uncorrelated bounces are dropped.
			 *
			 * @param bool                 $record   Default false.
			 * @param string               $provider Provider slug.
			 * @param array<string, mixed> $event    Normalized bounce event.
			 */
			if ( ! apply_filters( 'emerge_mail_record_uncorrelated_bounces', false, $provider, $event ) ) {
				return false;
			}
		}

		$connection_id = null;
		$subject       = '';
		$mailbox       = '';
		$from          = '';
		$client_ref    = '';
		if ( is_array( $origin ) ) {
			$connection_id = '' !== (string) ( $origin['connection_id'] ?? '' ) ? (string) $origin['connection_id'] : null;
			$subject       = (string) ( $origin['subject'] ?? '' );
			$mailbox       = (string) ( $origin['mailbox_email'] ?? '' );
			$from          = (string) ( $origin['from_email'] ?? '' );
			// The caller's correlation token, stored on the send row by
			// Send_Logger, lives in the row's JSON context.
			$client_ref = $this->client_ref_from_row( $origin );
		} elseif ( ! empty( $event['verified'] ) ) {
			// From Emerge: it kept the subject and the caller's reference.
			$client_ref = (string) ( $event['client_ref'] ?? '' );
			$mailbox    = (string) ( $event['mailbox'] ?? '' );
		} else {
			$conn = $this->find_connection( $provider, (string) ( $event['mailbox'] ?? '' ) );
			if ( is_array( $conn ) ) {
				$connection_id = '' !== (string) ( $conn['id'] ?? '' ) ? (string) $conn['id'] : null;
				$mailbox       = (string) ( $conn['email'] ?? '' );
				$from          = '' !== (string) ( $conn['from_email'] ?? '' ) ? (string) $conn['from_email'] : $mailbox;
			} elseif ( '' !== (string) ( $event['mailbox'] ?? '' ) ) {
				// Bridge told us the mailbox even if no connection matched.
				$mailbox = (string) $event['mailbox'];
			}
		}

		// When correlation didn't supply a subject (e.g. an id-less Gmail
		// bounce), fall back to the original subject the bridge parsed out of
		// the DSN — the only thread back to the source message.
		if ( '' === $subject ) {
			$subject = (string) ( $event['subject'] ?? '' );
		}

		$context = array(
			'disposition'    => $disposition,
			'provider_event' => (string) ( $event['event'] ?? '' ),
			'correlated'     => is_array( $origin ) || null !== $connection_id || ! empty( $event['verified'] ),
		);
		if ( '' !== $reason ) {
			$context['reason'] = $reason;
		}

		$this->log_store->record(
			$type,
			$email,
			$subject,
			$context,
			$severity,
			$connection_id,
			'' !== $message_id ? $message_id : null,
			$provider,
			$mailbox,
			$from
		);

		// Broadcast through the shared dispatcher so webhook (async) and
		// send-time (synchronous) bounces deliver an identical payload shape.
		Bounce_Event::dispatch(
			array(
				'email'         => $email,
				'disposition'   => $disposition,
				'type'          => $type,
				'provider'      => $provider,
				'message_id'    => $message_id,
				'client_ref'    => $client_ref,
				'subject'       => $subject,
				'mailbox'       => $mailbox,
				'from'          => $from,
				'reason'        => $reason,
				'connection_id' => $connection_id,
				'event'         => (string) ( $event['event'] ?? '' ),
				'source'        => 'webhook',
				'correlated'    => is_array( $origin ) || null !== $connection_id,
			)
		);

		// A soft bounce may tip this recipient over the repeated-soft
		// threshold into a synthetic hard bounce.
		if ( 'soft' === $disposition ) {
			$this->promoter->maybe_promote(
				array(
					'email'         => $email,
					'subject'       => $subject,
					'provider'      => $provider,
					'mailbox'       => $mailbox,
					'from'          => $from,
					'connection_id' => $connection_id,
					'client_ref'    => $client_ref,
				)
			);
		}

		return true;
	}

	/**
	 * Pull the caller's correlation token out of a send-log row's JSON context
	 * (written by Send_Logger as `client_ref`). Returns '' when absent.
	 *
	 * @param array<string, mixed> $row
	 */
	private function client_ref_from_row( array $row ): string {
		$context = $row['context'] ?? '';
		if ( is_string( $context ) && '' !== $context ) {
			$decoded = json_decode( $context, true );
			if ( is_array( $decoded ) && isset( $decoded['client_ref'] ) ) {
				return (string) $decoded['client_ref'];
			}
		}
		return '';
	}

	/**
	 * Find an active connection by provider + mailbox address, for bridges
	 * (Gmail) whose bounces can't be correlated by message id.
	 *
	 * @return array<string, mixed>|null
	 */
	private function find_connection( string $provider, string $mailbox ): ?array {
		$mailbox = strtolower( trim( $mailbox ) );
		if ( '' === $provider || '' === $mailbox ) {
			return null;
		}
		foreach ( $this->connections->all() as $conn ) {
			if (
				(string) ( $conn['provider'] ?? '' ) === $provider
				&& strtolower( (string) ( $conn['email'] ?? '' ) ) === $mailbox
			) {
				return $conn;
			}
		}
		return null;
	}
}
