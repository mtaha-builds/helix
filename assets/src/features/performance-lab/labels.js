/**
 * Shared labels and formatters for the performance lab.
 */
import { __, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../app';

export const METRICS = [
	{ id: 'lcp', short: 'LCP', label: __( 'Largest Contentful Paint', 'helix' ), unit: 'ms', core: true },
	{ id: 'inp', short: 'INP', label: __( 'Interaction to Next Paint', 'helix' ), unit: 'ms', core: true },
	{ id: 'cls', short: 'CLS', label: __( 'Cumulative Layout Shift', 'helix' ), unit: '', core: true },
	{ id: 'fcp', short: 'FCP', label: __( 'First Contentful Paint', 'helix' ), unit: 'ms', core: false },
	{ id: 'ttfb', short: 'TTFB', label: __( 'Time to First Byte', 'helix' ), unit: 'ms', core: false },
];

export const RATING = {
	good: { label: __( 'Good', 'helix' ), tone: 'success', icon: 'check-circle' },
	ni: { label: __( 'Needs improvement', 'helix' ), tone: 'warning', icon: 'alert-triangle' },
	poor: { label: __( 'Poor', 'helix' ), tone: 'danger', icon: 'alert-octagon' },
};

export const TYPE_LABELS = {
	plugin: __( 'Plugin', 'helix' ),
	'mu-plugin': __( 'Must-use plugin', 'helix' ),
	theme: __( 'Theme', 'helix' ),
	core: __( 'Core', 'helix' ),
	dropin: __( 'Drop-in', 'helix' ),
	external: __( 'External', 'helix' ),
	other: __( 'Other', 'helix' ),
};

export function formatMetric( id, value ) {
	if ( value === null || value === undefined || value === '' ) {
		return '–';
	}
	if ( id === 'cls' ) {
		return formatNumber( Number( value ), { maximumFractionDigits: 2, minimumFractionDigits: 2 } );
	}
	return formatMs( value );
}

export function formatMs( value ) {
	const v = Number( value ) || 0;
	if ( v >= 1000 ) {
		/* translators: %s: seconds */
		return sprintf( __( '%s s', 'helix' ), formatNumber( v / 1000, { maximumFractionDigits: 2, minimumFractionDigits: 1 } ) );
	}
	/* translators: %s: milliseconds */
	return sprintf( __( '%s ms', 'helix' ), formatNumber( v, { maximumFractionDigits: v < 10 ? 1 : 0 } ) );
}

export function formatKb( kb ) {
	const v = Number( kb ) || 0;
	if ( v >= 1024 ) {
		/* translators: %s: megabytes */
		return sprintf( __( '%s MB', 'helix' ), formatNumber( v / 1024, { maximumFractionDigits: 1 } ) );
	}
	/* translators: %s: kilobytes */
	return sprintf( __( '%s KB', 'helix' ), formatNumber( v, { maximumFractionDigits: v < 10 ? 1 : 0 } ) );
}

export const TARGETS = [
	{ value: 'home', label: __( 'Home page', 'helix' ) },
	{ value: 'post', label: __( 'Latest post', 'helix' ) },
	{ value: 'admin', label: __( 'Admin dashboard', 'helix' ) },
	{ value: 'url', label: __( 'Other page', 'helix' ) },
];

export function targetLabel( t ) {
	const found = TARGETS.find( ( x ) => x.value === t );
	return found ? found.label : t;
}

/** Path part of a URL on this site, for compact display. */
export function shortUrl( url ) {
	try {
		const u = new URL( url );
		return u.pathname + ( u.search || '' );
	} catch ( e ) {
		return url || '';
	}
}
