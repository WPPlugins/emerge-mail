<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

class Mailer {

	public function __construct(
		private readonly Settings $settings,
		private readonly Orchestrator $orchestrator,
	) {}

	public function register(): void {
		add_filter( 'pre_wp_mail', array( $this, 'send_via_providers' ), 10, 2 );
	}

	/**
	 * @param null|bool $return
	 * @param array<string, mixed> $atts
	 */
	public function send_via_providers( $return, array $atts ): ?bool {
		// Honor any earlier short-circuit (e.g. Suppression_Manager at priority 5).
		if ( null !== $return ) {
			return $return;
		}

		if ( $this->settings->is_ignore_from_enabled() ) {
			$atts['headers'] = $this->strip_from_header( $atts['headers'] ?? '' );
		}

		$message = Message::from_wp_mail( $atts );
		$result  = $this->orchestrator->send( $message );

		if ( is_wp_error( $result ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[emerge-mail] ' . $result->get_error_message() ); // phpcs:ignore
			}
			return $return;
		}

		return true;
	}

	/**
	 * Drop any `From:` header lines from the wp_mail() headers argument so
	 * Emerge's per-connection From default (or per-connection override) is
	 * used instead. Prevents Gmail / Microsoft Graph from rejecting the send
	 * because the caller specified an address that isn't an authorized
	 * send-as alias on the connected mailbox.
	 *
	 * @param string|array<int, string> $headers
	 * @return string|array<int, string>
	 */
	private function strip_from_header( $headers ) {
		if ( is_array( $headers ) ) {
			return array_values(
				array_filter(
					$headers,
					static fn( $line ) => 0 !== stripos( (string) $line, 'From:' )
				)
			);
		}
		$lines = preg_split( '/\r\n|\r|\n/', (string) $headers );
		if ( ! is_array( $lines ) ) {
			return $headers;
		}
		$kept = array_filter(
			$lines,
			static fn( $line ) => 0 !== stripos( (string) $line, 'From:' )
		);
		return implode( "\r\n", $kept );
	}
}
