/**
 * Shared labels for the support desk.
 */
import { __, sprintf } from '@wordpress/i18n';

export const STATUS = {
	open: { label: __( 'Open', 'helix' ), tone: 'info', icon: 'circle-dot' },
	pending: { label: __( 'With the agency', 'helix' ), tone: 'brand', icon: 'clock' },
	waiting: { label: __( 'Waiting on you', 'helix' ), tone: 'warning', icon: 'message' },
	resolved: { label: __( 'Resolved', 'helix' ), tone: 'success', icon: 'check-circle' },
	closed: { label: __( 'Closed', 'helix' ), tone: 'neutral', icon: 'archive' },
};

export const CATEGORY = {
	question: __( 'Question', 'helix' ),
	bug: __( 'Something is broken', 'helix' ),
	outage: __( 'Site is down', 'helix' ),
	change: __( 'Change request', 'helix' ),
	content: __( 'Content update', 'helix' ),
	security: __( 'Security', 'helix' ),
	billing: __( 'Billing', 'helix' ),
	other: __( 'Other', 'helix' ),
};

export const PRIORITY = {
	urgent: __( 'Urgent', 'helix' ),
	high: __( 'High', 'helix' ),
	normal: __( 'Normal', 'helix' ),
	low: __( 'Low', 'helix' ),
};

export const COOKIE_CATEGORY = {
	necessary: { label: __( 'Necessary', 'helix' ), tone: 'success' },
	preferences: { label: __( 'Preferences', 'helix' ), tone: 'info' },
	statistics: { label: __( 'Statistics', 'helix' ), tone: 'warning' },
	marketing: { label: __( 'Marketing', 'helix' ), tone: 'danger' },
	unknown: { label: __( 'Not yet classified', 'helix' ), tone: 'neutral' },
};

export function minutesLabel( min ) {
	const m = parseInt( min, 10 ) || 0;
	if ( m < 60 ) {
		/* translators: %d: minutes */
		return sprintf( __( '%d min', 'helix' ), m );
	}
	if ( m % 60 === 0 ) {
		/* translators: %d: hours */
		return sprintf( __( '%d h', 'helix' ), m / 60 );
	}
	/* translators: 1: hours, 2: minutes */
	return sprintf( __( '%1$d h %2$d min', 'helix' ), Math.floor( m / 60 ), m % 60 );
}

export function timerText( t ) {
	if ( ! t || t.state === 'none' ) {
		return { text: __( 'No target', 'helix' ), tone: 'neutral', icon: 'minus-circle' };
	}
	const due = new Date( t.due );
	const diff = Math.round( ( due.getTime() - Date.now() ) / 60000 );
	const rel = ( mins ) => {
		const a = Math.abs( mins );
		if ( a < 60 ) {
			return sprintf( /* translators: %d: minutes */ __( '%d min', 'helix' ), a );
		}
		if ( a < 60 * 48 ) {
			return sprintf( /* translators: %d: hours */ __( '%d h', 'helix' ), Math.round( a / 60 ) );
		}
		return sprintf( /* translators: %d: days */ __( '%d days', 'helix' ), Math.round( a / 1440 ) );
	};
	switch ( t.state ) {
		case 'met':
			return { text: __( 'Met', 'helix' ), tone: 'success', icon: 'check-circle' };
		case 'missed':
			return { text: __( 'Missed', 'helix' ), tone: 'danger', icon: 'x-circle' };
		case 'breached':
			/* translators: %s: duration */
			return { text: sprintf( __( 'Overdue by %s', 'helix' ), rel( diff ) ), tone: 'danger', icon: 'alert-octagon' };
		case 'warning':
			/* translators: %s: duration */
			return { text: sprintf( __( 'Due in %s', 'helix' ), rel( diff ) ), tone: 'warning', icon: 'timer' };
		default:
			/* translators: %s: duration */
			return { text: sprintf( __( 'Due in %s', 'helix' ), rel( diff ) ), tone: 'neutral', icon: 'clock' };
	}
}
