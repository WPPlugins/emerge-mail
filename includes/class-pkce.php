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

	private static function base64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}
}
