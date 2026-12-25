/**
 * Maintenance feature manifest: database cleanup + hardening & fix center.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'maintenance',
	title: __( 'Maintenance', 'helix' ),
	icon: 'broom',
	tier: 'core',
	routes: [
		{
			path: '/cleanup',
			title: __( 'Database cleanup', 'helix' ),
			component: lazy( () => import( './CleanupPage' ) ),
		},
		{
			path: '/hardening',
			title: __( 'Hardening', 'helix' ),
			component: lazy( () => import( './HardeningPage' ) ),
		},
	],
	nav: [
		{
			path: '/cleanup',
			label: __( 'Database cleanup', 'helix' ),
			icon: 'database',
			group: 'improve',
			order: 60,
		},
		{
			path: '/hardening',
			label: __( 'Hardening', 'helix' ),
			icon: 'shield-check',
			group: 'protect',
			order: 40,
		},
	],
	dashboard: [
		{
			id: 'maintenance',
			order: 60,
			span: 1,
			component: lazy( () => import( './DashboardCard' ) ),
		},
	],
	issueActions: [
		{
			id: 'open-cleanup',
			label: __( 'Open database cleanup', 'helix' ),
			icon: 'database',
			when: ( issue ) => issue && issue.category === 'maintenance' && issue.check !== 'hardening',
			run: ( issue, shell ) => shell.navigate( '/cleanup', issue.check === 'table_overhead' ? { tab: 'tables' } : {} ),
		},
		{
			id: 'open-hardening',
			label: __( 'Review hardening rules', 'helix' ),
			icon: 'shield-check',
			when: ( issue ) => issue && issue.category === 'maintenance' && issue.check === 'hardening',
			run: ( issue, shell ) => shell.navigate( '/hardening' ),
		},
	],
	commands: [
		{
			id: 'cleanup',
			label: __( 'Open database cleanup', 'helix' ),
			keywords: [ 'database', 'revisions', 'transients', 'optimize', 'clean' ],
			icon: 'database',
			path: '/cleanup',
		},
		{
			id: 'tables',
			label: __( 'Show database tables and overhead', 'helix' ),
			keywords: [ 'optimize', 'tables', 'size' ],
			icon: 'table',
			run: ( shell ) => shell.navigate( '/cleanup', { tab: 'tables' } ),
		},
		{
			id: 'hardening',
			label: __( 'Open hardening rules', 'helix' ),
			keywords: [ 'xml-rpc', 'headers', 'login', 'security', 'harden' ],
			icon: 'shield-check',
			path: '/hardening',
		},
	],
};
