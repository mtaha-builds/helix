/**
 * Core page: Issues.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default {
	id: 'core-issues',
	title: __( 'Issues', 'helix' ),
	icon: 'bug',
	tier: 'core',
	core: true,
	routes: [
		{
			path: '/issues',
			title: __( 'Issues', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/issues',
			label: __( 'Issues', 'helix' ),
			group: 'overview',
			order: 10,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Go to Issues', 'helix' ),
			keywords: [ 'triage', 'errors', 'findings' ],
			path: '/issues',
		},
	],
};
