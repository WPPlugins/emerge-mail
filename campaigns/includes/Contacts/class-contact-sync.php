<?php

namespace Emerge\Campaigns\Contacts;

use Emerge\Campaigns\Admin\Settings_Screen;
use Emerge\Campaigns\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Background extraction of contacts from implicit sources (WordPress users,
 * WooCommerce orders). Runs daily via Action Scheduler (or WP-Cron fallback),
 * opportunistically when the Contacts admin page is loaded (throttled), and
 * on demand via the "Sync now" admin action.
 *
 * Every method is idempotent — `Contact_Repository::upsert_by_email()`
 * dedupes on email and never silently un-unsubscribes a contact.
 *
 * Which sources are pulled is governed by the Contacts section in Settings;
 * see `Settings_Screen::enabled_sources()`.
 */
class Contact_Sync {

	private const BATCH_SIZE             = 200;
	private const PAGE_LOAD_THROTTLE_KEY = 'emerge_mail_campaigns_pageload_sync_lock';
	private const PAGE_LOAD_THROTTLE_TTL = HOUR_IN_SECONDS;

	public function __construct(
		private ?Contact_Repository $contacts = null,
	) {
		$this->contacts ??= new Contact_Repository();
	}

	public function register(): void {
		add_action( Plugin::SYNC_HOOK, array( $this, 'run' ) );
	}

	public function run(): void {
		$sources = Settings_Screen::enabled_sources();

		// Order matters when multiple sources see the same email — later
		// upserts overwrite blank names with non-blank ones, so we sequence
		// strongest-signal sources last when there's a tie.
		if ( in_array( Contact::SOURCE_WP_USER, $sources, true ) ) {
			$this->sync_wp_users();
		}
		if ( in_array( Contact::SOURCE_COMMENT, $sources, true ) ) {
			$this->sync_comment_authors();
		}
		if ( in_array( Contact::SOURCE_COMMENT_CONTENT, $sources, true ) ) {
			$this->sync_comment_content_emails();
		}
		if ( in_array( Contact::SOURCE_WC_ORDER, $sources, true ) ) {
			$this->sync_wc_orders();
		}
		if ( in_array( Contact::SOURCE_EDD, $sources, true ) ) {
			$this->sync_edd_customers();
		}
		if ( in_array( Contact::SOURCE_JETPACK_FEEDBACK, $sources, true ) ) {
			$this->sync_jetpack_feedback();
		}
		if ( in_array( Contact::SOURCE_CF7_FLAMINGO, $sources, true ) ) {
			$this->sync_cf7_flamingo();
		}
		if ( in_array( Contact::SOURCE_GRAVITY, $sources, true ) ) {
			$this->sync_gravity_forms();
		}
		// Newsletter-plugin syncs run last so the strongest consent basis
		// (CONSENT_EXPLICIT) wins on the upsert — but `upsert_by_email`
		// preserves existing consent for repeat hits anyway.
		if ( in_array( Contact::SOURCE_NEWSLETTER_PLUGIN, $sources, true ) ) {
			$this->sync_newsletter_plugin();
		}
		if ( in_array( Contact::SOURCE_MAILPOET, $sources, true ) ) {
			$this->sync_mailpoet();
		}
		if ( in_array( Contact::SOURCE_JETPACK_SUBSCRIPTIONS, $sources, true ) ) {
			$this->sync_jetpack_subscriptions();
		}
	}

	/**
	 * Opportunistic sync triggered when the Contacts admin screen is loaded.
	 * Throttled with a 1-hour transient lock so heavy-traffic admins don't
	 * re-sync on every page view.
	 *
	 * @return bool true if the sync ran, false if it was throttled.
	 */
	public function maybe_run_on_page_load(): bool {
		if ( get_transient( self::PAGE_LOAD_THROTTLE_KEY ) ) {
			return false;
		}
		set_transient( self::PAGE_LOAD_THROTTLE_KEY, time(), self::PAGE_LOAD_THROTTLE_TTL );
		$this->run();
		return true;
	}

	/**
	 * Upserts a contact found in a source — unless that person had their
	 * data erased (Tools › Erase Personal Data, Emerge_Mail\Privacy): then
	 * they're only added back by signing up again, never by being found.
	 *
	 * @param array<string, mixed> $data
	 */
	private function collect( array $data ): int {
		$email = (string) ( $data['email'] ?? '' );
		if ( class_exists( \Emerge_Mail\Privacy::class ) && \Emerge_Mail\Privacy::was_erased( $email ) ) {
			return 0;
		}
		return $this->contacts->upsert_by_email( $data );
	}

	/**
	 * Flip subscribed contacts of $source to orphaned when the source no longer
	 * knows them. A contact is kept alive if EITHER its `source_id` is still in
	 * $live_ids OR its email is still in $live_emails; it's orphaned only when
	 * both are absent. Auto-recovery happens on the next sync: if any source
	 * still finds the email, `Contact_Repository::upsert_by_email` resurrects
	 * the contact back to subscribed.
	 *
	 * The email fallback fixes a keying bug: `source_id` is pinned to the one
	 * record that first created the contact, but a person may have several
	 * records under a source (a re-subscribe row, a repeat order). Matching the
	 * email means removing just one of those records doesn't wrongly orphan a
	 * person who is still present under another. Callers that are strictly
	 * one-record-per-person can omit $live_emails; passing it is always safe.
	 * (Per-event sources — orders, form entries, comments — must not orphan at
	 * all; they skip this method entirely.)
	 *
	 * Safety belt: if $live_ids is empty (source API failed, plugin
	 * uninstalled, etc.) we do nothing rather than orphan everyone of that
	 * source. False negatives are tolerable; false mass-orphans aren't.
	 *
	 * @param array<int, int>    $live_ids    Source-id values that ARE still alive.
	 * @param array<int, string> $live_emails Emails still present in the source (optional).
	 * @return int Number of contacts orphaned.
	 */
	private function orphan_stale( string $source, array $live_ids, array $live_emails = array() ): int {
		if ( empty( $live_ids ) ) {
			return 0;
		}

		global $wpdb;
		$table = Contact_Repository::table();
		$sql   = "SELECT id, source_id, email FROM {$table} WHERE source = %s AND status = %s AND source_id IS NOT NULL"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %s placeholders only; values bound via prepare.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $source, Contact::STATUS_SUBSCRIBED ), ARRAY_A );
		if ( empty( $rows ) ) {
			return 0;
		}

		$live_id_set    = array_flip( array_map( 'intval', $live_ids ) );
		$live_email_set = array();
		foreach ( $live_emails as $live_email ) {
			$normalized = strtolower( trim( (string) $live_email ) );
			if ( '' !== $normalized ) {
				$live_email_set[ $normalized ] = true;
			}
		}

		$to_orphan = array();
		foreach ( $rows as $row ) {
			if ( isset( $live_id_set[ (int) $row['source_id'] ] ) ) {
				continue; // Originating record still present.
			}
			$email = strtolower( trim( (string) ( $row['email'] ?? '' ) ) );
			if ( '' !== $email && isset( $live_email_set[ $email ] ) ) {
				continue; // Same person still present under a different record.
			}
			$to_orphan[] = (int) $row['id'];
		}

		return empty( $to_orphan ) ? 0 : $this->contacts->orphan_many( $to_orphan );
	}

	/**
	 * Pull every WordPress user with an email, in batches. Idempotent: each
	 * row upserts by email, so re-runs are safe and cheap (mostly UPDATE
	 * statements after the first pass).
	 *
	 * @return int Number of contacts touched (created or updated).
	 */
	public function sync_wp_users(): int {
		$paged   = 1;
		$touched = 0;

		do {
			$users = get_users(
				array(
					'number'  => self::BATCH_SIZE,
					'paged'   => $paged,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'fields'  => array( 'ID', 'user_email', 'first_name', 'last_name', 'display_name', 'user_registered' ),
				)
			);
			if ( empty( $users ) ) {
				break;
			}
			foreach ( $users as $user ) {
				$email = sanitize_email( (string) ( $user->user_email ?? '' ) );
				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}
				$first = (string) get_user_meta( (int) $user->ID, 'first_name', true );
				$last  = (string) get_user_meta( (int) $user->ID, 'last_name', true );
				if ( '' === $first && '' === $last && ! empty( $user->display_name ) ) {
					$first = (string) $user->display_name;
				}
				$id = $this->collect(
					array(
						'email'         => $email,
						'first_name'    => $first,
						'last_name'     => $last,
						'source'        => Contact::SOURCE_WP_USER,
						'source_id'     => (int) $user->ID,
						'consent_basis' => Contact::CONSENT_LEGITIMATE_INTEREST,
						'subscribed_at' => isset( $user->user_registered ) ? (string) $user->user_registered : null,
					)
				);
				if ( $id > 0 ) {
					++$touched;
				}
			}
			++$paged;
		} while ( count( $users ) === self::BATCH_SIZE );

		// Orphan check: any wp_user-sourced contact whose user_id is no longer
		// in wp_users. Loads ALL users (no email-validity filter). The id match
		// keeps a contact alive even if the account's email changed; the email
		// list is passed too for symmetry with the other orphaning sources.
		$live_users       = get_users(
			array(
				'fields' => array( 'ID', 'user_email' ),
				'number' => -1,
			)
		);
		$live_user_ids    = array();
		$live_user_emails = array();
		foreach ( $live_users as $live_user ) {
			$live_user_ids[]    = (int) $live_user->ID;
			$live_user_emails[] = (string) $live_user->user_email;
		}
		$this->orphan_stale( Contact::SOURCE_WP_USER, $live_user_ids, $live_user_emails );

		return $touched;
	}

	/**
	 * Pull every distinct billing email from WooCommerce orders. Only runs
	 * if WooCommerce is active. The newest order's billing names win on
	 * conflict (handled by Contact_Repository::upsert_by_email overwriting
	 * blank names with non-blank ones).
	 *
	 * @return int Number of contacts touched.
	 */
	public function sync_wc_orders(): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}

		$paged    = 1;
		$touched  = 0;

		do {
			$orders = wc_get_orders(
				array(
					'limit'   => self::BATCH_SIZE,
					'paged'   => $paged,
					'orderby' => 'date',
					'order'   => 'DESC',
					'status'  => 'any',
					'type'    => 'shop_order',
				)
			);
			if ( empty( $orders ) ) {
				break;
			}
			foreach ( $orders as $order ) {
				$email = sanitize_email( (string) $order->get_billing_email() );
				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}
				$id = $this->collect(
					array(
						'email'         => $email,
						'first_name'    => (string) $order->get_billing_first_name(),
						'last_name'     => (string) $order->get_billing_last_name(),
						'source'        => Contact::SOURCE_WC_ORDER,
						'source_id'     => (int) $order->get_id(),
						'consent_basis' => Contact::CONSENT_LEGITIMATE_INTEREST,
					)
				);
				if ( $id > 0 ) {
					++$touched;
				}
			}
			++$paged;
		} while ( count( $orders ) === self::BATCH_SIZE );

		// TODO: v2 — add a `consent_marketing` meta key sync from WC's
		// "Subscribe at checkout" plugin once that opt-in flow is in place.

		// Deliberately NO orphan sweep: a customer who purchased is a durable
		// acquisition. Deleting an order (refund cleanup, GDPR of a single
		// order) is not a signal that the person stopped being a contact, so we
		// never remove them here. (Keying-bug corollary: orders are per-event,
		// so a repeat customer must never be tied to the fate of one order id.)

		return $touched;
	}

	/**
	 * Pull every distinct comment-author email from comments of any moderation
	 * status — approved, pending, and spam / trash — including WooCommerce
	 * product reviews (also stored in `wp_comments` with
	 * `comment_type = 'review'`). The author name comes from `comment_author`;
	 * we split it best-effort into first/last on the first whitespace.
	 *
	 * `status => 'any'` is what actually spans every status. WordPress's
	 * `'all'` is a trap here: it compiles to `comment_approved IN ('0','1')`
	 * (pending + approved only), so it silently drops spam and trash. Only
	 * `'any'` skips the `comment_approved` filter entirely.
	 *
	 * Capture is additive: unlike the account-backed sources (WP users,
	 * WooCommerce, EDD), a comment-sourced contact is NEVER orphaned when its
	 * originating comment later disappears. Once we've captured the email it's
	 * a standalone contact — deleting the comment (or emptying the spam queue)
	 * is content moderation, not a signal that the person stopped being a
	 * contact. Otherwise reviewing/clearing spam would silently erase the very
	 * emails this "any status" sync exists to collect. Purging comment-sourced
	 * contacts, if ever wanted, is an explicit operator action (filter by
	 * Source and bulk-delete).
	 *
	 * @return int Number of contacts touched.
	 */
	public function sync_comment_authors(): int {
		$paged   = 1;
		$touched = 0;
		$seen    = array();

		do {
			$comments = get_comments(
				array(
					'number'    => self::BATCH_SIZE,
					'paged'     => $paged,
					'orderby'   => 'comment_ID',
					'order'     => 'ASC',
					'status'    => 'any',
					'type__in'  => array( 'comment', 'review' ),
				)
			);
			if ( empty( $comments ) ) {
				break;
			}
			foreach ( $comments as $comment ) {
				$email = sanitize_email( (string) ( $comment->comment_author_email ?? '' ) );
				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}
				// Skip emails we've already processed in this run.
				if ( isset( $seen[ $email ] ) ) {
					continue;
				}
				$seen[ $email ] = true;

				$author        = trim( (string) ( $comment->comment_author ?? '' ) );
				[ $first, $last ] = $this->split_name( $author );

				$id = $this->collect(
					array(
						'email'         => $email,
						'first_name'    => $first,
						'last_name'     => $last,
						'source'        => Contact::SOURCE_COMMENT,
						'source_id'     => (int) $comment->comment_ID,
						'consent_basis' => Contact::CONSENT_LEGITIMATE_INTEREST,
						'subscribed_at' => isset( $comment->comment_date_gmt ) ? (string) $comment->comment_date_gmt : null,
					)
				);
				if ( $id > 0 ) {
					++$touched;
				}
			}
			++$paged;
		} while ( count( $comments ) === self::BATCH_SIZE );

		// Deliberately NO orphan sweep for the comment source. Comment-sourced
		// contacts are additive and durable: a deleted comment or an emptied
		// spam queue must not remove the contact we captured from it. (Contrast
		// the account-backed sources below, which do orphan on record removal.)

		return $touched;
	}

	/**
	 * Email addresses written inside comment and product-review text —
	 * "reach me at ada@example.com", a mailto: link — as opposed to the
	 * commenter's own address (sync_comment_authors()). Approved and pending
	 * only: spam and trash are full of planted and fake addresses, which
	 * would bounce and hurt every sender. No names (the text doesn't say whose
	 * an address is), and recorded as imported — these people didn't sign up.
	 *
	 * Additive like the comment-author source: a contact found here is never
	 * orphaned when the comment goes. An address already on file keeps its
	 * own source and status (upsert_by_email never re-subscribes).
	 *
	 * @return int Number of contacts touched.
	 */
	public function sync_comment_content_emails(): int {
		$paged   = 1;
		$touched = 0;
		$seen    = array();

		do {
			$comments = get_comments(
				array(
					'number'   => self::BATCH_SIZE,
					'paged'    => $paged,
					'orderby'  => 'comment_ID',
					'order'    => 'ASC',
					// 'all' is approved + pending (see sync_comment_authors()).
					'status'   => 'all',
					'type__in' => array( 'comment', 'review' ),
				)
			);
			if ( empty( $comments ) ) {
				break;
			}
			foreach ( $comments as $comment ) {
				foreach ( self::emails_in_text( (string) ( $comment->comment_content ?? '' ) ) as $email ) {
					if ( isset( $seen[ $email ] ) ) {
						continue;
					}
					$seen[ $email ] = true;
					$id = $this->collect(
						array(
							'email'         => $email,
							'source'        => Contact::SOURCE_COMMENT_CONTENT,
							'source_id'     => (int) $comment->comment_ID,
							'consent_basis' => Contact::CONSENT_IMPORTED,
							'subscribed_at' => isset( $comment->comment_date_gmt ) ? (string) $comment->comment_date_gmt : null,
						)
					);
					if ( $id > 0 ) {
						++$touched;
					}
				}
			}
			++$paged;
		} while ( count( $comments ) === self::BATCH_SIZE );

		return $touched;
	}

	/**
	 * Valid, distinct, lowercased email addresses in a piece of text or HTML
	 * (including mailto: links and entity-encoded addresses).
	 *
	 * @return array<int, string>
	 */
	public static function emails_in_text( string $text ): array {
		if ( '' === $text || ! str_contains( $text, '@' ) && ! str_contains( $text, '&#64;' ) && ! str_contains( $text, '&commat;' ) ) {
			return array();
		}
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( ! preg_match_all( '/[a-z0-9._%+\-]+@[a-z0-9\-]+(?:\.[a-z0-9\-]+)*\.[a-z]{2,}/i', $text, $matches ) ) {
			return array();
		}
		$out = array();
		foreach ( $matches[0] as $match ) {
			$email = strtolower( sanitize_email( trim( $match, '.-' ) ) );
			if ( '' !== $email && is_email( $email ) ) {
				$out[ $email ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Pull every distinct email address from Jetpack / Jetpack Forms
	 * feedback submissions. Both plugins register a `feedback` post type;
	 * the submitter's email lives in the `_feedback_email` post meta in
	 * recent versions, with a fall-back scan of the serialized extra-fields
	 * blob (`_feedback_extra_fields` / the response array) for older saves
	 * where the email was stored as an arbitrary form field.
	 *
	 * @return int Number of contacts touched.
	 */
	public function sync_jetpack_feedback(): int {
		if ( ! post_type_exists( 'feedback' ) ) {
			return 0;
		}

		$paged   = 1;
		$touched = 0;
		$seen    = array();

		do {
			$posts = get_posts(
				array(
					'post_type'      => 'feedback',
					'posts_per_page' => self::BATCH_SIZE,
					'paged'          => $paged,
					'post_status'    => array( 'publish', 'draft', 'private' ),
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'suppress_filters' => false,
				)
			);
			if ( empty( $posts ) ) {
				break;
			}
			foreach ( $posts as $post_id ) {
				$email = $this->extract_feedback_email( (int) $post_id );
				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}
				if ( isset( $seen[ $email ] ) ) {
					continue;
				}
				$seen[ $email ] = true;

				[ $first, $last ] = $this->split_name( $this->extract_feedback_author( (int) $post_id ) );

				$id = $this->collect(
					array(
						'email'         => $email,
						'first_name'    => $first,
						'last_name'     => $last,
						'source'        => Contact::SOURCE_JETPACK_FEEDBACK,
						'source_id'     => (int) $post_id,
						'consent_basis' => Contact::CONSENT_LEGITIMATE_INTEREST,
						'subscribed_at' => (string) get_post_field( 'post_date_gmt', $post_id ),
					)
				);
				if ( $id > 0 ) {
					++$touched;
				}
			}
			++$paged;
		} while ( count( $posts ) === self::BATCH_SIZE );

		// Deliberately NO orphan sweep. A contact-form submission is a durable
		// acquisition, exactly like a comment: trashing or deleting the
		// feedback entry is moderation, not a de-subscription. Once captured
		// the contact stands on its own.

		return $touched;
	}

	/**
	 * Read the email a respondent entered when submitting a Jetpack /
	 * Jetpack Forms feedback. Returns '' if no email is recoverable.
	 */
	private function extract_feedback_email( int $post_id ): string {
		$direct = (string) get_post_meta( $post_id, '_feedback_email', true );
		if ( '' !== $direct && is_email( $direct ) ) {
			return sanitize_email( $direct );
		}

		// Older / form-builder submissions store the email as one of the
		// configurable fields in `_feedback_extra_fields` (or a JSON-encoded
		// blob in `_feedback_response_data`). Scan both for the first
		// recognisable email string.
		foreach ( array( '_feedback_extra_fields', '_feedback_response_data', '_feedback_all_fields' ) as $meta_key ) {
			$blob = get_post_meta( $post_id, $meta_key, true );
			if ( is_array( $blob ) ) {
				foreach ( $blob as $value ) {
					if ( is_string( $value ) && is_email( $value ) ) {
						return sanitize_email( $value );
					}
				}
			} elseif ( is_string( $blob ) && '' !== $blob ) {
				if ( preg_match( '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $blob, $matches ) ) {
					$candidate = sanitize_email( $matches[0] );
					if ( '' !== $candidate && is_email( $candidate ) ) {
						return $candidate;
					}
				}
			}
		}
		return '';
	}

	/**
	 * Best-effort author display name from a Jetpack feedback post.
	 */
	private function extract_feedback_author( int $post_id ): string {
		$author = (string) get_post_meta( $post_id, '_feedback_author', true );
		if ( '' !== $author ) {
			return $author;
		}
		// post_title is often `<submitter-name> <timestamp>` — strip the
		// trailing date if it looks like one, otherwise return as-is.
		$title = (string) get_post_field( 'post_title', $post_id );
		$title = trim( (string) preg_replace( '/\s+\d{4}-\d{2}-\d{2}.*$/', '', $title ) );
		return $title;
	}

	/**
	 * Best-effort split of a free-form display name into first / last.
	 *
	 * @return array{0:string, 1:string} `[first_name, last_name]`.
	 */
	private function split_name( string $name ): array {
		$name = trim( $name );
		if ( '' === $name ) {
			return array( '', '' );
		}
		$parts = preg_split( '/\s+/', $name, 2 );
		return array( (string) ( $parts[0] ?? '' ), (string) ( $parts[1] ?? '' ) );
	}

	/**
	 * Pull MailPoet subscribers via MailPoet's public PHP API. Only
	 * confirmed subscribers (`status = 'subscribed'`) are imported — pending
	 * double-opt-in entries and unsubscribed entries are ignored.
	 *
	 * @return int Number of contacts touched.
	 */
	public function sync_mailpoet(): int {
		if ( ! class_exists( '\MailPoet\API\API' ) ) {
			return 0;
		}

		$api = \MailPoet\API\API::MP( 'v1' );
		if ( ! is_object( $api ) || ! method_exists( $api, 'getSubscribers' ) ) {
			return 0;
		}

		$offset      = 0;
		$touched     = 0;
		$live_ids    = array();
		$live_emails = array();

		do {
			try {
				$subscribers = $api->getSubscribers(
					array(
						'limit'  => self::BATCH_SIZE,
						'offset' => $offset,
						'status' => 'subscribed',
					)
				);
			} catch ( \Throwable $e ) {
				// Skip the orphan pass on API failure — a partial live set
				// would falsely orphan still-subscribed contacts whose pages
				// we never fetched. Early-return short-circuits the trailing
				// orphan_stale call.
				return $touched;
			}
			if ( empty( $subscribers ) ) {
				break;
			}
			foreach ( $subscribers as $sub ) {
				if ( isset( $sub['id'] ) ) {
					$live_ids[] = (int) $sub['id'];
				}
				$email = sanitize_email( (string) ( $sub['email'] ?? '' ) );
				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}
				$live_emails[] = $email;
				$id = $this->collect(
					array(
						'email'         => $email,
						'first_name'    => (string) ( $sub['first_name'] ?? '' ),
						'last_name'     => (string) ( $sub['last_name'] ?? '' ),
						'source'        => Contact::SOURCE_MAILPOET,
						'source_id'     => isset( $sub['id'] ) ? (int) $sub['id'] : null,
						// MailPoet subscribers explicitly opted in to email,
						// so this is the strongest consent basis we record.
						'consent_basis' => Contact::CONSENT_EXPLICIT,
						'subscribed_at' => isset( $sub['subscribed_ip'], $sub['created_at'] ) ? (string) $sub['created_at'] : null,
					)
				);
				if ( $id > 0 ) {
					++$touched;
				}
			}
			$offset += self::BATCH_SIZE;
		} while ( count( $subscribers ) === self::BATCH_SIZE );

		// Orphan: a MailPoet contact whose id is no longer in the
		// status=subscribed live set was removed or moved to a non-
		// subscribed status; either way we should stop sending. The email
		// list spares anyone still subscribed under a different subscriber row.
		$this->orphan_stale( Contact::SOURCE_MAILPOET, $live_ids, $live_emails );

		return $touched;
	}

	/**
	 * Pull confirmed subscribers from "The Newsletter Plugin" (by Stefano
	 * Lissa). Stored in a top-level `{prefix}newsletter` table; we only
	 * import status='C' (confirmed) rows.
	 *
	 * @return int Number of contacts touched.
	 */
	public function sync_newsletter_plugin(): int {
		if ( ! class_exists( '\Newsletter' ) ) {
			return 0;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'newsletter';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix + literal suffix; column SHOW catches missing-table cases.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			return 0;
		}

		$offset      = 0;
		$touched     = 0;
		$live_ids    = array();
		$live_emails = array();

		do {
			$sql = "SELECT id, email, name, surname, created FROM {$table} WHERE status = 'C' ORDER BY id ASC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix + literal.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d placeholders only; $table is $wpdb->prefix + literal; LIMIT/OFFSET bound via prepare.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, self::BATCH_SIZE, $offset ), ARRAY_A );
			if ( empty( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				if ( isset( $row['id'] ) ) {
					$live_ids[] = (int) $row['id'];
				}
				$email = sanitize_email( (string) ( $row['email'] ?? '' ) );
				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}
				$live_emails[] = $email;
				$id = $this->collect(
					array(
						'email'         => $email,
						'first_name'    => (string) ( $row['name'] ?? '' ),
						'last_name'     => (string) ( $row['surname'] ?? '' ),
						'source'        => Contact::SOURCE_NEWSLETTER_PLUGIN,
						'source_id'     => isset( $row['id'] ) ? (int) $row['id'] : null,
						// "Confirmed" status means they completed double opt-in.
						'consent_basis' => Contact::CONSENT_EXPLICIT,
						'subscribed_at' => isset( $row['created'] ) ? gmdate( 'Y-m-d H:i:s', (int) $row['created'] ) : null,
					)
				);
				if ( $id > 0 ) {
					++$touched;
				}
			}
			$offset += self::BATCH_SIZE;
		} while ( count( $rows ) === self::BATCH_SIZE );

		// Orphan: any contact whose newsletter-plugin id is no longer in
		// the status='C' (confirmed) live set was unsubscribed within the
		// plugin or had their row deleted; either way stop sending. The email
		// list spares anyone still confirmed under a different row.
		$this->orphan_stale( Contact::SOURCE_NEWSLETTER_PLUGIN, $live_ids, $live_emails );

		return $touched;
	}

	/**
	 * Pull every Contact Form 7 submission stored by the companion plugin
	 * Flamingo. Flamingo records each submission as a `flamingo_inbound`
	 * post with the submitter email surfaced as the `Flamingo_Inbound_Message::$from_email` property.
	 *
	 * @return int Number of contacts touched.
	 */
	public function sync_cf7_flamingo(): int {
		if ( ! class_exists( '\Flamingo_Inbound_Message' ) ) {
			return 0;
		}

		$paged    = 1;
		$touched  = 0;
		$seen     = array();

		do {
			try {
				$messages = \Flamingo_Inbound_Message::find(
					array(
						'posts_per_page' => self::BATCH_SIZE,
						'paged'          => $paged,
						'orderby'        => 'ID',
						'order'          => 'ASC',
					)
				);
			} catch ( \Throwable $e ) {
				// Stop paginating on error; capture is additive so there's no
				// orphan pass whose correctness a partial set could compromise.
				return $touched;
			}
			if ( empty( $messages ) ) {
				break;
			}
			foreach ( $messages as $msg ) {
				$email = sanitize_email( (string) ( $msg->from_email ?? '' ) );
				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}
				if ( isset( $seen[ $email ] ) ) {
					continue;
				}
				$seen[ $email ] = true;

				[ $first, $last ] = $this->split_name( (string) ( $msg->from_name ?? '' ) );

				$id = $this->collect(
					array(
						'email'         => $email,
						'first_name'    => $first,
						'last_name'     => $last,
						'source'        => Contact::SOURCE_CF7_FLAMINGO,
						'source_id'     => isset( $msg->id ) ? (int) $msg->id : null,
						'consent_basis' => Contact::CONSENT_LEGITIMATE_INTEREST,
					)
				);
				if ( $id > 0 ) {
					++$touched;
				}
			}
			++$paged;
		} while ( count( $messages ) === self::BATCH_SIZE );

		// Deliberately NO orphan sweep. Flamingo entries are form submissions
		// (a durable acquisition); marking one as spam or trashing it is
		// moderation, not a de-subscription, so the captured contact remains.

		return $touched;
	}

	/**
	 * Pull email addresses from Gravity Forms entries across every active
	 * form. Each Gravity Form has fields keyed by ID, so we have to look up
	 * which field IDs are of type "email" per-form, then read those keys
	 * from each entry.
	 *
	 * @return int Number of contacts touched.
	 */
	public function sync_gravity_forms(): int {
		if ( ! class_exists( '\GFAPI' ) ) {
			return 0;
		}

		$touched = 0;
		$seen    = array();

		try {
			$forms = \GFAPI::get_forms( true ); // active only
		} catch ( \Throwable $e ) {
			return 0;
		}
		if ( ! is_array( $forms ) ) {
			return 0;
		}

		foreach ( $forms as $form ) {
			$email_field_ids = array();
			foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
				$type = is_object( $field ) ? ( $field->type ?? '' ) : ( $field['type'] ?? '' );
				$fid  = is_object( $field ) ? ( $field->id ?? '' ) : ( $field['id'] ?? '' );
				if ( 'email' === $type && '' !== $fid ) {
					$email_field_ids[] = (string) $fid;
				}
			}
			if ( empty( $email_field_ids ) ) {
				continue;
			}

			$offset = 0;
			do {
				try {
					$entries = \GFAPI::get_entries(
						(int) $form['id'],
						array(),
						null,
						array( 'offset' => $offset, 'page_size' => self::BATCH_SIZE )
					);
				} catch ( \Throwable $e ) {
					// Stop paginating this form on error; capture is additive so
					// there's no orphan pass to be skewed by a partial set.
					break;
				}
				if ( ! is_array( $entries ) || empty( $entries ) ) {
					break;
				}
				foreach ( $entries as $entry ) {
					foreach ( $email_field_ids as $fid ) {
						$email = sanitize_email( (string) ( $entry[ $fid ] ?? '' ) );
						if ( '' === $email || ! is_email( $email ) ) {
							continue;
						}
						if ( isset( $seen[ $email ] ) ) {
							continue;
						}
						$seen[ $email ] = true;

						$id = $this->collect(
							array(
								'email'         => $email,
								'source'        => Contact::SOURCE_GRAVITY,
								'source_id'     => isset( $entry['id'] ) ? (int) $entry['id'] : null,
								'consent_basis' => Contact::CONSENT_LEGITIMATE_INTEREST,
								'subscribed_at' => isset( $entry['date_created'] ) ? (string) $entry['date_created'] : null,
							)
						);
						if ( $id > 0 ) {
							++$touched;
						}
					}
				}
				$offset += self::BATCH_SIZE;
			} while ( count( $entries ) === self::BATCH_SIZE );
		}

		// Deliberately NO orphan sweep. Gravity entries are form submissions (a
		// durable acquisition); trashing or deleting an entry is moderation, not
		// a de-subscription, so the captured contact remains.

		return $touched;
	}

	/**
	 * Pull customers from Easy Digital Downloads via `edd_get_customers()`.
	 * Mirrors the WooCommerce orders flow — EDD's customer record bundles
	 * email + display name so we don't need to iterate individual orders.
	 *
	 * @return int Number of contacts touched.
	 */
	public function sync_edd_customers(): int {
		if ( ! function_exists( 'edd_get_customers' ) ) {
			return 0;
		}

		$offset   = 0;
		$touched  = 0;

		do {
			$customers = edd_get_customers(
				array(
					'number'  => self::BATCH_SIZE,
					'offset'  => $offset,
					'orderby' => 'id',
					'order'   => 'ASC',
				)
			);
			if ( empty( $customers ) ) {
				break;
			}
			foreach ( $customers as $customer ) {
				$email = sanitize_email( (string) ( $customer->email ?? '' ) );
				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}
				[ $first, $last ] = $this->split_name( (string) ( $customer->name ?? '' ) );
				$id = $this->collect(
					array(
						'email'         => $email,
						'first_name'    => $first,
						'last_name'     => $last,
						'source'        => Contact::SOURCE_EDD,
						'source_id'     => isset( $customer->id ) ? (int) $customer->id : null,
						'consent_basis' => Contact::CONSENT_LEGITIMATE_INTEREST,
						'subscribed_at' => isset( $customer->date_created ) ? (string) $customer->date_created : null,
					)
				);
				if ( $id > 0 ) {
					++$touched;
				}
			}
			$offset += self::BATCH_SIZE;
		} while ( count( $customers ) === self::BATCH_SIZE );

		// Deliberately NO orphan sweep: an EDD customer who purchased is a
		// durable acquisition. Deleting the customer record (cleanup, GDPR
		// erase) is an explicit data action, not a reason for us to silently
		// drop the contact.

		return $touched;
	}

	/**
	 * Pull Jetpack Subscriptions opt-ins from the comments table. Jetpack
	 * records every blog-newsletter subscriber as a `wp_comments` row with
	 * `comment_type = 'jetpack_subscriber'`; the row is flipped to
	 * `comment_approved = 'unsubscribed'` when the recipient opts out, so
	 * filtering on `comment_approved = '1'` gives us active subscribers.
	 *
	 * Only catches subscribers stored locally. When Jetpack is connected to
	 * WordPress.com, email-only subscribers that completed double opt-in via
	 * the WP.com confirmation flow live on WP.com and aren't in this table.
	 * Pulling those would require an authenticated WP.com REST round-trip;
	 * out of scope for the local sync job.
	 *
	 * @return int Number of contacts touched.
	 */
	public function sync_jetpack_subscriptions(): int {
		// `Jetpack_Subscriptions` is defined only when Jetpack's subscriptions
		// module is active — narrower than checking for Jetpack itself, since
		// many sites have Jetpack installed for other modules with subscriptions off.
		if ( ! class_exists( '\Jetpack_Subscriptions' ) ) {
			return 0;
		}

		global $wpdb;
		$offset      = 0;
		$touched     = 0;
		$live_ids    = array();
		$live_emails = array();

		do {
			// `comment_type` value and wp_comments columns are fixed schema;
			// only LIMIT/OFFSET come from user-controlled state and are bound
			// via prepare.
			$sql = "SELECT comment_ID, comment_author, comment_author_email, comment_date_gmt
			        FROM {$wpdb->comments}
			        WHERE comment_type = 'jetpack_subscriber'
			          AND comment_approved = '1'
			        ORDER BY comment_ID ASC
			        LIMIT %d OFFSET %d";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql built immediately above with %d placeholders only; $wpdb->comments is a core table reference; LIMIT/OFFSET bound via prepare.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, self::BATCH_SIZE, $offset ), ARRAY_A );
			if ( empty( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				if ( isset( $row['comment_ID'] ) ) {
					$live_ids[] = (int) $row['comment_ID'];
				}
				$email = sanitize_email( (string) ( $row['comment_author_email'] ?? '' ) );
				if ( '' === $email || ! is_email( $email ) ) {
					continue;
				}
				$live_emails[]    = $email;
				[ $first, $last ] = $this->split_name( (string) ( $row['comment_author'] ?? '' ) );
				$id = $this->collect(
					array(
						'email'         => $email,
						'first_name'    => $first,
						'last_name'     => $last,
						'source'        => Contact::SOURCE_JETPACK_SUBSCRIPTIONS,
						'source_id'     => isset( $row['comment_ID'] ) ? (int) $row['comment_ID'] : null,
						// Jetpack subscription is an explicit "yes, email me" opt-in.
						'consent_basis' => Contact::CONSENT_EXPLICIT,
						'subscribed_at' => isset( $row['comment_date_gmt'] ) ? (string) $row['comment_date_gmt'] : null,
					)
				);
				if ( $id > 0 ) {
					++$touched;
				}
			}
			$offset += self::BATCH_SIZE;
		} while ( count( $rows ) === self::BATCH_SIZE );

		// Orphan: a Jetpack subscriber whose comment row is gone OR whose
		// comment_approved flipped from '1' (Jetpack's "unsubscribed"
		// marker) should be orphaned — Jetpack itself stopped considering
		// them an active subscriber. The email list is important here: Jetpack
		// creates a NEW comment row on re-subscribe, so a returning subscriber's
		// contact (pinned to the old row's id) would otherwise be wrongly
		// orphaned even though they're active under the new row.
		$this->orphan_stale( Contact::SOURCE_JETPACK_SUBSCRIPTIONS, $live_ids, $live_emails );

		return $touched;
	}
}
