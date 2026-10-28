<?php

namespace Emerge\Campaigns\Automations;

use Emerge\Campaigns\Campaigns\Campaign;
use Emerge\Campaigns\Campaigns\Campaign_Manager;
use Emerge\Campaigns\Campaigns\Campaign_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Creates + starts the broadcast campaign for one automation firing — shared
 * by Post_Trigger (automatic "new post published" firing) and the manual
 * "Send now" action on the automation edit screen. A Campaign has no concept
 * of the triggering post (or lack of one); `$label` only ever feeds the
 * admin-facing campaign name.
 */
final class Automation_Launcher {

	public function __construct(
		private ?Campaign_Repository $campaigns = null,
		private ?Campaign_Manager $campaign_manager = null,
		private ?Automation_Repository $automations = null,
	) {
		$this->campaigns        ??= new Campaign_Repository();
		$this->campaign_manager ??= new Campaign_Manager( $this->campaigns );
		$this->automations      ??= new Automation_Repository();
	}

	/**
	 * @return int The new campaign id, or 0 if creation failed.
	 */
	public function launch( Automation $automation, string $label ): int {
		$campaign_id = $this->campaigns->create(
			array(
				/* translators: 1: automation name, 2: triggering post title or manual-send label. */
				'name'        => sprintf( __( 'Automation: %1$s — %2$s', 'emerge-mail' ), $automation->name, $label ),
				'template_id' => $automation->template_id,
				'segment_id'  => $automation->segment_id,
				// Goes out as a run of this automation in Emerge, to its Emerge
				// segment (Platform_Dispatcher → Emerge_Automations::run()).
				'automation_id'    => $automation->id,
				'platform_segment' => $automation->platform_segment,
				// Same fallback the (human-facing) campaign form's placeholder
				// text already implies when its own From fields are left blank.
				'from_name'   => '' !== $automation->from_name ? $automation->from_name : get_bloginfo( 'name' ),
				'from_email'  => '' !== $automation->from_email ? $automation->from_email : get_option( 'admin_email' ),
				'status'      => Campaign::STATUS_DRAFT,
				// Left as the default Campaign::SOURCE_MANUAL (not tagged
				// SOURCE_AUTOMATION) — each of these is a genuine one-off
				// broadcast event (one per post, or one per manual "Send now"),
				// same shape as a human-sent campaign, so it stays eligible for
				// the dashboard widget's "latest issue" spotlight.
			)
		);

		if ( $campaign_id > 0 ) {
			$this->campaign_manager->start( $campaign_id );
		}

		return $campaign_id;
	}
}
