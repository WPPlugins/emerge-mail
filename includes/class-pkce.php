<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

class Pkce {

	/**
	 * @return array{verifier: string, challenge: string}
	 */
	public static function generate(): array {
		$verifier  = self::base64url( random_bytes( 32 ) );
		$challenge = self::base64url( hash( 'sha256', $verifier, true ) );
		return array(
			'verifier'  => $verifier,
			'challenge' => $challenge,
		);
	}

	/** Redirect-flow state: the proxy bounces back to return_url with ?code&state. */
	public static function encode_state( string $id, string $return_url ): string {
		return self::base64url( wp_json_encode( array(
			'id'         => $id,
			'return_url' => $return_url,
		) ) );
	}

	/**
	 * Popup-bridge state: the shared proxy /callback renders its completion page
	 * (mode 'postmessage') instead of redirecting, posting { code, state } back to
	 * the opener — the same path the Emerge Mail Merge Google add-on uses.
	 */
	public static function encode_state_postmessage( string $id ): string {
		return self::base64url( wp_json_encode( array(
			'id'   => $id,
			'mode' => 'postmessage',
		) ) );
	}

	/**
	 * @return array{id: string, return_url: string|null, mode: string|null}|null
	 */
	public static function decode_state( string $state ): ?array {
		$json = base64_decode( strtr( $state, '-_', '+/' ), true );
		if ( false === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['id'] ) ) {
			return null;
		}
		return array(
			'id'         => (string) $data['id'],
			'return_url' => isset( $data['return_url'] ) ? (string) $data['return_url'] : null,
			'mode'       => isset( $data['mode'] ) ? (string) $data['mode'] : null,
		);
	}

	private static function base64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}
}
