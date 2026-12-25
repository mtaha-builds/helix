/**
 * Shield (firewall and login protection) manifest.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'shield',
	title: __( 'Firewall and login protection', 'helix' ),
	icon: 'shield',
	tier: 'core',
	routes: [
		{
			path: '/shield',
			title: __( 'Shield', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/shield',
			label: __( 'Shield', 'helix' ),
			icon: 'shield',
			group: 'protect',
			order: 15,
		},
	],
	dashboard: [
		{
			id: 'shield',
			order: 35,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Open firewall and login protection', 'helix' ),
			keywords: [ 'firewall', 'waf', 'login', '2fa', 'two-factor', 'captcha', 'brute force', 'lockout' ],
			icon: 'shield',
			path: '/shield',
		},
		{
			id: 'log',
			label: __( 'Show the security log', 'helix' ),
			keywords: [ 'blocked', 'attacks', 'failed logins', 'events' ],
			icon: 'list',
			run: ( shell ) => shell.navigate( '/shield', { tab: 'log' } ),
		},
		{
			id: 'twofa',
			label: __( 'Set up two-factor sign-in', 'helix' ),
			keywords: [ '2fa', 'totp', 'authenticator', 'mfa' ],
			icon: 'key',
			run: ( shell ) => shell.navigate( '/shield', { tab: 'login' } ),
		},
	],
	issueActions: [
		{
			id: 'open-in-shield',
			label: __( 'Open in Shield', 'helix' ),
			icon: 'shield',
			when: ( issue ) => !! issue && ( issue.category === 'shield' || issue.module === 'shield' ),
			run: ( issue, shell ) => {
				const map = { admins_2fa: 'login', failed_logins: 'log', log_only: 'firewall' };
				const params = { tab: map[ issue.check ] || 'overview' };
				if ( issue.check === 'failed_logins' ) {
					params.kind = 'login';
					params.action = 'failed';
				}
				if ( issue.check === 'log_only' ) {
					params.tab = 'log';
					params.action = 'logged';
				}
				shell.navigate( '/shield', params );
			},
		},
	],
};
