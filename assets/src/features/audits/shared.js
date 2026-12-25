/**
 * Shared bits for the audits pages.
 */
import { __ } from '@wordpress/i18n';
import { Tag } from '../../components';

export const IMPACTS = [ 'critical', 'serious', 'moderate', 'minor' ];

export const IMPACT_LABELS = {
	critical: __( 'Critical', 'helix' ),
	serious: __( 'Serious', 'helix' ),
	moderate: __( 'Moderate', 'helix' ),
	minor: __( 'Minor', 'helix' ),
};

export const IMPACT_TONES = {
	critical: 'danger',
	serious: 'orange',
	moderate: 'warning',
	minor: 'neutral',
};

export function ImpactTag( { impact } ) {
	return (
		<Tag tone={ IMPACT_TONES[ impact ] || 'neutral' } dot>
			{ IMPACT_LABELS[ impact ] || impact }
		</Tag>
	);
}

const data = () => window.helixData || {};

/**
 * Path relative to the home URL ("/about/"), for dense tables.
 *
 * @param {string} url
 * @param {string} home
 * @return {string} Short path.
 */
export function shortUrl( url, home ) {
	const base = String( home || data().siteUrl || '' ).replace( /\/+$/, '' );
	const u = String( url || '' );
	if ( base && u.indexOf( base ) === 0 ) {
		const rest = u.slice( base.length );
		return rest || '/';
	}
	return u.replace( /^https?:\/\/[^/]+/, '' ) || '/';
}

export function pct( part, whole ) {
	if ( ! whole ) {
		return 0;
	}
	return Math.round( ( part / whole ) * 100 );
}

export const SOURCE_LABELS = {
	home: __( 'Home', 'helix' ),
	menu: __( 'Menu', 'helix' ),
	page: __( 'Page', 'helix' ),
	post: __( 'Post', 'helix' ),
	custom: __( 'Custom', 'helix' ),
};

/**
 * Same-origin, front-end URL check mirrored from the server.
 *
 * @param {string} url
 * @param {string} home
 * @return {boolean} Valid.
 */
export function isAuditableUrl( url, home ) {
	try {
		const u = new URL( url );
		const h = new URL( home );
		const strip = ( x ) => x.replace( /^www\./, '' );
		if ( ! /^https?:$/.test( u.protocol ) ) {
			return false;
		}
		if ( strip( u.hostname ) !== strip( h.hostname ) ) {
			return false;
		}
		return ! /\/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php)/i.test(
			u.pathname
		);
	} catch {
		return false;
	}
}
