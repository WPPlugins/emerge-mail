<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Analytics\Stats_Calculator;
use Emerge\Campaigns\Campaigns\Bounce_Repository;
use Emerge\Campaigns\Campaigns\Campaign;
use Emerge\Campaigns\Campaigns\Campaign_Repository;
use Emerge\Campaigns\Campaigns\Platform_Status;
use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Repository;
use Emerge\Campaigns\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * A WordPress dashboard widget ("Campaigns") showing the total contact
 * count and the performance of the most recent issue (the campaign currently
 * `sending` or most recently `sent`) — the same metrics as an issue's
 * Performance table, with a "View details" link through to that issue.
 *
 * The widget only registers when at least one issue has ever been sent, so a
 * fresh install doesn't show an empty box.
 */
class Dashboard_Widget {

	private const WIDGET_ID = 'emerge_campaigns_latest_issue';

	private Campaign_Repository $campaigns;
	private Stats_Calculator $stats;
	private Bounce_Repository $bounces;
	private Contact_Repository $contacts;

	public function __construct() {
		$this->campaigns = new Campaign_Repository();
		$this->stats     = new Stats_Calculator();
		$this->bounces   = new Bounce_Repository();
		$this->contacts  = new Contact_Repository();
	}

	public function register(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'maybe_add_widget' ) );
	}

	/**
	 * Register the widget only for capable users and only when there's a sent
	 * or sending issue to report on.
	 */
	public function maybe_add_widget(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		if ( null === $this->campaigns->find_latest_sent_or_sending() ) {
			return;
		}
		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'Campaigns', 'emerge-mail' ),
			array( $this, 'render' )
		);
	}

	/**
	 * Render the latest issue's headline, performance metrics, and a link
	 * through to its detail page. Re-fetches the campaign (rather than caching
	 * from maybe_add_widget) so the render reflects the freshest counts.
	 */
	public function render(): void {
		$campaign = $this->campaigns->find_latest_sent_or_sending();
		if ( ! $campaign ) {
			// Raced against a delete between registration and render — bail quietly.
			esc_html_e( 'No issues have been sent yet.', 'emerge-mail' );
			return;
		}

		$s       = $this->stats->for_campaign( $campaign->id );
		$bounces = $s['via_emerge'] ? (int) $s['bounced'] : $this->bounces->count_by_campaign( $campaign->id );
		$status  = Platform_Status::display_status( $campaign, Platform_Status::for_campaign( $campaign ) );

		// Match the Contacts list table's default view, which hides suppressed
		// contacts (orphaned + hard-bounced), so this figure agrees with the
		// count shown on the Contacts screen rather than counting every row.
		$total_contacts = $this->contacts->count(
			array( 'status_not' => array( Contact::STATUS_ORPHANED, Contact::STATUS_BOUNCED ) )
		);

		$is_sending = Campaign::STATUS_SENT !== $status;
		$when       = $campaign->finished_at ?? $campaign->started_at;
		?>
		<p style="margin-top:0; display:flex; align-items:baseline; justify-content:space-between; gap:8px;">
			<span><?php esc_html_e( 'Total contacts', 'emerge-mail' ); ?></span>
			<strong style="font-size:18px;"><?php echo esc_html( number_format_i18n( $total_contacts ) ); ?></strong>
		</p>

		<h3 style="margin:14px 0 4px; padding-top:12px; border-top:1px solid #dcdcde;"><?php esc_html_e( 'Latest issue', 'emerge-mail' ); ?></h3>
		<p style="margin-top:0;">
			<strong><?php echo esc_html( $campaign->name ); ?></strong><br />
			<span style="display:inline-block; padding:1px 8px; border-radius:9px; font-size:11px; font-weight:600; color:#fff; background:<?php echo $is_sending ? '#2271b1' : '#3a7d44'; ?>;">
				<?php echo esc_html( Platform_Status::label( $status ) ); ?>
			</span>
			<?php if ( $when ) : ?>
				&nbsp;·&nbsp; <span class="description"><?php echo esc_html( $when ); ?></span>
			<?php endif; ?>
		</p>

		<table class="widefat striped" style="border:0;">
			<tbody>
				<tr>
					<th scope="row" style="width:55%;"><?php esc_html_e( 'Sent', 'emerge-mail' ); ?></th>
					<td><strong><?php echo esc_html( number_format_i18n( $s['sent'] ) ); ?></strong> / <?php echo esc_html( number_format_i18n( $s['total'] ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Not sent', 'emerge-mail' ); ?></th>
					<td><?php echo esc_html( number_format_i18n( $s['failed'] ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Bounced', 'emerge-mail' ); ?></th>
					<td><?php echo esc_html( number_format_i18n( $bounces ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Opened', 'emerge-mail' ); ?></th>
					<td><strong><?php echo esc_html( number_format_i18n( $s['unique_opens'] ) ); ?></strong> &nbsp;·&nbsp; <?php echo esc_html( number_format_i18n( $s['open_rate'], 1 ) ); ?>%</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Clicked', 'emerge-mail' ); ?></th>
					<td><strong><?php echo esc_html( number_format_i18n( $s['unique_clicks'] ) ); ?></strong> &nbsp;·&nbsp; <?php echo esc_html( number_format_i18n( $s['click_rate'], 1 ) ); ?>%</td>
				</tr>
				<?php if ( ! $campaign->has_emerge_audience() ) : // Emerge handles those campaigns' unsubscribes. ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Unsubscribes', 'emerge-mail' ); ?></th>
					<td><?php echo esc_html( number_format_i18n( $s['unique_unsubscribes'] ) ); ?></td>
				</tr>
				<?php endif; ?>
			</tbody>
		</table>

		<p style="margin-bottom:0;">
			<a href="<?php echo esc_url( $this->detail_url( $campaign ) ); ?>"><?php esc_html_e( 'View details', 'emerge-mail' ); ?> &rarr;</a>
			<?php if ( '' !== $s['url'] ) : ?>
				&nbsp;·&nbsp; <a href="<?php echo esc_url( $s['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View in Emerge ↗', 'emerge-mail' ); ?></a>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * The issue-detail URL. A newsletter parent's own send shares its URL with
	 * the newsletter hub, so it carries &view=issue to render its issue detail;
	 * broadcasts and child issues open their detail page directly.
	 */
	private function detail_url( Campaign $campaign ): string {
		$args = array(
			'page' => Admin_Menu::PAGE_CAMPAIGN_EDIT,
			'id'   => $campaign->id,
		);
		if ( $campaign->is_newsletter() ) {
			$args['view'] = 'issue';
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}
}
