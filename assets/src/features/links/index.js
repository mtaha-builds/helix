/**
 * Links (broken link checker) manifest.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { request, errorMessage } from '../../app';
import './style.scss';

export default {
	id: 'links',
	title: __( 'Links', 'helix' ),
	icon: 'link',
	tier: 'core',
	routes: [
		{
			path: '/links',
			title: __( 'Links', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/links',
			label: __( 'Links', 'helix' ),
			icon: 'link',
			group: 'improve',
			order: 45,
		},
	],
	dashboard: [
		{
			id: 'links',
			order: 65,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Open links', 'helix' ),
			keywords: [ 'broken', 'redirect', '404', 'url' ],
			icon: 'link',
			path: '/links',
		},
		{
			id: 'broken',
			label: __( 'Show broken links', 'helix' ),
			keywords: [ 'dead', '404', 'link' ],
			icon: 'link-broken',
			run: ( shell ) => shell.navigate( '/links', { status: 'broken' } ),
		},
		{
			id: 'check',
			label: __( 'Check links now', 'helix' ),
			keywords: [ 'scan', 'broken', 'link checker' ],
			icon: 'play',
			run: ( shell ) =>
				request( '/links/scan', { method: 'POST', data: { mode: 'full' } } )
					.then( () => {
						shell.toast.info( __( 'Link check started in the background.', 'helix' ) );
						shell.navigate( '/links' );
					} )
					.catch( ( e ) => shell.toast.error( errorMessage( e ) ) ),
		},
	],
	issueActions: [
		{
			id: 'open-in-links',
			label: __( 'Open in Links', 'helix' ),
			icon: 'link',
			when: ( issue ) => !! issue && ( issue.category === 'links' || issue.module === 'links' ),
			run: ( issue, shell ) => {
				const map = { redirects: 'redirect', warnings: 'warning' };
				const ev = issue.evidence && typeof issue.evidence === 'object' ? issue.evidence : {};
				shell.navigate( '/links', {
					status: map[ issue.check ] || 'broken',
					q: ev.url ? String( ev.url ) : undefined,
				} );
			},
		},
	],
	settings: {
		component: lazy( () => import( './Settings' ) ),
		order: 45,
		title: __( 'Link checker', 'helix' ),
	},
};
