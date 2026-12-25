/**
 * Agency kit: white-label, client reports, channels, schedules.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

const AgencyPage = lazy( () =>
	import( /* webpackChunkName: "hlx-agency" */ './AgencyPage' )
);
const ReportsBuilder = lazy( () =>
	import( /* webpackChunkName: "hlx-agency-reports" */ './ReportsBuilder' )
);
const Integrations = lazy( () =>
	import( /* webpackChunkName: "hlx-agency-integrations" */ './Integrations' )
);
const Schedules = lazy( () =>
	import( /* webpackChunkName: "hlx-agency-schedules" */ './Schedules' )
);

export default {
	id: 'agency',
	title: __( 'Agency kit', 'helix' ),
	icon: 'briefcase',
	tier: 'early-access',
	routes: [
		{ path: '/agency', title: __( 'White-label', 'helix' ), component: AgencyPage },
		{
			path: '/reports-builder',
			title: __( 'Client reports', 'helix' ),
			component: ReportsBuilder,
		},
		{
			path: '/integrations',
			title: __( 'Integrations', 'helix' ),
			component: Integrations,
		},
		{
			path: '/schedules',
			title: __( 'Schedules', 'helix' ),
			component: Schedules,
		},
	],
	nav: [
		{
			path: '/agency',
			label: __( 'White-label', 'helix' ),
			icon: 'briefcase',
			group: 'agency',
			order: 20,
		},
		{
			path: '/reports-builder',
			label: __( 'Client reports', 'helix' ),
			icon: 'file-text',
			group: 'agency',
			order: 21,
		},
		{
			path: '/integrations',
			label: __( 'Integrations', 'helix' ),
			icon: 'webhook',
			group: 'agency',
			order: 22,
		},
		{
			path: '/schedules',
			label: __( 'Schedules', 'helix' ),
			icon: 'calendar',
			group: 'agency',
			order: 23,
		},
	],
	dashboard: [
		{
			id: 'agency-care',
			order: 85,
			span: 1,
			component: lazy( () =>
				import( /* webpackChunkName: "hlx-agency-card" */ './Card' )
			),
		},
	],
	commands: [
		{
			id: 'report',
			label: __( 'Build a client report', 'helix' ),
			keywords: [ 'pdf', 'export', 'client', 'report', 'markdown' ],
			icon: 'file-text',
			path: '/reports-builder',
		},
		{
			id: 'white-label',
			label: __( 'White-label settings', 'helix' ),
			keywords: [ 'brand', 'logo', 'colour', 'color', 'client mode' ],
			icon: 'palette',
			path: '/agency',
		},
		{
			id: 'channels',
			label: __( 'Connect Slack, Teams, Discord or a webhook', 'helix' ),
			keywords: [ 'slack', 'teams', 'discord', 'webhook', 'notifications' ],
			icon: 'webhook',
			path: '/integrations',
		},
		{
			id: 'schedules',
			label: __( 'Schedule a weekly or monthly report', 'helix' ),
			keywords: [ 'digest', 'email', 'weekly', 'monthly' ],
			icon: 'calendar',
			path: '/schedules',
		},
	],
};
