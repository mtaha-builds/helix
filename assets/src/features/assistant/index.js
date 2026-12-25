/**
 * Assistant feature: Ask Helix panel, knowledge base / fix guides, client summary.
 * Answers come from this site's Helix data and the built-in guide; nothing leaves the site.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'assistant',
	title: __( 'Ask Helix and guides', 'helix' ),
	icon: 'help-chat',
	tier: 'core',
	routes: [
		{
			path: '/guides',
			title: __( 'Fix guides', 'helix' ),
			component: lazy( () => import( './Guides' ) ),
		},
		{
			path: '/client-summary',
			title: __( 'Client summary', 'helix' ),
			component: lazy( () => import( './ClientSummary' ) ),
		},
	],
	nav: [
		{
			path: '/guides',
			label: __( 'Fix guides', 'helix' ),
			group: 'improve',
			order: 80,
		},
		{
			path: '/client-summary',
			label: __( 'Client summary', 'helix' ),
			group: 'agency',
			order: 40,
		},
	],
	commands: [
		{
			id: 'ask',
			label: __( 'Ask Helix a question', 'helix' ),
			keywords: [ 'assistant', 'help', 'question', 'chat', 'aide', 'question' ],
			run: ( shell ) => shell.openAssistant( {} ),
		},
		{
			id: 'guides',
			label: __( 'Open fix guides', 'helix' ),
			keywords: [ 'knowledge', 'kb', 'docs', 'how to', 'guide', 'aide' ],
			path: '/guides',
		},
		{
			id: 'client-summary',
			label: __( 'Write a client summary', 'helix' ),
			keywords: [ 'report', 'client', 'summary', 'résumé', 'rapport' ],
			path: '/client-summary',
		},
	],
	issueActions: [
		{
			id: 'explain',
			label: __( 'Explain this issue', 'helix' ),
			icon: 'help-chat',
			run: ( issue, shell ) =>
				shell.openAssistant( {
					issueId: issue && issue.id,
					number: issue && issue.number,
				} ),
		},
	],
	globalPanels: [
		{
			id: 'assistant',
			component: lazy( () => import( './Panel' ) ),
		},
	],
};
