/**
 * Support desk and privacy manifest.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'care',
	title: __( 'Support desk and privacy', 'helix' ),
	icon: 'lifebuoy',
	tier: 'early-access',
	routes: [
		{
			path: '/care',
			title: __( 'Support desk', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/care',
			label: __( 'Support desk', 'helix' ),
			icon: 'lifebuoy',
			group: 'agency',
			order: 30,
		},
	],
	dashboard: [
		{
			id: 'care',
			order: 80,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'new-ticket',
			label: __( 'New support ticket', 'helix' ),
			keywords: [ 'help', 'support', 'ticket', 'agency' ],
			icon: 'plus',
			run: ( shell ) => shell.navigate( '/care', { new: '1' } ),
		},
		{
			id: 'privacy',
			label: __( 'Open cookie scanner and consent', 'helix' ),
			keywords: [ 'gdpr', 'ccpa', 'cookie', 'banner', 'consent' ],
			icon: 'shield',
			run: ( shell ) => shell.navigate( '/care', { tab: 'privacy' } ),
		},
	],
	issueActions: [
		{
			id: 'care-ticket-from-issue',
			label: __( 'Ask the agency about this', 'helix' ),
			icon: 'lifebuoy',
			when: ( issue ) => !! issue && !! issue.title,
			run: ( issue, shell ) =>
				shell.navigate( '/care', {
					new: '1',
					subject: String( issue.title ).slice( 0, 180 ),
					ref: issue.number || issue.id || '',
				} ),
		},
		{
			id: 'care-open-privacy',
			label: __( 'Open privacy tools', 'helix' ),
			icon: 'shield',
			when: ( issue ) => !! issue && issue.category === 'care' && issue.check !== 'sla_breached',
			run: ( issue, shell ) => shell.navigate( '/care', { tab: 'privacy' } ),
		},
	],
	settings: {
		component: lazy( () => import( './Settings' ) ),
		order: 70,
		title: __( 'Support desk and privacy', 'helix' ),
	},
};
