/**
 * Safe updates feature manifest: activity log, timeline, safe updates.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'safe-updates',
	title: __( 'Safe updates & activity', 'helix' ),
	icon: 'package',
	tier: 'core',
	routes: [
		{
			path: '/updates',
			title: __( 'Updates', 'helix' ),
			component: lazy( () => import( './UpdatesPage' ) ),
		},
		{
			path: '/activity',
			title: __( 'Activity log', 'helix' ),
			component: lazy( () => import( './ActivityPage' ) ),
		},
		{
			path: '/timeline',
			title: __( 'Timeline', 'helix' ),
			component: lazy( () => import( './TimelinePage' ) ),
		},
	],
	nav: [
		{
			path: '/updates',
			label: __( 'Updates', 'helix' ),
			icon: 'package',
			group: 'improve',
			order: 20,
		},
		{
			path: '/activity',
			label: __( 'Activity log', 'helix' ),
			icon: 'list',
			group: 'monitor',
			order: 40,
		},
		{
			path: '/timeline',
			label: __( 'Timeline', 'helix' ),
			icon: 'history',
			group: 'monitor',
			order: 41,
		},
	],
	dashboard: [
		{
			id: 'recent-changes',
			order: 45,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'open-updates',
			label: __( 'Open updates', 'helix' ),
			keywords: [ 'update', 'upgrade', 'plugin', 'theme', 'rollback' ],
			path: '/updates',
		},
		{
			id: 'open-activity',
			label: __( 'Open activity log', 'helix' ),
			keywords: [ 'audit', 'log', 'who', 'changes', 'login' ],
			path: '/activity',
		},
		{
			id: 'open-timeline',
			label: __( 'Open timeline', 'helix' ),
			keywords: [ 'history', 'what changed', 'events' ],
			path: '/timeline',
		},
		{
			id: 'failed-logins',
			label: __( 'Show failed logins', 'helix' ),
			keywords: [ 'brute force', 'login', 'security' ],
			run: ( shell ) => shell.navigate( '/activity', { category: 'auth', q: 'auth.failed' } ),
		},
	],
	issueActions: [
		{
			id: 'open-updates',
			label: __( 'Open updates', 'helix' ),
			icon: 'package',
			when: ( issue ) => issue && issue.category === 'safe-updates',
			run: ( issue, shell ) => shell.navigate( '/updates' ),
		},
	],
};
