/**
 * Core page: Security.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default {
	id: 'core-security',
	title: __( 'Security', 'helix' ),
	icon: 'shield',
	tier: 'core',
	core: true,
	routes: [
		{
			path: '/security',
			title: __( 'Security', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/security',
			label: __( 'Security', 'helix' ),
			group: 'protect',
			order: 10,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Go to Security', 'helix' ),
			keywords: [ 'hardening', 'audit', 'files' ],
			path: '/security',
		},
	],
};
