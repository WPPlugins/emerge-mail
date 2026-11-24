<?php

namespace Emerge\Campaigns\Campaigns;

use Emerge\Campaigns\Analytics\Event;
use Emerge\Campaigns\Analytics\Event_Repository;
use Emerge\Campaigns\Contacts\Contact_Repository;
use Emerge\Campaigns\Contacts\Unsubscribe_Repository;
use Emerge\Campaigns\Templates\Merge_Tags;
use Emerge\Campaigns\Templates\Template_Renderer;
use Emerge\Campaigns\Templates\Template_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Public, no-auth endpoints invoked by recipients clicking on tokenized
 * URLs in their emails.
 *
 *   ?emerge_unsubscribe=<token>  — per-recurring-series opt-out. For a
 *                                  child / parent recurring send, the
 *                                  click marks the recipient as opted out
 *                                  of the series (parent campaign id)
 *                                  and shows a confirmation page. For a
 *                                  one-off campaign, no action is taken —
 *                                  the confirmation page explains why.
 *                                  Honors RFC 8058 one-click POST too.
 *   ?emerge_prefs=<token>        — sitewide preferences page. GET renders
 *                                  the page with a single "stop all
 *                                  non-transactional communication" button.
 *                                  POST with emerge_action=unsubscribe_all
 *                                  flips the contact's global status.
 *   ?emerge_view=<token>         — render the campaign's HTML in the browser.
 *
 * Tokens are looked up against `ec_sends.token` (per-recipient, never
 * reused). An unknown / preview token degrades gracefully to a generic
 * message instead of leaking implementation details.
 */
class Public_Endpoints {

	public function __construct(
		private ?Send_Repository $sends = null,
		private ?Contact_Repository $contacts = null,
		private ?Campaign_Repository $campaigns = null,
		private ?Template_Repository $templates = null,
		private ?Template_Renderer $renderer = null,
		private ?Merge_Tags $merge_tags = null,
		private ?Event_Repository $events = null,
		private ?Unsubscribe_Repository $unsubscribes = null,
	) {
		$this->sends        ??= new Send_Repository();
		$this->contacts     ??= new Contact_Repository();
		$this->campaigns    ??= new Campaign_Repository();
		$this->templates    ??= new Template_Repository();
		$this->merge_tags   ??= new Merge_Tags();
		$this->renderer     ??= new Template_Renderer( $this->merge_tags );
		$this->events       ??= new Event_Repository();
		$this->unsubscribes ??= new Unsubscribe_Repository();
	}

	public function register(): void {
		add_action( 'init', array( $this, 'route' ) );
	}

	public function route(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Public endpoints authenticated by per-send token, not by nonce.
		if ( isset( $_GET['emerge_unsubscribe'] ) ) {
			$this->handle_unsubscribe( sanitize_text_field( wp_unslash( (string) $_GET['emerge_unsubscribe'] ) ) );
		}
		if ( isset( $_GET['emerge_prefs'] ) ) {
			$this->handle_prefs( sanitize_text_field( wp_unslash( (string) $_GET['emerge_prefs'] ) ) );
		}
		if ( isset( $_GET['emerge_view'] ) ) {
			$this->handle_view( sanitize_text_field( wp_unslash( (string) $_GET['emerge_view'] ) ) );
		}
		// phpcs:enable
	}

	/**
	 * Per-recurring-series opt-out. Looks up the send → campaign → resolves
	 * the "series" id (parent_campaign_id for children, own id for the
	 * original recurring parent, null for one-offs). Honors GET visits as
	 * a click confirmation AND POST one-click submissions (RFC 8058).
	 */
	private function handle_unsubscribe( string $token ): void {
		$send = $this->sends->find_by_token( $token );
		if ( ! $send ) {
			$this->respond_simple_page(
				__( 'Unsubscribe', 'emerge-mail' ),
				__( 'This unsubscribe link is no longer valid. If you continue to receive emails, please reply to one of them and we will remove you manually.', 'emerge-mail' )
			);
		}

		$campaign = $this->campaigns->find( (int) $send['campaign_id'] );
		$contact  = $this->contacts->find( (int) $send['contact_id'] );
		if ( ! $campaign || ! $contact ) {
			$this->respond_simple_page(
				__( 'Unsubscribe', 'emerge-mail' ),
				__( 'This unsubscribe link is no longer valid.', 'emerge-mail' )
			);
		}

		$target_parent_id = $campaign->target_parent_id();

		// Always record the click — even if the contact is already opted
		// out, the signal is worth keeping for analytics.
		$this->events->record(
			array(
				'send_id'     => (int) $send['id'],
				'campaign_id' => (int) $send['campaign_id'],
				'contact_id'  => (int) $send['contact_id'],
				'type'        => Event::TYPE_UNSUBSCRIBE,
			)
		);

		if ( null === $target_parent_id ) {
			// One-off campaign: no recurring subscription to cancel. Be
			// explicit so users (and Gmail's one-click handler) understand
			// nothing was done.
			$this->respond_simple_page(
				__( 'Unsubscribe', 'emerge-mail' ),
				__( 'This was a one-time email and not part of a recurring series, so there is no subscription to cancel. You won\'t receive this same email again.', 'emerge-mail' ),
				$this->prefs_footer_html( $token )
			);
		}

		$this->unsubscribes->record( (int) $contact->id, (int) $target_parent_id );

		$series_label = $this->resolve_series_label( $target_parent_id, $campaign );

		$this->respond_simple_page(
			__( 'Unsubscribed', 'emerge-mail' ),
			sprintf(
				/* translators: %s: name of the recurring series the recipient just opted out of */
				__( 'You won\'t receive any more emails from "%s". If you didn\'t mean to unsubscribe, please contact us and we\'ll re-subscribe you.', 'emerge-mail' ),
				$series_label
			),
			$this->prefs_footer_html( $token )
		);
	}

	/**
	 * Sitewide preferences page. GET shows the current sitewide state and
	 * a single button to opt the contact out of ALL non-transactional
	 * communication. POST (with the matching emerge_action field) executes
	 * the opt-out and shows the confirmation state.
	 */
	private function handle_prefs( string $token ): void {
		$send = $this->sends->find_by_token( $token );
		if ( ! $send ) {
			$this->respond_simple_page(
				__( 'Email preferences', 'emerge-mail' ),
				__( 'This preferences link is no longer valid. If you continue to receive emails, please reply to one of them and we will remove you manually.', 'emerge-mail' )
			);
		}

		$contact = $this->contacts->find( (int) $send['contact_id'] );
		if ( ! $contact ) {
			$this->respond_simple_page(
				__( 'Email preferences', 'emerge-mail' ),
				__( 'This preferences link is no longer valid.', 'emerge-mail' )
			);
		}

		$site_name = $this->site_name();

		// POST path: execute global opt-out if the user clicked the button.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Token-authenticated public endpoint.
		$posted_action = isset( $_POST['emerge_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['emerge_action'] ) ) : '';
		if ( 'unsubscribe_all' === $posted_action && 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : '' ) ) {
			if ( $contact->is_mailable() ) {
				$this->contacts->unsubscribe( (int) $contact->id );
			}
			$this->respond_simple_page(
				__( 'Unsubscribed from all', 'emerge-mail' ),
				sprintf(
					/* translators: %s: site name */
					__( 'You won\'t receive any more marketing or campaign emails from %s. Transactional messages your account requires (password resets, order receipts) may still be sent. If you change your mind, contact us and we\'ll re-subscribe you.', 'emerge-mail' ),
					$site_name
				)
			);
		}

		// GET path: show the preferences page with the action form.
		$body_text = $contact->is_mailable()
			? sprintf(
				/* translators: %s: site name */
				__( 'If you no longer want to receive marketing or campaign emails from %s, click the button below. Transactional messages your account requires (password resets, order receipts) will still be sent.', 'emerge-mail' ),
				$site_name
			)
			: sprintf(
				/* translators: %s: site name */
				__( 'You are already unsubscribed from all marketing and campaign emails from %s.', 'emerge-mail' ),
				$site_name
			);

		$form_html = '';
		if ( $contact->is_mailable() ) {
			$form_html = sprintf(
				'<form method="post" action="%s" style="margin-top:24px;">'
					. '<input type="hidden" name="emerge_action" value="unsubscribe_all" />'
					. '<button type="submit" class="emerge-btn">%s</button>'
					. '</form>',
				esc_url( $this->prefs_url( $token ) ),
				esc_html__( 'I don\'t want any non-transactional communication from this website', 'emerge-mail' )
			);
		}

		$this->respond_simple_page(
			sprintf(
				/* translators: %s: site name */
				__( 'Email preferences for %s', 'emerge-mail' ),
				$site_name
			),
			$body_text,
			$form_html
		);
	}

	private function handle_view( string $token ): void {
		$send = $this->sends->find_by_token( $token );
		if ( ! $send ) {
			$this->respond_simple_page(
				__( 'View in browser', 'emerge-mail' ),
				__( 'This preview link is no longer valid.', 'emerge-mail' )
			);
		}

		$campaign = $this->campaigns->find( (int) $send['campaign_id'] );
		$contact  = $this->contacts->find( (int) $send['contact_id'] );
		if ( ! $campaign || ! $contact ) {
			$this->respond_simple_page(
				__( 'View in browser', 'emerge-mail' ),
				__( 'This preview link is no longer valid.', 'emerge-mail' )
			);
		}

		$template = $this->templates->find( $campaign->template_id );
		if ( ! $template ) {
			$this->respond_simple_page(
				__( 'View in browser', 'emerge-mail' ),
				__( 'The template for this campaign is no longer available.', 'emerge-mail' )
			);
		}

		// Match the issue number that the original send used, so the
		// view-in-browser version of a recurring email shows "#10" the
		// same way the recipient's inbox does.
		$issue_number = $this->campaigns->recurrence_issue_number( $campaign );
		$context      = array_merge( $this->merge_tags->context_for_contact( $contact, $token, $issue_number ), $this->merge_tags->campaign_post_tags( $campaign->id ) );
		$rendered     = $this->renderer->render( $template, $context );

		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		echo $rendered['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered email HTML intentionally streamed as-is.
		exit;
	}

	/**
	 * Display label for a recurring series. Tries the parent campaign's name
	 * first; falls back to the current campaign's name if the parent row was
	 * deleted (rare — parent deletion doesn't cascade to children).
	 */
	private function resolve_series_label( int $target_parent_id, Campaign $current_campaign ): string {
		if ( $target_parent_id === $current_campaign->id ) {
			return $current_campaign->name;
		}
		$parent = $this->campaigns->find( $target_parent_id );
		return $parent ? $parent->name : $current_campaign->name;
	}

	private function site_name(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	private function prefs_url( string $token ): string {
		return home_url( '/?emerge_prefs=' . rawurlencode( $token ) );
	}

	/**
	 * Footer block linking to the sitewide preferences page. Empty string
	 * if the token is the "preview" placeholder (the link would 404).
	 */
	private function prefs_footer_html( string $token ): string {
		if ( '' === $token || 'preview' === $token ) {
			return '';
		}
		return sprintf(
			'<div class="emerge-footer"><a href="%s">%s</a></div>',
			esc_url( $this->prefs_url( $token ) ),
			esc_html(
				sprintf(
					/* translators: %s: site name */
					__( 'Manage sitewide preferences for %s', 'emerge-mail' ),
					$this->site_name()
				)
			)
		);
	}

	/**
	 * Render a centered card with title + body, with optional extra HTML
	 * (form / footer) appended inside the card. Body is text-only and gets
	 * escaped; extras are caller-built HTML and must be escaped by the
	 * caller. Exits.
	 */
	private function respond_simple_page( string $title, string $body, string $extras_html = '' ): void {
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		// Standalone HTML response — lives outside the WordPress template
		// hierarchy (no theme, no wp_head / wp_footer). We still go through the
		// enqueue pipeline (register + enqueue + wp_print_styles) rather than
		// emitting a raw <link>, so the stylesheet is handled by WordPress and
		// versioned via EMERGE_CAMPAIGNS_VERSION for cache-busting on upgrade.
		$style_handle = 'emerge-campaigns-public-endpoint';
		wp_enqueue_style(
			$style_handle,
			EMERGE_CAMPAIGNS_URL . 'assets/css/public-endpoint.css',
			array(),
			EMERGE_CAMPAIGNS_VERSION
		);
		?><!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8" />
	<title><?php echo esc_html( $title ); ?></title>
	<meta name="viewport" content="width=device-width,initial-scale=1" />
	<?php wp_print_styles( $style_handle ); ?>
</head>
<body>
	<div class="wrap">
		<h1><?php echo esc_html( $title ); ?></h1>
		<p><?php echo esc_html( $body ); ?></p>
		<?php echo $extras_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Caller-built HTML (form / footer); each builder escapes its inputs. ?>
	</div>
</body>
</html>
<?php
		exit;
	}
}
