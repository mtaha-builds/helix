/**
 * Performance lab manifest: plugin cost profiler, lab test and real-user Web Vitals.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

export default {
	id: 'performance-lab',
	title: __( 'Performance lab', 'helix' ),
	icon: 'gauge',
	tier: 'early-access',
	routes: [
		{
			path: '/profiler',
			title: __( 'Profiler', 'helix' ),
			component: lazy( () => import( './ProfilerPage' ) ),
		},
		{
			path: '/vitals',
			title: __( 'Web Vitals', 'helix' ),
			component: lazy( () => import( './VitalsPage' ) ),
		},
	],
	nav: [
		{
			path: '/profiler',
			label: __( 'Profiler', 'helix' ),
			icon: 'timer',
			group: 'improve',
			order: 30,
		},
		{
			path: '/vitals',
			label: __( 'Web Vitals', 'helix' ),
			icon: 'activity',
			group: 'monitor',
			order: 40,
		},
	],
	dashboard: [
		{
			id: 'speed',
			order: 40,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'open-profiler',
			label: __( 'Open the plugin cost profiler', 'helix' ),
			keywords: [ 'speed', 'slow', 'plugin', 'profile', 'performance', 'cost' ],
			icon: 'timer',
			path: '/profiler',
		},
		{
			id: 'lab-test',
			label: __( 'Run a lab test on a page', 'helix' ),
			keywords: [ 'ttfb', 'render blocking', 'speed test', 'page weight' ],
			icon: 'gauge',
			run: ( shell ) => shell.navigate( '/profiler', { tab: 'lab' } ),
		},
		{
			id: 'open-vitals',
			label: __( 'Open real-user Web Vitals', 'helix' ),
			keywords: [ 'lcp', 'inp', 'cls', 'core web vitals', 'rum', 'field data' ],
			icon: 'activity',
			path: '/vitals',
		},
	],
	settings: {
		component: lazy( () => import( './Settings' ) ),
		order: 50,
	},
};
