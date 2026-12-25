/**
 * Site rating: pillar grades, the Helix Score, history and what would raise the grade.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

const cards = () => import( './Cards' );

export default {
	id: 'site-rating',
	title: __( 'Site rating', 'helix' ),
	icon: 'target',
	tier: 'core',
	routes: [
		{
			path: '/rating',
			title: __( 'Site rating', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
		{
			path: '/rating/:pillar',
			title: __( 'Pillar rating', 'helix' ),
			component: lazy( () => import( './PillarPage' ) ),
		},
	],
	nav: [
		{
			path: '/rating',
			label: __( 'Site rating', 'helix' ),
			icon: 'target',
			group: 'overview',
			order: 5,
		},
	],
	dashboard: [
		{
			id: 'rating-score',
			order: 1,
			span: 2,
			component: lazy( () =>
				cards().then( ( m ) => ( { default: m.ScoreCard } ) )
			),
		},
		{
			id: 'rating-actions',
			order: 2,
			span: 1,
			component: lazy( () =>
				cards().then( ( m ) => ( { default: m.ActionsCard } ) )
			),
		},
		{
			id: 'rating-pillars',
			order: 3,
			span: 3,
			component: lazy( () =>
				cards().then( ( m ) => ( { default: m.PillarsCard } ) )
			),
		},
	],
	commands: [
		{
			id: 'open-rating',
			label: __( 'Open site rating', 'helix' ),
			keywords: [ 'grade', 'score', 'helix score', 'rating' ],
			path: '/rating',
		},
		{
			id: 'rating-actions',
			label: __( 'What would raise my grade?', 'helix' ),
			keywords: [ 'improve', 'grade', 'actions', 'recommendations' ],
			run: ( shell ) => shell.navigate( '/rating', { tab: 'actions' } ),
		},
		{
			id: 'rating-formula',
			label: __( 'How is the Helix Score calculated?', 'helix' ),
			keywords: [ 'formula', 'weights', 'score' ],
			run: ( shell ) => shell.navigate( '/rating', { tab: 'formula' } ),
		},
	],
};
