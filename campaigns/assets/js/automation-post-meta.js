/**
 * "Skip automation trigger" checkbox in the block editor's post sidebar.
 *
 * No JSX, no build step: uses wp.element.createElement (aliased to `el`),
 * same convention as blocks/subscribe/index.js. Only enqueued on the `post`
 * post type (see Post_Trigger::enqueue_editor_assets() in PHP), but still
 * checks the current post type here too as a defensive no-op elsewhere.
 *
 * Reads/writes the `_emerge_campaigns_skip_automation` post meta registered
 * by Post_Trigger::register_meta() — checked (post-publish, on `shutdown`)
 * by Post_Trigger::evaluate() to exclude this post from every "new post
 * published" automation.
 */
( function ( wp ) {
	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.components || ! wp.data || ! wp.i18n ) {
		return;
	}
	// WordPress 6.6 moved PluginDocumentSettingPanel from the `wp-edit-post`
	// package to `wp-editor`; the old location still works but is deprecated.
	// Prefer the new one when present, fall back for older core versions
	// (this plugin supports down to WP 6.0).
	const PanelComponent = ( wp.editor && wp.editor.PluginDocumentSettingPanel )
		|| ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	if ( ! PanelComponent ) {
		return;
	}

	const { registerPlugin } = wp.plugins;
	const { createElement: el } = wp.element;
	const { CheckboxControl } = wp.components;
	const { useSelect, useDispatch } = wp.data;
	const { __ } = wp.i18n;

	const META_KEY = '_emerge_campaigns_skip_automation';

	function SkipAutomationPanel() {
		const { postType, meta } = useSelect( function ( select ) {
			const editor = select( 'core/editor' );
			return {
				postType: editor.getCurrentPostType(),
				meta: editor.getEditedPostAttribute( 'meta' ) || {},
			};
		}, [] );

		if ( 'post' !== postType ) {
			return null;
		}

		const { editPost } = useDispatch( 'core/editor' );

		return el(
			PanelComponent,
			{ name: 'emerge-campaigns-skip-automation', title: __( 'Emerge Automations', 'emerge-mail' ) },
			el( CheckboxControl, {
				label: __( 'Skip automation trigger', 'emerge-mail' ),
				help: __( 'When checked, publishing this post will not fire any "new post published" automation.', 'emerge-mail' ),
				checked: !! meta[ META_KEY ],
				onChange: function ( value ) {
					editPost( { meta: Object.assign( {}, meta, { [ META_KEY ]: !! value } ) } );
				},
				__nextHasNoMarginBottom: true,
			} )
		);
	}

	registerPlugin( 'emerge-campaigns-skip-automation', {
		render: SkipAutomationPanel,
	} );
} )( window.wp );
