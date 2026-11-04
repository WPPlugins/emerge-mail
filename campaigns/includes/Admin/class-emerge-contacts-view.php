<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;
use Emerge_Mail\Platform;

defined( 'ABSPATH' ) || exit;

/**
 * The Contacts screen once the site is connected: a summary of the Emerge
 * workspace's contacts — the master copy, which this site's users and
 * signups sync into alongside contacts from everywhere else. How many there
 * are by status and by segment, each linking to that list in Emerge, where
 * contacts are browsed, edited, imported and exported.
 */
final class Emerge_Contacts_View {

	private const STATUSES = array( 'subscribed', 'unsubscribed', 'bounced', 'complained' );

	public static function render( Platform $platform, string $sync_url ): void {
		$contacts_url = $platform->app_url() . '/dashboard/contacts';
		$counts       = $platform->contact_counts();
		$segments     = $platform->segments();
		$from_site    = ( new Contact_Repository() )->count( array( 'status_not' => array( Contact::STATUS_ORPHANED ) ) );

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Contacts', 'emerge-mail' ) . '</h1>';
		printf(
			' <a href="%s" class="page-title-action" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( $contacts_url ),
			esc_html__( 'Open contacts in Emerge ↗', 'emerge-mail' )
		);
		printf( ' <a href="%s" class="page-title-action">%s</a>', esc_url( $sync_url ), esc_html__( 'Sync now', 'emerge-mail' ) );
		echo '<hr class="wp-header-end" />';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: number of contacts from this site */
				_n(
					'Your contacts live in Emerge. %s contact from this site — users, customers and signups — syncs there every few minutes. Browse, edit, import or export contacts in Emerge.',
					'Your contacts live in Emerge. %s contacts from this site — users, customers and signups — sync there every few minutes. Browse, edit, import or export contacts in Emerge.',
					$from_site,
					'emerge-mail'
				),
				number_format_i18n( $from_site )
			)
		) . '</p>';

		if ( is_wp_error( $counts ) ) {
			printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( sprintf( /* translators: %s: error message. */ __( 'Couldn’t load contacts from Emerge: %s', 'emerge-mail' ), $counts->get_error_message() ) ) );
			echo '</div>';
			return;
		}

		$by_status = (array) ( $counts['byStatus'] ?? array() );
		?>
		<h2><?php esc_html_e( 'By status', 'emerge-mail' ); ?></h2>
		<table class="widefat striped" style="max-width:560px;">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'All contacts', 'emerge-mail' ); ?></th>
					<td><strong><?php echo esc_html( number_format_i18n( (int) ( $counts['total'] ?? 0 ) ) ); ?></strong></td>
					<td><?php self::link( $contacts_url ); ?></td>
				</tr>
				<?php foreach ( self::STATUSES as $status ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( self::status_label( $status ) ); ?></th>
						<td><?php echo esc_html( number_format_i18n( (int) ( $by_status[ $status ] ?? 0 ) ) ); ?></td>
						<td><?php self::link( add_query_arg( 'status', $status, $contacts_url ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( ! is_wp_error( $segments ) && $segments ) : ?>
			<h2 style="margin-top:24px;"><?php esc_html_e( 'Segments', 'emerge-mail' ); ?></h2>
			<table class="widefat striped" style="max-width:560px;">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Segment', 'emerge-mail' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Subscribed', 'emerge-mail' ); ?></th>
						<th scope="col"></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $segments as $segment ) : ?>
						<tr>
							<td><?php echo esc_html( (string) ( $segment['name'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (int) ( $segment['subscribed'] ?? 0 ) ) ); ?></td>
							<td><?php self::link( add_query_arg( 'segment', (string) ( $segment['id'] ?? '' ), $contacts_url ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		</div>
		<?php
	}

	private static function link( string $url ): void {
		printf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( $url ),
			esc_html__( 'View in Emerge ↗', 'emerge-mail' )
		);
	}

	private static function status_label( string $status ): string {
		return match ( $status ) {
			'subscribed'   => __( 'Subscribed', 'emerge-mail' ),
			'unsubscribed' => __( 'Unsubscribed', 'emerge-mail' ),
			'bounced'      => __( 'Bounced', 'emerge-mail' ),
			'complained'   => __( 'Marked as spam', 'emerge-mail' ),
			default        => $status,
		};
	}
}
