/**
 * Speed tests page: latest Lighthouse results per page and device, detail with lab and field
 * data, top opportunities with plain-English advice, history chart and a two-run comparison.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Callout,
	Card,
	CardHeader,
	DataTable,
	EmptyState,
	ErrorState,
	Grid,
	PageHeader,
	ProgressBar,
	RelativeTime,
	ScoreRing,
	SegmentedControl,
	Select,
	Skeleton,
	Stack,
	TrendChart,
} from '../../components';
import { request, errorMessage, useApi } from '../../app';
import { useShell } from '../../app/shell';
import { api } from './visualApi';
import { PsiSettings } from './Settings';
import {
	CATEGORY_LABELS,
	FIELD,
	FIELD_CATEGORY,
	METRICS,
	deviceLabel,
	formatMetric,
	metricTone,
	psiReportUrl,
	scoreTone,
} from './labels';

const ACTIVE = [ 'queued', 'running' ];

function useJob( onDone ) {
	const [ job, setJob ] = useState( null );
	const timer = useRef( null );
	const alive = useRef( true );
	const done = useRef( onDone );
	done.current = onDone;
	useEffect( () => () => {
		alive.current = false;
		window.clearTimeout( timer.current );
	}, [] );
	const track = ( next ) => {
		setJob( next );
		window.clearTimeout( timer.current );
		if ( ! next || ACTIVE.indexOf( next.status ) === -1 ) {
			if ( next && done.current ) {
				done.current( next );
			}
			return;
		}
		timer.current = window.setTimeout( () => {
			request( '/jobs/' + encodeURIComponent( next.id ) + '/tick', { method: 'POST' } )
				.then( ( n ) => alive.current && track( n ) )
				.catch( () => alive.current && setJob( null ) );
		}, 800 );
	};
	return [ job, track ];
}

function Score( { value, size = 'sm' } ) {
	if ( value === null || value === undefined ) {
		return <span className="hlx-f-labs__muted">—</span>;
	}
	return (
		<span className={ 'hlx-f-labs__score hlx-f-labs__score--' + scoreTone( value ) + ' hlx-f-labs__score--' + size }>
			{ value }
		</span>
	);
}

function MetricValue( { k, value } ) {
	const tone = metricTone( k, value );
	return <span className={ 'hlx-f-labs__metric hlx-f-labs__metric--' + tone }>{ formatMetric( k, value ) }</span>;
}

function FieldData( { field } ) {
	if ( ! field ) {
		return (
			<p className="hlx-f-labs__muted">
				{ __( 'Google has no real-visitor data for this page yet. Chrome only reports field data for pages with enough visits over the last 28 days.', 'helix' ) }
			</p>
		);
	}
	return (
		<div>
			<p className="hlx-f-labs__muted">
				{ field.scope === 'origin'
					? __( 'Real Chrome visitors over the last 28 days, for the whole site (this page alone has too few visits).', 'helix' )
					: __( 'Real Chrome visitors to this page over the last 28 days (75th percentile).', 'helix' ) }
			</p>
			<dl className="hlx-f-labs__field">
				{ Object.keys( FIELD ).map( ( k ) => {
					const m = field.metrics && field.metrics[ k ];
					if ( ! m ) {
						return null;
					}
					const cat = FIELD_CATEGORY[ m.category ] || { label: '', tone: 'neutral' };
					return (
						<div key={ k } className="hlx-f-labs__field-row">
							<dt>
								<abbr title={ FIELD[ k ].label }>{ FIELD[ k ].short }</abbr>
							</dt>
							<dd>
								<span className="hlx-f-labs__num">{ k === 'cls' ? Number( m.p75 ).toFixed( 2 ) : formatMetric( 'lcp_ms', m.p75 ) }</span>
								{ cat.label ? <Badge tone={ cat.tone } size="sm">{ cat.label }</Badge> : null }
							</dd>
						</div>
					);
				} ) }
			</dl>
		</div>
	);
}

function Opportunities( { items } ) {
	if ( ! items || ! items.length ) {
		return <p className="hlx-f-labs__muted">{ __( 'Lighthouse found nothing significant to fix on this run.', 'helix' ) }</p>;
	}
	return (
		<ol className="hlx-f-labs__opps">
			{ items.map( ( o ) => (
				<li key={ o.id } className="hlx-f-labs__opp">
					<div className="hlx-f-labs__opp-head">
						<strong>{ o.title }</strong>
						{ o.saving_ms > 0 ? (
							<Badge tone="info" size="sm">
								{ sprintf( /* translators: %s: seconds */ __( 'Estimated saving %s s', 'helix' ), ( o.saving_ms / 1000 ).toFixed( 1 ) ) }
							</Badge>
						) : o.display ? (
							<Badge tone="neutral" size="sm">{ o.display }</Badge>
						) : null }
					</div>
					<p>{ o.advice }</p>
				</li>
			) ) }
		</ol>
	);
}

function Compare( { history } ) {
	const ok = history.filter( ( h ) => h.status === 'ok' );
	const [ a, setA ] = useState( ok.length > 1 ? String( ok[ ok.length - 2 ].id ) : '' );
	const [ b, setB ] = useState( ok.length ? String( ok[ ok.length - 1 ].id ) : '' );
	if ( ok.length < 2 ) {
		return <p className="hlx-f-labs__muted">{ __( 'Run this test at least twice to compare two runs.', 'helix' ) }</p>;
	}
	const opts = ok
		.slice()
		.reverse()
		.map( ( h ) => ( { value: String( h.id ), label: new Date( h.created_at ).toLocaleString() + ' · ' + ( h.scores.performance ?? '—' ) } ) );
	const ra = ok.find( ( h ) => String( h.id ) === a );
	const rb = ok.find( ( h ) => String( h.id ) === b );
	const rows = [];
	if ( ra && rb ) {
		Object.keys( CATEGORY_LABELS ).forEach( ( k ) =>
			rows.push( { key: k, label: CATEGORY_LABELS[ k ], a: ra.scores[ k ], b: rb.scores[ k ], better: 'higher', kind: 'score' } )
		);
		Object.keys( METRICS ).forEach( ( k ) =>
			rows.push( { key: k, label: METRICS[ k ].label, a: ra.lab[ k ], b: rb.lab[ k ], better: 'lower', kind: k } )
		);
	}
	return (
		<div>
			<Grid columns={ 2 } gap={ 3 }>
				<Select label={ __( 'Before', 'helix' ) } value={ a } onChange={ setA } options={ opts } />
				<Select label={ __( 'After', 'helix' ) } value={ b } onChange={ setB } options={ opts } />
			</Grid>
			<DataTable
				caption={ __( 'Comparison of two speed test runs', 'helix' ) }
				rowKey="key"
				rows={ rows }
				density="compact"
				columns={ [
					{ key: 'label', label: __( 'Measure', 'helix' ), primary: true },
					{ key: 'a', label: __( 'Before', 'helix' ), numeric: true, render: ( r ) => ( r.kind === 'score' ? <Score value={ r.a } /> : formatMetric( r.kind, r.a ) ) },
					{ key: 'b', label: __( 'After', 'helix' ), numeric: true, render: ( r ) => ( r.kind === 'score' ? <Score value={ r.b } /> : formatMetric( r.kind, r.b ) ) },
					{
						key: 'delta',
						label: __( 'Change', 'helix' ),
						numeric: true,
						render: ( r ) => {
							if ( r.a === null || r.b === null || r.a === undefined || r.b === undefined ) {
								return '—';
							}
							const d = r.b - r.a;
							if ( Math.abs( d ) < ( r.kind === 'cls' ? 0.005 : 1 ) ) {
								return <span className="hlx-f-labs__muted">{ __( 'Same', 'helix' ) }</span>;
							}
							const good = r.better === 'higher' ? d > 0 : d < 0;
							const text = ( d > 0 ? '+' : '−' ) + ( r.kind === 'score' ? Math.abs( d ) : formatMetric( r.kind, Math.abs( d ) ) );
							return (
								<Badge tone={ good ? 'success' : 'danger' } size="sm" icon={ d > 0 ? 'arrow-up' : 'arrow-down' }>
									{ text } { good ? __( 'better', 'helix' ) : __( 'worse', 'helix' ) }
								</Badge>
							);
						},
					},
				] }
			/>
		</div>
	);
}

function Detail( { row } ) {
	const { data, loading, error, refetch } = useApi( () => api.psiHistory( { url: row.url, strategy: row.strategy, limit: 60 } ), [ row.id ] );
	const history = ( data && data.items ) || [];
	const chart = history
		.filter( ( h ) => h.status === 'ok' && h.scores.performance !== null )
		.map( ( h ) => ( { label: new Date( h.created_at ).toLocaleDateString(), value: h.scores.performance, date: h.created_at } ) );
	const lcp = history
		.filter( ( h ) => h.status === 'ok' && h.lab.lcp_ms !== null )
		.map( ( h ) => ( { label: new Date( h.created_at ).toLocaleDateString(), value: Math.round( h.lab.lcp_ms / 100 ) / 10 } ) );
	return (
		<Stack gap={ 4 } className="hlx-f-labs__detail">
			<Card>
				<CardHeader
					title={ row.path + ' · ' + deviceLabel( row.strategy ) }
					subtitle={
						<span>
							{ __( 'Tested', 'helix' ) } <RelativeTime date={ row.created_at } />
							{ row.lighthouse ? ' · Lighthouse ' + row.lighthouse : '' }
						</span>
					}
					actions={
						<Button variant="ghost" size="sm" icon="external" href={ psiReportUrl( row.url, row.strategy ) } target="_blank" rel="noopener noreferrer">
							{ __( 'Full report on Google', 'helix' ) }
						</Button>
					}
				/>
				<div className="hlx-f-labs__rings">
					{ Object.keys( CATEGORY_LABELS ).map( ( k ) => (
						<figure key={ k } className="hlx-f-labs__ring">
							<ScoreRing
								score={ row.scores[ k ] }
								size={ 88 }
								stroke={ 7 }
								tone={ scoreTone( row.scores[ k ] ) }
								label={
									row.scores[ k ] === null || row.scores[ k ] === undefined
										? sprintf( /* translators: %s: category */ __( '%s: no score', 'helix' ), CATEGORY_LABELS[ k ] )
										: sprintf( /* translators: 1: category, 2: score */ __( '%1$s: %2$d of 100', 'helix' ), CATEGORY_LABELS[ k ], row.scores[ k ] )
								}
							/>
							<figcaption aria-hidden="true">{ CATEGORY_LABELS[ k ] }</figcaption>
						</figure>
					) ) }
				</div>
				<h3 className="hlx-f-labs__h3">{ __( 'Lab measurements (simulated device)', 'helix' ) }</h3>
				<dl className="hlx-f-labs__lab">
					{ Object.keys( METRICS ).map( ( k ) => (
						<div key={ k } className="hlx-f-labs__lab-item">
							<dt>
								<abbr title={ METRICS[ k ].label }>{ METRICS[ k ].short }</abbr>
								<span className="hlx-f-labs__muted"> { METRICS[ k ].label }</span>
							</dt>
							<dd>
								<MetricValue k={ k } value={ row.lab[ k ] } />
							</dd>
						</div>
					) ) }
				</dl>
				<h3 className="hlx-f-labs__h3">{ __( 'Real visitors (Chrome UX Report)', 'helix' ) }</h3>
				<FieldData field={ row.field } />
			</Card>
			<Card>
				<CardHeader title={ __( 'What to fix first', 'helix' ) } subtitle={ __( 'Biggest estimated saving first. Savings are Lighthouse estimates, not guarantees.', 'helix' ) } />
				<Opportunities items={ row.opportunities } />
			</Card>
			<Card>
				<CardHeader title={ __( 'History', 'helix' ) } />
				{ loading && ! data ? <Skeleton height={ 220 } /> : null }
				{ error ? <ErrorState error={ error } onRetry={ refetch } /> : null }
				{ data && chart.length > 1 ? (
					<Grid min={ 320 } gap={ 4 }>
						<TrendChart data={ chart } valueLabel={ __( 'Performance score', 'helix' ) } xLabel={ __( 'Test', 'helix' ) } caption={ __( 'Performance score over time', 'helix' ) } />
						<TrendChart
							data={ lcp }
							min={ 0 }
							max={ Math.max( 5, Math.ceil( Math.max( ...lcp.map( ( p ) => p.value ), 0 ) ) ) }
							yTicks={ [] }
							valueLabel={ __( 'LCP (seconds)', 'helix' ) }
							xLabel={ __( 'Test', 'helix' ) }
							caption={ __( 'Largest Contentful Paint over time', 'helix' ) }
							formatValue={ ( v ) => v + ' s' }
						/>
					</Grid>
				) : data ? (
					<p className="hlx-f-labs__muted">{ __( 'The chart appears after the second test of this page.', 'helix' ) }</p>
				) : null }
			</Card>
			<Card>
				<CardHeader title={ __( 'Compare two runs', 'helix' ) } />
				{ data ? <Compare key={ row.id } history={ history } /> : <Skeleton height={ 120 } /> }
			</Card>
		</Stack>
	);
}

export default function SpeedTests( { params = {} } ) {
	const shell = useShell();
	const summaryQ = useApi( () => api.summary(), [] );
	const latestQ = useApi( () => api.psiLatest(), [] );
	const [ summary, setSummary ] = useState( null );
	const [ device, setDevice ] = useState( 'mobile' );
	const [ selected, setSelected ] = useState( null );
	const [ job, track ] = useJob( ( done ) => {
		latestQ.refetch();
		summaryQ.refetch();
		if ( done.status === 'done' ) {
			shell.toast.success( __( 'Speed tests finished', 'helix' ) );
		} else if ( done.status === 'failed' ) {
			shell.toast.error( done.message || __( 'Speed tests failed', 'helix' ) );
		}
	} );

	useEffect( () => {
		if ( summaryQ.data ) {
			setSummary( summaryQ.data );
			if ( summaryQ.data.psi.job && ! job ) {
				track( summaryQ.data.psi.job );
			}
		}
	}, [ summaryQ.data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const rows = useMemo( () => ( ( latestQ.data && latestQ.data.items ) || [] ).filter( ( r ) => r.strategy === device ), [ latestQ.data, device ] );
	useEffect( () => {
		if ( ! rows.length ) {
			setSelected( null );
			return;
		}
		const want = params.url ? rows.find( ( r ) => r.url === params.url ) : null;
		setSelected( ( cur ) => ( cur && rows.find( ( r ) => r.url === cur.url ) ) || want || rows[ 0 ] );
	}, [ rows ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const openSettings = () =>
		shell.openDrawer( {
			title: __( 'Speed test settings', 'helix' ),
			width: 520,
			content: (
				<PsiSettings
					summary={ summary }
					toast={ shell.toast }
					onSaved={ ( next ) => {
						setSummary( next );
						shell.closeDrawer();
					} }
				/>
			),
		} );

	const run = () =>
		api
			.psiRun( {} )
			.then( ( j ) => {
				shell.toast.info( __( 'Speed tests started. Each page takes about 20–40 seconds.', 'helix' ) );
				track( j );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );

	if ( summaryQ.error ) {
		return <ErrorState error={ summaryQ.error } onRetry={ summaryQ.refetch } />;
	}
	const p = summary && summary.psi;
	const running = job && ACTIVE.indexOf( job.status ) !== -1;

	return (
		<div className="hlx-f-labs">
			<PageHeader
				title={ __( 'Speed tests', 'helix' ) }
				description={ __( 'Google Lighthouse tests run from Google’s servers, the same engine as PageSpeed Insights. Lab results simulate a mid-range phone or a desktop; field data comes from real Chrome visitors.', 'helix' ) }
				icon="gauge"
				actions={
					<Stack direction="row" gap={ 2 }>
						<Button variant="secondary" icon="settings" onClick={ openSettings } disabled={ ! summary }>
							{ __( 'Settings', 'helix' ) }
						</Button>
						<Button variant="primary" icon="play" onClick={ run } loading={ running } disabled={ ! p || !! p.blocked || running }>
							{ __( 'Run tests now', 'helix' ) }
						</Button>
					</Stack>
				}
			/>
			{ ! summary ? <Skeleton height={ 80 } /> : null }
			{ p && p.blocked ? (
				<Callout
					tone={ p.blocked === 'disabled' ? 'info' : 'warning' }
					title={ p.blocked === 'disabled' ? __( 'Speed tests are off', 'helix' ) : __( 'Speed tests cannot run', 'helix' ) }
					action={
						p.blocked !== 'local' ? (
							<Button size="sm" variant="secondary" onClick={ openSettings }>
								{ __( 'Open settings', 'helix' ) }
							</Button>
						) : null
					}
				>
					{ p.blocked_message }{ ' ' }
					{ p.blocked === 'disabled' ? __( 'Turning them on sends only the page addresses you choose to Google.', 'helix' ) : '' }
				</Callout>
			) : null }
			{ summary && summary.host.wpcom ? (
				<Callout tone="neutral" title={ __( 'On WordPress.com', 'helix' ) }>
					{ __( 'WordPress.com serves pages from its edge cache and image CDN, so Google tests the page as a logged-out visitor sees it. Server and caching advice may already be handled by the host.', 'helix' ) }
				</Callout>
			) : null }
			{ running ? (
				<Card className="hlx-f-labs__job">
					<ProgressBar
						value={ job.progress || 0 }
						max={ Math.max( 1, job.total || 1 ) }
						label={ job.message || __( 'Waiting for Google…', 'helix' ) }
					/>
				</Card>
			) : null }

			<Stack direction="row" justify="space-between" align="center" className="hlx-f-labs__bar">
				<SegmentedControl
					label={ __( 'Device', 'helix' ) }
					value={ device }
					onChange={ setDevice }
					options={ [
						{ value: 'mobile', label: __( 'Mobile', 'helix' ), icon: 'smartphone' },
						{ value: 'desktop', label: __( 'Desktop', 'helix' ), icon: 'monitor' },
					] }
				/>
				{ p && p.weekly && p.next_weekly ? (
					<span className="hlx-f-labs__muted">
						{ __( 'Next weekly run', 'helix' ) } <RelativeTime date={ p.next_weekly } />
					</span>
				) : null }
			</Stack>

			<Card pad={ false }>
				<DataTable
					caption={ __( 'Latest speed test per page', 'helix' ) }
					rowKey="id"
					rows={ rows }
					loading={ latestQ.loading && ! latestQ.data }
					skeletonRows={ 3 }
					onRowClick={ setSelected }
					rowLabel={ ( r ) => sprintf( /* translators: %s: path */ __( 'Show details for %s', 'helix' ), r.path ) }
					empty={
						<EmptyState
							compact
							title={ __( 'No speed tests yet', 'helix' ) }
							description={
								p && p.blocked
									? __( 'Turn on speed tests in Settings, then run your first test. It takes under a minute per page.', 'helix' )
									: __( 'Run your first test. Helix tests the home page unless you choose pages in Settings.', 'helix' )
							}
							action={
								p && ! p.blocked ? (
									<Button variant="primary" icon="play" onClick={ run } disabled={ running }>
										{ __( 'Run tests now', 'helix' ) }
									</Button>
								) : (
									<Button variant="secondary" onClick={ openSettings } disabled={ ! summary }>
										{ __( 'Open settings', 'helix' ) }
									</Button>
								)
							}
						/>
					}
					columns={ [
						{ key: 'path', label: __( 'Page', 'helix' ), primary: true, render: ( r ) => <span className="hlx-f-labs__path" title={ r.url }>{ r.path }</span> },
						{ key: 'performance', label: __( 'Performance', 'helix' ), numeric: true, sortable: true, sortValue: ( r ) => r.scores.performance, render: ( r ) => <Score value={ r.scores.performance } /> },
						{ key: 'lcp', label: 'LCP', numeric: true, render: ( r ) => <MetricValue k="lcp_ms" value={ r.lab.lcp_ms } /> },
						{ key: 'cls', label: 'CLS', numeric: true, render: ( r ) => <MetricValue k="cls" value={ r.lab.cls } /> },
						{ key: 'tbt', label: 'TBT', numeric: true, render: ( r ) => <MetricValue k="tbt_ms" value={ r.lab.tbt_ms } /> },
						{
							key: 'field',
							label: __( 'Real visitors', 'helix' ),
							render: ( r ) => {
								const c = r.field && FIELD_CATEGORY[ r.field.overall ];
								return c ? <Badge tone={ c.tone } size="sm">{ c.label }</Badge> : <span className="hlx-f-labs__muted">{ __( 'No data', 'helix' ) }</span>;
							},
						},
						{ key: 'created_at', label: __( 'Tested', 'helix' ), render: ( r ) => <RelativeTime date={ r.created_at } /> },
					] }
				/>
			</Card>
			{ selected ? <Detail key={ selected.id } row={ selected } /> : null }
		</div>
	);
}
