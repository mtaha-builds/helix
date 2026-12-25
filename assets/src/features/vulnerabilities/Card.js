/**
 * Dashboard card "Security exposure" (span 1): open vulnerabilities by severity plus files that
 * need review. Reads the stored summaries only (no external request).
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	StackedBar,
	RelativeTime,
	Skeleton,
	ErrorState,
} from '../../components';
import { useApi } from '../../app';
import { vulnApi } from './api';

export default function SecurityExposureCard() {
	const vulns = useApi( () => vulnApi.summary(), [] );
	const files = useApi( () => vulnApi.integrity().catch( () => null ), [] );
	const s = vulns.data;
	const f = files.data;
	const c = ( s && s.counts ) || {};
	const fc = ( f && f.counts ) || {};
	const review = ( fc.added || 0 ) + ( fc.modified || 0 ) + ( fc.removed || 0 ) + ( fc.suspicious || 0 ) + ( fc.official_mismatch || 0 );

	let body;
	if ( vulns.error && ! s ) {
		body = <ErrorState error={ vulns.error } onRetry={ vulns.refetch } />;
	} else if ( ! s ) {
		body = <Skeleton lines={ 4 } />;
	} else if ( ! s.last_checked ) {
		body = (
			<div className="hlx-f-vulnerabilities__card-empty">
				<p>
					{ s.external
						? __( 'Components have not been compared with the vulnerability database yet.', 'helix' )
						: __( 'External checks are off, so components are not compared with the vulnerability database.', 'helix' ) }
				</p>
				<Button variant="secondary" size="sm" to={ s.external ? '/vulnerabilities' : 'settings' }>
					{ s.external ? __( 'Run the first check', 'helix' ) : __( 'Open settings', 'helix' ) }
				</Button>
			</div>
		);
	} else {
		body = (
			<>
				<div className="hlx-f-vulnerabilities__card-figure">
					<span className="hlx-f-vulnerabilities__card-number hlx-num">{ c.open || 0 }</span>
					<span className="hlx-f-vulnerabilities__card-label">
						{ c.open ? __( 'open vulnerabilities', 'helix' ) : __( 'known vulnerabilities', 'helix' ) }
					</span>
				</div>
				{ c.open ? (
					<StackedBar
						label={ __( 'Open vulnerabilities by severity', 'helix' ) }
						segments={ [
							{ key: 'critical', label: __( 'Critical', 'helix' ), value: c.critical || 0, tone: 'critical' },
							{ key: 'high', label: __( 'High', 'helix' ), value: c.high || 0, tone: 'high' },
							{ key: 'medium', label: __( 'Medium', 'helix' ), value: c.medium || 0, tone: 'medium' },
							{ key: 'low', label: __( 'Low', 'helix' ), value: c.low || 0, tone: 'low' },
						] }
					/>
				) : (
					<p className="hlx-muted">
						{ /* translators: %d: components */ sprintf( __( 'None of %d checked components has a known vulnerability.', 'helix' ), s.checked ) }
					</p>
				) }
				<ul className="hlx-f-vulnerabilities__card-list">
					<li>
						<span>{ __( 'Fix available by updating', 'helix' ) }</span>
						<span className="hlx-num">{ c.fixable || 0 }</span>
					</li>
					<li>
						<span>{ __( 'Closed or abandoned plugins', 'helix' ) }</span>
						<span className="hlx-num">{ ( s.closed || [] ).length + ( s.abandoned || [] ).length }</span>
					</li>
					<li>
						<span>{ __( 'Files needing review', 'helix' ) }</span>
						<span className="hlx-num">{ f && f.baseline_at ? review : '—' }</span>
					</li>
				</ul>
				<p className="hlx-muted hlx-f-vulnerabilities__small">
					{ __( 'Checked', 'helix' ) } <RelativeTime date={ s.last_checked } />
				</p>
			</>
		);
	}

	return (
		<Card className="hlx-f-vulnerabilities hlx-f-vulnerabilities__card">
			<CardHeader
				title={ __( 'Security exposure', 'helix' ) }
				icon="shield"
				actions={
					<Button variant="ghost" size="sm" to="/vulnerabilities" iconRight="arrow-right">
						{ __( 'Details', 'helix' ) }
					</Button>
				}
			/>
			{ body }
		</Card>
	);
}
