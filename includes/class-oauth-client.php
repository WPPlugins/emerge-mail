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

	public function authorize_url( string $provider ): string {
		$pkce       = Pkce::generate();
		$session_id = wp_generate_uuid4();
		$return_url = admin_url( 'admin.php?page=emerge-mail' );
		$state      = Pkce::encode_state( $session_id, $return_url );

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

		if ( '' === $code || '' === $state ) {
			return;
		}

		$decoded = Pkce::decode_state( $state );
		if ( ! $decoded ) {
			set_transient( 'emerge_admin_error', __( 'Invalid OAuth state.', 'emerge-mail' ), 30 );
			$this->redirect_admin();
			return;
		}

		$session = get_transient( self::TRANSIENT_PREFIX . $decoded['id'] );
		delete_transient( self::TRANSIENT_PREFIX . $decoded['id'] );

		if ( ! is_array( $session ) || empty( $session['verifier'] ) || empty( $session['provider'] ) ) {
			set_transient( 'emerge_admin_error', __( 'OAuth session expired. Try connecting again.', 'emerge-mail' ), 30 );
			$this->redirect_admin();
			return;
		}

		$provider     = (string) $session['provider'];
		$redirect_uri = $this->callback_uri( $provider );
		$tokens       = $this->exchange_code( $provider, $code, (string) $session['verifier'], $redirect_uri );

		if ( is_wp_error( $tokens ) ) {
			set_transient( 'emerge_admin_error', $tokens->get_error_message(), 30 );
			$this->redirect_admin();
			return;
		}

		$store = new Connection_Store( $this->settings );
		$store->upsert_from_oauth( $tokens );
		set_transient( 'emerge_admin_success', __( 'Email account connected successfully.', 'emerge-mail' ), 30 );
		$this->redirect_admin();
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

	private function redirect_admin(): void {
		wp_safe_redirect( admin_url( 'admin.php?page=emerge-mail' ) );
		exit;
	}
}
