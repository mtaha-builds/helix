/**
 * Opt-in browser error capture for administrators (setting capture_js_errors).
 * Sends at most 10 distinct errors per page load to POST /errors/js.
 * Messages are trimmed; the server redacts and rate-limits again.
 */
import api from './api';

const MAX = 10;

export function installJsErrorCapture() {
	const data = window.helixData || {};
	if (
		! data.settings ||
		! data.settings.capture_js_errors ||
		window.__sthJsCapture
	) {
		return;
	}
	window.__sthJsCapture = true;
	const seen = new Set();
	let sent = 0;
	const send = ( payload ) => {
		const key = payload.message + '|' + payload.source + '|' + payload.line;
		if ( sent >= MAX || seen.has( key ) ) {
			return;
		}
		seen.add( key );
		sent++;
		api.reportJsError( payload ).catch( () => {} );
	};
	const trim = ( s, n ) => String( s || '' ).slice( 0, n );
	window.addEventListener( 'error', ( e ) => {
		if ( ! e || ! e.message ) {
			return;
		}
		send( {
			message: trim( e.message, 1000 ),
			source: trim( e.filename, 500 ),
			line: e.lineno || 0,
			column: e.colno || 0,
			stack: trim( e.error && e.error.stack, 4000 ),
			url: trim( window.location.pathname + window.location.search, 500 ),
			kind: 'error',
		} );
	} );
	window.addEventListener( 'unhandledrejection', ( e ) => {
		const r = e && e.reason;
		send( {
			message: trim( r && r.message ? r.message : r, 1000 ),
			source: '',
			line: 0,
			column: 0,
			stack: trim( r && r.stack, 4000 ),
			url: trim( window.location.pathname + window.location.search, 500 ),
			kind: 'unhandledrejection',
		} );
	} );
}
