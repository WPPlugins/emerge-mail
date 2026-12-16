<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Automations\Automation;
use Emerge\Campaigns\Automations\Automation_Launcher;
use Emerge\Campaigns\Automations\Automation_Repository;
use Emerge\Campaigns\Automations\Emerge_Automations;
use Emerge\Campaigns\Plugin;
use Emerge\Campaigns\Segments\Segment;
use Emerge\Campaigns\Segments\Segment_Repository;
use Emerge\Campaigns\Templates\Merge_Tags;
use Emerge\Campaigns\Templates\Template_Post_Type;
use Emerge\Campaigns\Templates\Template_Renderer;
use Emerge\Campaigns\Templates\Template_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Automation view/edit screen + handlers for save/delete/toggle-status URL
 * actions.
 *
 * Two triggers ship today: "new post published" (Automation::TRIGGER_NEW_POST,
 * a configurable Audience/Categories/Taxonomies) and "new user registered"
 * (Automation::TRIGGER_NEW_USER, audience is always "self" — the Audience,
 * Categories, and Taxonomies controls are hidden and irrelevant). The Trigger
 * select and the panes it toggles are wired client-side in
 * bindAutomationEditor() (assets/js/admin.js), keyed off `[data-pane]`.
 */
class Automation_Edit_Screen {

	private Automation_Repository $automations;
	private Template_Repository $templates;
	private Segment_Repository $segments;
	private Automation_Launcher $launcher;
	private Merge_Tags $merge_tags;
	private Template_Renderer $renderer;

	public function __construct() {
		$this->automations = new Automation_Repository();
		$this->templates   = new Template_Repository();
		$this->segments    = new Segment_Repository();
		$this->launcher    = new Automation_Launcher();
		$this->merge_tags  = new Merge_Tags();
		$this->renderer    = new Template_Renderer( $this->merge_tags );
	}

	public function handle_actions(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		// Scope to our own admin pages so we don't fire on POSTs/GETs from
		// unrelated plugin admin screens that happen to share a key name.
		if ( ! isset( $_GET['page'] ) || ! str_starts_with( sanitize_key( wp_unslash( $_GET['page'] ) ), 'emerge-campaigns' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( isset( $_POST['emerge_campaigns_save_automation'] ) ) {
			check_admin_referer( 'emerge_campaigns_save_automation' );
			$this->save_automation();
		}

		if ( isset( $_POST['emerge_campaigns_test_automation'] ) ) {
			check_admin_referer( 'emerge_campaigns_test_automation' );
			$this->send_test();
		}

		if ( isset( $_GET['emerge_campaigns_delete_automation_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$id = absint( wp_unslash( $_GET['emerge_campaigns_delete_automation_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer( 'emerge_campaigns_delete_automation_' . $id );
			$this->automations->delete( $id );
			$this->success_notice( __( 'Automation deleted.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_AUTOMATIONS ) );
			exit;
		}

		if ( isset( $_GET['emerge_campaigns_toggle_automation_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$id = absint( wp_unslash( $_GET['emerge_campaigns_toggle_automation_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer( 'emerge_campaigns_toggle_automation_' . $id );
			$automation = $this->automations->find( $id );
			if ( $automation ) {
				$new_status = $automation->is_active() ? Automation::STATUS_PAUSED : Automation::STATUS_ACTIVE;
				$this->automations->update( $id, array( 'status' => $new_status ) );
				$this->success_notice(
					Automation::STATUS_ACTIVE === $new_status
						? __( 'Automation activated.', 'emerge-mail' )
						: __( 'Automation paused.', 'emerge-mail' )
				);
			}
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_AUTOMATIONS ) );
			exit;
		}
	}

	private function save_automation(): void {
		// Nonce verified by caller (handle_actions) via check_admin_referer( 'emerge_campaigns_save_automation' ).
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$id           = isset( $_POST['automation_id'] ) ? absint( wp_unslash( $_POST['automation_id'] ) ) : 0;
		$name         = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$trigger_type = isset( $_POST['trigger_type'] ) ? sanitize_key( wp_unslash( $_POST['trigger_type'] ) ) : Automation::TRIGGER_NEW_POST;
		if ( ! in_array( $trigger_type, Automation::triggers(), true ) ) {
			$trigger_type = Automation::TRIGGER_NEW_POST;
		}
		$template_id = isset( $_POST['template_id'] ) ? absint( wp_unslash( $_POST['template_id'] ) ) : 0;
		// The Emerge audience (a segment id, or Campaign::AUDIENCE_ALL) — the
		// dropdown's blank option submits as empty string. Not applicable to
		// TRIGGER_NEW_USER, whose audience is always "self": the field is
		// hidden and not required there, and whatever it still holds is
		// dropped below rather than validated.
		$platform_segment = isset( $_POST['platform_segment'] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_POST['platform_segment'] ) ), 0, 191 ) : '';
		$has_segment      = '' !== $platform_segment;
		$from_name      = isset( $_POST['from_name'] ) ? sanitize_text_field( wp_unslash( $_POST['from_name'] ) ) : '';
		$from_email     = isset( $_POST['from_email'] ) ? sanitize_email( wp_unslash( $_POST['from_email'] ) ) : '';
		$status         = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : Automation::STATUS_ACTIVE;
		$send_action    = isset( $_POST['send_action'] ) ? sanitize_key( wp_unslash( $_POST['send_action'] ) ) : 'save';

		$edit_qs          = $id > 0 ? '&id=' . $id : '';
		$requires_segment = Automation::TRIGGER_NEW_USER !== $trigger_type;

		if ( '' === $name || $template_id <= 0 || ( $requires_segment && ! $has_segment ) ) {
			$this->error_notice( __( 'Name, template, and audience are all required.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_AUTOMATION_EDIT . $edit_qs ) );
			exit;
		}

		if ( ! $requires_segment ) {
			// The welcome email goes to the person who registered.
			$platform_segment = '';
		}

		$data = array(
			'name'               => $name,
			'trigger_type'       => $trigger_type,
			'status'             => $status,
			'template_id'        => $template_id,
			// The local audience is no longer used; Emerge's is platform_segment.
			'segment_id'         => Segment::ID_ALL_CONTACTS,
			'platform_segment'   => $platform_segment,
			'from_name'          => $from_name,
			'from_email'         => $from_email,
			'include_categories' => $this->read_term_ids( 'include_categories' ),
			'exclude_categories' => $this->read_term_ids( 'exclude_categories' ),
			'include_taxonomies' => $this->read_taxonomy_pairs( 'include_taxonomies' ),
			'exclude_taxonomies' => $this->read_taxonomy_pairs( 'exclude_taxonomies' ),
		);

		if ( $id > 0 ) {
			$this->automations->update( $id, $data );
			$saved_id = $id;
		} else {
			$saved_id = $this->automations->create( $data );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( 'send_now' === $send_action && Automation::TRIGGER_NEW_POST === $trigger_type ) {
			$automation = $this->automations->find( $saved_id );
			$label      = sprintf(
				/* translators: %s: date and time of the manual send. */
				__( 'Manual send (%s)', 'emerge-mail' ),
				date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) )
			);
			$campaign_id = $automation ? $this->launcher->launch( $automation, $label ) : 0;
			if ( $campaign_id > 0 ) {
				$this->automations->bump_run_stats( $saved_id );
				$this->success_notice( __( 'Automation saved and sent now — campaign started.', 'emerge-mail' ) );
			} else {
				$this->error_notice( __( 'Automation saved, but the send failed to start.', 'emerge-mail' ) );
			}
		} else {
			$this->success_notice( __( 'Automation saved.', 'emerge-mail' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_AUTOMATION_EDIT . '&id=' . max( 0, $saved_id ) ) );
		exit;
	}

	/**
	 * Preview send for a TRIGGER_NEW_USER automation — there's no real
	 * registrant to target with a manual "Send now" (see Automation_Launcher's
	 * class docblock on why new_user sends always need a real Contact), so
	 * this mirrors Campaign_Edit_Screen::send_test() instead: placeholder
	 * merge data, a real recipient address you type in, direct wp_mail() with
	 * no send token — no Contact, Campaign, or ec_sends row is created, and no
	 * tracking/unsubscribe links are generated (same trade-off the campaign
	 * "Send test" feature already makes).
	 */
	private function send_test(): void {
		// Nonce verified by caller (handle_actions) via check_admin_referer( 'emerge_campaigns_test_automation' ).
		$id        = isset( $_POST['automation_id'] ) ? absint( wp_unslash( $_POST['automation_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$recipient = isset( $_POST['test_recipient'] ) ? sanitize_email( wp_unslash( $_POST['test_recipient'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( $id <= 0 ) {
			$this->error_notice( __( 'Save the automation first before sending a test.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_AUTOMATIONS ) );
			exit;
		}
		if ( '' === $recipient || ! is_email( $recipient ) ) {
			$this->error_notice( __( 'Enter a valid email address to send a test to.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_AUTOMATION_EDIT . '&id=' . $id ) );
			exit;
		}

		$automation = $this->automations->find( $id );
		if ( ! $automation ) {
			$this->error_notice( __( 'Automation not found.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_AUTOMATIONS ) );
			exit;
		}

		$template = $this->templates->find( $automation->template_id );
		if ( ! $template ) {
			$this->error_notice( __( 'Pick a template before sending a test.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_AUTOMATION_EDIT . '&id=' . $id ) );
			exit;
		}

		$context          = $this->merge_tags->context_for_test_send();
		$context['email'] = $recipient;
		// Only a new post's emails have a post title.
		if ( Automation::TRIGGER_NEW_POST !== $automation->trigger_type ) {
			$context['post_title'] = '';
		}
		// The welcome goes out transactional: no unsubscribe or "view in
		// browser" link, as Emerge sends it (Emerge_Automations::sync()).
		$welcome = Automation::TRIGGER_NEW_USER === $automation->trigger_type;
		if ( $welcome ) {
			$context = array_merge( $context, Emerge_Automations::transactional_links() );
		}

		$rendered = $this->renderer->render( $template, $context );
		if ( $welcome ) {
			$rendered['html'] = Template_Renderer::strip_empty_links( $rendered['html'] );
		}

		$headers = Admin_Menu::test_send_headers( $automation->from_name, $automation->from_email );

		$ok = wp_mail(
			$recipient,
			sprintf( /* translators: %s: subject */ __( '[Test] %s', 'emerge-mail' ), $rendered['subject'] ),
			$rendered['html'],
			$headers
		);

		if ( $ok ) {
			$this->success_notice( sprintf( /* translators: %s: recipient email */ __( 'Test email sent to %s.', 'emerge-mail' ), $recipient ) );
		} else {
			$this->error_notice( __( 'Test email failed to send. Check your mailer configuration.', 'emerge-mail' ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_AUTOMATION_EDIT . '&id=' . $id ) );
		exit;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only called from save_automation(), after handle_actions() verified its nonce; values are sanitized per item below.

	/**
	 * @return array<int, int>
	 */
	private function read_term_ids( string $field ): array {
		if ( ! isset( $_POST[ $field ] ) || ! is_array( $_POST[ $field ] ) ) {
			return array();
		}
		return array_values( array_unique( array_map( 'absint', wp_unslash( (array) $_POST[ $field ] ) ) ) );
	}

	/**
	 * Reads the per-taxonomy comma-separated term-name lists posted by the
	 * search/suggest widget (`{field}[{taxonomy}] = "name one, name two"`,
	 * the same shape WordPress's own tag box submits) and resolves each name
	 * to a validated {taxonomy, term_id} pair. A name with no matching term
	 * is dropped rather than auto-created — this is a filter picker, not a
	 * place to spawn new taxonomy terms.
	 *
	 * @return array<int, array{taxonomy: string, term_id: int}>
	 */
	private function read_taxonomy_pairs( string $field ): array {
		if ( ! isset( $_POST[ $field ] ) || ! is_array( $_POST[ $field ] ) ) {
			return array();
		}
		$allowed = array_diff( get_object_taxonomies( 'post', 'names' ), array( 'category' ) );
		$pairs   = array();
		foreach ( wp_unslash( (array) $_POST[ $field ] ) as $taxonomy => $raw_list ) {
			$taxonomy = sanitize_key( (string) $taxonomy );
			if ( ! in_array( $taxonomy, $allowed, true ) ) {
				continue;
			}
			foreach ( explode( ',', (string) $raw_list ) as $name ) {
				$name = trim( sanitize_text_field( $name ) );
				if ( '' === $name ) {
					continue;
				}
				$term = get_term_by( 'name', $name, $taxonomy );
				if ( ! ( $term instanceof \WP_Term ) ) {
					continue;
				}
				$pairs[] = array(
					'taxonomy' => $taxonomy,
					'term_id'  => (int) $term->term_id,
				);
			}
		}
		return $pairs;
	}
	// phpcs:enable

	public function render(): void {
		$id         = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$automation = $id > 0 ? $this->automations->find( $id ) : null;

		$templates_list = $this->templates->find_many(
			array(
				'status'   => array( 'publish', 'draft' ),
				'per_page' => 200,
			)
		);

		echo '<div class="wrap emerge-automation-edit">';
		echo '<h1>' . esc_html( $automation ? __( 'Edit automation', 'emerge-mail' ) : __( 'Add automation', 'emerge-mail' ) ) . '</h1>';
		if ( $automation ) {
			$this->render_emerge_summary( $automation );
		}
		?>
		<form method="post">
			<?php wp_nonce_field( 'emerge_campaigns_save_automation' ); ?>
			<input type="hidden" name="automation_id" value="<?php echo esc_attr( (string) ( $automation->id ?? 0 ) ); ?>" />

			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><label for="name"><?php esc_html_e( 'Automation name', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="text" id="name" name="name" required class="regular-text"
								value="<?php echo esc_attr( $automation->name ?? '' ); ?>" />
							<p class="description"><?php esc_html_e( 'Internal label, not shown to recipients.', 'emerge-mail' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="trigger_type"><?php esc_html_e( 'Trigger', 'emerge-mail' ); ?></label></th>
						<td>
							<?php $current_trigger = $automation->trigger_type ?? Automation::TRIGGER_NEW_POST; ?>
							<select id="trigger_type" name="trigger_type">
								<option value="<?php echo esc_attr( Automation::TRIGGER_NEW_POST ); ?>" <?php selected( $current_trigger, Automation::TRIGGER_NEW_POST ); ?>>
									<?php esc_html_e( 'New post published', 'emerge-mail' ); ?>
								</option>
								<option value="<?php echo esc_attr( Automation::TRIGGER_NEW_USER ); ?>" <?php selected( $current_trigger, Automation::TRIGGER_NEW_USER ); ?>>
									<?php esc_html_e( 'New user registered', 'emerge-mail' ); ?>
								</option>
							</select>
							<p class="description"><?php esc_html_e( 'What starts this automation. "New user registered" always sends to the one person who just registered — its audience, categories, and taxonomies are fixed and hidden below.', 'emerge-mail' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Status', 'emerge-mail' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><span><?php esc_html_e( 'Automation status', 'emerge-mail' ); ?></span></legend>
								<?php $status = $automation->status ?? Automation::STATUS_ACTIVE; ?>
								<label>
									<input type="radio" name="status" value="<?php echo esc_attr( Automation::STATUS_ACTIVE ); ?>"
										<?php checked( $status, Automation::STATUS_ACTIVE ); ?> />
									<?php esc_html_e( 'Active', 'emerge-mail' ); ?>
								</label><br />
								<label>
									<input type="radio" name="status" value="<?php echo esc_attr( Automation::STATUS_PAUSED ); ?>"
										<?php checked( $status, Automation::STATUS_PAUSED ); ?> />
									<?php esc_html_e( 'Paused', 'emerge-mail' ); ?>
								</label>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="template_id"><?php esc_html_e( 'Template', 'emerge-mail' ); ?></label></th>
						<td>
							<select id="template_id" name="template_id" required>
								<option value=""><?php esc_html_e( '— select —', 'emerge-mail' ); ?></option>
								<?php foreach ( $templates_list as $tpl ) : ?>
									<option value="<?php echo esc_attr( (string) $tpl->id ); ?>"
										<?php selected( (int) ( $automation->template_id ?? 0 ), $tpl->id ); ?>>
										<?php echo esc_html( $tpl->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php
							printf(
								' <a href="%s">%s</a>',
								esc_url( admin_url( 'edit.php?post_type=' . Template_Post_Type::POST_TYPE ) ),
								esc_html__( 'Manage templates', 'emerge-mail' )
							);
							?>
							<p class="description emerge-automation-pane" data-pane="<?php echo esc_attr( Automation::TRIGGER_NEW_POST ); ?>" <?php echo Automation::TRIGGER_NEW_POST === $current_trigger ? '' : 'hidden'; ?>>
								<?php
								/* translators: %s: the {{post_title}} merge tag */
								printf( esc_html__( 'Use %s in the template’s subject or content for the new post’s title.', 'emerge-mail' ), '<code>{{post_title}}</code>' );
								?>
							</p>
						</td>
					</tr>
					<tr class="emerge-automation-pane" data-pane="<?php echo esc_attr( Automation::TRIGGER_NEW_POST ); ?>" <?php echo Automation::TRIGGER_NEW_POST === $current_trigger ? '' : 'hidden'; ?>>
						<th scope="row"><label for="platform_segment"><?php esc_html_e( 'Audience', 'emerge-mail' ); ?></label></th>
						<td>
							<?php Emerge_Audience_Field::render( $automation ? (string) $automation->platform_segment : '', true, array( 'data-required-pane' => '1' ) ); ?>
						</td>
					</tr>
					<tr class="emerge-automation-pane" data-pane="<?php echo esc_attr( Automation::TRIGGER_NEW_USER ); ?>" <?php echo Automation::TRIGGER_NEW_USER === $current_trigger ? '' : 'hidden'; ?>>
						<th scope="row"><?php esc_html_e( 'Audience', 'emerge-mail' ); ?></th>
						<td>
							<input type="text" class="regular-text" value="<?php esc_attr_e( 'Self — the user who just registered', 'emerge-mail' ); ?>" disabled />
							<p class="description"><?php esc_html_e( 'Fixed for this trigger — always the one person who just registered, once.', 'emerge-mail' ); ?></p>
							<p class="description"><?php esc_html_e( 'Sent as a transactional email: no unsubscribe link (the template’s {{unsubscribe_url}} is left out) and no List-Unsubscribe header, so it also reaches people who unsubscribed from campaigns. Addresses that bounced or complained are still skipped.', 'emerge-mail' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="from_name"><?php esc_html_e( 'From name (optional)', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="text" id="from_name" name="from_name" class="regular-text"
								value="<?php echo esc_attr( $automation->from_name ?? '' ); ?>"
								placeholder="<?php echo esc_attr( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="from_email"><?php esc_html_e( 'Reply-to email (optional)', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="email" id="from_email" name="from_email" class="regular-text"
								value="<?php echo esc_attr( $automation->from_email ?? '' ); ?>"
								placeholder="<?php esc_attr_e( 'Emerge’s default', 'emerge-mail' ); ?>" />
							<p class="description"><?php esc_html_e( 'Automation emails go out from your Emerge sender’s address. Replies go to this address instead, when it’s set; leave it blank for Emerge’s default.', 'emerge-mail' ); ?></p>
						</td>
					</tr>
				</tbody>
			</table>

			<div class="emerge-automation-pane" data-pane="<?php echo esc_attr( Automation::TRIGGER_NEW_POST ); ?>" <?php echo Automation::TRIGGER_NEW_POST === $current_trigger ? '' : 'hidden'; ?>>
				<h2><?php esc_html_e( 'Categories', 'emerge-mail' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Leave a box empty to skip that filter. A published post must match at least one "Include" term (when set) and none of the "Exclude" terms.', 'emerge-mail' ); ?></p>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="include_categories"><?php esc_html_e( 'Include categories', 'emerge-mail' ); ?></label></th>
							<td><?php $this->render_category_select( 'include_categories', $automation->include_categories ?? array() ); ?></td>
						</tr>
						<tr>
							<th scope="row"><label for="exclude_categories"><?php esc_html_e( 'Exclude categories', 'emerge-mail' ); ?></label></th>
							<td><?php $this->render_category_select( 'exclude_categories', $automation->exclude_categories ?? array() ); ?></td>
						</tr>
					</tbody>
				</table>

				<h2><?php esc_html_e( 'Taxonomies', 'emerge-mail' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Tags (category has its own control above).', 'emerge-mail' ); ?></p>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="include_taxonomies"><?php esc_html_e( 'Include taxonomies', 'emerge-mail' ); ?></label></th>
							<td><?php $this->render_taxonomy_suggest( 'include_taxonomies', $automation->include_taxonomies ?? array() ); ?></td>
						</tr>
						<tr>
							<th scope="row"><label for="exclude_taxonomies"><?php esc_html_e( 'Exclude taxonomies', 'emerge-mail' ); ?></label></th>
							<td><?php $this->render_taxonomy_suggest( 'exclude_taxonomies', $automation->exclude_taxonomies ?? array() ); ?></td>
						</tr>
					</tbody>
				</table>
			</div>

			<p>
				<button type="submit" name="send_action" value="save" class="button button-primary">
					<?php esc_html_e( 'Save automation', 'emerge-mail' ); ?>
				</button>
				<span class="emerge-automation-pane" data-pane="<?php echo esc_attr( Automation::TRIGGER_NEW_POST ); ?>" <?php echo Automation::TRIGGER_NEW_POST === $current_trigger ? '' : 'hidden'; ?>>
					<button type="submit" name="send_action" value="send_now" class="button button-secondary" data-emerge-confirm="<?php esc_attr_e( 'Send this automation\'s template to its audience now? This cannot be undone.', 'emerge-mail' ); ?>">
						<?php esc_html_e( 'Send now', 'emerge-mail' ); ?>
					</button>
				</span>
			</p>
			<p class="description emerge-automation-pane" data-pane="<?php echo esc_attr( Automation::TRIGGER_NEW_POST ); ?>" <?php echo Automation::TRIGGER_NEW_POST === $current_trigger ? '' : 'hidden'; ?>>
				<?php esc_html_e( '"Send now" saves your changes, then immediately starts a one-off campaign using this automation\'s template and audience — no matching post required, so {{post_title}} is left empty.', 'emerge-mail' ); ?>
			</p>
			<input type="hidden" name="emerge_campaigns_save_automation" value="1" />
		</form>

		<?php if ( $automation && Automation::TRIGGER_NEW_USER === $automation->trigger_type ) : ?>
			<div class="emerge-automation-pane" data-pane="<?php echo esc_attr( Automation::TRIGGER_NEW_USER ); ?>">
				<?php $this->render_test_send_section( $automation ); ?>
			</div>
		<?php endif; ?>
		<?php
		echo '</div>';
	}

	/**
	 * Preview-send form for a TRIGGER_NEW_USER automation — see send_test()
	 * for why this trigger gets a placeholder-data preview instead of a real
	 * "Send now".
	 */
	private function render_test_send_section( Automation $automation ): void {
		$default_recipient = (string) get_option( 'admin_email' );
		?>
		<h2 style="margin-top:32px;"><?php esc_html_e( 'Send test (preview)', 'emerge-mail' ); ?></h2>
		<p class="description"><?php esc_html_e( 'This trigger has no real registrant to send to manually — send a placeholder-data preview to any address instead.', 'emerge-mail' ); ?></p>
		<form method="post" style="margin-bottom: 24px;">
			<?php wp_nonce_field( 'emerge_campaigns_test_automation' ); ?>
			<input type="hidden" name="automation_id" value="<?php echo esc_attr( (string) $automation->id ); ?>" />
			<input type="email" name="test_recipient" required
				value="<?php echo esc_attr( $default_recipient ); ?>"
				class="regular-text" placeholder="<?php esc_attr_e( 'recipient@example.com', 'emerge-mail' ); ?>" />
			<button type="submit" name="emerge_campaigns_test_automation" value="1" class="button button-secondary">
				<?php esc_html_e( 'Send test', 'emerge-mail' ); ?>
			</button>
		</form>
		<?php
	}

	/**
	 * @param array<int, int> $selected_ids
	 */
	private function render_category_select( string $field, array $selected_ids ): void {
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
			)
		);
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			esc_html_e( 'No categories found.', 'emerge-mail' );
			return;
		}
		printf( '<select id="%1$s" name="%1$s[]" multiple size="4" class="regular-text">', esc_attr( $field ) );
		foreach ( $terms as $term ) {
			printf(
				'<option value="%1$d" %2$s>%3$s</option>',
				(int) $term->term_id,
				selected( in_array( (int) $term->term_id, $selected_ids, true ), true, false ),
				esc_html( $term->name )
			);
		}
		echo '</select>';
	}

	/**
	 * Renders one type-to-search box per eligible non-category taxonomy —
	 * same interaction as WordPress's own post-edit Tags box: type a few
	 * characters, pick from a live suggestion list (backed by the same core
	 * `ajax-tag-search` admin-ajax action WordPress's tag box itself uses),
	 * or press Enter/comma to add the typed text as-is. Selected terms show
	 * as removable chips; the canonical value is the hidden comma-separated
	 * input the JS (bindTermSuggest() in admin.js) keeps in sync.
	 *
	 * @param array<int, array{taxonomy: string, term_id: int}> $selected_pairs
	 */
	private function render_taxonomy_suggest( string $field, array $selected_pairs ): void {
		// UI is restricted to Tags for now — other non-category taxonomies
		// (custom ones a site/plugin might register on `post`) are hidden
		// here, not removed: read_taxonomy_pairs() and Post_Trigger::matches()
		// stay fully taxonomy-generic, so re-adding them later is just
		// widening this list back to array_diff( get_object_taxonomies( 'post', 'names' ), array( 'category' ) ).
		$taxonomies = array( 'post_tag' );
		$rendered   = false;

		foreach ( $taxonomies as $taxonomy ) {
			$tax_object = get_taxonomy( $taxonomy );
			if ( ! $tax_object || ! $tax_object->public ) {
				continue;
			}

			$selected_names = array();
			foreach ( $selected_pairs as $pair ) {
				if ( $taxonomy === $pair['taxonomy'] ) {
					$term = get_term( $pair['term_id'], $taxonomy );
					if ( $term instanceof \WP_Term ) {
						$selected_names[] = $term->name;
					}
				}
			}

			printf( '<div class="emerge-term-suggest" data-taxonomy="%s">', esc_attr( $taxonomy ) );
			printf( '<p class="emerge-term-suggest-label">%s</p>', esc_html( $tax_object->labels->name ) );
			printf(
				'<input type="text" class="emerge-term-suggest-input regular-text" autocomplete="off" placeholder="%s" />',
				/* translators: %s: taxonomy label, e.g. "Tags". */
				esc_attr( sprintf( __( 'Add a %s…', 'emerge-mail' ), $tax_object->labels->singular_name ) )
			);
			echo '<ul class="emerge-term-suggest-chips tagchecklist"></ul>';
			printf(
				'<input type="hidden" class="emerge-term-suggest-value" name="%1$s[%2$s]" value="%3$s" />',
				esc_attr( $field ),
				esc_attr( $taxonomy ),
				esc_attr( implode( ',', $selected_names ) )
			);
			echo '</div>';
			$rendered = true;
		}

		if ( ! $rendered ) {
			esc_html_e( 'No other taxonomies found.', 'emerge-mail' );
		}
	}

	private function success_notice( string $msg ): void {
		set_transient( 'emerge_campaigns_success', $msg, 30 );
	}

	private function error_notice( string $msg ): void {
		set_transient( 'emerge_campaigns_error', $msg, 30 );
	}

	/**
	 * What the automation has sent, from Emerge (which runs it), with a link
	 * to its page there for who it emailed and their opens and clicks.
	 */
	private function render_emerge_summary( Automation $automation ): void {
		$summary = \Emerge\Campaigns\Automations\Emerge_Automations::summary( $automation->id );
		if ( null === $summary ) {
			return;
		}
		$stats = (array) ( $summary['stats'] ?? array() );
		$parts = Automation::TRIGGER_NEW_POST === $automation->trigger_type
			? array(
				/* translators: %s: number of runs */
				sprintf( _n( '%s run', '%s runs', (int) ( $stats['runs'] ?? 0 ), 'emerge-mail' ), number_format_i18n( (int) ( $stats['runs'] ?? 0 ) ) ),
			)
			: array(
				/* translators: %s: people enrolled */
				sprintf( __( '%s enrolled', 'emerge-mail' ), number_format_i18n( (int) ( $stats['enrolled'] ?? 0 ) ) ),
				/* translators: %s: people emailed */
				sprintf( __( '%s sent', 'emerge-mail' ), number_format_i18n( (int) ( $stats['sent'] ?? 0 ) ) ),
				/* translators: %s: people who opened */
				sprintf( __( '%s opened', 'emerge-mail' ), number_format_i18n( (int) ( $stats['uniqueOpens'] ?? 0 ) ) ),
				/* translators: %s: people who clicked */
				sprintf( __( '%s clicked', 'emerge-mail' ), number_format_i18n( (int) ( $stats['uniqueClicks'] ?? 0 ) ) ),
			);
		printf(
			'<div class="notice notice-info inline"><p><strong>%s</strong> %s &nbsp;<a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p></div>',
			esc_html__( 'In Emerge:', 'emerge-mail' ),
			esc_html( implode( ' · ', $parts ) ),
			esc_url( (string) ( $summary['url'] ?? '' ) ),
			esc_html__( 'View in Emerge ↗', 'emerge-mail' )
		);
	}
}
