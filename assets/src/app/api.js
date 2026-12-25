/**
 * apiFetch wrappers, one per REST route of the helix/v1 contract.
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

const settings = window.helixData || {};
const NS =
	'/' +
	String( settings.restNamespace || 'helix/v1' ).replace(
		/^\/+|\/+$/g,
		''
	);

let configured = false;
function configure() {
	if ( configured ) {
		return;
	}
	configured = true;
	if ( settings.nonce ) {
		apiFetch.use( apiFetch.createNonceMiddleware( settings.nonce ) );
	}
	if ( settings.restUrl ) {
		apiFetch.use( apiFetch.createRootURLMiddleware( settings.restUrl ) );
	}
}

function clean( query ) {
	const out = {};
	Object.keys( query || {} ).forEach( ( k ) => {
		const v = query[ k ];
		if ( v !== undefined && v !== null && v !== '' ) {
			out[ k ] = Array.isArray( v ) ? v.join( ',' ) : v;
		}
	} );
	return out;
}

export function request( path, options = {} ) {
	configure();
	const { query, ...rest } = options;
	return apiFetch( {
		path: addQueryArgs( NS + path, clean( query ) ),
		...rest,
	} );
}

const get = ( path, query ) => request( path, { query } );
const post = ( path, data ) => request( path, { method: 'POST', data } );
const patch = ( path, data ) =>
	request( path, {
		method: 'POST',
		headers: { 'X-HTTP-Method-Override': 'PATCH' },
		data,
	} );
const del = ( path ) =>
	request( path, {
		method: 'POST',
		headers: { 'X-HTTP-Method-Override': 'DELETE' },
	} );

const id = ( v ) => encodeURIComponent( String( parseInt( v, 10 ) || 0 ) );

const api = {
	// Overview & modules.
	getOverview: () => get( '/overview' ),
	getModules: () => get( '/modules' ),

	// Scans.
	startScan: ( { modules = 'all', type = 'full' } = {} ) =>
		post( '/scans', { modules, type } ),
	stepScan: ( scanId ) => post( `/scans/${ id( scanId ) }/step` ),
	getScan: ( scanId ) => get( `/scans/${ id( scanId ) }` ),
	cancelScan: ( scanId ) => post( `/scans/${ id( scanId ) }/cancel` ),

	// Issues.
	getIssues: ( query = {} ) => get( '/issues', query ),
	getIssue: ( issueId ) => get( `/issues/${ id( issueId ) }` ),
	updateIssue: ( issueId, data ) =>
		patch( `/issues/${ id( issueId ) }`, data ),
	bulkUpdateIssues: ( ids, status ) =>
		post( '/issues/bulk', { ids, status } ),

	// Snapshots.
	getSnapshots: ( query = {} ) => get( '/snapshots', query ),
	getSnapshot: ( snapshotId ) => get( `/snapshots/${ id( snapshotId ) }` ),
	deleteSnapshot: ( snapshotId ) => del( `/snapshots/${ id( snapshotId ) }` ),
	compareSnapshots: ( a, b ) =>
		get( '/snapshots/compare', {
			a: parseInt( a, 10 ),
			b: parseInt( b, 10 ),
		} ),

	// Reports.
	createReport: ( snapshotId, format ) =>
		post( '/reports', { snapshot_id: parseInt( snapshotId, 10 ), format } ),
	getShares: ( snapshotId ) =>
		get( '/reports/shares', {
			snapshot: snapshotId ? parseInt( snapshotId, 10 ) : undefined,
		} ),
	createShare: ( { snapshot_id: snapshotId, format, hours } ) =>
		post( '/reports/shares', {
			snapshot_id: parseInt( snapshotId, 10 ),
			format,
			hours,
		} ),
	deleteShare: ( shareId ) => del( `/reports/shares/${ id( shareId ) }` ),

	// Settings.
	getSettings: () => get( '/settings' ),
	saveSettings: ( values ) => post( '/settings', values ),

	// Monitoring & errors.
	getMonitoring: () => get( '/monitoring' ),
	getErrorEvents: ( query = {} ) => get( '/errors/events', query ),
	reportJsError: ( payload ) => post( '/errors/js', payload ),

	// Tools.
	sendTestEmail: ( to ) => post( '/tools/test-email', { to } ),
};

/** True when the REST route does not exist (e.g. its module is not installed). */
export function isMissingRoute( error ) {
	return (
		!! error &&
		( error.code === 'rest_no_route' ||
			( error.data && error.data.status === 404 && ! error.code ) )
	);
}

/** Human readable message from an apiFetch rejection. */
export function errorMessage( error, fallback ) {
	if ( ! error ) {
		return fallback || '';
	}
	if ( typeof error === 'string' ) {
		return error;
	}
	if ( error.message ) {
		return error.message;
	}
	return fallback || String( error.code || 'error' );
}

export default api;

let routeIndex = null;
/**
 * Resolves true when helix/v1<path> is registered (reads the namespace index
 * once). Lets optional UI skip calls to routes a disabled feature does not
 * provide, instead of logging 404s in the console.
 */
export function routeAvailable( path ) {
	if ( ! routeIndex ) {
		routeIndex = request( '' )
			.then( ( res ) => Object.keys( ( res && res.routes ) || {} ) )
			.catch( () => null );
	}
	return routeIndex.then( ( keys ) => {
		if ( ! keys ) {
			return true;
		}
		const full = NS + path;
		return keys.some(
			( k ) => k === full || ( k.indexOf( '(?P<' ) !== -1 && new RegExp( '^' + k.replace( /\(\?P<[^>]+>/g, '(' ) + '$' ).test( full ) )
		);
	} );
}
