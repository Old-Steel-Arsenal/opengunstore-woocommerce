/**
 * OpenGunstore — editor registrations for the condition blocks.
 *
 * Provides edit()/ServerSideRender wrappers for:
 *   osa/condition-scale  — 5-tier condition standard grid
 *   osa/grade-chip       — single condition grade pill
 *
 * No build step. Registered via wp_register_script and
 * enqueue_block_editor_assets in FflCore\Plugin::boot().
 *
 * @package FflCore\Catalog
 */
( function ( wp ) {
	const { registerBlockType } = wp.blocks;
	const { createElement: el, Fragment } = wp.element;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const {
		PanelBody,
		TextControl,
		ToggleControl,
		SelectControl,
	} = wp.components;
	const ServerSideRender = wp.serverSideRender;
	const __ = wp.i18n.__;

	// Ensure the block category exists (also registered by the theme when active;
	// the duplicate-check makes both registrations safe).
	if ( wp.blocks.getCategories ) {
		const cats = wp.blocks.getCategories();
		if ( ! cats.find( ( c ) => c.slug === 'osa' ) ) {
			wp.blocks.setCategories( [
				{ slug: 'osa', title: 'Gun Store', icon: 'awards' },
				...cats,
			] );
		}
	}

	const make = ( name, controls ) => ( props ) => {
		const blockProps = useBlockProps();
		return el(
			Fragment,
			null,
			controls && el( InspectorControls, null, controls( props ) ),
			el( 'div', blockProps,
				el( ServerSideRender, {
					block: name,
					attributes: props.attributes,
				} )
			)
		);
	};

	registerBlockType( 'osa/grade-chip', {
		edit: make( 'osa/grade-chip', ( { attributes, setAttributes } ) =>
			el( PanelBody, { title: __( 'Grade', 'opengunstore' ) },
				el( TextControl, {
					label: __( 'Condition term (e.g. Excellent, Very Good)', 'opengunstore' ),
					help: __( 'Leave blank to auto-detect from the current product.', 'opengunstore' ),
					value: attributes.grade || '',
					onChange: ( v ) => setAttributes( { grade: v } ),
				} ),
				el( SelectControl, {
					label: __( 'Size', 'opengunstore' ),
					value: attributes.size || 'sm',
					options: [
						{ label: 'Small',  value: 'sm' },
						{ label: 'Medium', value: 'md' },
						{ label: 'Large',  value: 'lg' },
					],
					onChange: ( v ) => setAttributes( { size: v } ),
				} ),
				el( ToggleControl, {
					label: __( 'Overlay (absolute position)', 'opengunstore' ),
					checked: !! attributes.overlay,
					onChange: ( v ) => setAttributes( { overlay: !! v } ),
				} )
			)
		),
		save: () => null,
	} );

	registerBlockType( 'osa/condition-scale', {
		edit: make( 'osa/condition-scale', ( { attributes, setAttributes } ) =>
			el( PanelBody, { title: __( 'Condition', 'opengunstore' ) },
				el( TextControl, {
					label: __( 'Active grade (e.g. Excellent, Very Good)', 'opengunstore' ),
					help: __( 'Leave blank to auto-detect from the current product.', 'opengunstore' ),
					value: attributes.active || '',
					onChange: ( v ) => setAttributes( { active: v } ),
				} ),
				el( ToggleControl, {
					label: __( 'Show finish %', 'opengunstore' ),
					checked: attributes.showFinishPct !== false,
					onChange: ( v ) => setAttributes( { showFinishPct: !! v } ),
				} )
			)
		),
		save: () => null,
	} );
} )( window.wp );
