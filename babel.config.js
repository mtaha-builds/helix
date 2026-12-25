/**
 * Babel config: WordPress preset, but JSX compiles to
 * wp.element.createElement (classic runtime) instead of react/jsx-runtime,
 * so the bundle only depends on the wp-element script handle and works on
 * WordPress 6.2+ (react-jsx-runtime only exists since 6.6).
 * The inline plugin adds the import automatically to every file with JSX.
 */
function autoImportElement( { types: t } ) {
	return {
		name: 'stethoscope-auto-import-element',
		visitor: {
			Program( path ) {
				let hasJsx = false;
				path.traverse( {
					JSXElement( p ) {
						hasJsx = true;
						p.stop();
					},
					JSXFragment( p ) {
						hasJsx = true;
						p.stop();
					},
				} );
				if ( ! hasJsx ) {
					return;
				}
				path.unshiftContainer(
					'body',
					t.importDeclaration(
						[
							t.importSpecifier(
								t.identifier( '__sthCreateElement' ),
								t.identifier( 'createElement' )
							),
							t.importSpecifier(
								t.identifier( '__sthFragment' ),
								t.identifier( 'Fragment' )
							),
						],
						t.stringLiteral( '@wordpress/element' )
					)
				);
			},
		},
	};
}

module.exports = ( api ) => {
	api.cache( true );
	return {
		presets: [ '@wordpress/babel-preset-default' ],
		plugins: [
			autoImportElement,
			[
				'@babel/plugin-transform-react-jsx',
				{
					runtime: 'classic',
					pragma: '__sthCreateElement',
					pragmaFrag: '__sthFragment',
					useSpread: true,
				},
			],
		],
	};
};
