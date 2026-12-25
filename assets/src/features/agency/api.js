/**
 * Agency REST helpers (helix/v1/agency/*).
 */
import { request } from '../../app';

const post = ( path, data ) => request( path, { method: 'POST', data } );
const del = ( path ) =>
	request( path, {
		method: 'POST',
		headers: { 'X-HTTP-Method-Override': 'DELETE' },
	} );
const n = ( v ) => encodeURIComponent( String( parseInt( v, 10 ) || 0 ) );

export const agency = {
	settings: () => request( '/agency/settings' ),
	saveSettings: ( data ) => post( '/agency/settings', data ),
	logos: ( query ) => request( '/agency/logos', { query } ),
	overview: () => request( '/agency/overview' ),

	sections: () => request( '/agency/report/sections' ),
	preview: ( cfg ) => post( '/agency/report/preview', cfg ),
	exportReport: ( cfg, format ) =>
		post( '/agency/report/export', { ...cfg, format } ),
	reports: ( query ) => request( '/agency/reports', { query } ),

	templates: () => request( '/agency/templates' ),
	saveTemplate: ( id, data ) =>
		post( id ? `/agency/templates/${ n( id ) }` : '/agency/templates', data ),
	deleteTemplate: ( id ) => del( `/agency/templates/${ n( id ) }` ),

	channels: () => request( '/agency/channels' ),
	saveChannel: ( id, data ) =>
		post( id ? `/agency/channels/${ n( id ) }` : '/agency/channels', data ),
	deleteChannel: ( id ) => del( `/agency/channels/${ n( id ) }` ),
	testChannel: ( id ) => post( `/agency/channels/${ n( id ) }/test` ),
	channelSecret: ( id ) => post( `/agency/channels/${ n( id ) }/secret` ),
	deliveries: ( query ) => request( '/agency/deliveries', { query } ),

	schedules: () => request( '/agency/schedules' ),
	saveSchedule: ( id, data ) =>
		post( id ? `/agency/schedules/${ n( id ) }` : '/agency/schedules', data ),
	deleteSchedule: ( id ) => del( `/agency/schedules/${ n( id ) }` ),
	runSchedule: ( id ) => post( `/agency/schedules/${ n( id ) }/run` ),
};

/** Save an export response ({ filename, mime, encoding, content }) as a file. */
export function downloadExport( res ) {
	let blob;
	if ( res.encoding === 'base64' ) {
		const bin = window.atob( res.content );
		const bytes = new Uint8Array( bin.length );
		for ( let i = 0; i < bin.length; i++ ) {
			bytes[ i ] = bin.charCodeAt( i );
		}
		blob = new window.Blob( [ bytes ], { type: res.mime } );
	} else {
		blob = new window.Blob( [ res.content ], {
			type: res.mime + ';charset=utf-8',
		} );
	}
	const url = window.URL.createObjectURL( blob );
	const a = document.createElement( 'a' );
	a.href = url;
	a.download = res.filename;
	document.body.appendChild( a );
	a.click();
	a.remove();
	window.setTimeout( () => window.URL.revokeObjectURL( url ), 4000 );
}

export function formatBytes( b ) {
	const v = parseInt( b, 10 ) || 0;
	if ( v < 1024 ) {
		return v + ' B';
	}
	if ( v < 1048576 ) {
		return ( v / 1024 ).toFixed( 1 ) + ' KB';
	}
	return ( v / 1048576 ).toFixed( 1 ) + ' MB';
}
