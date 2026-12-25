/**
 * Real-user Web Vitals: opt-in collection, p75 per metric, trend and per-page table.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	DataTable,
	SegmentedControl,
	SearchInput,
	StackedBar,
	TrendChart,
	Callout,
	EmptyState,
	ErrorState,
	SkeletonCard,
	Badge,
	EarlyAccessTag,
	Grid,
	Stack,
	Icon,
	useUrlFilters,
} from '../../components';
import { useApi, request, errorMessage, formatNumber } from '../../app';
import { useShell } from '../../app/shell';
import { METRICS, RATING, formatMetric } from './labels';
import { openKb } from './Kb';
import RumSettings from './Settings';

const DAYS = [
	{ value: '1', label: __( '24 hours', 'helix' ) },
	{ value: '7', label: __( '7 days', 'helix' ) },
	{ value: '28', label: __( '28 days', 'helix' ) },
	{ value: '90', label: __( '90 days', 'helix' ) },
];

const DEVICES = [
	{ value: '', label: __( 'All devices', 'helix' ) },
	{ value: 'mobile', label: __( 'Mobile', 'helix' ) },
	{ value: 'tablet', label: __( 'Tablet', 'helix' ) },
	{ value: 'desktop', label: __( 'Desktop', 'helix' ) },
];

function RatingBadge( { rating } ) {
	const r = RATING[ rating ];
	if ( ! r ) {
		return <Badge size="sm" tone="neutral">{ __( 'No data', 'helix' ) }</Badge>;
	}
	return (
		<Badge size="sm" tone={ r.tone } icon={ r.icon }>
			{ r.label }
		</Badge>
	);
}

function MetricCard( { metric, stats, thresholds, active, onSelect } ) {
	const t = thresholds[ metric.id ] || [];
	const s = stats || { p75: null, samples: 0, good: 0, ni: 0, poor: 0, rating: '' };
	const kbCode = [ 'lcp', 'inp', 'cls' ].includes( metric.id ) ? 'performance-lab.field_' + metric.id : metric.id === 'ttfb' ? 'performance-lab.slow_ttfb' : '';
	const shell = useShell();
	return (
		<Card className={ 'hlx-f-performance-lab__metric' + ( active ? ' is-active' : '' ) }>
			<div className="hlx-f-performance-lab__metric-head">
				<button type="button" className="hlx-f-performance-lab__metric-btn" aria-pressed={ active } onClick={ onSelect }>
					<span className="hlx-f-performance-lab__metric-short">{ metric.short }</span>
					<span className="hlx-f-performance-lab__metric-label">{ metric.label }</span>
				</button>
				{ metric.core ? <Badge size="sm" tone="neutral">{ __( 'Core Web Vital', 'helix' ) }</Badge> : null }
			</div>
			<div className="hlx-f-performance-lab__metric-value">
				<span className="hlx-f-performance-lab__num">{ formatMetric( metric.id, s.p75 ) }</span>
				<RatingBadge rating={ s.rating } />
			</div>
			<StackedBar
				label={ sprintf( /* translators: %s: metric */ __( '%s distribution', 'helix' ), metric.short ) }
				showLegend={ false }
				height={ 6 }
				segments={ [
					{ key: 'good', label: RATING.good.label, value: s.good, tone: 'success' },
					{ key: 'ni', label: RATING.ni.label, value: s.ni, tone: 'warning' },
					{ key: 'poor', label: RATING.poor.label, value: s.poor, tone: 'danger' },
				] }
			/>
			<p className="hlx-muted hlx-f-performance-lab__fine">
				{ sprintf(
					/* translators: 1: good threshold, 2: poor threshold, 3: samples */
					__( 'Good ≤ %1$s · poor > %2$s · %3$s samples', 'helix' ),
					formatMetric( metric.id, t[ 0 ] ),
					formatMetric( metric.id, t[ 1 ] ),
					formatNumber( s.samples )
				) }
				{ kbCode ? (
					<>
						{ ' · ' }
						<button type="button" className="hlx-f-performance-lab__link" onClick={ () => openKb( shell, kbCode, metric.label ) }>
							{ __( 'How to improve', 'helix' ) }
						</button>
					</>
				) : null }
			</p>
		</Card>
	);
}

function PagesTable( { days, device } ) {
	const [ q, setQ ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ sort, setSort ] = useState( { key: 'samples', order: 'desc' } );
	useEffect( () => setPage( 1 ), [ days, device, q, sort.key, sort.order ] );
	const list = useApi(
		() =>
			request( '/performance-lab/vitals/pages', {
				query: { days, device, q, page, per_page: 25, orderby: sort.key, order: sort.order },
			} ),
		[ days, device, q, page, sort.key, sort.order ]
	);
	const rows = ( list.data && list.data.items ) || [];
	const metricCol = ( m ) => ( {
		key: m.id,
		label: m.short,
		sortable: true,
		numeric: true,
		render: ( r ) => (
			<span className={ 'hlx-f-performance-lab__rated is-' + ( r[ m.id + '_rating' ] || 'none' ) }>
				{ RATING[ r[ m.id + '_rating' ] ] ? (
					<Icon name={ RATING[ r[ m.id + '_rating' ] ].icon } size={ 16 } title={ RATING[ r[ m.id + '_rating' ] ].label } />
				) : null }
				{ formatMetric( m.id, r[ m.id ] ) }
			</span>
		),
	} );
	return (
		<Card pad={ false }>
			<div className="hlx-f-performance-lab__table-head">
				<CardHeader
					title={ __( 'Pages', 'helix' ) }
					subtitle={
						list.data && list.data.estimated
							? __( 'p75 per page. Longer ranges combine daily values, so they are estimates.', 'helix' )
							: __( '75th percentile per page: three in four visits were at or below this value.', 'helix' )
					}
					actions={ <SearchInput label={ __( 'Filter pages', 'helix' ) } placeholder={ __( 'Filter by path', 'helix' ) } value={ q } onChange={ setQ } /> }
				/>
			</div>
			{ list.error && ! list.data ? (
				<ErrorState error={ list.error } onRetry={ list.refetch } />
			) : (
				<DataTable
					caption={ __( 'Web Vitals per page', 'helix' ) }
					loading={ list.loading && ! list.data }
					rows={ rows }
					rowKey={ ( r ) => String( r.path ) }
					sort={ sort }
					onSort={ setSort }
					page={ page }
					perPage={ 25 }
					total={ ( list.data && list.data.total ) || 0 }
					onPage={ setPage }
					maxHeight={ 620 }
					columns={ [
						{
							key: 'path',
							label: __( 'Page', 'helix' ),
							sortable: true,
							primary: true,
							render: ( r ) => (
								<span className="hlx-f-performance-lab__name">
									<span className="hlx-f-performance-lab__mono" title={ r.path }>{ r.path }</span>
									{ r.template ? <Badge size="sm" tone="neutral">{ r.template }</Badge> : null }
								</span>
							),
						},
						{ key: 'samples', label: __( 'Samples', 'helix' ), sortable: true, numeric: true, render: ( r ) => formatNumber( r.samples ) },
						...METRICS.map( metricCol ),
					] }
					empty={
						<EmptyState
							compact
							illustration="search"
							title={ q ? __( 'No pages match this filter', 'helix' ) : __( 'No page data in this range', 'helix' ) }
							description={ q ? __( 'Try a shorter part of the path.', 'helix' ) : __( 'Pick a longer range, or wait for more visits.', 'helix' ) }
						/>
					}
				/>
			) }
			{ list.data && list.data.truncated ? (
				<p className="hlx-muted hlx-f-performance-lab__fine hlx-f-performance-lab__pad">
					{ __( 'Only the newest 50,000 samples in this range were used.', 'helix' ) }
				</p>
			) : null }
		</Card>
	);
}

export default function VitalsPage() {
	const shell = useShell();
	const [ values, setValues ] = useUrlFilters( [ 'days', 'device', 'metric' ] );
	const days = [ '1', '7', '28', '90' ].includes( values.days ) ? values.days : '7';
	const device = [ 'mobile', 'tablet', 'desktop' ].includes( values.device ) ? values.device : '';
	const metric = METRICS.find( ( m ) => m.id === values.metric ) || METRICS[ 0 ];
	const summary = useApi( () => request( '/performance-lab/vitals/summary', { query: { days, device } } ), [ days, device ] );

	useEffect( () => {
		shell.setPageTitle( __( 'Web Vitals', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const openSettings = () =>
		shell.openDrawer( {
			title: __( 'Real-user Web Vitals', 'helix' ),
			content: <RumSettings onSaved={ () => summary.refetch() } />,
			width: 520,
		} );

	const clear = async () => {
		const ok = await shell.confirm( {
			title: __( 'Delete all collected Web Vitals?', 'helix' ),
			message: __( 'Every stored visitor sample and daily summary is removed. Collection continues if it is on.', 'helix' ),
			confirmLabel: __( 'Delete data', 'helix' ),
			danger: true,
		} );
		if ( ok ) {
			request( '/performance-lab/vitals', { method: 'DELETE' } )
				.then( () => {
					shell.toast.success( __( 'Web Vitals data deleted.', 'helix' ) );
					summary.refetch();
				} )
				.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};

	const d = summary.data;
	const enabled = d && d.settings && d.settings.rum_enabled;
	const hasData = d && d.samples > 0;
	const trend = ( d && d.trend ) || [];

	let body;
	if ( summary.loading && ! d ) {
		body = (
			<Grid min={ 184 } gap={ 3 }>
				{ [ 0, 1, 2, 3, 4 ].map( ( i ) => (
					<SkeletonCard key={ i } lines={ 3 } />
				) ) }
			</Grid>
		);
	} else if ( summary.error && ! d ) {
		body = <ErrorState error={ summary.error } onRetry={ summary.refetch } />;
	} else if ( ! hasData ) {
		body = (
			<Card>
				<EmptyState
					title={ enabled ? __( 'Waiting for visitor data', 'helix' ) : __( 'Real-user Web Vitals are off', 'helix' ) }
					description={
						enabled
							? sprintf(
									/* translators: %d: sample percent */
									__( 'Collection is on for %d%% of logged-out visits. Data appears as visitors browse; logged-in users are not measured.', 'helix' ),
									d.settings.rum_sample
							  )
							: __( 'Turn this on to measure how fast pages load for real visitors: a tiny script (under 2 KB) reports LCP, INP, CLS, FCP and TTFB for a sample of visits. No cookies, IP addresses or user agents are stored.', 'helix' )
					}
					action={
						<Button variant={ enabled ? 'secondary' : 'primary' } icon="settings" onClick={ openSettings }>
							{ enabled ? __( 'Collection settings', 'helix' ) : __( 'Set up collection', 'helix' ) }
						</Button>
					}
					secondary={ <Button variant="ghost" to="/profiler" params={ { tab: 'lab' } }>{ __( 'Run a lab test instead', 'helix' ) }</Button> }
				/>
			</Card>
		);
	} else {
		const isCls = metric.id === 'cls';
		const t = ( d.thresholds && d.thresholds[ metric.id ] ) || [ 0, 0 ];
		const values2 = trend.map( ( x ) => ( x[ metric.id ] === null ? 0 : x[ metric.id ] ) );
		const max = Math.max( t[ 1 ] * 1.2, ...values2, isCls ? 0.3 : 100 );
		const ticks = [ 0, max / 4, max / 2, ( max * 3 ) / 4, max ].map( ( v ) => ( isCls ? Math.round( v * 100 ) / 100 : Math.round( v ) ) );
		body = (
			<>
				{ d.limited_to ? (
					<Callout tone="neutral" title={ __( 'Showing the data collected so far', 'helix' ) }>
						{ sprintf(
							/* translators: %d: days */
							__( 'There are no daily summaries for this range yet, so these values cover the last %d days of raw samples.', 'helix' ),
							d.limited_to
						) }
					</Callout>
				) : null }
				{ d.estimated && ! d.limited_to ? (
					<Callout tone="neutral" title={ __( 'Estimated values', 'helix' ) }>
						{ __( 'Raw samples are kept for 7 days. Longer ranges combine daily p75 values weighted by samples, which is close to but not exactly the true p75.', 'helix' ) }
					</Callout>
				) : null }
				<Grid min={ 184 } gap={ 3 }>
					{ METRICS.map( ( m ) => (
						<MetricCard
							key={ m.id }
							metric={ m }
							stats={ d.metrics[ m.id ] }
							thresholds={ d.thresholds }
							active={ m.id === metric.id }
							onSelect={ () => setValues( { metric: m.id === 'lcp' ? undefined : m.id } ) }
						/>
					) ) }
				</Grid>
				<Card>
					<CardHeader
						title={ sprintf( /* translators: %s: metric */ __( '%s trend (p75 per day)', 'helix' ), metric.label ) }
						subtitle={ __( 'Today is partial and updates as visits come in.', 'helix' ) }
						actions={
							<SegmentedControl
								size="sm"
								label={ __( 'Metric', 'helix' ) }
								value={ metric.id }
								onChange={ ( v ) => setValues( { metric: v === 'lcp' ? undefined : v } ) }
								options={ METRICS.map( ( m ) => ( { value: m.id, label: m.short } ) ) }
							/>
						}
					/>
					{ trend.length > 1 ? (
						<TrendChart
							data={ trend.map( ( x ) => ( { label: x.day, value: x[ metric.id ] === null ? 0 : x[ metric.id ], date: x.day } ) ) }
							min={ 0 }
							max={ max }
							yTicks={ ticks }
							valueLabel={ metric.short }
							xLabel={ __( 'Day', 'helix' ) }
							caption={ sprintf( /* translators: %s: metric */ __( '%s p75 by day', 'helix' ), metric.short ) }
							formatValue={ ( v ) => formatMetric( metric.id, v ) }
							tone="brand"
						/>
					) : (
						<p className="hlx-muted">{ __( 'The trend needs at least two days of data.', 'helix' ) }</p>
					) }
				</Card>
				<PagesTable days={ days } device={ device } />
				{ d.devices ? (
					<p className="hlx-muted hlx-f-performance-lab__fine">
						{ sprintf(
							/* translators: 1: mobile, 2: tablet, 3: desktop */
							__( 'Samples by device: %1$s mobile, %2$s tablet, %3$s desktop.', 'helix' ),
							formatNumber( d.devices.mobile ),
							formatNumber( d.devices.tablet ),
							formatNumber( d.devices.desktop )
						) }
					</p>
				) : null }
			</>
		);
	}

	return (
		<div className="hlx-f-performance-lab">
			<PageHeader
				title={ __( 'Web Vitals', 'helix' ) }
				description={ __( 'How fast pages feel for real visitors, measured in their browsers.', 'helix' ) }
				icon="activity"
				badge={ <EarlyAccessTag /> }
				actions={
					<Stack direction="row" gap={ 2 }>
						{ hasData ? (
							<Button variant="ghost" icon="trash" onClick={ clear }>
								{ __( 'Delete data', 'helix' ) }
							</Button>
						) : null }
						<Button variant="secondary" icon="settings" onClick={ openSettings }>
							{ __( 'Collection', 'helix' ) }
						</Button>
					</Stack>
				}
			/>
			<div className="hlx-f-performance-lab__filters">
				<SegmentedControl label={ __( 'Range', 'helix' ) } size="sm" options={ DAYS } value={ days } onChange={ ( v ) => setValues( { days: v === '7' ? undefined : v } ) } />
				<SegmentedControl label={ __( 'Device', 'helix' ) } size="sm" options={ DEVICES } value={ device } onChange={ ( v ) => setValues( { device: v || undefined } ) } />
				{ d ? (
					<span className="hlx-muted hlx-f-performance-lab__status">
						<span className={ 'hlx-f-performance-lab__dot' + ( enabled ? ' is-on' : '' ) } aria-hidden="true" />
						{ enabled
							? sprintf( /* translators: %d: percent */ __( 'Collecting from %d%% of visits', 'helix' ), d.settings.rum_sample )
							: __( 'Collection is off', 'helix' ) }
						{ hasData ? ' · ' + sprintf( /* translators: %s: samples */ _n( '%s sample', '%s samples', d.samples, 'helix' ), formatNumber( d.samples ) ) : '' }
					</span>
				) : null }
			</div>
			{ body }
		</div>
	);
}
