/**
 * Sites table: server-side sort, filters and pagination (all synced to the URL),
 * bulk refresh with limited concurrency, per-site drawer and the add-site modal.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Card,
	Button,
	IconButton,
	DataTable,
	FilterBar,
	useUrlFilters,
	GradeChip,
	Menu,
	RelativeTime,
	EmptyState,
	ErrorState,
	Toggle,
	Tooltip,
	LiveRegion,
	ProgressBar,
} from '../../components';
import {
	useApi,
	useRoute,
	setParams,
	errorMessage,
	formatNumber,
} from '../../app';
import { useShell } from '../../app/shell';
import hubApi, { runPool } from './api';
import AddSiteModal from './AddSiteModal';
import SiteDrawer from './SiteDrawer';
import { StatusTag } from './parts';

const PER_PAGE = 25;
const CONCURRENCY = 3;

const FILTERS = [
	{
		key: 'grade',
		label: __( 'Grade', 'helix' ),
		multiple: true,
		options: [
			{ value: 'A', label: 'A' },
			{ value: 'B', label: 'B' },
			{ value: 'C', label: 'C' },
			{ value: 'D', label: 'D' },
			{ value: 'F', label: 'F' },
			{ value: 'none', label: __( 'Not graded yet', 'helix' ) },
		],
	},
	{
		key: 'status',
		label: __( 'Connection', 'helix' ),
		options: [
			{ value: 'ok', label: __( 'Connected', 'helix' ) },
			{ value: 'error', label: __( 'Unreachable', 'helix' ) },
			{ value: 'revoked', label: __( 'Revoked', 'helix' ) },
			{ value: 'pending', label: __( 'Pending', 'helix' ) },
		],
	},
	{
		key: 'attention',
		label: __( 'Attention', 'helix' ),
		options: [ { value: '1', label: __( 'Needs attention', 'helix' ) } ],
	},
];

function useDebounced( value, delay ) {
	const [ v, setV ] = useState( value );
	useEffect( () => {
		const t = window.setTimeout( () => setV( value ), delay );
		return () => window.clearTimeout( t );
	}, [ value, delay ] );
	return v;
}

function SummaryStrip( { stats, loading } ) {
	const s = stats || {};
	const items = [
		{ key: 'total', label: __( 'Sites', 'helix' ), value: s.total },
		{
			key: 'avg',
			label: __( 'Average score', 'helix' ),
			value:
				s.avg_score === null || s.avg_score === undefined
					? '–'
					: s.avg_score,
		},
		{
			key: 'critical',
			label: __( 'With critical issues', 'helix' ),
			value: s.with_critical,
			tone: s.with_critical ? 'danger' : '',
		},
		{
			key: 'vulns',
			label: __( 'With known vulnerabilities', 'helix' ),
			value: s.with_vulns,
			tone: s.with_vulns ? 'danger' : '',
		},
		{
			key: 'updates',
			label: __( 'Pending updates', 'helix' ),
			value: s.updates,
			tone: s.updates ? 'warning' : '',
		},
		{
			key: 'errors',
			label: __( 'Unreachable', 'helix' ),
			value: s.errors,
			tone: s.errors ? 'warning' : '',
		},
	];
	return (
		<dl
			className="hlx-f-hub__strip"
			aria-busy={ loading ? 'true' : undefined }
		>
			{ items.map( ( it ) => (
				<div
					key={ it.key }
					className={
						'hlx-f-hub__metric' +
						( it.tone ? ' is-' + it.tone : '' )
					}
				>
					<dt>{ it.label }</dt>
					<dd>
						{ loading && ! stats ? (
							<span
								className="hlx-f-hub__metric-sk"
								aria-hidden="true"
							/>
						) : typeof it.value === 'number' ? (
							formatNumber( it.value )
						) : (
							it.value || 0
						) }
					</dd>
				</div>
			) ) }
		</dl>
	);
}

export default function SitesTab() {
	const shell = useShell();
	const route = useRoute();
	const params = route.params || {};
	const [ values, setValues, clear ] = useUrlFilters( [
		'grade',
		'status',
		'attention',
	] );
	const search = useDebounced( values.q || '', 250 );
	const sort = {
		key: params.orderby || 'name',
		order: params.order === 'desc' ? 'desc' : 'asc',
	};
	const page = Math.max( 1, parseInt( params.paged, 10 ) || 1 );
	const query = {
		page,
		per_page: PER_PAGE,
		search,
		grade: values.grade,
		status: values.status,
		attention: values.attention ? 1 : undefined,
		orderby: sort.key,
		order: sort.order,
	};
	const list = useApi(
		() => hubApi.sites( query ),
		[ JSON.stringify( query ) ]
	);
	const stats = useApi( () => hubApi.stats(), [] );

	const [ rows, setRows ] = useState( [] );
	useEffect( () => {
		if ( list.data && list.data.items ) {
			setRows( list.data.items );
		}
	}, [ list.data ] );

	const [ selected, setSelected ] = useState( [] );
	const [ busy, setBusy ] = useState( {} );
	const [ bulk, setBulk ] = useState( null );
	const [ announce, setAnnounce ] = useState( '' );
	const [ autoBusy, setAutoBusy ] = useState( false );
	const [ job, setJob ] = useState( null );
	const cancelled = useRef( false );

	const addOpen = params.add === '1';
	const drawerId = parseInt( params.site, 10 ) || 0;

	const total = list.data ? list.data.total : 0;
	const anyFilter = !! (
		values.q ||
		values.grade ||
		values.status ||
		values.attention
	);
	const hasSites = stats.data ? stats.data.total > 0 : rows.length > 0;

	const replaceRow = ( site ) => {
		setRows( ( prev ) =>
			prev.map( ( r ) => ( r.id === site.id ? { ...r, ...site } : r ) )
		);
	};

	const refreshOne = async ( siteId, { quiet = false } = {} ) => {
		setBusy( ( b ) => ( { ...b, [ siteId ]: 'refresh' } ) );
		try {
			const site = await hubApi.refresh( siteId );
			replaceRow( site );
			if ( ! quiet ) {
				if ( site.error ) {
					shell.toast.error( site.error.message, {
						title: site.name,
					} );
				} else {
					shell.toast.success(
						sprintf(
							/* translators: %s: site name */ __(
								'%s refreshed.',
								'helix'
							),
							site.name
						)
					);
				}
			}
			return site;
		} finally {
			setBusy( ( b ) => {
				const n = { ...b };
				delete n[ siteId ];
				return n;
			} );
		}
	};

	const refreshMany = async ( ids ) => {
		if ( ! ids.length ) {
			return;
		}
		cancelled.current = false;
		let done = 0;
		let failed = 0;
		setBulk( { done: 0, total: ids.length, failed: 0 } );
		await runPool(
			ids,
			( siteId ) => {
				if ( cancelled.current ) {
					return Promise.resolve( null );
				}
				return refreshOne( siteId, { quiet: true } );
			},
			CONCURRENCY,
			( item, res, ok ) => {
				done++;
				if ( ! ok || ( res && res.error ) ) {
					failed++;
				}
				setBulk( { done, total: ids.length, failed } );
			}
		);
		setBulk( null );
		stats.refetch();
		const msg = failed
			? sprintf(
					/* translators: 1: refreshed count, 2: total, 3: failed */
					__(
						'Refreshed %1$d of %2$d sites; %3$d could not be reached.',
						'helix'
					),
					done - failed,
					ids.length,
					failed
				)
			: sprintf(
					/* translators: %d: number of sites */
					_n(
						'Refreshed %d site.',
						'Refreshed %d sites.',
						ids.length,
						'helix'
					),
					ids.length
				);
		setAnnounce( msg );
		if ( failed ) {
			shell.toast.warning( msg );
		} else {
			shell.toast.success( msg );
		}
	};

	const refreshAllJob = async () => {
		cancelled.current = false;
		try {
			let st = await hubApi.refreshAll();
			setJob( st );
			while (
				st &&
				( st.status === 'queued' || st.status === 'running' )
			) {
				if ( cancelled.current ) {
					await hubApi.jobCancel( st.id );
					break;
				}
				st = await hubApi.jobTick( st.id );
				setJob( st );
			}
			const msg =
				st && st.message
					? st.message
					: __( 'Refresh finished.', 'helix' );
			setAnnounce( msg );
			if ( st && st.status === 'failed' ) {
				shell.toast.error( msg );
			} else if ( st && st.status === 'cancelled' ) {
				shell.toast.info( __( 'Refresh stopped.', 'helix' ) );
			} else {
				shell.toast.success(
					sprintf(
						/* translators: %s: job summary */ __(
							'All sites refreshed: %s.',
							'helix'
						),
						msg
					)
				);
			}
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		} finally {
			setJob( null );
			list.refetch();
			stats.refetch();
		}
	};

	const scanOne = async ( site ) => {
		setBusy( ( b ) => ( { ...b, [ site.id ]: 'scan' } ) );
		try {
			const res = await hubApi.scan( site.id );
			if ( res.started ) {
				shell.toast.success(
					res.message || __( 'Scan started.', 'helix' ),
					{ title: site.name }
				);
			} else {
				shell.toast.info(
					res.message || __( 'The scan did not start.', 'helix' ),
					{ title: site.name }
				);
			}
		} catch ( e ) {
			shell.toast.error( errorMessage( e ), { title: site.name } );
		} finally {
			setBusy( ( b ) => {
				const n = { ...b };
				delete n[ site.id ];
				return n;
			} );
		}
	};

	const removeOne = async ( site ) => {
		const ok = await shell.confirm( {
			title: sprintf(
				/* translators: %s: site name */ __(
					'Remove %s from the Hub?',
					'helix'
				),
				site.name
			),
			message: __(
				'The hub forgets this site and asks the site to revoke the hub key. Nothing on the site itself is changed. You can pair it again later with a new code.',
				'helix'
			),
			confirmLabel: __( 'Remove site', 'helix' ),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		try {
			const res = await hubApi.remove( site.id );
			setRows( ( prev ) => prev.filter( ( r ) => r.id !== site.id ) );
			setSelected( ( prev ) => prev.filter( ( k ) => k !== site.id ) );
			if ( drawerId === site.id ) {
				setParams( { site: undefined } );
			}
			shell.toast.success(
				res.child_notified
					? __(
							'Site removed. The site also revoked the hub key.',
							'helix'
						)
					: __(
							'Site removed. The site could not be told, so revoke the hub there too (Hub > This site).',
							'helix'
						)
			);
			stats.refetch();
			list.refetch();
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		}
	};

	const [ exporting, setExporting ] = useState( false );
	const exportCsv = async () => {
		setExporting( true );
		try {
			const all = [];
			let p = 1;
			let pages = 1;
			do {
				const res = await hubApi.sites( {
					...query,
					page: p,
					per_page: 100,
				} );
				all.push( ...( res.items || [] ) );
				pages = res.pages || 1;
				p++;
			} while ( p <= pages && p <= 200 );
			const cell = ( v ) => {
				const t = v === null || v === undefined ? '' : String( v );
				// Neutralise spreadsheet formulas and quote every cell.
				const safe = /^[=+\-@]/.test( t ) ? "'" + t : t;
				return '"' + safe.replace( /"/g, '""' ) + '"';
			};
			const head = [
				'name',
				'url',
				'status',
				'grade',
				'score',
				'critical',
				'high',
				'open_issues',
				'updates',
				'vulns',
				'wp',
				'php',
				'last_scan',
				'last_checked',
				'last_error',
			];
			const lines = [ head.join( ',' ) ].concat(
				all.map( ( r ) =>
					[
						r.name,
						r.url,
						r.status,
						r.grade,
						r.score,
						r.issues.critical,
						r.issues.high,
						r.issues.total,
						r.updates,
						r.vulns,
						r.wp_version,
						r.php_version,
						r.last_scan,
						r.last_checked,
						r.last_error,
					]
						.map( cell )
						.join( ',' )
				)
			);
			const blob = new window.Blob( [ lines.join( '\r\n' ) ], {
				type: 'text/csv;charset=utf-8',
			} );
			const url = window.URL.createObjectURL( blob );
			const a = document.createElement( 'a' );
			a.href = url;
			a.download =
				'helix-hub-sites-' +
				new Date().toISOString().slice( 0, 10 ) +
				'.csv';
			document.body.appendChild( a );
			a.click();
			a.remove();
			window.setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
			shell.toast.success(
				sprintf(
					/* translators: %d: number of sites */ _n(
						'Exported %d site.',
						'Exported %d sites.',
						all.length,
						'helix'
					),
					all.length
				)
			);
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		} finally {
			setExporting( false );
		}
	};

	const toggleAuto = async ( on ) => {
		setAutoBusy( true );
		try {
			const res = await hubApi.saveSettings( { auto_refresh: !! on } );
			stats.setData( ( s ) => ( { ...( s || {} ), ...res } ) );
			shell.toast.success(
				on
					? __(
							'Background refresh is on: every 6 hours, a few sites at a time.',
							'helix'
						)
					: __( 'Background refresh is off.', 'helix' )
			);
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		} finally {
			setAutoBusy( false );
		}
	};

	const columns = useMemo(
		() => [
			{
				key: 'name',
				label: __( 'Site', 'helix' ),
				sortable: true,
				primary: true,
				render: ( r ) => (
					<span className="hlx-f-hub__site">
						<span className="hlx-f-hub__site-name">
							{ r.name || r.url }
						</span>
						<span className="hlx-f-hub__site-url">
							{ r.url
								.replace( /^https?:\/\//, '' )
								.replace( /\/$/, '' ) }
						</span>
					</span>
				),
			},
			{
				key: 'grade',
				label: __( 'Grade', 'helix' ),
				sortable: true,
				numeric: true,
				render: ( r ) => (
					<span className="hlx-f-hub__grade">
						<GradeChip
							grade={ r.grade || null }
							score={ r.score }
							size="sm"
						/>
						<span className="hlx-f-hub__score">
							{ r.score === null ? '–' : r.score }
						</span>
					</span>
				),
			},
			{
				key: 'critical',
				label: __( 'Critical', 'helix' ),
				sortable: true,
				numeric: true,
				render: ( r ) => (
					<span
						className={
							r.issues.critical
								? 'hlx-f-hub__n is-danger'
								: 'hlx-f-hub__n is-zero'
						}
					>
						{ formatNumber( r.issues.critical ) }
					</span>
				),
			},
			{
				key: 'issues',
				label: __( 'Open issues', 'helix' ),
				sortable: true,
				numeric: true,
				render: ( r ) => (
					<span
						className={
							r.issues.total
								? 'hlx-f-hub__n'
								: 'hlx-f-hub__n is-zero'
						}
					>
						{ formatNumber( r.issues.total ) }
					</span>
				),
			},
			{
				key: 'updates',
				label: __( 'Updates', 'helix' ),
				sortable: true,
				numeric: true,
				render: ( r ) => (
					<span
						className={
							r.updates
								? 'hlx-f-hub__n is-warning'
								: 'hlx-f-hub__n is-zero'
						}
					>
						{ formatNumber( r.updates ) }
					</span>
				),
			},
			{
				key: 'vulns',
				label: __( 'Vulns', 'helix' ),
				sortable: true,
				numeric: true,
				render: ( r ) => (
					<span
						className={
							r.vulns
								? 'hlx-f-hub__n is-danger'
								: 'hlx-f-hub__n is-zero'
						}
					>
						{ formatNumber( r.vulns ) }
					</span>
				),
			},
			{
				key: 'versions',
				label: __( 'WP / PHP', 'helix' ),
				render: ( r ) => (
					<span className="hlx-f-hub__versions">
						{ r.wp_version || '–' }
						<span aria-hidden="true"> / </span>
						<span className="screen-reader-text">
							{ ' ' }
							{ __( 'PHP', 'helix' ) }{ ' ' }
						</span>
						{ r.php_version || '–' }
					</span>
				),
			},
			{
				key: 'last_checked',
				label: __( 'Checked', 'helix' ),
				sortable: true,
				render: ( r ) =>
					busy[ r.id ] === 'refresh' ? (
						<span className="hlx-muted">
							{ __( 'Refreshing…', 'helix' ) }
						</span>
					) : (
						<RelativeTime
							date={ r.last_checked }
							fallback={ __( 'never', 'helix' ) }
						/>
					),
			},
			{
				key: 'status',
				label: __( 'Connection', 'helix' ),
				sortable: true,
				render: ( r ) => <StatusTag site={ r } />,
			},
			{
				key: 'actions',
				label: __( 'Actions', 'helix' ),
				hideLabel: true,
				render: ( r ) => (
					// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
					<span
						className="hlx-f-hub__actions"
						onClick={ ( e ) => e.stopPropagation() }
					>
						<Tooltip content={ __( 'Refresh now', 'helix' ) }>
							<IconButton
								icon="refresh"
								size="sm"
								label={ sprintf(
									/* translators: %s: site name */ __(
										'Refresh %s',
										'helix'
									),
									r.name
								) }
								disabled={
									!! busy[ r.id ] || 'revoked' === r.status
								}
								onClick={ () =>
									refreshOne( r.id ).then( () =>
										stats.refetch()
									)
								}
							/>
						</Tooltip>
						<Menu
							label={ sprintf(
								/* translators: %s: site name */ __(
									'More actions for %s',
									'helix'
								),
								r.name
							) }
							trigger={
								<IconButton
									icon="more"
									size="sm"
									label={ sprintf(
										/* translators: %s: site name */ __(
											'More actions for %s',
											'helix'
										),
										r.name
									) }
								/>
							}
							items={ [
								{
									label: __( 'Details', 'helix' ),
									icon: 'sidebar',
									onSelect: () =>
										setParams(
											{ site: String( r.id ) },
											{ replace: false }
										),
								},
								{
									label: __(
										'Run full scan on site',
										'helix'
									),
									icon: 'scan',
									disabled:
										'ok' !== r.status || !! busy[ r.id ],
									onSelect: () => scanOne( r ),
								},
								{
									label: __( 'Open site Helix', 'helix' ),
									icon: 'external',
									disabled: ! r.admin_url,
									onSelect: () =>
										window.open(
											r.admin_url,
											'_blank',
											'noopener,noreferrer'
										),
								},
								{ separator: true },
								{
									label: __( 'Remove from Hub', 'helix' ),
									icon: 'trash',
									danger: true,
									onSelect: () => removeOne( r ),
								},
							] }
						/>
					</span>
				),
			},
		],
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ busy, drawerId ]
	);

	const emptyNoSites = (
		<EmptyState
			illustration="scan"
			title={ __( 'No sites connected yet', 'helix' ) }
			description={ __(
				'On each site you want to watch, install Helix, open Hub > This site and generate a pairing code. Paste it here to connect the site. Pairing codes work once, within 30 minutes.',
				'helix'
			) }
			action={
				<Button
					variant="primary"
					icon="plus"
					onClick={ () =>
						setParams( { add: '1' }, { replace: false } )
					}
				>
					{ __( 'Add site', 'helix' ) }
				</Button>
			}
			secondary={
				<Button
					variant="ghost"
					onClick={ () => setParams( { tab: 'this-site' } ) }
				>
					{ __( 'Connect this site to another hub', 'helix' ) }
				</Button>
			}
		/>
	);
	const emptyFiltered = (
		<EmptyState
			compact
			illustration="search"
			title={ __( 'No sites match these filters', 'helix' ) }
			description={ __(
				'Try a different search or clear the filters.',
				'helix'
			) }
			action={
				<Button onClick={ clear }>
					{ __( 'Clear filters', 'helix' ) }
				</Button>
			}
		/>
	);

	const pageIds = rows
		.filter( ( r ) => 'revoked' !== r.status )
		.map( ( r ) => r.id );
	const selectedIds = selected.filter( ( k ) => pageIds.includes( k ) );

	return (
		<div className="hlx-f-hub__sites">
			<LiveRegion message={ announce } />
			<div className="hlx-f-hub__toolbar">
				{ hasSites || ( stats.loading && ! stats.data ) ? (
					<SummaryStrip
						stats={ stats.data }
						loading={ stats.loading }
					/>
				) : (
					<span />
				) }
				<div className="hlx-f-hub__toolbar-actions">
					{ hasSites ? (
						<Toggle
							label={ __( 'Refresh every 6 hours', 'helix' ) }
							checked={
								!! ( stats.data && stats.data.auto_refresh )
							}
							disabled={ autoBusy || ! stats.data }
							onChange={ toggleAuto }
							help={
								stats.data &&
								stats.data.auto_refresh &&
								stats.data.next_refresh ? (
									<>
										{ __( 'Next run', 'helix' ) }{ ' ' }
										<RelativeTime
											date={ stats.data.next_refresh }
										/>
									</>
								) : (
									__(
										'Uses WP-Cron, at most 20 sites per pass.',
										'helix'
									)
								)
							}
						/>
					) : null }
					<Button
						variant="primary"
						icon="plus"
						onClick={ () =>
							setParams( { add: '1' }, { replace: false } )
						}
					>
						{ __( 'Add site', 'helix' ) }
					</Button>
				</div>
			</div>

			<Card padding="none" className="hlx-f-hub__card">
				<FilterBar
					filters={ FILTERS }
					values={ values }
					onChange={ setValues }
					onClear={ clear }
					searchPlaceholder={ __(
						'Filter by name or address…',
						'helix'
					) }
					resultCount={ list.data ? total : undefined }
					actions={
						<>
							{ job ? (
								<span className="hlx-f-hub__bulk" role="status">
									<ProgressBar
										value={ job.progress || 0 }
										max={ Math.max( 1, job.total || 0 ) }
										label={ __(
											'Refreshing all sites',
											'helix'
										) }
									/>
									<span className="hlx-f-hub__bulk-text">
										{ sprintf(
											/* translators: 1: done, 2: total */ __(
												'%1$d of %2$d',
												'helix'
											),
											job.progress || 0,
											job.total || 0
										) }
									</span>
									<Button
										size="sm"
										variant="ghost"
										onClick={ () =>
											( cancelled.current = true )
										}
									>
										{ __( 'Stop', 'helix' ) }
									</Button>
								</span>
							) : bulk ? (
								<span className="hlx-f-hub__bulk" role="status">
									<ProgressBar
										value={ bulk.done }
										max={ bulk.total }
										label={ __(
											'Refresh progress',
											'helix'
										) }
									/>
									<span className="hlx-f-hub__bulk-text">
										{ sprintf(
											/* translators: 1: done, 2: total */ __(
												'%1$d of %2$d',
												'helix'
											),
											bulk.done,
											bulk.total
										) }
									</span>
									<Button
										size="sm"
										variant="ghost"
										onClick={ () =>
											( cancelled.current = true )
										}
									>
										{ __( 'Stop', 'helix' ) }
									</Button>
								</span>
							) : (
								<>
									<Button
										size="sm"
										icon="refresh"
										disabled={ ! selectedIds.length }
										onClick={ () =>
											refreshMany( selectedIds )
										}
									>
										{ selectedIds.length
											? sprintf(
													/* translators: %d: number of selected sites */ __(
														'Refresh selected (%d)',
														'helix'
													),
													selectedIds.length
												)
											: __(
													'Refresh selected',
													'helix'
												) }
									</Button>
									{ total > rows.length ? (
										<Button
											size="sm"
											variant="ghost"
											disabled={ ! pageIds.length }
											onClick={ () =>
												refreshMany( pageIds )
											}
										>
											{ __(
												'Refresh this page',
												'helix'
											) }
										</Button>
									) : null }
									<Button
										size="sm"
										variant="ghost"
										disabled={ ! hasSites }
										onClick={ refreshAllJob }
									>
										{ __( 'Refresh all', 'helix' ) }
									</Button>
									<Button
										size="sm"
										variant="ghost"
										icon="download"
										loading={ exporting }
										disabled={ ! hasSites || exporting }
										onClick={ exportCsv }
									>
										{ __( 'Export CSV', 'helix' ) }
									</Button>
								</>
							) }
						</>
					}
				/>
				{ list.error && ! list.data ? (
					<ErrorState
						error={ list.error }
						onRetry={ list.refetch }
						compact
					/>
				) : (
					<DataTable
						caption={ __( 'Connected sites', 'helix' ) }
						loading={ list.loading && ! list.data }
						rows={ rows }
						columns={ columns }
						sort={ sort }
						onSort={ ( next ) =>
							setParams( {
								orderby: next.key,
								order: next.order,
								paged: undefined,
							} )
						}
						selectable
						selected={ selected }
						onSelect={ setSelected }
						rowLabel={ ( r ) => r.name }
						onRowClick={ ( r ) =>
							setParams(
								{ site: String( r.id ) },
								{ replace: false }
							)
						}
						rowClassName={ ( r ) =>
							drawerId === r.id ? 'is-active' : ''
						}
						page={ page }
						perPage={ PER_PAGE }
						total={ total }
						onPage={ ( p ) =>
							setParams( {
								paged: p > 1 ? String( p ) : undefined,
							} )
						}
						maxHeight="70vh"
						empty={
							anyFilter || hasSites ? emptyFiltered : emptyNoSites
						}
					/>
				) }
			</Card>

			<AddSiteModal
				open={ addOpen }
				onClose={ () => setParams( { add: undefined } ) }
				onAdded={ ( site ) => {
					setParams( { add: undefined, site: String( site.id ) } );
					list.refetch();
					stats.refetch();
				} }
			/>
			<SiteDrawer
				siteId={ drawerId }
				onClose={ () => setParams( { site: undefined } ) }
				busy={ busy[ drawerId ] }
				onRefresh={ ( siteId ) =>
					refreshOne( siteId ).then( ( s ) => ( stats.refetch(), s ) )
				}
				onScan={ scanOne }
				onRemove={ removeOne }
				listRow={ rows.find( ( r ) => r.id === drawerId ) }
			/>
		</div>
	);
}
