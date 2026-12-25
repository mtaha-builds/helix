/**
 * Core page: Run diagnostics.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default {
	id: 'core-scan',
	title: __( 'Run diagnostics', 'helix' ),
	icon: 'scan',
	tier: 'core',
	core: true,
	routes: [
		{
			path: '/scan',
			title: __( 'Run diagnostics', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/scan',
			label: __( 'Run diagnostics', 'helix' ),
			group: 'system',
			order: 10,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Open run diagnostics', 'helix' ),
			keywords: [ 'scan', 'check', 'diagnose' ],
			path: '/scan',
		},
	],
};
