/**
 * Small helpers shared by the assistant screens.
 */
import { __ } from '@wordpress/i18n';

export function pillarLabel( pillar ) {
	const labels = ( window.helixData && window.helixData.pillars ) || {};
	return labels[ pillar ] || pillar || '';
}

export const EFFORT = {
	minutes: __( 'Minutes', 'helix' ),
	hour: __( 'About an hour', 'helix' ),
	day: __( 'A day or more', 'helix' ),
};

export const IMPACT = {
	high: __( 'High', 'helix' ),
	medium: __( 'Medium', 'helix' ),
	low: __( 'Low', 'helix' ),
};

export const IMPACT_TONE = {
	high: 'danger',
	medium: 'warning',
	low: 'neutral',
};

export const DISCLAIMER = __(
	"Answers come from your site's data and Helix's built-in guide. Nothing leaves your site.",
	'helix'
);
