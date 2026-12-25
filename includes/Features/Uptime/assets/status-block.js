/**
 * Editor side of the "Helix status summary" block (helix/uptime-status).
 * Plain ES5 on WordPress globals, so it needs no build step. The block is
 * dynamic: the front end is rendered by PHP (StatusBlock::render_block).
 */
( function ( wp ) {
	if ( ! wp || ! wp.blocks || ! wp.element ) {
		return;
	}
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var be = wp.blockEditor || wp.editor;
	var c = wp.components;

	wp.blocks.registerBlockType( 'helix/uptime-status', {
		apiVersion: 2,
		title: __( 'Status summary', 'helix' ),
		description: __( 'Shows whether your monitored services are up, with 90-day uptime. Only monitors marked public in Helix > Uptime are listed, by their public label.', 'helix' ),
		category: 'widgets',
		icon: 'heart',
		keywords: [ __( 'uptime', 'helix' ), __( 'status', 'helix' ), 'helix' ],
		attributes: {
			title: { type: 'string', default: '' },
			showBars: { type: 'boolean', default: true },
		},
		supports: { html: false, align: [ 'wide' ] },
		edit: function ( props ) {
			var a = props.attributes;
			var blockProps = be && be.useBlockProps ? be.useBlockProps( { className: 'hlx-uptime-status-editor' } ) : { className: 'hlx-uptime-status-editor' };
			return el(
				'div',
				blockProps,
				be && be.InspectorControls && c
					? el(
							be.InspectorControls,
							null,
							el(
								c.PanelBody,
								{ title: __( 'Status summary', 'helix' ) },
								el( c.TextControl, {
									label: __( 'Heading', 'helix' ),
									value: a.title,
									onChange: function ( v ) {
										props.setAttributes( { title: v } );
									},
								} ),
								el( c.ToggleControl, {
									label: __( 'Show 30-day bars', 'helix' ),
									checked: !! a.showBars,
									onChange: function ( v ) {
										props.setAttributes( { showBars: v } );
									},
								} )
							)
					  )
					: null,
				el(
					'div',
					{ style: { border: '1px dashed currentColor', borderRadius: '8px', padding: '16px', opacity: 0.85 } },
					el( 'strong', null, a.title || __( 'Status summary', 'helix' ) ),
					el(
						'p',
						{ style: { margin: '8px 0 0' } },
						__( 'Live status from Helix uptime monitoring appears here on the published page. It lists only monitors you marked "Show on status summary", by their public label, never their address.', 'helix' )
					)
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
