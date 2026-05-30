<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Suppresses selected WordPress core "notification to self" emails (to the
 * site admin or to a post editor) and logs each suppression to the custom
 * table instead. End-user notifications such as password resets, email
 * changes, or new-user welcome mails are intentionally not offered — users
 * need those.
 *
 * Strategy is hybrid, and locale-independent:
 *  - For notifications WP exposes a true short-circuit filter
 *    (`notify_moderator`, `notify_post_author`, `auto_*_update_send_email`,
 *    `automatic_updates_send_debug_email`), we return false from the filter.
 *    The email never reaches wp_mail.
 *  - For everything else, we use a "tag-and-check" pattern: hook the
 *    per-notification array filter that runs just before wp_mail, append an
 *    `X-Emerge-Suppress: <key>` header, then catch the tag in `pre_wp_mail`
 *    to log and short-circuit.
 */
class Suppression_Manager {

	public const HEADER_TAG       = 'X-Emerge-Suppress';

	public const CAT_COMMENTS     = 'comments';
	public const CAT_USER_ACCOUNT = 'user_account';
	public const CAT_UPDATES      = 'updates';

	/**
	 * @return array<string, array{category: string, label: string, description: string}>
	 */
	public static function definitions(): array {
		/**
		 * Filters the catalog of suppressible notifications. Third-party plugins
		 * can register their own entries here (and add the corresponding filter
		 * to short-circuit or tag-and-check the email).
		 *
		 * @param array<string, array{category: string, label: string, description: string}> $definitions
		 */
		return (array) apply_filters( 'emerge_mail_suppression_definitions', self::core_definitions() );
	}

	/**
	 * @return array<string, array{category: string, label: string, description: string}>
	 */
	private static function core_definitions(): array {
		return array(
			'comments.awaiting_moderation' => array(
				'category'    => self::CAT_COMMENTS,
				'label'       => __( 'Awaiting moderation', 'emerge-mail' ),
				'description' => __( 'A new comment is awaiting moderation. Normally sent to the site admin and the post author.', 'emerge-mail' ),
			),
			'comments.published' => array(
				'category'    => self::CAT_COMMENTS,
				'label'       => __( 'Published', 'emerge-mail' ),
				'description' => __( 'A comment has been published on a post. Normally sent to the post author.', 'emerge-mail' ),
			),
			'user_account.password_reset_complete' => array(
				'category'    => self::CAT_USER_ACCOUNT,
				'label'       => __( 'Password reset by a user', 'emerge-mail' ),
				'description' => __( 'A user reset their password. Sent to the site admin.', 'emerge-mail' ),
			),
			'new_user.admin' => array(
				'category'    => self::CAT_USER_ACCOUNT,
				'label'       => __( 'New user registered', 'emerge-mail' ),
				'description' => __( 'A new user account was created. Sent to the site admin.', 'emerge-mail' ),
			),
			'updates.plugin' => array(
				'category'    => self::CAT_UPDATES,
				'label'       => __( 'Plugin update', 'emerge-mail' ),
				'description' => __( 'Completion or failure of a background automatic plugin update. Sent to the site admin.', 'emerge-mail' ),
			),
			'updates.theme' => array(
				'category'    => self::CAT_UPDATES,
				'label'       => __( 'Theme update', 'emerge-mail' ),
				'description' => __( 'Completion or failure of a background automatic theme update. Sent to the site admin.', 'emerge-mail' ),
			),
			'updates.core' => array(
				'category'    => self::CAT_UPDATES,
				'label'       => __( 'WordPress core update', 'emerge-mail' ),
				'description' => __( 'Completion or failure of a background automatic core update. Sent to the site admin.', 'emerge-mail' ),
			),
			'updates.full_log' => array(
				'category'    => self::CAT_UPDATES,
				'label'       => __( 'Full background-update log', 'emerge-mail' ),
				'description' => __( 'Full log of background update results. Only sent when running a development version of WordPress.', 'emerge-mail' ),
			),
		);
	}

	/**
	 * @return array<string, string>
	 */
	public static function categories(): array {
		return array(
			self::CAT_COMMENTS     => __( 'Comments', 'emerge-mail' ),
			self::CAT_USER_ACCOUNT => __( 'User accounts', 'emerge-mail' ),
			self::CAT_UPDATES      => __( 'Automatic updates', 'emerge-mail' ),
		);
	}

	public function __construct(
		private readonly Settings $settings,
		private readonly Log_Store $log_store,
	) {}

	public function register(): void {
		$enabled = array_flip( $this->settings->get_suppressions() );

		// Clean short-circuit filters (email never reaches wp_mail).
		if ( isset( $enabled['comments.awaiting_moderation'] ) ) {
			add_filter( 'notify_moderator', array( $this, 'suppress_notify_moderator' ), 10, 2 );
		}
		if ( isset( $enabled['comments.published'] ) ) {
			add_filter( 'notify_post_author', array( $this, 'suppress_notify_post_author' ), 10, 2 );
		}
		if ( isset( $enabled['updates.plugin'] ) ) {
			add_filter( 'auto_plugin_update_send_email', array( $this, 'suppress_update_plugin' ) );
		}
		if ( isset( $enabled['updates.theme'] ) ) {
			add_filter( 'auto_theme_update_send_email', array( $this, 'suppress_update_theme' ) );
		}
		if ( isset( $enabled['updates.core'] ) ) {
			add_filter( 'auto_core_update_send_email', array( $this, 'suppress_update_core' ) );
		}
		if ( isset( $enabled['updates.full_log'] ) ) {
			add_filter( 'automatic_updates_send_debug_email', array( $this, 'suppress_update_full_log' ) );
		}

		// Tag-and-check: add an X-Emerge-Suppress header via per-notification
		// array filters, then catch it in pre_wp_mail.
		if ( isset( $enabled['user_account.password_reset_complete'] ) ) {
			add_filter( 'wp_password_change_notification_email', array( $this, 'tag_password_reset_complete' ), 10, 3 );
		}
		if ( isset( $enabled['new_user.admin'] ) ) {
			add_filter( 'wp_new_user_notification_email_admin', array( $this, 'tag_new_user_admin' ), 10, 3 );
		}

		add_filter( 'pre_wp_mail', array( $this, 'intercept_tagged' ), 5, 2 );
	}

	// --- Short-circuit handlers (no wp_mail call) ---

	/**
	 * @param bool $maybe_notify
	 * @param int  $comment_id
	 */
	public function suppress_notify_moderator( $maybe_notify, $comment_id ): bool {
		$comment = get_comment( $comment_id );
		$post    = $comment ? get_post( $comment->comment_post_ID ) : null;
		$subject = sprintf(
			/* translators: %s: post title */
			__( 'Please moderate: "%s"', 'emerge-mail' ),
			$post ? (string) $post->post_title : ''
		);
		$this->log_store->record(
			'comments.awaiting_moderation',
			(string) get_option( 'admin_email' ),
			$subject,
			array(
				'comment_id' => (int) $comment_id,
				'author'     => $comment ? (string) $comment->comment_author : '',
			)
		);
		return false;
	}

	/**
	 * @param bool $maybe_notify
	 * @param int  $comment_id
	 */
	public function suppress_notify_post_author( $maybe_notify, $comment_id ): bool {
		$comment = get_comment( $comment_id );
		$post    = $comment ? get_post( $comment->comment_post_ID ) : null;
		$author  = $post ? get_userdata( (int) $post->post_author ) : null;
		$subject = sprintf(
			/* translators: %s: post title */
			__( 'New comment on: "%s"', 'emerge-mail' ),
			$post ? (string) $post->post_title : ''
		);
		$this->log_store->record(
			'comments.published',
			$author ? (string) $author->user_email : '',
			$subject,
			array( 'comment_id' => (int) $comment_id )
		);
		return false;
	}

	public function suppress_update_plugin( $send ): bool {
		$this->log_store->record(
			'updates.plugin',
			(string) get_option( 'admin_email' ),
			__( 'Plugin auto-update notification', 'emerge-mail' )
		);
		return false;
	}

	public function suppress_update_theme( $send ): bool {
		$this->log_store->record(
			'updates.theme',
			(string) get_option( 'admin_email' ),
			__( 'Theme auto-update notification', 'emerge-mail' )
		);
		return false;
	}

	public function suppress_update_core( $send ): bool {
		$this->log_store->record(
			'updates.core',
			(string) get_option( 'admin_email' ),
			__( 'WordPress core auto-update notification', 'emerge-mail' )
		);
		return false;
	}

	public function suppress_update_full_log( $send ): bool {
		$this->log_store->record(
			'updates.full_log',
			(string) get_option( 'admin_email' ),
			__( 'Background-update full log', 'emerge-mail' )
		);
		return false;
	}

	// --- Tag-injection handlers (filter the email array, add sentinel header) ---

	/**
	 * @param array<string, mixed> $email
	 */
	public function tag_password_reset_complete( array $email, $user, $blogname ): array {
		return $this->add_tag( $email, 'user_account.password_reset_complete' );
	}

	/**
	 * @param array<string, mixed> $email
	 */
	public function tag_new_user_admin( array $email, $user, $blogname ): array {
		return $this->add_tag( $email, 'new_user.admin' );
	}

	/**
	 * @param array<string, mixed> $email
	 * @return array<string, mixed>
	 */
	private function add_tag( array $email, string $key ): array {
		$headers = $email['headers'] ?? '';
		if ( is_string( $headers ) ) {
			$headers = '' === $headers ? array() : preg_split( '/\r\n|\r|\n/', $headers );
		}
		if ( ! is_array( $headers ) ) {
			$headers = array();
		}
		$headers[]        = self::HEADER_TAG . ': ' . $key;
		$email['headers'] = $headers;
		return $email;
	}

	// --- pre_wp_mail interceptor for tagged emails ---

	/**
	 * @param null|bool $return
	 * @param array<string, mixed> $atts
	 * @return null|bool
	 */
	public function intercept_tagged( $return, array $atts ) {
		if ( null !== $return ) {
			return $return;
		}

		$headers = $atts['headers'] ?? '';
		$lines   = is_array( $headers ) ? $headers : preg_split( '/\r\n|\r|\n/', (string) $headers );
		if ( ! is_array( $lines ) ) {
			return $return;
		}

		$header_prefix = self::HEADER_TAG . ':';
		foreach ( $lines as $line ) {
			if ( 0 !== stripos( (string) $line, $header_prefix ) ) {
				continue;
			}
			$type = strtolower( trim( substr( (string) $line, strlen( $header_prefix ) ) ) );
			if ( '' === $type || ! isset( self::definitions()[ $type ] ) ) {
				continue;
			}
			$to = $atts['to'] ?? '';
			$to = is_array( $to ) ? implode( ', ', array_map( 'strval', $to ) ) : (string) $to;
			$this->log_store->record( $type, $to, (string) ( $atts['subject'] ?? '' ) );
			return true;
		}

		return $return;
	}
}
