/**
 * Status and reason labels for links (icon + text + tone, never colour alone).
 */
import { __, sprintf } from '@wordpress/i18n';

export const STATUS = {
	broken: { label: __( 'Broken', 'helix' ), tone: 'danger', icon: 'link-broken' },
	warning: { label: __( 'Warning', 'helix' ), tone: 'warning', icon: 'alert-triangle' },
	redirect: { label: __( 'Redirect', 'helix' ), tone: 'info', icon: 'arrow-right' },
	ok: { label: __( 'Working', 'helix' ), tone: 'success', icon: 'check-circle' },
	pending: { label: __( 'Not checked yet', 'helix' ), tone: 'neutral', icon: 'clock' },
	skipped: { label: __( 'Skipped', 'helix' ), tone: 'neutral', icon: 'skip' },
};

export const STATUS_ORDER = [ 'broken', 'warning', 'redirect', 'ok', 'pending', 'skipped' ];

export const REASONS = {
	dns: __( 'Domain does not resolve', 'helix' ),
	timeout: __( 'Timed out', 'helix' ),
	ssl: __( 'Certificate problem', 'helix' ),
	connect: __( 'Connection refused', 'helix' ),
	loop: __( 'Redirect loop', 'helix' ),
	redirects: __( 'Too many redirects', 'helix' ),
	'4xx': __( 'Client error (4xx)', 'helix' ),
	'5xx': __( 'Server error (5xx)', 'helix' ),
	denied: __( 'Blocked automated check', 'helix' ),
	rate_limited: __( 'Rate limited (429)', 'helix' ),
	soft404: __( 'Possible soft 404', 'helix' ),
	private: __( 'Private address', 'helix' ),
	external_disabled: __( 'External checks off', 'helix' ),
	network: __( 'Network error', 'helix' ),
};

export const FIELDS = {
	content: __( 'Content', 'helix' ),
	elementor: __( 'Elementor', 'helix' ),
	menu: __( 'Menu', 'helix' ),
	widget: __( 'Widget', 'helix' ),
};

export function statusOf( key ) {
	return STATUS[ key ] || STATUS.pending;
}

/** Short reason for a row: error type label, or HTTP code. */
export function reasonOf( row ) {
	if ( ! row ) {
		return '';
	}
	if ( row.error_type === '4xx' && row.code ) {
		return row.code + ' · ' + ( row.code === 404 || row.code === 410 ? __( 'Not found', 'helix' ) : __( 'Client error', 'helix' ) );
	}
	if ( row.error_type === '5xx' && row.code ) {
		return row.code + ' · ' + __( 'Server error', 'helix' );
	}
	if ( row.error_type && REASONS[ row.error_type ] ) {
		return row.code ? row.code + ' · ' + REASONS[ row.error_type ] : REASONS[ row.error_type ];
	}
	if ( row.status === 'redirect' ) {
		return row.redirects > 1
			? sprintf( /* translators: %d: number of redirect hops */ __( '%d redirects', 'helix' ), row.redirects )
			: __( 'Redirects once', 'helix' );
	}
	if ( row.code ) {
		return String( row.code );
	}
	return '';
}

/** Display form of a URL: drop the scheme, keep the rest. */
export function displayUrl( url ) {
	return String( url || '' ).replace( /^https?:\/\//i, '' );
}

/** Anchor text without wrapping quotes (we add our own). */
export function cleanAnchor( text ) {
	return String( text || '' ).replace( /^["'“”‘’\s]+|["'“”‘’\s]+$/g, '' );
}
