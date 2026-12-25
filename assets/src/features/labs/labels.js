/**
 * Shared labels and thresholds (Google's published "good / needs improvement / poor" limits).
 */
import { __, sprintf } from '@wordpress/i18n';

export const METRICS = {
	lcp_ms: { label: __( 'Largest Contentful Paint', 'helix' ), short: 'LCP', good: 2500, poor: 4000, unit: 'ms' },
	fcp_ms: { label: __( 'First Contentful Paint', 'helix' ), short: 'FCP', good: 1800, poor: 3000, unit: 'ms' },
	tbt_ms: { label: __( 'Total Blocking Time', 'helix' ), short: 'TBT', good: 200, poor: 600, unit: 'ms' },
	si_ms: { label: __( 'Speed Index', 'helix' ), short: 'SI', good: 3400, poor: 5800, unit: 'ms' },
	cls: { label: __( 'Cumulative Layout Shift', 'helix' ), short: 'CLS', good: 0.1, poor: 0.25, unit: '' },
};

export const FIELD = {
	lcp: { label: __( 'Largest Contentful Paint', 'helix' ), short: 'LCP', unit: 'ms' },
	inp: { label: __( 'Interaction to Next Paint', 'helix' ), short: 'INP', unit: 'ms' },
	cls: { label: __( 'Cumulative Layout Shift', 'helix' ), short: 'CLS', unit: '' },
	fcp: { label: __( 'First Contentful Paint', 'helix' ), short: 'FCP', unit: 'ms' },
	ttfb: { label: __( 'Time to First Byte', 'helix' ), short: 'TTFB', unit: 'ms' },
};

export const CATEGORY_LABELS = {
	performance: __( 'Performance', 'helix' ),
	accessibility: __( 'Accessibility', 'helix' ),
	best_practices: __( 'Best practices', 'helix' ),
	seo: __( 'SEO', 'helix' ),
};

export const FIELD_CATEGORY = {
	fast: { label: __( 'Good', 'helix' ), tone: 'success' },
	average: { label: __( 'Needs improvement', 'helix' ), tone: 'warning' },
	slow: { label: __( 'Poor', 'helix' ), tone: 'danger' },
};

export function scoreTone( score ) {
	if ( score === null || score === undefined ) {
		return 'neutral';
	}
	if ( score >= 90 ) {
		return 'success';
	}
	return score >= 50 ? 'warning' : 'danger';
}

export function metricTone( key, value ) {
	const m = METRICS[ key ];
	if ( ! m || value === null || value === undefined ) {
		return 'neutral';
	}
	if ( value <= m.good ) {
		return 'success';
	}
	return value <= m.poor ? 'warning' : 'danger';
}

export function formatMetric( key, value ) {
	if ( value === null || value === undefined ) {
		return '—';
	}
	if ( key === 'cls' ) {
		return Number( value ).toFixed( 2 );
	}
	if ( value >= 1000 ) {
		return sprintf( /* translators: %s: seconds */ __( '%s s', 'helix' ), ( value / 1000 ).toFixed( 1 ) );
	}
	return sprintf( /* translators: %d: milliseconds */ __( '%d ms', 'helix' ), Math.round( value ) );
}

export function deviceLabel( s ) {
	return s === 'desktop' ? __( 'Desktop', 'helix' ) : __( 'Mobile', 'helix' );
}

export function psiReportUrl( url, strategy ) {
	return (
		'https://pagespeed.web.dev/analysis?url=' +
		encodeURIComponent( url ) +
		'&form_factor=' +
		( strategy === 'desktop' ? 'desktop' : 'mobile' )
	);
}

export function shortPath( url ) {
	try {
		const u = new URL( url );
		return ( u.pathname || '/' ) + ( u.search || '' );
	} catch ( e ) {
		return url;
	}
}

export function parseUrlList( text ) {
	return String( text || '' )
		.split( /[\n,]+/ )
		.map( ( s ) => s.trim() )
		.filter( Boolean );
}
