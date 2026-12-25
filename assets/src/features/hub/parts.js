/**
 * Small shared pieces for the Hub screens.
 */
import { __ } from '@wordpress/i18n';
import { Tag, Tooltip } from '../../components';

const STATUS = {
	ok: {
		tone: 'success',
		label: __( 'Connected', 'helix' ),
		icon: 'check-circle',
	},
	error: {
		tone: 'warning',
		label: __( 'Unreachable', 'helix' ),
		icon: 'alert-triangle',
	},
	revoked: {
		tone: 'danger',
		label: __( 'Revoked', 'helix' ),
		icon: 'x-circle',
	},
	pending: {
		tone: 'neutral',
		label: __( 'Pending', 'helix' ),
		icon: 'clock',
	},
};

export function statusInfo( status ) {
	return STATUS[ status ] || STATUS.pending;
}

export function StatusTag( { site } ) {
	const info = statusInfo( site.status );
	const tag = (
		<Tag tone={ info.tone } icon={ info.icon }>
			{ info.label }
		</Tag>
	);
	if ( site.last_error && site.status !== 'ok' ) {
		return <Tooltip content={ site.last_error }>{ tag }</Tooltip>;
	}
	return tag;
}

/**
 * Host part of a URL without scheme and trailing slash.
 *
 * @param {string} url URL.
 * @return {string} Short URL.
 */
export function shortUrl( url ) {
	return String( url || '' )
		.replace( /^https?:\/\//, '' )
		.replace( /\/$/, '' );
}
