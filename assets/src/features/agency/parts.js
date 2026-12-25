/**
 * Small shared bits for the agency pages.
 */
import { __ } from '@wordpress/i18n';

export const SEVERITIES = [
	{ value: 'critical', label: __( 'Critical only', 'helix' ) },
	{ value: 'high', label: __( 'High and above', 'helix' ) },
	{ value: 'medium', label: __( 'Medium and above', 'helix' ) },
	{ value: 'low', label: __( 'Low and above', 'helix' ) },
	{ value: 'info', label: __( 'Everything', 'helix' ) },
];

export const CHANNEL_TYPES = {
	slack: {
		label: 'Slack',
		help: __( 'Slack › Apps › Incoming Webhooks › Add to a channel, then paste the https://hooks.slack.com/… URL.', 'helix' ),
		placeholder: 'https://hooks.slack.com/services/…',
	},
	teams: {
		label: 'Microsoft Teams',
		help: __( 'In Teams, add an Incoming Webhook (or a Workflows webhook) to the channel and paste its URL.', 'helix' ),
		placeholder: 'https://….webhook.office.com/…',
	},
	discord: {
		label: 'Discord',
		help: __( 'Server settings › Integrations › Webhooks › New webhook › Copy webhook URL.', 'helix' ),
		placeholder: 'https://discord.com/api/webhooks/…',
	},
	webhook: {
		label: __( 'JSON webhook', 'helix' ),
		help: __( 'Helix POSTs JSON signed with HMAC-SHA256 in the X-Helix-Signature header (sha256=<hex of the raw body>).', 'helix' ),
		placeholder: 'https://example.com/hooks/helix',
	},
};

export const STATUS_TONES = {
	sent: 'success',
	failed: 'danger',
	retrying: 'warning',
	queued: 'info',
	skipped: 'neutral',
};

export const STATUS_LABELS = {
	sent: __( 'Sent', 'helix' ),
	failed: __( 'Failed', 'helix' ),
	retrying: __( 'Retrying', 'helix' ),
	queued: __( 'Queued', 'helix' ),
	skipped: __( 'Skipped', 'helix' ),
};

export const ERROR_LABELS = {
	rate_limited: __( 'Rate limit reached', 'helix' ),
	channel_disabled: __( 'Channel turned off', 'helix' ),
	channel_deleted: __( 'Channel deleted', 'helix' ),
};

/** WCAG contrast ratio of two #rrggbb colours (null when invalid). */
export function contrast( a, b ) {
	const lum = ( hex ) => {
		let h = String( hex || '' ).replace( '#', '' );
		if ( h.length === 3 ) {
			h = h
				.split( '' )
				.map( ( c ) => c + c )
				.join( '' );
		}
		if ( ! /^[0-9a-f]{6}$/i.test( h ) ) {
			return null;
		}
		const c = [ 0, 2, 4 ].map( ( i ) => {
			const v = parseInt( h.slice( i, i + 2 ), 16 ) / 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow( ( v + 0.055 ) / 1.055, 2.4 );
		} );
		return 0.2126 * c[ 0 ] + 0.7152 * c[ 1 ] + 0.0722 * c[ 2 ];
	};
	const la = lum( a );
	const lb = lum( b );
	if ( la === null || lb === null ) {
		return null;
	}
	return ( Math.max( la, lb ) + 0.05 ) / ( Math.min( la, lb ) + 0.05 );
}

export const WEEKDAYS = [
	__( 'Sunday', 'helix' ),
	__( 'Monday', 'helix' ),
	__( 'Tuesday', 'helix' ),
	__( 'Wednesday', 'helix' ),
	__( 'Thursday', 'helix' ),
	__( 'Friday', 'helix' ),
	__( 'Saturday', 'helix' ),
];
