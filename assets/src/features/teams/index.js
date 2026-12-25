/**
 * Team roles, client billing and client portal manifest.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

const TeamPage = lazy( () => import( /* webpackChunkName: "hlx-teams-team" */ './TeamPage' ) );
const BillingPage = lazy( () => import( /* webpackChunkName: "hlx-teams-billing" */ './BillingPage' ) );
const PortalPage = lazy( () => import( /* webpackChunkName: "hlx-teams-portal" */ './PortalPage' ) );

export default {
	id: 'teams',
	title: __( 'Team, billing and client portal', 'helix' ),
	icon: 'users',
	tier: 'early-access',
	routes: [
		{ path: '/team', title: __( 'Team', 'helix' ), component: TeamPage },
		{ path: '/billing', title: __( 'Billing', 'helix' ), component: BillingPage },
		{ path: '/client-portal', title: __( 'Client portal', 'helix' ), component: PortalPage },
	],
	nav: [
		{ path: '/team', label: __( 'Team', 'helix' ), icon: 'users', group: 'agency', order: 30 },
		{ path: '/billing', label: __( 'Billing', 'helix' ), icon: 'file-text', group: 'agency', order: 31 },
		{ path: '/client-portal', label: __( 'Client portal', 'helix' ), icon: 'globe', group: 'agency', order: 32 },
	],
	dashboard: [
		{ id: 'teams-billing', order: 90, span: 1, component: lazy( () => import( /* webpackChunkName: "hlx-teams-card" */ './Card' ) ) },
	],
	commands: [
		{ id: 'team', label: __( 'Open team and permissions', 'helix' ), keywords: [ 'roles', 'users', 'access' ], icon: 'users', path: '/team' },
		{ id: 'billing', label: __( 'Open billing', 'helix' ), keywords: [ 'invoice', 'client', 'payment' ], icon: 'file-text', path: '/billing' },
		{
			id: 'new-invoice',
			label: __( 'Create an invoice', 'helix' ),
			keywords: [ 'invoice', 'bill' ],
			icon: 'plus',
			run: ( shell ) => shell.navigate( '/billing', { new: 'invoice' } ),
		},
		{
			id: 'overdue',
			label: __( 'Show overdue invoices', 'helix' ),
			keywords: [ 'late', 'unpaid' ],
			icon: 'alert-triangle',
			run: ( shell ) => shell.navigate( '/billing', { status: 'overdue' } ),
		},
		{ id: 'portal', label: __( 'Open client portal links', 'helix' ), keywords: [ 'share', 'client' ], icon: 'globe', path: '/client-portal' },
	],
	settings: {
		component: lazy( () => import( /* webpackChunkName: "hlx-teams-settings" */ './Settings' ) ),
		order: 80,
		title: __( 'Billing and portal', 'helix' ),
	},
};
