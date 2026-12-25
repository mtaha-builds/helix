/**
 * Core page: Database.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default {
	id: 'core-database',
	title: __( 'Database', 'helix' ),
	icon: 'database',
	tier: 'core',
	core: true,
	routes: [
		{
			path: '/database',
			title: __( 'Database', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/database',
			label: __( 'Database', 'helix' ),
			group: 'monitor',
			order: 40,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Go to Database', 'helix' ),
			keywords: [ 'tables', 'autoload', 'cleanup' ],
			path: '/database',
		},
	],
};
