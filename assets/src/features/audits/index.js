/**
 * Audits feature: Accessibility (axe-core) and SEO (loopback crawl).
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'audits',
	title: __( 'Accessibility & SEO audits', 'helix' ),
	icon: 'accessibility',
	tier: 'core',
	routes: [
		{
			path: '/accessibility',
			title: __( 'Accessibility', 'helix' ),
			component: lazy( () => import( './AccessibilityPage' ) ),
		},
		{
			path: '/seo',
			title: __( 'SEO', 'helix' ),
			component: lazy( () => import( './SeoPage' ) ),
		},
	],
	nav: [
		{
			path: '/accessibility',
			label: __( 'Accessibility', 'helix' ),
			icon: 'accessibility',
			group: 'improve',
			order: 30,
		},
		{
			path: '/seo',
			label: __( 'SEO', 'helix' ),
			icon: 'search',
			group: 'improve',
			order: 31,
		},
	],
	dashboard: [
		{
			id: 'audits-a11y',
			order: 60,
			span: 1,
			component: lazy( () =>
				import( './Cards' ).then( ( m ) => ( { default: m.A11yCard } ) )
			),
		},
		{
			id: 'audits-seo',
			order: 61,
			span: 1,
			component: lazy( () =>
				import( './Cards' ).then( ( m ) => ( { default: m.SeoCard } ) )
			),
		},
	],
	commands: [
		{
			id: 'a11y-audit',
			label: __( 'Run an accessibility audit', 'helix' ),
			keywords: [ 'a11y', 'wcag', 'axe', 'contrast' ],
			path: '/accessibility',
		},
		{
			id: 'seo-crawl',
			label: __( 'Crawl the site for SEO issues', 'helix' ),
			keywords: [ 'seo', 'sitemap', 'robots', 'meta', 'title' ],
			path: '/seo',
		},
	],
};
