/**
 * Core page: Settings.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default {
	id: 'core-settings',
	title: __( 'Settings', 'helix' ),
	icon: 'settings',
	tier: 'core',
	core: true,
	routes: [
		{
			path: '/settings',
			title: __( 'Settings', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/settings',
			label: __( 'Settings', 'helix' ),
			group: 'system',
			order: 90,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Go to Settings', 'helix' ),
			keywords: [ 'preferences', 'options', 'features' ],
			path: '/settings',
		},
	],
};
