/**
 * Core page: Snapshots.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default {
	id: 'core-snapshots',
	title: __( 'Snapshots', 'helix' ),
	icon: 'history',
	tier: 'core',
	core: true,
	routes: [
		{
			path: '/snapshots',
			title: __( 'Snapshots', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/snapshots',
			label: __( 'Snapshots', 'helix' ),
			group: 'monitor',
			order: 20,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Go to Snapshots', 'helix' ),
			keywords: [ 'history', 'compare', 'diff' ],
			path: '/snapshots',
		},
	],
};
