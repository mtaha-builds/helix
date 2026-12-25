/**
 * Accessibility fixes + built-in writing helper (manifest).
 * Fixes are off by default; nothing here runs on public pages.
 */
import { lazy, Suspense } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Skeleton } from '../../components';
import './style.scss';

const HowToDrawer = lazy( () => import( './HowTo' ) );

const isA11yIssue = ( issue ) =>
	!! issue && ( issue.pillar === 'accessibility' || issue.category === 'a11y-fix' || issue.module === 'a11y-fix' );

export default {
	id: 'a11y-fix',
	title: __( 'Accessibility fixes', 'helix' ),
	icon: 'accessibility',
	tier: 'early-access',
	routes: [
		{
			path: '/a11y-fix',
			title: __( 'Accessibility fixes', 'helix' ),
			component: lazy( () => import( './Page' ) ),
		},
	],
	nav: [
		{
			path: '/a11y-fix',
			label: __( 'Accessibility fixes', 'helix' ),
			icon: 'accessibility',
			group: 'improve',
			order: 47,
		},
	],
	dashboard: [
		{
			id: 'a11y-fix',
			order: 68,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'open',
			label: __( 'Open accessibility fixes', 'helix' ),
			keywords: [ 'a11y', 'skip link', 'focus', 'wcag', 'screen reader' ],
			icon: 'accessibility',
			path: '/a11y-fix',
		},
		{
			id: 'alt',
			label: __( 'Review images missing alt text', 'helix' ),
			keywords: [ 'alt', 'image', 'alternative text' ],
			icon: 'image',
			run: ( shell ) => shell.navigate( '/a11y-fix', { tab: 'alt' } ),
		},
		{
			id: 'writer',
			label: __( 'Writing helper: meta description and readability', 'helix' ),
			keywords: [ 'meta description', 'title', 'readability', 'passive', 'seo' ],
			icon: 'pencil',
			run: ( shell ) => shell.navigate( '/a11y-fix', { tab: 'writer' } ),
		},
	],
	issueActions: [
		{
			id: 'howto',
			label: __( 'Step-by-step fix', 'helix' ),
			icon: 'list',
			when: ( issue ) => !! issue && !! issue.id,
			run: ( issue, shell ) =>
				shell.openDrawer( {
					title: __( 'How to fix', 'helix' ),
					subtitle: issue.title,
					width: 560,
					content: (
						<Suspense fallback={ <Skeleton lines={ 6 } /> }>
							<HowToDrawer issueId={ issue.id } />
						</Suspense>
					),
				} ),
		},
		{
			id: 'open-fixes',
			label: __( 'Open accessibility fixes', 'helix' ),
			icon: 'accessibility',
			when: isA11yIssue,
			run: ( issue, shell ) => {
				const tabs = { images_missing_alt: 'alt', duplicate_ids: 'markup', empty_headings: 'markup' };
				shell.navigate( '/a11y-fix', { tab: tabs[ issue.check ] || 'fixes' } );
			},
		},
	],
};
