<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Analytics\Stats_Calculator;
use Emerge\Campaigns\Contacts\Contact;
use Emerge\Campaigns\Contacts\Contact_Importer;
use Emerge\Campaigns\Contacts\Contact_Repository;
use Emerge\Campaigns\Contacts\Contact_Sync;
use Emerge\Campaigns\Plugin;
use Emerge\Campaigns\Segments\Segment_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Single-contact view/edit screen plus all the URL-action handlers for the
 * contacts list (single-row unsubscribe/delete, bulk unsubscribe/delete,
 * and save from the edit form).
 *
 * Action handlers register on admin_init so they run before the page
 * renders and can issue redirects.
 */
class Contact_Edit_Screen {

	private Contact_Repository $contacts;
	private Contact_Importer $importer;
	private Segment_Repository $segments;
	private Stats_Calculator $stats;

	public function __construct() {
		$this->contacts = new Contact_Repository();
		$this->importer = new Contact_Importer();
		$this->segments = new Segment_Repository();
		$this->stats    = new Stats_Calculator();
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

		// Save (create or update).
		if ( isset( $_POST['emerge_campaigns_save_contact'] ) ) {
			check_admin_referer( 'emerge_campaigns_save_contact' );
			$this->save_contact();
		}

		// Manual sync trigger — runs every enabled source inline. Respects
		// the Contacts source toggles in Settings; the daily cron / page-load
		// auto-sync share the same `run()` entry point.
		if ( isset( $_GET['emerge_campaigns_sync_now'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer( 'emerge_campaigns_sync_now' );
			$sync = new Contact_Sync( $this->contacts );
			$sync->run();
			// Connected: push to Emerge now, and again on the next tick for
			// rows changed this very second (the push skips those).
			$platform = \Emerge_Mail\Plugin::instance()->platform();
			if ( $platform && $platform->is_linked() ) {
				( new \Emerge\Campaigns\Contacts\Platform_Contact_Sync( $this->contacts ) )->push();
				if ( ! wp_next_scheduled( \Emerge_Mail\Platform_Sync::HOOK, array( 'now' ) ) ) {
					wp_schedule_single_event( time() + 2, \Emerge_Mail\Platform_Sync::HOOK, array( 'now' ) );
				}
			}
			// Reset the page-load throttle so the next contacts-page view
			// doesn't immediately re-sync on top of this manual one.
			set_transient( 'emerge_mail_campaigns_pageload_sync_lock', time(), HOUR_IN_SECONDS );
			$this->success_notice( __( 'Sync complete.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CONTACTS ) );
			exit;
		}

		// Single-row unsubscribe.
		if ( isset( $_GET['emerge_campaigns_unsubscribe_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$id = absint( wp_unslash( $_GET['emerge_campaigns_unsubscribe_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer( 'emerge_campaigns_unsubscribe_' . $id );
			$this->contacts->unsubscribe( $id );
			$this->success_notice( __( 'Contact unsubscribed.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CONTACTS ) );
			exit;
		}

		// Single-row delete.
		if ( isset( $_GET['emerge_campaigns_delete_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$id = absint( wp_unslash( $_GET['emerge_campaigns_delete_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer( 'emerge_campaigns_delete_' . $id );
			$this->contacts->delete( $id );
			$this->success_notice( __( 'Contact deleted.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CONTACTS ) );
			exit;
		}

		// Bulk actions from the list table.
		if ( isset( $_GET['page'] ) && Admin_Menu::PAGE_CONTACTS === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->handle_bulk();
		}
	}

	private function handle_bulk(): void {
		$action = '';
		foreach ( array( 'action', 'action2' ) as $param ) {
			if ( ! isset( $_REQUEST[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				continue;
			}
			$candidate = sanitize_key( wp_unslash( $_REQUEST[ $param ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( '' === $candidate || '-1' === $candidate ) {
				continue;
			}
			$action = $candidate;
			break;
		}
		if ( '' === $action ) {
			return;
		}
		check_admin_referer( 'bulk-emerge_mail_contacts' ); // WP_List_Table's nonce: bulk-{plural} (Contacts_List_Table).

		$ids = isset( $_REQUEST['emerge_campaigns_contact'] ) && is_array( $_REQUEST['emerge_campaigns_contact'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? array_map( 'absint', wp_unslash( (array) $_REQUEST['emerge_campaigns_contact'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: array();
		if ( empty( $ids ) ) {
			return;
		}

		if ( 'subscribe' === $action ) {
			$count = $this->contacts->subscribe_many( $ids );
			$this->success_notice(
				sprintf(
					/* translators: %d: number of contacts */
					_n( '%d contact marked as subscribed.', '%d contacts marked as subscribed.', $count, 'emerge-mail' ),
					$count
				)
			);
		} elseif ( 'unsubscribe' === $action ) {
			$count = $this->contacts->unsubscribe_many( $ids );
			$this->success_notice(
				sprintf(
					/* translators: %d: number of contacts */
					_n( '%d contact unsubscribed.', '%d contacts unsubscribed.', $count, 'emerge-mail' ),
					$count
				)
			);
		} elseif ( 'delete' === $action ) {
			$count = $this->contacts->delete_many( $ids );
			$this->success_notice(
				sprintf(
					/* translators: %d: number of contacts */
					_n( '%d contact deleted.', '%d contacts deleted.', $count, 'emerge-mail' ),
					$count
				)
			);
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CONTACTS ) );
		exit;
	}

	private function save_contact(): void {
		// Nonce verified by caller (handle_actions) via check_admin_referer( 'emerge_campaigns_save_contact' ).
		$id    = isset( $_POST['contact_id'] ) ? absint( wp_unslash( $_POST['contact_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$first = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$last  = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stat  = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : Contact::STATUS_SUBSCRIBED; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( '' === $email || ! is_email( $email ) ) {
			$this->error_notice( __( 'A valid email is required.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CONTACT_EDIT . ( $id > 0 ? '&id=' . $id : '' ) ) );
			exit;
		}

		if ( Contact::is_placeholder_address( $email ) ) {
			$this->error_notice( __( 'This address is a placeholder (flagged by another plugin), not a real mailbox, so it can’t be a contact.', 'emerge-mail' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin_Menu::PAGE_CONTACT_EDIT . ( $id > 0 ? '&id=' . $id : '' ) ) );
			exit;
		}

		if ( $id > 0 ) {
			$this->contacts->update(
				$id,
				array(
					'email'      => $email,
					'first_name' => $first,
					'last_name'  => $last,
					'status'     => $stat,
				)
			);
			$saved_id = $id;
		} else {
			$saved_id = $this->importer->add(
				array(
					'email'      => $email,
					'first_name' => $first,
					'last_name'  => $last,
					'status'     => $stat,
				)
			);
		}

		$this->success_notice( __( 'Contact saved.', 'emerge-mail' ) );
		wp_safe_redirect(
			admin_url(
				'admin.php?page=' . Admin_Menu::PAGE_CONTACT_EDIT . '&id=' . max( 0, $saved_id )
			)
		);
		exit;
	}

	public function render(): void {
		$id      = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$contact = $id > 0 ? $this->contacts->find( $id ) : null;

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( $contact ? __( 'Edit contact', 'emerge-mail' ) : __( 'Add contact', 'emerge-mail' ) ) . '</h1>';
		?>
		<form method="post">
			<?php wp_nonce_field( 'emerge_campaigns_save_contact' ); ?>
			<input type="hidden" name="contact_id" value="<?php echo esc_attr( (string) ( $contact->id ?? 0 ) ); ?>" />

			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><label for="email"><?php esc_html_e( 'Email', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="email" id="email" name="email" required class="regular-text"
								value="<?php echo esc_attr( $contact->email ?? '' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="first_name"><?php esc_html_e( 'First name', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="text" id="first_name" name="first_name" class="regular-text"
								value="<?php echo esc_attr( $contact->first_name ?? '' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="last_name"><?php esc_html_e( 'Last name', 'emerge-mail' ); ?></label></th>
						<td>
							<input type="text" id="last_name" name="last_name" class="regular-text"
								value="<?php echo esc_attr( $contact->last_name ?? '' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="status"><?php esc_html_e( 'Status', 'emerge-mail' ); ?></label></th>
						<td>
							<select id="status" name="status">
								<?php
								$current_status = $contact ? $contact->status : Contact::STATUS_SUBSCRIBED;
								foreach ( Contact::statuses() as $status_value ) {
									printf(
										'<option value="%1$s" %2$s>%3$s</option>',
										esc_attr( $status_value ),
										selected( $current_status, $status_value, false ),
										esc_html( ucfirst( $status_value ) )
									);
								}
								?>
							</select>
							<?php if ( $contact && ! $contact->is_mailable() && \Emerge_Mail\Plugin::instance()->platform()->is_linked() ) : ?>
								<p class="description"><?php esc_html_e( 'Emerge keeps the master list of who may be emailed. Setting this contact back to Subscribed here won’t change it there: someone who unsubscribed, bounced or complained is emailed again only after they sign up again through one of your Emerge signup forms.', 'emerge-mail' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( $contact ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Source', 'emerge-mail' ); ?></th>
							<td><code><?php echo esc_html( $contact->source ); ?></code>
								<?php if ( $contact->source_id ) : ?>
									(<?php echo esc_html( (string) $contact->source_id ); ?>)
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Consent basis', 'emerge-mail' ); ?></th>
							<td><?php echo esc_html( $contact->consent_basis ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Subscribed', 'emerge-mail' ); ?></th>
							<td><?php echo esc_html( $contact->subscribed_at ); ?></td>
						</tr>
						<?php if ( $contact->unsubscribed_at ) : ?>
							<tr>
								<th scope="row"><?php esc_html_e( 'Unsubscribed', 'emerge-mail' ); ?></th>
								<td><?php echo esc_html( $contact->unsubscribed_at ); ?></td>
							</tr>
						<?php endif; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php submit_button( __( 'Save contact', 'emerge-mail' ), 'primary', 'emerge_campaigns_save_contact' ); ?>
		</form>

		<?php if ( $contact ) : ?>
			<?php $this->render_segments_panel( $contact ); ?>
			<?php $this->render_send_history( $contact ); ?>
		<?php endif; ?>
		<?php
		echo '</div>';
	}

	private function render_segments_panel( Contact $contact ): void {
		$segment_ids = $this->segments->segments_for_contact( $contact->id );
		?>
		<h2><?php esc_html_e( 'Segments', 'emerge-mail' ); ?></h2>
		<?php if ( empty( $segment_ids ) ) : ?>
			<p><?php esc_html_e( 'This contact has no segment tags.', 'emerge-mail' ); ?></p>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Synced to Emerge as tags on the contact.', 'emerge-mail' ); ?></p>
			<ul class="ul-disc">
				<?php
				foreach ( $segment_ids as $segment_id ) {
					$segment = $this->segments->find( $segment_id );
					if ( ! $segment ) {
						continue;
					}
					printf( '<li>%s</li>', esc_html( $segment->name ) );
				}
				?>
			</ul>
		<?php endif; ?>
		<?php
	}

	private function render_send_history( Contact $contact ): void {
		$history = $this->stats->for_contact( $contact->id, 50 );
		?>
		<h2><?php esc_html_e( 'Send history', 'emerge-mail' ); ?></h2>
		<?php if ( empty( $history ) ) : ?>
			<p class="description"><?php esc_html_e( 'This contact hasn\'t received any campaign emails yet.', 'emerge-mail' ); ?></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped" style="max-width:780px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Campaign', 'emerge-mail' ); ?></th>
					<th><?php esc_html_e( 'Status', 'emerge-mail' ); ?></th>
					<th><?php esc_html_e( 'Sent at', 'emerge-mail' ); ?></th>
					<th><?php esc_html_e( 'Opens', 'emerge-mail' ); ?></th>
					<th><?php esc_html_e( 'Clicks', 'emerge-mail' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $history as $row ) : ?>
					<?php
					$url = add_query_arg(
						array(
							'page' => Admin_Menu::PAGE_CAMPAIGN_EDIT,
							'id'   => (int) $row['campaign_id'],
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $row['campaign_name'] ); ?></a></td>
						<td><?php echo esc_html( ucfirst( $row['status'] ) ); ?></td>
						<td><?php echo esc_html( $row['sent_at'] ?? '—' ); ?></td>
						<td><?php echo esc_html( (string) $row['opens'] ); ?></td>
						<td><?php echo esc_html( (string) $row['clicks'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private function success_notice( string $msg ): void {
		set_transient( 'emerge_campaigns_success', $msg, 30 );
	}

	private function error_notice( string $msg ): void {
		set_transient( 'emerge_campaigns_error', $msg, 30 );
	}
}
