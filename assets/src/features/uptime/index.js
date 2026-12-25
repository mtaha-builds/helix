/**
 * Uptime monitoring manifest.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { request, errorMessage } from '../../app';
import './style.scss';

export default {
	id: 'uptime',
	title: __( 'Uptime monitoring', 'helix' ),
	icon: 'pulse',
	tier: 'early-access',
	routes: [
		{
			path: '/uptime',
			title: __( 'Uptime', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/uptime',
			label: __( 'Uptime', 'helix' ),
			icon: 'pulse',
			group: 'monitor',
			order: 15,
		},
	],
	dashboard: [
		{
			id: 'uptime',
			order: 25,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Open uptime monitoring', 'helix' ),
			keywords: [ 'uptime', 'down', 'outage', 'monitor', 'ssl', 'status' ],
			icon: 'pulse',
			path: '/uptime',
		},
		{
			id: 'incidents',
			label: __( 'Show uptime incidents', 'helix' ),
			keywords: [ 'outage', 'downtime', 'incident' ],
			icon: 'history',
			run: ( shell ) => shell.navigate( '/uptime', { tab: 'incidents' } ),
		},
		{
			id: 'sync',
			label: __( 'Refresh uptime monitors', 'helix' ),
			keywords: [ 'uptime', 'sync', 'uptimerobot', 'hub' ],
			icon: 'refresh',
			run: ( shell ) =>
				request( '/uptime/sync', { method: 'POST', data: {} } )
					.then( () => {
						shell.toast.success( __( 'Monitors refreshed.', 'helix' ) );
						shell.navigate( '/uptime' );
					} )
					.catch( ( e ) => shell.toast.error( errorMessage( e ) ) ),
		},
	],
	issueActions: [
		{
			id: 'open-in-uptime',
			label: __( 'Open in Uptime', 'helix' ),
			icon: 'pulse',
			when: ( issue ) => !! issue && ( issue.category === 'uptime' || issue.module === 'uptime' ),
			run: ( issue, shell ) => shell.navigate( '/uptime', issue.check === 'heartbeat' ? { tab: 'heartbeat' } : {} ),
		},
	],
	settings: {
		component: lazy( () => import( './Settings' ) ),
		order: 25,
		title: __( 'Uptime monitoring', 'helix' ),
	},
};
