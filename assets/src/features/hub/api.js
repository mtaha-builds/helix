/**
 * Hub REST helpers.
 */
import { request } from '../../app';

const id = ( v ) => encodeURIComponent( String( parseInt( v, 10 ) || 0 ) );

const hubApi = {
	sites: ( query ) => request( '/hub/sites', { query } ),
	site: ( siteId ) => request( `/hub/sites/${ id( siteId ) }` ),
	add: ( code, label ) =>
		request( '/hub/sites', { method: 'POST', data: { code, label } } ),
	remove: ( siteId ) =>
		request( `/hub/sites/${ id( siteId ) }`, {
			method: 'POST',
			headers: { 'X-HTTP-Method-Override': 'DELETE' },
		} ),
	refresh: ( siteId ) =>
		request( `/hub/sites/${ id( siteId ) }/refresh`, { method: 'POST' } ),
	scan: ( siteId ) =>
		request( `/hub/sites/${ id( siteId ) }/scan`, { method: 'POST' } ),
	stats: () => request( '/hub/stats' ),
	refreshAll: () => request( '/hub/refresh-all', { method: 'POST' } ),
	jobTick: ( jobId ) =>
		request( `/jobs/${ encodeURIComponent( jobId ) }/tick`, {
			method: 'POST',
		} ),
	jobCancel: ( jobId ) =>
		request( `/jobs/${ encodeURIComponent( jobId ) }/cancel`, {
			method: 'POST',
		} ),
	saveSettings: ( data ) =>
		request( '/hub/settings', { method: 'POST', data } ),
	keys: () => request( '/hub/pairing' ),
	newCode: ( label ) =>
		request( '/hub/pairing', { method: 'POST', data: { label } } ),
	revoke: ( key ) =>
		request( `/hub/pairing/${ encodeURIComponent( key ) }`, {
			method: 'POST',
			headers: { 'X-HTTP-Method-Override': 'DELETE' },
		} ),
};

export default hubApi;

/**
 * Run async tasks with limited concurrency.
 *
 * @param {Array}    items  Items.
 * @param {Function} worker Async worker( item ).
 * @param {number}   limit  Concurrency.
 * @param {Function} onEach Callback( item, result|error, ok ).
 */
export async function runPool( items, worker, limit, onEach ) {
	const queue = items.slice();
	const runners = Array.from( {
		length: Math.min( limit, queue.length ),
	} ).map( async () => {
		while ( queue.length ) {
			const item = queue.shift();
			try {
				const res = await worker( item );
				onEach( item, res, true );
			} catch ( e ) {
				onEach( item, e, false );
			}
		}
	} );
	await Promise.all( runners );
}

/**
 * Knowledge code for a Hub error code (helix_hub_unknown_key → hub.unknown_key).
 *
 * @param {string} code Error code.
 * @return {string|null} Knowledge code.
 */
export function knowledgeFor( code ) {
	const map = {
		helix_hub_unreachable: 'hub.unreachable',
		helix_hub_dns: 'hub.unreachable',
		helix_hub_bad_response: 'hub.unreachable',
		helix_hub_blocked: 'hub.blocked',
		helix_hub_unknown_key: 'hub.unknown_key',
		helix_hub_secret_unreadable: 'hub.secret_unreadable',
		helix_hub_stale: 'hub.stale',
		helix_hub_not_found: 'hub.not_found',
		helix_hub_redirect: 'hub.redirect',
		helix_hub_private_ip: 'hub.private_ip',
	};
	return map[ code ] || null;
}
