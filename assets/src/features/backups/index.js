/**
 * Backups and restore manifest.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'backups',
	title: __( 'Backups', 'helix' ),
	icon: 'archive',
	tier: 'core',
	routes: [
		{
			path: '/backups',
			title: __( 'Backups', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/backups',
			label: __( 'Backups', 'helix' ),
			icon: 'archive',
			group: 'protect',
			order: 30,
		},
	],
	dashboard: [
		{
			id: 'backups',
			order: 25,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Open backups', 'helix' ),
			keywords: [ 'backup', 'restore', 'export', 's3', 'ftp' ],
			icon: 'archive',
			path: '/backups',
		},
		{
			id: 'run',
			label: __( 'Back up now', 'helix' ),
			keywords: [ 'backup', 'snapshot', 'export' ],
			icon: 'play',
			run: ( shell ) => shell.navigate( '/backups', { run: '1' } ),
		},
		{
			id: 'destinations',
			label: __( 'Backup destinations', 'helix' ),
			keywords: [ 's3', 'b2', 'r2', 'wasabi', 'ftp', 'off-site' ],
			icon: 'cloud',
			run: ( shell ) => shell.navigate( '/backups', { tab: 'destinations' } ),
		},
	],
	issueActions: [
		{
			id: 'open-in-backups',
			label: __( 'Open in Backups', 'helix' ),
			icon: 'archive',
			when: ( issue ) => !! issue && ( issue.category === 'backups' || issue.module === 'backups' ),
			run: ( issue, shell ) =>
				shell.navigate( '/backups', issue.check === 'destination' ? { tab: 'destinations' } : {} ),
		},
	],
	settings: {
		component: lazy( () => import( './Settings' ) ),
		order: 30,
		title: __( 'Backups', 'helix' ),
	},
};
