<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Analytics\Stats_Calculator;
use Emerge\Campaigns\Automations\Automation_Repository;
use Emerge\Campaigns\Campaigns\Campaign;
use Emerge\Campaigns\Campaigns\Campaign_Repository;
use Emerge\Campaigns\Campaigns\Platform_Status;
use Emerge\Campaigns\Campaigns\Send_Repository;
use Emerge\Campaigns\Contacts\Unsubscribe_Repository;
use Emerge\Campaigns\Plugin;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Campaigns_List_Table extends \WP_List_Table {

	private Campaign_Repository $repository;
	private Send_Repository $sends;
	private Stats_Calculator $stats;
	private Unsubscribe_Repository $unsubs;

	/** Campaign::TYPE_BROADCAST | Campaign::TYPE_NEWSLETTER — which surface this list renders. */
	private string $type;

	/** Per-row series-stats memo (Newsletters surface), keyed by parent id. */
	private array $series_cache = array();

	/** @var array<int, ?string> Automation names by id, for "Run of". */
	private array $automation_names = array();

	public function __construct( string $type = Campaign::TYPE_BROADCAST ) {
		$this->type = Campaign::TYPE_NEWSLETTER === $type ? Campaign::TYPE_NEWSLETTER : Campaign::TYPE_BROADCAST;
		parent::__construct(
			array(
				'singular' => 'emerge_campaigns_campaign',
				'plural'   => 'emerge_mail_campaigns',
				'ajax'     => false,
			)
		);
		$this->repository = new Campaign_Repository();
		$this->sends      = new Send_Repository();
		$this->stats      = new Stats_Calculator();
		$this->unsubs     = new Unsubscribe_Repository();
	}

	/**
	 * Series-wide stats for a newsletter row (parent + every issue), memoized so
	 * the several metric columns share one pair of queries per row.
	 *
	 * @return array<string, mixed>
	 */
	private function series_stats( Campaign $item ): array {
		if ( ! isset( $this->series_cache[ $item->id ] ) ) {
			$this->series_cache[ $item->id ] = $this->stats->for_series( $item->id );
		}
		return $this->series_cache[ $item->id ];
	}

	private function is_newsletter(): bool {
		return Campaign::TYPE_NEWSLETTER === $this->type;
	}

	/** The list page these row actions return to — keeps the user on Broadcasts vs Newsletters. */
	private function list_page(): string {
		return $this->is_newsletter() ? Admin_Menu::PAGE_NEWSLETTERS : Admin_Menu::PAGE_CAMPAIGNS;
	}

	/**
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		$columns = array(
			'name'   => __( 'Name', 'emerge-mail' ),
			'status' => __( 'Status', 'emerge-mail' ),
		);
		if ( $this->is_newsletter() ) {
			// The Newsletters row is a hub over the whole series, so its columns
			// summarize every issue (parent + children), not just the parent's
			// own send: cadence, issue count, recency, and series-wide reach and
			// engagement. Failed / Bounces / first-send live on the hub page.
			$columns['cadence']   = __( 'Cadence', 'emerge-mail' );
			$columns['issues']    = __( 'Issues', 'emerge-mail' );
			$columns['last_sent'] = __( 'Last sent', 'emerge-mail' );
			$columns['sent']      = __( 'Sent', 'emerge-mail' );
			$columns['opens']     = __( 'Open rate', 'emerge-mail' );
			$columns['clicks']    = __( 'Click rate', 'emerge-mail' );
			$columns['unsubs']    = __( 'Unsubscribes', 'emerge-mail' );
			return $columns;
		}
		$columns['progress']     = __( 'Progress', 'emerge-mail' );
		$columns['scheduled_at'] = __( 'Scheduled', 'emerge-mail' );
		$columns['finished_at']  = __( 'Finished', 'emerge-mail' );
		return $columns;
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'name'         => array( 'name', false ),
			'status'       => array( 'status', false ),
			'scheduled_at' => array( 'scheduled_at', true ),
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
		if ( ! empty( $_REQUEST['status'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['status'] = sanitize_key( wp_unslash( (string) $_REQUEST['status'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( ! empty( $_REQUEST['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['search'] = sanitize_text_field( wp_unslash( (string) $_REQUEST['s'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		// Restrict to this surface's bucket (one-time vs recurring); child
		// issues are excluded from both and shown inside their parent instead.
		$args['type'] = $this->type;

		$this->items = $this->repository->find_many( $args );
		$total       = $this->repository->count( $args );
		// Every row's live status from Emerge in one call.
		Platform_Status::prime( $this->items );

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
		$selected = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="alignleft actions">
			<label class="screen-reader-text" for="filter-by-status"><?php esc_html_e( 'Filter by status', 'emerge-mail' ); ?></label>
			<select name="status" id="filter-by-status">
				<option value=""><?php esc_html_e( 'All statuses', 'emerge-mail' ); ?></option>
				<?php foreach ( Campaign::statuses() as $status ) : ?>
					<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $selected, $status ); ?>>
						<?php echo esc_html( ucfirst( $status ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'emerge-mail' ), '', 'filter_action', false ); ?>
		</div>
		<?php
	}

	protected function column_default( $item, $column_name ): string {
		if ( ! $item instanceof Campaign ) {
			return '';
		}
		switch ( $column_name ) {
			case 'status':
				return $this->status_cell( $item );
			case 'cadence':
				return esc_html( $this->cadence_label( $item ) );
			case 'progress':
				$view = Platform_Status::for_campaign( $item );
				if ( null !== $view ) {
					$line = sprintf(
						/* translators: 1: sent, 2: total recipients */
						esc_html__( '%1$s / %2$s sent', 'emerge-mail' ),
						number_format_i18n( $view['sent'] ),
						number_format_i18n( $view['total'] )
					);
					if ( $view['sent'] > 0 ) {
						$line .= ' · ' . sprintf(
							/* translators: 1: open rate, 2: click rate */
							esc_html__( '%1$s%% opened · %2$s%% clicked', 'emerge-mail' ),
							number_format_i18n( $view['open_rate'], 1 ),
							number_format_i18n( $view['click_rate'], 1 )
						);
					}
					return $line;
				}
				if ( Platform_Status::STATUS_HANDED_OVER === Platform_Status::display_status( $item, null ) ) {
					/* translators: %s: recipients handed to Emerge */
					return esc_html( sprintf( __( '%s handed to Emerge', 'emerge-mail' ), number_format_i18n( $item->sent_count ) ) );
				}
				if ( 0 === $item->total_count ) {
					return '—';
				}
				// Split unsubscribe skips out of the raw failed_count so an
				// opt-out doesn't read as a delivery failure. Only query when
				// there's something in the failed bucket to break down.
				$unsubscribed = 0;
				$failed       = $item->failed_count;
				if ( $item->failed_count > 0 ) {
					$unsubscribed = $this->sends->count_failures( $item->id, 'contact_unsubscribed' );
					$failed       = max( 0, $item->failed_count - $unsubscribed );
				}
				return sprintf(
					/* translators: 1: sent count, 2: total, 3: unsubscribed count, 4: failed count */
					esc_html__( '%1$d / %2$d sent (%3$d unsubscribed, %4$d failed)', 'emerge-mail' ),
					$item->sent_count,
					$item->total_count,
					$unsubscribed,
					$failed
				);
			case 'scheduled_at':
				// Broadcasts only — Newsletters use the series columns below.
				// Stored in UTC; shown in the site's timezone, like the edit screen.
				return null === $item->scheduled_at
					? '—'
					: esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $item->scheduled_at . ' UTC' ) ) );
			case 'finished_at':
				// Handed to Emerge but not finished there yet: not finished.
				if ( Campaign::STATUS_SENT !== Platform_Status::display_status( $item, Platform_Status::for_campaign( $item ) ) ) {
					return '—';
				}
				// Stored in the site's time (current_time( 'mysql' )).
				return null === $item->finished_at
					? '—'
					: esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $item->finished_at ) );

			// Newsletters (hub) — series-wide aggregates across every issue.
			case 'issues':
				return esc_html( number_format_i18n( (int) $this->series_stats( $item )['issues'] ) );
			case 'last_sent':
				$last = $this->series_stats( $item )['last_sent'];
				return esc_html( $last ?? '—' );
			case 'sent':
				return esc_html( number_format_i18n( (int) $this->series_stats( $item )['sent'] ) );
			case 'opens':
				return esc_html( number_format_i18n( (float) $this->series_stats( $item )['open_rate'], 1 ) . '%' );
			case 'clicks':
				return esc_html( number_format_i18n( (float) $this->series_stats( $item )['click_rate'], 1 ) . '%' );
			case 'unsubs':
				// Series churn = contacts who opted out of the whole series,
				// not the sum of per-issue one-click events.
				return esc_html( number_format_i18n( $this->unsubs->count_unsubscribed( $item->id ) ) );
			default:
				return '';
		}
	}

	protected function column_name( Campaign $item ): string {
		$edit_url = add_query_arg(
			array(
				'page' => Admin_Menu::PAGE_CAMPAIGN_EDIT,
				'id'   => $item->id,
			),
			admin_url( 'admin.php' )
		);

		// A newsletter's Edit/name link opens its hub, which lists every issue
		// (parent + recurring sends) inline — so no separate "Issues" action.
		$edit_label = $this->is_newsletter() ? __( 'Edit / Issues', 'emerge-mail' ) : __( 'Edit', 'emerge-mail' );
		$actions    = array(
			'edit' => sprintf( '<a href="%s">%s</a>', esc_url( $edit_url ), esc_html( $edit_label ) ),
		);
		$status = Platform_Status::display_status( $item, Platform_Status::for_campaign( $item ) );
		if ( Campaign::STATUS_SENDING === $status ) {
			$actions['pause'] = $this->action_link( 'pause', $item->id, __( 'Pause', 'emerge-mail' ) );
		}
		if ( Campaign::STATUS_PAUSED === $status ) {
			$actions['resume'] = $this->action_link( 'resume', $item->id, __( 'Resume', 'emerge-mail' ) );
		}
		$actions['duplicate'] = $this->action_link( 'duplicate', $item->id, __( 'Duplicate', 'emerge-mail' ) );
		if ( ! $item->is_terminal() ) {
			$actions['cancel'] = $this->action_link( 'cancel', $item->id, __( 'Cancel', 'emerge-mail' ), true );
		}
		$actions['delete'] = $this->action_link( 'delete', $item->id, __( 'Delete', 'emerge-mail' ), true );

		$main = sprintf( '<strong><a href="%s">%s</a></strong>', esc_url( $edit_url ), esc_html( $item->name ) );
		return $main . $this->run_of( $item ) . $this->row_actions( $actions );
	}

	/**
	 * The row's status — Emerge's once handed over — and, for a campaign
	 * Emerge paused, why.
	 */
	private function status_cell( Campaign $item ): string {
		$view   = Platform_Status::for_campaign( $item );
		$status = Platform_Status::display_status( $item, $view );
		$cell   = esc_html( Platform_Status::label( $status ) );
		if ( null !== $view && Campaign::STATUS_PAUSED === $status && '' !== $view['paused_reason'] ) {
			$cell .= '<br /><span class="description">' . esc_html( $view['paused_reason'] ) . '</span>';
		}
		if ( null !== $view && '' !== $view['url'] ) {
			$cell .= sprintf( '<br /><a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $view['url'] ), esc_html__( 'View in Emerge ↗', 'emerge-mail' ) );
		}
		return $cell;
	}

	/** "Run of <automation>" under a campaign an automation sent, linking to it. */
	private function run_of( Campaign $item ): string {
		if ( $item->automation_id <= 0 ) {
			return '';
		}
		$this->automation_names[ $item->automation_id ] ??= ( new Automation_Repository() )->find( $item->automation_id )?->name;
		$name = $this->automation_names[ $item->automation_id ];
		if ( null === $name ) {
			return '';
		}
		$url = add_query_arg(
			array(
				'page' => Admin_Menu::PAGE_AUTOMATION_EDIT,
				'id'   => $item->automation_id,
			),
			admin_url( 'admin.php' )
		);
		return sprintf(
			'<br /><span class="description">%s <a href="%s">%s</a></span>',
			esc_html__( 'Run of', 'emerge-mail' ),
			esc_url( $url ),
			esc_html( $name )
		);
	}

	private function action_link( string $action, int $id, string $label, bool $confirm = false ): string {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'page'                   => $this->list_page(),
					'emerge_campaigns_action' => $action,
					'campaign'               => $id,
				),
				admin_url( 'admin.php' )
			),
			'emerge_campaigns_action_' . $action . '_' . $id
		);
		return sprintf(
			'<a href="%s"%s class="%s">%s</a>',
			esc_url( $url ),
			$confirm ? ' data-emerge-confirm="1"' : '',
			'delete' === $action || 'cancel' === $action ? 'submitdelete' : '',
			esc_html( $label )
		);
	}

	/**
	 * Human cadence label for a recurring parent — e.g. "Weekly · Mondays",
	 * "Monthly · day 1", "Daily". Falls back to an em dash for a parent whose
	 * recurrence is currently stopped.
	 */
	private function cadence_label( Campaign $item ): string {
		switch ( (string) $item->recurrence ) {
			case Campaign::RECURRENCE_DAILY:
				return __( 'Daily', 'emerge-mail' );
			case Campaign::RECURRENCE_WEEKLY:
				$days = Campaign::weekday_labels();
				$day  = $item->recurrence_day ?? null;
				return isset( $days[ $day ] )
					/* translators: %s: weekday name. */
					? sprintf( __( 'Weekly · %s', 'emerge-mail' ), $days[ $day ] )
					: __( 'Weekly', 'emerge-mail' );
			case Campaign::RECURRENCE_BIWEEKLY:
				$days = Campaign::weekday_labels();
				$day  = $item->recurrence_day ?? null;
				return isset( $days[ $day ] )
					/* translators: %s: weekday name. */
					? sprintf( __( 'Bi-weekly · %s', 'emerge-mail' ), $days[ $day ] )
					: __( 'Bi-weekly', 'emerge-mail' );
			case Campaign::RECURRENCE_MONTHLY:
				return null !== $item->recurrence_day
					/* translators: %d: day of month (1-31). */
					? sprintf( __( 'Monthly · day %d', 'emerge-mail' ), (int) $item->recurrence_day )
					: __( 'Monthly', 'emerge-mail' );
			default:
				return __( 'Stopped', 'emerge-mail' );
		}
	}

	public function no_items(): void {
		if ( $this->is_newsletter() ) {
			esc_html_e( 'No newsletters yet. A newsletter sends on a recurring cadence — daily, weekly, bi-weekly, or monthly.', 'emerge-mail' );
			return;
		}
		esc_html_e( 'No one-time campaigns yet. A one-time campaign is a single send to a segment.', 'emerge-mail' );
	}
}
