<?php

namespace Emerge\Campaigns\Admin;

use Emerge\Campaigns\Plugin;
use Emerge\Campaigns\Templates\Merge_Tags;
use Emerge\Campaigns\Templates\Template;
use Emerge\Campaigns\Templates\Template_Post_Type;
use Emerge\Campaigns\Templates\Template_Renderer;
use Emerge\Campaigns\Templates\Template_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks up everything admin-side for the `ec_template` post type:
 *
 *   - Subject + preheader meta boxes above the block editor.
 *   - A "Send test" side meta box with a button that renders the template
 *     with stub merge data and wp_mails it to the current admin's email.
 *   - A merge-tag cheat-sheet meta box (clickable to copy to clipboard).
 *   - A `?page=` submenu entry under "Emerge Campaigns" linking to the
 *     standard CPT list (`edit.php?post_type=ec_template`).
 *
 * Save logic for the subject / preheader fields runs on `save_post_{cpt}`.
 */
class Template_Admin {

	private Template_Repository $templates;
	private Template_Renderer $renderer;
	private Merge_Tags $merge_tags;

	public function __construct() {
		$this->templates  = new Template_Repository();
		$this->merge_tags = new Merge_Tags();
		$this->renderer   = new Template_Renderer( $this->merge_tags );
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_submenu' ) );
		add_action( 'add_meta_boxes_' . Template_Post_Type::POST_TYPE, array( $this, 'register_meta_boxes' ) );
		add_action( 'save_post_' . Template_Post_Type::POST_TYPE, array( $this, 'save_meta' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'handle_test_send' ) );
		add_action( 'admin_notices', array( $this, 'maybe_render_notice' ) );

		// Replace the standard "Add title" placeholder with "Add subject"
		// since the template title doubles as the default email subject.
		add_filter( 'enter_title_here', array( $this, 'filter_enter_title_here' ), 10, 2 );

		// Row action + standalone handlers for duplicate and preview.
		add_filter( 'post_row_actions', array( $this, 'add_row_actions' ), 10, 2 );
		add_action( 'admin_post_emerge_campaigns_duplicate_template', array( $this, 'handle_duplicate' ) );
		add_action( 'admin_post_emerge_campaigns_preview_template', array( $this, 'handle_preview' ) );
	}

	public function filter_enter_title_here( string $placeholder, \WP_Post $post ): string {
		if ( Template_Post_Type::POST_TYPE === $post->post_type ) {
			return __( 'Add subject', 'emerge-mail' );
		}
		return $placeholder;
	}

	public function register_submenu(): void {
		add_submenu_page(
			Admin_Menu::PARENT,
			__( 'Templates', 'emerge-mail' ),
			__( 'Templates', 'emerge-mail' ),
			Plugin::CAPABILITY,
			'edit.php?post_type=' . Template_Post_Type::POST_TYPE
		);
	}

	public function register_meta_boxes(): void {
		add_meta_box(
			'emerge-campaigns-subject',
			__( 'Subject &amp; preview', 'emerge-mail' ),
			array( $this, 'render_subject_meta_box' ),
			Template_Post_Type::POST_TYPE,
			'normal',
			'high'
		);
		add_meta_box(
			'emerge-campaigns-test-send',
			__( 'Send test', 'emerge-mail' ),
			array( $this, 'render_test_send_meta_box' ),
			Template_Post_Type::POST_TYPE,
			'side',
			'default'
		);
		add_meta_box(
			'emerge-campaigns-merge-tags',
			__( 'Merge tags', 'emerge-mail' ),
			array( $this, 'render_merge_tags_meta_box' ),
			Template_Post_Type::POST_TYPE,
			'side',
			'default'
		);
	}

	public function render_subject_meta_box( \WP_Post $post ): void {
		wp_nonce_field( 'emerge_campaigns_template_meta', 'emerge_campaigns_template_meta_nonce' );
		$subject   = (string) get_post_meta( $post->ID, Template_Post_Type::META_SUBJECT, true );
		$preheader = (string) get_post_meta( $post->ID, Template_Post_Type::META_PREHEADER, true );
		?>
		<p>
			<label for="emerge_campaigns_subject"><strong><?php esc_html_e( 'Subject', 'emerge-mail' ); ?></strong></label><br />
			<input type="text"
				id="emerge_campaigns_subject"
				name="emerge_campaigns_subject"
				value="<?php echo esc_attr( $subject ); ?>"
				class="large-text"
				placeholder="<?php echo esc_attr( '' !== $post->post_title ? $post->post_title : __( 'e.g. Welcome to {{site_name}}, {{first_name}}', 'emerge-mail' ) ); ?>" />
			<span class="description"><?php esc_html_e( 'Leave blank to use the template title as the subject. Merge tags allowed.', 'emerge-mail' ); ?></span>
		</p>
		<p>
			<label for="emerge_campaigns_preheader"><strong><?php esc_html_e( 'Preview text', 'emerge-mail' ); ?></strong></label><br />
			<input type="text"
				id="emerge_campaigns_preheader"
				name="emerge_campaigns_preheader"
				value="<?php echo esc_attr( $preheader ); ?>"
				class="large-text"
				placeholder="<?php esc_attr_e( 'Optional. Shown after the subject in the inbox.', 'emerge-mail' ); ?>" />
		</p>
		<?php
	}

	public function render_test_send_meta_box( \WP_Post $post ): void {
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p class="description">' . esc_html__( 'Save the template once before previewing or sending a test.', 'emerge-mail' ) . '</p>';
			return;
		}
		$test_url = wp_nonce_url(
			add_query_arg(
				array(
					'emerge_campaigns_test_template' => $post->ID,
				),
				admin_url( 'post.php?post=' . $post->ID . '&action=edit' )
			),
			'emerge_campaigns_test_template_' . $post->ID
		);
		$preview_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'emerge_campaigns_preview_template',
					'post'   => $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			'emerge_campaigns_preview_template_' . $post->ID
		);
		$admin_email = (string) get_option( 'admin_email' );
		?>
		<p>
			<?php
			printf(
				/* translators: %s: admin email address */
				esc_html__( 'Test sends use placeholder merge values and go to %s.', 'emerge-mail' ),
				'<code>' . esc_html( $admin_email ) . '</code>'
			);
			?>
		</p>
		<p>
			<a href="<?php echo esc_url( $preview_url ); ?>" class="button button-secondary" target="_blank" rel="noopener"><?php esc_html_e( 'Preview', 'emerge-mail' ); ?></a>
			<a href="<?php echo esc_url( $test_url ); ?>" class="button button-primary"><?php esc_html_e( 'Send test email', 'emerge-mail' ); ?></a>
		</p>
		<?php
	}

	public function render_merge_tags_meta_box( \WP_Post $post ): void {
		unset( $post );
		echo '<p class="description">' . esc_html__( 'Paste these into the subject, preview text, or email body. Unknown tags are left untouched on send.', 'emerge-mail' ) . '</p>';
		echo '<ul style="margin:0; padding-left:18px;">';
		foreach ( $this->merge_tags->tag_catalog() as $tag => $label ) {
			printf(
				'<li><code>{{%1$s}}</code> — %2$s</li>',
				esc_html( $tag ),
				esc_html( $label )
			);
		}
		echo '</ul>';
	}

	/**
	 * @param int      $post_id
	 * @param \WP_Post $post
	 */
	public function save_meta( $post_id, $post ): void {
		if ( ! isset( $_POST['emerge_campaigns_template_meta_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['emerge_campaigns_template_meta_nonce'] ) ), 'emerge_campaigns_template_meta' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( Plugin::CAPABILITY, $post_id ) ) {
			return;
		}

		if ( isset( $_POST['emerge_campaigns_subject'] ) ) {
			update_post_meta(
				$post_id,
				Template_Post_Type::META_SUBJECT,
				sanitize_text_field( wp_unslash( $_POST['emerge_campaigns_subject'] ) )
			);
		}
		if ( isset( $_POST['emerge_campaigns_preheader'] ) ) {
			update_post_meta(
				$post_id,
				Template_Post_Type::META_PREHEADER,
				sanitize_text_field( wp_unslash( $_POST['emerge_campaigns_preheader'] ) )
			);
		}
	}

	public function handle_test_send(): void {
		if ( ! isset( $_GET['emerge_campaigns_test_template'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$post_id = absint( wp_unslash( $_GET['emerge_campaigns_test_template'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $post_id <= 0 ) {
			return;
		}
		check_admin_referer( 'emerge_campaigns_test_template_' . $post_id );

		if ( ! current_user_can( Plugin::CAPABILITY, $post_id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'emerge-mail' ) );
		}

		$template = $this->templates->find( $post_id );
		if ( ! $template ) {
			set_transient( 'emerge_campaigns_error', __( 'Template not found.', 'emerge-mail' ), 30 );
			$this->redirect_to_template( $post_id );
		}

		$to = sanitize_email( (string) get_option( 'admin_email' ) );
		if ( '' === $to ) {
			set_transient( 'emerge_campaigns_error', __( 'Set an admin email in WordPress settings first.', 'emerge-mail' ), 30 );
			$this->redirect_to_template( $post_id );
		}

		$rendered = $this->renderer->render( $template, $this->merge_tags->context_for_test_send() );
		// Renderer already falls back to template title when subject is empty;
		// the [Test] prefix here just makes the test send obvious in the inbox.
		$subject = sprintf( /* translators: %s: subject line */ __( '[Test] %s', 'emerge-mail' ), $rendered['subject'] );

		$sent = wp_mail(
			$to,
			$subject,
			$rendered['html'],
			array( 'Content-Type: text/html; charset=UTF-8' )
		);

		if ( $sent ) {
			set_transient(
				'emerge_campaigns_success',
				sprintf(
					/* translators: %s: recipient email */
					__( 'Test email sent to %s.', 'emerge-mail' ),
					$to
				),
				30
			);
		} else {
			set_transient( 'emerge_campaigns_error', __( 'Test email failed to send. Check your mailer configuration.', 'emerge-mail' ), 30 );
		}

		$this->redirect_to_template( $post_id );
	}

	public function maybe_render_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || Template_Post_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}
		foreach ( array( 'emerge_campaigns_success', 'emerge_campaigns_error' ) as $key ) {
			$msg = get_transient( $key );
			if ( ! $msg ) {
				continue;
			}
			delete_transient( $key );
			$class = str_contains( $key, 'error' ) ? 'notice-error' : 'notice-success';
			printf(
				'<div class="notice %s is-dismissible"><p>%s</p></div>',
				esc_attr( $class ),
				esc_html( (string) $msg )
			);
		}
	}

	private function redirect_to_template( int $post_id ): void {
		wp_safe_redirect( admin_url( 'post.php?post=' . $post_id . '&action=edit' ) );
		exit;
	}

	/**
	 * @param array<string, string> $actions
	 * @param \WP_Post              $post
	 * @return array<string, string>
	 */
	public function add_row_actions( array $actions, $post ): array {
		if ( ! ( $post instanceof \WP_Post ) || Template_Post_Type::POST_TYPE !== $post->post_type ) {
			return $actions;
		}
		if ( ! current_user_can( Plugin::CAPABILITY, $post->ID ) ) {
			return $actions;
		}

		$duplicate_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'emerge_campaigns_duplicate_template',
					'post'   => $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			'emerge_campaigns_duplicate_template_' . $post->ID
		);
		$preview_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'emerge_campaigns_preview_template',
					'post'   => $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			'emerge_campaigns_preview_template_' . $post->ID
		);

		// Inject in a sensible order: after Edit, before Trash.
		$ordered = array();
		foreach ( $actions as $key => $markup ) {
			$ordered[ $key ] = $markup;
			if ( 'edit' === $key ) {
				$ordered['emerge_duplicate'] = sprintf(
					'<a href="%s">%s</a>',
					esc_url( $duplicate_url ),
					esc_html__( 'Duplicate', 'emerge-mail' )
				);
				$ordered['emerge_preview'] = sprintf(
					'<a href="%s" target="_blank" rel="noopener">%s</a>',
					esc_url( $preview_url ),
					esc_html__( 'Preview', 'emerge-mail' )
				);
			}
		}
		return $ordered;
	}

	/**
	 * Copy a template (post + meta) into a new draft and redirect to its
	 * edit screen. Routed via admin-post.php so we can be reached from any
	 * admin page that links to it.
	 */
	public function handle_duplicate(): void {
		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $post_id <= 0 ) {
			wp_die( esc_html__( 'Missing template.', 'emerge-mail' ) );
		}
		check_admin_referer( 'emerge_campaigns_duplicate_template_' . $post_id );

		if ( ! current_user_can( Plugin::CAPABILITY, $post_id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'emerge-mail' ) );
		}

		$source = get_post( $post_id );
		if ( ! $source || Template_Post_Type::POST_TYPE !== $source->post_type ) {
			wp_die( esc_html__( 'Template not found.', 'emerge-mail' ) );
		}

		$new_id = wp_insert_post(
			array(
				'post_type'    => Template_Post_Type::POST_TYPE,
				'post_status'  => 'draft',
				/* translators: %s: original template title */
				'post_title'   => sprintf( __( '%s (copy)', 'emerge-mail' ), $source->post_title ),
				'post_content' => $source->post_content,
				'post_excerpt' => $source->post_excerpt,
			),
			true
		);
		if ( is_wp_error( $new_id ) || ! $new_id ) {
			set_transient( 'emerge_campaigns_error', __( 'Could not duplicate the template.', 'emerge-mail' ), 30 );
			wp_safe_redirect( admin_url( 'edit.php?post_type=' . Template_Post_Type::POST_TYPE ) );
			exit;
		}

		// Copy the meta fields we own. Skip core internals (`_edit_lock`, etc.).
		foreach ( array( Template_Post_Type::META_SUBJECT, Template_Post_Type::META_PREHEADER ) as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( '' !== $value ) {
				update_post_meta( $new_id, $key, $value );
			}
		}

		set_transient( 'emerge_campaigns_success', __( 'Template duplicated.', 'emerge-mail' ), 30 );
		wp_safe_redirect( admin_url( 'post.php?post=' . $new_id . '&action=edit' ) );
		exit;
	}

	/**
	 * Render the template with stub merge data and stream the HTML
	 * directly to the browser. Used by the "Preview" button to open the
	 * rendered email in a new tab.
	 *
	 * Output is the full email HTML (the renderer's wrapper + body), so
	 * the preview tab is a pixel-accurate representation of what the
	 * recipient sees — minus per-recipient personalization, which uses
	 * placeholder values.
	 */
	public function handle_preview(): void {
		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $post_id <= 0 ) {
			wp_die( esc_html__( 'Missing template.', 'emerge-mail' ) );
		}
		check_admin_referer( 'emerge_campaigns_preview_template_' . $post_id );

		if ( ! current_user_can( Plugin::CAPABILITY, $post_id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'emerge-mail' ) );
		}

		$template = $this->templates->find( $post_id );
		if ( ! $template ) {
			wp_die( esc_html__( 'Template not found.', 'emerge-mail' ) );
		}

		$rendered = $this->renderer->render( $template, $this->merge_tags->context_for_test_send() );

		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		echo $rendered['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Full rendered email HTML, intentionally streamed as-is.
		exit;
	}
}
