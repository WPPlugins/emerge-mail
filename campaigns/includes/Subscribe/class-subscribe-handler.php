<?php

namespace Emerge\Campaigns\Subscribe;

use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Processes Emerge Subscribe form submissions. Same path is used by the
 * shortcode, block, and widget — the form fields and POST shape are
 * identical across all three entry points, so this handler doesn't need
 * to know which one fired it.
 *
 * Two transport paths share one validation core (`process()`):
 *   - Classic POST → init hook → 302 redirect with stashed result (no-JS
 *     fallback, still works if subscribe.js fails to load).
 *   - JSON POST to `/wp-json/emerge-campaigns/v1/subscribe` → REST handler
 *     returns the result code in the response body (subscribe.js path).
 *
 * Single opt-in for v1: a successful submission inserts (or updates)
 * a Contact with `source = Contact::SOURCE_SUBSCRIBE`. Double opt-in
 * with a confirmation email is on the roadmap for a later release.
 *
 * Spam controls baked in:
 *   - Nonce (per WordPress session) on every submit
 *   - Honeypot hidden field (`emerge_campaigns_subscribe_url`) — bots
 *     fill name="url"-style fields by reflex; a non-empty value here is
 *     silently accepted (pretend success) so the bot doesn't retry under
 *     a different probe
 *   - Per-IP rate limit (default 5/hour, filterable)
 */
final class Subscribe_Handler {

	public const ACTION_PARAM   = 'emerge_campaigns_subscribe_action';
	public const EMAIL_PARAM    = 'emerge_campaigns_subscribe_email';
	public const FIRST_PARAM    = 'emerge_campaigns_subscribe_first_name';
	public const LAST_PARAM     = 'emerge_campaigns_subscribe_last_name';
	public const HONEYPOT_PARAM = 'emerge_campaigns_subscribe_url';
	public const NONCE_NAME     = '_emerge_campaigns_subscribe_nonce';
	public const NONCE_ACTION   = 'emerge_campaigns_subscribe';

	public const REST_NAMESPACE     = 'emerge-campaigns/v1';
	public const REST_ROUTE         = '/subscribe';
	// The external-systems webhook this plugin used to offer (removed — Emerge's
	// contacts API and webhook automations replace it). Its key is cleaned up
	// by the module migration.
	public const OPTION_API_KEY = 'emerge_mail_campaigns_webhook_api_key';

	// Result codes surfaced to the renderer via a per-session transient
	// (classic path) and to subscribe.js via the REST response body.
	public const RESULT_SUCCESS         = 'success';
	// Sent to an Emerge form with double opt-in: a confirmation email is on its way.
	public const RESULT_PENDING         = 'pending';
	public const RESULT_INVALID_EMAIL   = 'invalid_email';
	public const RESULT_RATE_LIMITED    = 'rate_limited';
	public const RESULT_NONCE_FAILED    = 'nonce_failed';
	public const RESULT_ERROR           = 'error';

	private const RESULT_TRANSIENT_PREFIX = 'emerge_campaigns_subscribe_result_';
	/** The Emerge form signups go to (Settings); none keeps them as contacts here. */
	public const OPTION_EMERGE_FORM       = 'emerge_mail_campaigns_subscribe_form';
	private const RATE_TRANSIENT_PREFIX   = 'emerge_campaigns_subscribe_rate_';

	public function __construct(
		private ?Contact_Repository $contacts = null,
	) {
		$this->contacts ??= new Contact_Repository();
	}

	public function register(): void {
		// Priority 5 so this fires before the public_endpoints `init` callback —
		// not strictly necessary (they read different params), but keeps the
		// subscribe redirect happening before any later init work.
		add_action( 'init', array( $this, 'maybe_handle' ), 5 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_subscribe' ),
				/*
				 * Intentionally public endpoint — this is a self-service
				 * subscribe form for site visitors, not an authenticated
				 * action. `__return_true` is the correct
				 * `permission_callback` per WordPress.org guidelines for
				 * endpoints designed for unauthenticated access.
				 *
				 * Anti-abuse layered inside the handler before any
				 * persistence happens:
				 *   1. `wp_verify_nonce()` against the form nonce embedded
				 *      in the rendered subscribe markup (re-used here
				 *      instead of the WP REST nonce so the same nonce
				 *      backs the classic-POST and AJAX paths).
				 *   2. Honeypot field — silent success on detected bots so
				 *      we don't train them with explicit rejections.
				 *   3. Per-IP rate limit (default 5/hour, filterable via
				 *      `emerge_campaigns_subscribe_rate_limit`).
				 *   4. `sanitize_email()` + `is_email()` validation;
				 *      `sanitize_text_field()` on the name fields.
				 */
				'permission_callback' => '__return_true',
				'args'                => array(
					'email' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_email',
					),
					'first_name' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'last_name' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'honeypot' => array(
						'type'     => 'string',
						'required' => false,
					),
					'nonce' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

	}

	/**
	 * Classic-POST path. Submitted by the form when JS is unavailable (or
	 * before subscribe.js loads). Stashes the result in a per-IP transient
	 * and redirects back to the originating page so the renderer can show
	 * the success/error notice on the next request.
	 */
	public function maybe_handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified inside process().
		if ( ! isset( $_POST[ self::ACTION_PARAM ] ) ) {
			return;
		}

		$redirect_to = $this->resolve_redirect_url();

		$code = $this->process(
			array(
				'email'      => isset( $_POST[ self::EMAIL_PARAM ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::EMAIL_PARAM ] ) ) : '',
				'first_name' => isset( $_POST[ self::FIRST_PARAM ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::FIRST_PARAM ] ) ) : '',
				'last_name'  => isset( $_POST[ self::LAST_PARAM ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::LAST_PARAM ] ) ) : '',
				'honeypot'   => isset( $_POST[ self::HONEYPOT_PARAM ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::HONEYPOT_PARAM ] ) ) : '',
				'nonce'      => isset( $_POST[ self::NONCE_NAME ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_NAME ] ) ) : '',
			)
		);
		// phpcs:enable

		$this->stash_result( $code );
		$target = add_query_arg( 'emerge_subscribed', '1', $redirect_to ) . '#emerge-subscribe';
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * AJAX path. Returns JSON `{ ok, code, message }` so subscribe.js can
	 * render the inline notice without a page reload. Always responds with
	 * HTTP 200 — failures are encoded as `ok: false` in the body so the JS
	 * doesn't have to deal with mixed error-handling paths (fetch's network
	 * vs HTTP-status vs body-level failure).
	 */
	public function rest_subscribe( WP_REST_Request $request ): WP_REST_Response {
		$code = $this->process(
			array(
				'email'      => (string) ( $request->get_param( 'email' ) ?? '' ),
				'first_name' => (string) ( $request->get_param( 'first_name' ) ?? '' ),
				'last_name'  => (string) ( $request->get_param( 'last_name' ) ?? '' ),
				'honeypot'   => (string) ( $request->get_param( 'honeypot' ) ?? '' ),
				'nonce'      => (string) ( $request->get_param( 'nonce' ) ?? '' ),
			)
		);

		[ , $message ] = $this->result_copy( $code );

		return new WP_REST_Response(
			array(
				'ok'      => in_array( $code, array( self::RESULT_SUCCESS, self::RESULT_PENDING ), true ),
				'code'    => $code,
				'message' => $message,
			),
			200
		);
	}

	/**
	 * Shared validation + persistence core for the form transport paths.
	 * No HTTP side effects (no redirect, no transient stash, no
	 * response output) — caller decides how to surface the result.
	 *
	 * @param array{email:string, first_name:string, last_name:string, honeypot:string, nonce:string} $inputs
	 */
	private function process( array $inputs ): string {
		if ( ! wp_verify_nonce( $inputs['nonce'], self::NONCE_ACTION ) ) {
			return self::RESULT_NONCE_FAILED;
		}

		// Honeypot — silent success on detected bot to avoid retraining.
		if ( '' !== trim( $inputs['honeypot'] ) ) {
			return self::RESULT_SUCCESS;
		}

		if ( $this->is_rate_limited() ) {
			return self::RESULT_RATE_LIMITED;
		}

		$form_id  = (string) get_option( self::OPTION_EMERGE_FORM, '' );
		$platform = \Emerge_Mail\Plugin::instance()->platform();
		if ( '' !== $form_id && $platform && $platform->is_linked() ) {
			$code = $this->submit_to_emerge( $platform, $form_id, $inputs['email'] );
		} else {
			$code = $this->persist(
				$inputs['email'],
				$inputs['first_name'],
				$inputs['last_name'],
				Contact::SOURCE_SUBSCRIBE,
				Contact::CONSENT_EXPLICIT
			);
		}

		// Count any valid-email submission against the IP bucket (matches the
		// pre-refactor behaviour: invalid emails don't consume the quota).
		if ( self::RESULT_INVALID_EMAIL !== $code ) {
			$this->bump_rate_limit();
		}

		return $code;
	}

	/**
	 * Sends the signup to the Emerge form chosen in Settings — its double
	 * opt-in, segment and automations apply, and the contact lives in Emerge.
	 * Nothing is stored here: a failure is reported rather than falling back
	 * to a local signup that would skip the form's confirmation.
	 */
	private function submit_to_emerge( \Emerge_Mail\Platform $platform, string $form_id, string $email ): string {
		$email = sanitize_email( $email );
		if ( '' === $email || ! is_email( $email ) ) {
			return self::RESULT_INVALID_EMAIL;
		}
		$outcome = $platform->submit_form( $form_id, $email );
		if ( is_wp_error( $outcome ) ) {
			return self::RESULT_ERROR;
		}
		/** This action is documented in persist() below — the contact id is 0 (it's in Emerge). */
		do_action( 'emerge_campaigns_subscribed', 0, $email );
		return 'pending' === $outcome ? self::RESULT_PENDING : self::RESULT_SUCCESS;
	}

	/**
	 * Validates the email and upserts the contact here (no Emerge form
	 * chosen, or not connected). Fires `emerge_campaigns_subscribed`.
	 */
	private function persist( string $email, string $first_name, string $last_name, string $source, string $consent_basis ): string {
		$email = sanitize_email( $email );
		if ( '' === $email || ! is_email( $email ) ) {
			return self::RESULT_INVALID_EMAIL;
		}

		$contact_id = $this->contacts->upsert_by_email(
			array(
				'email'               => $email,
				'first_name'          => sanitize_text_field( $first_name ),
				'last_name'           => sanitize_text_field( $last_name ),
				'source'              => $source,
				'consent_basis'       => $consent_basis,
				'consent_recorded_at' => current_time( 'mysql' ),
			)
		);

		/**
		 * Fires after a successful subscription via the Subscribe form.
		 * Subscribers can send a welcome email, push to
		 * an external CRM, etc.
		 *
		 * @param int    $contact_id Resulting contact id.
		 * @param string $email      Subscribed email address.
		 */
		if ( $contact_id <= 0 ) {
			return self::RESULT_ERROR;
		}
		do_action( 'emerge_campaigns_subscribed', $contact_id, $email );

		return self::RESULT_SUCCESS;
	}

	/**
	 * Returns the result code stashed by the classic-POST path for the
	 * current client, or null if none. Consuming this *clears* it — display
	 * once, then forget. The REST path doesn't stash; subscribe.js renders
	 * the notice directly from the response body.
	 */
	public function consume_result(): ?string {
		$key   = $this->result_transient_key();
		$value = get_transient( $key );
		if ( false === $value ) {
			return null;
		}
		delete_transient( $key );
		return is_string( $value ) ? $value : null;
	}

	/**
	 * @return array{0:string, 1:string} `[ level, translated-message ]`
	 */
	public function result_copy( string $code ): array {
		switch ( $code ) {
			case self::RESULT_SUCCESS:
				return array( 'success', __( "Thanks — you're subscribed.", 'emerge-mail' ) );
			case self::RESULT_PENDING:
				return array( 'success', __( 'Almost done — check your inbox and click the link to confirm your subscription.', 'emerge-mail' ) );
			case self::RESULT_INVALID_EMAIL:
				return array( 'error', __( 'Please enter a valid email address.', 'emerge-mail' ) );
			case self::RESULT_RATE_LIMITED:
				return array( 'error', __( "You've submitted too many times. Try again in an hour.", 'emerge-mail' ) );
			case self::RESULT_NONCE_FAILED:
				return array( 'error', __( 'Your session expired. Reload the page and try again.', 'emerge-mail' ) );
			default:
				return array( 'error', __( 'Something went wrong. Please try again.', 'emerge-mail' ) );
		}
	}

	private function stash_result( string $code ): void {
		set_transient( $this->result_transient_key(), $code, 5 * MINUTE_IN_SECONDS );
	}

	private function result_transient_key(): string {
		// Tied to the visitor's IP so two simultaneous submitters on the
		// same site don't read each other's result.
		return self::RESULT_TRANSIENT_PREFIX . md5( $this->client_ip() );
	}

	private function is_rate_limited(): bool {
		/**
		 * Filters the maximum subscribe submissions allowed per IP per hour.
		 *
		 * @param int $limit Default 5.
		 */
		$limit = (int) apply_filters( 'emerge_campaigns_subscribe_rate_limit', 5 );
		if ( $limit <= 0 ) {
			return false;
		}
		$current = (int) get_transient( self::RATE_TRANSIENT_PREFIX . md5( $this->client_ip() ) );
		return $current >= $limit;
	}

	private function bump_rate_limit(): void {
		$key     = self::RATE_TRANSIENT_PREFIX . md5( $this->client_ip() );
		$current = (int) get_transient( $key );
		set_transient( $key, $current + 1, HOUR_IN_SECONDS );
	}

	private function client_ip(): string {
		// REMOTE_ADDR only — we intentionally don't trust forwarded headers
		// for rate limiting (trivially spoofable). Behind a reverse proxy
		// the rate bucket collapses to the proxy IP; tune with the filter
		// if you have a legitimate trust boundary.
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * Filters the client IP used for the per-IP subscribe rate limit
		 * and the result-stash transient key. Override if you have a
		 * trusted proxy and want to read X-Forwarded-For etc.
		 *
		 * @param string $ip Default REMOTE_ADDR.
		 */
		return (string) apply_filters( 'emerge_campaigns_subscribe_client_ip', $ip );
	}

	private function resolve_redirect_url(): string {
		$ref = isset( $_POST['_wp_http_referer'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wp_http_referer'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' !== $ref ) {
			return $ref;
		}
		$req = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '/';
		return $req;
	}
}
