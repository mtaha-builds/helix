/**
 * Search and redirects (seo-suite) manifest: Search Console, keyword positions,
 * redirects, 404 log, structured data and meta tags.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'seo-suite',
	title: __( 'Search and redirects', 'helix' ),
	icon: 'search',
	tier: 'early-access',
	routes: [
		{
			path: '/seo-suite',
			title: __( 'Search and redirects', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/seo-suite',
			label: __( 'Search and redirects', 'helix' ),
			icon: 'search',
			group: 'improve',
			order: 47,
		},
	],
	dashboard: [
		{
			id: 'seo-suite',
			order: 66,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{ id: 'open', label: __( 'Open Search Console data', 'helix' ), keywords: [ 'gsc', 'google', 'clicks', 'queries' ], icon: 'search', run: ( shell ) => shell.navigate( '/seo-suite', { tab: 'search' } ) },
		{ id: 'redirects', label: __( 'Manage redirects', 'helix' ), keywords: [ '301', 'redirect', 'move' ], icon: 'arrow-right', run: ( shell ) => shell.navigate( '/seo-suite', { tab: 'redirects' } ) },
		{ id: '404', label: __( 'Show the 404 log', 'helix' ), keywords: [ 'not found', 'missing' ], icon: 'link-broken', run: ( shell ) => shell.navigate( '/seo-suite', { tab: 'notfound' } ) },
		{ id: 'schema', label: __( 'Edit structured data', 'helix' ), keywords: [ 'schema', 'json-ld', 'rich results' ], icon: 'code', run: ( shell ) => shell.navigate( '/seo-suite', { tab: 'schema' } ) },
		{ id: 'meta', label: __( 'Edit meta titles and descriptions', 'helix' ), keywords: [ 'meta', 'title', 'description', 'snippet' ], icon: 'type', run: ( shell ) => shell.navigate( '/seo-suite', { tab: 'meta' } ) },
	],
	issueActions: [
		{
			id: 'open-seo-suite',
			label: __( 'Open in Search and redirects', 'helix' ),
			icon: 'search',
			when: ( issue ) => !! issue && ( issue.category === 'seo-suite' || issue.module === 'seo-suite' ),
			run: ( issue, shell ) => {
				const map = { gsc_not_connected: 'search', losing_clicks: 'search', traffic_404: 'notfound', redirect_loops: 'redirects', schema_errors: 'schema' };
				shell.navigate( '/seo-suite', { tab: map[ issue.check ] || 'overview' } );
			},
		},
	],
	settings: {
		component: lazy( () => import( './Settings' ) ),
		order: 47,
		title: __( 'Search and redirects', 'helix' ),
	},
};
