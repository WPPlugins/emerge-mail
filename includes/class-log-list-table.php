<?php

namespace Emerge_Mail;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Log_List_Table extends \WP_List_Table {

	private string $type_filter     = '';
	private string $severity_filter = '';
	private string $provider_filter = '';
	private string $search          = '';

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
			'cb'            => '<input type="checkbox" />',
			'created_at'    => __( 'Date', 'emerge-mail' ),
			'severity'      => __( 'Severity', 'emerge-mail' ),
			'type'          => __( 'Type', 'emerge-mail' ),
			'provider'      => __( 'Provider', 'emerge-mail' ),
			'mailbox_email' => __( 'Mailbox', 'emerge-mail' ),
			'from_email'    => __( 'From', 'emerge-mail' ),
			'to_email'      => __( 'Recipient', 'emerge-mail' ),
			'subject'       => __( 'Subject', 'emerge-mail' ),
		);
	}

	protected function get_sortable_columns(): array {
		return array(
			'created_at' => array( 'created_at', true ),
			'severity'   => array( 'severity', false ),
			'type'       => array( 'type', false ),
			'provider'   => array( 'provider', false ),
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
			? sanitize_text_field( wp_unslash( (string) $_REQUEST['type'] ) ) // phpcs:ignore WordPress.Security.NonceVerification
			: '';
		$this->severity_filter = isset( $_REQUEST['severity'] ) // phpcs:ignore WordPress.Security.NonceVerification
			? sanitize_key( wp_unslash( (string) $_REQUEST['severity'] ) ) // phpcs:ignore WordPress.Security.NonceVerification
			: '';
		$this->provider_filter = isset( $_REQUEST['provider'] ) // phpcs:ignore WordPress.Security.NonceVerification
			? sanitize_key( wp_unslash( (string) $_REQUEST['provider'] ) ) // phpcs:ignore WordPress.Security.NonceVerification
			: '';
		$this->search = isset( $_REQUEST['s'] ) // phpcs:ignore WordPress.Security.NonceVerification
			? sanitize_text_field( wp_unslash( (string) $_REQUEST['s'] ) ) // phpcs:ignore WordPress.Security.NonceVerification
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
		if ( '' !== $this->severity_filter ) {
			$args['severity'] = $this->severity_filter;
		}
		if ( '' !== $this->provider_filter ) {
			$args['provider'] = $this->provider_filter;
		}
		if ( '' !== $this->search ) {
			$args['search'] = $this->search;
		}

		$this->items = $this->store->find( $args );
		$total       = $this->store->count( $this->count_args() );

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
	 * @return array{type?: string, severity?: string, provider?: string, search?: string}
	 */
	private function count_args(): array {
		$args = array();
		if ( '' !== $this->type_filter ) {
			$args['type'] = $this->type_filter;
		}
		if ( '' !== $this->severity_filter ) {
			$args['severity'] = $this->severity_filter;
		}
		if ( '' !== $this->provider_filter ) {
			$args['provider'] = $this->provider_filter;
		}
		if ( '' !== $this->search ) {
			$args['search'] = $this->search;
		}
		return $args;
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
	protected function column_severity( $item ): string {
		$sev = (string) ( $item['severity'] ?? Log_Store::SEVERITY_INFO );
		$colors = array(
			Log_Store::SEVERITY_INFO    => '#646970',
			Log_Store::SEVERITY_WARNING => '#996800',
			Log_Store::SEVERITY_ERROR   => '#d63638',
		);
		$labels = array(
			Log_Store::SEVERITY_INFO    => __( 'Info', 'emerge-mail' ),
			Log_Store::SEVERITY_WARNING => __( 'Warning', 'emerge-mail' ),
			Log_Store::SEVERITY_ERROR   => __( 'Error', 'emerge-mail' ),
		);
		$color = $colors[ $sev ] ?? '#646970';
		$label = $labels[ $sev ] ?? ucfirst( $sev );
		return sprintf(
			'<span style="color:%s;font-weight:500;">%s</span>',
			esc_attr( $color ),
			esc_html( $label )
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_type( $item ): string {
		$key   = (string) ( $item['type'] ?? '' );
		$catalog = self::type_catalog();

		if ( ! isset( $catalog[ $key ] ) ) {
			return esc_html( $key );
		}
		$label    = (string) $catalog[ $key ]['label'];
		$category = (string) $catalog[ $key ]['category_label'];

		return esc_html( $label ) . '<br><small style="color:#646970;">' . esc_html( $category ) . '</small>';
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_provider( $item ): string {
		$slug = (string) ( $item['provider'] ?? '' );
		if ( '' === $slug ) {
			return '<span style="color:#646970;">—</span>';
		}
		return esc_html( \Emerge_Mail\Providers\Provider_Factory::display_name( $slug ) );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_mailbox_email( $item ): string {
		return $this->truncatable( (string) ( $item['mailbox_email'] ?? '' ) );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_from_email( $item ): string {
		return $this->truncatable( (string) ( $item['from_email'] ?? '' ) );
	}

	/**
	 * Render a value that the column CSS truncates to a single line, with a
	 * title attribute so the full (clipped) string is available on hover.
	 */
	private function truncatable( string $val ): string {
		if ( '' === $val ) {
			return '<span style="color:#646970;">—</span>';
		}
		return sprintf( '<span title="%s">%s</span>', esc_attr( $val ), esc_html( $val ) );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	protected function column_to_email( $item ): string {
		$val = (string) ( $item['to_email'] ?? '' );
		$out = '' === $val ? '<span style="color:#646970;">—</span>' : esc_html( $val );

		// On a synthetic "repeated soft → hard" promotion, offer a one-click
		// reset: it removes the promotion and the soft-bounce streak behind it,
		// lifting suppression for an address wrongly judged dead.
		if ( Send_Event_Types::BOUNCE_HARD_REPEATED_SOFT === (string) ( $item['type'] ?? '' ) && '' !== $val ) {
			$id  = (int) ( $item['id'] ?? 0 );
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'page'               => Admin::PAGE_SLUG_LOG,
						'emerge_mail_unmark' => $id,
					),
					admin_url( 'admin.php' )
				),
				'emerge_mail_unmark_' . $id
			);
			$out .= $this->row_actions(
				array(
					'unmark' => sprintf(
						'<a href="%s" title="%s">%s</a>',
						esc_url( $url ),
						esc_attr__( 'Remove this promotion and reset the soft-bounce count so sending to this address is allowed again', 'emerge-mail' ),
						esc_html__( 'Un-mark', 'emerge-mail' )
					),
				),
				true
			);
		}

		return $out;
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
		esc_html_e( 'No events logged yet.', 'emerge-mail' );
	}

	/**
	 * Type-filter dropdown above the table. Pulls from both the suppression
	 * catalog and the send-side catalog so users can scope to bounces,
	 * provider errors, or any individual type.
	 *
	 * @param string $which
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$catalog = self::type_catalog();
		?>
		<div class="alignleft actions">
			<label for="emerge-log-severity-filter" class="screen-reader-text">
				<?php esc_html_e( 'Filter by severity', 'emerge-mail' ); ?>
			</label>
			<select name="severity" id="emerge-log-severity-filter">
				<option value=""><?php esc_html_e( 'All severities', 'emerge-mail' ); ?></option>
				<?php foreach ( array( Log_Store::SEVERITY_INFO, Log_Store::SEVERITY_WARNING, Log_Store::SEVERITY_ERROR ) as $sev ) : ?>
					<option value="<?php echo esc_attr( $sev ); ?>" <?php selected( $this->severity_filter, $sev ); ?>>
						<?php echo esc_html( ucfirst( $sev ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<label for="emerge-log-type-filter" class="screen-reader-text">
				<?php esc_html_e( 'Filter by type', 'emerge-mail' ); ?>
			</label>
			<select name="type" id="emerge-log-type-filter">
				<option value=""><?php esc_html_e( 'All types', 'emerge-mail' ); ?></option>
				<option value="suppression." <?php selected( $this->type_filter, 'suppression.' ); ?>>
					<?php esc_html_e( '— All suppressions', 'emerge-mail' ); ?>
				</option>
				<option value="send.error." <?php selected( $this->type_filter, 'send.error.' ); ?>>
					<?php esc_html_e( '— All send errors', 'emerge-mail' ); ?>
				</option>
				<option value="send.bounce." <?php selected( $this->type_filter, 'send.bounce.' ); ?>>
					<?php esc_html_e( '— All bounces', 'emerge-mail' ); ?>
				</option>
				<?php foreach ( $catalog as $key => $row ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $this->type_filter, $key ); ?>>
						<?php echo esc_html( $row['category_label'] . ' — ' . $row['label'] ); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<?php $providers = $this->store->distinct_providers(); ?>
			<?php if ( ! empty( $providers ) ) : ?>
				<label for="emerge-log-provider-filter" class="screen-reader-text">
					<?php esc_html_e( 'Filter by provider', 'emerge-mail' ); ?>
				</label>
				<select name="provider" id="emerge-log-provider-filter">
					<option value=""><?php esc_html_e( 'All providers', 'emerge-mail' ); ?></option>
					<?php foreach ( $providers as $slug ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $this->provider_filter, $slug ); ?>>
							<?php echo esc_html( \Emerge_Mail\Providers\Provider_Factory::display_name( $slug ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			<?php endif; ?>
			<?php submit_button( __( 'Filter', 'emerge-mail' ), '', 'filter_action', false ); ?>
		</div>
		<?php
	}

	/**
	 * Unified catalog of every known event type: suppressions + send-side.
	 * Returns rows shaped { label, category_label } keyed by type string.
	 *
	 * @return array<string, array{label: string, category_label: string}>
	 */
	private static function type_catalog(): array {
		$catalog = array();

		$supp_cats = Suppression_Manager::categories();
		foreach ( Suppression_Manager::definitions() as $key => $def ) {
			$catalog[ $key ] = array(
				'label'          => (string) $def['label'],
				'category_label' => (string) ( $supp_cats[ $def['category'] ] ?? '' ),
			);
		}

		$send_cats = Send_Event_Types::categories();
		foreach ( Send_Event_Types::definitions() as $key => $def ) {
			$catalog[ $key ] = array(
				'label'          => (string) $def['label'],
				'category_label' => (string) ( $send_cats[ $def['category'] ] ?? '' ),
			);
		}

		return $catalog;
	}
}
