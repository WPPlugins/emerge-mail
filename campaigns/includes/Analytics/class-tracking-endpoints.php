<?php

namespace Emerge\Campaigns\Analytics;

use Emerge\Campaigns\Campaigns\Send_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Tracking links in emails sent before campaigns moved to Emerge (Emerge
 * tracks opens and clicks itself now). They keep working for recipients but
 * no longer record anything:
 *
 *   ?emerge_open=<token>   — returns a 1×1 transparent GIF.
 *   ?emerge_click=<token>&url=<encoded> — 302-redirects to the original URL.
 *
 * A click only redirects off-site for a token that matches a send here
 * (`ec_sends.token`), so the endpoint can't be used as an open redirect;
 * anything else lands on the home page.
 */
class Tracking_Endpoints {

	private const TRANSPARENT_GIF = "GIF89a\x01\x00\x01\x00\x80\x00\x00\xff\xff\xff\x00\x00\x00\x21\xf9\x04\x01\x00\x00\x00\x00\x2c\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00\x3b";

	public function __construct(
		private ?Send_Repository $sends = null,
	) {
		$this->sends ??= new Send_Repository();
	}

	public function register(): void {
		add_action( 'init', array( $this, 'route' ) );
	}

	public function route(): void {
		if ( isset( $_GET['emerge_open'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->respond_pixel();
		}
		if ( isset( $_GET['emerge_click'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw_url = isset( $_GET['url'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$url     = '' !== $raw_url ? esc_url_raw( rawurldecode( $raw_url ) ) : '';
			$this->handle_click( sanitize_text_field( wp_unslash( (string) $_GET['emerge_click'] ) ), $url ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}

	private function handle_click( string $token, string $target_url ): void {
		// wp_safe_redirect allows same-host only — marketing links go
		// anywhere, so permit any http(s) URL from a real send, nothing else.
		if ( '' === $target_url || ! preg_match( '#^https?://#i', $target_url ) || '' === $token || ! $this->sends->find_by_token( $token ) ) {
			$target_url = home_url( '/' );
		}

		nocache_headers();
		wp_redirect( $target_url, 302 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Cross-domain redirects are the point of click tracking; URL and token validated above.
		exit;
	}

	private function respond_pixel(): void {
		nocache_headers();
		header( 'Content-Type: image/gif' );
		header( 'Content-Length: ' . strlen( self::TRANSPARENT_GIF ) );
		header( 'X-Robots-Tag: noindex' );
		echo self::TRANSPARENT_GIF; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary GIF payload.
		exit;
	}
}
