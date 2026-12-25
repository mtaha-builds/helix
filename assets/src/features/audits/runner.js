/**
 * Runs axe-core against one same-origin page inside a hidden (off-screen, not
 * visibility:hidden, so contrast and visibility rules still work) iframe.
 * Never runs on the public site: only from the Helix admin screen.
 */

import { __ } from '@wordpress/i18n';

const RUN_TIMEOUT = 45000;
const EXCLUDE = [
	[ '#wpadminbar' ],
	[ '#query-monitor-main' ],
	[ '#qm' ],
	[ '.hlx-root' ],
];
const TAGS = [
	'wcag2a',
	'wcag2aa',
	'wcag21a',
	'wcag21aa',
	'wcag22aa',
	'best-practice',
];

function flatTarget( target ) {
	return ( target || [] ).map( ( t ) =>
		Array.isArray( t ) ? t.join( ' >>> ' ) : String( t )
	);
}

function shape( results, title ) {
	return {
		title: String( title || '' ).slice( 0, 250 ),
		passes: ( results.passes || [] ).length,
		incomplete: ( results.incomplete || [] ).length,
		violations: ( results.violations || [] ).map( ( v ) => ( {
			id: v.id,
			impact: v.impact || 'minor',
			tags: v.tags || [],
			help: v.help || '',
			count: ( v.nodes || [] ).length,
			nodes: ( v.nodes || [] ).slice( 0, 25 ).map( ( node ) => ( {
				target: flatTarget( node.target ),
				html: String( node.html || '' ).slice( 0, 400 ),
				failureSummary: String( node.failureSummary || '' ).slice(
					0,
					600
				),
			} ) ),
		} ) ),
	};
}

function wait( ms ) {
	return new Promise( ( r ) => setTimeout( r, ms ) );
}

/**
 * Audit one page.
 *
 * @param {string} url  Same-origin page URL.
 * @param {Object} opts { axeUrl, settleMs, host (element) }.
 * @return {Promise<Object>} { title, passes, incomplete, violations } or { error }.
 */
export function auditPage( url, opts ) {
	const {
		axeUrl,
		settleMs = 1500,
		host = document.body,
		width = 1280,
	} = opts || {};
	return new Promise( ( resolve ) => {
		let settled = false;
		const frame = document.createElement( 'iframe' );
		const finish = ( out ) => {
			if ( settled ) {
				return;
			}
			settled = true;
			clearTimeout( timer );
			// Let the result flush before tearing the page down.
			setTimeout( () => frame.remove(), 0 );
			resolve( out );
		};
		const timer = setTimeout(
			() => finish( { error: 'timeout' } ),
			RUN_TIMEOUT
		);
		frame.className = 'hlx-f-audits__frame';
		frame.style.width = width + 'px';
		frame.style.height = ( width < 600 ? 844 : 900 ) + 'px';
		frame.setAttribute( 'aria-hidden', 'true' );
		frame.setAttribute( 'tabindex', '-1' );
		frame.setAttribute( 'title', 'Accessibility audit preview' );
		frame.setAttribute(
			'sandbox',
			'allow-same-origin allow-scripts allow-forms'
		);
		frame.addEventListener( 'error', () =>
			finish( { error: 'load_failed' } )
		);
		frame.addEventListener( 'load', async () => {
			if ( settled ) {
				return;
			}
			let doc;
			let win;
			try {
				doc = frame.contentDocument;
				win = frame.contentWindow;
				// Cross-origin redirect or X-Frame-Options/CSP block → no document access.
				if ( ! doc || ! win || ! doc.documentElement ) {
					throw new Error( 'blocked' );
				}
				const href = String( win.location.href );
				if ( href === 'about:blank' ) {
					throw new Error( 'blocked' );
				}
				if ( /\/wp-login\.php/.test( href ) ) {
					finish( { error: 'login_redirect' } );
					return;
				}
			} catch {
				finish( { error: 'frame_blocked' } );
				return;
			}
			await wait( settleMs );
			if ( settled ) {
				return;
			}
			try {
				if ( ! win.axe ) {
					await new Promise( ( ok, fail ) => {
						const s = doc.createElement( 'script' );
						s.src = axeUrl;
						s.onload = ok;
						s.onerror = () => fail( new Error( 'axe_load' ) );
						( doc.head || doc.documentElement ).appendChild( s );
					} );
				}
				if ( ! win.axe || typeof win.axe.run !== 'function' ) {
					finish( { error: 'axe_unavailable' } );
					return;
				}
				const exclude = EXCLUDE.filter( ( sel ) =>
					doc.querySelector( sel[ 0 ] )
				);
				const results = await win.axe.run(
					{ include: [ doc ], exclude },
					{
						runOnly: { type: 'tag', values: TAGS },
						resultTypes: [ 'violations' ],
					}
				);
				finish( shape( results, doc.title ) );
			} catch ( e ) {
				finish( {
					error:
						e && e.message === 'axe_load'
							? 'axe_load'
							: 'axe_failed',
				} );
			}
		} );
		frame.src = url;
		host.appendChild( frame );
	} );
}

export const ERROR_LABELS = {
	timeout: __(
		'The page took longer than 45 seconds to load and audit.',
		'helix'
	),
	load_failed: __( 'The page failed to load.', 'helix' ),
	frame_blocked: __(
		'The page refused to load in a frame (X-Frame-Options or Content-Security-Policy), or redirected to another site.',
		'helix'
	),
	login_redirect: __( 'The page redirected to the login screen.', 'helix' ),
	axe_load: __(
		'The axe-core script could not be loaded into the page.',
		'helix'
	),
	axe_unavailable: __( 'axe-core did not start inside the page.', 'helix' ),
	axe_failed: __( 'axe-core stopped with an error on this page.', 'helix' ),
};
