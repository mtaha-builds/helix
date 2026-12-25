/**
 * Shared labels, tones and formatters for the uptime screens.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Badge } from '../../components';
import { formatNumber } from '../../app';

export const STATUS = {
	up: { label: __( 'Up', 'helix' ), tone: 'success', icon: 'check-circle' },
	down: { label: __( 'Down', 'helix' ), tone: 'danger', icon: 'x-circle' },
	pending: { label: __( 'Checking', 'helix' ), tone: 'neutral', icon: 'clock' },
	paused: { label: __( 'Paused', 'helix' ), tone: 'neutral', icon: 'pause' },
};

export const SOURCE = {
	hub: { label: __( 'Hub site', 'helix' ), icon: 'layers' },
	url: { label: __( 'Address', 'helix' ), icon: 'globe' },
	robot: { label: __( 'UptimeRobot', 'helix' ), icon: 'cloud' },
};

export const CAUSES = {
	ok: __( 'Working', 'helix' ),
	dns: __( 'Domain does not resolve', 'helix' ),
	connect: __( 'Connection refused', 'helix' ),
	timeout: __( 'No answer in time', 'helix' ),
	ssl: __( 'Certificate problem', 'helix' ),
	http_5xx: __( 'Server error', 'helix' ),
	http_4xx: __( 'Page not found or refused', 'helix' ),
	keyword_missing: __( 'Expected text missing', 'helix' ),
	keyword_found: __( 'Unwanted text on the page', 'helix' ),
	blocked: __( 'Answered, but blocked the check', 'helix' ),
	unsafe: __( 'Address not allowed', 'helix' ),
	error: __( 'Request failed', 'helix' ),
};

export const CAUSE_KB = {
	dns: 'uptime.cause.dns',
	connect: 'uptime.cause.connect',
	timeout: 'uptime.cause.timeout',
	ssl: 'uptime.cause.ssl',
	http_5xx: 'uptime.cause.http_5xx',
	http_4xx: 'uptime.cause.http_4xx',
	keyword_missing: 'uptime.cause.keyword',
	keyword_found: 'uptime.cause.keyword',
	blocked: 'uptime.cause.blocked',
};

export function statusOf( monitor ) {
	if ( ! monitor ) {
		return STATUS.pending;
	}
	return STATUS[ monitor.status ] || STATUS.pending;
}

export function MonitorStatus( { monitor, size = 'sm' } ) {
	const s = statusOf( monitor );
	const failing = monitor && monitor.status === 'up' && monitor.fail_streak > 0;
	if ( failing ) {
		return (
			<Badge tone="warning" icon="alert-triangle" size={ size } title={ __( 'The last check failed. It is checked again before the site is marked down.', 'helix' ) }>
				{ __( 'Failing, rechecking', 'helix' ) }
			</Badge>
		);
	}
	return (
		<Badge tone={ s.tone } icon={ s.icon } size={ size }>
			{ s.label }
		</Badge>
	);
}

export function pct( value, decimals = 2 ) {
	if ( value === null || value === undefined || ! isFinite( Number( value ) ) ) {
		return '—';
	}
	const n = Number( value );
	const d = n >= 99.995 && n < 100 ? 3 : decimals;
	return sprintf(
		/* translators: %s: percentage number */
		__( '%s%%', 'helix' ),
		formatNumber( n, { minimumFractionDigits: n === 100 ? 0 : d, maximumFractionDigits: n === 100 ? 0 : d } )
	);
}

export function pctTone( value ) {
	if ( value === null || value === undefined ) {
		return 'neutral';
	}
	if ( value >= 99.9 ) {
		return 'success';
	}
	if ( value >= 99 ) {
		return 'warning';
	}
	return 'danger';
}

export function ms( value ) {
	if ( value === null || value === undefined || ! isFinite( Number( value ) ) || Number( value ) <= 0 ) {
		return '—';
	}
	const n = Number( value );
	if ( n < 1000 ) {
		/* translators: %s: milliseconds */
		return sprintf( __( '%s ms', 'helix' ), formatNumber( Math.round( n ) ) );
	}
	/* translators: %s: seconds */
	return sprintf( __( '%s s', 'helix' ), formatNumber( n / 1000, { maximumFractionDigits: 1 } ) );
}

export function duration( seconds ) {
	const s = Math.max( 0, Math.round( Number( seconds ) || 0 ) );
	if ( s < 60 ) {
		/* translators: %d: seconds */
		return sprintf( _n( '%d second', '%d seconds', s, 'helix' ), s );
	}
	const m = Math.floor( s / 60 );
	if ( m < 60 ) {
		/* translators: %d: minutes */
		return sprintf( _n( '%d minute', '%d minutes', m, 'helix' ), m );
	}
	const h = Math.floor( m / 60 );
	if ( h < 48 ) {
		/* translators: 1: hours, 2: minutes */
		return sprintf( __( '%1$d h %2$d min', 'helix' ), h, m % 60 );
	}
	/* translators: 1: days, 2: hours */
	return sprintf( __( '%1$d d %2$d h', 'helix' ), Math.floor( h / 24 ), h % 24 );
}

export function sslLabel( days ) {
	if ( days === null || days === undefined ) {
		return __( 'Not checked', 'helix' );
	}
	if ( days < 0 ) {
		return __( 'Expired', 'helix' );
	}
	/* translators: %d: days */
	return sprintf( _n( '%d day left', '%d days left', days, 'helix' ), days );
}

export function sslTone( days, warn = 14 ) {
	if ( days === null || days === undefined ) {
		return 'neutral';
	}
	if ( days < 0 || days <= 7 ) {
		return 'danger';
	}
	if ( days < warn ) {
		return 'warning';
	}
	return 'success';
}

export function host( url ) {
	try {
		return new window.URL( url ).host;
	} catch ( e ) {
		return url || '';
	}
}

export function intervalLabel( minutes ) {
	/* translators: %d: minutes */
	return sprintf( _n( 'Every %d minute', 'Every %d minutes', minutes, 'helix' ), minutes );
}

export const INTERVALS = [
	{ value: '1', label: __( 'Every minute', 'helix' ) },
	{ value: '5', label: __( 'Every 5 minutes', 'helix' ) },
	{ value: '15', label: __( 'Every 15 minutes', 'helix' ) },
];

export const RANGES = [
	{ value: '24h', label: __( '24 hours', 'helix' ) },
	{ value: '7d', label: __( '7 days', 'helix' ) },
	{ value: '30d', label: __( '30 days', 'helix' ) },
	{ value: '90d', label: __( '90 days', 'helix' ) },
];
