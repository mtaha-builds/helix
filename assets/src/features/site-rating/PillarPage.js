/**
 * /rating/:pillar: one pillar's grade, what costs points, metrics and the best fixes.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	GradeChip,
	ScoreRing,
	DataTable,
	StackedBar,
	EmptyState,
	ErrorState,
	RelativeTime,
	Skeleton,
	SeverityBadge,
	Link,
} from '../../components';
import { request } from '../../app';
import { useShell } from '../../app/shell';
import { useLive, PILLAR_ICONS, pts } from './shared';
import { ActionList } from './Cards';

const PILLARS = [ 'security', 'performance', 'reliability', 'seo', 'accessibility', 'content', 'maintenance' ];
const SEV_TONES = { critical: 'danger', high: 'orange', medium: 'warning', low: 'info', info: 'neutral' };

function Metrics( { items } ) {
	if ( ! items || ! items.length ) {
		return (
			<p className="hlx-muted">
				{ __( 'No feature reports metrics for this pillar yet.', 'helix' ) }
			</p>
		);
	}
	return (
		<ul className="hlx-f-site-rating__metrics">
			{ items.map( ( m, i ) => (
				<li key={ m.id || i }>
					<span className="hlx-f-site-rating__metric-label">
						{ m.route ? <Link to={ m.route }>{ m.label }</Link> : m.label }
					</span>
					<span className="hlx-num hlx-f-site-rating__metric-value">
						{ m.value === null || m.value === undefined ? '–' : String( m.value ) }
					</span>
					<span className="hlx-faint">
						{ m.detail }
						{ m.scored ? ' · ' + __( 'counts toward the grade', 'helix' ) : ' · ' + __( 'context only', 'helix' ) }
					</span>
				</li>
			) ) }
		</ul>
	);
}

export default function PillarPage( { routeParams = {} } ) {
	const shell = useShell();
	const id = PILLARS.includes( routeParams.pillar ) ? routeParams.pillar : null;
	const [ page, setPage ] = useState( 1 );
	const { data, error, loading, refetch } = useLive(
		() =>
			id
				? request( '/rating/pillars/' + id, { query: { page, per_page: 25 } } )
				: Promise.resolve( null ),
		[ id, page ]
	);
	const label =
		( id && window.helixData && window.helixData.pillars && window.helixData.pillars[ id ] ) || id || '';

	useEffect( () => {
		shell.setPageTitle( label || __( 'Pillar', 'helix' ) );
	}, [ label ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const back = { page: '/rating', label: __( 'Site rating', 'helix' ) };
	if ( ! id ) {
		return (
			<div className="hlx-f-site-rating">
				<PageHeader title={ __( 'Unknown pillar', 'helix' ) } back={ back } />
				<EmptyState
					title={ __( 'There is no pillar with this name', 'helix' ) }
					description={ __( 'Pick one of the seven pillars on the rating page.', 'helix' ) }
					action={ <Button variant="primary" to="/rating">{ __( 'Open site rating', 'helix' ) }</Button> }
				/>
			</div>
		);
	}
	const p = data && data.pillar;
	return (
		<div className="hlx-f-site-rating">
			<PageHeader
				title={ p ? p.label : label }
				description={ __( 'What costs this pillar points, the metrics behind it and the fixes that would raise it most.', 'helix' ) }
				icon={ PILLAR_ICONS[ id ] }
				back={ back }
				actions={
					<Button variant="secondary" icon="scan" to="scan">
						{ __( 'Run scan', 'helix' ) }
					</Button>
				}
			/>
			{ error ? <ErrorState error={ error } onRetry={ refetch } /> : null }
			{ loading && ! data ? (
				<Card>
					<div className="hlx-f-site-rating__hero" aria-busy="true">
						<Skeleton circle width={ 96 } height={ 96 } />
						<div className="hlx-f-site-rating__hero-text">
							<Skeleton width={ 160 } height={ 24 } />
							<Skeleton lines={ 2 } />
						</div>
					</div>
				</Card>
			) : null }
			{ data && ! p ? (
				<EmptyState
					title={ __( 'No rating yet', 'helix' ) }
					description={ __( 'Run a first scan to grade this pillar.', 'helix' ) }
					action={ <Button variant="primary" icon="scan" to="scan">{ __( 'Run scan', 'helix' ) }</Button> }
				/>
			) : null }
			{ p ? (
				<>
					<div className="hlx-f-site-rating__top">
						<Card>
							<div className="hlx-f-site-rating__hero">
								<ScoreRing
									score={ p.measured ? p.score : null }
									size={ 96 }
									stroke={ 8 }
									label={
										p.measured
											? sprintf(
													/* translators: 1: pillar, 2: score */
													__( '%1$s score %2$d of 100', 'helix' ),
													p.label,
													p.score
											  )
											: __( 'Not measured', 'helix' )
									}
								/>
								<div className="hlx-f-site-rating__hero-text">
									<div className="hlx-f-site-rating__hero-grade">
										{ p.measured ? <GradeChip grade={ p.grade } score={ p.score } size="lg" /> : null }
										<span className="hlx-f-site-rating__hero-label">
											{ p.measured ? sprintf(
												/* translators: %s: weight */
												__( 'Weight ×%s in the Helix Score', 'helix' ),
												p.weight
											) : __( 'Not measured yet: left out of the Helix Score', 'helix' ) }
										</span>
									</div>
									<dl className="hlx-f-site-rating__facts">
										<div>
											<dt>{ __( 'Points lost', 'helix' ) }</dt>
											<dd className="hlx-num">{ pts( p.penalty ) }</dd>
										</div>
										<div>
											<dt>{ __( 'Issue score', 'helix' ) }</dt>
											<dd className="hlx-num">{ p.issue_score === undefined ? '–' : p.issue_score }</dd>
										</div>
										<div>
											<dt>{ __( 'Metric score', 'helix' ) }</dt>
											<dd className="hlx-num">{ p.metric_score === null || p.metric_score === undefined ? '–' : p.metric_score }</dd>
										</div>
										<div>
											<dt>{ __( 'Checks', 'helix' ) }</dt>
											<dd className="hlx-num">{ p.checks }</dd>
										</div>
									</dl>
									{ p.open ? (
										<StackedBar
											label={ __( 'Open issues by severity', 'helix' ) }
											segments={ Object.keys( p.counts ).map( ( k ) => ( {
												key: k,
												label: k.charAt( 0 ).toUpperCase() + k.slice( 1 ),
												value: p.counts[ k ],
												tone: SEV_TONES[ k ],
											} ) ) }
										/>
									) : null }
								</div>
							</div>
						</Card>
						<Card>
							<CardHeader title={ __( 'Best fixes here', 'helix' ) } icon="trend" />
							{ data.actions && data.actions.length ? (
								<ActionList items={ data.actions } compact />
							) : (
								<p className="hlx-muted">{ __( 'Nothing in this pillar costs points right now.', 'helix' ) }</p>
							) }
						</Card>
					</div>
					<Card>
						<CardHeader
							title={ __( 'Metrics from Helix features', 'helix' ) }
							subtitle={ __( 'Only metrics that report a 0–100 score change the grade; the rest are context.', 'helix' ) }
						/>
						<Metrics items={ p.metrics } />
					</Card>
					<Card pad={ false }>
						<DataTable
							caption={ __( 'Open issues in this pillar, most points first', 'helix' ) }
							rows={ data.items || [] }
							rowKey={ ( r ) => r.id }
							rowLabel={ ( r ) => r.title }
							onRowClick={ ( r ) => shell.navigate( 'issues', { issue: r.id } ) }
							page={ page }
							perPage={ 25 }
							total={ data.total || 0 }
							onPage={ setPage }
							columns={ [
								{ key: 'number', label: __( 'ID', 'helix' ), width: 140, render: ( r ) => <code className="hlx-mono">{ r.number }</code> },
								{ key: 'title', label: __( 'Issue', 'helix' ), primary: true },
								{ key: 'severity', label: __( 'Severity', 'helix' ), render: ( r ) => <SeverityBadge severity={ r.severity } size="sm" /> },
								{ key: 'confidence', label: __( 'Confidence', 'helix' ), render: ( r ) => r.confidence.charAt( 0 ).toUpperCase() + r.confidence.slice( 1 ) },
								{ key: 'points', label: __( 'Points', 'helix' ), numeric: true, render: ( r ) => pts( r.points ) },
								{ key: 'last_detected', label: __( 'Last seen', 'helix' ), render: ( r ) => <RelativeTime date={ r.last_detected } /> },
							] }
							empty={
								<EmptyState
									compact
									title={ __( 'No open issues in this pillar', 'helix' ) }
									description={ __( 'Nothing here costs points. Run a scan after changes to keep it current.', 'helix' ) }
									action={ <Button variant="secondary" icon="scan" to="scan">{ __( 'Run scan', 'helix' ) }</Button> }
								/>
							}
						/>
					</Card>
				</>
			) : null }
		</div>
	);
}
