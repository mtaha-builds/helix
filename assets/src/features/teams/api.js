/**
 * Teams REST helpers (helix/v1/teams/*), money and label helpers.
 */
import { __ } from '@wordpress/i18n';
import { request } from '../../app';

const post = ( path, data ) => request( path, { method: 'POST', data } );
const del = ( path ) =>
	request( path, {
		method: 'POST',
		headers: { 'X-HTTP-Method-Override': 'DELETE' },
	} );
const n = ( v ) => encodeURIComponent( String( parseInt( v, 10 ) || 0 ) );

export const teams = {
	me: () => request( '/teams/me' ),
	settings: () => request( '/teams/settings' ),
	saveSettings: ( data ) => post( '/teams/settings', data ),

	members: () => request( '/teams/members' ),
	assign: ( userId, role ) => post( '/teams/members', { user_id: userId, role } ),
	unassign: ( userId ) => del( `/teams/members/${ n( userId ) }` ),
	transfer: ( userId ) => post( '/teams/owner', { user_id: userId } ),
	users: ( search ) => request( '/teams/users', { query: { search } } ),
	matrix: () => request( '/teams/matrix' ),
	saveMatrix: ( matrix ) => post( '/teams/matrix', { matrix } ),
	resetMatrix: () => post( '/teams/matrix/reset', {} ),
	audit: ( query ) => request( '/teams/audit', { query } ),

	summary: ( currency ) => request( '/teams/billing/summary', { query: { currency } } ),
	revenue: ( currency, months = 12 ) => request( '/teams/revenue', { query: { currency, months } } ),
	clients: ( query ) => request( '/teams/clients', { query } ),
	saveClient: ( id, data ) => post( id ? `/teams/clients/${ n( id ) }` : '/teams/clients', data ),
	archiveClient: ( id, archived ) => post( `/teams/clients/${ n( id ) }/archive`, { archived } ),
	deleteClient: ( id ) => del( `/teams/clients/${ n( id ) }` ),
	plans: ( clientId ) => request( '/teams/plans', { query: { client_id: clientId || 0 } } ),
	savePlan: ( id, data ) => post( id ? `/teams/plans/${ n( id ) }` : '/teams/plans', data ),
	deletePlan: ( id ) => del( `/teams/plans/${ n( id ) }` ),
	draftPlan: ( id ) => post( `/teams/plans/${ n( id ) }/draft`, {} ),
	invoices: ( query ) => request( '/teams/invoices', { query } ),
	invoice: ( id ) => request( `/teams/invoices/${ n( id ) }` ),
	saveInvoice: ( id, data ) => post( id ? `/teams/invoices/${ n( id ) }` : '/teams/invoices', data ),
	deleteInvoice: ( id ) => del( `/teams/invoices/${ n( id ) }` ),
	setStatus: ( id, status ) => post( `/teams/invoices/${ n( id ) }/status`, { status } ),
	send: ( id, data ) => post( `/teams/invoices/${ n( id ) }/send`, data ),
	duplicate: ( id ) => post( `/teams/invoices/${ n( id ) }/duplicate`, {} ),
	addPayment: ( id, data ) => post( `/teams/invoices/${ n( id ) }/payments`, data ),
	deletePayment: ( id ) => del( `/teams/payments/${ n( id ) }` ),

	portal: ( clientId ) => request( '/teams/portal', { query: { client_id: clientId || 0 } } ),
	createPortal: ( data ) => post( '/teams/portal', data ),
	revokePortal: ( id ) => post( `/teams/portal/${ n( id ) }/revoke`, {} ),
	previewPortal: ( clientId ) => request( `/teams/portal/preview/${ n( clientId ) }` ),
};

const ZERO = [ 'JPY', 'KRW', 'VND', 'CLP', 'ISK', 'HUF', 'UGX', 'XAF', 'XOF' ];

export function factor( currency ) {
	return ZERO.includes( String( currency || '' ).toUpperCase() ) ? 1 : 100;
}

/** Minor units → localized currency string. */
export function money( minor, currency = 'USD' ) {
	const value = ( Number( minor ) || 0 ) / factor( currency );
	try {
		return new Intl.NumberFormat( undefined, {
			style: 'currency',
			currency: String( currency || 'USD' ).toUpperCase(),
		} ).format( value );
	} catch ( e ) {
		return `${ currency } ${ value.toFixed( factor( currency ) === 1 ? 0 : 2 ) }`;
	}
}

/** Minor units → plain decimal string for inputs. */
export function toInput( minor, currency = 'USD' ) {
	const f = factor( currency );
	return f === 1 ? String( Number( minor ) || 0 ) : ( ( Number( minor ) || 0 ) / f ).toFixed( 2 );
}

/** Decimal input → minor units (client-side preview only; the server recomputes). */
export function toMinor( value, currency = 'USD' ) {
	const num = parseFloat( String( value ?? '' ).replace( /[,\s]/g, '' ) );
	return Number.isFinite( num ) ? Math.round( num * factor( currency ) ) : 0;
}

export const STATUS = {
	draft: { label: __( 'Draft', 'helix' ), tone: 'neutral', icon: 'pencil' },
	sent: { label: __( 'Unpaid', 'helix' ), tone: 'info', icon: 'send' },
	overdue: { label: __( 'Overdue', 'helix' ), tone: 'danger', icon: 'alert-triangle' },
	paid: { label: __( 'Paid', 'helix' ), tone: 'success', icon: 'check-circle' },
	void: { label: __( 'Void', 'helix' ), tone: 'neutral', icon: 'x-circle' },
};

export const METHODS = [
	{ value: 'bank', label: __( 'Bank transfer', 'helix' ) },
	{ value: 'card', label: __( 'Card', 'helix' ) },
	{ value: 'stripe', label: __( 'Stripe', 'helix' ) },
	{ value: 'paypal', label: __( 'PayPal', 'helix' ) },
	{ value: 'cash', label: __( 'Cash', 'helix' ) },
	{ value: 'cheque', label: __( 'Cheque', 'helix' ) },
	{ value: 'other', label: __( 'Other', 'helix' ) },
];

export const CURRENCIES = [ 'USD', 'EUR', 'GBP', 'CAD', 'AUD', 'NZD', 'CHF', 'SEK', 'NOK', 'DKK', 'PKR', 'INR', 'AED', 'SAR', 'ZAR', 'JPY', 'SGD', 'HKD', 'BRL', 'MXN' ];

export function today() {
	const d = new Date();
	const p = ( x ) => String( x ).padStart( 2, '0' );
	return `${ d.getFullYear() }-${ p( d.getMonth() + 1 ) }-${ p( d.getDate() ) }`;
}

export function fmtDate( ymd ) {
	if ( ! ymd ) {
		return '—';
	}
	const d = new Date( String( ymd ).length === 10 ? `${ ymd }T12:00:00` : ymd );
	return Number.isNaN( d.getTime() ) ? String( ymd ) : d.toLocaleDateString( undefined, { year: 'numeric', month: 'short', day: 'numeric' } );
}
