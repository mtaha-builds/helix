/**
 * Content intelligence manifest.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { request } from '../../app';
import './style.scss';

export default {
	id: 'content-intel',
	title: __( 'Content', 'helix' ),
	icon: 'file-text',
	tier: 'core',
	routes: [
		{
			path: '/content',
			title: __( 'Content', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
		{
			path: '/content/:id',
			title: __( 'Content detail', 'helix' ),
			component: lazy( () => import( './Detail' ) ),
		},
	],
	nav: [
		{
			path: '/content',
			label: __( 'Content', 'helix' ),
			icon: 'file-text',
			group: 'improve',
			order: 40,
		},
	],
	dashboard: [
		{
			id: 'content-intel',
			order: 60,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	settings: {
		component: lazy( () => import( './Settings' ) ),
		order: 50,
		title: __( 'Content', 'helix' ),
	},
	commands: [
		{
			id: 'open-content',
			label: __( 'Open content intelligence', 'helix' ),
			keywords: [
				'content',
				'placeholder',
				'duplicate',
				'readability',
				'alt',
				'lorem',
				'thin',
			],
			icon: 'file-text',
			path: '/content',
		},
		{
			id: 'scan-content',
			label: __( 'Scan content', 'helix' ),
			keywords: [ 'content', 'rescan', 'analyse' ],
			icon: 'scan',
			run: ( shell ) =>
				request( '/content/scan', { method: 'POST' } )
					.then( () => {
						shell.toast.info(
							__( 'Content scan started.', 'helix' )
						);
						shell.navigate( '/content' );
					} )
					.catch( () =>
						shell.toast.error(
							__( 'Could not start the content scan.', 'helix' )
						)
					),
		},
	],
};
