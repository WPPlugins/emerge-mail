<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;
use Emerge\Campaigns\Plugin;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Contacts_List_Table extends \WP_List_Table {

	private Contact_Repository $repository;

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'emerge_campaigns_contact',
				'plural'   => 'emerge_mail_contacts',
				'ajax'     => false,
			)
		);
		$this->repository = new Contact_Repository();
	}

	/**
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'            => '<input type="checkbox" />',
			'email'         => __( 'Email', 'emerge-mail' ),
			'name'          => __( 'Name', 'emerge-mail' ),
			'status'        => __( 'Status', 'emerge-mail' ),
			'source'        => __( 'Source', 'emerge-mail' ),
			'subscribed_at' => __( 'Subscribed', 'emerge-mail' ),
		);
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'email'         => array( 'email', false ),
			'status'        => array( 'status', false ),
			'source'        => array( 'source', false ),
			'subscribed_at' => array( 'subscribed_at', true ),
		);
	}

	/**
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'subscribe'   => __( 'Mark as subscribed', 'emerge-mail' ),
			'unsubscribe' => __( 'Unsubscribe', 'emerge-mail' ),
			'delete'      => __( 'Delete', 'emerge-mail' ),
		);
	}

	public function prepare_items(): void {
		$per_page = 100;
		$current  = $this->get_pagenum();

		$args = array(
			'per_page' => $per_page,
			'page'     => $current,
			'orderby'  => isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['orderby'] ) ) : 'subscribed_at', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'order'    => isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['order'] ) ) : 'desc',                // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
		if ( ! empty( $_REQUEST['status'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['status'] = sanitize_key( wp_unslash( (string) $_REQUEST['status'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} else {
			// Default view hides suppressed contacts: orphaned (origin record
			// gone — usually a deleted WP user) and hard-bounced (permanent
			// delivery failure). Select the matching status filter to see them.
			$args['status_not'] = array( Contact::STATUS_ORPHANED, Contact::STATUS_BOUNCED );
		}
		if ( ! empty( $_REQUEST['source'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['source'] = sanitize_key( wp_unslash( (string) $_REQUEST['source'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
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

	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$status_selected = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$source_selected = isset( $_REQUEST['source'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="alignleft actions">
			<label class="screen-reader-text" for="filter-by-status"><?php esc_html_e( 'Filter by status', 'emerge-mail' ); ?></label>
			<select name="status" id="filter-by-status">
				<option value=""><?php esc_html_e( 'All statuses', 'emerge-mail' ); ?></option>
				<?php foreach ( Contact::statuses() as $status ) : ?>
					<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $status_selected, $status ); ?>>
						<?php echo esc_html( ucfirst( $status ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="filter-by-source"><?php esc_html_e( 'Filter by source', 'emerge-mail' ); ?></label>
			<select name="source" id="filter-by-source">
				<option value=""><?php esc_html_e( 'All sources', 'emerge-mail' ); ?></option>
				<?php foreach ( Contact::sources() as $source ) : ?>
					<option value="<?php echo esc_attr( $source ); ?>" <?php selected( $source_selected, $source ); ?>>
						<?php echo esc_html( $this->source_label( $source ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'emerge-mail' ), '', 'filter_action', false ); ?>
		</div>
		<?php
	}

	protected function column_default( $item, $column_name ): string {
		if ( ! $item instanceof Contact ) {
			return '';
		}
		switch ( $column_name ) {
			case 'status':
				return esc_html( ucfirst( $item->status ) );
			case 'source':
				return esc_html( $this->source_label( $item->source ) );
			case 'subscribed_at':
				return esc_html( $item->subscribed_at );
			default:
				return '';
		}
	}

	protected function column_cb( $item ): string {
		return $item instanceof Contact
			? sprintf( '<input type="checkbox" name="emerge_campaigns_contact[]" value="%d" />', $item->id )
			: '';
	}

	protected function column_email( Contact $item ): string {
		$edit_url       = add_query_arg(
			array(
				'page' => Admin_Menu::PAGE_CONTACT_EDIT,
				'id'   => $item->id,
			),
			admin_url( 'admin.php' )
		);
		$unsub_url      = wp_nonce_url(
			add_query_arg(
				array(
					'page'                            => Admin_Menu::PAGE_CONTACTS,
					'emerge_campaigns_unsubscribe_id' => $item->id,
				),
				admin_url( 'admin.php' )
			),
			'emerge_campaigns_unsubscribe_' . $item->id
		);
		$delete_url     = wp_nonce_url(
			add_query_arg(
				array(
					'page'                       => Admin_Menu::PAGE_CONTACTS,
					'emerge_campaigns_delete_id' => $item->id,
				),
				admin_url( 'admin.php' )
			),
			'emerge_campaigns_delete_' . $item->id
		);
		$row_actions    = array(
			'view'        => sprintf( '<a href="%s">%s</a>', esc_url( $edit_url ), esc_html__( 'View', 'emerge-mail' ) ),
			'edit'        => sprintf( '<a href="%s">%s</a>', esc_url( $edit_url ), esc_html__( 'Edit', 'emerge-mail' ) ),
			'unsubscribe' => sprintf( '<a href="%s">%s</a>', esc_url( $unsub_url ), esc_html__( 'Unsubscribe', 'emerge-mail' ) ),
			'delete'      => sprintf( '<a href="%s" class="submitdelete" data-emerge-confirm="1">%s</a>', esc_url( $delete_url ), esc_html__( 'Delete', 'emerge-mail' ) ),
		);
		$main = sprintf(
			'<strong><a href="%s">%s</a></strong>',
			esc_url( $edit_url ),
			esc_html( $item->email )
		);
		return $main . $this->row_actions( $row_actions );
	}

	protected function column_name( Contact $item ): string {
		return esc_html( $item->display_name() );
	}

	private function source_label( string $source ): string {
		return match ( $source ) {
			Contact::SOURCE_WP_USER           => __( 'WordPress user', 'emerge-mail' ),
			Contact::SOURCE_WC_ORDER          => __( 'WooCommerce order', 'emerge-mail' ),
			Contact::SOURCE_COMMENT           => __( 'Comment / review', 'emerge-mail' ),
			Contact::SOURCE_COMMENT_CONTENT   => __( 'Comment / review text', 'emerge-mail' ),
			Contact::SOURCE_JETPACK_FEEDBACK  => __( 'Jetpack feedback', 'emerge-mail' ),
			Contact::SOURCE_JETPACK_SUBSCRIPTIONS => __( 'Jetpack subscriber', 'emerge-mail' ),
			Contact::SOURCE_MAILPOET          => __( 'MailPoet subscriber', 'emerge-mail' ),
			Contact::SOURCE_NEWSLETTER_PLUGIN => __( 'Newsletter subscriber', 'emerge-mail' ),
			Contact::SOURCE_CF7_FLAMINGO      => __( 'Contact Form 7', 'emerge-mail' ),
			Contact::SOURCE_GRAVITY           => __( 'Gravity Forms', 'emerge-mail' ),
			Contact::SOURCE_EDD               => __( 'EDD customer', 'emerge-mail' ),
			Contact::SOURCE_MANUAL            => __( 'Manual', 'emerge-mail' ),
			default                           => $source,
		};
	}

	public function no_items(): void {
		esc_html_e( 'No contacts found.', 'emerge-mail' );
	}
}
