<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

class Mailer {

	public function __construct(
		private readonly Settings $settings,
		private readonly Orchestrator $orchestrator,
		private readonly Recipient_Suppressor $suppressor,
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

		// Opt-in delivery suppression: if a To recipient has a recorded hard
		// bounce or complaint, block the send outright — no provider attempt and
		// no fallback to default delivery, since no transport will fix a dead
		// address — and surface a specific error the caller can act on.
		$suppressed = $this->suppressor->first_suppressed( $message->to );
		if ( '' !== $suppressed ) {
			$error = new \WP_Error(
				Recipient_Suppressor::ERROR_CODE,
				$this->suppressor->message( $suppressed ),
				array(
					'to'    => $atts['to'] ?? '',
					'email' => $suppressed,
				)
			);
			/**
			 * Mirror WordPress's own wp_mail failure signal so logging and
			 * integrations can read why the send was blocked. (wp_mail() doesn't
			 * fire this itself when pre_wp_mail short-circuits.)
			 */
			do_action( 'wp_mail_failed', $error );
			return false;
		}

		$result  = $this->orchestrator->send( $message );

		if ( is_wp_error( $result ) ) {
			// "No mailbox configured" — graceful fallback for installs
			// that haven't authorized a connection yet. Skip the error_log
			// too so the pre-OAuth setup phase doesn't spam the debug log.
			if ( 'emerge_no_connections' === $result->get_error_code() ) {
				return $return;
			}

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[emerge-mail] ' . $result->get_error_message() ); // phpcs:ignore
			}

			// Decide whether falling back to WordPress's default mail
			// delivery could rescue this send. The classification splits
			// failures into two camps:
			//
			//   - Transport errors (`send.error.*`): provider quota
			//     exceeded, auth expired, provider 5xx, network blip.
			//     These aren't about the recipient — a different transport
			//     (host SMTP, another wp_mail filter further down the
			//     chain) may succeed. Fall back.
			//
			//   - Recipient-side bounces (`send.bounce.*`): invalid
			//     address, mailbox full, user unknown. No transport will
			//     fix them. Return false so callers (Emerge Campaigns,
			//     contact-form plugins, etc.) can record the failure.
			[ $type ] = ( new Bounce_Classifier() )->classify( $result );
			$is_bounce = str_starts_with( $type, 'send.bounce.' );

			/**
			 * Filters whether to fall back to WordPress's default mail
			 * delivery after a confirmed Emerge Mail failure.
			 *
			 * Classifier-driven default:
			 *  - `true`  for transport errors  (`send.error.*`)
			 *  - `false` for recipient bounces (`send.bounce.*`)
			 *
			 * Set to `true` unconditionally to restore the pre-1.1.0
			 * always-fall-back behavior. Set to `false` unconditionally
			 * to disable the fallback chain entirely.
			 *
			 * @param bool                 $fallback Default based on classification.
			 * @param \WP_Error            $result   The send failure from the orchestrator.
			 * @param string               $type     Classified event type
			 *                                       (`send.error.*` or `send.bounce.*`).
			 * @param array<string, mixed> $atts     Original `wp_mail()` arguments.
			 */
			$fallback = (bool) apply_filters( 'emerge_mail_fallback_on_failure', ! $is_bounce, $result, $type, $atts );

			if ( $fallback ) {
				return $return;
			}

			/**
			 * Fires immediately before Emerge Mail short-circuits wp_mail()
			 * with `false` for a confirmed send failure that we've decided
			 * not to fall back from. Lets downstream callers (Emerge
			 * Campaigns' dead-end auto-pause, transactional dispatchers,
			 * logging integrations) read the classification *that produced
			 * the false return* without having to re-derive it.
			 *
			 * One-shot: only fires when this filter is the one that returns
			 * false. If a later `pre_wp_mail` filter or PHPMailer itself
			 * causes wp_mail() to return false, this action does not fire.
			 *
			 * Recommended pattern: install a per-send listener around the
			 * wp_mail() call, capture the classification into a local
			 * variable, remove the listener. Don't keep a permanent
			 * subscriber that relies on global state.
			 *
			 * @param array<string, mixed> $atts      Original wp_mail() arguments
			 *                                       (`to`, `subject`, `message`,
			 *                                       `headers`, `attachments`).
			 * @param string               $type      Classified event type from
			 *                                       Send_Event_Types — either
			 *                                       `send.bounce.*` (recipient-side,
			 *                                       no transport will fix) or
			 *                                       `send.error.*` (transport-side,
			 *                                       could succeed elsewhere but
			 *                                       fallback was disabled by filter).
			 * @param bool                 $is_bounce True for `send.bounce.*` types.
			 *                                       Convenience flag — derived from
			 *                                       `$type` but exposed so callers
			 *                                       don't have to re-parse.
			 * @param \WP_Error            $result    Original error from the
			 *                                       orchestrator.
			 */
			do_action( 'emerge_mail_pre_wp_mail_failure', $atts, $type, $is_bounce, $result );

			return false;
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
