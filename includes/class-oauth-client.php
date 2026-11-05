<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * OAuth PKCE + WP HTTP API calls to the stateless OAuth proxy.
 */
class OAuth_Client {

	private const TRANSIENT_PREFIX = 'emerge_oauth_';

	public function __construct(
		private readonly Settings $settings,
	) {}

	/**
	 * @param bool $popup When true, the encoded return_url carries an
	 *                    `emerge_mail_popup=1` flag so the proxy redirects the
	 *                    popup back to our own admin page (same origin as the
	 *                    opener), where maybe_complete_oauth() exchanges the code,
	 *                    saves the connection, and renders a self-closing page
	 *                    that signals the opener to reload. The redirect (rather
	 *                    than the proxy's cross-origin postMessage bridge) keeps
	 *                    completion same-origin, so it survives the provider
	 *                    consent screen's Cross-Origin-Opener-Policy severing
	 *                    window.opener. When false, the same redirect flow runs
	 *                    full-page in the current tab.
	 */
	public function authorize_url( string $provider, bool $popup = false ): string {
		$pkce       = Pkce::generate();
		$session_id = wp_generate_uuid4();

		$return_url = admin_url( 'admin.php?page=emerge-mail' );
		if ( $popup ) {
			$return_url = add_query_arg( 'emerge_mail_popup', '1', $return_url );
		}
		$state = Pkce::encode_state( $session_id, $return_url );

		set_transient(
			self::TRANSIENT_PREFIX . $session_id,
			array( 'verifier' => $pkce['verifier'], 'provider' => $provider ),
			15 * MINUTE_IN_SECONDS
		);

		$query = array(
			'state'          => $state,
			'code_challenge' => $pkce['challenge'],
		);

		return $this->base_url() . '/oauth/' . rawurlencode( $provider ) . '/authorize?' . http_build_query( $query );
	}

	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_complete_oauth' ) );
	}

	public function maybe_complete_oauth(): void {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore

		// Emerge Connect's return trip is Platform::maybe_complete_link()'s.
		if ( '' === $code || '' === $state || isset( $_GET['emerge_mail_connect'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$decoded  = Pkce::decode_state( $state );
		$is_popup = ( $decoded && ! empty( $decoded['return_url'] ) )
			? $this->return_url_is_popup( $decoded['return_url'] )
			: false;

		if ( ! $decoded ) {
			self::finish( __( 'Invalid OAuth state.', 'emerge-mail' ), null, false );
			return;
		}

		$session = get_transient( self::TRANSIENT_PREFIX . $decoded['id'] );
		delete_transient( self::TRANSIENT_PREFIX . $decoded['id'] );

		if ( ! is_array( $session ) || empty( $session['verifier'] ) || empty( $session['provider'] ) ) {
			self::finish( __( 'OAuth session expired. Try connecting again.', 'emerge-mail' ), null, $is_popup );
			return;
		}

		$provider     = (string) $session['provider'];
		$redirect_uri = $this->callback_uri( $provider );
		$tokens       = $this->exchange_code( $provider, $code, (string) $session['verifier'], $redirect_uri );

		if ( is_wp_error( $tokens ) ) {
			self::finish( $tokens->get_error_message(), null, $is_popup );
			return;
		}

		$store = new Connection_Store( $this->settings );
		// Direct connections can only be renewed, not added: signing in again
		// to a mailbox that's already connected refreshes it; any other
		// account goes through Emerge.
		$known = false;
		foreach ( $store->all() as $conn ) {
			if ( ( $conn['provider'] ?? '' ) === ( $tokens['provider'] ?? '' ) && strtolower( (string) ( $conn['email'] ?? '' ) ) === strtolower( (string) ( $tokens['email'] ?? '' ) ) ) {
				$known = true;
				break;
			}
		}
		if ( ! $known ) {
			self::finish( __( 'New email connections can’t be added any more — connect Emerge and add this account as a sender there instead. To renew an existing connection, sign in to the same mailbox.', 'emerge-mail' ), null, $is_popup );
			return;
		}
		$store->upsert_from_oauth( $tokens );
		self::finish( null, __( 'Email account reconnected.', 'emerge-mail' ), $is_popup );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exchange_code( string $provider, string $code, string $verifier, string $redirect_uri ) {
		return $this->post_json(
			'/oauth/' . rawurlencode( $provider ) . '/token',
			array(
				'code'          => $code,
				'code_verifier' => $verifier,
				'redirect_uri'  => $redirect_uri,
			)
		);
	}

	/**
	 * @return array{access_token: string, refresh_token: string, expiry: int, scope?: string}|\WP_Error
	 */
	public function refresh_tokens( string $provider, string $refresh_token ) {
		$result = $this->post_json(
			'/oauth/' . rawurlencode( $provider ) . '/refresh',
			array( 'refresh_token' => $refresh_token )
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'access_token'  => (string) ( $result['access_token'] ?? '' ),
			'refresh_token' => (string) ( $result['refresh_token'] ?? $refresh_token ),
			'expiry'        => (int) strtotime( (string) ( $result['expires_at'] ?? '' ) ),
			'scope'         => (string) ( $result['scope'] ?? '' ),
		);
	}

	public function callback_uri( string $provider ): string {
		return $this->base_url() . '/oauth/' . rawurlencode( $provider ) . '/callback';
	}

	private function base_url(): string {
		return rtrim( $this->settings->get_oauth_base_url(), '/' );
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>|\WP_Error
	 */
	private function post_json( string $path, array $body ) {
		$response = wp_remote_post(
			$this->base_url() . $path,
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 || ! is_array( $data ) ) {
			$detail = is_array( $data ) ? ( $data['detail'] ?? $data['title'] ?? 'OAuth request failed' ) : 'OAuth request failed';
			return new \WP_Error( 'emerge_oauth', (string) $detail, array( 'status' => $code ) );
		}

		return $data;
	}

	/**
	 * Funnel for every OAuth termination path — success or error, popup
	 * or same-window — shared with the Emerge connect flow (Platform). Stashes the message into the standard admin-notice
	 * transient (so the next page render picks it up), then either
	 * renders the popup-completion HTML or does the classic redirect.
	 */
	public static function finish( ?string $error_message, ?string $success_message, bool $is_popup ): void {
		if ( null !== $error_message ) {
			set_transient( 'emerge_mail_admin_error', $error_message, 30 );
		}
		if ( null !== $success_message ) {
			set_transient( 'emerge_mail_admin_success', $success_message, 30 );
		}

		if ( $is_popup ) {
			self::render_popup_completion( $error_message, $success_message );
			exit;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=emerge-mail' ) );
		exit;
	}

	/**
	 * Tiny self-contained HTML page rendered inside the OAuth popup after the
	 * callback runs. It signals the settings page to reload (so it picks up the
	 * success/error transient the callback just set) and closes itself.
	 *
	 * The reload is signalled two ways for robustness:
	 *  - `postMessage` to `window.opener` — the fast path, but the opener link
	 *    is frequently severed by the provider consent screen's
	 *    Cross-Origin-Opener-Policy, leaving `window.opener` null on return;
	 *  - a `localStorage` write — a same-origin channel that survives COOP, so
	 *    the opener tab's `storage` listener reloads even when postMessage can't
	 *    be delivered.
	 *
	 * The page is only ever served in popup mode (the same-window flow redirects
	 * instead), so it always tries to close itself; if the browser blocks the
	 * close it leaves the "you can close this window" message rather than
	 * navigating the popup to the settings page.
	 */
	private static function render_popup_completion( ?string $error_message, ?string $success_message ): void {
		$payload    = wp_json_encode(
			array(
				'type'    => 'emerge-mail-oauth-complete',
				'success' => null === $error_message,
				'message' => (string) ( $error_message ?? $success_message ?? '' ),
			)
		);
		$is_success = null === $error_message;
		$banner     = $is_success
			? __( 'Connection saved. You can close this window.', 'emerge-mail' )
			: __( "Couldn't connect. You can close this window.", 'emerge-mail' );

		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		?><!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8" />
	<title><?php esc_html_e( 'Connecting…', 'emerge-mail' ); ?></title>
	<meta name="viewport" content="width=device-width,initial-scale=1" />
	<style>
		body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f6f7f7; color: #1f2937; margin: 0; padding: 48px 24px; text-align: center; }
		.wrap { max-width: 360px; margin: 0 auto; }
		h1 { font-size: 18px; margin: 0 0 8px; font-weight: 600; }
		p { font-size: 14px; color: #4b5563; margin: 0; }
	</style>
</head>
<body>
	<div class="wrap">
		<h1><?php echo esc_html( $is_success ? __( 'Connected', 'emerge-mail' ) : __( 'Connection failed', 'emerge-mail' ) ); ?></h1>
		<p><?php echo esc_html( $banner ); ?></p>
	</div>
	<script>
	( function () {
		var payload = <?php echo $payload; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode produces JSON-safe output. ?>;
		// Same-origin signal that survives Cross-Origin-Opener-Policy severing
		// window.opener: the settings tab listens for this storage event and
		// reloads. A timestamp guarantees the value changes each run.
		try {
			window.localStorage.setItem( 'emerge-mail-oauth-complete', String( Date.now() ) );
		} catch ( e ) {}
		// Fast path when the opener link is still intact.
		try {
			if ( window.opener && ! window.opener.closed ) {
				window.opener.postMessage( payload, location.origin );
			}
		} catch ( e ) {}
		// This page is only served inside a script-opened popup, so close it.
		// If the browser refuses, the "you can close this window" message stays
		// on screen — we deliberately don't navigate the popup to the settings
		// page (that would just show a second copy of the admin in the popup).
		window.close();
	} )();
	</script>
</body>
</html>
		<?php
	}

	private function return_url_is_popup( string $return_url ): bool {
		$parts = wp_parse_url( $return_url );
		if ( ! is_array( $parts ) || empty( $parts['query'] ) ) {
			return false;
		}
		$query = array();
		parse_str( $parts['query'], $query );
		return ! empty( $query['emerge_mail_popup'] );
	}
}
