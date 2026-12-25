/**
 * Visual check orchestration: capture sets of pages, compare captures, and the small API that
 * Safe Updates (or any other feature) uses: window.helixVisualCheck.captureBaseline / compareAfter.
 */
import { __ } from '@wordpress/i18n';
import { request, errorMessage } from '../../app';
import { capturePage, compareShots, WIDTHS } from './capture';

export const api = {
	summary: () => request( '/labs/summary' ),
	saveSettings: ( data ) => request( '/labs/settings', { method: 'POST', data } ),
	pages: () => request( '/labs/visual/pages' ),
	captures: ( query ) => request( '/labs/visual/captures', { query } ),
	capture: ( id ) => request( `/labs/visual/captures/${ parseInt( id, 10 ) }` ),
	deleteCapture: ( id ) => request( `/labs/visual/captures/${ parseInt( id, 10 ) }`, { method: 'DELETE' } ),
	diffs: ( query ) => request( '/labs/visual/diffs', { query } ),
	psiRun: ( data ) => request( '/labs/psi/run', { method: 'POST', data } ),
	psiLatest: () => request( '/labs/psi/latest' ),
	psiHistory: ( query ) => request( '/labs/psi/history', { query } ),
	psiDelete: ( id ) => request( `/labs/psi/${ parseInt( id, 10 ) }`, { method: 'DELETE' } ),
};

/**
 * Widths for a "desktop|mobile|both" setting.
 *
 * @param {string} setting Setting.
 * @return {number[]} Widths.
 */
export function widthsFor( setting ) {
	if ( setting === 'desktop' ) {
		return [ WIDTHS.desktop ];
	}
	if ( setting === 'mobile' ) {
		return [ WIDTHS.mobile ];
	}
	return [ WIDTHS.desktop, WIDTHS.mobile ];
}

let busy = false;

/**
 * Capture pages into a new capture.
 *
 * @param {Object}   o            Options.
 * @param {string[]} o.urls       Page URLs.
 * @param {number[]} o.widths     Widths.
 * @param {string}   o.role       baseline|capture.
 * @param {string}   o.label      Label.
 * @param {string}   o.context    manual|safe-updates.
 * @param {string}   o.ref        Reference.
 * @param {number}   o.maxHeight  Max page height.
 * @param {Function} o.onProgress ( { done, total, url, width } ).
 * @param {Object}   o.signal     { cancelled: bool }.
 * @return {Promise<{capture:Object, errors:Array}>} Result.
 */
export async function runCapture( o ) {
	if ( busy ) {
		throw new Error( __( 'A capture is already running in this tab.', 'helix' ) );
	}
	busy = true;
	try {
		const urls = ( o.urls || [] ).filter( Boolean );
		const widths = o.widths && o.widths.length ? o.widths : widthsFor( 'both' );
		if ( ! urls.length ) {
			throw new Error( __( 'Pick at least one page.', 'helix' ) );
		}
		const capture = await request( '/labs/visual/captures', {
			method: 'POST',
			data: { label: o.label || '', context: o.context || 'manual', ref: o.ref || '', role: o.role || 'capture' },
		} );
		const errors = [];
		const total = urls.length * widths.length;
		let done = 0;
		for ( const url of urls ) {
			for ( const width of widths ) {
				if ( o.signal && o.signal.cancelled ) {
					break;
				}
				if ( o.onProgress ) {
					o.onProgress( { done, total, url, width } );
				}
				try {
					const shot = await capturePage( url, width, { maxHeight: o.maxHeight } );
					await request( `/labs/visual/captures/${ capture.id }/shots`, {
						method: 'POST',
						data: { url, viewport: width, page_height: shot.pageHeight, note: shot.note, image: shot.image },
					} );
				} catch ( e ) {
					errors.push( { url, width, message: errorMessage( e ) } );
				}
				done++;
			}
		}
		if ( o.onProgress ) {
			o.onProgress( { done, total, url: '', width: 0 } );
		}
		return { capture: await api.capture( capture.id ), errors };
	} finally {
		busy = false;
	}
}

/**
 * Compare every matching shot (same URL and width) of two captures and store the diffs.
 *
 * @param {number}   baseId     Baseline capture id.
 * @param {number}   newId      New capture id.
 * @param {Object}   o          threshold, onProgress.
 * @return {Promise<{diffs:Array, errors:Array, unmatched:number}>} Result.
 */
export async function compareCaptures( baseId, newId, o = {} ) {
	const [ base, next ] = await Promise.all( [ api.capture( baseId ), api.capture( newId ) ] );
	const key = ( s ) => s.url + '|' + s.viewport;
	const map = new Map( base.shots.map( ( s ) => [ key( s ), s ] ) );
	const pairs = next.shots.filter( ( s ) => map.has( key( s ) ) ).map( ( s ) => [ map.get( key( s ) ), s ] );
	const diffs = [];
	const errors = [];
	let done = 0;
	for ( const [ a, b ] of pairs ) {
		if ( o.onProgress ) {
			o.onProgress( { done, total: pairs.length, url: b.url, width: b.viewport } );
		}
		try {
			const res = await compareShots( a, b, { threshold: o.threshold } );
			diffs.push(
				await request( '/labs/visual/diffs', {
					method: 'POST',
					data: { base_shot: a.id, new_shot: b.id, ...res },
				} )
			);
		} catch ( e ) {
			errors.push( { url: b.url, width: b.viewport, message: errorMessage( e ) } );
		}
		done++;
	}
	return { diffs, errors, unmatched: next.shots.length - pairs.length };
}

/**
 * Settings needed by the Safe Updates hooks.
 *
 * @return {Promise<Object>} Visual settings.
 */
async function visualSettings() {
	const s = await api.summary();
	return s.visual;
}

/**
 * Safe Updates hook: capture a baseline before an update.
 *
 * @param {Object} o ref (run id or "plugin:slug"), label, urls (optional, default saved pages or home), onProgress.
 * @return {Promise<{capture:Object, errors:Array}>} Baseline.
 */
export async function captureBaseline( o = {} ) {
	const v = await visualSettings();
	const home = ( window.helixData && window.helixData.siteUrl ) || '/';
	return runCapture( {
		urls: o.urls && o.urls.length ? o.urls : v.urls.length ? v.urls : [ home ],
		widths: widthsFor( v.widths ),
		role: 'baseline',
		label: o.label || __( 'Before update', 'helix' ),
		context: 'safe-updates',
		ref: String( o.ref || '' ),
		maxHeight: v.max_height,
		onProgress: o.onProgress,
	} );
}

/**
 * Safe Updates hook: after the update, capture the same pages again and compare with the baseline.
 *
 * @param {Object} o ref (same as captureBaseline), label, onProgress.
 * @return {Promise<{capture:Object, diffs:Array, errors:Array, maxPercent:number, changed:boolean}>} Result.
 */
export async function compareAfter( o = {} ) {
	const v = await visualSettings();
	const list = await api.captures( { context: 'safe-updates', ref: String( o.ref || '' ), role: 'baseline', per_page: 1 } );
	const base = list.items && list.items[ 0 ];
	if ( ! base ) {
		throw new Error( __( 'No baseline screenshots were taken before this update.', 'helix' ) );
	}
	const urls = Array.from( new Set( base.shots.map( ( s ) => s.url ) ) );
	const widths = Array.from( new Set( base.shots.map( ( s ) => s.viewport ) ) );
	const after = await runCapture( {
		urls,
		widths,
		role: 'capture',
		label: o.label || __( 'After update', 'helix' ),
		context: 'safe-updates',
		ref: String( o.ref || '' ),
		maxHeight: v.max_height,
		onProgress: o.onProgress,
	} );
	const cmp = await compareCaptures( base.id, after.capture.id, { threshold: v.threshold, onProgress: o.onProgress } );
	const maxPercent = cmp.diffs.reduce( ( m, d ) => Math.max( m, d.diff_percent ), 0 );
	return {
		capture: after.capture,
		baseline: base,
		diffs: cmp.diffs,
		errors: after.errors.concat( cmp.errors ),
		maxPercent,
		changed: maxPercent >= v.alert_percent,
	};
}
