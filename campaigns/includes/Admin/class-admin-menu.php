<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Campaigns\Campaign;
use Emerge\Campaigns\Campaigns\Campaign_Repository;
use Emerge\Campaigns\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Campaigns screens under Emerge Mail's menu, wires
 * action-handlers (add/edit/delete contacts, automations, campaigns) onto admin_init,
 * enqueues CSS/JS only on plugin screens, and renders sub-page bodies by
 * delegating to the appropriate Edit_Screen / List_Table.
 */
class Admin_Menu {

	/**
	 * Headers for a campaign or automation test send. It goes out like the
	 * real email: from the sender's address with this name, replies to the
	 * campaign's own address (the "Reply-to email" field) when set.
	 *
	 * @return array<int, string>
	 */
	public static function test_send_headers( string $from_name, string $reply_to ): array {
		$headers   = array( 'Content-Type: text/html; charset=UTF-8' );
		$name      = '' !== $from_name ? $from_name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$headers[] = sprintf( 'From: %s <%s>', $name, (string) get_option( 'admin_email' ) );
		if ( '' !== $reply_to && is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}
		return $headers;
	}


	public const PAGE_CONTACTS      = 'emerge-campaigns';
	public const PAGE_CONTACT_EDIT  = 'emerge-campaigns-contact';
	public const PAGE_AUTOMATIONS      = 'emerge-campaigns-automations';
	public const PAGE_AUTOMATION_EDIT  = 'emerge-campaigns-automation';
	// Broadcasts (one-time) keeps the original slug so existing bookmarks,
	// action URLs, and nonces continue to resolve. Newsletters (recurring) is
	// a sibling list over the same data; both feed the shared edit screen.
	public const PAGE_CAMPAIGNS         = 'emerge-campaigns-campaigns';
	public const PAGE_NEWSLETTERS       = 'emerge-campaigns-newsletters';
	public const PAGE_NEWSLETTER_ISSUES = 'emerge-campaigns-newsletter-issues';
	public const PAGE_CAMPAIGN_EDIT     = 'emerge-campaigns-campaign';
	// Former Segments screens — old links redirect to Contacts.
	private const PAGE_SEGMENTS     = 'emerge-campaigns-segments';
	private const PAGE_SEGMENT_EDIT = 'emerge-campaigns-segment';
	// The former Settings page — its sections now render on Emerge Mail's
	// Settings page (old URLs redirect there).
	public const PAGE_SETTINGS      = 'emerge-campaigns-settings';
	/** Every Campaigns screen lives under Emerge Mail's menu. */
	public const PARENT             = 'emerge-mail';
	/** Emerge Mail's Settings page, which carries the Campaigns settings too. */
	// Emerge Mail's Settings page — its top-level page since 2.3.0.
	public const SETTINGS_PAGE      = 'emerge-mail';

	private Contact_Edit_Screen $contact_screen;
	private Automation_Edit_Screen $automation_screen;
	private Campaign_Edit_Screen $campaign_screen;
	private Settings_Screen $settings_screen;

	public function __construct() {
		$this->contact_screen    = new Contact_Edit_Screen();
		$this->automation_screen = new Automation_Edit_Screen();
		$this->campaign_screen   = new Campaign_Edit_Screen();
		$this->settings_screen   = new Settings_Screen();
	}

	public function register(): void {
		// Under Emerge Mail's menu; sidebar order = registration order across
		// admin_menu priorities:
		//   p9  (Emerge Mail):          Emerge Mail, Senders
		//   p10 (this class):           Contacts
		//   p10 (Template_Admin):       Templates
		//   p12 (this class):           Automation
		//   p15 (this class):           Campaigns
		//   p18 (Emerge Mail):          Activity Log, Settings
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_menu', array( $this, 'register_automation_submenu' ), 12 );
		add_action( 'admin_menu', array( $this, 'register_campaigns_submenu' ), 15 );
		add_action( 'admin_menu', array( $this, 'register_old_settings_redirect' ) );
		add_action( 'emerge_mail_settings_sections', array( $this->settings_screen, 'render_sections' ) );
		add_action( 'admin_init', array( $this->contact_screen, 'handle_actions' ) );
		add_action( 'admin_init', array( $this->automation_screen, 'handle_actions' ) );
		add_action( 'admin_init', array( $this->campaign_screen, 'handle_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'platform_notice' ) );
		// Keep Emerge Mail's top-level menu highlighted, and the
		// appropriate sibling submenu marked current, when on a hidden edit
		// page (Contacts > Add new etc.).
		add_filter( 'parent_file', array( $this, 'parent_file_for_edit_screens' ) );
		add_filter( 'submenu_file', array( $this, 'submenu_file_for_edit_screens' ) );
	}

	public function register_menu(): void {
		add_submenu_page(
			self::PARENT,
			__( 'Contacts', 'emerge-mail' ),
			__( 'Contacts', 'emerge-mail' ),
			Plugin::CAPABILITY,
			self::PAGE_CONTACTS,
			array( $this, 'render_contacts' )
		);

		// Edit screens — registered with a null parent so they stay out of
		// the sidebar entirely while remaining addressable via direct URLs.
		// (Using `add_submenu_page( PAGE_CONTACTS, ... )` + remove_submenu_page
		// breaks WP's hookname lookup in wp-admin/admin.php, producing a
		// "Sorry, you are not allowed to access this page." error on the
		// resulting URLs.)
		$hidden = array(
			self::PAGE_CONTACT_EDIT       => array( __( 'Edit contact', 'emerge-mail' ), 'render_contact_edit' ),
			self::PAGE_AUTOMATION_EDIT    => array( __( 'Edit automation', 'emerge-mail' ), 'render_automation_edit' ),
			self::PAGE_CAMPAIGN_EDIT      => array( __( 'Edit campaign', 'emerge-mail' ), 'render_campaign_edit' ),
			self::PAGE_NEWSLETTER_ISSUES  => array( __( 'Newsletter issues', 'emerge-mail' ), 'render_newsletter_issues' ),
		);
		foreach ( $hidden as $slug => [ $title, $render ] ) {
			$hook = add_submenu_page( null, $title, $title, Plugin::CAPABILITY, $slug, array( $this, $render ) );
			if ( $hook ) {
				// Hidden pages get no <title> from the menu; give each its own.
				add_action(
					'load-' . $hook,
					static function () use ( $title ): void {
						$GLOBALS['title'] = $title; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The admin page title global.
					}
				);
			}
		}
	}

	/**
	 * Force Emerge Mail's top-level menu to stay highlighted when on
	 * one of the hidden edit pages.
	 */
	public function parent_file_for_edit_screens( string $parent_file ): string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( in_array( $page, array( self::PAGE_CONTACT_EDIT, self::PAGE_AUTOMATION_EDIT, self::PAGE_CAMPAIGN_EDIT, self::PAGE_NEWSLETTERS, self::PAGE_NEWSLETTER_ISSUES ), true ) ) {
			return self::PARENT;
		}
		return $parent_file;
	}

	/**
	 * Mark the corresponding sibling submenu (Contacts / Automation / Campaigns)
	 * as current when on one of the hidden edit pages.
	 */
	public function submenu_file_for_edit_screens( ?string $submenu_file ): ?string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return match ( $page ) {
			self::PAGE_CONTACT_EDIT       => self::PAGE_CONTACTS,
			self::PAGE_AUTOMATION_EDIT    => self::PAGE_AUTOMATIONS,
			self::PAGE_CAMPAIGN_EDIT      => self::PAGE_CAMPAIGNS,
			self::PAGE_NEWSLETTERS        => self::PAGE_CAMPAIGNS,
			self::PAGE_NEWSLETTER_ISSUES  => self::PAGE_CAMPAIGNS,
			default                       => $submenu_file,
		};
	}

	/**
	 * Adds the Automation submenu at admin_menu priority 12 — strictly between
	 * Templates (Template_Admin, implicit priority 10) and Broadcasts/
	 * Newsletters (priority 15) — so it lands right after Templates in the
	 * sidebar.
	 */
	public function register_automation_submenu(): void {
		add_submenu_page(
			self::PARENT,
			__( 'Automation', 'emerge-mail' ),
			__( 'Automation', 'emerge-mail' ),
			Plugin::CAPABILITY,
			self::PAGE_AUTOMATIONS,
			array( $this, 'render_automations' )
		);
	}

	/**
	 * Adds the Campaigns submenu at admin_menu priority 15, after Templates
	 * (Template_Admin, priority 10). One screen, two tabs — One-time and
	 * Recurring (newsletters) — both feeding the same edit screen.
	 */
	public function register_campaigns_submenu(): void {
		add_submenu_page(
			self::PARENT,
			__( 'Campaigns', 'emerge-mail' ),
			__( 'Campaigns', 'emerge-mail' ),
			Plugin::CAPABILITY,
			self::PAGE_CAMPAIGNS,
			array( $this, 'render_broadcasts' )
		);
		// The Recurring tab under its own slug, so Newsletters links and the
		// list's row actions keep landing there.
		$hook = add_submenu_page(
			null,
			__( 'Campaigns', 'emerge-mail' ),
			__( 'Campaigns', 'emerge-mail' ),
			Plugin::CAPABILITY,
			self::PAGE_NEWSLETTERS,
			array( $this, 'render_newsletters' )
		);
		if ( $hook ) {
			// Hidden pages get no <title> from the menu; give this one its own.
			add_action(
				'load-' . $hook,
				static function (): void {
					$GLOBALS['title'] = __( 'Campaigns', 'emerge-mail' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The admin page title global.
				}
			);
		}
	}

	/**
	 * Retired screens: the Campaigns settings (now on Emerge Mail's Settings
	 * page) and Segments (now tags on Emerge contacts). Each old slug stays
	 * registered as a hidden page (WordPress refuses unregistered pages before
	 * any hook can redirect) and redirects on load — before output — so old
	 * links and bookmarks keep working.
	 */
	public function register_old_settings_redirect(): void {
		$redirects = array(
			self::PAGE_SETTINGS     => admin_url( 'admin.php?page=' . self::SETTINGS_PAGE . '#campaigns-settings' ),
			// Segments are tags on Emerge contacts now.
			self::PAGE_SEGMENTS     => admin_url( 'admin.php?page=' . self::PAGE_CONTACTS ),
			self::PAGE_SEGMENT_EDIT => admin_url( 'admin.php?page=' . self::PAGE_CONTACTS ),
		);
		foreach ( $redirects as $slug => $target ) {
			$hook = add_submenu_page( null, __( 'Settings', 'emerge-mail' ), __( 'Settings', 'emerge-mail' ), Plugin::CAPABILITY, $slug, '__return_null' );
			if ( $hook ) {
				add_action(
					'load-' . $hook,
					static function () use ( $target ): void {
						wp_safe_redirect( $target );
						exit;
					}
				);
			}
		}
	}

	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! $this->is_emerge_screen( $hook_suffix ) ) {
			return;
		}
		// Cache-bust on the file's own mtime rather than the plugin version —
		// admin.css/admin.js get edited far more often than the version number
		// changes, and a stale browser-cached copy silently no-ops JS-driven
		// UI (no console error, just nothing happens) until the query string
		// changes. Falls back to the plugin version if the file is somehow
		// unreadable.
		$css_path = EMERGE_CAMPAIGNS_PATH . 'assets/css/admin.css';
		$js_path  = EMERGE_CAMPAIGNS_PATH . 'assets/js/admin.js';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : EMERGE_CAMPAIGNS_VERSION;
		$js_ver   = file_exists( $js_path ) ? (string) filemtime( $js_path ) : EMERGE_CAMPAIGNS_VERSION;

		wp_enqueue_style(
			'emerge-campaigns-admin',
			EMERGE_CAMPAIGNS_URL . 'assets/css/admin.css',
			array(),
			$css_ver
		);
		wp_enqueue_script(
			'emerge-campaigns-admin',
			EMERGE_CAMPAIGNS_URL . 'assets/js/admin.js',
			array( 'wp-i18n' ),
			$js_ver,
			true
		);
		wp_set_script_translations( 'emerge-campaigns-admin', Plugin::TEXT_DOMAIN );
		wp_localize_script(
			'emerge-campaigns-admin',
			'emergeCampaignsAdmin',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'confirmDelete' => __( 'Delete this item? This cannot be undone.', 'emerge-mail' ),
			)
		);
	}

	/**
	 * Why a campaign was paused by the dispatcher (no Emerge connection, no
	 * sender, sending paused on Emerge) — on the Campaigns screens and the
	 * Dashboard until a campaign sends again.
	 */
	public function platform_notice(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		$message = get_transient( \Emerge\Campaigns\Campaigns\Platform_Dispatcher::NOTICE_TRANSIENT );
		$screen  = get_current_screen();
		if ( ! $message || ! $screen || ! ( 'dashboard' === $screen->id || $this->is_emerge_screen( $screen->id ) ) ) {
			return;
		}
		printf( '<div class="notice notice-warning"><p><strong>%s</strong> %s</p></div>', esc_html__( 'Campaigns:', 'emerge-mail' ), esc_html( (string) $message ) );
	}

	public function render_contacts(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		// Opportunistic auto-sync. Throttled to once per hour inside
		// Contact_Sync so heavy admin browsing doesn't re-import on every
		// page view. The daily WP-Cron / Action Scheduler job is the primary
		// refresh path; this just keeps the list reasonably fresh.
		( new \Emerge\Campaigns\Contacts\Contact_Sync() )->maybe_run_on_page_load();

		$sync_url = wp_nonce_url(
			add_query_arg(
				array(
					'page'                     => self::PAGE_CONTACTS,
					'emerge_campaigns_sync_now' => '1',
				),
				admin_url( 'admin.php' )
			),
			'emerge_campaigns_sync_now'
		);

		// Connected: Emerge holds the contacts; show its list, read-only.
		$platform = \Emerge_Mail\Plugin::instance()->platform();
		if ( $platform && $platform->is_linked() ) {
			$this->maybe_render_notice();
			Emerge_Contacts_View::render( $platform, $sync_url );
			return;
		}

		$list_table = new Contacts_List_Table();
		$list_table->prepare_items();

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Contacts', 'emerge-mail' ) . '</h1>';
		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::PAGE_CONTACT_EDIT ) ),
			esc_html__( 'Add new', 'emerge-mail' )
		);
		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url( $sync_url ),
			esc_html__( 'Sync now', 'emerge-mail' )
		);
		echo '<hr class="wp-header-end" />';
		$this->maybe_render_notice();
		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( self::PAGE_CONTACTS ) );
		$list_table->search_box( __( 'Search contacts', 'emerge-mail' ), 'emerge-contact' );
		$list_table->display();
		echo '</form>';
		echo '</div>';
	}

	public function render_contact_edit(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		$this->maybe_render_notice();
		$this->contact_screen->render();
	}

	public function render_automations(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		$list_table = new Automations_List_Table();
		$list_table->prepare_items();

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Automation', 'emerge-mail' ) . '</h1>';
		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::PAGE_AUTOMATION_EDIT ) ),
			esc_html__( 'Add new', 'emerge-mail' )
		);
		echo '<hr class="wp-header-end" />';
		$this->maybe_render_notice();
		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( self::PAGE_AUTOMATIONS ) );
		$list_table->search_box( __( 'Search automations', 'emerge-mail' ), 'emerge-automation' );
		$list_table->display();
		echo '</form>';
		echo '</div>';
	}

	public function render_automation_edit(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		$this->maybe_render_notice();
		$this->automation_screen->render();
	}

	public function render_broadcasts(): void {
		$this->render_campaign_list( Campaign::TYPE_BROADCAST );
	}

	public function render_newsletters(): void {
		$this->render_campaign_list( Campaign::TYPE_NEWSLETTER );
	}

	/**
	 * The Campaigns screen: tabs for one-time campaigns and recurring ones
	 * (newsletters). The "Add" buttons carry &type so the edit screen opens
	 * in the right mode.
	 */
	private function render_campaign_list( string $type ): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		$list_page  = Campaign::TYPE_NEWSLETTER === $type ? self::PAGE_NEWSLETTERS : self::PAGE_CAMPAIGNS;
		$list_table = new Campaigns_List_Table( $type );
		$list_table->prepare_items();

		$tabs = array(
			'broadcast'  => array( __( 'One-time', 'emerge-mail' ), admin_url( 'admin.php?page=' . self::PAGE_CAMPAIGNS ) ),
			'newsletter' => array( __( 'Recurring', 'emerge-mail' ), admin_url( 'admin.php?page=' . self::PAGE_NEWSLETTERS ) ),
		);
		$current = $type;

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Campaigns', 'emerge-mail' ) . '</h1>';
		printf(
			' <a href="%s" class="page-title-action">%s</a> <a href="%s" class="page-title-action">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . self::PAGE_CAMPAIGN_EDIT . '&type=' . Campaign::TYPE_BROADCAST ) ),
			esc_html__( 'Add one-time', 'emerge-mail' ),
			esc_url( admin_url( 'admin.php?page=' . self::PAGE_CAMPAIGN_EDIT . '&type=' . Campaign::TYPE_NEWSLETTER ) ),
			esc_html__( 'Add recurring', 'emerge-mail' )
		);
		echo '<hr class="wp-header-end" />';
		$this->maybe_render_notice();
		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( $tabs as $key => [ $label, $url ] ) {
			$links[] = sprintf( '<li><a href="%s"%s>%s</a>', esc_url( $url ), $key === $current ? ' class="current" aria-current="page"' : '', esc_html( $label ) );
		}
		echo implode( ' |</li> ', $links ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each link escaped above.
		echo '</ul>';
		echo '<form method="get" style="clear:both;">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( $list_page ) );
		$list_table->search_box( __( 'Search campaigns', 'emerge-mail' ), 'emerge-campaign' );
		$list_table->display();
		echo '</form>';
		echo '</div>';
	}

	public function render_campaign_edit(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		$this->maybe_render_notice();
		$this->campaign_screen->render();
	}

	/**
	 * Read-only Issues log for one newsletter (parent + every child send),
	 * reached via the "Issues" row action on the Newsletters list.
	 */
	public function render_newsletter_issues(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		$parent_id = isset( $_GET['newsletter'] ) ? absint( wp_unslash( (string) $_GET['newsletter'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$newsletter = $parent_id > 0 ? ( new Campaign_Repository() )->find( $parent_id ) : null;

		echo '<div class="wrap">';
		if ( ! $newsletter || ! $newsletter->is_newsletter() ) {
			echo '<h1>' . esc_html__( 'Newsletter issues', 'emerge-mail' ) . '</h1>';
			echo '<p>' . esc_html__( 'Newsletter not found.', 'emerge-mail' ) . '</p>';
			printf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::PAGE_NEWSLETTERS ) ),
				esc_html__( '← Back to Campaigns', 'emerge-mail' )
			);
			echo '</div>';
			return;
		}

		$list_table = new Newsletter_Issues_List_Table( $parent_id );
		$list_table->prepare_items();

		printf(
			'<h1 class="wp-heading-inline">%s</h1>',
			esc_html(
				sprintf(
					/* translators: %s: newsletter name. */
					__( 'Issues — %s', 'emerge-mail' ),
					$newsletter->name
				)
			)
		);
		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url(
				add_query_arg(
					array(
						'page' => self::PAGE_CAMPAIGN_EDIT,
						'id'   => $parent_id,
					),
					admin_url( 'admin.php' )
				)
			),
			esc_html__( 'Edit newsletter', 'emerge-mail' )
		);
		echo '<hr class="wp-header-end" />';
		$this->maybe_render_notice();
		echo '<p class="description">' . esc_html__( 'Every send in this series — the original and each recurring issue. Sent issues are an immutable log.', 'emerge-mail' ) . '</p>';
		$list_table->display();
		echo '</div>';
	}

	private function maybe_render_notice(): void {
		foreach ( array( 'emerge_campaigns_success', 'emerge_campaigns_error' ) as $key ) {
			$msg = get_transient( $key );
			if ( ! $msg ) {
				continue;
			}
			delete_transient( $key );
			$class = str_contains( $key, 'error' ) ? 'notice-error' : 'notice-success';
			printf(
				'<div class="notice %s is-dismissible"><p>%s</p></div>',
				esc_attr( $class ),
				esc_html( (string) $msg )
			);
		}
	}

	/**
	 * WordPress names a submenu screen after its top-level menu's *title*
	 * ("Emerge Mail" → emerge-mail_page_<slug>), so read the prefix WordPress
	 * actually registered rather than hard-coding it.
	 */
	private static function hook_prefix(): string {
		global $admin_page_hooks;
		return ( $admin_page_hooks[ self::PARENT ] ?? 'emerge-mail' ) . '_page_';
	}

	private function is_emerge_screen( string $hook_suffix ): bool {
		return in_array(
			$hook_suffix,
			array(
				self::hook_prefix() . self::PAGE_CONTACTS,
				self::hook_prefix() . self::PAGE_AUTOMATIONS,
				self::hook_prefix() . self::PAGE_CAMPAIGNS,
				self::hook_prefix() . self::PAGE_NEWSLETTERS,
				'toplevel_page_' . self::SETTINGS_PAGE,
				'admin_page_' . self::PAGE_CONTACT_EDIT,
				'admin_page_' . self::PAGE_AUTOMATION_EDIT,
				'admin_page_' . self::PAGE_CAMPAIGN_EDIT,
				'admin_page_' . self::PAGE_NEWSLETTER_ISSUES,
			),
			true
		);
	}
}
