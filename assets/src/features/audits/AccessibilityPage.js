/**
 * Accessibility: choose pages, run axe-core in a hidden same-origin frame one
 * page at a time, then review failing rules and pages.
 */
import {
	useEffect,
	useMemo,
	useRef,
	useState,
	useCallback,
} from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	DataTable,
	FilterBar,
	useUrlFilters,
	StatCard,
	StackedBar,
	TrendChart,
	Tabs,
	Checkbox,
	Input,
	Tag,
	Callout,
	EmptyState,
	ErrorState,
	ProgressBar,
	RelativeTime,
	Skeleton,
	SkeletonCard,
	LiveRegion,
	SegmentedControl,
} from '../../components';
import { useApi, setParams } from '../../app';
import { useShell } from '../../app/shell';
import auditsApi from './api';
import { auditPage } from './runner';
import {
	IMPACTS,
	IMPACT_LABELS,
	ImpactTag,
	shortUrl,
	pct,
	SOURCE_LABELS,
	isAuditableUrl,
} from './shared';
import { RuleDetail, A11yPageDetail } from './A11yDetail';

const MAX_PAGES = 50;
const PER_PAGE = 25;

function defaultSelection( targets ) {
	const pick = targets
		.filter( ( t ) => t.source === 'home' || t.source === 'menu' )
		.slice( 0, 12 )
		.map( ( t ) => t.url );
	return pick.length ? pick : targets.slice( 0, 5 ).map( ( t ) => t.url );
}

/* ------------------------------------------------------------------ picker */

function TargetPicker( {
	targets,
	loading,
	error,
	onRetry,
	selected,
	setSelected,
	home,
	disabled,
} ) {
	const [ custom, setCustom ] = useState( '' );
	const [ customError, setCustomError ] = useState( '' );
	const [ extra, setExtra ] = useState( [] );
	const all = useMemo( () => targets.concat( extra ), [ targets, extra ] );
	const toggle = ( url, on ) =>
		setSelected( ( cur ) =>
			on
				? cur.concat( url ).slice( 0, MAX_PAGES )
				: cur.filter( ( u ) => u !== url )
		);
	const addCustom = ( e ) => {
		if ( e ) {
			e.preventDefault();
		}
		let url = custom.trim();
		if ( url && url.charAt( 0 ) === '/' ) {
			url = home.replace( /\/+$/, '' ) + url;
		}
		if ( ! isAuditableUrl( url, home ) ) {
			setCustomError(
				__(
					'Enter a front-end address on this site, for example /contact/.',
					'helix'
				)
			);
			return;
		}
		if ( ! all.some( ( t ) => t.url === url ) ) {
			setExtra( ( x ) =>
				x.concat( {
					url,
					label: shortUrl( url, home ),
					source: 'custom',
				} )
			);
		}
		setSelected( ( cur ) =>
			cur.includes( url ) ? cur : cur.concat( url ).slice( 0, MAX_PAGES )
		);
		setCustom( '' );
		setCustomError( '' );
	};

	if ( loading && ! targets.length ) {
		return <Skeleton lines={ 6 } />;
	}
	if ( error ) {
		return <ErrorState compact error={ error } onRetry={ onRetry } />;
	}
	const allOn =
		all.length > 0 && all.every( ( t ) => selected.includes( t.url ) );
	const someOn = selected.length > 0 && ! allOn;
	return (
		<div className="hlx-f-audits__picker">
			<div className="hlx-f-audits__picker-head">
				<Checkbox
					label={ sprintf(
						/* translators: 1: selected, 2: available */
						__( '%1$d of %2$d pages selected', 'helix' ),
						selected.length,
						all.length
					) }
					checked={ allOn }
					indeterminate={ someOn }
					disabled={ disabled }
					onChange={ ( on ) =>
						setSelected(
							on
								? all
										.slice( 0, MAX_PAGES )
										.map( ( t ) => t.url )
								: []
						)
					}
				/>
			</div>
			<ul
				className="hlx-f-audits__targets"
				aria-label={ __( 'Pages to audit', 'helix' ) }
			>
				{ all.map( ( t ) => (
					<li key={ t.url } className="hlx-f-audits__target">
						<Checkbox
							label={ t.label || shortUrl( t.url, home ) }
							checked={ selected.includes( t.url ) }
							disabled={ disabled }
							onChange={ ( on ) => toggle( t.url, on ) }
						/>
						<span
							className="hlx-f-audits__target-url"
							title={ t.url }
						>
							{ shortUrl( t.url, home ) }
						</span>
						<Tag>{ SOURCE_LABELS[ t.source ] || t.source }</Tag>
					</li>
				) ) }
			</ul>
			<form className="hlx-f-audits__custom" onSubmit={ addCustom }>
				<Input
					label={ __( 'Add a page by address', 'helix' ) }
					value={ custom }
					onChange={ ( v ) => {
						setCustom( v );
						setCustomError( '' );
					} }
					placeholder="/contact/"
					error={ customError }
					disabled={ disabled }
				/>
				<Button
					type="submit"
					icon="plus"
					disabled={ disabled || ! custom.trim() }
				>
					{ __( 'Add', 'helix' ) }
				</Button>
			</form>
		</div>
	);
}

/* ------------------------------------------------------------------ page */

export default function AccessibilityPage() {
	const shell = useShell();
	const [ values, setValues, clear ] = useUrlFilters( [
		'impact',
		'rule',
		'view',
		'paged',
	] );
	const overview = useApi( () => auditsApi.overview(), [] );
	const targetsReq = useApi( () => auditsApi.a11yTargets(), [] );
	const targets = useMemo(
		() => ( targetsReq.data && targetsReq.data.items ) || [],
		[ targetsReq.data ]
	);
	const [ selected, setSelected ] = useState( null );
	const [ run, setRun ] = useState( null ); // { id, total, done, current, failed }
	const [ showPicker, setShowPicker ] = useState( false );
	const [ viewport, setViewport ] = useState( 'desktop' );
	const [ announce, setAnnounce ] = useState( '' );
	const [ sort, setSort ] = useState( { key: 'violations', order: 'desc' } );
	const cancelRef = useRef( false );
	const frameHost = useRef( null );

	const data = overview.data || null;
	const a11y = ( data && data.a11y ) || {};
	const latest = a11y.latest || null;
	const active = a11y.active || null;
	const home =
		( data && data.home_url ) || ( window.helixData || {} ).siteUrl || '';
	const totals =
		( latest && latest.summary && latest.summary.totals ) || null;
	const rules = ( latest && latest.summary && latest.summary.rules ) || [];
	const view = values.view === 'pages' ? 'pages' : 'rules';
	const page = Math.max( 1, parseInt( values.paged, 10 ) || 1 );

	useEffect( () => {
		shell.setPageTitle( __( 'Accessibility', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if ( selected === null && targets.length ) {
			setSelected( defaultSelection( targets ) );
		}
	}, [ targets, selected ] );

	useEffect(
		() => () => {
			cancelRef.current = true;
		},
		[]
	);

	const pagesReq = useApi(
		() =>
			latest
				? auditsApi.a11yPages( {
						run: latest.id,
						page,
						per_page: PER_PAGE,
						orderby: sort.key,
						order: sort.order,
						search: values.q,
						impact: values.impact,
						rule: values.rule,
					} )
				: Promise.resolve( null ),
		[
			latest && latest.id,
			page,
			sort.key,
			sort.order,
			values.q,
			values.impact,
			values.rule,
		]
	);

	const drive = useCallback(
		async ( runId, urls, total, doneStart, vp ) => {
			const settleMs =
				data && data.settings && data.settings.a11y_settle_ms >= 0
					? data.settings.a11y_settle_ms
					: 1500;
			cancelRef.current = false;
			let done = doneStart;
			let failed = 0;
			setRun( {
				id: runId,
				total,
				done,
				current: urls[ 0 ] || '',
				failed,
			} );
			for ( let i = 0; i < urls.length; i++ ) {
				if ( cancelRef.current ) {
					break;
				}
				const url = urls[ i ];
				setRun( ( r ) => ( r ? { ...r, current: url } : r ) );
				setAnnounce(
					sprintf(
						/* translators: 1: page number, 2: total, 3: path */
						__( 'Auditing page %1$d of %2$d: %3$s', 'helix' ),
						done + 1,
						total,
						shortUrl( url, home )
					)
				);
				const res = await auditPage( url, {
					axeUrl: data.axe_url,
					settleMs,
					host: frameHost.current || document.body,
					width: vp === 'mobile' ? 390 : 1280,
				} );
				if ( res.error ) {
					failed++;
				}
				try {
					await auditsApi.a11ySave( runId, { url, ...res } );
				} catch ( e ) {
					if ( e && e.code === 'helix_a11y_closed' ) {
						break;
					}
					failed++;
				}
				done++;
				setRun( ( r ) => ( r ? { ...r, done, failed } : r ) );
			}
			try {
				await auditsApi.a11yFinish( runId );
			} catch {
				// Already finished by the last page: nothing to do.
			}
			const stopped = cancelRef.current;
			setRun( null );
			setShowPicker( false );
			setAnnounce( __( 'Accessibility audit finished.', 'helix' ) );
			if ( stopped ) {
				shell.toast.info(
					__(
						'Audit stopped. Results for the pages already checked were kept.',
						'helix'
					)
				);
			} else {
				shell.toast.success(
					failed
						? sprintf(
								/* translators: %d: failed pages */
								_n(
									'Audit finished. %d page could not be checked.',
									'Audit finished. %d pages could not be checked.',
									failed,
									'helix'
								),
								failed
							)
						: __( 'Audit finished.', 'helix' )
				);
			}
			setValues( { paged: undefined } );
			overview.refetch();
			pagesReq.refetch();
			shell.bus.emit( 'refresh:/rating' );
		},
		[ data, home ] // eslint-disable-line react-hooks/exhaustive-deps
	);

	const start = async () => {
		const urls = ( selected || [] ).slice( 0, MAX_PAGES );
		if ( ! urls.length || ! data ) {
			return;
		}
		try {
			const r = await auditsApi.a11yStart( urls, viewport );
			drive( r.id, r.queue, r.total, 0, viewport );
		} catch ( e ) {
			shell.toast.error(
				( e && e.message ) ||
					__( 'Could not start the audit.', 'helix' )
			);
		}
	};

	const resume = async () => {
		try {
			const r = await auditsApi.a11yRun( active.id );
			const doneSet = new Set( r.completed || [] );
			const rest = ( r.queue || [] ).filter(
				( u ) => ! doneSet.has( u )
			);
			drive(
				r.id,
				rest,
				r.total,
				r.total - rest.length,
				r.summary && r.summary.viewport
			);
		} catch ( e ) {
			shell.toast.error(
				( e && e.message ) ||
					__( 'Could not resume the audit.', 'helix' )
			);
		}
	};

	const discard = async () => {
		try {
			await auditsApi.a11yFinish( active.id );
			overview.refetch();
		} catch ( e ) {
			shell.toast.error(
				( e && e.message ) ||
					__( 'Could not close the audit.', 'helix' )
			);
		}
	};

	const openRule = ( rule ) =>
		shell.openDrawer( {
			title: ( rule.advice && rule.advice.title ) || rule.help || rule.id,
			subtitle: rule.id,
			width: 600,
			content: (
				<RuleDetail
					rule={ rule }
					onShowPages={ () => {
						shell.closeDrawer();
						setValues( {
							view: 'pages',
							rule: rule.id,
							paged: undefined,
						} );
					} }
				/>
			),
		} );

	const openPage = ( row ) =>
		shell.openDrawer( {
			title: row.title || shortUrl( row.url, home ),
			subtitle: shortUrl( row.url, home ),
			width: 680,
			content: <A11yPageDetail id={ row.id } home={ home } />,
		} );

	const running = !! run;
	const interrupted = ! running && active && active.status === 'running';
	const pickerOpen =
		running || showPicker || ( ! latest && ! overview.loading );

	/* ---------------------------------------------------------------- header */
	const header = (
		<PageHeader
			title={ __( 'Accessibility', 'helix' ) }
			description={ __(
				'Automated WCAG 2.2 checks with axe-core, run from this browser tab on pages you choose. Automated rules find roughly a third of barriers; keyboard and screen reader testing is still needed.',
				'helix'
			) }
			actions={
				running ? (
					<Button
						variant="secondary"
						icon="stop"
						onClick={ () => {
							cancelRef.current = true;
						} }
					>
						{ __( 'Stop audit', 'helix' ) }
					</Button>
				) : (
					<Button
						variant={ pickerOpen ? 'secondary' : 'primary' }
						icon="accessibility"
						onClick={ () => setShowPicker( ( s ) => ! s ) }
						disabled={ ! data }
					>
						{ pickerOpen && latest
							? __( 'Hide page picker', 'helix' )
							: __( 'New audit', 'helix' ) }
					</Button>
				)
			}
		/>
	);

	if ( overview.error && ! data ) {
		return (
			<div className="hlx-f-audits">
				{ header }
				<Card>
					<ErrorState
						error={ overview.error }
						onRetry={ overview.refetch }
					/>
				</Card>
			</div>
		);
	}

	const trend = ( a11y.trend || [] ).map( ( t ) => ( {
		label: t.finished_at
			? new Date( t.finished_at ).toLocaleDateString()
			: '#' + t.id,
		date: t.finished_at,
		value: ( t.totals.critical || 0 ) + ( t.totals.serious || 0 ),
	} ) );
	const trendMax = Math.max( 4, ...trend.map( ( t ) => t.value ) );
	const step = Math.max( 1, Math.ceil( trendMax / 4 ) );

	const pagesData = pagesReq.data || { items: [], total: 0 };
	const ruleOptions = rules.map( ( r ) => ( {
		value: r.id,
		label: ( r.advice && r.advice.title ) || r.id,
		count: r.pages,
	} ) );
	const filters = [
		{
			key: 'impact',
			label: __( 'Impact', 'helix' ),
			options: IMPACTS.map( ( i ) => ( {
				value: i,
				label: IMPACT_LABELS[ i ],
				count: totals ? totals[ i ] : undefined,
			} ) ),
		},
		{ key: 'rule', label: __( 'Rule', 'helix' ), options: ruleOptions },
	];

	return (
		<div className="hlx-f-audits">
			{ header }
			<LiveRegion message={ announce } />
			<div
				ref={ frameHost }
				className="hlx-f-audits__frame-host"
				aria-hidden="true"
			/>

			{ interrupted ? (
				<Callout
					tone="warning"
					title={ __(
						'An audit stopped before it finished',
						'helix'
					) }
					action={
						<div className="hlx-f-audits__row-actions">
							<Button
								size="sm"
								variant="primary"
								onClick={ resume }
							>
								{ __( 'Resume', 'helix' ) }
							</Button>
							<Button
								size="sm"
								variant="ghost"
								onClick={ discard }
							>
								{ __( 'Keep partial results', 'helix' ) }
							</Button>
						</div>
					}
				>
					{ sprintf(
						/* translators: 1: done, 2: total */
						__(
							'%1$d of %2$d pages were checked before the tab was closed.',
							'helix'
						),
						active.done,
						active.total
					) }
				</Callout>
			) : null }

			{ running ? (
				<Card className="hlx-f-audits__progress">
					<CardHeader
						title={ __( 'Auditing pages', 'helix' ) }
						subtitle={ __(
							'Keep this tab open. Each page loads off-screen, settles for a moment, then axe-core checks it.',
							'helix'
						) }
					/>
					<ProgressBar
						value={ run.done }
						max={ run.total }
						active
						label={ sprintf(
							/* translators: 1: done, 2: total */
							__( '%1$d of %2$d pages', 'helix' ),
							run.done,
							run.total
						) }
						showValue
					/>
					<p className="hlx-f-audits__current">
						<span className="hlx-f-audits__muted">
							{ __( 'Now:', 'helix' ) }
						</span>{ ' ' }
						<code>{ shortUrl( run.current, home ) }</code>
						{ run.failed ? (
							<Tag tone="warning">
								{ sprintf(
									/* translators: %d: failed pages */
									_n(
										'%d failed',
										'%d failed',
										run.failed,
										'helix'
									),
									run.failed
								) }
							</Tag>
						) : null }
					</p>
				</Card>
			) : null }

			{ pickerOpen && ! running ? (
				<Card>
					<CardHeader
						title={ __( 'Pages to audit', 'helix' ) }
						subtitle={ sprintf(
							/* translators: %d: max pages */
							__(
								'Home, menu pages and your latest posts are suggested. Up to %d pages per audit.',
								'helix'
							),
							MAX_PAGES
						) }
						actions={
							<div className="hlx-f-audits__row-actions">
								<SegmentedControl
									label={ __( 'Viewport', 'helix' ) }
									size="sm"
									value={ viewport }
									onChange={ setViewport }
									options={ [
										{
											value: 'desktop',
											label: __(
												'Desktop 1280',
												'helix'
											),
											icon: 'monitor',
										},
										{
											value: 'mobile',
											label: __( 'Phone 390', 'helix' ),
											icon: 'smartphone',
										},
									] }
								/>
								<Button
									variant="primary"
									icon="play"
									onClick={ start }
									disabled={
										! data || ! ( selected || [] ).length
									}
								>
									{ sprintf(
										/* translators: %d: pages */
										_n(
											'Audit %d page',
											'Audit %d pages',
											( selected || [] ).length,
											'helix'
										),
										( selected || [] ).length
									) }
								</Button>
							</div>
						}
					/>
					<TargetPicker
						targets={ targets }
						loading={ targetsReq.loading }
						error={ targetsReq.error }
						onRetry={ targetsReq.refetch }
						selected={ selected || [] }
						setSelected={ ( fn ) =>
							setSelected( ( cur ) =>
								typeof fn === 'function' ? fn( cur || [] ) : fn
							)
						}
						home={ home }
						disabled={ running }
					/>
				</Card>
			) : null }

			{ overview.loading && ! data ? (
				<div className="hlx-f-audits__stats">
					<SkeletonCard lines={ 2 } />
					<SkeletonCard lines={ 2 } />
					<SkeletonCard lines={ 2 } />
					<SkeletonCard lines={ 2 } />
				</div>
			) : null }

			{ data && ! latest && ! running ? (
				<Card>
					<EmptyState
						illustration="search"
						title={ __( 'No accessibility audit yet', 'helix' ) }
						description={ __(
							'Pick the pages above and start an audit. Results stay on this site; nothing is sent anywhere.',
							'helix'
						) }
						action={
							<Button
								variant="primary"
								icon="play"
								onClick={ start }
								disabled={ ! ( selected || [] ).length }
							>
								{ __( 'Start audit', 'helix' ) }
							</Button>
						}
					/>
				</Card>
			) : null }

			{ latest && totals ? (
				<>
					<div className="hlx-f-audits__stats">
						<StatCard
							label={ __( 'Pages audited', 'helix' ) }
							value={ totals.pages }
							icon="file-text"
							hint={
								totals.failed
									? sprintf(
											/* translators: %d: failed pages */
											_n(
												'%d could not be checked',
												'%d could not be checked',
												totals.failed,
												'helix'
											),
											totals.failed
										)
									: undefined
							}
						/>
						<StatCard
							label={ __( 'Critical + serious', 'helix' ) }
							value={ totals.critical + totals.serious }
							icon="alert-triangle"
							tone={
								totals.critical + totals.serious
									? 'danger'
									: 'success'
							}
							hint={ __(
								'Failing rules, counted per page',
								'helix'
							) }
						/>
						<StatCard
							label={ __( 'Affected elements', 'helix' ) }
							value={ totals.nodes }
							icon="target"
						/>
						<StatCard
							label={ __(
								'Pages without critical or serious',
								'helix'
							) }
							value={ pct(
								totals.clean,
								totals.pages - totals.failed
							) }
							suffix="%"
							icon="check-circle"
							tone="success"
						/>
					</div>

					<div className="hlx-f-audits__split">
						<Card>
							<CardHeader
								title={ __( 'Impact mix', 'helix' ) }
								subtitle={
									<span>
										{ __( 'Last audit', 'helix' ) }{ ' ' }
										<RelativeTime
											date={ latest.finished_at }
										/>
										{ ' · ' }
										{ latest.summary.viewport === 'mobile'
											? __( 'phone viewport', 'helix' )
											: __(
													'desktop viewport',
													'helix'
												) }
										{ latest.summary.partial
											? ' · ' +
												__( 'stopped early', 'helix' )
											: '' }
									</span>
								}
							/>
							<StackedBar
								label={ __(
									'Failing rules by impact',
									'helix'
								) }
								height={ 10 }
								segments={ IMPACTS.map( ( i ) => ( {
									key: i,
									label: IMPACT_LABELS[ i ],
									value: totals[ i ] || 0,
									tone: {
										critical: 'danger',
										serious: 'orange',
										moderate: 'warning',
										minor: 'neutral',
									}[ i ],
								} ) ) }
							/>
						</Card>
						<Card>
							<CardHeader
								title={ __( 'Trend', 'helix' ) }
								subtitle={ __(
									'Critical + serious per audit',
									'helix'
								) }
							/>
							{ trend.length > 1 ? (
								<TrendChart
									data={ trend }
									height={ 140 }
									min={ 0 }
									max={ step * 4 }
									yTicks={ [
										0,
										step,
										step * 2,
										step * 3,
										step * 4,
									] }
									valueLabel={ __(
										'Critical + serious',
										'helix'
									) }
									xLabel={ __( 'Audit', 'helix' ) }
									caption={ __(
										'Critical and serious accessibility issues per audit',
										'helix'
									) }
								/>
							) : (
								<p className="hlx-f-audits__muted">
									{ __(
										'The trend appears after the second audit.',
										'helix'
									) }
								</p>
							) }
						</Card>
					</div>

					<Card pad={ false }>
						<Tabs
							label={ __( 'Audit results', 'helix' ) }
							selected={ view }
							onSelect={ ( id ) =>
								setValues( {
									view: id === 'pages' ? 'pages' : undefined,
									paged: undefined,
								} )
							}
							tabs={ [
								{
									id: 'rules',
									label: __( 'Failing rules', 'helix' ),
									count: rules.length,
								},
								{
									id: 'pages',
									label: __( 'Pages', 'helix' ),
									count: totals.pages,
								},
							] }
						>
							{ view === 'rules' ? (
								<DataTable
									caption={ __(
										'Failing accessibility rules in the latest audit',
										'helix'
									) }
									rows={
										values.impact
											? rules.filter(
													( r ) =>
														r.impact ===
														values.impact
												)
											: rules
									}
									rowKey={ ( r ) => r.id }
									defaultSort={ {
										key: 'impact',
										order: 'asc',
									} }
									perPage={ 25 }
									maxHeight={ 560 }
									onRowClick={ openRule }
									rowLabel={ ( r ) =>
										( r.advice && r.advice.title ) || r.id
									}
									columns={ [
										{
											key: 'title',
											label: __( 'Rule', 'helix' ),
											primary: true,
											sortable: true,
											sortValue: ( r ) =>
												( r.advice &&
													r.advice.title ) ||
												r.id,
											render: ( r ) => (
												<span className="hlx-f-audits__rule">
													<span>
														{ ( r.advice &&
															r.advice.title ) ||
															r.help ||
															r.id }
													</span>
													<code className="hlx-f-audits__mono">
														{ r.id }
													</code>
												</span>
											),
										},
										{
											key: 'impact',
											label: __( 'Impact', 'helix' ),
											sortable: true,
											sortValue: ( r ) =>
												IMPACTS.indexOf( r.impact ),
											render: ( r ) => (
												<ImpactTag
													impact={ r.impact }
												/>
											),
										},
										{
											key: 'wcag',
											label: __( 'WCAG', 'helix' ),
											render: ( r ) =>
												r.wcag && r.wcag.length ? (
													<span className="hlx-f-audits__mono">
														{ r.wcag.join( ', ' ) }
													</span>
												) : (
													<span className="hlx-f-audits__muted">
														{ r.level === 'BP'
															? __(
																	'Best practice',
																	'helix'
																)
															: '–' }
													</span>
												),
										},
										{
											key: 'pages',
											label: __( 'Pages', 'helix' ),
											numeric: true,
											sortable: true,
										},
										{
											key: 'nodes',
											label: __( 'Elements', 'helix' ),
											numeric: true,
											sortable: true,
										},
									] }
									empty={
										<EmptyState
											compact
											illustration="success"
											title={ __(
												'No failing rules',
												'helix'
											) }
											description={ __(
												'axe-core found no violations on the audited pages. Try adding more pages, and test with a keyboard.',
												'helix'
											) }
											action={
												<Button
													onClick={ () =>
														setShowPicker( true )
													}
												>
													{ __(
														'Audit more pages',
														'helix'
													) }
												</Button>
											}
										/>
									}
								/>
							) : (
								<>
									<FilterBar
										filters={ filters }
										values={ values }
										onChange={ ( v ) =>
											setValues( {
												...v,
												paged: undefined,
											} )
										}
										onClear={ () => {
											clear();
											setValues( { view: 'pages' } );
										} }
										searchPlaceholder={ __(
											'Filter by address or title…',
											'helix'
										) }
										resultCount={ pagesData.total }
									/>
									{ pagesReq.error ? (
										<ErrorState
											compact
											error={ pagesReq.error }
											onRetry={ pagesReq.refetch }
										/>
									) : (
										<DataTable
											caption={ __(
												'Audited pages',
												'helix'
											) }
											loading={
												pagesReq.loading &&
												! pagesReq.data
											}
											rows={ pagesData.items }
											sort={ sort }
											onSort={ setSort }
											page={ page }
											perPage={ PER_PAGE }
											total={ pagesData.total }
											onPage={ ( p ) =>
												setParams( {
													paged:
														p > 1
															? String( p )
															: undefined,
												} )
											}
											onRowClick={ openPage }
											rowLabel={ ( r ) =>
												r.title || r.url
											}
											columns={ [
												{
													key: 'url',
													label: __(
														'Page',
														'helix'
													),
													primary: true,
													sortable: true,
													render: ( r ) => (
														<span className="hlx-f-audits__page">
															<span className="hlx-f-audits__page-title">
																{ r.title ||
																	shortUrl(
																		r.url,
																		home
																	) }
															</span>
															<span className="hlx-f-audits__page-url">
																{ shortUrl(
																	r.url,
																	home
																) }
															</span>
														</span>
													),
												},
												{
													key: 'violations',
													label: __(
														'Rules',
														'helix'
													),
													numeric: true,
													sortable: true,
													render: ( r ) =>
														r.status !== 'ok' ? (
															<Tag
																tone="warning"
																icon="alert-circle"
															>
																{ __(
																	'Not checked',
																	'helix'
																) }
															</Tag>
														) : (
															r.violations
														),
												},
												{
													key: 'critical',
													label: __(
														'Critical',
														'helix'
													),
													numeric: true,
													sortable: true,
												},
												{
													key: 'serious',
													label: __(
														'Serious',
														'helix'
													),
													numeric: true,
													sortable: true,
												},
												{
													key: 'nodes',
													label: __(
														'Elements',
														'helix'
													),
													numeric: true,
													sortable: true,
												},
												{
													key: 'scanned_at',
													label: __(
														'Checked',
														'helix'
													),
													sortable: true,
													render: ( r ) => (
														<RelativeTime
															date={
																r.scanned_at
															}
														/>
													),
												},
											] }
											empty={
												<EmptyState
													compact
													title={ __(
														'No pages match',
														'helix'
													) }
													description={ __(
														'Change or clear the filters.',
														'helix'
													) }
													action={
														<Button
															onClick={ () => {
																clear();
																setValues( {
																	view: 'pages',
																} );
															} }
														>
															{ __(
																'Clear filters',
																'helix'
															) }
														</Button>
													}
												/>
											}
										/>
									) }
								</>
							) }
						</Tabs>
					</Card>
				</>
			) : null }
		</div>
	);
}
