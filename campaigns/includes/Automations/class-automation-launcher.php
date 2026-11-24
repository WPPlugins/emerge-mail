<?php

namespace Emerge\Campaigns\Automations;

use Emerge\Campaigns\Campaigns\Campaign;
use Emerge\Campaigns\Campaigns\Campaign_Manager;
use Emerge\Campaigns\Campaigns\Campaign_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Creates + starts the broadcast campaign for one automation firing — shared
 * by Post_Trigger (automatic "new post published" firing) and the manual
 * "Send now" action on the automation edit screen. `$label` only feeds the
 * admin-facing campaign name; the triggering post, when there is one, is
 * linked to the campaign through its automation run, for {{post_title}}.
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
	 * @param int $post_id The post that triggered it; 0 for a manual "Send now".
	 * @return int The new campaign id, or 0 if creation failed.
	 */
	public function launch( Automation $automation, string $label, int $post_id = 0 ): int {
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
				'from_name'   => '' !== $automation->from_name ? $automation->from_name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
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
			// Before start(), so the campaign's first render can already find it.
			if ( $post_id > 0 ) {
				$this->automations->set_run_campaign( $automation->id, $post_id, $campaign_id );
			}
			$this->campaign_manager->start( $campaign_id );
		}

		return $campaign_id;
	}
}
