/**
 * Staging site manifest: copy the site into a private sub-folder, push chosen
 * changes back to live with a backup and undo, delete the copy.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'staging',
	title: __( 'Staging site', 'helix' ),
	icon: 'layers',
	tier: 'core',
	routes: [
		{
			path: '/staging',
			title: __( 'Staging site', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/staging',
			label: __( 'Staging', 'helix' ),
			icon: 'layers',
			group: 'system',
			order: 30,
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Open staging site', 'helix' ),
			keywords: [ 'staging', 'copy', 'clone', 'test', 'push to live', 'dev' ],
			icon: 'layers',
			path: '/staging',
		},
		{
			id: 'create',
			label: __( 'Create a staging copy', 'helix' ),
			keywords: [ 'staging', 'clone', 'copy site' ],
			icon: 'plus',
			run: ( shell ) => shell.navigate( '/staging', { create: '1' } ),
		},
	],
	issueActions: [
		{
			id: 'open-staging',
			label: __( 'Open staging', 'helix' ),
			icon: 'layers',
			when: ( issue ) => !! issue && ( issue.category === 'staging' || issue.module === 'staging' ),
			run: ( issue, shell ) => shell.navigate( '/staging' ),
		},
	],
};
