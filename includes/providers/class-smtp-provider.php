<?php

namespace Emerge_Mail\Providers;

use Emerge_Mail\Abstract_Api_Key_Provider;
use Emerge_Mail\Message;

defined( 'ABSPATH' ) || exit;

/**
 * Generic SMTP — works with any SMTP server (host SMTP, Amazon SES SMTP,
 * Postmark SMTP, fastmail, mailcow, etc.).
 *
 * Auth: SMTP username + password supplied at connect time.
 * Transport: WordPress's bundled PHPMailer (the same class WP uses for
 * the default `wp_mail()` path). We instantiate it directly here —
 * isolated from any `phpmailer_init` filters other plugins have
 * registered — so SMTP credentials are scoped to this connection and
 * don't leak into WP's default mail.
 *
 * Validation: open the SMTP connection, authenticate, then close —
 * no message sent. PHPMailer exposes `smtpConnect()` for this.
 */
class Smtp_Provider extends Abstract_Api_Key_Provider {

	public function get_provider_id(): string {
		return 'smtp';
	}

	public function send( array $connection, Message $message ) {
		$mailer = $this->build_phpmailer( $connection );
		if ( is_wp_error( $mailer ) ) {
			return $mailer;
		}

		try {
			$this->apply_message( $mailer, $connection, $message );
			$mailer->send();
		} catch ( \Throwable $e ) {
			return $this->translate_throwable( $e );
		}

		$message_id = (string) $mailer->getLastMessageID();
		return array(
			'provider_message_id' => '' !== $message_id ? trim( $message_id, '<>' ) : 'smtp-' . wp_generate_password( 12, false ),
		);
	}

	public function validate( array $connection ) {
		$mailer = $this->build_phpmailer( $connection );
		if ( is_wp_error( $mailer ) ) {
			return $mailer;
		}

		// `smtpConnect` opens the socket, runs EHLO + STARTTLS (if enabled),
		// and authenticates. Throws on any failure — bad host, wrong port,
		// TLS handshake error, auth rejected. Close the connection cleanly
		// either way.
		try {
			if ( ! $mailer->smtpConnect() ) {
				return new \WP_Error( 'emerge_validate_failed', __( 'SMTP server did not accept the connection.', 'emerge-mail' ) );
			}
		} catch ( \Throwable $e ) {
			$translated = $this->translate_throwable( $e );
			$translated_code = $translated->get_error_code();
			$validate_code   = 'emerge_auth_expired' === $translated_code ? 'emerge_auth_expired' : 'emerge_validate_failed';
			return new \WP_Error( $validate_code, $translated->get_error_message() );
		} finally {
			$mailer->smtpClose();
		}
		return true;
	}

	/**
	 * @param array<string, mixed> $connection
	 * @return \PHPMailer\PHPMailer\PHPMailer|\WP_Error
	 */
	private function build_phpmailer( array $connection ) {
		$creds = $this->credentials( $connection );
		[ $host, $port, $encryption, $username, $password ] = array(
			(string) ( $creds['host'] ?? '' ),
			(int) ( $creds['port'] ?? 0 ),
			(string) ( $creds['encryption'] ?? 'tls' ),
			(string) ( $creds['username'] ?? '' ),
			(string) ( $creds['password'] ?? '' ),
		);
		if ( '' === $host || $port <= 0 ) {
			return new \WP_Error( 'emerge_smtp', __( 'SMTP host or port missing on this connection.', 'emerge-mail' ) );
		}

		// PHPMailer is bundled with WordPress core but isn't autoloaded until
		// something calls wp_mail() (or includes the file directly). Pull
		// the two classes we need so this provider works even on a fresh
		// pageload where wp_mail() hasn't fired yet.
		if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		}

		$mailer            = new \PHPMailer\PHPMailer\PHPMailer( true );
		$mailer->isSMTP();
		$mailer->Host       = $host;
		$mailer->Port       = $port;
		$mailer->SMTPAuth   = '' !== $username;
		$mailer->Username   = $username;
		$mailer->Password   = $password;
		$mailer->Timeout    = (int) apply_filters( 'emerge_mail_smtp_timeout', 30 );

		$enc = strtolower( $encryption );
		if ( 'ssl' === $enc ) {
			$mailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
		} elseif ( 'tls' === $enc || 'starttls' === $enc ) {
			$mailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
		} else {
			$mailer->SMTPSecure = '';
			$mailer->SMTPAutoTLS = false;
		}

		return $mailer;
	}

	/**
	 * @param array<string, mixed> $connection
	 */
	private function apply_message( \PHPMailer\PHPMailer\PHPMailer $mailer, array $connection, Message $message ): void {
		$from = $message->from ?? array( 'email' => (string) ( $connection['email'] ?? '' ) );
		$mailer->setFrom( (string) ( $from['email'] ?? '' ), (string) ( $from['name'] ?? '' ), false );

		foreach ( $message->to as $addr ) {
			$mailer->addAddress( (string) ( $addr['email'] ?? '' ), (string) ( $addr['name'] ?? '' ) );
		}
		foreach ( $message->cc as $addr ) {
			$mailer->addCC( (string) ( $addr['email'] ?? '' ), (string) ( $addr['name'] ?? '' ) );
		}
		foreach ( $message->bcc as $addr ) {
			$mailer->addBCC( (string) ( $addr['email'] ?? '' ), (string) ( $addr['name'] ?? '' ) );
		}
		if ( null !== $message->reply_to ) {
			$mailer->addReplyTo( (string) ( $message->reply_to['email'] ?? '' ), (string) ( $message->reply_to['name'] ?? '' ) );
		}

		$mailer->Subject  = $message->subject;
		$mailer->CharSet  = $message->charset;
		if ( '' !== $message->html ) {
			$mailer->isHTML( true );
			$mailer->Body = $message->html;
			if ( '' !== $message->text ) {
				$mailer->AltBody = $message->text;
			}
		} else {
			$mailer->isHTML( false );
			$mailer->Body = $message->text;
		}

		foreach ( $message->headers as $name => $value ) {
			$mailer->addCustomHeader( (string) $name, (string) $value );
		}
		foreach ( $message->attachments as $att ) {
			$mailer->addAttachment( $att['path'], $att['filename'], 'base64', $att['mime'] );
		}
	}

	private function translate_throwable( \Throwable $e ): \WP_Error {
		$message = $e->getMessage();

		// PHPMailer auth failures arrive as strings; pattern-match the
		// common shapes and surface them as emerge_auth_expired so the
		// orchestrator marks the connection expired (no refresh path).
		$auth_patterns = array(
			'/SMTP Error: Could not authenticate/i',
			'/535\s/i',
			'/authentication failed/i',
			'/invalid login/i',
		);
		foreach ( $auth_patterns as $pat ) {
			if ( preg_match( $pat, $message ) ) {
				return new \WP_Error( 'emerge_auth_expired', $message );
			}
		}

		return new \WP_Error( 'emerge_smtp', $message );
	}
}
