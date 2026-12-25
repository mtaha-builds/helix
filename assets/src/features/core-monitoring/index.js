/**
 * Core page: Monitoring.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default {
	id: 'core-monitoring',
	title: __( 'Monitoring', 'helix' ),
	icon: 'bell',
	tier: 'core',
	core: true,
	routes: [
		{
			path: '/monitoring',
			title: __( 'Monitoring', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/monitoring',
			label: __( 'Monitoring', 'helix' ),
			group: 'monitor',
			order: 10,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Go to Monitoring', 'helix' ),
			keywords: [ 'uptime', 'alerts', 'errors' ],
			path: '/monitoring',
		},
	],
};
