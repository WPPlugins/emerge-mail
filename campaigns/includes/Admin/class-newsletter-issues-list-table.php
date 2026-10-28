<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Analytics\Stats_Calculator;
use Emerge\Campaigns\Campaigns\Bounce_Repository;
use Emerge\Campaigns\Campaigns\Campaign;
use Emerge\Campaigns\Campaigns\Campaign_Repository;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Read-only log of every send in a recurring newsletter series — the parent's
 * own send (issue #1) plus each child issue. Reached via the "Issues" row
 * action on the Newsletters list. Sent issues are immutable, so rows have no
 * edit/delete actions; the issue number links through to that issue's
 * (read-only) stats, which is the only detail beyond the columns shown here.
 */
class Newsletter_Issues_List_Table extends \WP_List_Table {

	private Campaign_Repository $repository;
	private Stats_Calculator $stats;
	private Bounce_Repository $bounces;
	private int $parent_id;

	public function __construct( int $parent_id ) {
		parent::__construct(
			array(
				'singular' => 'emerge_campaigns_issue',
				'plural'   => 'emerge_campaigns_issues',
				'ajax'     => false,
			)
		);
		$this->repository = new Campaign_Repository();
		$this->stats      = new Stats_Calculator();
		$this->bounces    = new Bounce_Repository();
		$this->parent_id  = $parent_id;
	}

	/**
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'issue'       => __( 'Issue', 'emerge-mail' ),
			'status'      => __( 'Status', 'emerge-mail' ),
			'progress'    => __( 'Progress', 'emerge-mail' ),
			'finished_at' => __( 'Sent', 'emerge-mail' ),
		);
	}

	public function prepare_items(): void {
		$per_page = 50;
		$current  = $this->get_pagenum();

		$this->items = $this->repository->find_series_issues( $this->parent_id, $per_page, $current );
		$total       = $this->repository->count_series_issues( $this->parent_id );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), array() );
	}

	protected function column_default( $item, $column_name ): string {
		if ( ! $item instanceof Campaign ) {
			return '';
		}
		switch ( $column_name ) {
			case 'status':
				return esc_html( ucfirst( $item->status ) );
			case 'progress':
				if ( 0 === $item->total_count ) {
					return '—';
				}
				// Engagement summary per issue — bounces, opens, clicks, and
				// unsubscribes — mirroring the metrics on the issue's own
				// Performance table (opens/clicks are total events; unsubscribes
				// are unique recipients).
				$s       = $this->stats->for_campaign( $item->id );
				$bounces = $this->bounces->count_by_campaign( $item->id );
				return sprintf(
					/* translators: 1: sent count, 2: total, 3: bounces, 4: opens, 5: clicks, 6: unsubscribes */
					esc_html__( '%1$s / %2$s sent · %3$s bounces · %4$s opens · %5$s clicks · %6$s unsubs', 'emerge-mail' ),
					number_format_i18n( $item->sent_count ),
					number_format_i18n( $item->total_count ),
					number_format_i18n( $bounces ),
					number_format_i18n( $s['opens'] ),
					number_format_i18n( $s['clicks'] ),
					number_format_i18n( $s['unique_unsubscribes'] )
				);
			case 'finished_at':
				return esc_html( $item->finished_at ?? $item->started_at ?? '—' );
			default:
				return '';
		}
	}

	protected function column_issue( Campaign $item ): string {
		// The parent's own send is always issue #1 — even for a stopped series,
		// where recurrence_issue_number() would otherwise report 0. Children
		// number from #2 upward (2 + older siblings), matching {{issue_number}}.
		$number = null === $item->parent_campaign_id
			? 1
			: $this->repository->recurrence_issue_number( $item );
		$label  = null === $item->parent_campaign_id
			/* translators: %d: issue number (always 1 for the original send). */
			? sprintf( __( 'Issue #%d · Original', 'emerge-mail' ), $number )
			/* translators: %d: sequential issue number within the series. */
			: sprintf( __( 'Issue #%d', 'emerge-mail' ), $number );

		// Children open their own issue-detail page directly. The parent's own
		// send (issue #1) shares its URL with the newsletter hub, so carry
		// &view=issue to render its issue detail rather than the hub.
		$args = array(
			'page' => Admin_Menu::PAGE_CAMPAIGN_EDIT,
			'id'   => $item->id,
		);
		if ( null === $item->parent_campaign_id ) {
			$args['view'] = 'issue';
		}
		$url  = add_query_arg( $args, admin_url( 'admin.php' ) );
		$main = sprintf( '<strong><a href="%s">%s</a></strong>', esc_url( $url ), esc_html( $label ) );

		// An in-flight issue can be paused / stopped; a sent or stopped one is
		// an immutable log with no actions.
		$actions = array();
		if ( Campaign::STATUS_SENDING === $item->status ) {
			$actions['pause']  = $this->action_link( 'pause', $item->id, __( 'Pause', 'emerge-mail' ) );
			$actions['cancel'] = $this->action_link( 'cancel', $item->id, __( 'Stop', 'emerge-mail' ), true );
		} elseif ( Campaign::STATUS_PAUSED === $item->status ) {
			$actions['resume'] = $this->action_link( 'resume', $item->id, __( 'Resume', 'emerge-mail' ) );
			$actions['cancel'] = $this->action_link( 'cancel', $item->id, __( 'Stop', 'emerge-mail' ), true );
		}

		return $main . $this->row_actions( $actions );
	}

	/**
	 * Nonce-signed action link that returns to the newsletter hub (carries the
	 * parent `newsletter` id, which the handler uses to redirect back to the
	 * hub's inline issues list). Reuses Campaign_Edit_Screen's action handler
	 * and its `emerge_campaigns_action_<action>_<id>` nonce.
	 */
	private function action_link( string $action, int $id, string $label, bool $confirm = false ): string {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'page'                    => Admin_Menu::PAGE_CAMPAIGN_EDIT,
					'id'                      => $this->parent_id,
					'newsletter'              => $this->parent_id,
					'emerge_campaigns_action' => $action,
					'campaign'                => $id,
				),
				admin_url( 'admin.php' )
			),
			'emerge_campaigns_action_' . $action . '_' . $id
		);
		return sprintf(
			'<a href="%s"%s class="%s">%s</a>',
			esc_url( $url ),
			$confirm ? ' data-emerge-confirm="1"' : '',
			'cancel' === $action ? 'submitdelete' : '',
			esc_html( $label )
		);
	}

	public function no_items(): void {
		esc_html_e( 'No issues have been sent yet. The first issue goes out on the next scheduled run if the template content has changed.', 'emerge-mail' );
	}
}
