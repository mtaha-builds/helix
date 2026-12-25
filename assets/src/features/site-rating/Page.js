/**
 * /rating: Helix Score, pillars, ranked actions, history and the full formula.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	GradeChip,
	ScoreRing,
	Tabs,
	DataTable,
	SegmentedControl,
	TrendChart,
	StatCard,
	EmptyState,
	ErrorState,
	RelativeTime,
	Skeleton,
	Callout,
	Icon,
	SeverityBadge,
} from '../../components';
import { request, setParams, formatDate } from '../../app';
import { useShell } from '../../app/shell';
import { bus } from '../../app/bus';
import {
	fetchRating,
	useLive,
	Delta,
	PILLAR_ICONS,
	EFFORT_LABELS,
	pts,
	signed,
} from './shared';
import { ActionList } from './Cards';
import BadgePanel from './BadgePanel';

const TABS = [ 'pillars', 'actions', 'history', 'formula' ];

const SOURCE_LABELS = {
	scan: __( 'Scan', 'helix' ),
	change: __( 'Issue change', 'helix' ),
	daily: __( 'Daily', 'helix' ),
	manual: __( 'Recalculated', 'helix' ),
	backfill: __( 'Earlier scan', 'helix' ),
};

function Hero( { data } ) {
	const next = data.next_grade;
	return (
		<Card className="hlx-f-site-rating__summary">
			<div className="hlx-f-site-rating__hero is-page">
				<ScoreRing
					score={ data.score }
					size={ 136 }
					stroke={ 10 }
					sublabel={ __( 'of 100', 'helix' ) }
					label={ sprintf(
						/* translators: 1: score, 2: grade */
						__( 'Helix Score %1$d of 100, grade %2$s', 'helix' ),
						data.score,
						data.grade
					) }
				/>
				<div className="hlx-f-site-rating__hero-text">
					<div className="hlx-f-site-rating__hero-grade">
						<GradeChip grade={ data.grade } score={ data.score } size="lg" />
						<span className="hlx-f-site-rating__hero-label">{ data.label }</span>
						<Delta value={ data.delta } label={ __( 'since the previous scan', 'helix' ) } />
					</div>
					<p className="hlx-muted hlx-f-site-rating__hero-note">
						{ next
							? sprintf(
									/* translators: 1: points, 2: grade */
									_n(
										'%1$d more point reaches %2$s. The actions tab shows the fixes that get you there fastest.',
										'%1$d more points reach %2$s. The actions tab shows the fixes that get you there fastest.',
										next.needed,
										'helix'
									),
									next.needed,
									next.grade
							  )
							: __( 'This is the top grade. Keep scanning regularly so it stays accurate.', 'helix' ) }
					</p>
					<dl className="hlx-f-site-rating__facts">
						<div>
							<dt>{ __( 'Last scan', 'helix' ) }</dt>
							<dd>
								<RelativeTime date={ data.last_scan && data.last_scan.completed_at } />
							</dd>
						</div>
						<div>
							<dt>{ __( 'Previous scan', 'helix' ) }</dt>
							<dd>
								{ data.previous_scan ? (
									<>
										<span className="hlx-num">{ data.previous_scan.score }</span>{ ' ' }
										<span className="hlx-muted">
											<RelativeTime date={ data.previous_scan.completed_at } />
										</span>
									</>
								) : (
									__( 'None yet', 'helix' )
								) }
							</dd>
						</div>
						<div>
							<dt>{ __( 'Open issues', 'helix' ) }</dt>
							<dd className="hlx-num">{ data.open }</dd>
						</div>
						<div>
							<dt>{ __( 'Calculated', 'helix' ) }</dt>
							<dd>
								<RelativeTime date={ data.computed_at } />
							</dd>
						</div>
					</dl>
				</div>
			</div>
		</Card>
	);
}

function PillarsTab( { data } ) {
	const shell = useShell();
	const unmeasured = data.pillars.filter( ( p ) => ! p.measured );
	return (
		<>
			{ unmeasured.length ? (
				<Callout tone="neutral" title={ __( 'Some pillars are not measured yet', 'helix' ) }>
					{ sprintf(
						/* translators: %s: list of pillars */
						__( '%s: no scan check or feature metric covers them yet, so they are left out of the Helix Score instead of counting as perfect.', 'helix' ),
						unmeasured.map( ( p ) => p.label ).join( ', ' )
					) }
				</Callout>
			) : null }
			<Card pad={ false }>
				<DataTable
					caption={ __( 'Grade per pillar', 'helix' ) }
					rows={ data.pillars }
					rowKey={ ( r ) => r.id }
					rowLabel={ ( r ) => r.label }
					onRowClick={ ( r ) => shell.navigate( '/rating/' + r.id ) }
					defaultSort={ { key: 'weight', order: 'desc' } }
					columns={ [
						{
							key: 'label',
							label: __( 'Pillar', 'helix' ),
							primary: true,
							sortable: true,
							render: ( r ) => (
								<span className="hlx-f-site-rating__pillar-name">
									<Icon name={ PILLAR_ICONS[ r.id ] || 'circle-dot' } size={ 16 } />
									{ r.label }
								</span>
							),
						},
						{
							key: 'grade',
							label: __( 'Grade', 'helix' ),
							sortable: true,
							sortValue: ( r ) => ( r.measured ? r.score : -1 ),
							render: ( r ) =>
								r.measured ? (
									<GradeChip grade={ r.grade } score={ r.score } size="sm" />
								) : (
									<span className="hlx-muted">{ __( 'Not measured', 'helix' ) }</span>
								),
						},
						{
							key: 'score',
							label: __( 'Score', 'helix' ),
							numeric: true,
							sortable: true,
							sortValue: ( r ) => ( r.measured ? r.score : -1 ),
							render: ( r ) => ( r.measured ? r.score : '–' ),
						},
						{
							key: 'open',
							label: __( 'Open issues', 'helix' ),
							numeric: true,
							sortable: true,
						},
						{
							key: 'penalty',
							label: __( 'Points lost', 'helix' ),
							numeric: true,
							sortable: true,
							render: ( r ) => pts( r.penalty ),
						},
						{
							key: 'weight',
							label: __( 'Weight', 'helix' ),
							numeric: true,
							sortable: true,
							render: ( r ) => '×' + r.weight,
						},
						{
							key: 'checks',
							label: __( 'Checks', 'helix' ),
							numeric: true,
							sortable: true,
						},
						{
							key: 'metrics',
							label: __( 'Metrics', 'helix' ),
							numeric: true,
							sortValue: ( r ) => ( r.metrics || [] ).length,
							render: ( r ) => ( r.metrics || [] ).length,
						},
					] }
				/>
			</Card>
		</>
	);
}

function ActionsTab() {
	const [ page, setPage ] = useState( 1 );
	const { data, error, loading, refetch } = useLive(
		() => request( '/rating/actions', { query: { page, per_page: 25 } } ),
		[ page ]
	);
	const shell = useShell();
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	const rows = ( data && data.items ) || [];
	return (
		<Card pad={ false }>
			<CardHeader
				title={ __( 'What would raise your grade', 'helix' ) }
				subtitle={ __(
					'Open issues grouped by check, ranked by projected gain per effort. "If done in order" adds up every fix above it. Effort comes from the fix guide when there is one; otherwise it is estimated.',
					'helix'
				) }
			/>
			<DataTable
				caption={ __( 'Ranked actions', 'helix' ) }
				loading={ loading && ! data }
				rows={ rows }
				rowKey={ ( r ) => r.id }
				rowLabel={ ( r ) => r.title }
				onRowClick={ ( r ) =>
					r.issues && r.issues[ 0 ]
						? shell.navigate( 'issues', { issue: r.issues[ 0 ].id } )
						: shell.navigate( '/rating/' + r.pillar )
				}
				page={ page }
				perPage={ 25 }
				total={ ( data && data.total ) || 0 }
				onPage={ setPage }
				columns={ [
					{ key: 'position', label: '#', numeric: true, width: 48 },
					{
						key: 'title',
						label: __( 'Fix', 'helix' ),
						primary: true,
						render: ( r ) => (
							<span className="hlx-f-site-rating__action-title">
								{ r.title }
								{ r.count > 1 ? (
									<span className="hlx-muted">
										{ ' ' +
											sprintf(
												/* translators: %d: count */
												_n( '(%d issue)', '(%d issues)', r.count, 'helix' ),
												r.count
											) }
									</span>
								) : null }
							</span>
						),
					},
					{
						key: 'severity',
						label: __( 'Severity', 'helix' ),
						render: ( r ) => <SeverityBadge severity={ r.severity } size="sm" />,
					},
					{ key: 'pillar_label', label: __( 'Pillar', 'helix' ) },
					{
						key: 'effort',
						label: __( 'Effort', 'helix' ),
						render: ( r ) => (
							<span title={ r.effort_source === 'estimated' ? __( 'Estimated', 'helix' ) : __( 'From the fix guide', 'helix' ) }>
								{ EFFORT_LABELS[ r.effort ] || r.effort }
								{ r.effort_source === 'estimated' ? <span className="hlx-faint"> { __( '(est.)', 'helix' ) }</span> : null }
							</span>
						),
					},
					{
						key: 'gain',
						label: __( 'Gain', 'helix' ),
						numeric: true,
						render: ( r ) => '+' + pts( r.gain ),
					},
					{
						key: 'projected_grade',
						label: __( 'Grade if fixed', 'helix' ),
						render: ( r ) => <GradeChip grade={ r.projected_grade } score={ r.projected_score } size="sm" />,
					},
					{
						key: 'cumulative_score',
						label: __( 'If done in order', 'helix' ),
						numeric: true,
						render: ( r ) =>
							r.cumulative_score === null || r.cumulative_score === undefined ? (
								'–'
							) : (
								<span className="hlx-f-site-rating__cum">
									<span className="hlx-num">{ r.cumulative_score }</span>
									<GradeChip grade={ r.cumulative_grade } size="sm" />
								</span>
							),
					},
				] }
				empty={
					<EmptyState
						compact
						title={ __( 'Nothing costs points right now', 'helix' ) }
						description={ __( 'Every open issue is informational or already resolved. Run a scan after changes to keep this list current.', 'helix' ) }
						action={
							<Button variant="primary" icon="scan" to="scan">
								{ __( 'Run scan', 'helix' ) }
							</Button>
						}
					/>
				}
			/>
		</Card>
	);
}

const RANGES = [
	{ value: '7', label: __( '7 days', 'helix' ) },
	{ value: '30', label: __( '30 days', 'helix' ) },
	{ value: '90', label: __( '90 days', 'helix' ) },
	{ value: '365', label: __( '1 year', 'helix' ) },
];

function TrendStat( { trend, label, loading } ) {
	if ( ! trend ) {
		return <StatCard label={ label } value="–" loading={ loading } hint={ loading ? undefined : __( 'No data yet', 'helix' ) } />;
	}
	return (
		<StatCard
			label={ label }
			value={ trend.change === null ? '–' : signed( trend.change ) }
			tone={ trend.change > 0 ? 'success' : trend.change < 0 ? 'danger' : undefined }
			hint={
				trend.from === null
					? __( 'No data in this period yet', 'helix' )
					: sprintf(
							/* translators: 1: score, 2: date */
							__( 'From %1$d on %2$s', 'helix' ),
							trend.from,
							formatDate( trend.from_day + 'T12:00:00Z' )
					  )
			}
		/>
	);
}

function HistoryTab( { params } ) {
	const days = RANGES.some( ( r ) => r.value === params.days ) ? params.days : '30';
	const [ page, setPage ] = useState( 1 );
	useEffect( () => setPage( 1 ), [ days ] );
	const { data, error, loading, refetch } = useLive(
		() => request( '/rating/history', { query: { days, page, per_page: 30 } } ),
		[ days, page ]
	);
	const series = ( data && data.series ) || [];
	const chart = useMemo(
		() =>
			series.map( ( r ) => ( {
				label: formatDate( r.day + 'T12:00:00Z', { dateStyle: 'medium' } ),
				value: r.score,
				date: r.day,
			} ) ),
		[ series ]
	);
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	const items = ( data && data.items ) || [];
	const trends = ( data && data.trends ) || {};
	return (
		<>
			<div className="hlx-f-site-rating__trends">
				<TrendStat trend={ trends[ '7' ] } loading={ loading && ! data } label={ __( 'Change, 7 days', 'helix' ) } />
				<TrendStat trend={ trends[ '30' ] } loading={ loading && ! data } label={ __( 'Change, 30 days', 'helix' ) } />
				<TrendStat trend={ trends[ '90' ] } loading={ loading && ! data } label={ __( 'Change, 90 days', 'helix' ) } />
			</div>
			<Card>
				<CardHeader
					title={ __( 'Helix Score over time', 'helix' ) }
					subtitle={ __( 'Latest score of each day (UTC). Days without a scan or change have no point.', 'helix' ) }
					actions={
						<SegmentedControl
							size="sm"
							label={ __( 'Period', 'helix' ) }
							options={ RANGES }
							value={ days }
							onChange={ ( v ) => setParams( { days: v } ) }
						/>
					}
				/>
				{ loading && ! data ? (
					<Skeleton height={ 220 } />
				) : chart.length >= 2 ? (
					<TrendChart
						data={ chart }
						height={ 220 }
						valueLabel={ __( 'Helix Score', 'helix' ) }
						xLabel={ __( 'Day', 'helix' ) }
						caption={ __( 'Helix Score per day', 'helix' ) }
					/>
				) : (
					<EmptyState
						compact
						illustration="history"
						title={ chart.length ? __( 'One day of history so far', 'helix' ) : __( 'No history yet', 'helix' ) }
						description={ __( 'A point is added every day there is a scan, an issue change or a daily check. The chart appears from the second day.', 'helix' ) }
					/>
				) }
			</Card>
			<Card pad={ false }>
				<DataTable
					caption={ __( 'Daily score history', 'helix' ) }
					density="compact"
					loading={ loading && ! data }
					rows={ items }
					rowKey={ ( r ) => r.day }
					page={ page }
					perPage={ 30 }
					total={ ( data && data.total ) || 0 }
					onPage={ setPage }
					maxHeight={ 480 }
					columns={ [
						{
							key: 'day',
							label: __( 'Day', 'helix' ),
							primary: true,
							render: ( r ) => formatDate( r.day + 'T12:00:00Z' ),
						},
						{
							key: 'score',
							label: __( 'Score', 'helix' ),
							numeric: true,
						},
						{
							key: 'change',
							label: __( 'Change', 'helix' ),
							numeric: true,
							render: ( r ) => {
								const i = items.indexOf( r );
								const prev = items[ i + 1 ];
								return prev ? signed( r.score - prev.score ) : '–';
							},
						},
						{
							key: 'grade',
							label: __( 'Grade', 'helix' ),
							render: ( r ) => <GradeChip grade={ r.grade } score={ r.score } size="sm" />,
						},
						...[ 'security', 'performance', 'reliability', 'seo', 'accessibility', 'content', 'maintenance' ].map( ( p ) => ( {
							key: 'p_' + p,
							label: ( window.helixData && window.helixData.pillars && window.helixData.pillars[ p ] ) || p,
							numeric: true,
							render: ( r ) => ( r.pillars && r.pillars[ p ] !== null && r.pillars[ p ] !== undefined ? r.pillars[ p ] : '–' ),
						} ) ),
						{ key: 'open', label: __( 'Open', 'helix' ), numeric: true },
						{
							key: 'source',
							label: __( 'Recorded by', 'helix' ),
							render: ( r ) => (
								<span title={ r.recorded_at || '' }>{ SOURCE_LABELS[ r.source ] || r.source }</span>
							),
						},
					] }
					empty={
						<EmptyState
							compact
							title={ __( 'No days in this period', 'helix' ) }
							description={ __( 'Pick a longer period or run a scan to record today.', 'helix' ) }
							action={
								<Button variant="secondary" icon="scan" to="scan">
									{ __( 'Run scan', 'helix' ) }
								</Button>
							}
						/>
					}
				/>
			</Card>
		</>
	);
}

function FormulaTab( { data } ) {
	const f = data.formula;
	const sev = Object.keys( f.severity );
	const conf = Object.keys( f.confidence );
	return (
		<div className="hlx-f-site-rating__formula">
			<Card>
				<CardHeader title={ __( 'How is this calculated?', 'helix' ) } icon="help-circle" />
				<ol className="hlx-f-site-rating__steps">
					<li>
						<strong>{ __( 'Points per open issue', 'helix' ) }</strong>
						<span>
							{ __( 'severity weight × confidence. Issues that are resolved, ignored, false positives or accepted risks cost nothing.', 'helix' ) }
						</span>
					</li>
					<li>
						<strong>{ __( 'Pillar score', 'helix' ) }</strong>
						<span>
							<code>100 × e<sup>−points ÷ { f.decay }</sup></code>{ ' ' }
							{ __( 'Diminishing returns: each extra issue lowers the score a little less than the previous one, and the score never goes below zero.', 'helix' ) }
						</span>
					</li>
					<li>
						<strong>{ __( 'Feature metrics', 'helix' ) }</strong>
						<span>
							{ sprintf(
								/* translators: %d: percent */
								__( 'Metrics from other Helix features that report a 0–100 score count for %d%% of the pillar. Other metrics are shown as context only.', 'helix' ),
								Math.round( f.metric_share * 100 )
							) }
						</span>
					</li>
					<li>
						<strong>{ __( 'Helix Score', 'helix' ) }</strong>
						<span>
							{ __( 'Weighted average of the measured pillars. A pillar with no checks, no open issues and no scored metrics is left out rather than counted as 100.', 'helix' ) }
						</span>
					</li>
				</ol>
				{ data.host && data.host.wpcom ? (
					<Callout tone="info" title={ __( 'WordPress.com hosting detected', 'helix' ) }>
						{ __( 'Checks for things the host manages (core updates, PHP, caching, SSL, backups) are informational here and cost no points.', 'helix' ) }
					</Callout>
				) : null }
			</Card>
			<div className="hlx-f-site-rating__formula-grid">
				<Card pad={ false }>
					<DataTable
						caption={ __( 'Severity weights', 'helix' ) }
						rows={ sev.map( ( k ) => ( { k, v: f.severity[ k ] } ) ) }
						rowKey={ ( r ) => r.k }
						columns={ [
							{ key: 'k', label: __( 'Severity', 'helix' ), primary: true, render: ( r ) => <SeverityBadge severity={ r.k } size="sm" /> },
							{ key: 'v', label: __( 'Points', 'helix' ), numeric: true },
						] }
					/>
				</Card>
				<Card pad={ false }>
					<DataTable
						caption={ __( 'Confidence multipliers', 'helix' ) }
						rows={ conf.map( ( k ) => ( { k, v: f.confidence[ k ] } ) ) }
						rowKey={ ( r ) => r.k }
						columns={ [
							{ key: 'k', label: __( 'Confidence', 'helix' ), primary: true, render: ( r ) => r.k.charAt( 0 ).toUpperCase() + r.k.slice( 1 ) },
							{ key: 'v', label: __( 'Multiplier', 'helix' ), numeric: true, render: ( r ) => '×' + r.v },
						] }
					/>
				</Card>
				<Card pad={ false }>
					<DataTable
						caption={ __( 'Grade bands', 'helix' ) }
						rows={ f.grades }
						rowKey={ ( r ) => r.grade }
						columns={ [
							{ key: 'grade', label: __( 'Grade', 'helix' ), primary: true, render: ( r ) => <GradeChip grade={ r.grade } size="sm" /> },
							{ key: 'min', label: __( 'From', 'helix' ), numeric: true },
							{ key: 'label', label: __( 'Meaning', 'helix' ) },
						] }
					/>
				</Card>
			</div>
			<Card pad={ false }>
				<DataTable
					caption={ __( 'This site, step by step', 'helix' ) }
					rows={ data.pillars }
					rowKey={ ( r ) => r.id }
					columns={ [
						{ key: 'label', label: __( 'Pillar', 'helix' ), primary: true },
						{ key: 'penalty', label: __( 'Points', 'helix' ), numeric: true, render: ( r ) => pts( r.penalty ) },
						{ key: 'issue_score', label: __( 'Issue score', 'helix' ), numeric: true, render: ( r ) => ( r.measured && r.issue_score !== undefined ? r.issue_score : '–' ) },
						{ key: 'metric_score', label: __( 'Metric score', 'helix' ), numeric: true, render: ( r ) => ( r.metric_score === null || r.metric_score === undefined ? '–' : r.metric_score ) },
						{ key: 'score', label: __( 'Pillar score', 'helix' ), numeric: true, render: ( r ) => ( r.measured ? r.score : __( 'not measured', 'helix' ) ) },
						{ key: 'weight', label: __( 'Weight', 'helix' ), numeric: true, render: ( r ) => ( r.measured ? '×' + r.weight : '–' ) },
					] }
				/>
				{ data.score === null || data.score === undefined ? null : (
				<p className="hlx-f-site-rating__total">
					{ sprintf(
						/* translators: 1: exact score, 2: rounded score, 3: grade */
						__( 'Weighted average: %1$s → %2$d, grade %3$s.', 'helix' ),
						data.exact,
						data.score,
						data.grade
					) }
				</p>
				) }
			</Card>
		</div>
	);
}

export default function RatingPage( { params = {} } ) {
	const shell = useShell();
	const { data, error, loading, refetch, setData } = useLive( fetchRating );
	const [ busy, setBusy ] = useState( false );
	const [ badgeOpen, setBadgeOpen ] = useState( false );
	const tab = TABS.includes( params.tab ) ? params.tab : 'pillars';

	useEffect( () => {
		shell.setPageTitle( __( 'Site rating', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const recalc = () => {
		setBusy( true );
		request( '/rating/refresh', { method: 'POST', data: {} } )
			.then( ( d ) => {
				setData( d );
				bus.emit( 'refresh:/rating' );
				shell.toast.success( __( 'Rating recalculated from the current issues.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( ( e && e.message ) || __( 'Could not recalculate.', 'helix' ) ) )
			.finally( () => setBusy( false ) );
	};

	const header = (
		<PageHeader
			title={ __( 'Site rating', 'helix' ) }
			description={ __( 'Grades for seven pillars and an overall Helix Score, calculated on this site from open issues. No external service is involved.', 'helix' ) }
			icon="target"
			actions={
				<>
					<Button variant="secondary" icon="link" onClick={ () => setBadgeOpen( true ) } disabled={ ! data || data.state !== 'ok' }>
						{ __( 'Share badge', 'helix' ) }
					</Button>
					<Button variant="secondary" icon="refresh" loading={ busy } onClick={ recalc } disabled={ ! data || data.state !== 'ok' }>
						{ __( 'Recalculate', 'helix' ) }
					</Button>
					<Button variant="primary" icon="scan" to="scan">
						{ __( 'Run scan', 'helix' ) }
					</Button>
				</>
			}
		/>
	);

	if ( loading && ! data ) {
		return (
			<div className="hlx-f-site-rating">
				{ header }
				<Card>
					<div className="hlx-f-site-rating__hero is-page" aria-busy="true">
						<Skeleton circle width={ 136 } height={ 136 } />
						<div className="hlx-f-site-rating__hero-text">
							<Skeleton width={ 200 } height={ 28 } />
							<Skeleton lines={ 3 } />
						</div>
					</div>
				</Card>
				<Skeleton height={ 320 } />
			</div>
		);
	}
	if ( error ) {
		return (
			<div className="hlx-f-site-rating">
				{ header }
				<ErrorState error={ error } onRetry={ refetch } />
			</div>
		);
	}
	if ( ! data || data.state !== 'ok' ) {
		return (
			<div className="hlx-f-site-rating">
				{ header }
				<Card>
					<EmptyState
						title={ __( 'No rating yet', 'helix' ) }
						description={ __( 'Grades come from scan results. Run a first scan; the Helix Score and its history start from there.', 'helix' ) }
						action={
							<Button variant="primary" icon="scan" to="scan">
								{ __( 'Run first scan', 'helix' ) }
							</Button>
						}
						secondary={
							<Button variant="ghost" onClick={ () => setParams( { tab: 'formula' } ) }>
								{ __( 'How the score works', 'helix' ) }
							</Button>
						}
					/>
				</Card>
				{ data && data.formula && tab === 'formula' ? <FormulaTab data={ data } /> : null }
			</div>
		);
	}

	return (
		<div className="hlx-f-site-rating">
			{ header }
			<div className="hlx-f-site-rating__top">
				<Hero data={ data } />
				<Card className="hlx-f-site-rating__top-actions">
					<CardHeader title={ __( 'Quickest wins', 'helix' ) } icon="trend" />
					{ data.actions && data.actions.length ? (
						<ActionList items={ data.actions } compact />
					) : (
						<p className="hlx-muted">{ __( 'No open issue costs points right now.', 'helix' ) }</p>
					) }
				</Card>
			</div>
			<Tabs
				label={ __( 'Rating sections', 'helix' ) }
				selected={ tab }
				onSelect={ ( id ) => setParams( { tab: id } ) }
				tabs={ [
					{ id: 'pillars', label: __( 'Pillars', 'helix' ), icon: 'grid', content: <PillarsTab data={ data } /> },
					{ id: 'actions', label: __( 'Raise your grade', 'helix' ), icon: 'trend', content: <ActionsTab /> },
					{ id: 'history', label: __( 'History', 'helix' ), icon: 'history', content: <HistoryTab params={ params } /> },
					{ id: 'formula', label: __( 'How it is calculated', 'helix' ), icon: 'help-circle', content: <FormulaTab data={ data } /> },
				] }
			/>
			<BadgePanel open={ badgeOpen } onClose={ () => setBadgeOpen( false ) } />
		</div>
	);
}
