<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Mail_Provider_Interface;
use Emerge_Mail\OAuth_Client;
use Emerge_Mail\Settings;

defined( 'ABSPATH' ) || exit;

class Provider_Factory {

	public function __construct(
		private readonly Settings $settings,
		private readonly OAuth_Client $oauth,
	) {}

	public function make( string $provider ): ?Mail_Provider_Interface {
		return match ( $provider ) {
			'gmail'     => new Gmail_Provider( $this->settings, $this->oauth ),
			'microsoft' => new Microsoft_Provider( $this->settings, $this->oauth ),
			'sendgrid'  => new SendGrid_Provider( $this->settings ),
			'mailgun'   => new Mailgun_Provider( $this->settings ),
			'ses'       => new SES_Provider( $this->settings ),
			'brevo'     => new Brevo_Provider( $this->settings ),
			'smtp'      => new Smtp_Provider( $this->settings ),
			default     => null,
		};
	}

	/**
	 * Provider IDs that use API keys (or SMTP credentials) rather than
	 * OAuth. The orchestrator and token scheduler key off this list so
	 * they don't try to refresh credentials that can't be refreshed.
	 *
	 * @return array<int, string>
	 */
	public static function api_key_provider_ids(): array {
		return array( 'sendgrid', 'mailgun', 'ses', 'brevo', 'smtp' );
	}

	public static function is_api_key_provider( string $provider ): bool {
		return in_array( $provider, self::api_key_provider_ids(), true );
	}

	/**
	 * The full set of provider IDs the plugin ships. The connect UI and
	 * the connect-handler permission check both filter this through
	 * `emerge_mail_available_providers` so site policies can hide
	 * providers without code changes.
	 *
	 * @return array<int, string>
	 */
	public static function all_provider_ids(): array {
		return array( 'gmail', 'microsoft', 'sendgrid', 'mailgun', 'ses', 'brevo', 'smtp' );
	}

	/**
	 * Provider IDs the operator is allowed to connect on this site. The
	 * default is every provider this build supports; sites that want to
	 * gate (e.g. forbid SMTP for security policy reasons, or hide
	 * providers their team won't use) can override via the filter.
	 *
	 * @return array<int, string>
	 */
	public static function available_provider_ids(): array {
		/**
		 * Filters the providers offered in the connect UI. Return a
		 * subset of `all_provider_ids()` to hide options. Removing an
		 * already-connected provider's id does not delete its existing
		 * connections — it only prevents adding new ones.
		 *
		 * @param array<int, string> $providers Default: every shipped provider id.
		 */
		$filtered = apply_filters( 'emerge_mail_available_providers', self::all_provider_ids() );
		if ( ! is_array( $filtered ) ) {
			return self::all_provider_ids();
		}
		// Constrain to known ids — never allow a filter to inject a
		// provider the factory can't actually build.
		return array_values( array_intersect( self::all_provider_ids(), $filtered ) );
	}

	public static function is_available( string $provider ): bool {
		return in_array( $provider, self::available_provider_ids(), true );
	}

	/**
	 * Human-readable provider name for the connect UI and connections
	 * table. Stays out of the translation pipeline — these are brand
	 * names, not site copy.
	 */
	public static function display_name( string $provider ): string {
		return match ( $provider ) {
			'gmail'     => 'Gmail',
			'microsoft' => 'Microsoft',
			'sendgrid'  => 'SendGrid',
			'mailgun'   => 'Mailgun',
			'ses'       => 'Amazon SES',
			'brevo'     => 'Brevo',
			'smtp'      => 'SMTP',
			'emerge'    => 'Emerge',
			default     => ucfirst( $provider ),
		};
	}

	/**
	 * High-level authentication category for the connection — drives
	 * which lifecycle path applies (OAuth refresh vs. paste-new-key) and
	 * the badge shown next to each row in the connections table.
	 *
	 * @return 'oauth'|'api_key'|'smtp'|'unknown'
	 */
	public static function auth_type( string $provider ): string {
		return match ( $provider ) {
			'gmail', 'microsoft' => 'oauth',
			'smtp'               => 'smtp',
			default              => self::is_api_key_provider( $provider ) ? 'api_key' : 'unknown',
		};
	}

	public static function auth_type_label( string $provider ): string {
		return match ( self::auth_type( $provider ) ) {
			'oauth'   => __( 'OAuth', 'emerge-mail' ),
			'api_key' => __( 'API key', 'emerge-mail' ),
			'smtp'    => __( 'SMTP', 'emerge-mail' ),
			default   => __( 'Unknown', 'emerge-mail' ),
		};
	}

	/**
	 * Inline SVG logo for the provider — a small abstract mark in the
	 * provider's primary brand color. Designed for 18×18 rendering next
	 * to the connect buttons and inside the connections table. Returns
	 * raw markup that callers must run through `wp_kses` with
	 * `allowed_logo_tags()` before echoing.
	 */
	public static function logo_svg( string $provider ): string {
		$base = 'width="18" height="18" viewBox="0 0 18 18" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false"';
		return match ( $provider ) {
			'gmail' => '<svg ' . $base . '>'
				. '<path fill="#4285F4" d="M17.64 9.2c0-.63-.06-1.25-.16-1.84H9v3.49h4.84c-.21 1.13-.84 2.08-1.79 2.72v2.27h2.9c1.7-1.56 2.69-3.86 2.69-6.64z"/>'
				. '<path fill="#34A853" d="M9 18c2.43 0 4.47-.8 5.96-2.18l-2.9-2.27c-.81.54-1.83.86-3.06.86-2.36 0-4.36-1.59-5.07-3.72H.96v2.34A9 9 0 0 0 9 18z"/>'
				. '<path fill="#FBBC05" d="M3.93 10.7A5.4 5.4 0 0 1 3.63 9c0-.58.1-1.16.27-1.7V4.96H.96A9 9 0 0 0 0 9c0 1.45.35 2.83.96 4.04l2.97-2.34z"/>'
				. '<path fill="#EA4335" d="M9 3.58c1.32 0 2.5.46 3.44 1.35l2.58-2.58A8.99 8.99 0 0 0 9 0 9 9 0 0 0 .96 4.96l2.97 2.34A5.39 5.39 0 0 1 9 3.58z"/>'
				. '</svg>',
			'microsoft' => '<svg ' . $base . '>'
				. '<rect x="1" y="1" width="7.5" height="7.5" fill="#F25022"/>'
				. '<rect x="9.5" y="1" width="7.5" height="7.5" fill="#7FBA00"/>'
				. '<rect x="1" y="9.5" width="7.5" height="7.5" fill="#00A4EF"/>'
				. '<rect x="9.5" y="9.5" width="7.5" height="7.5" fill="#FFB900"/>'
				. '</svg>',
			'sendgrid' => '<svg ' . $base . '>'
				. '<rect width="18" height="18" rx="3" fill="#1A82E2"/>'
				. '<rect x="4" y="4" width="4" height="4" fill="#fff"/>'
				. '<rect x="10" y="4" width="4" height="4" fill="#fff"/>'
				. '<rect x="4" y="10" width="4" height="4" fill="#fff"/>'
				. '<rect x="10" y="10" width="4" height="4" fill="#9CC8F5"/>'
				. '</svg>',
			'mailgun' => '<svg ' . $base . '>'
				. '<rect width="18" height="18" rx="3" fill="#C02126"/>'
				. '<circle cx="9" cy="9" r="4" fill="none" stroke="#fff" stroke-width="1.5"/>'
				. '<circle cx="9" cy="9" r="1.4" fill="#fff"/>'
				. '</svg>',
			'ses' => '<svg ' . $base . '>'
				. '<rect width="18" height="18" rx="3" fill="#FF9900"/>'
				. '<path d="M3 5h12v8H3z" fill="none" stroke="#fff" stroke-width="1.3"/>'
				. '<path d="M3 5l6 4 6-4" stroke="#fff" stroke-width="1.3" fill="none"/>'
				. '</svg>',
			'brevo' => '<svg ' . $base . '>'
				. '<rect width="18" height="18" rx="3" fill="#0B996E"/>'
				. '<path d="M3 5h12v8H3z" fill="none" stroke="#fff" stroke-width="1.3"/>'
				. '<path d="M3 5l6 4 6-4" stroke="#fff" stroke-width="1.3" fill="none"/>'
				. '<circle cx="13.5" cy="5" r="2" fill="#0B996E" stroke="#fff" stroke-width="1"/>'
				. '</svg>',
			'emerge' => '<svg ' . $base . '>'
				. '<rect width="18" height="18" rx="3" fill="#111827"/>'
				. '<path d="M5 4.5h8M5 9h6M5 13.5h8M5 4.5v9" stroke="#fff" stroke-width="1.6" fill="none"/>'
				. '</svg>',
			'smtp' => '<svg ' . $base . '>'
				. '<rect width="18" height="18" rx="3" fill="#4b5563"/>'
				. '<rect x="3" y="5" width="12" height="8" fill="none" stroke="#fff" stroke-width="1.2"/>'
				. '<path d="M3 5l6 4 6-4" stroke="#fff" stroke-width="1.2" fill="none"/>'
				. '</svg>',
			default => '',
		};
	}

	/**
	 * `wp_kses` allowed-tags spec covering every attribute used by
	 * `logo_svg()`. Centralized so the view (and any other caller that
	 * echoes one of these logos) doesn't have to maintain its own copy.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_logo_tags(): array {
		return array(
			'svg'    => array(
				'width'           => true,
				'height'          => true,
				'viewbox'         => true,
				'xmlns'           => true,
				'fill'            => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
				'aria-hidden'     => true,
				'focusable'       => true,
			),
			'path'   => array(
				'd'            => true,
				'fill'         => true,
				'stroke'       => true,
				'stroke-width' => true,
			),
			'rect'   => array(
				'x'            => true,
				'y'            => true,
				'rx'           => true,
				'ry'           => true,
				'width'        => true,
				'height'       => true,
				'fill'         => true,
				'stroke'       => true,
				'stroke-width' => true,
			),
			'circle' => array(
				'cx'           => true,
				'cy'           => true,
				'r'            => true,
				'fill'         => true,
				'stroke'       => true,
				'stroke-width' => true,
			),
			'line'   => array(
				'x1' => true,
				'y1' => true,
				'x2' => true,
				'y2' => true,
			),
			'polygon'  => array( 'points' => true ),
			'polyline' => array( 'points' => true ),
		);
	}
}
