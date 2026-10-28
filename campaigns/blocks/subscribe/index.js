/**
 * Emerge Subscribe block — editor side.
 *
 * No JSX, no build step: uses wp.element.createElement (aliased to `el`)
 * so this file ships as-is. Preview uses ServerSideRender so the form
 * displayed in the editor matches what the visitor will see.
 *
 * All actual form rendering lives in PHP (Subscribe_Renderer); this file
 * only wires up the editor controls.
 */
( function ( wp ) {
	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor || ! wp.components || ! wp.serverSideRender ) {
		return;
	}

	const { registerBlockType } = wp.blocks;
	const { createElement: el, Fragment } = wp.element;
	const { __ } = wp.i18n;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { PanelBody, TextControl, TextareaControl, ToggleControl } = wp.components;
	const ServerSideRender = wp.serverSideRender;

	registerBlockType( 'emerge-campaigns/subscribe', {
		edit( { attributes, setAttributes } ) {
			const blockProps = useBlockProps();

			const controls = el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Form copy', 'emerge-mail' ), initialOpen: true },
					el( TextControl, {
						label: __( 'Heading', 'emerge-mail' ),
						value: attributes.heading,
						onChange: ( value ) => setAttributes( { heading: value } ),
						__nextHasNoMarginBottom: true,
					} ),
					el( TextareaControl, {
						label: __( 'Description', 'emerge-mail' ),
						value: attributes.description,
						onChange: ( value ) => setAttributes( { description: value } ),
						rows: 2,
						__nextHasNoMarginBottom: true,
					} ),
					el( TextControl, {
						label: __( 'Button label', 'emerge-mail' ),
						value: attributes.button,
						onChange: ( value ) => setAttributes( { button: value } ),
						__nextHasNoMarginBottom: true,
					} ),
					el( ToggleControl, {
						label: __( 'Ask for first / last name', 'emerge-mail' ),
						checked: !! attributes.showName,
						onChange: ( value ) => setAttributes( { showName: !! value } ),
						__nextHasNoMarginBottom: true,
					} ),
					el( TextareaControl, {
						label: __( 'Consent line (optional)', 'emerge-mail' ),
						help: __( 'Optional disclosure shown under the form. Basic HTML allowed.', 'emerge-mail' ),
						value: attributes.consent,
						onChange: ( value ) => setAttributes( { consent: value } ),
						rows: 2,
						__nextHasNoMarginBottom: true,
					} )
				)
			);

			const preview = el( ServerSideRender, {
				block: 'emerge-campaigns/subscribe',
				attributes: attributes,
			} );

			return el( Fragment, null, controls, el( 'div', blockProps, preview ) );
		},
		// Server-rendered block — no save() output.
		save() {
			return null;
		},
	} );
} )( window.wp );
