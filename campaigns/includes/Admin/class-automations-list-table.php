<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Automations\Automation;
use Emerge\Campaigns\Automations\Automation_Repository;
use Emerge\Campaigns\Templates\Template_Repository;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Automations_List_Table extends \WP_List_Table {

	private Automation_Repository $repository;
	private Template_Repository $templates;

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'emerge_campaigns_automation',
				'plural'   => 'emerge_mail_automations',
				'ajax'     => false,
			)
		);
		$this->repository = new Automation_Repository();
		$this->templates  = new Template_Repository();
	}

	/**
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'name'        => __( 'Name', 'emerge-mail' ),
			'trigger'     => __( 'Trigger', 'emerge-mail' ),
			'template'    => __( 'Template', 'emerge-mail' ),
			'audience'    => __( 'Audience', 'emerge-mail' ),
			'status'      => __( 'Status', 'emerge-mail' ),
			'last_run'    => __( 'Last run', 'emerge-mail' ),
		);
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'name'     => array( 'name', false ),
			'status'   => array( 'status', false ),
			'last_run' => array( 'last_triggered_at', false ),
		);
	}

	public function prepare_items(): void {
		$per_page = 100;
		$current  = $this->get_pagenum();

		$args = array(
			'per_page' => $per_page,
			'page'     => $current,
			'orderby'  => isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['orderby'] ) ) : 'created_at', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'order'    => isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['order'] ) ) : 'desc',            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
		if ( ! empty( $_REQUEST['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['search'] = sanitize_text_field( wp_unslash( (string) $_REQUEST['s'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		$this->items = $this->repository->find_many( $args );
		$total       = $this->repository->count( $args );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
	}

	protected function column_default( $item, $column_name ): string {
		if ( ! $item instanceof Automation ) {
			return '';
		}
		switch ( $column_name ) {
			case 'trigger':
				return esc_html( self::trigger_label( $item->trigger_type ) );
			case 'template':
				$template = $this->templates->find( $item->template_id );
				return $template ? esc_html( $template->name ) : esc_html__( '(deleted template)', 'emerge-mail' );
			case 'audience':
				if ( Automation::TRIGGER_NEW_USER === $item->trigger_type ) {
					return esc_html__( 'Self — the user who just registered', 'emerge-mail' );
				}
				if ( null === $item->platform_segment ) {
					return esc_html__( 'Choose an Emerge segment', 'emerge-mail' );
				}
				if ( \Emerge\Campaigns\Campaigns\Campaign::AUDIENCE_ALL === $item->platform_segment ) {
					return esc_html__( 'All subscribed contacts', 'emerge-mail' );
				}
				// An Emerge segment by id (or by name, carried over).
				$platform = \Emerge_Mail\Plugin::instance()->platform();
				$segments = $platform ? $platform->segments() : array();
				foreach ( is_array( $segments ) ? $segments : array() as $seg ) {
					if ( in_array( $item->platform_segment, array( (string) ( $seg['id'] ?? '' ), (string) ( $seg['name'] ?? '' ) ), true ) ) {
						return esc_html( (string) $seg['name'] );
					}
				}
				return esc_html( $item->platform_segment );
			case 'status':
				return $item->is_active() ? esc_html__( 'Active', 'emerge-mail' ) : esc_html__( 'Paused', 'emerge-mail' );
			case 'last_run':
				// Signups enroll in the Emerge automation one by one — not
				// counted as runs here (its own stats are on its edit screen).
				if ( Automation::TRIGGER_NEW_USER === $item->trigger_type ) {
					return '—';
				}
				return $item->last_triggered_at
					/* translators: 1: last-run timestamp, 2: total run count. */
					? esc_html( sprintf( __( '%1$s (%2$d total)', 'emerge-mail' ), $item->last_triggered_at, $item->run_count ) )
					: esc_html__( 'Never', 'emerge-mail' );
			default:
				return '';
		}
	}

	protected function column_name( Automation $item ): string {
		$edit_url = add_query_arg(
			array(
				'page' => Admin_Menu::PAGE_AUTOMATION_EDIT,
				'id'   => $item->id,
			),
			admin_url( 'admin.php' )
		);
		$toggle_url = wp_nonce_url(
			add_query_arg(
				array(
					'page'                                   => Admin_Menu::PAGE_AUTOMATIONS,
					'emerge_campaigns_toggle_automation_id'   => $item->id,
				),
				admin_url( 'admin.php' )
			),
			'emerge_campaigns_toggle_automation_' . $item->id
		);
		$del_url = wp_nonce_url(
			add_query_arg(
				array(
					'page'                                  => Admin_Menu::PAGE_AUTOMATIONS,
					'emerge_campaigns_delete_automation_id'  => $item->id,
				),
				admin_url( 'admin.php' )
			),
			'emerge_campaigns_delete_automation_' . $item->id
		);

		$actions = array(
			'edit'   => sprintf( '<a href="%s">%s</a>', esc_url( $edit_url ), esc_html__( 'Edit', 'emerge-mail' ) ),
			'toggle' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( $toggle_url ),
				$item->is_active() ? esc_html__( 'Pause', 'emerge-mail' ) : esc_html__( 'Activate', 'emerge-mail' )
			),
			'delete' => sprintf( '<a href="%s" class="submitdelete" data-emerge-confirm="1">%s</a>', esc_url( $del_url ), esc_html__( 'Delete', 'emerge-mail' ) ),
		);
		$main = sprintf( '<strong><a href="%s">%s</a></strong>', esc_url( $edit_url ), esc_html( $item->name ) );
		return $main . $this->row_actions( $actions );
	}

	public function no_items(): void {
		esc_html_e( 'No automations yet.', 'emerge-mail' );
	}

	private static function trigger_label( string $trigger_type ): string {
		switch ( $trigger_type ) {
			case Automation::TRIGGER_NEW_USER:
				return __( 'New user registered', 'emerge-mail' );
			case Automation::TRIGGER_NEW_POST:
			default:
				return __( 'New post published', 'emerge-mail' );
		}
	}
}
