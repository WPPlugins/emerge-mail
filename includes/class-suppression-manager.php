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
	public const CAT_OTHER        = 'other';

	// Type-string constants. Live in the `suppression.*` namespace so they
	// sit alongside `send.error.*` / `send.bounce.*` types in the unified
	// event log table.
	public const TYPE_COMMENT_AWAITING_MODERATION = 'suppression.comments.awaiting_moderation';
	public const TYPE_COMMENT_PUBLISHED           = 'suppression.comments.published';
	public const TYPE_USER_PASSWORD_RESET         = 'suppression.user_account.password_reset_complete';
	public const TYPE_USER_NEW_ADMIN              = 'suppression.new_user.admin';
	public const TYPE_UPDATE_PLUGIN               = 'suppression.updates.plugin';
	public const TYPE_UPDATE_THEME                = 'suppression.updates.theme';
	public const TYPE_UPDATE_CORE                 = 'suppression.updates.core';
	public const TYPE_UPDATE_FULL_LOG             = 'suppression.updates.full_log';
	public const TYPE_OTHER_ADMIN_EMAIL           = 'suppression.other.admin_email';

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
			self::TYPE_COMMENT_AWAITING_MODERATION => array(
				'category'    => self::CAT_COMMENTS,
				'label'       => __( 'Awaiting moderation', 'emerge-mail' ),
				'description' => __( 'A new comment is awaiting moderation. Normally sent to the site admin and the post author.', 'emerge-mail' ),
			),
			self::TYPE_COMMENT_PUBLISHED           => array(
				'category'    => self::CAT_COMMENTS,
				'label'       => __( 'Published', 'emerge-mail' ),
				'description' => __( 'A comment has been published on a post. Normally sent to the post author.', 'emerge-mail' ),
			),
			self::TYPE_USER_PASSWORD_RESET         => array(
				'category'    => self::CAT_USER_ACCOUNT,
				'label'       => __( 'Password reset by a user', 'emerge-mail' ),
				'description' => __( 'A user reset their password. Sent to the site admin.', 'emerge-mail' ),
			),
			self::TYPE_USER_NEW_ADMIN              => array(
				'category'    => self::CAT_USER_ACCOUNT,
				'label'       => __( 'New user registered', 'emerge-mail' ),
				'description' => __( 'A new user account was created. Sent to the site admin.', 'emerge-mail' ),
			),
			self::TYPE_UPDATE_PLUGIN               => array(
				'category'    => self::CAT_UPDATES,
				'label'       => __( 'Plugin update', 'emerge-mail' ),
				'description' => __( 'Completion or failure of a background automatic plugin update. Sent to the site admin.', 'emerge-mail' ),
			),
			self::TYPE_UPDATE_THEME                => array(
				'category'    => self::CAT_UPDATES,
				'label'       => __( 'Theme update', 'emerge-mail' ),
				'description' => __( 'Completion or failure of a background automatic theme update. Sent to the site admin.', 'emerge-mail' ),
			),
			self::TYPE_UPDATE_CORE                 => array(
				'category'    => self::CAT_UPDATES,
				'label'       => __( 'WordPress core update', 'emerge-mail' ),
				'description' => __( 'Completion or failure of a background automatic core update. Sent to the site admin.', 'emerge-mail' ),
			),
			self::TYPE_UPDATE_FULL_LOG             => array(
				'category'    => self::CAT_UPDATES,
				'label'       => __( 'Full background-update log', 'emerge-mail' ),
				'description' => __( 'Full log of background update results. Only sent when running a development version of WordPress.', 'emerge-mail' ),
			),
			self::TYPE_OTHER_ADMIN_EMAIL           => array(
				'category'    => self::CAT_OTHER,
				'label'       => __( 'Catch-all', 'emerge-mail' ),
				'description' => __( 'Suppress any email sent solely to the Administration Email Address that isn\'t already covered by a checkbox above.', 'emerge-mail' ),
			),
		);
	}

	/**
	 * Maps the pre-1.1.0 type strings to the new `suppression.*` namespace.
	 * Used by the upgrade migration to rebuild the stored suppressions option
	 * so users don't lose their existing suppression settings.
	 *
	 * @return array<string, string>
	 */
	public static function legacy_type_map(): array {
		return array(
			'comments.awaiting_moderation'         => self::TYPE_COMMENT_AWAITING_MODERATION,
			'comments.published'                   => self::TYPE_COMMENT_PUBLISHED,
			'user_account.password_reset_complete' => self::TYPE_USER_PASSWORD_RESET,
			'new_user.admin'                       => self::TYPE_USER_NEW_ADMIN,
			'updates.plugin'                       => self::TYPE_UPDATE_PLUGIN,
			'updates.theme'                        => self::TYPE_UPDATE_THEME,
			'updates.core'                         => self::TYPE_UPDATE_CORE,
			'updates.full_log'                     => self::TYPE_UPDATE_FULL_LOG,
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
			self::CAT_OTHER        => __( 'Other admin notices', 'emerge-mail' ),
		);
	}

	public function __construct(
		private readonly Settings $settings,
		private readonly Log_Store $log_store,
	) {}

	public function register(): void {
		$enabled = array_flip( $this->settings->get_suppressions() );

		// Clean short-circuit filters (email never reaches wp_mail).
		if ( isset( $enabled[ self::TYPE_COMMENT_AWAITING_MODERATION ] ) ) {
			add_filter( 'notify_moderator', array( $this, 'suppress_notify_moderator' ), 10, 2 );
		}
		if ( isset( $enabled[ self::TYPE_COMMENT_PUBLISHED ] ) ) {
			add_filter( 'notify_post_author', array( $this, 'suppress_notify_post_author' ), 10, 2 );
		}
		if ( isset( $enabled[ self::TYPE_UPDATE_PLUGIN ] ) ) {
			add_filter( 'auto_plugin_update_send_email', array( $this, 'suppress_update_plugin' ) );
		}
		if ( isset( $enabled[ self::TYPE_UPDATE_THEME ] ) ) {
			add_filter( 'auto_theme_update_send_email', array( $this, 'suppress_update_theme' ) );
		}
		if ( isset( $enabled[ self::TYPE_UPDATE_CORE ] ) ) {
			add_filter( 'auto_core_update_send_email', array( $this, 'suppress_update_core' ) );
		}
		if ( isset( $enabled[ self::TYPE_UPDATE_FULL_LOG ] ) ) {
			add_filter( 'automatic_updates_send_debug_email', array( $this, 'suppress_update_full_log' ) );
		}

		// Tag-and-check: add an X-Emerge-Suppress header via per-notification
		// array filters, then catch it in pre_wp_mail.
		if ( isset( $enabled[ self::TYPE_USER_PASSWORD_RESET ] ) ) {
			add_filter( 'wp_password_change_notification_email', array( $this, 'tag_password_reset_complete' ), 10, 3 );
		}
		if ( isset( $enabled[ self::TYPE_USER_NEW_ADMIN ] ) ) {
			add_filter( 'wp_new_user_notification_email_admin', array( $this, 'tag_new_user_admin' ), 10, 3 );
		}

		add_filter( 'pre_wp_mail', array( $this, 'intercept_tagged' ), 5, 2 );

		// Catch-all for everything else going solely to admin_email. Runs
		// AFTER intercept_tagged so explicitly tagged emails get their
		// specific type recorded; runs BEFORE Mailer::send_via_providers
		// (priority 10) so the email is short-circuited before any
		// provider call.
		if ( isset( $enabled[ self::TYPE_OTHER_ADMIN_EMAIL ] ) ) {
			add_filter( 'pre_wp_mail', array( $this, 'intercept_admin_catchall' ), 6, 2 );
		}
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
			self::TYPE_COMMENT_AWAITING_MODERATION,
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
			self::TYPE_COMMENT_PUBLISHED,
			$author ? (string) $author->user_email : '',
			$subject,
			array( 'comment_id' => (int) $comment_id )
		);
		return false;
	}

	public function suppress_update_plugin( $send ): bool {
		$this->log_store->record(
			self::TYPE_UPDATE_PLUGIN,
			(string) get_option( 'admin_email' ),
			__( 'Plugin auto-update notification', 'emerge-mail' )
		);
		return false;
	}

	public function suppress_update_theme( $send ): bool {
		$this->log_store->record(
			self::TYPE_UPDATE_THEME,
			(string) get_option( 'admin_email' ),
			__( 'Theme auto-update notification', 'emerge-mail' )
		);
		return false;
	}

	public function suppress_update_core( $send ): bool {
		$this->log_store->record(
			self::TYPE_UPDATE_CORE,
			(string) get_option( 'admin_email' ),
			__( 'WordPress core auto-update notification', 'emerge-mail' )
		);
		return false;
	}

	public function suppress_update_full_log( $send ): bool {
		$this->log_store->record(
			self::TYPE_UPDATE_FULL_LOG,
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
		return $this->add_tag( $email, self::TYPE_USER_PASSWORD_RESET );
	}

	/**
	 * @param array<string, mixed> $email
	 */
	public function tag_new_user_admin( array $email, $user, $blogname ): array {
		return $this->add_tag( $email, self::TYPE_USER_NEW_ADMIN );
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

	// --- pre_wp_mail interceptors ---

	/**
	 * Catch-all for any email going solely to the WordPress Administration
	 * Email Address that wasn't picked up by a more specific suppression
	 * rule. Records to the activity log and short-circuits wp_mail.
	 *
	 * Suppresses ONLY when the admin address is the single recipient
	 * across to / cc / bcc — emails that include the admin among multiple
	 * recipients are usually transactional (order confirmations, etc.)
	 * and the other recipients still need them.
	 *
	 * @param null|bool $return
	 * @param array<string, mixed> $atts
	 * @return null|bool
	 */
	public function intercept_admin_catchall( $return, array $atts ) {
		if ( null !== $return ) {
			return $return;
		}

		$admin_email = strtolower( trim( (string) get_option( 'admin_email' ) ) );
		if ( '' === $admin_email ) {
			return $return;
		}

		$recipients = $this->all_recipients( $atts );
		if ( count( $recipients ) !== 1 || $recipients[0] !== $admin_email ) {
			return $return;
		}

		/**
		 * Filters whether to suppress this "other admin notice". Returning
		 * false lets the email through even when the catch-all is enabled
		 * — useful for carving out specific messages you DO want.
		 *
		 *   add_filter( 'emerge_mail_suppress_other_admin', function ( $suppress, $atts ) {
		 *       if ( str_starts_with( (string) ( $atts['subject'] ?? '' ), '[WooCommerce] New order' ) ) {
		 *           return false; // keep getting order notifications
		 *       }
		 *       return $suppress;
		 *   }, 10, 2 );
		 *
		 * @param bool                 $suppress Default true (the user opted in).
		 * @param array<string, mixed> $atts     Original wp_mail() args.
		 */
		$suppress = (bool) apply_filters( 'emerge_mail_suppress_other_admin', true, $atts );
		if ( ! $suppress ) {
			return $return;
		}

		$this->log_store->record(
			self::TYPE_OTHER_ADMIN_EMAIL,
			$admin_email,
			(string) ( $atts['subject'] ?? '' )
		);

		return true;
	}

	/**
	 * Collect every email address appearing in to / cc / bcc, normalized
	 * to lowercase and stripped of any "Display Name <…>" wrapping. Used
	 * by intercept_admin_catchall to decide if admin_email is the sole
	 * intended recipient.
	 *
	 * @param array<string, mixed> $atts
	 * @return array<int, string>
	 */
	private function all_recipients( array $atts ): array {
		$emails = $this->parse_addresses( $atts['to'] ?? '' );

		$headers = $atts['headers'] ?? '';
		$lines   = is_array( $headers ) ? $headers : preg_split( '/\r\n|\r|\n/', (string) $headers );
		if ( is_array( $lines ) ) {
			foreach ( $lines as $line ) {
				if ( preg_match( '/^(cc|bcc):\s*(.+)$/i', (string) $line, $m ) ) {
					$emails = array_merge( $emails, $this->parse_addresses( $m[2] ) );
				}
			}
		}

		return array_values( array_unique( array_filter( $emails ) ) );
	}

	/**
	 * @param mixed $field Either an array of addresses or a comma-separated string.
	 * @return array<int, string>
	 */
	private function parse_addresses( $field ): array {
		$parts = is_array( $field )
			? $field
			: preg_split( '/[,;]+/', (string) $field );
		if ( ! is_array( $parts ) ) {
			return array();
		}

		$emails = array();
		foreach ( $parts as $part ) {
			$part = trim( (string) $part );
			if ( '' === $part ) {
				continue;
			}
			// Strip "Display Name <email@example.com>" wrapping.
			if ( preg_match( '/<([^>]+)>/', $part, $m ) ) {
				$emails[] = strtolower( trim( $m[1] ) );
			} else {
				$emails[] = strtolower( $part );
			}
		}
		return $emails;
	}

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
