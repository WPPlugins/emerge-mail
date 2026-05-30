<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * AES-256-GCM encryption for wp_options secrets.
 */
class Crypto {

	public function __construct(
		private readonly string $key_hex,
	) {}

	public static function generate_key(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	public function encrypt( string $plaintext ): string {
		$key = hex2bin( $this->key_hex );
		if ( false === $key || 32 !== strlen( $key ) ) {
			throw new \RuntimeException( 'Invalid encryption key' );
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$encrypted = openssl_encrypt(
			$plaintext,
			'aes-256-gcm',
			$key,
			OPENSSL_RAW_DATA,
			$iv,
			$tag
		);
		if ( false === $encrypted ) {
			throw new \RuntimeException( 'Encryption failed' );
		}
		return base64_encode( $iv . $tag . $encrypted );
	}

	public function decrypt( string $payload ): string {
		$key = hex2bin( $this->key_hex );
		$raw = base64_decode( $payload, true );
		if ( false === $key || false === $raw || strlen( $raw ) < 28 ) {
			throw new \RuntimeException( 'Invalid encrypted payload' );
		}
		$iv        = substr( $raw, 0, 12 );
		$tag       = substr( $raw, 12, 16 );
		$encrypted = substr( $raw, 28 );
		$plaintext = openssl_decrypt(
			$encrypted,
			'aes-256-gcm',
			$key,
			OPENSSL_RAW_DATA,
			$iv,
			$tag
		);
		if ( false === $plaintext ) {
			throw new \RuntimeException( 'Decryption failed' );
		}
		return $plaintext;
	}
}
