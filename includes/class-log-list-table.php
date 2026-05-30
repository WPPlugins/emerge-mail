<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Log_List_Table extends \WP_List_Table {

	private string $type_filter = '';

	public function __construct(
		private readonly Log_Store $store,
	) {
		parent::__construct(
			array(
				'singular' => 'emerge_log_entry',
				'plural'   => 'emerge_log_entries',
				'ajax'     => false,
			)
		);
	}

	public function get_columns(): array {
		return array(
			'cb'         => '<input type="checkbox" />',
			'created_at' => __( 'Date', 'emerge-mail' ),
			'type'       => __( 'Type', 'emerge-mail' ),
			'to_email'   => __( 'Recipient', 'emerge-mail' ),
			'subject'    => __( 'Subject', 'emerge-mail' ),
		);
	}

	protected function get_sortable_columns(): array {
		return array(
			'created_at' => array( 'created_at', true ),
			'type'       => array( 'type', false ),
		);
	}

	protected function get_bulk_actions(): array {
		return array(
			'delete' => __( 'Delete', 'emerge-mail' ),
		);
	}

	public function prepare_items(): void {
		$per_page = 20;
		$page     = max( 1, (int) $this->get_pagenum() );

		$this->type_filter = isset( $_REQUEST['type'] ) // phpcs:ignore WordPress.Security.NonceVerification
			? sanitize_key( wp_unslash( (string) $_REQUEST['type'] ) ) // phpcs:ignore WordPress.Security.NonceVerification
			: '';

		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['orderby'] ) ) : 'created_at'; // phpcs:ignore WordPress.Security.NonceVerification
		$order   = isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['order'] ) ) : 'desc'; // phpcs:ignore WordPress.Security.NonceVerification

		$args = array(
			'per_page' => $per_page,
			'page'     => $page,
			'orderby'  => $orderby,
			'order'    => $order,
		);
		if ( '' !== $this->type_filter ) {
			$args['type'] = $this->type_filter;
		}

		$this->items = $this->store->find( $args );
		$total       = $this->store->count( '' !== $this->type_filter ? array( 'type' => $this->type_filter ) : array() );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);

		$columns               = $this->get_columns();
		$hidden                = array();
		$sortable              = $this->get_sortable_columns();
		$this->_column_headers = array( $columns, $hidden, $sortable );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="entry[]" value="%d" />', (int) ( $item['id'] ?? 0 ) );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_created_at( $item ): string {
		$ts = (int) ( $item['created_at'] ?? 0 );
		if ( $ts <= 0 ) {
			return '—';
		}
		return esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_type( $item ): string {
		$key  = (string) ( $item['type'] ?? '' );
		$defs = Suppression_Manager::definitions();
		$cats = Suppression_Manager::categories();

		if ( ! isset( $defs[ $key ] ) ) {
			return esc_html( $key );
		}
		$label    = (string) $defs[ $key ]['label'];
		$category = (string) ( $cats[ $defs[ $key ]['category'] ] ?? '' );

		return esc_html( $label ) . '<br><small style="color:#646970;">' . esc_html( $category ) . '</small>';
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_to_email( $item ): string {
		return esc_html( (string) ( $item['to_email'] ?? '' ) );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_subject( $item ): string {
		return esc_html( (string) ( $item['subject'] ?? '' ) );
	}

	/**
	 * @param array<string, mixed> $item
	 * @param string $column_name
	 */
	protected function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	public function no_items(): void {
		esc_html_e( 'No suppressed notifications yet.', 'emerge-mail' );
	}

	/**
	 * Type-filter dropdown above the table.
	 *
	 * @param string $which
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$cats = Suppression_Manager::categories();
		$defs = Suppression_Manager::definitions();
		?>
		<div class="alignleft actions">
			<label for="emerge-log-type-filter" class="screen-reader-text">
				<?php esc_html_e( 'Filter by type', 'emerge-mail' ); ?>
			</label>
			<select name="type" id="emerge-log-type-filter">
				<option value=""><?php esc_html_e( 'All types', 'emerge-mail' ); ?></option>
				<?php foreach ( $defs as $key => $def ) : ?>
					<?php $cat_label = (string) ( $cats[ $def['category'] ] ?? '' ); ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $this->type_filter, $key ); ?>>
						<?php echo esc_html( $cat_label . ' — ' . $def['label'] ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'emerge-mail' ), '', 'filter_action', false ); ?>
		</div>
		<?php
	}
}
