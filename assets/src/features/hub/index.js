/**
 * Helix Hub: several sites in one table.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

const Page = lazy( () => import( /* webpackChunkName: "hlx-hub" */ './Page' ) );

export default {
	id: 'hub',
	title: __( 'Hub', 'helix' ),
	icon: 'grid',
	tier: 'early-access',
	routes: [
		{
			path: '/hub',
			title: __( 'Hub', 'helix' ),
			component: Page,
		},
	],
	nav: [
		{
			path: '/hub',
			label: __( 'Hub', 'helix' ),
			icon: 'grid',
			group: 'agency',
			order: 10,
		},
	],
	dashboard: [
		{
			id: 'hub-sites',
			order: 80,
			span: 1,
			component: lazy(
				() => import( /* webpackChunkName: "hlx-hub-card" */ './Card' )
			),
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Open Hub sites', 'helix' ),
			keywords: [
				'multisite',
				'agency',
				'clients',
				'sites',
				'portfolio',
			],
			icon: 'grid',
			path: '/hub',
		},
		{
			id: 'add',
			label: __( 'Add a site to the Hub', 'helix' ),
			keywords: [ 'pair', 'connect', 'child' ],
			icon: 'plus',
			run: ( shell ) => shell.navigate( '/hub', { add: '1' } ),
		},
		{
			id: 'pair',
			label: __( 'Generate a Hub pairing code for this site', 'helix' ),
			keywords: [ 'pair', 'connect', 'child', 'code' ],
			icon: 'key',
			run: ( shell ) => shell.navigate( '/hub', { tab: 'this-site' } ),
		},
	],
};
