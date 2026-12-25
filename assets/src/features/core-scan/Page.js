/**
 * Run Diagnostics: choose categories + snapshot type, start a scan, follow the
 * live progress (resumes a running scan after reload) and show the summary.
 *
 * Motion: module cards reveal in sequence; while scanning, ScanProgress shows
 * the fast heartbeat, pulsing module chips, shimmer and sliding results; at
 * completion the summary rises in, the health ring sweeps to the new score
 * with a soft burst, and the new/reopened/resolved counts count up.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CountUp,
	EmptyState,
	ErrorState,
	HealthRing,
	Icon,
	PageHeader,
	Reveal,
	ScanProgress,
	Section,
	Select,
	SeverityBadge,
	SkeletonCard,
	StatusBadge,
	Toggle,
	useToast,
} from '../../components';
import {
	api,
	useApi,
	useScanRunner,
	setParams,
	formatNumber,
	formatDuration,
} from '../../app';
import {
	CATEGORIES,
	CATEGORY_MAP,
	SEVERITIES,
	SNAPSHOT_TYPES,
	SNAPSHOT_TYPE_MODULES,
} from '../../app/labels';
import { useRoute } from '../../app/router';

const ALL = CATEGORIES.map( ( c ) => c.slug );

function typeForSelection( selected ) {
	const sorted = [ ...selected ].sort().join( ',' );
	for ( const t of Object.keys( SNAPSHOT_TYPE_MODULES ) ) {
		if ( [ ...SNAPSHOT_TYPE_MODULES[ t ] ].sort().join( ',' ) === sorted ) {
			return t;
		}
	}
	return 'custom';
}

function Summary( { progress, onAgain } ) {
	const snap = progress.snapshot || {};
	const sync = progress.sync || {};
	const counts = snap.counts || {};
	const checks = snap.checks || {};
	const cancelled = progress.status === 'cancelled';
	const failed = progress.status === 'failed';
	return (
		<Card
			className={
				'hlx-scan-summary hlx-fade-in' +
				( ! cancelled && ! failed ? ' is-complete' : '' )
			}
		>
			<div className="hlx-scan-summary__grid">
				<div className="hlx-scan-summary__ring">
					{ snap.score !== undefined && snap.score !== null ? (
						<HealthRing
							score={ snap.score }
							status={ snap.overall_status }
							size={ 148 }
							stroke={ 12 }
						/>
					) : (
						<span className="hlx-scan-summary__icon">
							<Icon
								name={
									cancelled
										? 'stop'
										: failed
											? 'x-circle'
											: 'check-circle'
								}
								size={ 40 }
							/>
						</span>
					) }
				</div>
				<div className="hlx-scan-summary__body">
					<div className="hlx-scan-summary__title">
						<h2>
							{ cancelled
								? __( 'Scan cancelled', 'helix' )
								: failed
									? __( 'Scan failed', 'helix' )
									: __( 'Scan complete', 'helix' ) }
						</h2>
						{ snap.number ? (
							<code className="hlx-issue-number">
								{ snap.number }
							</code>
						) : null }
						<StatusBadge
							status={ progress.status || 'complete' }
							type="scan"
							size="sm"
						/>
					</div>
					<p className="hlx-muted">
						{ sprintf(
							/* translators: 1: checks done, 2: failed, 3: skipped */
							__(
								'%1$s checks run · %2$s failed · %3$s skipped',
								'helix'
							),
							formatNumber( progress.done || 0 ),
							formatNumber( progress.failed || 0 ),
							formatNumber( progress.skipped || 0 )
						) }
						{ snap.duration_ms
							? ' · ' + formatDuration( snap.duration_ms )
							: '' }
					</p>
					{ progress.sync ? (
						<Reveal
							as="ul"
							stagger={ 70 }
							delay={ 200 }
							className="hlx-sync"
						>
							<li className="hlx-sync__item hlx-sync__item--new">
								<span className="hlx-sync__num">
									<CountUp value={ sync.new || 0 } />
								</span>
								<span>
									{ __( 'new issues', 'helix' ) }
								</span>
							</li>
							<li className="hlx-sync__item hlx-sync__item--reopened">
								<span className="hlx-sync__num">
									<CountUp value={ sync.reopened || 0 } />
								</span>
								<span>{ __( 'reopened', 'helix' ) }</span>
							</li>
							<li className="hlx-sync__item hlx-sync__item--resolved">
								<span className="hlx-sync__num">
									<CountUp value={ sync.resolved || 0 } />
								</span>
								<span>{ __( 'resolved', 'helix' ) }</span>
							</li>
							<li className="hlx-sync__item hlx-sync__item--open">
								<span className="hlx-sync__num">
									<CountUp value={ sync.open || 0 } />
								</span>
								<span>
									{ __( 'open in total', 'helix' ) }
								</span>
							</li>
						</Reveal>
					) : null }
					{ Object.keys( counts ).length ? (
						<div className="hlx-scan-summary__sev">
							{ SEVERITIES.map( ( s ) => (
								<span key={ s.value } className="hlx-mini-sev">
									<SeverityBadge
										severity={ s.value }
										size="sm"
									/>
									<CountUp value={ counts[ s.value ] || 0 } />
								</span>
							) ) }
						</div>
					) : null }
					{ checks.total ? (
						<p className="hlx-muted hlx-scan-summary__checks">
							{ sprintf(
								/* translators: 1: passed, 2: warnings, 3: failed, 4: skipped/na */
								__(
									'Checks: %1$d passed, %2$d warnings, %3$d failed, %4$d skipped or not applicable',
									'helix'
								),
								checks.pass || 0,
								checks.warn || 0,
								( checks.fail || 0 ) + ( checks.error || 0 ),
								( checks.skip || 0 ) + ( checks.na || 0 )
							) }
						</p>
					) : null }
					<div className="hlx-scan-summary__actions">
						<Button variant="primary" icon="bug" to="issues">
							{ __( 'View issues', 'helix' ) }
						</Button>
						{ snap.id || progress.snapshot_id ? (
							<Button
								variant="secondary"
								icon="layers"
								to="snapshots"
								params={ {
									snapshot: snap.id || progress.snapshot_id,
								} }
							>
								{ __( 'Open snapshot', 'helix' ) }
							</Button>
						) : null }
						<Button variant="ghost" icon="heart" to="dashboard">
							{ __( 'Overview', 'helix' ) }
						</Button>
						<Button
							variant="ghost"
							icon="refresh"
							onClick={ onAgain }
						>
							{ __( 'New scan', 'helix' ) }
						</Button>
					</div>
				</div>
			</div>
		</Card>
	);
}

export default function RunDiagnostics() {
	const toast = useToast();
	const route = useRoute();
	const overview = useApi( () => api.getOverview(), [] );
	const modulesApi = useApi( () => api.getModules(), [] );
	const [ type, setType ] = useState( 'full' );
	const [ selected, setSelected ] = useState( ALL );
	const [ finished, setFinished ] = useState( null );
	const autostarted = useRef( false );
	const resumed = useRef( false );

	const runner = useScanRunner( {
		onFinish: ( p ) => {
			setFinished( p );
			if ( p.status === 'cancelled' ) {
				toast.info( __( 'Scan cancelled.', 'helix' ) );
			} else if ( p.status === 'failed' ) {
				toast.error( __( 'The scan failed.', 'helix' ) );
			} else {
				toast.success(
					__( 'Scan complete. Snapshot saved.', 'helix' ),
					{ title: p.snapshot && p.snapshot.number }
				);
			}
		},
	} );

	const modules = useMemo( () => {
		const list = Array.isArray( modulesApi.data )
			? modulesApi.data
			: ( modulesApi.data && modulesApi.data.items ) || [];
		if ( list.length ) {
			return list.map( ( m ) => ( {
				...m,
				icon: ( CATEGORY_MAP[ m.slug ] || {} ).icon,
			} ) );
		}
		return CATEGORIES.map( ( c ) => ( {
			slug: c.slug,
			label: c.label,
			icon: c.icon,
			checks: null,
			missing: modulesApi.data ? true : false,
		} ) );
	}, [ modulesApi.data ] );

	const available = useMemo( () => {
		if ( ! modulesApi.data ) {
			return null;
		}
		const list = Array.isArray( modulesApi.data )
			? modulesApi.data
			: modulesApi.data.items || [];
		return list.map( ( m ) => m.slug );
	}, [ modulesApi.data ] );

	// Preselect from ?modules= / ?type=.
	useEffect( () => {
		const p = route.params || {};
		if ( p.modules ) {
			const list = String( p.modules )
				.split( ',' )
				.filter( ( s ) => CATEGORY_MAP[ s ] );
			if ( list.length ) {
				setSelected( list );
				setType( typeForSelection( list ) );
			}
		} else if ( p.type && SNAPSHOT_TYPE_MODULES[ p.type ] ) {
			setType( p.type );
			setSelected( SNAPSHOT_TYPE_MODULES[ p.type ] );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// Resume a running scan after reload.
	useEffect( () => {
		const rs = overview.data && overview.data.running_scan;
		if (
			rs &&
			! resumed.current &&
			! runner.progress &&
			! runner.starting
		) {
			resumed.current = true;
			runner.resume( rs );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ overview.data ] );

	const effectiveSelection = available
		? selected.filter( ( s ) => available.includes( s ) )
		: selected;

	const start = ( mods, t ) => {
		setFinished( null );
		const list = mods || effectiveSelection;
		if ( ! list.length ) {
			toast.warning(
				__( 'Select at least one category.', 'helix' )
			);
			return;
		}
		const allSelected =
			ALL.every( ( s ) => list.includes( s ) ) ||
			( available &&
				available.length &&
				available.every( ( s ) => list.includes( s ) ) );
		runner.start(
			allSelected && ( t || type ) === 'full' ? 'all' : list,
			t || type
		);
	};

	// Auto-start from the dashboard's "Run full scan" (?start=full), once.
	useEffect( () => {
		if ( autostarted.current || ! overview.data ) {
			return;
		}
		const p = route.params || {};
		if ( p.start ) {
			autostarted.current = true;
			setParams( { start: undefined }, { replace: true } );
			if ( ! overview.data.running_scan ) {
				const t = SNAPSHOT_TYPE_MODULES[ p.start ] ? p.start : 'full';
				setType( t );
				setSelected( SNAPSHOT_TYPE_MODULES[ t ] );
				start( t === 'full' ? ALL : SNAPSHOT_TYPE_MODULES[ t ], t );
			}
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ overview.data ] );

	const onType = ( t ) => {
		setType( t );
		if ( SNAPSHOT_TYPE_MODULES[ t ] ) {
			setSelected( SNAPSHOT_TYPE_MODULES[ t ] );
		}
	};
	const toggle = ( slug, on ) => {
		setSelected( ( prev ) => {
			const next = on
				? Array.from( new Set( [ ...prev, slug ] ) )
				: prev.filter( ( s ) => s !== slug );
			setType( typeForSelection( next ) );
			return next;
		} );
	};

	const busy =
		runner.running ||
		runner.starting ||
		( runner.progress &&
			runner.progress.status === 'running' &&
			! runner.error );
	const totalChecks = modules.reduce(
		( sum, m ) =>
			sum +
			( effectiveSelection.includes( m.slug ) && Array.isArray( m.checks )
				? m.checks.length
				: 0 ),
		0
	);

	return (
		<div className="hlx-page hlx-run hlx-stack hlx-stack--lg">
			<PageHeader
				icon="scan"
				eyebrow={ __( 'Diagnostics', 'helix' ) }
				title={ __( 'Run diagnostics', 'helix' ) }
				description={ __(
					'Scans are read-only and run in short, resumable batches. You can leave this page; a running scan continues when you come back.',
					'helix'
				) }
				actions={
					! busy ? (
						<Button
							variant="primary"
							size="lg"
							icon="play"
							onClick={ () => start( available || ALL, 'full' ) }
							loading={ runner.starting }
							disabled={ !! available && ! available.length }
						>
							{ __( 'Run full scan', 'helix' ) }
						</Button>
					) : null
				}
			/>

			{ runner.progress || runner.error ? (
				<Card
					className="hlx-fade-in"
					aria-busy={ busy ? 'true' : 'false' }
				>
					<ScanProgress
						runner={ runner }
						onCancel={ runner.cancel }
					/>
				</Card>
			) : null }

			{ finished && ! busy ? (
				<Summary
					progress={ finished }
					onAgain={ () => {
						setFinished( null );
						runner.reset();
					} }
				/>
			) : null }

			{ ! busy && ! finished ? (
				<Section
					title={ __( 'What to scan', 'helix' ) }
					description={ __(
						'Pick a snapshot type or choose categories yourself. Each category runs independently.',
						'helix'
					) }
				>
					<Card>
						<div className="hlx-run__controls">
							<Select
								label={ __( 'Snapshot type', 'helix' ) }
								value={ type }
								onChange={ onType }
								options={ SNAPSHOT_TYPES }
							/>
							<div className="hlx-run__quick">
								<Button
									size="sm"
									variant="ghost"
									icon="check"
									onClick={ () => {
										setSelected( ALL );
										setType( 'full' );
									} }
								>
									{ __( 'Select all', 'helix' ) }
								</Button>
								<Button
									size="sm"
									variant="ghost"
									icon="x"
									onClick={ () => {
										setSelected( [] );
										setType( 'custom' );
									} }
								>
									{ __( 'Clear', 'helix' ) }
								</Button>
							</div>
							<div className="hlx-run__start">
								<span className="hlx-muted">
									{ sprintf(
										/* translators: %d: number of categories */
										_n(
											'%d category selected',
											'%d categories selected',
											effectiveSelection.length,
											'helix'
										),
										effectiveSelection.length
									) }
									{ totalChecks
										? ' · ' +
											sprintf(
												/* translators: %d: number of checks */
												_n(
													'%d check',
													'%d checks',
													totalChecks,
													'helix'
												),
												totalChecks
											)
										: '' }
								</span>
								<Button
									variant="primary"
									icon="play"
									onClick={ () => start() }
									disabled={ ! effectiveSelection.length }
									loading={ runner.starting }
								>
									{ type === 'full'
										? __( 'Start full scan', 'helix' )
										: __( 'Start scan', 'helix' ) }
								</Button>
							</div>
						</div>
					</Card>

					{ available && ! available.length ? (
						<div className="hlx-notice hlx-notice--warning">
							<Icon name="alert-triangle" size={ 18 } />
							<span>
								{ __(
									'No diagnostic modules are installed in this build yet, so there is nothing to scan.',
									'helix'
								) }
							</span>
						</div>
					) : null }

					{ modulesApi.error && ! modulesApi.data ? (
						<Card>
							<ErrorState
								error={ modulesApi.error }
								onRetry={ modulesApi.refetch }
								compact
							/>
						</Card>
					) : null }

					{ modulesApi.loading && ! modulesApi.data ? (
						<div className="hlx-grid hlx-grid--4">
							{ Array.from( { length: 8 } ).map( ( _, i ) => (
								<SkeletonCard key={ i } lines={ 2 } />
							) ) }
						</div>
					) : (
						<Reveal stagger={ 35 } className="hlx-grid hlx-grid--4">
							{ modules.map( ( m, i ) => {
								const on = selected.includes( m.slug );
								const missing =
									available && ! available.includes( m.slug );
								return (
									<Card
										key={ m.slug }
										className={
											'hlx-module-card' +
											( on && ! missing
												? ' is-selected'
												: '' ) +
											( missing ? ' is-missing' : '' )
										}
										style={ { '--hlx-i': i } }
									>
										<div className="hlx-module-card__top">
											<span className="hlx-module-card__icon">
												<Icon
													name={ m.icon || 'grid' }
													size={ 20 }
												/>
											</span>
											<Toggle
												label={ sprintf(
													/* translators: %s: category name */
													__(
														'Include %s',
														'helix'
													),
													m.label
												) }
												hideLabel
												checked={ on && ! missing }
												disabled={ !! missing }
												onChange={ ( v ) =>
													toggle( m.slug, v )
												}
											/>
										</div>
										<h3 className="hlx-module-card__title">
											{ m.label }
										</h3>
										{ m.description ? (
											<p className="hlx-module-card__desc">
												{ m.description }
											</p>
										) : null }
										<p className="hlx-module-card__meta">
											{ missing
												? __(
														'Not available in this build yet',
														'helix'
													)
												: Array.isArray( m.checks )
													? sprintf(
															/* translators: %d: number of checks */
															_n(
																'%d check',
																'%d checks',
																m.checks.length,
																'helix'
															),
															m.checks.length
														)
													: '' }
										</p>
									</Card>
								);
							} ) }
						</Reveal>
					) }
				</Section>
			) : null }

			{ overview.error && ! overview.data ? (
				<Card>
					<EmptyState
						compact
						illustration="error"
						title={ __(
							'Could not check for a running scan',
							'helix'
						) }
						description={ __(
							'You can still start a scan. If one is already running, the server will tell you.',
							'helix'
						) }
					/>
				</Card>
			) : null }
		</div>
	);
}
