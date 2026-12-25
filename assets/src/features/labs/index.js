/**
 * Speed tests (Google PageSpeed Insights) and visual check manifest.
 *
 * Also installs window.helixVisualCheck, a lazy API for other features (Safe Updates):
 *   await window.helixVisualCheck.captureBaseline( { ref: runId, onProgress } );
 *   const r = await window.helixVisualCheck.compareAfter( { ref: runId, onProgress } );
 *   // r = { capture, baseline, diffs, errors, maxPercent, changed }
 * The capture code (and html2canvas) loads only when one of these is called.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.scss';

const load = () => import( './visualApi' );

if ( typeof window !== 'undefined' && ! window.helixVisualCheck ) {
	window.helixVisualCheck = {
		version: 1,
		captureBaseline: ( o ) => load().then( ( m ) => m.captureBaseline( o ) ),
		compareAfter: ( o ) => load().then( ( m ) => m.compareAfter( o ) ),
		link: ( captureId ) => 'admin.php?page=helix&p=/visual-check&capture=' + parseInt( captureId, 10 ),
	};
}

export default {
	id: 'labs',
	title: __( 'Speed tests and visual check', 'helix' ),
	icon: 'gauge',
	tier: 'early-access',
	routes: [
		{
			path: '/speed-tests',
			title: __( 'Speed tests', 'helix' ),
			component: lazy( () => import( './SpeedTests' ) ),
		},
		{
			path: '/visual-check',
			title: __( 'Visual check', 'helix' ),
			component: lazy( () => import( './VisualCheck' ) ),
		},
	],
	nav: [
		{ path: '/speed-tests', label: __( 'Speed tests', 'helix' ), icon: 'gauge', group: 'improve', order: 32 },
		{ path: '/visual-check', label: __( 'Visual check', 'helix' ), icon: 'eye', group: 'protect', order: 36 },
	],
	dashboard: [ { id: 'labs', order: 70, span: 1, component: lazy( () => import( './Card' ) ) } ],
	commands: [
		{
			id: 'speed',
			label: __( 'Open speed tests', 'helix' ),
			keywords: [ 'pagespeed', 'lighthouse', 'core web vitals', 'lcp', 'cls' ],
			icon: 'gauge',
			path: '/speed-tests',
		},
		{
			id: 'visual',
			label: __( 'Open visual check', 'helix' ),
			keywords: [ 'screenshot', 'before after', 'compare', 'visual regression' ],
			icon: 'eye',
			path: '/visual-check',
		},
	],
	issueActions: [
		{
			id: 'open-labs',
			label: __( 'Open in Speed tests', 'helix' ),
			icon: 'gauge',
			when: ( issue ) => !! issue && issue.category === 'labs' && issue.check === 'psi_mobile',
			run: ( issue, shell ) => {
				const ev = issue.evidence && typeof issue.evidence === 'object' ? issue.evidence : {};
				shell.navigate( '/speed-tests', { url: ev.url ? String( ev.url ) : undefined } );
			},
		},
		{
			id: 'open-visual',
			label: __( 'Open in Visual check', 'helix' ),
			icon: 'eye',
			when: ( issue ) => !! issue && issue.category === 'labs' && issue.check === 'visual_changed',
			run: ( issue, shell ) => shell.navigate( '/visual-check' ),
		},
	],
};
