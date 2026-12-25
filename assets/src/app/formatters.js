/**
 * Formatting helpers (numbers, bytes, dates, durations).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { severityOrder } from './labels';

export { severityOrder };

function locale() {
	const data = window.helixData || {};
	const raw = data.locale || document.documentElement.lang || 'en-US';
	return String( raw ).replace( '_', '-' );
}

export function toDate( value ) {
	if ( ! value ) {
		return null;
	}
	if ( value instanceof Date ) {
		return value;
	}
	let str = String( value );
	// "Y-m-d H:i:s" without zone is UTC by contract.
	if ( /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test( str ) ) {
		str = str.replace( ' ', 'T' ) + 'Z';
	}
	const d = new Date( str );
	return isNaN( d.getTime() ) ? null : d;
}

export function formatNumber( value, options = {} ) {
	const n = Number( value );
	if ( ! isFinite( n ) ) {
		return '—';
	}
	try {
		return new Intl.NumberFormat( locale(), options ).format( n );
	} catch ( e ) {
		return String( n );
	}
}

export function formatBytes( bytes, decimals = 1 ) {
	const n = Number( bytes );
	if ( ! isFinite( n ) || n < 0 ) {
		return '—';
	}
	if ( n < 1024 ) {
		/* translators: %s: number of bytes */
		return sprintf( __( '%s B', 'helix' ), formatNumber( n ) );
	}
	const units = [ 'KB', 'MB', 'GB', 'TB', 'PB' ];
	let v = n;
	let i = -1;
	do {
		v /= 1024;
		i++;
	} while ( v >= 1024 && i < units.length - 1 );
	return (
		formatNumber( v, { maximumFractionDigits: decimals } ) +
		' ' +
		units[ i ]
	);
}

export function formatDate( value, options = {} ) {
	const d = toDate( value );
	if ( ! d ) {
		return '—';
	}
	try {
		return new Intl.DateTimeFormat( locale(), {
			dateStyle: 'medium',
			...options,
		} ).format( d );
	} catch ( e ) {
		return d.toLocaleDateString();
	}
}

export function formatDateTime( value ) {
	const d = toDate( value );
	if ( ! d ) {
		return '—';
	}
	try {
		return new Intl.DateTimeFormat( locale(), {
			dateStyle: 'medium',
			timeStyle: 'short',
		} ).format( d );
	} catch ( e ) {
		return d.toLocaleString();
	}
}

export function formatRelative( value, now = Date.now() ) {
	const d = toDate( value );
	if ( ! d ) {
		return __( 'never', 'helix' );
	}
	const diff = Math.round( ( d.getTime() - now ) / 1000 );
	const abs = Math.abs( diff );
	if ( abs < 45 ) {
		return __( 'just now', 'helix' );
	}
	const steps = [
		[ 60, 'second', 1 ],
		[ 3600, 'minute', 60 ],
		[ 86400, 'hour', 3600 ],
		[ 604800, 'day', 86400 ],
		[ 2629800, 'week', 604800 ],
		[ 31557600, 'month', 2629800 ],
		[ Infinity, 'year', 31557600 ],
	];
	for ( const [ limit, unit, div ] of steps ) {
		if ( abs < limit ) {
			const v = Math.round( diff / div );
			try {
				return new Intl.RelativeTimeFormat( locale(), {
					numeric: 'auto',
				} ).format( v, unit );
			} catch ( e ) {
				return formatDateTime( d );
			}
		}
	}
	return formatDateTime( d );
}

export function formatDuration( ms ) {
	const n = Number( ms );
	if ( ! isFinite( n ) || n < 0 ) {
		return '—';
	}
	if ( n < 1000 ) {
		return sprintf(
			/* translators: %s: milliseconds */
			__( '%s ms', 'helix' ),
			formatNumber( Math.round( n ) )
		);
	}
	const s = n / 1000;
	if ( s < 60 ) {
		return sprintf(
			/* translators: %s: seconds */
			__( '%s s', 'helix' ),
			formatNumber( s, { maximumFractionDigits: 1 } )
		);
	}
	const m = Math.floor( s / 60 );
	const rest = Math.round( s % 60 );
	/* translators: 1: minutes, 2: seconds */
	return sprintf( __( '%1$d min %2$d s', 'helix' ), m, rest );
}

export function formatPercent( value, decimals = 0 ) {
	const n = Number( value );
	if ( ! isFinite( n ) ) {
		return '—';
	}
	return formatNumber( n / 100, {
		style: 'percent',
		maximumFractionDigits: decimals,
	} );
}

export function pluralIssues( count ) {
	return sprintf(
		/* translators: %s: number of issues */
		_n( '%s issue', '%s issues', count, 'helix' ),
		formatNumber( count )
	);
}

export function sortBySeverity( items, key = 'severity' ) {
	return [ ...( items || [] ) ].sort(
		( a, b ) =>
			( severityOrder[ a[ key ] ] ?? 9 ) -
			( severityOrder[ b[ key ] ] ?? 9 )
	);
}

/** Turns snake_case / kebab keys into readable labels. */
export function humanize( key ) {
	const s = String( key || '' )
		.replace( /[_-]+/g, ' ' )
		.trim();
	return s.charAt( 0 ).toUpperCase() + s.slice( 1 );
}

export function isScalar( v ) {
	return v === null || [ 'string', 'number', 'boolean' ].includes( typeof v );
}

export function formatScalar( v ) {
	if ( v === null || v === undefined || v === '' ) {
		return '—';
	}
	if ( v === true ) {
		return __( 'Yes', 'helix' );
	}
	if ( v === false ) {
		return __( 'No', 'helix' );
	}
	if ( typeof v === 'number' ) {
		return formatNumber( v );
	}
	return String( v );
}
