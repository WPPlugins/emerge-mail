<?php

namespace Emerge\Campaigns;

defined( 'ABSPATH' ) || exit;

/**
 * Central bootstrap. Registers the autoloader, wires hooks, and exposes
 * lazily-constructed singletons of the main collaborators (repositories,
 * admin screens, sync jobs).
 *
 * No business logic lives here — Plugin only composes and dispatches.
 */
final class Plugin {

	public const TEXT_DOMAIN = 'emerge-mail';
	public const CAPABILITY  = 'manage_options';
	public const SYNC_HOOK   = 'emerge_mail_campaigns_sync_contacts';

	/** Companion plugin: the wp_mail() delivery wrapper we recommend. */

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function init(): void {
		$this->register_autoloader();

		require_once EMERGE_CAMPAIGNS_PATH . 'includes/class-activator.php';
		require_once EMERGE_CAMPAIGNS_PATH . 'includes/class-deactivator.php';

		add_action( 'plugins_loaded', array( $this, 'boot' ) );
	}

	/**
	 * Lightweight PSR-4-ish autoloader.
	 *
	 * Maps `Emerge\Campaigns\Sub\My_Class` to
	 * `includes/Sub/class-my-class.php` — last segment of the FQN becomes a
	 * kebab-cased filename prefixed with `class-`, intermediate segments
	 * become subdirectories. Matches the file-naming convention requested in
	 * the spec while still leaning on namespaces for resolution.
	 */
	private function register_autoloader(): void {
		spl_autoload_register(
			static function ( string $class ): void {
				$prefix = 'Emerge\\Campaigns\\';
				if ( 0 !== strpos( $class, $prefix ) ) {
					return;
				}
				$relative = substr( $class, strlen( $prefix ) );
				$parts    = explode( '\\', $relative );
				$short    = array_pop( $parts );
				$dir      = empty( $parts ) ? '' : implode( DIRECTORY_SEPARATOR, $parts ) . DIRECTORY_SEPARATOR;
				$file     = EMERGE_CAMPAIGNS_PATH . 'includes' . DIRECTORY_SEPARATOR
					. $dir
					. 'class-' . strtolower( str_replace( '_', '-', $short ) ) . '.php';
				if ( is_readable( $file ) ) {
					require_once $file;
				}
			}
		);
	}

	/**
	 * Runs on plugins_loaded after WordPress core but before admin_init.
	 * Wires admin UI, REST endpoints (Area 4), and the contact-sync schedule.
	 */
	public function boot(): void {
		$this->maybe_run_migrations();

		add_filter( 'action_scheduler_allow_async_request_runner', array( $this, 'filter_async_request_runner' ), 20 );

		( new Contacts\Contact_Sync() )->register();
		( new Templates\Template_Post_Type() )->register();
		( new Templates\Block_Patterns() )->register();
		// Campaigns send through Emerge (the platform), never wp_mail().
		( new Campaigns\Platform_Dispatcher() )->register();
		( new Contacts\Platform_Contact_Sync() )->register();
		( new Campaigns\Public_Endpoints() )->register();
		( new Analytics\Tracking_Endpoints() )->register();

		// Async bounce/complaint handling. Consumes Emerge Mail's
		// `emerge_mail_bounce_received` action when that plugin is active;
		// a no-op otherwise (the action simply never fires).
		( new Listeners\Bounce_Listener() )->register();

		// Public actions for other plugins to manage static-segment
		// membership (emerge_campaigns_add_to_segment / _remove_from_segment).
		( new Integrations\Segment_Actions() )->register();

		// Automation triggers. Each hooks a real WordPress action, not a
		// plugin-owned cron — must stay outside the is_admin() block below
		// since posts publish and users register via REST/front-end flows,
		// not just wp-admin.
		( new Automations\Post_Trigger() )->register();
		( new Automations\User_Trigger() )->register();
		( new Automations\Emerge_Automations() )->register();

		// Self-subscription form (shortcode / block / classic widget).
		// Submissions land as contacts with source = SOURCE_SUBSCRIBE.
		Subscribe\Subscribe_Renderer::register_assets();
		( new Subscribe\Subscribe_Handler() )->register();
		( new Subscribe\Subscribe_Shortcode() )->register();
		( new Subscribe\Subscribe_Block() )->register();
		Subscribe\Subscribe_Widget::register();

		if ( is_admin() ) {
			( new Admin\Admin_Menu() )->register();
			( new Admin\Template_Admin() )->register();
			( new Admin\Dashboard_Widget() )->register();
		}

		// Maintain the daily sync schedule. Prefers Action Scheduler when
		// available (ships with WooCommerce), falls back to WP-Cron.
		$this->ensure_sync_scheduled();
		$this->ensure_scheduled_campaign_sweep();
		$this->ensure_recurrence_sweep();
		$this->ensure_recovery_sweep();
	}

	/**
	 * Whether Action Scheduler may run due actions through its "Async Request"
	 * runner — a non-blocking loopback to admin-ajax.php whose caller hangs up
	 * immediately. LiteSpeed kills the PHP process once that client
	 * disconnects, which can land after wp_mail() has handed an email to the
	 * transport but before the send is recorded. So on LiteSpeed it's off by
	 * default and batches run through the WP-Cron runner instead (unaffected:
	 * wp-cron.php ignores client aborts).
	 *
	 * Action Scheduler's runner is shared by every plugin bundling it, so this
	 * applies site-wide; anything it would have run still runs via WP-Cron.
	 *
	 * @param bool $allow Action Scheduler's own decision.
	 */
	public function filter_async_request_runner( $allow ): bool {
		if ( ! $allow ) {
			return false;
		}
		/**
		 * Filters whether Action Scheduler's async request runner may be used.
		 * Return false to send every batch through WP-Cron.
		 *
		 * @param bool $allow Default: false on LiteSpeed servers, true elsewhere.
		 */
		return (bool) apply_filters( 'emerge_campaigns_allow_async_runner', ! self::is_litespeed() );
	}

	public static function is_litespeed(): bool {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		return false !== stripos( $software, 'litespeed' );
	}

	/**
	 * Re-run dbDelta when the plugin's stored DB version is older than the
	 * current code version. dbDelta is idempotent and additive, so this is
	 * safe to call on every load when versions match — but we gate it on the
	 * version comparison so the cost is paid only after an upgrade.
	 */
	private function maybe_run_migrations(): void {
		$stored = (string) get_option( Activator::DB_VERSION_OPTION, '0' );
		if ( version_compare( $stored, EMERGE_CAMPAIGNS_VERSION, '>=' ) ) {
			return;
		}
		// < 0.3.0: rename the legacy unprefixed `ec_*` tables to the
		// plugin-prefixed `emerge_campaigns_*` names. MUST run before
		// create_tables(): dbDelta would otherwise create fresh empty tables
		// under the new names, leaving the data stranded in the old ones and
		// making the RENAME fail (target already exists).
		if ( version_compare( $stored, '0.3.0', '<' ) ) {
			$this->migrate_table_prefixes();
		}
		Activator::create_tables();
		// 0.2.3 → 0.2.4: per-hour throttle replaced by per-minute throttle.
		// Drop the orphaned option so it doesn't linger in wp_options.
		if ( version_compare( $stored, '0.2.4', '<' ) ) {
			delete_option( 'emerge_mail_campaigns_per_hour_cap' );
		}
		// < 0.3.0: the templates CPT was renamed from the unprefixed
		// 'ec_template' to the plugin-prefixed Template_Post_Type::POST_TYPE.
		// Re-point existing template posts at the new post_type so they remain
		// visible and editable after the upgrade.
		if ( version_compare( $stored, '0.3.0', '<' ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-time upgrade; $wpdb->posts is core, value bound via prepare.
			$legacy_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'ec_template' ) );
			if ( ! empty( $legacy_ids ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-time upgrade; post_type rename across wp_posts, values bound via prepare.
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_type = %s WHERE post_type = %s", Templates\Template_Post_Type::POST_TYPE, 'ec_template' ) );
				foreach ( $legacy_ids as $legacy_id ) {
					clean_post_cache( (int) $legacy_id );
				}
			}
		}
		// < 0.3.2: the recurrence change-detection hash is now computed over a
		// NORMALIZED render (nonces, per-render ids, and whitespace stripped)
		// rather than the raw rendered HTML. Re-baseline every series' stored
		// hash with the new method so the algorithm change alone doesn't spawn a
		// spurious issue on the next sweep. Runs after create_tables() so the
		// column is guaranteed present.
		if ( version_compare( $stored, '0.3.2', '<' ) ) {
			global $wpdb;
			$campaigns_table = $wpdb->prefix . 'emerge_mail_campaigns';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-time upgrade; $campaigns_table is $wpdb->prefix + a hard-coded literal suffix (no user input); static query, no caching layer.
			$rows = $wpdb->get_results( "SELECT id, template_id FROM {$campaigns_table} WHERE recurring_last_hash IS NOT NULL", ARRAY_A );
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$hash = Campaigns\Campaign_Manager::compute_template_content_hash( (int) $row['template_id'] );
					if ( '' !== $hash ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time upgrade; custom plugin table.
						$wpdb->update( $campaigns_table, array( 'recurring_last_hash' => $hash ), array( 'id' => (int) $row['id'] ) );
					}
				}
			}
		}

		// < 1.5.0: audiences live in Emerge. Point every campaign that will
		// still send at an Emerge segment, drop the "new contacts when
		// unchanged" recurrence rule, and re-push every contact with its name
		// and tags.
		if ( version_compare( $stored, '1.5.0', '<' ) ) {
			self::migrate_audiences_to_emerge();
		}
		// < 1.6.0: automations run in Emerge — a "new post published" one
		// sends each run to the Emerge segment its audience maps to.
		if ( version_compare( $stored, '1.6.0', '<' ) ) {
			$repo  = new Automations\Automation_Repository();
			$local = new Segments\Segment_Repository();
			foreach ( $repo->find_many( array( 'per_page' => 500 ) ) as $automation ) {
				if ( Automations\Automation::TRIGGER_NEW_POST === $automation->trigger_type && null === $automation->platform_segment ) {
					$audience = self::emerge_audience_for( $automation->segment_id, $local );
					if ( null !== $audience ) {
						$repo->update( $automation->id, array( 'platform_segment' => $audience ) );
					}
				}
			}
		}
		// < 1.7.0: the external subscribe webhook is gone (Emerge's contacts
		// API replaces it) — drop its stored key.
		if ( version_compare( $stored, '1.7.0', '<' ) ) {
			delete_option( Subscribe\Subscribe_Handler::OPTION_API_KEY );
		}

		update_option( Activator::DB_VERSION_OPTION, EMERGE_CAMPAIGNS_VERSION, false );

		// Inline recovery sweep on every version upgrade. The recurring
		// hourly sweep would catch stranded campaigns eventually, but its
		// first tick is at least ~60s after deploy — too slow for the case
		// where the upgrade was *specifically* deployed to recover a
		// campaign whose chain died under the previous version. Running
		// recover_stranded() once here closes that window.
		( new Campaigns\Campaign_Manager() )->recover_stranded();
	}

	/**
	 * Audiences moved to Emerge (1.5.0): a campaign that will still send —
	 * a draft, a scheduled or paused one, a recurring newsletter — gets the
	 * Emerge segment its local audience becomes:
	 *  - "All contacts" → every subscribed contact in Emerge;
	 *  - a static segment → the segment of the same name (its members are
	 *    tagged with it by the contact sync);
	 *  - a rule segment on status only → all subscribed contacts; on one
	 *    source → that source's tag.
	 * Anything else is left unset — the campaign asks for a segment before
	 * it sends. Campaigns already sent keep their local history.
	 */
	private static function migrate_audiences_to_emerge(): void {
		global $wpdb;
		$campaigns = $wpdb->prefix . 'emerge_mail_campaigns';
		$segments  = new Segments\Segment_Repository();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-time upgrade; $campaigns is $wpdb->prefix + a literal suffix.
		$rows = $wpdb->get_results( "SELECT id, segment_id FROM {$campaigns} WHERE platform_segment IS NULL AND ( status IN ('draft','scheduled','paused') OR ( recurrence IS NOT NULL AND recurrence <> '' AND parent_campaign_id IS NULL ) )", ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$audience = self::emerge_audience_for( (int) $row['segment_id'], $segments );
			if ( null !== $audience ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time upgrade; custom plugin table.
				$wpdb->update( $campaigns, array( 'platform_segment' => $audience ), array( 'id' => (int) $row['id'] ) );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-time upgrade; $campaigns is $wpdb->prefix + a literal suffix.
		$wpdb->query( "UPDATE {$campaigns} SET send_new_contacts_if_unchanged = 0" );

		// Every contact goes up again, now with names and tags.
		delete_option( Contacts\Platform_Contact_Sync::OPTION_CURSOR );
	}

	/** The Emerge audience a local segment becomes, or null if ambiguous. */
	public static function emerge_audience_for( int $segment_id, Segments\Segment_Repository $segments ): ?string {
		if ( Segments\Segment::ID_ALL_CONTACTS === $segment_id ) {
			return Campaigns\Campaign::AUDIENCE_ALL;
		}
		$segment = $segments->find( $segment_id );
		if ( ! $segment ) {
			return null;
		}
		if ( $segment->is_static() ) {
			return $segment->name;
		}
		$fields = array_map( static fn( $r ) => (string) ( $r['field'] ?? '' ), $segment->rules );
		if ( array() === array_diff( $fields, array( 'status' ) ) ) {
			return Campaigns\Campaign::AUDIENCE_ALL;
		}
		if ( array( 'source' ) === array_values( array_unique( array_diff( $fields, array( 'status' ) ) ) ) ) {
			$sources = array();
			foreach ( $segment->rules as $rule ) {
				if ( 'source' === ( $rule['field'] ?? '' ) ) {
					$sources = array_merge( $sources, (array) ( $rule['value'] ?? array() ) );
				}
			}
			if ( 1 === count( $sources ) ) {
				$tag = Contacts\Platform_Contact_Sync::source_tag( (string) $sources[0] );
				return '' !== $tag ? $tag : null;
			}
		}
		return null;
	}

	/**
	 * One-time rename of the pre-0.3.0 `ec_*` tables to the plugin-prefixed
	 * `emerge_campaigns_*` names, so they can't collide with another plugin's
	 * generically-named tables under the shared site DB prefix. Each table is
	 * renamed only when the legacy name exists and the new name doesn't, so
	 * this is idempotent and a no-op on fresh installs (which create the
	 * prefixed names directly via Activator::create_tables()).
	 */
	private function migrate_table_prefixes(): void {
		global $wpdb;
		$map = array(
			'ec_contacts'               => 'emerge_mail_contacts',
			'ec_segments'               => 'emerge_mail_segments',
			'ec_segment_contacts'       => 'emerge_mail_segment_contacts',
			'ec_campaigns'              => 'emerge_mail_campaigns',
			'ec_sends'                  => 'emerge_mail_sends',
			'ec_events'                 => 'emerge_mail_events',
			'ec_recurring_unsubscribes' => 'emerge_mail_recurring_unsubscribes',
		);
		foreach ( $map as $old_suffix => $new_suffix ) {
			$old_table = $wpdb->prefix . $old_suffix;
			$new_table = $wpdb->prefix . $new_suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Existence probe; values bound via prepare.
			$old_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old_table ) ) ) === $old_table;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Existence probe; values bound via prepare.
			$new_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $new_table ) ) ) === $new_table;
			if ( $old_exists && ! $new_exists ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-time upgrade; both names are $wpdb->prefix + hard-coded suffixes, not user input.
				$wpdb->query( "RENAME TABLE `{$old_table}` TO `{$new_table}`" );
			}
		}
	}

	private function ensure_recurrence_sweep(): void {
		$hook = Campaigns\Campaign_Manager::HOOK_RECURRENCE_SWEEP;
		add_action(
			$hook,
			static function (): void {
				( new Campaigns\Campaign_Manager() )->process_recurrence_sweep();
			}
		);
		// Hourly cadence so the sweep can honor a campaign's configured
		// Send time-of-day within ~1h. See process_recurrence_sweep().
		$this->schedule_recurring( time() + MINUTE_IN_SECONDS, HOUR_IN_SECONDS, $hook );
	}

	private function ensure_recovery_sweep(): void {
		// Re-queue send batches for `sending` campaigns whose follow-up
		// Action Scheduler action died mid-flight (PHP timeout, OOM, fatal).
		// Runs every 5 minutes so a stranded chain recovers within minutes,
		// not hours. Cheap query: one `status='sending'` SELECT + an
		// AS-queue introspection per row.
		$hook = Campaigns\Campaign_Manager::HOOK_RECOVERY_SWEEP;
		add_action(
			$hook,
			static function (): void {
				( new Campaigns\Campaign_Manager() )->recover_stranded();
			}
		);
		$this->schedule_recurring( time() + MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, $hook );
	}

	private function ensure_scheduled_campaign_sweep(): void {
		// Promote due-time campaigns from scheduled → sending. Runs every
		// five minutes as a safety net for missed single-shot AS actions.
		$hook = 'emerge_mail_campaigns_promote_scheduled';
		add_action(
			$hook,
			static function (): void {
				( new Campaigns\Campaign_Manager() )->promote_due_scheduled();
			}
		);
		$this->schedule_recurring( time() + 60, 5 * MINUTE_IN_SECONDS, $hook );
	}

	private function ensure_sync_scheduled(): void {
		$this->schedule_recurring( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::SYNC_HOOK );
	}

	/**
	 * Schedule a recurring Action Scheduler action.
	 *
	 * Deferred to `action_scheduler_init` because `boot()` runs on
	 * `plugins_loaded`, which is *before* AS initializes its data store on
	 * `init`. Calling `as_*` functions early trips the
	 * `_doing_it_wrong` shim in `wp-includes/functions.php` and silently
	 * returns 0 — the schedule never lands. Under WP-CLI (and other
	 * eval-time contexts) `action_scheduler_init` may have already fired,
	 * so we run inline in that case.
	 *
	 * @param int    $first_at Unix timestamp of the first occurrence.
	 * @param int    $interval Seconds between occurrences.
	 * @param string $hook     Action hook name.
	 */
	private function schedule_recurring( int $first_at, int $interval, string $hook ): void {
		$runner = static function () use ( $first_at, $interval, $hook ): void {
			if ( as_has_scheduled_action( $hook ) ) {
				return;
			}
			as_schedule_recurring_action( $first_at, $interval, $hook, array(), 'emerge-mail' );
		};
		if ( did_action( 'action_scheduler_init' ) ) {
			$runner();
			return;
		}
		add_action( 'action_scheduler_init', $runner );
	}
}
