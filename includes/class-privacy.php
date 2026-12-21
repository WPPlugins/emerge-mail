<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress's personal-data tools (Tools › Export Personal Data / Erase
 * Personal Data) for everything Emerge Mail holds about an email address:
 *
 *  - here, on this site: the newsletter contact (names, details, segments),
 *    the campaign emails sent to it with their opens and clicks, bounces,
 *    recurring-series opt-outs, and the email log;
 *  - on Emerge, when the site is connected: handed off to Emerge's own
 *    data-request API (POST /api/v1/privacy/export and /erase), which covers
 *    the contact there, consent records, sends, transactional email, bounces
 *    and tracking.
 *
 * Both sides follow one rule on erasure: an address that unsubscribed,
 * bounced or complained is kept bare (the address and that status, nothing
 * else), because keeping it is what stops it being emailed again — WordPress
 * reports it as retained. Everything else goes.
 *
 * Erased addresses are also remembered as a one-way hash, so the background
 * contact collectors (users, orders, comments, form plugins) don't add the
 * person straight back the next day. Signing up again — the subscribe form,
 * an admin adding them — clears it (Contact_Repository::upsert_by_email()).
 */
final class Privacy {

	/** Hashes of erased addresses: sha256 of the lowercased address. */
	public const OPTION_ERASED = 'emerge_mail_erased_addresses';

	/** Email-log rows exported per page. */
	private const LOG_PAGE = 200;

	/** Rows per list in the newsletter export (one page). */
	private const LIST_CAP = 1000;

	/** Local statuses kept as a bare suppression on erasure. */
	private const SUPPRESSED = array( 'unsubscribed', 'bounced', 'complained' );

	public function __construct( private Platform $platform ) {}

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_erasers' ) );
		add_action( 'admin_init', array( $this, 'add_policy_content' ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $exporters
	 * @return array<string, array<string, mixed>>
	 */
	public function register_exporters( $exporters ): array {
		$exporters                         = is_array( $exporters ) ? $exporters : array();
		$exporters['emerge-mail-contacts'] = array(
			'exporter_friendly_name' => __( 'Emerge Mail newsletters', 'emerge-mail' ),
			'callback'               => array( $this, 'export_contacts' ),
		);
		$exporters['emerge-mail-log']      = array(
			'exporter_friendly_name' => __( 'Emerge Mail email log', 'emerge-mail' ),
			'callback'               => array( $this, 'export_log' ),
		);
		$exporters['emerge-mail-platform'] = array(
			'exporter_friendly_name' => __( 'Emerge', 'emerge-mail' ),
			'callback'               => array( $this, 'export_platform' ),
		);
		return $exporters;
	}

	/**
	 * @param array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public function register_erasers( $erasers ): array {
		$erasers                = is_array( $erasers ) ? $erasers : array();
		$erasers['emerge-mail'] = array(
			'eraser_friendly_name' => __( 'Emerge Mail', 'emerge-mail' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/** Suggested text for Settings › Privacy's policy guide. */
	public function add_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p class="privacy-policy-tutorial">' . esc_html__( 'Emerge Mail sends this site’s email through Emerge (emerge-email.com). Adjust the text below to what you have turned on.', 'emerge-mail' ) . '</p>';
		$text .= '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'emerge-mail' ) . ' </strong>';
		$text .= esc_html__( 'Email from this site — account notifications, receipts and, if you subscribe, newsletters — is sent through Emerge, which processes your email address and the message on our behalf. We keep a log of the email we send you and whether it was delivered. For newsletters we also keep your name and email address, how and when you subscribed (for an online sign-up, including the IP address and browser used), which lists you are in, and when you opened or clicked our emails, with an approximate location and device. Every newsletter has an unsubscribe link. If you unsubscribe, or our email to you bounces, we keep your address only to make sure you are not emailed again. You can ask us for a copy of this data or to erase it.', 'emerge-mail' );
		$text .= '</p>';
		wp_add_privacy_policy_content( __( 'Emerge Mail', 'emerge-mail' ), wp_kses_post( $text ) );
	}

	// ---- Export --------------------------------------------------------------

	/**
	 * The newsletter contact on this site and everything sent to it.
	 *
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export_contacts( $email, $page = 1 ): array {
		$email = self::normalize( (string) $email );
		$items = array();
		$row   = '' !== $email ? $this->local_contact( $email ) : null;
		if ( $row ) {
			global $wpdb;
			$id      = (int) $row['id'];
			$prefix  = $wpdb->prefix . 'emerge_mail_';
			$details = array(
				__( 'Email', 'emerge-mail' )          => $row['email'],
				__( 'First name', 'emerge-mail' )     => $row['first_name'],
				__( 'Last name', 'emerge-mail' )      => $row['last_name'],
				__( 'Status', 'emerge-mail' )         => $row['status'],
				__( 'Source', 'emerge-mail' )         => $row['source'],
				__( 'Consent basis', 'emerge-mail' )  => $row['consent_basis'],
				__( 'Consent recorded', 'emerge-mail' ) => $row['consent_recorded_at'],
				__( 'Subscribed', 'emerge-mail' )     => $row['subscribed_at'],
				__( 'Unsubscribed', 'emerge-mail' )   => $row['unsubscribed_at'],
				__( 'Other details', 'emerge-mail' )  => $row['meta'],
				__( 'Added', 'emerge-mail' )          => $row['created_at'],
			);
			if ( self::table_exists( $prefix . 'segment_contacts' ) && self::table_exists( $prefix . 'segments' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables from $wpdb->prefix; value bound via prepare.
				$segments = $wpdb->get_col( $wpdb->prepare( "SELECT s.name FROM {$prefix}segment_contacts m JOIN {$prefix}segments s ON s.id = m.segment_id WHERE m.contact_id = %d", $id ) );
				$details[ __( 'Segments', 'emerge-mail' ) ] = implode( ', ', array_map( 'strval', $segments ) );
			}
			$items[] = self::item( 'emerge-mail-contact', __( 'Newsletter contact', 'emerge-mail' ), __( 'Your newsletter subscription on this site.', 'emerge-mail' ), 'emerge-mail-contact-' . $id, $details );

			if ( self::table_exists( $prefix . 'sends' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables from $wpdb->prefix; values bound via prepare.
				$sends = $wpdb->get_results( $wpdb->prepare( "SELECT s.id, s.status, s.sent_at, s.error, c.name FROM {$prefix}sends s LEFT JOIN {$prefix}campaigns c ON c.id = s.campaign_id WHERE s.contact_id = %d ORDER BY s.id LIMIT %d", $id, self::LIST_CAP ), ARRAY_A );
				foreach ( (array) $sends as $send ) {
					$items[] = self::item(
						'emerge-mail-sends',
						__( 'Newsletter emails', 'emerge-mail' ),
						__( 'Campaign emails sent to you from this site.', 'emerge-mail' ),
						'emerge-mail-send-' . (int) $send['id'],
						array(
							__( 'Campaign', 'emerge-mail' ) => $send['name'],
							__( 'Status', 'emerge-mail' )   => $send['status'],
							__( 'Sent', 'emerge-mail' )     => $send['sent_at'],
							__( 'Error', 'emerge-mail' )    => $send['error'],
						)
					);
				}
			}

			if ( self::table_exists( $prefix . 'events' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables from $wpdb->prefix; values bound via prepare.
				$events = $wpdb->get_results( $wpdb->prepare( "SELECT e.id, e.type, e.url, e.user_agent, e.occurred_at, c.name FROM {$prefix}events e LEFT JOIN {$prefix}campaigns c ON c.id = e.campaign_id WHERE e.contact_id = %d ORDER BY e.id LIMIT %d", $id, self::LIST_CAP ), ARRAY_A );
				foreach ( (array) $events as $event ) {
					$items[] = self::item(
						'emerge-mail-events',
						__( 'Newsletter opens and clicks', 'emerge-mail' ),
						__( 'When you opened or clicked a newsletter from this site.', 'emerge-mail' ),
						'emerge-mail-event-' . (int) $event['id'],
						array(
							__( 'Campaign', 'emerge-mail' ) => $event['name'],
							__( 'Event', 'emerge-mail' )    => $event['type'],
							__( 'Link', 'emerge-mail' )     => $event['url'],
							__( 'Browser', 'emerge-mail' )  => $event['user_agent'],
							__( 'When', 'emerge-mail' )     => $event['occurred_at'],
						)
					);
				}
			}
		}

		$bounce_table = self::table( 'bounces' );
		if ( '' !== $email && self::table_exists( $bounce_table ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table from $wpdb->prefix; values bound via prepare.
			$bounces = $wpdb->get_results( $wpdb->prepare( "SELECT id, type, reason, occurred_at FROM {$bounce_table} WHERE email = %s OR contact_id = %d ORDER BY id LIMIT %d", $email, $row ? (int) $row['id'] : 0, self::LIST_CAP ), ARRAY_A );
			foreach ( (array) $bounces as $bounce ) {
				$items[] = self::item(
					'emerge-mail-bounces',
					__( 'Undelivered newsletters', 'emerge-mail' ),
					__( 'Newsletters to you that bounced or were reported as spam.', 'emerge-mail' ),
					'emerge-mail-bounce-' . (int) $bounce['id'],
					array(
						__( 'Type', 'emerge-mail' )   => $bounce['type'],
						__( 'Reason', 'emerge-mail' ) => $bounce['reason'],
						__( 'When', 'emerge-mail' )   => $bounce['occurred_at'],
					)
				);
			}
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Email this site sent to the address, from Emerge Mail's email log.
	 *
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export_log( $email, $page = 1 ): array {
		$email = self::normalize( (string) $email );
		$page  = max( 1, (int) $page );
		$table = Log_Store::table_name();
		if ( '' === $email || ! self::table_exists( $table ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table from $wpdb->prefix; values bound via prepare.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, type, subject, provider, from_email FROM {$table} WHERE to_email = %s ORDER BY id LIMIT %d OFFSET %d", $email, self::LOG_PAGE, ( $page - 1 ) * self::LOG_PAGE ), ARRAY_A );
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::item(
				'emerge-mail-log',
				__( 'Emails sent by this site', 'emerge-mail' ),
				__( 'Emerge Mail’s log of email this site sent you, and whether it was delivered.', 'emerge-mail' ),
				'emerge-mail-log-' . (int) $row['id'],
				array(
					__( 'When', 'emerge-mail' )    => gmdate( 'Y-m-d H:i:s', (int) $row['created_at'] ) . ' UTC',
					__( 'Subject', 'emerge-mail' ) => $row['subject'],
					__( 'Outcome', 'emerge-mail' ) => $row['type'],
					__( 'From', 'emerge-mail' )    => $row['from_email'],
					__( 'Sent via', 'emerge-mail' ) => $row['provider'],
				)
			);
		}
		return array(
			'data' => $items,
			'done' => count( (array) $rows ) < self::LOG_PAGE,
		);
	}

	/**
	 * What Emerge holds about the address for this site's workspace.
	 *
	 * @return array{data: array<int, array<string, mixed>>, done: bool}|\WP_Error
	 */
	public function export_platform( $email, $page = 1 ) {
		$email = self::normalize( (string) $email );
		if ( '' === $email || ! $this->platform->is_linked() ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$data = $this->platform->privacy_export( $email );
		if ( is_wp_error( $data ) ) {
			return new \WP_Error(
				'emerge_mail_privacy_export',
				/* translators: %s: error message */
				sprintf( __( 'Couldn’t get this person’s data from Emerge: %s', 'emerge-mail' ), $data->get_error_message() )
			);
		}

		$groups = array(
			'contact'             => array( __( 'Emerge: contact', 'emerge-mail' ), __( 'Your contact record in Emerge, which sends this site’s email.', 'emerge-mail' ) ),
			'consents'            => array( __( 'Emerge: consent records', 'emerge-mail' ), __( 'When and how you subscribed or unsubscribed.', 'emerge-mail' ) ),
			'campaignEmails'      => array( __( 'Emerge: newsletter emails', 'emerge-mail' ), __( 'Campaign emails sent to you.', 'emerge-mail' ) ),
			'automations'         => array( __( 'Emerge: automated emails', 'emerge-mail' ), __( 'Automated email sequences you were in.', 'emerge-mail' ) ),
			'transactionalEmails' => array( __( 'Emerge: site emails', 'emerge-mail' ), __( 'Account and notification emails sent to you.', 'emerge-mail' ) ),
			'bounces'             => array( __( 'Emerge: undelivered emails', 'emerge-mail' ), __( 'Emails to you that bounced or were reported as spam.', 'emerge-mail' ) ),
			'formSubmissions'     => array( __( 'Emerge: sign-up forms', 'emerge-mail' ), __( 'Sign-up forms you submitted.', 'emerge-mail' ) ),
			'events'              => array( __( 'Emerge: opens and clicks', 'emerge-mail' ), __( 'When you opened or clicked an email.', 'emerge-mail' ) ),
		);
		$items  = array();
		foreach ( $groups as $key => $labels ) {
			$rows = 'contact' === $key ? ( is_array( $data['contact'] ?? null ) ? array( $data['contact'] ) : array() ) : ( is_array( $data[ $key ] ?? null ) ? $data[ $key ] : array() );
			foreach ( array_values( $rows ) as $i => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$fields = array();
				foreach ( $row as $name => $value ) {
					$fields[ self::label( (string) $name ) ] = $value;
				}
				$items[] = self::item( 'emerge-' . sanitize_key( $key ), $labels[0], $labels[1], 'emerge-' . sanitize_key( $key ) . '-' . $i, $fields );
			}
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	// ---- Erase ---------------------------------------------------------------

	/**
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}|\WP_Error
	 */
	public function erase( $email, $page = 1 ) {
		$email    = self::normalize( (string) $email );
		$removed  = false;
		$retained = false;
		$messages = array();
		if ( '' === $email ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		// This site.
		$local    = $this->erase_local( $email );
		$removed  = $local['removed'];
		$retained = $local['retained'];
		if ( $local['retained'] ) {
			$messages[] = __( 'Emerge Mail kept this address (and nothing else about it) on this site, because it unsubscribed or bounced — so it isn’t emailed again.', 'emerge-mail' );
		}
		self::remember_erased( $email );

		// Emerge.
		if ( $this->platform->is_linked() ) {
			$result = $this->platform->privacy_erase( $email );
			if ( is_wp_error( $result ) ) {
				return new \WP_Error(
					'emerge_mail_privacy_erase',
					/* translators: %s: error message */
					sprintf( __( 'Erased this site’s copy, but couldn’t reach Emerge: %s. Run the erasure again.', 'emerge-mail' ), $result->get_error_message() )
				);
			}
			$erased   = is_array( $result['erased'] ?? null ) ? array_sum( array_map( 'intval', $result['erased'] ) ) : 0;
			$removed  = $removed || $erased > 0;
			if ( ! empty( $result['retained'] ) ) {
				$retained   = true;
				$messages[] = __( 'Emerge kept this address (and nothing else about it), because it unsubscribed, bounced or complained — so it isn’t emailed again.', 'emerge-mail' );
			}
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Erases this site's copy.
	 *
	 * @return array{removed: bool, retained: bool}
	 */
	private function erase_local( string $email ): array {
		global $wpdb;
		$removed  = false;
		$retained = false;
		$contact  = $this->local_contact( $email );

		if ( $contact ) {
			$id = (int) $contact['id'];
			foreach ( array( 'segment_contacts', 'sends', 'events', 'recurring_unsubscribes' ) as $suffix ) {
				$table = self::table( $suffix );
				if ( self::table_exists( $table ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table; erasure.
					$removed = (bool) $wpdb->delete( $table, array( 'contact_id' => $id ), array( '%d' ) ) || $removed;
				}
			}
			if ( in_array( (string) $contact['status'], self::SUPPRESSED, true ) ) {
				// Bare suppression: the address and why it may not be emailed.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table; erasure.
				$wpdb->update(
					self::table( 'contacts' ),
					array(
						'first_name' => '',
						'last_name'  => '',
						'meta'       => null,
						'source_id'  => null,
					),
					array( 'id' => $id )
				);
				$removed  = true;
				$retained = true;
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin table; erasure.
				$wpdb->delete( self::table( 'contacts' ), array( 'id' => $id ), array( '%d' ) );
				$removed = true;
			}
		}

		$bounces = self::table( 'bounces' );
		if ( self::table_exists( $bounces ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table from $wpdb->prefix; values bound via prepare.
			$removed = (bool) $wpdb->query( $wpdb->prepare( "DELETE FROM {$bounces} WHERE email = %s OR contact_id = %d", $email, $contact ? (int) $contact['id'] : -1 ) ) || $removed;
		}

		// The email log: gone, except the hard-bounce and complaint entries
		// that stop wp_mail() emailing the address (Recipient_Suppressor) —
		// kept with the subject and details blanked.
		$log = Log_Store::table_name();
		if ( self::table_exists( $log ) ) {
			$hard      = $wpdb->esc_like( Send_Event_Types::BOUNCE_HARD ) . '%';
			$complaint = $wpdb->esc_like( Send_Event_Types::BOUNCE_COMPLAINT ) . '%';
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table from $wpdb->prefix; values bound via prepare.
			$removed = (bool) $wpdb->query( $wpdb->prepare( "DELETE FROM {$log} WHERE to_email = %s AND type NOT LIKE %s AND type NOT LIKE %s", $email, $hard, $complaint ) ) || $removed;
			if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log} WHERE to_email = %s", $email ) ) > 0 ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$log} SET subject = '', context = NULL WHERE to_email = %s", $email ) );
				$retained = true;
			}
			// phpcs:enable
		}

		return array(
			'removed'  => $removed,
			'retained' => $retained,
		);
	}

	// ---- Erased addresses ----------------------------------------------------

	private static function hash( string $email ): string {
		return hash( 'sha256', self::normalize( $email ) );
	}

	public static function remember_erased( string $email ): void {
		$hashes = (array) get_option( self::OPTION_ERASED, array() );
		$hash   = self::hash( $email );
		if ( ! in_array( $hash, $hashes, true ) ) {
			$hashes[] = $hash;
			update_option( self::OPTION_ERASED, array_values( $hashes ), false );
		}
	}

	/** Whether the address was erased (and hasn't signed up again since). */
	public static function was_erased( string $email ): bool {
		$hashes = get_option( self::OPTION_ERASED, array() );
		return is_array( $hashes ) && in_array( self::hash( $email ), $hashes, true );
	}

	/** They signed up again: collectors may pick the address up from now on. */
	public static function forget_erased( string $email ): void {
		$hashes = get_option( self::OPTION_ERASED, array() );
		if ( ! is_array( $hashes ) || empty( $hashes ) ) {
			return;
		}
		$left = array_values( array_diff( $hashes, array( self::hash( $email ) ) ) );
		if ( count( $left ) !== count( $hashes ) ) {
			update_option( self::OPTION_ERASED, $left, false );
		}
	}

	// ---- Helpers -------------------------------------------------------------

	private static function normalize( string $email ): string {
		$email = strtolower( trim( $email ) );
		return is_email( $email ) ? $email : '';
	}

	private static function table( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . 'emerge_mail_' . $suffix;
	}

	/** The newsletter tables exist only once newsletters were turned on. */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema probe.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/** @return array<string, mixed>|null */
	private function local_contact( string $email ): ?array {
		$table = self::table( 'contacts' );
		if ( ! self::table_exists( $table ) ) {
			return null;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table from $wpdb->prefix; value bound via prepare.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s", $email ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/** "sentAt" → "Sent at". */
	private static function label( string $key ): string {
		return ucfirst( strtolower( trim( (string) preg_replace( '/(?<!^)[A-Z]/', ' $0', $key ) ) ) );
	}

	/**
	 * One export item, skipping empty values.
	 *
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private static function item( string $group_id, string $group_label, string $group_description, string $item_id, array $fields ): array {
		$data = array();
		foreach ( $fields as $name => $value ) {
			if ( null === $value || '' === $value || array() === $value ) {
				continue;
			}
			$data[] = array(
				'name'  => (string) $name,
				'value' => is_scalar( $value )
					? (string) $value
					: ( is_array( $value ) && array_is_list( $value ) && count( array_filter( $value, 'is_scalar' ) ) === count( $value )
						? implode( ', ', array_map( 'strval', $value ) )
						: (string) wp_json_encode( $value ) ),
			);
		}
		return array(
			'group_id'          => $group_id,
			'group_label'       => $group_label,
			'group_description' => $group_description,
			'item_id'           => $item_id,
			'data'              => $data,
		);
	}
}
