<?php
/**
 * @var \Emerge_Mail\Log_List_Table $list_table
 */

defined( 'ABSPATH' ) || exit;

$list_table->prepare_items();
?>
<div class="wrap">
	<h1>
		<?php esc_html_e( 'Activity Log', 'emerge-mail' ); ?>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=emerge-mail-controls' ) ); ?>" class="page-title-action" style="margin-left: 12px;">
			<?php esc_html_e( 'Edit Email Controls', 'emerge-mail' ); ?>
		</a>
	</h1>
	<p class="description">
		<?php esc_html_e( 'Suppressed notifications, provider send errors, and recipient bounces. Entries older than 30 days are pruned daily.', 'emerge-mail' ); ?>
	</p>

	<form method="get">
		<input type="hidden" name="page" value="emerge-mail-log" />
		<?php $list_table->display(); ?>
	</form>
</div>
