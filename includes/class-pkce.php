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

	public static function encode_state( string $id, string $return_url ): string {
		return self::base64url( wp_json_encode( array(
			'id'         => $id,
			'return_url' => $return_url,
		) ) );
	}

	/**
	 * @return array{id: string, return_url: string}|null
	 */
	public static function decode_state( string $state ): ?array {
		$json = base64_decode( strtr( $state, '-_', '+/' ), true );
		if ( false === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['id'] ) || empty( $data['return_url'] ) ) {
			return null;
		}
		return array(
			'id'         => (string) $data['id'],
			'return_url' => (string) $data['return_url'],
		);
	}

	private static function base64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}
}
