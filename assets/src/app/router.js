/**
 * Tiny router: the page comes from data-page / ?page=helix-*, in-app
 * navigation pushes the real submenu URL so reload and back/forward work, and
 * the WordPress admin menu highlight follows the current page.
 */
import { useEffect, useState } from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';
import { __ } from '@wordpress/i18n';

export const PAGES = [
	{
		key: 'dashboard',
		slug: 'helix',
		label: __( 'Overview', 'helix' ),
		icon: 'heart',
	},
	{
		key: 'scan',
		slug: 'helix-scan',
		label: __( 'Run diagnostics', 'helix' ),
		icon: 'scan',
	},
	{
		key: 'issues',
		slug: 'helix-issues',
		label: __( 'Issues', 'helix' ),
		icon: 'bug',
	},
	{
		key: 'security',
		slug: 'helix-security',
		label: __( 'Security', 'helix' ),
		icon: 'shield',
	},
	{
		key: 'performance',
		slug: 'helix-performance',
		label: __( 'Performance', 'helix' ),
		icon: 'gauge',
	},
	{
		key: 'database',
		slug: 'helix-database',
		label: __( 'Database', 'helix' ),
		icon: 'database',
	},
	{
		key: 'snapshots',
		slug: 'helix-snapshots',
		label: __( 'Snapshots', 'helix' ),
		icon: 'history',
	},
	{
		key: 'reports',
		slug: 'helix-reports',
		label: __( 'Reports', 'helix' ),
		icon: 'download',
	},
	{
		key: 'monitoring',
		slug: 'helix-monitoring',
		label: __( 'Monitoring', 'helix' ),
		icon: 'bell',
	},
	{
		key: 'settings',
		slug: 'helix-settings',
		label: __( 'Settings', 'helix' ),
		icon: 'settings',
	},
];

const BY_KEY = {};
const BY_SLUG = {};
PAGES.forEach( ( p ) => {
	BY_KEY[ p.key ] = p;
	BY_SLUG[ p.slug ] = p;
} );

function data() {
	return window.helixData || {};
}

/**
 * Accepts a page key ('scan'), a menu slug ('helix-scan') or a feature
 * route path ('/vulnerabilities', '/'). Paths that match a core page key
 * resolve to that page (so '/issues' keeps its submenu URL); other paths
 * live under ?page=helix&p=<path>.
 */
export function resolvePage( value ) {
	if ( ! value ) {
		return null;
	}
	let v = String( value );
	if ( v.charAt( 0 ) === '/' ) {
		const key = v.replace( /^\/+|\/+$/g, '' ) || 'dashboard';
		if ( BY_KEY[ key ] ) {
			return BY_KEY[ key ];
		}
		v = '/' + key;
		return { key: v, slug: 'helix', path: v, label: '', icon: '' };
	}
	if ( BY_KEY[ v ] ) {
		return BY_KEY[ v ];
	}
	if ( BY_SLUG[ v ] ) {
		return BY_SLUG[ v ];
	}
	if ( BY_SLUG[ 'helix-' + v ] ) {
		return BY_SLUG[ 'helix-' + v ];
	}
	return null;
}

export function pageBaseUrl( page ) {
	const p = resolvePage( page ) || BY_KEY.dashboard;
	if ( p.path ) {
		return addQueryArgs( pageBaseUrl( 'dashboard' ), { p: p.path } );
	}
	const pages = data().pages || {};
	const known = pages[ p.slug ] || pages[ p.key ];
	if ( known ) {
		return known;
	}
	const admin =
		data().adminUrl || window.location.pathname.replace( /[^/]*$/, '' );
	return addQueryArgs( admin.replace( /\/?$/, '/' ) + 'admin.php', {
		page: p.slug,
	} );
}

function cleanParams( params ) {
	const out = {};
	Object.keys( params || {} ).forEach( ( k ) => {
		const v = params[ k ];
		if ( v !== undefined && v !== null && v !== '' && k !== 'page' && k !== 'p' ) {
			out[ k ] = v;
		}
	} );
	return out;
}

export function pageUrl( page, params = {} ) {
	return addQueryArgs( pageBaseUrl( page ), cleanParams( params ) );
}

function readLocation() {
	const search = new URLSearchParams( window.location.search );
	const params = {};
	search.forEach( ( v, k ) => {
		if ( k !== 'page' && k !== 'p' ) {
			params[ k ] = v;
		}
	} );
	const path = search.get( 'p' );
	const fromUrl = resolvePage(
		path && path.charAt( 0 ) === '/' ? path : search.get( 'page' )
	);
	return { page: fromUrl ? fromUrl.key : null, params };
}

let current = { page: 'dashboard', params: {} };
const listeners = new Set();

function emit() {
	listeners.forEach( ( fn ) => fn( current ) );
}

/** Initialise from the mount node (data-page) and the URL. */
export function initRouter( initialPage ) {
	const loc = readLocation();
	const fromAttr = resolvePage( initialPage );
	current = {
		page: loc.page || ( fromAttr ? fromAttr.key : 'dashboard' ),
		params: loc.params,
	};
	window.addEventListener( 'popstate', () => {
		const next = readLocation();
		current = { page: next.page || 'dashboard', params: next.params };
		syncAdminMenu( current.page );
		syncTitle( current.page );
		emit();
	} );
	syncAdminMenu( current.page );
	return current;
}

export function getRoute() {
	return current;
}

/**
 * Navigate to an app page.
 *
 * @param {string}  page    Page key or menu slug.
 * @param {Object}  params  Query parameters.
 * @param {Object}  options { replace: bool, scroll: bool }.
 */
export function navigate( page, params = {}, options = {} ) {
	const p = resolvePage( page ) || BY_KEY.dashboard;
	const clean = cleanParams( params );
	const url = pageUrl( p.key, clean );
	const state = { helix: true, page: p.key };
	try {
		if ( options.replace ) {
			window.history.replaceState( state, '', url );
		} else {
			window.history.pushState( state, '', url );
		}
	} catch ( e ) {
		window.location.href = url;
		return;
	}
	const pageChanged = p.key !== current.page;
	current = { page: p.key, params: clean };
	syncAdminMenu( p.key );
	syncTitle( p.key );
	emit();
	if ( pageChanged && options.scroll !== false ) {
		window.scrollTo( 0, 0 );
	}
}

/** Replace query parameters of the current page (filters, tabs …). */
export function setParams( params, options = { replace: true } ) {
	navigate(
		current.page,
		{ ...current.params, ...params },
		{ scroll: false, ...options }
	);
}

export function useRoute() {
	const [ route, setRoute ] = useState( current );
	useEffect( () => {
		const fn = ( r ) => setRoute( { ...r } );
		listeners.add( fn );
		setRoute( { ...current } );
		return () => listeners.delete( fn );
	}, [] );
	return route;
}

/** Click handler helper: lets modified clicks open new tabs normally. */
export function linkHandler( page, params ) {
	return ( event ) => {
		if (
			event.defaultPrevented ||
			event.button !== 0 ||
			event.metaKey ||
			event.ctrlKey ||
			event.shiftKey ||
			event.altKey
		) {
			return;
		}
		event.preventDefault();
		navigate( page, params );
	};
}

export function syncAdminMenu( pageKey ) {
	const p = resolvePage( pageKey );
	const top = document.getElementById( 'toplevel_page_helix' );
	if ( ! p || ! top ) {
		return;
	}
	const items = top.querySelectorAll( '.wp-submenu li' );
	items.forEach( ( li ) => {
		const a = li.querySelector( 'a' );
		if ( ! a ) {
			return;
		}
		const href = a.getAttribute( 'href' ) || '';
		const match = /[?&]page=([^&#]+)/.exec( href );
		const slug = match ? decodeURIComponent( match[ 1 ] ) : '';
		const active = slug === p.slug;
		li.classList.toggle( 'current', active );
		a.classList.toggle( 'current', active );
		if ( active ) {
			a.setAttribute( 'aria-current', 'page' );
		} else {
			a.removeAttribute( 'aria-current' );
		}
	} );
}

export function setDocumentTitle( label ) {
	if ( ! label ) {
		return;
	}
	const title = document.title || '';
	const sep = title.indexOf( ' ‹ ' );
	document.title = sep > -1 ? label + title.slice( sep ) : label;
}

function syncTitle( pageKey ) {
	const p = resolvePage( pageKey );
	if ( ! p || ! p.label ) {
		return;
	}
	setDocumentTitle( p.label );
}

/** The feature-route path for a route key: 'dashboard' → '/', 'scan' → '/scan'. */
export function pathForKey( key ) {
	if ( ! key ) {
		return '/';
	}
	if ( String( key ).charAt( 0 ) === '/' ) {
		return key;
	}
	return key === 'dashboard' ? '/' : '/' + key;
}
