<?php

namespace Emerge\Campaigns\Admin;

use Emerge_Mail\Platform;

defined( 'ABSPATH' ) || exit;

/**
 * The Contacts screen once the site is connected: a read-only page of the
 * Emerge workspace's contacts (the master copy — this site's users and
 * signups sync there, alongside contacts from everywhere else). Search,
 * status and segment filters, pagination; edits happen in Emerge.
 */
final class Emerge_Contacts_View {

	private const STATUSES = array( 'subscribed', 'unsubscribed', 'bounced', 'complained' );

	public static function render( Platform $platform, string $sync_url ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$q       = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
		$status  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : '';
		$segment = isset( $_GET['segment'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['segment'] ) ) : '';
		$page    = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( (string) $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$status = in_array( $status, self::STATUSES, true ) ? $status : '';

		$result   = $platform->contacts(
			array(
				'q'       => $q,
				'status'  => $status,
				'segment' => $segment,
				'page'    => $page,
			)
		);
		$segments = $platform->segments();

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Contacts', 'emerge-mail' ) . '</h1>';
		printf(
			' <a href="%s" class="page-title-action" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( $platform->app_url() . '/dashboard/contacts' ),
			esc_html__( 'Manage in Emerge', 'emerge-mail' )
		);
		printf( ' <a href="%s" class="page-title-action">%s</a>', esc_url( $sync_url ), esc_html__( 'Sync now', 'emerge-mail' ) );
		echo '<hr class="wp-header-end" />';
		echo '<p class="description">' . esc_html__( 'Your contacts in Emerge — this site’s users and signups sync there every few minutes. Add, edit, import or unsubscribe contacts in Emerge.', 'emerge-mail' ) . '</p>';

		if ( is_wp_error( $result ) ) {
			printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( sprintf( /* translators: %s: error message. */ __( 'Couldn’t load contacts from Emerge: %s', 'emerge-mail' ), $result->get_error_message() ) ) );
			echo '</div>';
			return;
		}

		$contacts  = (array) ( $result['contacts'] ?? array() );
		$total     = (int) ( $result['total'] ?? 0 );
		$page      = (int) ( $result['page'] ?? $page );
		$page_size = max( 1, (int) ( $result['pageSize'] ?? 50 ) );
		$pages     = (int) ceil( $total / $page_size );

		?>
		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( Admin_Menu::PAGE_CONTACTS ); ?>" />
			<p class="search-box">
				<label class="screen-reader-text" for="emerge-contact-search"><?php esc_html_e( 'Search contacts', 'emerge-mail' ); ?></label>
				<input type="search" id="emerge-contact-search" name="s" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'Email or name', 'emerge-mail' ); ?>" />
				<?php submit_button( __( 'Search contacts', 'emerge-mail' ), '', '', false ); ?>
			</p>
			<div class="tablenav top">
				<div class="alignleft actions">
					<label class="screen-reader-text" for="emerge-contact-status"><?php esc_html_e( 'Status', 'emerge-mail' ); ?></label>
					<select id="emerge-contact-status" name="status">
						<option value=""><?php esc_html_e( 'All statuses', 'emerge-mail' ); ?></option>
						<?php foreach ( self::STATUSES as $value ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status, $value ); ?>><?php echo esc_html( self::status_label( $value ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php if ( ! is_wp_error( $segments ) && $segments ) : ?>
						<label class="screen-reader-text" for="emerge-contact-segment"><?php esc_html_e( 'Segment', 'emerge-mail' ); ?></label>
						<select id="emerge-contact-segment" name="segment">
							<option value=""><?php esc_html_e( 'All segments', 'emerge-mail' ); ?></option>
							<?php foreach ( $segments as $seg ) : ?>
								<option value="<?php echo esc_attr( (string) ( $seg['id'] ?? '' ) ); ?>" <?php selected( $segment, (string) ( $seg['id'] ?? '' ) ); ?>><?php echo esc_html( (string) ( $seg['name'] ?? '' ) ); ?></option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>
					<?php submit_button( __( 'Filter', 'emerge-mail' ), '', '', false ); ?>
				</div>
				<?php self::pagination( $total, $page, $pages ); ?>
				<br class="clear" />
			</div>
		</form>

		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th scope="col" style="width:26%;"><?php esc_html_e( 'Email', 'emerge-mail' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Name', 'emerge-mail' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'emerge-mail' ); ?></th>
					<th scope="col" style="width:24%;"><?php esc_html_e( 'Segments', 'emerge-mail' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Source', 'emerge-mail' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Added', 'emerge-mail' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! $contacts ) : ?>
					<tr><td colspan="6"><?php echo esc_html( '' !== $q || '' !== $status || '' !== $segment ? __( 'No contacts match these filters.', 'emerge-mail' ) : __( 'No contacts in Emerge yet.', 'emerge-mail' ) ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $contacts as $c ) : ?>
					<?php
					$name  = trim( (string) ( $c['firstName'] ?? '' ) . ' ' . (string) ( $c['lastName'] ?? '' ) );
					$added = strtotime( (string) ( $c['createdAt'] ?? '' ) );
					?>
					<tr>
						<td><?php echo esc_html( (string) ( $c['email'] ?? '' ) ); ?></td>
						<td><?php echo '' !== $name ? esc_html( $name ) : '—'; ?></td>
						<td><?php echo esc_html( self::status_label( (string) ( $c['status'] ?? '' ) ) ); ?></td>
						<td><?php echo esc_html( implode( ', ', array_map( 'strval', (array) ( $c['segments'] ?? array() ) ) ) ); ?></td>
						<td><?php echo esc_html( (string) ( $c['source'] ?? '' ) ); ?></td>
						<td><?php echo $added ? esc_html( wp_date( get_option( 'date_format' ), $added ) ) : '—'; ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<div class="tablenav bottom">
			<?php self::pagination( $total, $page, $pages ); ?>
			<br class="clear" />
		</div>
		</div>
		<?php
	}

	private static function status_label( string $status ): string {
		return match ( $status ) {
			'subscribed'   => __( 'Subscribed', 'emerge-mail' ),
			'unsubscribed' => __( 'Unsubscribed', 'emerge-mail' ),
			'bounced'      => __( 'Bounced', 'emerge-mail' ),
			'complained'   => __( 'Complained', 'emerge-mail' ),
			default        => $status,
		};
	}

	private static function pagination( int $total, int $page, int $pages ): void {
		echo '<div class="tablenav-pages">';
		printf(
			'<span class="displaying-num">%s</span>',
			/* translators: %s: number of contacts. */
			esc_html( sprintf( _n( '%s contact', '%s contacts', $total, 'emerge-mail' ), number_format_i18n( $total ) ) )
		);
		if ( $pages > 1 ) {
			echo ' <span class="pagination-links">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'      => add_query_arg( 'paged', '%#%' ),
						'format'    => '',
						'current'   => $page,
						'total'     => $pages,
						'prev_text' => '‹',
						'next_text' => '›',
					)
				)
			);
			echo '</span>';
		}
		echo '</div>';
	}
}
