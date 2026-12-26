<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * This site as a client of an Emerge account (app.emerge-email.com,
 * its public API, /api/v1). Nothing here runs until an admin clicks "Connect
 * Emerge" — no request leaves the site before that.
 *
 * Connecting is Emerge Connect — OAuth 2.0 authorization code with PKCE,
 * the same flow every Emerge integration uses: connect_url() opens Emerge's
 * approval page with this site as the installation, a redirect URI in our
 * own wp-admin, a random state and the PKCE challenge; the admin approves
 * there; Emerge redirects back with a one-time code, which
 * maybe_complete_link() exchanges (with the verifier) at /api/v1/oauth/token
 * for an access token, stored encrypted in wp_options like the other
 * connections' credentials.
 *
 * Once linked, Mailer sends every wp_mail() through send() first — through
 * the account's Emerge senders, counted against its plan. A failure Emerge
 * marks `retryElsewhere` (quota reached, sending paused, no sender, Emerge
 * unreachable) falls through to the site's own connections and then to
 * WordPress's default mail, so transactional mail is never lost. A 401 means
 * the key was revoked (from the Emerge dashboard), so the link is dropped.
 */
class Platform {

	public const OPTION_LINK      = 'emerge_mail_platform_enc';
	public const CONNECTION_ID    = 'emerge';
	/** Emerge Mail's Emerge Connect client_id. */
	private const CLIENT_ID       = 'emerge-mail';
	private const SESSION_PREFIX  = 'emerge_mail_link_';
	private const ACCOUNT_CACHE   = 'emerge_mail_platform_account';
	private const ACCOUNT_TTL     = 5 * MINUTE_IN_SECONDS;
	// Matches the platform's per-request attachment cap (lib/transactional-send.ts).
	private const MAX_ATTACHMENT_BYTES = 15 * MB_IN_BYTES;

	public function __construct(
		private readonly Settings $settings,
	) {}

	// ---- link state -------------------------------------------------------------

	/**
	 * @return array{key?: string, site_url?: string, linked_at?: int}
	 */
	private function link(): array {
		$raw = (string) get_option( self::OPTION_LINK, '' );
		if ( '' === $raw ) {
			return array();
		}
		try {
			$data = json_decode( $this->settings->crypto()->decrypt( $raw ), true );
			return is_array( $data ) ? $data : array();
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	public function is_linked(): bool {
		return '' !== (string) ( $this->link()['key'] ?? '' );
	}

	private function forget_link(): void {
		delete_option( self::OPTION_LINK );
		delete_transient( self::ACCOUNT_CACHE );
		// A new link starts its own feed (Platform_Sync) and re-syncs every
		// contact (the campaigns module's Platform_Contact_Sync).
		delete_option( Platform_Sync::OPTION_CURSOR );
		delete_option( 'emerge_mail_campaigns_contacts_cursor' );
	}

	// ---- URLs ---------------------------------------------------------------------

	/**
	 * Where the admin's browser goes (the connect page, dashboard links).
	 * Filterable for local development against a dev copy of Emerge.
	 */
	public function app_url(): string {
		return rtrim( (string) apply_filters( 'emerge_mail_platform_url', $this->settings->get_oauth_base_url() ), '/' );
	}

	/**
	 * Where this server calls the API. Defaults to app_url(); split out
	 * because a containerised dev site may reach the host's Emerge on a
	 * different address than the browser does.
	 */
	private function api_url(): string {
		return $this->api_base() . '/api/v1';
	}

	/** The API's origin, before any /api/… path. */
	private function api_base(): string {
		return rtrim( (string) apply_filters( 'emerge_mail_platform_api_url', $this->app_url() ), '/' );
	}

	/**
	 * The Emerge Connect URL. Generates a fresh state + PKCE pair per render;
	 * the verifier and redirect URI wait in a transient for the return trip.
	 *
	 * @param bool $popup Return to a self-closing page (see OAuth_Client) instead of the settings screen.
	 */
	public function connect_url( bool $popup = false ): string {
		$pkce  = Pkce::generate();
		$state = wp_generate_password( 32, false, false );

		$args = array(
			'page'                => Admin::PAGE_SLUG,
			'emerge_mail_connect' => '1',
		);
		if ( $popup ) {
			$args['emerge_mail_popup'] = '1';
		}
		$redirect_uri = add_query_arg( $args, admin_url( 'admin.php' ) );
		set_transient(
			self::SESSION_PREFIX . $state,
			array(
				'verifier'     => $pkce['verifier'],
				'redirect_uri' => $redirect_uri,
			),
			15 * MINUTE_IN_SECONDS
		);

		return $this->app_url() . '/connect/authorize?' . http_build_query(
			array(
				'response_type'         => 'code',
				'client_id'             => self::CLIENT_ID,
				'redirect_uri'          => $redirect_uri,
				'state'                 => $state,
				'code_challenge'        => $pkce['challenge'],
				'code_challenge_method' => 'S256',
				'installation'          => home_url(),
				'installation_name'     => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	// ---- linking ----------------------------------------------------------------

	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_complete_link' ) );
	}

	/**
	 * The return leg of Emerge Connect: Emerge redirected the admin back here
	 * with ?emerge_mail_connect=1&code=…&state=… (or &error=access_denied).
	 */
	public function maybe_complete_link(): void {
		if ( ! isset( $_GET['emerge_mail_connect'], $_GET['state'], $_GET['page'] ) || Admin::PAGE_SLUG !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The state below is the CSRF check.
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state    = preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_GET['state'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reduced to alphanumerics.
		$is_popup = ! empty( $_GET['emerge_mail_popup'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$session = '' !== $state ? get_transient( self::SESSION_PREFIX . $state ) : false;
		delete_transient( self::SESSION_PREFIX . $state );
		if ( ! is_array( $session ) || empty( $session['verifier'] ) || empty( $session['redirect_uri'] ) ) {
			OAuth_Client::finish( __( 'The Emerge connection expired. Please try connecting again.', 'emerge-mail' ), null, $is_popup );
			return;
		}
		if ( isset( $_GET['error'] ) || ! isset( $_GET['code'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			OAuth_Client::finish( __( 'Connecting to Emerge was cancelled.', 'emerge-mail' ), null, $is_popup );
			return;
		}
		$code = sanitize_text_field( wp_unslash( $_GET['code'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$result = $this->request(
			'POST',
			'/oauth/token',
			array(
				'grant_type'     => 'authorization_code',
				'client_id'      => self::CLIENT_ID,
				'code'           => $code,
				'code_verifier'  => (string) $session['verifier'],
				'redirect_uri'   => (string) $session['redirect_uri'],
				'contact_email'  => (string) get_option( 'admin_email' ),
				'client_version' => EMERGE_MAIL_VERSION,
			),
			false
		);
		if ( is_wp_error( $result ) || empty( $result['access_token'] ) ) {
			$message = is_wp_error( $result ) ? $result->get_error_message() : __( 'Emerge did not return an access token.', 'emerge-mail' );
			OAuth_Client::finish( $message, null, $is_popup );
			return;
		}

		delete_option( Platform_Sync::OPTION_CURSOR );
		delete_option( 'emerge_mail_campaigns_contacts_cursor' );
		update_option(
			self::OPTION_LINK,
			$this->settings->crypto()->encrypt(
				(string) wp_json_encode(
					array(
						'key'       => (string) $result['access_token'],
						'site_url'  => home_url(),
						'linked_at' => time(),
					)
				)
			),
			false
		);
		if ( is_array( $result['account'] ?? null ) ) {
			set_transient( self::ACCOUNT_CACHE, $result['account'], self::ACCOUNT_TTL );
		}
		OAuth_Client::finish( null, __( 'Connected to Emerge. Your site’s email now sends through your Emerge senders.', 'emerge-mail' ), $is_popup );
	}

	/** Revokes the key on Emerge (best effort) and forgets it here either way. */
	public function disconnect(): void {
		if ( $this->is_linked() ) {
			$this->request( 'DELETE', '/connection', null, true, 10 );
		}
		$this->forget_link();
	}

	// ---- account ------------------------------------------------------------------

	/**
	 * The linked workspace's plan, usage and senders (GET /api/v1/account),
	 * cached for a few minutes. Null when unlinked or Emerge is unreachable.
	 *
	 * @return array<string, mixed>|null
	 */
	public function account( bool $refresh = false ): ?array {
		if ( ! $this->is_linked() ) {
			return null;
		}
		if ( ! $refresh ) {
			$cached = get_transient( self::ACCOUNT_CACHE );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$result = $this->request( 'GET', '/account', null, true, 10 );
		if ( is_wp_error( $result ) ) {
			return null;
		}
		set_transient( self::ACCOUNT_CACHE, $result, self::ACCOUNT_TTL );
		return $result;
	}

	/**
	 * Whether the account has at least one sender that can send right now.
	 *
	 * @param array<string, mixed> $account
	 */
	public static function has_usable_sender( array $account ): bool {
		foreach ( (array) ( $account['senders'] ?? array() ) as $sender ) {
			if ( ! empty( $sender['enabled'] ) && 'reauth_required' !== ( $sender['status'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	// ---- changes ------------------------------------------------------------------

	/**
	 * What Emerge recorded about this site's mail since `$cursor`
	 * (GET /api/v1/changes): `bounces` plus the next `cursor` and `more`.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function changes( string $cursor = '' ) {
		return $this->request( 'GET', '/changes' . ( '' !== $cursor ? '?cursor=' . rawurlencode( $cursor ) : '' ), null, true, 20 );
	}

	// ---- contacts & campaigns -------------------------------------------------------
	// Emerge Mail decides who and what (contacts, segments, the rendered
	// email); Emerge sends it — see emerge-webapp's lib/client-campaigns.ts and
	// lib/client-automations.ts. Batches are capped at these sizes there.

	public const BATCH_SIZE = 1000;
	/** Recipients per automation enrollment call. */
	public const ENROLL_BATCH_SIZE = 100;

	/**
	 * Upsert contacts: `[ [ 'email' => …, 'status' => 'subscribed'|'unsubscribed' ], … ]`.
	 * Returns `created`, `unsubscribed` and `suppressed` (addresses Emerge
	 * won't email, to mirror locally).
	 *
	 * @param array<int, array{email: string, status?: string}> $contacts
	 * @return array<string, mixed>|\WP_Error
	 */
	public function sync_contacts( array $contacts ) {
		return $this->request( 'POST', '/contacts', array( 'contacts' => array_values( $contacts ) ), true, 60 );
	}

	/**
	 * Everything Emerge holds about an address in this site's workspace
	 * (WordPress's Export Personal Data — Privacy).
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function privacy_export( string $email ) {
		return $this->request( 'POST', '/privacy/export', array( 'email' => $email ), true, 30 );
	}

	/**
	 * Erases an address from this site's workspace (WordPress's Erase
	 * Personal Data — Privacy). Returns `erased` counts and `retained`.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function privacy_erase( string $email ) {
		return $this->request( 'POST', '/privacy/erase', array( 'email' => $email ), true, 30 );
	}

	/**
	 * Create (or, before launch, update) a campaign keyed by our own
	 * `externalId`: name, subject, html, fromName, replyTo, track,
	 * unsubscribeLink, audience. Returns its summary — `id`, `status`,
	 * `stats`, `url`.
	 *
	 * @param array<string, mixed> $campaign
	 * @return array<string, mixed>|\WP_Error
	 */
	public function upsert_campaign( array $campaign ) {
		return $this->request( 'POST', '/campaigns', $campaign, true, 30 );
	}

	/**
	 * Add recipients to a draft: `[ [ 'email' => …, 'mergeData' => [ 'first_name' => … ] ], … ]`.
	 * Returns `added` and `skipped` (not subscribed on Emerge).
	 *
	 * @param array<int, array{email: string, mergeData?: array<string, string>}> $recipients
	 * @return array<string, mixed>|\WP_Error
	 */
	public function add_campaign_recipients( string $campaign_id, array $recipients ) {
		return $this->request( 'POST', '/campaigns/' . rawurlencode( $campaign_id ) . '/recipients', array( 'recipients' => array_values( $recipients ) ), true, 60 );
	}

	/**
	 * Launch a draft now, or at a UNIX timestamp — with `$from_audience`, to
	 * its Emerge segment rather than uploaded recipients.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function launch_campaign( string $campaign_id, ?int $send_at = null, bool $from_audience = false ) {
		$body = null !== $send_at ? array( 'scheduledAt' => gmdate( 'c', $send_at ) ) : array();
		if ( $from_audience ) {
			// Emerge takes the recipients from the campaign's segment.
			$body['audience'] = 'segment';
		}
		return $this->request( 'POST', '/campaigns/' . rawurlencode( $campaign_id ) . '/launch', $body, true, 60 );
	}

	/**
	 * Several campaigns' status and live stats in one call (up to 100 ids) —
	 * `[ [ 'id', 'status', 'pausedReason', 'scheduledAt', 'sentAt', 'stats', 'url' ], … ]`.
	 * Ids Emerge doesn't know for this site are left out.
	 *
	 * @param array<int, string> $campaign_ids
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function campaigns( array $campaign_ids ) {
		$result = $this->request( 'GET', '/campaigns?ids=' . rawurlencode( implode( ',', $campaign_ids ) ), null, true, 10 );
		return is_wp_error( $result ) ? $result : array_values( (array) ( $result['campaigns'] ?? array() ) );
	}

	/**
	 * The workspace's contact counts — `[ 'total', 'byStatus' => [ 'subscribed' => …, … ] ]`.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function contact_counts() {
		return $this->request( 'GET', '/contacts/summary', null, true, 15 );
	}

	/**
	 * Pause (or resume) a scheduled/sending campaign.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function pause_campaign( string $campaign_id, bool $paused = true ) {
		return $this->request( 'POST', '/campaigns/' . rawurlencode( $campaign_id ) . '/pause', array( 'paused' => $paused ), true, 30 );
	}

	/**
	 * The workspace's segments — `[ [ 'id', 'name', 'kind', 'subscribed' ] ]` —
	 * cached for a minute (audience pickers render it on every load).
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function segments( bool $fresh = false ) {
		$cached = $fresh ? false : get_transient( 'emerge_mail_platform_segments' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$result = $this->request( 'GET', '/segments', null, true, 15 );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$segments = array_values( (array) ( $result['segments'] ?? array() ) );
		set_transient( 'emerge_mail_platform_segments', $segments, MINUTE_IN_SECONDS );
		return $segments;
	}

	/**
	 * The workspace's signup forms — `[ [ 'id', 'name', 'title', 'doubleOptIn', 'segment' ] ]`.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function forms() {
		$result = $this->request( 'GET', '/forms', null, true, 15 );
		return is_wp_error( $result ) ? $result : array_values( (array) ( $result['forms'] ?? array() ) );
	}

	/**
	 * A signup sent to one of the workspace's forms (double opt-in, its
	 * segment). Returns `subscribed` or `pending` (a confirmation email went out).
	 *
	 * @return string|\WP_Error
	 */
	public function submit_form( string $form_id, string $email ) {
		$result = $this->request( 'POST', '/forms/' . rawurlencode( $form_id ) . '/submit', array( 'email' => $email ), true, 20 );
		return is_wp_error( $result ) ? $result : (string) ( $result['outcome'] ?? 'subscribed' );
	}

	/**
	 * Create or update an automation: per person (a welcome email — `subject`,
	 * `html` with merge tags left in, `fromName`, `replyTo`) or, with
	 * `mode: broadcast`, sent to a `segment` on each run. Plus `externalId`,
	 * `name`, `status`, `externalUrl`. Returns its summary, with `id`.
	 *
	 * @param array<string, mixed> $automation
	 * @return array<string, mixed>|\WP_Error
	 */
	public function upsert_automation( array $automation ) {
		return $this->request( 'POST', '/automations', $automation, true, 30 );
	}

	/**
	 * Enroll the people a firing is for — each gets the email once. Returns
	 * `added` and `skipped` (not subscribed, or already enrolled).
	 *
	 * @param array<int, array{email: string, mergeData?: array<string, string>}> $recipients
	 * @return array<string, mixed>|\WP_Error
	 */
	public function enroll_automation( string $automation_id, array $recipients ) {
		return $this->request( 'POST', '/automations/' . rawurlencode( $automation_id ) . '/enroll', array( 'recipients' => array_values( $recipients ) ), true, 30 );
	}

	/**
	 * One run of a broadcast automation ("new post published"): that run's
	 * email, sent to the automation's segment. Returns the run's campaign.
	 *
	 * @param array<string, mixed> $run `externalId`, `name`, `subject`, `html`, `fromName`, `replyTo`, `unsubscribeLink`.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function run_automation( string $automation_id, array $run ) {
		return $this->request( 'POST', '/automations/' . rawurlencode( $automation_id ) . '/runs', $run, true, 60 );
	}

	/**
	 * A triggered automation's status and stats.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function automation( string $automation_id ) {
		return $this->request( 'GET', '/automations/' . rawurlencode( $automation_id ), null, true, 15 );
	}

	// ---- sending ------------------------------------------------------------------

	/**
	 * Send one wp_mail() through Emerge. Fires `emerge_mail_after_send_attempt`
	 * with the connection id `emerge`, like every other connection attempt, so
	 * the Activity Log records it.
	 *
	 * @return true|\WP_Error On failure the error data carries `retry_elsewhere`.
	 */
	public function send( Message $message ) {
		$result     = $this->send_inner( $message );
		$message_id = '';
		$from       = '';
		if ( is_array( $result ) ) {
			$message_id = (string) ( $result['providerMessageId'] ?? '' );
			$from       = (string) ( $result['from'] ?? '' );
			$result     = true;
		}

		/** This action is documented in includes/class-orchestrator.php */
		do_action( 'emerge_mail_after_send_attempt', self::CONNECTION_ID, $message, $result, $message_id, $from );

		return $result;
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private function send_inner( Message $message ) {
		$to = array_values( array_filter( array_map( static fn( $r ) => (string) ( $r['email'] ?? '' ), $message->to ) ) );
		if ( empty( $to ) ) {
			return new \WP_Error( 'emerge_platform_invalid_recipients', __( 'No recipient.', 'emerge-mail' ), array( 'retry_elsewhere' => false ) );
		}

		$attachments = array();
		$total       = 0;
		foreach ( $message->attachments as $file ) {
			$total += (int) @filesize( $file['path'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $total > self::MAX_ATTACHMENT_BYTES ) {
				// Too large for Emerge — let a direct connection try.
				return new \WP_Error( 'emerge_platform_attachments_too_large', __( 'Attachments are larger than Emerge accepts (15 MB).', 'emerge-mail' ), array( 'retry_elsewhere' => true ) );
			}
			$bytes = file_get_contents( $file['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment path from wp_mail().
			if ( false === $bytes ) {
				continue;
			}
			$attachments[] = array(
				'filename'    => (string) $file['filename'],
				'contentType' => (string) $file['mime'],
				'base64'      => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Attachment transport encoding.
			);
		}

		$configured = $this->settings->get_from_name();
		$from_name  = (string) ( $message->from['name'] ?? '' );
		if ( '' === $from_name ) {
			$from_name = $message->from_name; // Set by wp_mail_from_name alone.
		}
		if ( '' === $from_name ) {
			$from_name = '' !== $configured ? $configured : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		}

		// Only a Reply-To the email itself carries (a contact form's "reply to
		// the visitor", say). Otherwise Emerge applies the workspace's default
		// Reply-To (Senders → Sender settings); the "Reply-To" setting here is
		// for this site's own connections only.
		$reply_to = (string) ( $message->reply_to['email'] ?? '' );

		// Emerge's one transactional endpoint, shared with its public send
		// API; a linked site may use it on any plan.
		return $this->request(
			'POST',
			'/send',
			array(
				'to'          => $to,
				'cc'          => array_values( array_map( static fn( $r ) => (string) ( $r['email'] ?? '' ), $message->cc ) ),
				'bcc'         => array_values( array_map( static fn( $r ) => (string) ( $r['email'] ?? '' ), $message->bcc ) ),
				'replyTo'     => $reply_to,
				'fromName'    => $from_name,
				'subject'     => $message->subject,
				'html'        => $message->html,
				'text'        => $message->text,
				'attachments' => $attachments,
				// Transactional mail isn't open/click tracked — bounces and
				// errors are still recorded.
				'track'       => false,
				// The caller's X-Emerge-Mail-Ref, kept with the message in
				// Emerge and returned with its bounces (Platform_Sync).
				'ref'         => $message->client_ref(),
			),
			true,
			30
		);
	}

	// ---- HTTP -------------------------------------------------------------------

	/**
	 * One API call. Returns the decoded body, or a WP_Error whose data
	 * carries `status` and `retry_elsewhere`. Drops the link on a 401.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request( string $method, string $path, ?array $body, bool $authed = true, int $timeout = 20 ) {
		$headers = array(
			'Accept'                  => 'application/json',
			'X-Emerge-Client-Version' => EMERGE_MAIL_VERSION,
		);
		if ( $authed ) {
			$key = (string) ( $this->link()['key'] ?? '' );
			if ( '' === $key ) {
				return new \WP_Error( 'emerge_platform_unlinked', __( 'This site is not connected to Emerge.', 'emerge-mail' ), array( 'retry_elsewhere' => true ) );
			}
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => $headers,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		// Every path is under Emerge's public API, /api/v1.
		$url      = $this->api_url() . $path;
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'emerge_platform_unreachable',
				/* translators: %s: error message */
				sprintf( __( 'Couldn’t reach Emerge: %s', 'emerge-mail' ), $response->get_error_message() ),
				array( 'retry_elsewhere' => true )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 && is_array( $data ) ) {
			return $data;
		}

		if ( 401 === $status && $authed ) {
			$this->forget_link();
		}
		$error = is_array( $data['error'] ?? null ) ? $data['error'] : array();
		// The OAuth endpoints answer in OAuth's own shape: { error, error_description }.
		if ( is_string( $data['error'] ?? null ) ) {
			$error = array(
				'code'    => $data['error'],
				'message' => (string) ( $data['error_description'] ?? $data['error'] ),
			);
		}
		$code  = sanitize_key( (string) ( $error['code'] ?? 'http_' . $status ) );
		return new \WP_Error(
			'emerge_platform_' . $code,
			(string) ( $error['message'] ?? sprintf( /* translators: %d: HTTP status */ __( 'Emerge returned HTTP %d.', 'emerge-mail' ), $status ) ),
			array(
				'status'          => $status,
				// A revoked link and unknown failures (5xx, malformed) always
				// fall back; otherwise Emerge says whether another transport could help.
				'retry_elsewhere' => 401 === $status || $status >= 500 || ! empty( $error['retryElsewhere'] ),
			)
		);
	}

	/** Whether a send() failure should fall through to the next transport. */
	public static function should_retry_elsewhere( \WP_Error $error ): bool {
		$data = $error->get_error_data();
		return is_array( $data ) && ! empty( $data['retry_elsewhere'] );
	}
}
