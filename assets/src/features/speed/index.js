/**
 * Speed toolkit manifest: page cache, CSS/JS, images, CDN, resource hints and
 * before/after measurements. Everything is off until the owner switches it on.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { request, errorMessage } from '../../app';
import './style.scss';

export default {
	id: 'speed',
	title: __( 'Speed toolkit', 'helix' ),
	icon: 'zap',
	tier: 'early-access',
	routes: [
		{
			path: '/speed',
			title: __( 'Speed toolkit', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/speed',
			label: __( 'Speed toolkit', 'helix' ),
			icon: 'zap',
			group: 'improve',
			order: 35,
		},
	],
	dashboard: [
		{
			id: 'speed',
			order: 55,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Open speed toolkit', 'helix' ),
			keywords: [ 'cache', 'minify', 'defer', 'lazy', 'webp', 'cdn', 'performance' ],
			icon: 'zap',
			path: '/speed',
		},
		{
			id: 'purge',
			label: __( 'Purge page cache', 'helix' ),
			keywords: [ 'clear cache', 'flush', 'speed' ],
			icon: 'trash',
			run: ( shell ) =>
				request( '/speed/cache/purge', { method: 'POST' } )
					.then( ( res ) =>
						shell.toast.success(
							res && res.removed
								? __( 'Page cache purged.', 'helix' )
								: __( 'The page cache was already empty.', 'helix' )
						)
					)
					.catch( ( e ) => shell.toast.error( errorMessage( e ) ) ),
		},
		{
			id: 'measure',
			label: __( 'Measure page weight', 'helix' ),
			keywords: [ 'speed test', 'before after', 'weight' ],
			icon: 'gauge',
			run: ( shell ) => shell.navigate( '/speed', { tab: 'results' } ),
		},
	],
	issueActions: [
		{
			id: 'open-in-speed',
			label: __( 'Open in Speed toolkit', 'helix' ),
			icon: 'zap',
			when: ( issue ) => !! issue && ( issue.category === 'speed' || issue.module === 'speed' ),
			run: ( issue, shell ) => {
				const map = {
					no_page_cache: 'cache',
					images_uncompressed: 'images',
					render_blocking: 'files',
				};
				shell.navigate( '/speed', { tab: map[ issue.check ] || 'overview' } );
			},
		},
	],
};
