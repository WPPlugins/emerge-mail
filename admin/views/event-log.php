<?php
/**
 * @var \Emerge_Mail\Log_List_Table $list_table
 */

defined( 'ABSPATH' ) || exit;

$list_table->prepare_items();
?>
<style>
	/*
	 * The log table is table-layout:fixed (a WP_List_Table default), so these
	 * header widths set the column proportions. Severity, Provider, Date, Type,
	 * Mailbox, and From hold short controlled strings — they get tight fixed
	 * widths and single-line truncation (ellipsis) so they never wrap or steal
	 * vertical space. Recipient and Subject hold arbitrary addresses/text and
	 * get no width, so they absorb the remaining space and wrap when long.
	 */
	.wp-list-table.emerge_log_entries .column-severity { width: 80px; }
	.wp-list-table.emerge_log_entries .column-provider { width: 110px; }
	.wp-list-table.emerge_log_entries .column-created_at { width: 150px; }
	.wp-list-table.emerge_log_entries .column-type { width: 160px; }
	.wp-list-table.emerge_log_entries .column-mailbox_email,
	.wp-list-table.emerge_log_entries .column-from_email { width: 150px; }
	.wp-list-table.emerge_log_entries .column-severity,
	.wp-list-table.emerge_log_entries .column-provider,
	.wp-list-table.emerge_log_entries .column-created_at,
	.wp-list-table.emerge_log_entries .column-mailbox_email,
	.wp-list-table.emerge_log_entries .column-from_email {
		white-space: nowrap;
		overflow: hidden;
		text-overflow: ellipsis;
	}
	.wp-list-table.emerge_log_entries .column-to_email,
	.wp-list-table.emerge_log_entries .column-subject { word-break: break-word; }
</style>
<div class="wrap">
	<h1>
		<?php esc_html_e( 'Activity Log', 'emerge-mail' ); ?>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=emerge-mail-controls' ) ); ?>" class="page-title-action" style="margin-left: 12px;">
			<?php esc_html_e( 'Edit Email Settings', 'emerge-mail' ); ?>
		</a>
	</h1>
	<p class="description">
		<?php esc_html_e( 'Mail sent through your connections, suppressed notifications, provider send errors, and recipient bounces. Entries are pruned daily after 30 days; hard bounces and complaints are kept for a year.', 'emerge-mail' ); ?>
	</p>

	<form method="get">
		<input type="hidden" name="page" value="emerge-mail-log" />
		<?php $list_table->search_box( __( 'Search email', 'emerge-mail' ), 'emerge-log-search' ); ?>
		<?php $list_table->display(); ?>
	</form>
</div>
