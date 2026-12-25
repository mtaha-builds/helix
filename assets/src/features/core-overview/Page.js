/**
 * Overview (mission control).
 *
 * Top slot: a site-rating widget when a feature provides one (dashboard item
 * with `hero: true` or an id containing "rating"); otherwise the scan widget.
 * Then the core widgets (scan status + live progress, issues by severity,
 * environment, recent activity) merged with every enabled feature's
 * dashboard[] cards, ordered by `order`, each 1–3 columns wide.
 */
import {
	Component,
	Suspense,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Card,
	CardHeader,
	EmptyState,
	ErrorState,
	Icon,
	KeyValue,
	PageHeader,
	ProgressBar,
	RelativeTime,
	ScoreRing,
	SeverityBadge,
	Skeleton,
	SkeletonCard,
	StackedBar,
	Tooltip,
} from '../../components';
import {
	api,
	request,
	useApi,
	useScanRunner,
	errorMessage,
	formatNumber,
	formatDuration,
} from '../../app';
import { getFeatures } from '../../app/features';
import { useShell } from '../../app/shell';
import { SEVERITIES, HEALTH_STATUSES } from '../../app/labels';

/** Keeps a crashing feature card from taking the overview down. */
class WidgetBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { error: null };
	}
	static getDerivedStateFromError( error ) {
		return { error };
	}
	componentDidCatch( error ) {
		// eslint-disable-next-line no-console
		console.error(
			'[Helix] dashboard widget failed',
			this.props.name,
			error
		);
	}
	render() {
		if ( this.state.error ) {
			return (
				<Card className="hlx-ov-card hlx-ov-card--failed">
					<CardHeader
						title={ this.props.title || __( 'Widget', 'helix' ) }
					/>
					<p className="hlx-muted">
						{ __(
							'This card could not be displayed. The rest of the overview is unaffected.',
							'helix'
						) }
					</p>
				</Card>
			);
		}
		return this.props.children;
	}
}

const SEV_TONE = {
	critical: 'critical',
	high: 'high',
	medium: 'medium',
	low: 'low',
	info: 'info',
};

function hostLabel( site ) {
	const host = ( window.helixData && window.helixData.host ) || {};
	if ( host.wpcom ) {
		return {
			label: __( 'WordPress.com', 'helix' ),
			tone: 'brand',
			hint: __(
				'Core updates, backups and caching are managed by the host.',
				'helix'
			),
		};
	}
	if ( host.local || ( site && site.environment === 'local' ) ) {
		return {
			label: __( 'Local', 'helix' ),
			tone: 'neutral',
			hint: __( 'Local development environment.', 'helix' ),
		};
	}
	if ( site && site.environment === 'staging' ) {
		return {
			label: __( 'Staging', 'helix' ),
			tone: 'warning',
			hint: __( 'Staging environment.', 'helix' ),
		};
	}
	return {
		label: __( 'Self-hosted', 'helix' ),
		tone: 'neutral',
		hint: __( 'Standard WordPress hosting.', 'helix' ),
	};
}

/* ------------------------------------------------------------------ */
/* Scan status + Run scan with live progress                          */
/* ------------------------------------------------------------------ */

function ScanWidget( { overview, loading, onFinished } ) {
	const shell = useShell();
	const runner = useScanRunner( {
		onFinish: () => {
			onFinished();
			shell.bus.emit( 'scan:finished' );
			shell.bus.emit( 'refresh:/rating' );
			shell.bus.emit( 'refresh:/notifications' );
			shell.toast.success(
				__( 'Scan finished. Results are up to date.', 'helix' )
			);
		},
	} );
	const running = overview && overview.running_scan;
	const { resume } = runner;
	useEffect( () => {
		if ( running && running.scan_id && ! runner.running ) {
			resume( running );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ running && running.scan_id ] );

	if ( loading && ! overview ) {
		return (
			<Card className="hlx-ov-card">
				<Skeleton width="40%" height={ 16 } />
				<div className="hlx-ov-scan__body">
					<Skeleton circle width={ 88 } height={ 88 } />
					<Skeleton lines={ 3 } />
				</div>
			</Card>
		);
	}

	const latest = ( overview && overview.latest ) || null;
	const health = ( overview && overview.health ) || {};
	const checks = ( latest && latest.checks ) || {};
	const p = runner.progress;
	const busy = runner.running || runner.starting;
	const pct = p ? Math.round( Number( p.percent ) || 0 ) : 0;
	const status = HEALTH_STATUSES[ health.status ] || null;

	return (
		<Card className="hlx-ov-card hlx-ov-scan">
			<CardHeader
				title={ __( 'Diagnostics', 'helix' ) }
				icon="scan"
				subtitle={
					latest ? (
						<span>
							{ __( 'Last full scan', 'helix' ) }{ ' ' }
							<RelativeTime
								date={
									latest.completed_at || latest.created_at
								}
							/>
							{ latest.duration_ms
								? ' · ' + formatDuration( latest.duration_ms )
								: '' }
						</span>
					) : (
						__( 'No scan yet', 'helix' )
					)
				}
				actions={
					busy ? (
						<Button
							variant="secondary"
							size="sm"
							icon="stop"
							onClick={ () => runner.cancel() }
						>
							{ __( 'Stop', 'helix' ) }
						</Button>
					) : (
						<Button
							variant="primary"
							size="sm"
							icon="play"
							onClick={ () => runner.start( 'all', 'full' ) }
						>
							{ latest
								? __( 'Run scan', 'helix' )
								: __( 'Run first scan', 'helix' ) }
						</Button>
					)
				}
			/>
			<div aria-live="polite" className="screen-reader-text">
				{ runner.announcement }
			</div>
			{ busy ? (
				<div className="hlx-ov-scan__progress" role="status">
					<div className="hlx-ov-scan__progress-row">
						<span>
							{ p
								? sprintf(
										/* translators: 1: checks done, 2: total checks */
										__( '%1$s of %2$s checks', 'helix' ),
										formatNumber( p.done || 0 ),
										formatNumber( p.total || 0 )
									)
								: __( 'Starting…', 'helix' ) }
						</span>
						<span className="hlx-num">{ pct }%</span>
					</div>
					<ProgressBar
						value={ pct }
						max={ 100 }
						label={ __( 'Scan progress', 'helix' ) }
					/>
					{ runner.results.length ? (
						<p className="hlx-ov-scan__current hlx-muted">
							{ runner.results[ runner.results.length - 1 ]
								.label ||
								runner.results[ runner.results.length - 1 ]
									.check }
						</p>
					) : null }
				</div>
			) : null }
			{ runner.error ? (
				<p className="hlx-ov-error" role="alert">
					{ errorMessage(
						runner.error,
						__( 'The scan stopped.', 'helix' )
					) }{ ' ' }
					<Button
						variant="ghost"
						size="sm"
						onClick={ () => runner.retry() }
					>
						{ __( 'Retry', 'helix' ) }
					</Button>
				</p>
			) : null }
			{ ! busy && latest ? (
				<div className="hlx-ov-scan__body">
					<ScoreRing
						score={ Number( health.score ) || 0 }
						size={ 88 }
						stroke={ 7 }
						label={ __( 'Checks', 'helix' ) }
					/>
					<div className="hlx-ov-scan__facts">
						<p className="hlx-ov-scan__status">
							<span className="hlx-muted">
								{ __( 'Check health', 'helix' ) }
							</span>{ ' ' }
							{ status ? status.label : health.label || '' }
						</p>
						<dl className="hlx-ov-checks">
							<div>
								<dt>{ __( 'Passed', 'helix' ) }</dt>
								<dd className="hlx-num">
									{ formatNumber( checks.pass || 0 ) }
								</dd>
							</div>
							<div>
								<dt>{ __( 'Warnings', 'helix' ) }</dt>
								<dd className="hlx-num">
									{ formatNumber( checks.warn || 0 ) }
								</dd>
							</div>
							<div>
								<dt>{ __( 'Failed', 'helix' ) }</dt>
								<dd className="hlx-num">
									{ formatNumber( checks.fail || 0 ) }
								</dd>
							</div>
							<div>
								<dt>{ __( 'Checks', 'helix' ) }</dt>
								<dd className="hlx-num">
									{ formatNumber( checks.total || 0 ) }
								</dd>
							</div>
						</dl>
						<Button
							variant="ghost"
							size="sm"
							iconRight="arrow-right"
							to="scan"
						>
							{ __( 'Choose modules', 'helix' ) }
						</Button>
					</div>
				</div>
			) : null }
			{ ! busy && ! latest ? (
				<EmptyState
					compact
					title={ __( 'Run the first scan', 'helix' ) }
					description={ __(
						'Helix reads your configuration and reports what needs attention. Nothing on the site is changed.',
						'helix'
					) }
				/>
			) : null }
		</Card>
	);
}

/* ------------------------------------------------------------------ */
/* Issues by severity                                                 */
/* ------------------------------------------------------------------ */

function SeverityWidget( { overview, loading } ) {
	if ( loading && ! overview ) {
		return <SkeletonCard lines={ 5 } />;
	}
	const counts = ( overview && overview.counts ) || {};
	const segments = SEVERITIES.map( ( s ) => ( {
		key: s.value,
		label: s.label,
		value: Number( counts[ s.value ] ) || 0,
		tone: SEV_TONE[ s.value ],
	} ) );
	const open = Number( counts.open ) || 0;
	return (
		<Card className="hlx-ov-card hlx-ov-sev">
			<CardHeader
				title={ __( 'Open issues', 'helix' ) }
				icon="bug"
				actions={
					<Button
						variant="ghost"
						size="sm"
						to="issues"
						iconRight="arrow-right"
					>
						{ __( 'Triage', 'helix' ) }
					</Button>
				}
			/>
			<p className="hlx-ov-big hlx-num">{ formatNumber( open ) }</p>
			<StackedBar
				segments={ segments }
				showLegend={ false }
				label={ __( 'Open issues by severity', 'helix' ) }
			/>
			<ul className="hlx-ov-sev__list">
				{ segments.map( ( s ) => (
					<li key={ s.key }>
						<Button
							variant="ghost"
							size="sm"
							to="issues"
							params={ { severity: s.key } }
							className="hlx-ov-sev__row"
						>
							<SeverityBadge severity={ s.key } size="sm" />
							<span className="hlx-num">
								{ formatNumber( s.value ) }
							</span>
						</Button>
					</li>
				) ) }
			</ul>
			{ open === 0 && overview && overview.latest ? (
				<p className="hlx-muted">
					{ __(
						'Nothing open. The last scan found no problems to fix.',
						'helix'
					) }
				</p>
			) : null }
		</Card>
	);
}

/* ------------------------------------------------------------------ */
/* Environment                                                        */
/* ------------------------------------------------------------------ */

function EnvironmentWidget( { overview, loading } ) {
	if ( loading && ! overview ) {
		return <SkeletonCard lines={ 6 } />;
	}
	const site = ( overview && overview.site ) || {};
	const host = hostLabel( site );
	const items = [
		{ key: 'wp', label: __( 'WordPress', 'helix' ), value: site.wp || '—' },
		{ key: 'php', label: __( 'PHP', 'helix' ), value: site.php || '—' },
		{
			key: 'theme',
			label: __( 'Theme', 'helix' ),
			value: site.theme
				? site.theme +
					( site.theme_version ? ' ' + site.theme_version : '' )
				: '—',
		},
		{
			key: 'plugins',
			label: __( 'Active plugins', 'helix' ),
			value:
				site.active_plugins !== undefined
					? String( site.active_plugins )
					: '—',
		},
		{
			key: 'server',
			label: __( 'Server', 'helix' ),
			value: site.server || __( 'Not reported', 'helix' ),
		},
		{
			key: 'tz',
			label: __( 'Timezone', 'helix' ),
			value: site.timezone || '—',
		},
	];
	if ( site.multisite ) {
		items.push( {
			key: 'ms',
			label: __( 'Multisite', 'helix' ),
			value: __( 'Yes', 'helix' ),
		} );
	}
	return (
		<Card className="hlx-ov-card hlx-ov-env">
			<CardHeader
				title={ __( 'Environment', 'helix' ) }
				icon="server"
				actions={
					<Tooltip content={ host.hint }>
						<span>
							<Badge tone={ host.tone } size="sm">
								{ host.label }
							</Badge>
						</span>
					</Tooltip>
				}
			/>
			<KeyValue items={ items } />
		</Card>
	);
}

/* ------------------------------------------------------------------ */
/* Recent activity                                                    */
/* ------------------------------------------------------------------ */

const EVENT_ICON = {
	critical: 'alert-octagon',
	error: 'alert-octagon',
	high: 'alert-triangle',
	warning: 'alert-triangle',
	medium: 'alert-circle',
	success: 'check-circle',
};

function EventsWidget( { refreshKey } ) {
	const { data, error, loading, refetch } = useApi(
		() => request( '/events', { query: { per_page: 8 } } ),
		[ refreshKey ]
	);
	const items = ( data && ( data.items || data ) ) || [];
	return (
		<Card className="hlx-ov-card hlx-ov-events">
			<CardHeader
				title={ __( 'Recent activity', 'helix' ) }
				icon="activity"
				actions={
					<Button
						variant="ghost"
						size="sm"
						to="monitoring"
						iconRight="arrow-right"
					>
						{ __( 'Monitoring', 'helix' ) }
					</Button>
				}
			/>
			{ loading && ! data ? <Skeleton lines={ 5 } /> : null }
			{ error ? (
				<ErrorState error={ error } onRetry={ refetch } />
			) : null }
			{ ! loading &&
			! error &&
			Array.isArray( items ) &&
			! items.length ? (
				<EmptyState
					compact
					title={ __( 'No activity yet', 'helix' ) }
					description={ __(
						'Scans, setting changes and alerts will be listed here.',
						'helix'
					) }
				/>
			) : null }
			{ Array.isArray( items ) && items.length ? (
				<ol className="hlx-ov-events__list">
					{ items.slice( 0, 8 ).map( ( e ) => (
						<li
							key={ e.id }
							className={
								'hlx-ov-event hlx-ov-event--' +
								( e.severity || 'info' )
							}
						>
							<Icon
								name={
									EVENT_ICON[ e.severity ] || 'circle-dot'
								}
								size={ 16 }
							/>
							<span className="hlx-ov-event__title">
								{ e.title }
							</span>
							<RelativeTime date={ e.created_at } />
						</li>
					) ) }
				</ol>
			) : null }
		</Card>
	);
}

/* ------------------------------------------------------------------ */
/* Page                                                               */
/* ------------------------------------------------------------------ */

function spanClass( span ) {
	const s = Math.max( 1, Math.min( 3, parseInt( span, 10 ) || 1 ) );
	return 'hlx-ov-cell hlx-ov-cell--span-' + s;
}

function isHero( item ) {
	return (
		!! item.hero ||
		/rating/.test( String( item.id || '' ) ) ||
		/rating/.test( String( item.feature || '' ) )
	);
}

export default function Overview() {
	const shell = useShell();
	const {
		data: overview,
		error,
		loading,
		refetch,
	} = useApi( () => api.getOverview(), [] );
	const refresh = useCallback( () => refetch(), [ refetch ] );

	useEffect( () => {
		shell.setPageTitle( __( 'Overview', 'helix' ) );
		const off = shell.bus.on( 'scan:finished', refresh );
		return () => {
			if ( typeof off === 'function' ) {
				off();
			}
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const gridRef = useRef( null );
	const [ hidden, setHidden ] = useState( '' );

	// Widgets may render nothing (feature off, nothing to show). Watch the grid
	// and drop empty cells, so the packing below never leaves a hole.
	useEffect( () => {
		const grid = gridRef.current;
		if ( ! grid ) {
			return undefined;
		}
		const check = () => {
			const ids = Array.prototype.filter
				.call(
					grid.children,
					( el ) =>
						el.childElementCount === 0 && ! el.textContent.trim()
				)
				.map( ( el ) => el.getAttribute( 'data-cell' ) )
				.filter( Boolean );
			const next = ids.sort().join( '|' );
			if ( next !== hidden ) {
				setHidden( next );
			}
		};
		check();
		if ( typeof window.MutationObserver !== 'function' ) {
			return undefined;
		}
		const mo = new window.MutationObserver( check );
		mo.observe( grid, { childList: true, subtree: true } );
		return () => mo.disconnect();
	}, [ hidden ] );

	const { hero, cells } = useMemo( () => {
		const fromFeatures = ( getFeatures().dashboard || [] ).filter(
			( d ) => d && d.component
		);
		const heroItem = fromFeatures.find( isHero ) || null;
		const core = [
			{ id: 'core-scan', order: 0, span: 2, core: 'scan' },
			{ id: 'core-severity', order: 1, span: 1, core: 'severity' },
			{ id: 'core-events', order: 40, span: 2, core: 'events' },
			{ id: 'core-environment', order: 41, span: 1, core: 'environment' },
		];
		const rest = fromFeatures.filter( ( d ) => d !== heroItem );
		const gone = hidden ? hidden.split( '|' ) : [];
		const all = core.concat( rest ).map( ( d, i ) => ( {
			...d,
			_i: i,
			_key: ( d.feature || 'core' ) + ':' + d.id,
		} ) );
		all.sort( ( a, b ) => {
			const oa = a.order === undefined ? 50 : a.order;
			const ob = b.order === undefined ? 50 : b.order;
			return oa - ob || a._i - b._i;
		} );
		// Pack rows so the grid never leaves a hole: a cell that does not fit
		// stretches the previous one to the row end, and so does the last.
		let col = 0;
		const packed = all
			.filter( ( d ) => ! gone.includes( d._key ) )
			.map( ( d ) => ( {
				...d,
				span: Math.max( 1, Math.min( 3, parseInt( d.span, 10 ) || 1 ) ),
			} ) );
		packed.forEach( ( d, i ) => {
			if ( col + d.span > 3 && i > 0 ) {
				packed[ i - 1 ].span += 3 - col;
				col = 0;
			}
			col = ( col + d.span ) % 3;
		} );
		if ( col > 0 && packed.length ) {
			packed[ packed.length - 1 ].span += 3 - col;
		}
		// Hidden cells stay mounted (display:none) so they can reappear.
		const ghosts = all
			.filter( ( d ) => gone.includes( d._key ) )
			.map( ( d ) => ( { ...d, _ghost: true } ) );
		return { hero: heroItem, cells: packed.concat( ghosts ) };
	}, [ hidden ] );

	const site = ( overview && overview.site ) || {};
	const host = hostLabel( site );
	const counts = ( overview && overview.counts ) || {};
	const critical =
		( Number( counts.critical ) || 0 ) + ( Number( counts.high ) || 0 );

	const renderCore = ( kind ) => {
		switch ( kind ) {
			case 'scan':
				return (
					<ScanWidget
						overview={ overview }
						loading={ loading }
						onFinished={ refresh }
					/>
				);
			case 'severity':
				return (
					<SeverityWidget overview={ overview } loading={ loading } />
				);
			case 'events':
				return (
					<EventsWidget
						refreshKey={
							overview && overview.latest ? overview.latest.id : 0
						}
					/>
				);
			case 'environment':
				return (
					<EnvironmentWidget
						overview={ overview }
						loading={ loading }
					/>
				);
		}
		return null;
	};

	const renderFeature = ( item ) => {
		const Widget = item.component;
		return (
			<WidgetBoundary
				name={ item.feature + ':' + item.id }
				title={ item.title }
			>
				<Suspense fallback={ <SkeletonCard lines={ 4 } /> }>
					<Widget />
				</Suspense>
			</WidgetBoundary>
		);
	};

	return (
		<div className="hlx-page hlx-f-core-overview">
			<PageHeader
				title={
					site.name ||
					( window.helixData && window.helixData.siteName ) ||
					__( 'Overview', 'helix' )
				}
				eyebrow={ __( 'Overview', 'helix' ) }
				description={
					site.url ? (
						<span className="hlx-ov-url">
							{ site.url
								.replace( /^https?:\/\//, '' )
								.replace( /\/$/, '' ) }
						</span>
					) : null
				}
				badge={
					<Badge tone={ host.tone } size="sm">
						{ host.label }
					</Badge>
				}
				actions={
					<Button variant="secondary" icon="file-text" to="reports">
						{ __( 'Create report', 'helix' ) }
					</Button>
				}
			/>

			{ error ? (
				<ErrorState error={ error } onRetry={ refetch } />
			) : null }

			{ critical > 0 ? (
				<div className="hlx-ov-alert" role="status">
					<Icon name="alert-triangle" size={ 16 } />
					<span>
						{ sprintf(
							/* translators: %d: number of critical or high issues */
							_n(
								'%d critical or high issue needs attention.',
								'%d critical or high issues need attention.',
								critical,
								'helix'
							),
							critical
						) }
					</span>
					<Button
						variant="ghost"
						size="sm"
						to="issues"
						params={ { severity: 'critical,high' } }
						iconRight="arrow-right"
					>
						{ __( 'Review', 'helix' ) }
					</Button>
				</div>
			) : null }

			<div className="hlx-ov-grid" ref={ gridRef }>
				{ hero ? (
					<div className={ spanClass( 3 ) + ' hlx-ov-cell--hero' }>
						{ renderFeature( hero ) }
					</div>
				) : null }
				{ cells.map( ( c ) => (
					<div
						key={ c._key }
						data-cell={ c._key }
						className={
							spanClass( c.span ) +
							( c._ghost ? ' is-empty' : '' )
						}
					>
						{ c.core ? renderCore( c.core ) : renderFeature( c ) }
					</div>
				) ) }
			</div>
		</div>
	);
}
