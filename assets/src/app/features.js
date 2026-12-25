/**
 * Feature registry. Every folder assets/src/features/<id>/index.js (folders
 * starting with "_" are ignored) default-exports a manifest:
 *
 * {
 *   id, title, icon, tier: 'core' | 'early-access',
 *   routes:   [ { path, title, component } ],      // component: lazy( () => import( './Page' ) )
 *   nav:      [ { path, label, icon?, group, order } ],
 *   dashboard:[ { id, order, span: 1|2|3, component } ],
 *   commands: [ { id, label, keywords?, icon?, path? | run?( shell ) } ],
 *   settings: { component, order, title? },
 *   issueActions: [ { id, label, icon?, when?( issue ), run( issue, shell ) } ],
 *   globalPanels: [ { id, component } ],
 * }
 *
 * A manifest that fails to load is skipped (logged), never breaking the app.
 */
import { __ } from '@wordpress/i18n';

export const NAV_GROUPS = [
	{ id: 'overview', label: __( 'Overview', 'helix' ) },
	{ id: 'monitor', label: __( 'Monitor', 'helix' ) },
	{ id: 'improve', label: __( 'Improve', 'helix' ) },
	{ id: 'protect', label: __( 'Protect', 'helix' ) },
	{ id: 'agency', label: __( 'Agency', 'helix' ) },
	{ id: 'system', label: __( 'System', 'helix' ) },
];

const byOrder = ( a, b ) =>
	( a.order === undefined ? 50 : a.order ) -
	( b.order === undefined ? 50 : b.order );

function normPath( p ) {
	const s = '/' + String( p || '' ).replace( /^\/+|\/+$/g, '' );
	return s;
}

function load() {
	const out = [];
	let ctx = null;
	try {
		ctx = require.context( '../features', true, /^\.\/[^/_][^/]*\/index\.js$/ );
	} catch ( e ) {
		return out;
	}
	ctx.keys()
		.sort()
		.forEach( ( key ) => {
			try {
				const mod = ctx( key );
				const m = mod && ( mod.default || mod );
				if ( ! m || ! m.id ) {
					return;
				}
				out.push( m );
			} catch ( e ) {
				// eslint-disable-next-line no-console
				console.error( '[Helix] feature failed to load', key, e );
			}
		} );
	return out;
}

// helixData.features: [ { id, enabled } ] (or a map id => bool|{enabled}).
const enabledMap = () => {
	const d = window.helixData || {};
	if ( Array.isArray( d.features ) ) {
		const map = {};
		d.features.forEach( ( f ) => {
			if ( f && f.id ) {
				map[ f.id ] = f.enabled !== false;
			}
		} );
		return map;
	}
	return d.features && typeof d.features === 'object' ? d.features : null;
};

function isEnabled( m ) {
	const map = enabledMap();
	if ( ! map || ! Object.prototype.hasOwnProperty.call( map, m.id ) ) {
		return true;
	}
	const v = map[ m.id ];
	return v === true || ( v && v.enabled !== false );
}

let cache = null;

export function getFeatures() {
	if ( cache ) {
		return cache;
	}
	const features = load().filter( isEnabled );
	const routes = [];
	const nav = [];
	const dashboard = [];
	const commands = [];
	const settings = [];
	const issueActions = [];
	const globalPanels = [];
	features.forEach( ( f ) => {
		( f.routes || [] ).forEach( ( r ) => {
			if ( r && r.component ) {
				routes.push( { ...r, path: normPath( r.path ), feature: f.id, tier: f.tier } );
			}
		} );
		( f.nav || [] ).forEach( ( n ) =>
			nav.push( {
				icon: f.icon,
				group: 'improve',
				...n,
				path: normPath( n.path ),
				feature: f.id,
				tier: f.tier,
			} )
		);
		( f.dashboard || [] ).forEach( ( d ) =>
			dashboard.push( { span: 1, ...d, feature: f.id } )
		);
		( f.commands || [] ).forEach( ( c ) =>
			commands.push( { icon: f.icon, ...c, feature: f.id } )
		);
		if ( f.settings && f.settings.component ) {
			settings.push( {
				title: f.title,
				icon: f.icon,
				...f.settings,
				feature: f.id,
				tier: f.tier,
			} );
		}
		( f.issueActions || [] ).forEach( ( a ) =>
			issueActions.push( { ...a, feature: f.id } )
		);
		( f.globalPanels || [] ).forEach( ( p ) =>
			globalPanels.push( { ...p, feature: f.id } )
		);
	} );
	// Longest static paths first so '/a/b' wins over '/a/:id'.
	routes.sort( ( a, b ) => b.path.length - a.path.length );
	nav.sort( byOrder );
	dashboard.sort( byOrder );
	settings.sort( byOrder );
	cache = {
		features,
		routes,
		nav,
		dashboard,
		commands,
		settings,
		issueActions,
		globalPanels,
	};
	return cache;
}

/**
 * Match a path against the registered routes. Supports ':param' segments.
 * Returns { route, params } or null.
 */
export function matchRoute( path ) {
	const p = normPath( path );
	const parts = p.split( '/' );
	const { routes } = getFeatures();
	for ( let i = 0; i < routes.length; i++ ) {
		const r = routes[ i ];
		if ( r.path === p ) {
			return { route: r, params: {} };
		}
	}
	for ( let i = 0; i < routes.length; i++ ) {
		const r = routes[ i ];
		if ( r.path.indexOf( ':' ) === -1 ) {
			continue;
		}
		const rp = r.path.split( '/' );
		if ( rp.length !== parts.length ) {
			continue;
		}
		const params = {};
		let ok = true;
		for ( let j = 0; j < rp.length; j++ ) {
			if ( rp[ j ].charAt( 0 ) === ':' ) {
				params[ rp[ j ].slice( 1 ) ] = decodeURIComponent( parts[ j ] );
			} else if ( rp[ j ] !== parts[ j ] ) {
				ok = false;
				break;
			}
		}
		if ( ok ) {
			return { route: r, params };
		}
	}
	return null;
}

export function navGroups() {
	const { nav } = getFeatures();
	return NAV_GROUPS.map( ( g ) => ( {
		...g,
		items: nav.filter( ( n ) => n.group === g.id ),
	} ) ).filter( ( g ) => g.items.length );
}
