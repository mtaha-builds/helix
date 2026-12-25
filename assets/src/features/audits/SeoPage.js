/**
 * SEO: crawl own pages via loopback (home + sitemap, max 200), site checks,
 * issue summary and a server-paginated page table.
 */
import { useEffect, useRef, useState, useCallback } from '@wordpress/element';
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
	SeverityBadge,
	Tag,
	Callout,
	EmptyState,
	ErrorState,
	ProgressBar,
	RelativeTime,
	SkeletonCard,
	CheckStatusIcon,
	TrendChart,
	LiveRegion,
	Icon,
	SegmentedControl,
	Switch,
} from '../../components';
import { useApi, setParams } from '../../app';
import { useShell } from '../../app/shell';
import auditsApi from './api';
import { shortUrl, pct } from './shared';
import { SeoPageDetail, SeoIssueDetail } from './SeoDetail';

const PER_PAGE = 25;

function SiteChecks( { site, home } ) {
	if ( ! site ) {
		return null;
	}
	const robots = site.robots || {};
	const sitemap = site.sitemap || {};
	let robotsStatus = 'info';
	let robotsText = sprintf(
		/* translators: %d: HTTP status */
		__( 'Not served (HTTP %d)', 'helix' ),
		robots.status || 0
	);
	if ( robots.disallow_all ) {
		robotsStatus = 'fail';
		robotsText = __( 'Blocks all crawlers (Disallow: /)', 'helix' );
	} else if ( robots.status === 200 ) {
		robotsStatus = 'pass';
		robotsText =
			robots.sitemaps && robots.sitemaps.length
				? __( 'Reachable, lists a sitemap', 'helix' )
				: __( 'Reachable, no Sitemap line', 'helix' );
	} else if ( site.subdir ) {
		robotsText = __(
			'Site lives in a subfolder; robots.txt is only read at the domain root',
			'helix'
		);
	}
	let sitemapStatus = 'warn';
	if ( sitemap.url && sitemap.count ) {
		sitemapStatus = 'pass';
	}
	const rows = [
		{
			key: 'visibility',
			label: __( 'Search engine visibility', 'helix' ),
			status: site.blog_public ? 'pass' : 'fail',
			value: site.blog_public
				? __( 'Indexing allowed (Settings › Reading)', 'helix' )
				: __( '"Discourage search engines" is on', 'helix' ),
		},
		{
			key: 'robots',
			label: 'robots.txt',
			status: robotsStatus,
			value: robotsText,
		},
		{
			key: 'sitemap',
			label: __( 'XML sitemap', 'helix' ),
			status: sitemapStatus,
			value: sitemap.url ? (
				<span>
					<a
						href={ sitemap.url }
						target="_blank"
						rel="noopener noreferrer"
					>
						{ shortUrl( sitemap.url, home ) }
					</a>{ ' ' }
					{ sprintf(
						/* translators: %d: URLs */
						_n(
							'· %d URL read',
							'· %d URLs read',
							sitemap.count,
							'helix'
						),
						sitemap.count
					) }
				</span>
			) : (
				__( 'None found at the usual addresses', 'helix' )
			),
		},
	];
	return (
		<ul className="hlx-f-audits__checks">
			{ rows.map( ( r ) => (
				<li key={ r.key }>
					<CheckStatusIcon status={ r.status } withLabel={ false } />
					<span className="hlx-f-audits__check-label">
						{ r.label }
					</span>
					<span className="hlx-f-audits__check-value">
						{ r.value }
					</span>
				</li>
			) ) }
		</ul>
	);
}

export default function SeoPage() {
	const shell = useShell();
	const [ values, setValues, clear ] = useUrlFilters( [ 'issue', 'paged' ] );
	const overview = useApi( () => auditsApi.overview(), [] );
	const [ run, setRun ] = useState( null );
	const [ sort, setSort ] = useState( { key: 'issue_count', order: 'desc' } );
	const [ announce, setAnnounce ] = useState( '' );
	const [ limit, setLimit ] = useState( '200' );
	const stopRef = useRef( false );

	const data = overview.data || null;
	const seo = ( data && data.seo ) || {};
	const latest = seo.latest || null;
	const home = ( data && data.home_url ) || '';
	const totals =
		( latest && latest.summary && latest.summary.totals ) || null;
	const site = latest && latest.summary ? latest.summary.site : null;
	const issues = ( latest && latest.issues ) || [];
	const page = Math.max( 1, parseInt( values.paged, 10 ) || 1 );

	useEffect( () => {
		shell.setPageTitle( __( 'SEO', 'helix' ) );
		return () => {
			stopRef.current = true;
		};
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const pagesReq = useApi(
		() =>
			latest
				? auditsApi.seoPages( {
						run: latest.id,
						page,
						per_page: PER_PAGE,
						orderby: sort.key,
						order: sort.order,
						search: values.q,
						issue: values.issue,
					} )
				: Promise.resolve( null ),
		[
			latest && latest.id,
			page,
			sort.key,
			sort.order,
			values.q,
			values.issue,
		]
	);

	const drive = useCallback(
		async ( id ) => {
			stopRef.current = false;
			let current = null;
			try {
				current = await auditsApi.seoRun( id );
			} catch {
				current = { id, status: 'running', done: 0, total: 0 };
			}
			setRun( current );
			let errors = 0;
			while (
				! stopRef.current &&
				current &&
				( current.status === 'running' ||
					current.status === 'discovering' )
			) {
				try {
					const before = current.done;
					const phase = current.status;
					current = await auditsApi.seoStep( id );
					errors = 0;
					if ( current.done === before && current.status === phase ) {
						// Another worker (the background job) holds the lock: back off.
						await new Promise( ( r ) => setTimeout( r, 1500 ) );
					}
					setRun( current );
					setAnnounce(
						current.status === 'discovering'
							? __( 'Reading robots.txt and sitemaps…', 'helix' )
							: sprintf(
									/* translators: 1: done, 2: total */
									__( '%1$d of %2$d pages crawled', 'helix' ),
									current.done,
									current.total
								)
					);
				} catch {
					errors++;
					if ( errors >= 3 ) {
						shell.toast.error(
							__(
								'The crawl stopped responding. It continues in the background; reload later.',
								'helix'
							)
						);
						break;
					}
					await new Promise( ( r ) => setTimeout( r, 2000 ) );
				}
			}
			if ( stopRef.current ) {
				return;
			}
			setRun( null );
			if ( current && current.status === 'done' ) {
				shell.toast.success(
					sprintf(
						/* translators: %d: pages */
						_n(
							'Crawl finished: %d page.',
							'Crawl finished: %d pages.',
							current.total,
							'helix'
						),
						current.total
					)
				);
				setAnnounce( __( 'Crawl finished.', 'helix' ) );
				setParams( { paged: undefined } );
				shell.bus.emit( 'refresh:/rating' );
			}
			overview.refetch();
		},
		[] // eslint-disable-line react-hooks/exhaustive-deps
	);

	// Pick up a crawl that is already running (started elsewhere or before a reload).
	useEffect( () => {
		if ( seo.active && ! run ) {
			drive( seo.active.id );
		}
	}, [ seo.active && seo.active.id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const start = async () => {
		try {
			const r = await auditsApi.seoStart( parseInt( limit, 10 ) || 200 );
			drive( r.id );
		} catch ( e ) {
			shell.toast.error(
				( e && e.message ) ||
					__( 'Could not start the crawl.', 'helix' )
			);
		}
	};

	const toggleWeekly = async ( on ) => {
		try {
			await auditsApi.setWeekly( on );
			shell.toast.success(
				on
					? __( 'Weekly crawl turned on.', 'helix' )
					: __( 'Weekly crawl turned off.', 'helix' )
			);
			overview.refetch();
		} catch ( e ) {
			shell.toast.error(
				( e && e.message ) ||
					__( 'Could not save the setting.', 'helix' )
			);
		}
	};

	const cancel = async () => {
		if ( ! run ) {
			return;
		}
		stopRef.current = true;
		try {
			await auditsApi.seoCancel( run.id );
		} catch {
			// Ignore; the refetch shows the real state.
		}
		setRun( null );
		shell.toast.info(
			__(
				'Crawl cancelled. The previous results are still shown.',
				'helix'
			)
		);
		overview.refetch();
	};

	const openIssue = ( issue ) =>
		shell.openDrawer( {
			title: issue.title,
			subtitle: issue.code,
			width: 560,
			content: (
				<SeoIssueDetail
					issue={ issue }
					hint={ seo.plugin_hint }
					onShowPages={
						issue.pages
							? () => {
									shell.closeDrawer();
									setValues( { issue: issue.code } );
								}
							: null
					}
				/>
			),
		} );

	const openPage = ( row ) =>
		shell.openDrawer( {
			title: row.title || shortUrl( row.url, home ),
			subtitle: shortUrl( row.url, home ),
			width: 640,
			content: (
				<SeoPageDetail
					id={ row.id }
					home={ home }
					hint={ seo.plugin_hint }
				/>
			),
		} );

	const running = !! run;
	const header = (
		<PageHeader
			title={ __( 'SEO', 'helix' ) }
			description={ __(
				'Crawls up to 200 of your own pages the way an anonymous visitor sees them (home page plus your sitemap). Requests stay on this server; nothing is sent to outside services.',
				'helix'
			) }
			actions={
				running ? (
					<Button variant="secondary" icon="stop" onClick={ cancel }>
						{ __( 'Cancel crawl', 'helix' ) }
					</Button>
				) : (
					<div className="hlx-f-audits__row-actions">
						<span
							className="hlx-f-audits__muted"
							aria-hidden="true"
						>
							{ __( 'Pages', 'helix' ) }
						</span>
						<SegmentedControl
							label={ __( 'Pages to crawl', 'helix' ) }
							size="sm"
							value={ limit }
							onChange={ setLimit }
							options={ [
								{ value: '25', label: '25' },
								{ value: '100', label: '100' },
								{ value: '200', label: '200' },
							] }
						/>
						<Button
							variant="primary"
							icon="search"
							onClick={ start }
							disabled={ ! data }
						>
							{ latest
								? __( 'Crawl again', 'helix' )
								: __( 'Start crawl', 'helix' ) }
						</Button>
					</div>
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

	const issueOptions = issues
		.filter( ( i ) => i.pages > 0 )
		.map( ( i ) => ( { value: i.code, label: i.title, count: i.pages } ) );
	const pagesData = pagesReq.data || { items: [], total: 0 };
	const issueTitle = {};
	issues.forEach( ( i ) => ( issueTitle[ i.code ] = i.title ) );

	const trend = ( seo.trend || [] ).map( ( t ) => ( {
		label: t.finished_at
			? new Date( t.finished_at ).toLocaleDateString()
			: '#' + t.id,
		date: t.finished_at,
		value: t.totals.issues || 0,
	} ) );
	const trendMax = Math.max( 4, ...trend.map( ( t ) => t.value ) );
	const step = Math.max( 1, Math.ceil( trendMax / 4 ) );

	return (
		<div className="hlx-f-audits">
			{ header }
			<LiveRegion message={ announce } />

			{ data ? (
				<Callout
					tone="neutral"
					icon="info"
					title={
						seo.plugin && seo.plugin.name
							? sprintf(
									/* translators: %s: plugin */ __(
										'SEO plugin detected: %s',
										'helix'
									),
									seo.plugin.name
								)
							: __( 'No SEO plugin detected', 'helix' )
					}
				>
					{ seo.plugin_hint }
				</Callout>
			) : null }

			{ running ? (
				<Card className="hlx-f-audits__progress">
					<CardHeader
						title={
							run.status === 'discovering'
								? __( 'Finding pages', 'helix' )
								: __( 'Crawling', 'helix' )
						}
						subtitle={ __(
							'You can leave this page; the crawl continues in the background (slower).',
							'helix'
						) }
					/>
					<ProgressBar
						value={ run.done }
						max={ Math.max( 1, run.total ) }
						active
						showValue={ run.status !== 'discovering' }
						label={
							run.status === 'discovering'
								? __(
										'Reading robots.txt and sitemaps…',
										'helix'
									)
								: sprintf(
										/* translators: 1: done, 2: total */
										__( '%1$d of %2$d pages', 'helix' ),
										run.done,
										run.total
									)
						}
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
						title={ __( 'No crawl yet', 'helix' ) }
						description={ __(
							'Start a crawl to check titles, descriptions, headings, canonicals, indexing, structured data, redirects and broken pages. It takes about a minute per 30 pages.',
							'helix'
						) }
						action={
							<Button
								variant="primary"
								icon="search"
								onClick={ start }
							>
								{ __( 'Start crawl', 'helix' ) }
							</Button>
						}
					/>
				</Card>
			) : null }

			{ latest && totals ? (
				<>
					<div className="hlx-f-audits__stats">
						<StatCard
							label={ __( 'Pages crawled', 'helix' ) }
							value={ totals.pages }
							icon="file-search"
							hint={
								latest.summary.source === 'content'
									? __(
											'From recent content (no sitemap)',
											'helix'
										)
									: __( 'Home page + sitemap', 'helix' )
							}
						/>
						<StatCard
							label={ __( 'Pages with issues', 'helix' ) }
							value={ totals.with_issues }
							icon="alert-triangle"
							tone={ totals.with_issues ? 'warning' : 'success' }
							hint={ sprintf(
								/* translators: %d: percent */ __(
									'%d%% of crawled pages',
									'helix'
								),
								pct( totals.with_issues, totals.pages )
							) }
						/>
						<StatCard
							label={ __( 'Broken or failing', 'helix' ) }
							value={ totals.errors }
							icon="link-broken"
							tone={ totals.errors ? 'danger' : 'success' }
							hint={ __( '4xx, 5xx or no response', 'helix' ) }
						/>
						<StatCard
							label={ __( 'Average response (est.)', 'helix' ) }
							value={ totals.avg_ttfb }
							suffix=" ms"
							icon="timer"
							hint={ __(
								'Loopback time to first byte, uncached',
								'helix'
							) }
						/>
					</div>

					<div className="hlx-f-audits__split">
						<Card>
							<CardHeader
								title={ __( 'Site checks', 'helix' ) }
								subtitle={
									<span>
										{ __( 'Last crawl', 'helix' ) }{ ' ' }
										<RelativeTime
											date={ latest.finished_at }
										/>
									</span>
								}
							/>
							<SiteChecks site={ site } home={ home } />
							{ totals.img_total ? (
								<p className="hlx-f-audits__muted hlx-f-audits__note">
									{ sprintf(
										/* translators: 1: images without alt, 2: images */
										__(
											'%1$d of %2$d images have no alt attribute.',
											'helix'
										),
										totals.img_no_alt,
										totals.img_total
									) }
								</p>
							) : null }
							<div className="hlx-f-audits__weekly">
								<Switch
									label={ __(
										'Re-crawl weekly in the background',
										'helix'
									) }
									help={ __(
										'Off by default. Once a week WP-Cron runs a throttled crawl and alerts you about broken pages or a blocking robots.txt.',
										'helix'
									) }
									checked={
										!! (
											data.settings &&
											data.settings.seo_weekly
										)
									}
									onChange={ toggleWeekly }
								/>
							</div>
						</Card>
						<Card>
							<CardHeader
								title={ __( 'Trend', 'helix' ) }
								subtitle={ __(
									'Issues found per crawl',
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
									valueLabel={ __( 'Issues', 'helix' ) }
									xLabel={ __( 'Crawl', 'helix' ) }
									caption={ __(
										'SEO issues per crawl',
										'helix'
									) }
								/>
							) : (
								<p className="hlx-f-audits__muted">
									{ __(
										'The trend appears after the second crawl.',
										'helix'
									) }
								</p>
							) }
						</Card>
					</div>

					<Card>
						<CardHeader
							title={ __( 'Issues', 'helix' ) }
							subtitle={ __(
								'Grouped by type. Open one for the fix; site-wide checks have no page count.',
								'helix'
							) }
						/>
						<DataTable
							caption={ __(
								'SEO issues in the latest crawl',
								'helix'
							) }
							rows={ issues }
							rowKey={ ( r ) => r.code }
							perPage={ 20 }
							defaultSort={ { key: 'severity', order: 'asc' } }
							onRowClick={ openIssue }
							rowLabel={ ( r ) => r.title }
							columns={ [
								{
									key: 'title',
									label: __( 'Issue', 'helix' ),
									primary: true,
									sortable: true,
								},
								{
									key: 'severity',
									label: __( 'Severity', 'helix' ),
									sortable: true,
									sortValue: ( r ) =>
										[
											'critical',
											'high',
											'medium',
											'low',
											'info',
										].indexOf( r.severity ),
									render: ( r ) => (
										<SeverityBadge
											severity={ r.severity }
											size="sm"
										/>
									),
								},
								{
									key: 'scope',
									label: __( 'Scope', 'helix' ),
									render: ( r ) => (
										<Tag>
											{ r.scope === 'site'
												? __( 'Site', 'helix' )
												: __( 'Pages', 'helix' ) }
										</Tag>
									),
								},
								{
									key: 'pages',
									label: __( 'Pages', 'helix' ),
									numeric: true,
									sortable: true,
									render: ( r ) =>
										r.scope === 'site' ? '–' : r.pages,
								},
							] }
							empty={
								<EmptyState
									compact
									illustration="success"
									title={ __( 'No issues found', 'helix' ) }
									description={ __(
										'Every crawled page passed the on-page checks.',
										'helix'
									) }
								/>
							}
						/>
					</Card>

					<Card>
						<CardHeader title={ __( 'Pages', 'helix' ) } />
						<FilterBar
							filters={ [
								{
									key: 'issue',
									label: __( 'Issue', 'helix' ),
									options: issueOptions,
								},
							] }
							values={ values }
							onChange={ setValues }
							onClear={ clear }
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
								caption={ __( 'Crawled pages', 'helix' ) }
								loading={ pagesReq.loading && ! pagesReq.data }
								rows={ pagesData.items }
								sort={ sort }
								onSort={ setSort }
								page={ page }
								perPage={ PER_PAGE }
								total={ pagesData.total }
								onPage={ ( p ) =>
									setParams( {
										paged: p > 1 ? String( p ) : undefined,
									} )
								}
								onRowClick={ openPage }
								rowLabel={ ( r ) => r.title || r.url }
								columns={ [
									{
										key: 'url',
										label: __( 'Page', 'helix' ),
										primary: true,
										sortable: true,
										render: ( r ) => (
											<span className="hlx-f-audits__page">
												<span className="hlx-f-audits__page-title">
													{ r.title ||
														__(
															'(no title)',
															'helix'
														) }
												</span>
												<span className="hlx-f-audits__page-url">
													{ shortUrl( r.url, home ) }
												</span>
											</span>
										),
									},
									{
										key: 'status_code',
										label: __( 'Status', 'helix' ),
										sortable: true,
										numeric: true,
										render: ( r ) => (
											<span
												className={
													'hlx-f-audits__http hlx-f-audits__http--' +
													String(
														r.status_code
													).charAt( 0 )
												}
											>
												{ r.status_code || '–' }
											</span>
										),
									},
									{
										key: 'title_len',
										label: __( 'Title', 'helix' ),
										numeric: true,
										sortable: true,
									},
									{
										key: 'desc_len',
										label: __( 'Desc.', 'helix' ),
										numeric: true,
										sortable: true,
									},
									{
										key: 'h1_count',
										label: 'H1',
										numeric: true,
										sortable: true,
									},
									{
										key: 'words',
										label: __( 'Words', 'helix' ),
										numeric: true,
										sortable: true,
									},
									{
										key: 'ttfb_ms',
										label: __( 'TTFB', 'helix' ),
										numeric: true,
										sortable: true,
										render: ( r ) => r.ttfb_ms + ' ms',
									},
									{
										key: 'issue_count',
										label: __( 'Issues', 'helix' ),
										numeric: true,
										sortable: true,
										render: ( r ) =>
											r.issue_count ? (
												<span
													title={ r.issues
														.map(
															( c ) =>
																issueTitle[
																	c
																] || c
														)
														.join( ', ' ) }
												>
													{ r.issue_count }
												</span>
											) : (
												<Icon
													name="check"
													size={ 16 }
													title={ __(
														'No issues',
														'helix'
													) }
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
											<Button onClick={ clear }>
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
					</Card>
				</>
			) : null }
		</div>
	);
}
