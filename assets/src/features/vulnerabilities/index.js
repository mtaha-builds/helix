/**
 * Vulnerabilities feature manifest: vulnerability intelligence and file integrity.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { request } from '../../app';
import './style.scss';

const VulnsPage = lazy( () => import( './VulnsPage' ) );
const IntegrityPage = lazy( () => import( './IntegrityPage' ) );

export default {
	id: 'vulnerabilities',
	title: __( 'Vulnerabilities', 'helix' ),
	icon: 'shield',
	tier: 'core',
	routes: [
		{ path: '/vulnerabilities', title: __( 'Vulnerabilities', 'helix' ), component: VulnsPage },
		{ path: '/integrity', title: __( 'File integrity', 'helix' ), component: IntegrityPage },
	],
	nav: [
		{ path: '/vulnerabilities', label: __( 'Vulnerabilities', 'helix' ), group: 'protect', order: 10 },
		{ path: '/integrity', label: __( 'File integrity', 'helix' ), group: 'protect', order: 12 },
	],
	dashboard: [
		{
			id: 'security-exposure',
			order: 25,
			span: 1,
			component: lazy( () => import( './Card' ) ),
		},
	],
	commands: [
		{
			id: 'open-vulnerabilities',
			label: __( 'Open vulnerabilities', 'helix' ),
			keywords: [ 'cve', 'security', 'cvss', 'wpvulnerability' ],
			path: '/vulnerabilities',
		},
		{
			id: 'check-vulnerabilities',
			label: __( 'Check for vulnerabilities now', 'helix' ),
			keywords: [ 'cve', 'scan', 'refresh' ],
			run: ( shell ) =>
				request( '/vulnerabilities/refresh', { method: 'POST', data: {} } ).then(
					() => {
						shell.toast.info( __( 'Vulnerability check started.', 'helix' ) );
						shell.navigate( '/vulnerabilities' );
					},
					( e ) => shell.toast.error( ( e && e.message ) || __( 'Could not start the check.', 'helix' ) )
				),
		},
		{
			id: 'open-integrity',
			label: __( 'Open file integrity', 'helix' ),
			keywords: [ 'checksum', 'malware', 'files', 'baseline', 'hash' ],
			path: '/integrity',
		},
	],
};
