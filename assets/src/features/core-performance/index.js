/**
 * Core page: Performance.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default {
	id: 'core-performance',
	title: __( 'Performance', 'helix' ),
	icon: 'gauge',
	tier: 'core',
	core: true,
	routes: [
		{
			path: '/performance',
			title: __( 'Performance', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/performance',
			label: __( 'Performance', 'helix' ),
			group: 'monitor',
			order: 30,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Go to Performance', 'helix' ),
			keywords: [ 'speed', 'cache', 'autoload' ],
			path: '/performance',
		},
	],
};
