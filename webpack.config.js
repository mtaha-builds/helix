/**
 * Extends the @wordpress/scripts webpack config.
 *
 * - The size budget ignores index-rtl.css (an alternative to index.css that
 *   WordPress loads instead of it on RTL sites, never in addition) and the
 *   asset PHP manifest, so the budget reflects the bytes a browser downloads.
 * - The budget is raised to 512 KiB: this is a single admin-only app loaded on
 *   the Helix screens (never on the front end), served gzip-compressed.
 * - Route pages are lazy chunks (build/*.js). The default "style" cache group
 *   names chunks from the entry name, which lazy chunks do not have, so its
 *   name() falls back to webpack's own naming for them.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const webpack = require( 'webpack' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

/*
 * Feature isolation: a feature folder whose files import a relative module
 * that does not exist yet (work in progress) is left out of the build with a
 * warning, so one unfinished feature never breaks the build for everyone.
 * HELIX_SKIP_FEATURES=a,b skips features explicitly.
 */
const FEATURES_DIR = path.join( __dirname, 'assets/src/features' );
const EXTS = [ '', '.js', '.jsx', '.scss', '.css', '/index.js' ];

function brokenImports( dir ) {
	const missing = [];
	const walk = ( d ) => {
		fs.readdirSync( d, { withFileTypes: true } ).forEach( ( ent ) => {
			const full = path.join( d, ent.name );
			if ( ent.isDirectory() ) {
				walk( full );
				return;
			}
			if ( ! /\.jsx?$/.test( ent.name ) ) {
				return;
			}
			const src = fs.readFileSync( full, 'utf8' );
			const re = /(?:from\s+|import\s*\(\s*|import\s+)['"](\.{1,2}\/[^'"]+)['"]/g;
			let m;
			while ( ( m = re.exec( src ) ) ) {
				const target = path.resolve( path.dirname( full ), m[ 1 ] );
				if ( ! EXTS.some( ( e ) => fs.existsSync( target + e ) && fs.statSync( target + e ).isFile() ) ) {
					missing.push( path.relative( FEATURES_DIR, full ) + ' -> ' + m[ 1 ] );
				}
			}
		} );
	};
	walk( dir );
	return missing;
}

function skippedFeatures() {
	const skip = new Set(
		String( process.env.HELIX_SKIP_FEATURES || '' )
			.split( ',' )
			.map( ( x ) => x.trim() )
			.filter( Boolean )
	);
	if ( fs.existsSync( FEATURES_DIR ) ) {
		fs.readdirSync( FEATURES_DIR, { withFileTypes: true } ).forEach( ( ent ) => {
			if ( ! ent.isDirectory() || ent.name.charAt( 0 ) === '_' || skip.has( ent.name ) ) {
				return;
			}
			const dir = path.join( FEATURES_DIR, ent.name );
			if ( ! fs.existsSync( path.join( dir, 'index.js' ) ) ) {
				return;
			}
			const missing = brokenImports( dir );
			if ( missing.length ) {
				skip.add( ent.name );
				// eslint-disable-next-line no-console
				console.warn( '[helix] skipping feature "' + ent.name + '" (missing: ' + missing.join( ', ' ) + ')' );
			}
		} );
	}
	return skip;
}

const configs = Array.isArray( defaultConfig )
	? defaultConfig
	: [ defaultConfig ];

const BUDGET = 512 * 1024;

const SKIP = skippedFeatures();

const patched = configs.map( ( config ) => {
	const optimization = config.optimization || {};
	const splitChunks = optimization.splitChunks || {};
	const groups = splitChunks.cacheGroups || {};
	const style = groups.style
		? {
				...groups.style,
				name( _, chunks, cacheGroupKey ) {
					const named = chunks.find( ( c ) => c && c.name );
					if ( ! named ) {
						return undefined;
					}
					const n = named.name;
					return `${ path.posix.dirname( n ) }/${ cacheGroupKey }-${ path.posix.basename( n ) }`;
				},
		  }
		: undefined;
	return {
		...config,
		output: {
			...( config.output || {} ),
			chunkFilename: 'chunks/[name].[contenthash:8].js',
		},
		optimization: {
			...optimization,
			splitChunks: {
				...splitChunks,
				cacheGroups: style ? { ...groups, style } : groups,
			},
		},
		plugins: [
			...( config.plugins || [] ),
			...( SKIP.size
				? [
						new webpack.IgnorePlugin( {
							checkResource( resource, context ) {
								const full = path.resolve( context || '', resource );
								const rel = path.relative( FEATURES_DIR, full ).split( path.sep );
								return rel.length > 1 && rel[ 0 ] !== '..' && SKIP.has( rel[ 0 ] );
							},
						} ),
				  ]
				: [] ),
		],
		performance: {
			...( config.performance || {} ),
			maxAssetSize: BUDGET,
			maxEntrypointSize: BUDGET,
			assetFilter: ( file ) =>
				! /-rtl\.css$/.test( file ) && ! /\.(php|map)$/.test( file ),
		},
	};
} );

module.exports = Array.isArray( defaultConfig ) ? patched : patched[ 0 ];
