/**
 * Example feature manifest. Folders starting with "_" are NOT loaded by the
 * registry; copy this folder to features/<your-id>/ to start a feature.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default {
	id: 'example',
	title: __( 'Example', 'helix' ),
	icon: 'puzzle',
	tier: 'early-access',
	routes: [
		{
			path: '/example',
			title: __( 'Example', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
		{
			path: '/example/:id',
			title: __( 'Example item', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/example',
			label: __( 'Example', 'helix' ),
			group: 'improve',
			order: 90,
		},
	],
	dashboard: [
		{
			id: 'example-card',
			order: 90,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Open the example page', 'helix' ),
			keywords: [ 'demo', 'sample' ],
			path: '/example',
		},
		{
			id: 'toast',
			label: __( 'Show an example toast', 'helix' ),
			run: ( shell ) => shell.toast.info( __( 'Hello from the example feature.', 'helix' ) ),
		},
	],
};
