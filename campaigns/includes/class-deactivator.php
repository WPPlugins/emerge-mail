<?php

namespace Emerge\Campaigns;

defined( 'ABSPATH' ) || exit;

/**
 * Deactivation handler. Removes scheduled work but preserves data — the
 * tables and capability persist so re-activating doesn't lose contacts /
 * segments. Full teardown is in uninstall.php.
 */
final class Deactivator {

	public static function deactivate(): void {
		$hooks = array(
			Plugin::SYNC_HOOK,
			'emerge_mail_campaigns_send_batch',
			'emerge_mail_campaigns_start_campaign',
			'emerge_mail_campaigns_promote_scheduled',
			'emerge_mail_campaigns_recurrence_sweep',
			'emerge_mail_campaigns_recovery_sweep',
		);
		foreach ( $hooks as $hook ) {
			wp_clear_scheduled_hook( $hook );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				// By hook alone: with a group, only actions without args are
				// matched, and send_batch / start_campaign carry a campaign id.
				as_unschedule_all_actions( $hook );
			}
		}
	}
}
