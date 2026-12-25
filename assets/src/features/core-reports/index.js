/**
 * Core page: Reports.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default {
	id: 'core-reports',
	title: __( 'Reports', 'helix' ),
	icon: 'file-text',
	tier: 'core',
	core: true,
	routes: [
		{
			path: '/reports',
			title: __( 'Reports', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/reports',
			label: __( 'Reports', 'helix' ),
			group: 'system',
			order: 20,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Go to Reports', 'helix' ),
			keywords: [ 'pdf', 'export', 'share', 'csv' ],
			path: '/reports',
		},
	],
};
