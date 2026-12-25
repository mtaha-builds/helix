/**
 * Core page: Overview (mission control). Composes the dashboard widgets of
 * every enabled feature with its own scan, severity, environment and
 * activity widgets.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'core-overview',
	title: __( 'Overview', 'helix' ),
	icon: 'home',
	tier: 'core',
	core: true,
	routes: [
		{
			path: '/',
			title: __( 'Overview', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/',
			label: __( 'Overview', 'helix' ),
			group: 'overview',
			order: 0,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Go to overview', 'helix' ),
			keywords: [ 'dashboard', 'home', 'mission control' ],
			path: '/',
		},
	],
};
