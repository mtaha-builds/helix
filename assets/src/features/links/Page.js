/**
 * Links page: summary stats, background check progress, filterable server-paged
 * table with bulk actions, and a detail drawer listing every place a link is used.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	Button,
	DataTable,
	FilterBar,
	useUrlFilters,
	Badge,
	RelativeTime,
	EmptyState,
	ErrorState,
	StatCard,
	Grid,
	Callout,
	ProgressBar,
	SegmentedControl,
	Icon,
	Stack,
	Skeleton,
	Kbd,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { setParams, useRoute } from '../../app/router';
import useLinkJob from './useLinkJob';
import LinkDrawer from './LinkDrawer';
import SettingsPanel from './Settings';
import { STATUS, STATUS_ORDER, REASONS, statusOf, reasonOf, displayUrl, cleanAnchor } from './labels';

const PER_PAGE = 25;

export function StatusBadgeFor( { status, size = 'sm' } ) {
	const s = statusOf( status );
	return (
		<Badge tone={ s.tone } icon={ s.icon } size={ size }>
			{ s.label }
		</Badge>
	);
}

function usedIn( row ) {
	const first = row.sources && row.sources[ 0 ];
	if ( ! first ) {
		return <span className="hlx-f-links__muted">—</span>;
	}
	const more = row.source_count - 1;
	return (
		<span className="hlx-f-links__used">
			<span className="hlx-f-links__used-title" title={ first.title }>
				{ first.title || first.subtype }
			</span>
			{ more > 0 ? (
				<span className="hlx-f-links__muted">
					{ sprintf( /* translators: %d: number of other places */ __( '+%d more', 'helix' ), more ) }
				</span>
			) : null }
		</span>
	);
}

export default function LinksPage() {
	const shell = useShell();
	const [ filterValues, setValues, clear ] = useUrlFilters( [ 'status', 'kind', 'error' ] );
	const route = useRoute();
	const params = ( route && route.params ) || {};
	const values = { ...params, ...filterValues };
	const page = Math.max( 1, parseInt( values.paged, 10 ) || 1 );
	const view = values.view === 'ignored' ? 'ignored' : 'active';
	const [ selected, setSelected ] = useState( [] );
	const [ busy, setBusy ] = useState( '' );
	const [ settingsOpen, setSettingsOpen ] = useState( false );

	useEffect( () => {
		shell.setPageTitle( __( 'Links', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const summary = useApi( () => request( '/links/summary' ), [] );
	const query = {
		page,
		per_page: PER_PAGE,
		status: values.status || '',
		kind: values.kind || '',
		error: values.error || '',
		q: values.q || '',
		ignored: view === 'ignored' ? '1' : '0',
		sort: values.sort || '',
		order: values.order || 'desc',
	};
	const list = useApi( () => request( '/links', { query } ), [ JSON.stringify( query ) ] );

	const refreshAll = () => {
		summary.refetch();
		list.refetch();
	};

	const ticks = useRef( 0 );
	const runner = useLinkJob( summary.data && summary.data.job, {
		onProgress: () => {
			ticks.current++;
			if ( ticks.current % 6 === 0 ) {
				list.refetch();
			}
		},
		onDone: ( job ) => {
			refreshAll();
			shell.bus.emit( 'refresh:/rating' );
			if ( job && job.status === 'done' ) {
				shell.toast.success( job.message || __( 'Link check finished.', 'helix' ) );
			} else if ( job && job.status === 'failed' ) {
				shell.toast.error( job.message || __( 'Link check failed.', 'helix' ) );
			}
		},
	} );

	useEffect( () => {
		setSelected( [] );
	}, [ JSON.stringify( query ) ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const data = summary.data;
	const counts = ( data && data.counts ) || null;
	const state = ( data && data.state ) || {};
	const settings = ( data && data.settings ) || {};
	const rows = ( list.data && list.data.items ) || [];
	const total = ( list.data && list.data.total ) || 0;
	const neverRun = data && ! state.last_run_finished && ! runner.running && counts && counts.total === 0;

	const filters = useMemo(
		() => [
			{
				key: 'status',
				label: __( 'Status', 'helix' ),
				multiple: true,
				options: STATUS_ORDER.map( ( k ) => ( {
					value: k,
					label: STATUS[ k ].label,
					count: counts ? counts[ k ] : undefined,
				} ) ),
			},
			{
				key: 'kind',
				label: __( 'Type', 'helix' ),
				options: [
					{ value: 'internal', label: __( 'Internal', 'helix' ), count: counts ? counts.internal : undefined },
					{ value: 'external', label: __( 'External', 'helix' ), count: counts ? counts.external : undefined },
				],
			},
			{
				key: 'error',
				label: __( 'Reason', 'helix' ),
				options: Object.keys( ( data && data.errors ) || {} ).map( ( k ) => ( {
					value: k,
					label: REASONS[ k ] || k,
					count: data.errors[ k ],
				} ) ),
			},
		],
		[ data ] // eslint-disable-line react-hooks/exhaustive-deps
	);

	const startRun = () => {
		runner
			.start( 'full' )
			.then( () => {
				shell.toast.info( __( 'Link check started. It keeps running in the background if you leave this page.', 'helix' ) );
				summary.refetch();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};

	const bulk = ( action, extra = {} ) => {
		setBusy( action );
		return request( '/links/bulk', { method: 'POST', data: { action, ids: selected, ...extra } } )
			.then( ( res ) => {
				const n = ( res && res.updated ) || 0;
				if ( action === 'recheck' ) {
					if ( res && res.job ) {
						runner.track( res.job );
					}
					shell.toast.info(
						sprintf( /* translators: %d: count */ _n( '%d link queued for a recheck.', '%d links queued for a recheck.', n, 'helix' ), n )
					);
				} else {
					const ids = selected.slice();
					const undoAction = action === 'ignore' ? 'unignore' : 'ignore';
					shell.undoToast(
						action === 'ignore'
							? sprintf( /* translators: %d: count */ _n( '%d link ignored.', '%d links ignored.', n, 'helix' ), n )
							: sprintf( /* translators: %d: count */ _n( '%d link restored.', '%d links restored.', n, 'helix' ), n ),
						() =>
							request( '/links/bulk', { method: 'POST', data: { action: undoAction, ids } } ).then( refreshAll )
					);
				}
				setSelected( [] );
				refreshAll();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	const exportCsv = () => {
		setBusy( 'export' );
		const { page: _p, per_page: _pp, ...filtersOnly } = query; // eslint-disable-line no-unused-vars
		request( '/links/export', { query: filtersOnly } )
			.then( ( res ) => {
				const blob = new window.Blob( [ res.csv ], { type: 'text/csv;charset=utf-8' } );
				const url = window.URL.createObjectURL( blob );
				const a = document.createElement( 'a' );
				a.href = url;
				a.download = res.filename || 'helix-links.csv';
				document.body.appendChild( a );
				a.click();
				a.remove();
				window.setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
				shell.toast.success(
					sprintf( /* translators: %d: rows */ _n( 'Exported %d link.', 'Exported %d links.', res.rows, 'helix' ), res.rows )
				);
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	const sort = values.sort ? { key: values.sort, order: values.order === 'asc' ? 'asc' : 'desc' } : null;
	const job = runner.job;

	const columns = [
		{
			key: 'url',
			label: __( 'Link', 'helix' ),
			sortable: true,
			primary: true,
			render: ( r ) => {
				const anchor = r.sources && r.sources[ 0 ] ? cleanAnchor( r.sources[ 0 ].anchor ) : '';
				return (
					<span className="hlx-f-links__link">
						<span className="hlx-f-links__url" title={ r.url }>
							{ r.kind === 'external' ? (
								<Icon name="external" size={ 16 } title={ __( 'External link', 'helix' ) } />
							) : (
								<Icon name="link" size={ 16 } title={ __( 'Internal link', 'helix' ) } />
							) }
							<span className="hlx-f-links__url-text">{ displayUrl( r.url ) }</span>
						</span>
						{ anchor ? <span className="hlx-f-links__anchor">“{ anchor }”</span> : null }
						{ r.final_url ? (
							<span className="hlx-f-links__final" title={ r.final_url }>
								<Icon name="arrow-right" size={ 16 } />
								<span className="hlx-f-links__url-text">{ displayUrl( r.final_url ) }</span>
							</span>
						) : null }
					</span>
				);
			},
		},
		{
			key: 'status',
			label: __( 'Status', 'helix' ),
			sortable: true,
			width: '132px',
			render: ( r ) => <StatusBadgeFor status={ r.status } />,
		},
		{
			key: 'code',
			label: __( 'Reason', 'helix' ),
			sortable: true,
			width: '150px',
			render: ( r ) => {
				const text = reasonOf( r );
				return text ? (
					<span className="hlx-f-links__reason" title={ r.error_message || undefined }>
						{ text }
					</span>
				) : (
					<span className="hlx-f-links__muted">—</span>
				);
			},
		},
		{
			key: 'sources',
			label: __( 'Used in', 'helix' ),
			sortable: true,
			width: '180px',
			render: usedIn,
		},
		{
			key: 'checked',
			label: __( 'Checked', 'helix' ),
			sortable: true,
			width: '112px',
			render: ( r ) =>
				r.checked_at ? (
					<span className="hlx-f-links__when">
						<RelativeTime date={ r.checked_at } />
					</span>
				) : (
					<span className="hlx-f-links__muted">{ __( 'Not yet', 'helix' ) }</span>
				),
		},
	];

	const filtered = !! ( values.status || values.kind || values.error || values.q );

	let emptyNode;
	if ( neverRun ) {
		emptyNode = (
			<EmptyState
				compact
				title={ __( 'No links checked yet', 'helix' ) }
				description={ __( 'Run a check to collect links from published posts, pages, menus and widgets, then test each one in the background.', 'helix' ) }
				action={
					<Button variant="primary" icon="play" onClick={ startRun }>
						{ __( 'Check links', 'helix' ) }
					</Button>
				}
			/>
		);
	} else if ( filtered ) {
		emptyNode = (
			<EmptyState
				compact
				illustration="search"
				title={ __( 'No links match these filters', 'helix' ) }
				description={ __( 'Try another status or clear the search.', 'helix' ) }
				action={ <Button onClick={ clear }>{ __( 'Clear filters', 'helix' ) }</Button> }
			/>
		);
	} else if ( view === 'ignored' ) {
		emptyNode = (
			<EmptyState
				compact
				illustration="success"
				title={ __( 'No ignored links', 'helix' ) }
				description={ __( 'Links you ignore are listed here and left out of findings.', 'helix' ) }
				action={ <Button onClick={ () => setParams( { view: undefined } ) }>{ __( 'Show active links', 'helix' ) }</Button> }
			/>
		);
	} else {
		emptyNode = (
			<EmptyState
				compact
				illustration="success"
				title={ __( 'No links found', 'helix' ) }
				description={ __( 'Published content has no checkable http(s) links.', 'helix' ) }
				action={ <Button onClick={ startRun }>{ __( 'Check again', 'helix' ) }</Button> }
			/>
		);
	}

	const statTo = ( status ) => () => setParams( { status, view: undefined, paged: undefined } );

	return (
		<div className="hlx-f-links">
			<PageHeader
				title={ __( 'Links', 'helix' ) }
				icon="link"
				description={ __( 'Broken links and redirects in published posts, pages, menus and widgets. Helix never edits content: each link shows where to fix it.', 'helix' ) }
				actions={
					<Stack direction="row" gap={ 2 } align="center">
						<Button variant="secondary" icon="settings" onClick={ () => setSettingsOpen( true ) }>
							{ __( 'Settings', 'helix' ) }
						</Button>
						<Button
							variant="primary"
							icon={ runner.running ? undefined : 'play' }
							loading={ runner.running }
							disabled={ runner.running || ! data }
							onClick={ startRun }
						>
							{ runner.running ? __( 'Checking…', 'helix' ) : __( 'Check links', 'helix' ) }
						</Button>
					</Stack>
				}
			/>

			{ summary.error && ! data ? (
				<Card>
					<ErrorState error={ summary.error } onRetry={ summary.refetch } />
				</Card>
			) : null }

			{ runner.running && job ? (
				<Card className="hlx-f-links__progress" aria-live="polite">
					<div className="hlx-f-links__progress-row">
						<div className="hlx-f-links__progress-text">
							<strong>{ job.message || __( 'Starting…', 'helix' ) }</strong>
							<span className="hlx-f-links__muted">
								{ __( 'Checks are spaced at least one second apart per site so no server is hammered.', 'helix' ) }
							</span>
						</div>
						<Button variant="ghost" size="sm" icon="stop" onClick={ () => runner.cancel().then( refreshAll ) }>
							{ __( 'Stop', 'helix' ) }
						</Button>
					</div>
					<ProgressBar value={ job.percent || 0 } max={ 100 } showValue active valueText={ job.message || __( 'Link check progress', 'helix' ) } />
				</Card>
			) : null }

			{ runner.error ? (
				<Callout
					tone="danger"
					title={ __( 'Lost contact with the background check', 'helix' ) }
					action={ <Button size="sm" onClick={ runner.retry }>{ __( 'Retry', 'helix' ) }</Button> }
				>
					{ errorMessage( runner.error ) }
				</Callout>
			) : null }

			<Grid min="160px" gap={ 3 } className="hlx-f-links__stats">
				<StatCard
					label={ __( 'Broken', 'helix' ) }
					value={ counts ? counts.broken : null }
					icon="link-broken"
					tone={ counts && counts.broken ? 'danger' : 'neutral' }
					loading={ ! counts }
					onClick={ statTo( 'broken' ) }
					actionLabel={ __( 'Show broken links', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Warnings', 'helix' ) }
					value={ counts ? counts.warning : null }
					icon="alert-triangle"
					tone={ counts && counts.warning ? 'warning' : 'neutral' }
					loading={ ! counts }
					onClick={ statTo( 'warning' ) }
					actionLabel={ __( 'Show links with warnings', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Redirects', 'helix' ) }
					value={ counts ? counts.redirect : null }
					icon="arrow-right"
					tone="info"
					loading={ ! counts }
					onClick={ statTo( 'redirect' ) }
					actionLabel={ __( 'Show redirected links', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Working', 'helix' ) }
					value={ counts ? counts.ok : null }
					icon="check-circle"
					tone="success"
					loading={ ! counts }
					onClick={ statTo( 'ok' ) }
					actionLabel={ __( 'Show working links', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Unique links', 'helix' ) }
					value={ counts ? counts.total : null }
					icon="link"
					tone="neutral"
					loading={ ! counts }
					hint={
						counts
							? sprintf( /* translators: %d: number of places links appear */ _n( 'in %d place', 'in %d places', counts.sources, 'helix' ), counts.sources )
							: undefined
					}
				/>
			</Grid>

			{ data ? (
				<div className="hlx-f-links__meta">
					<span>
						{ state.last_run_finished ? (
							<>
								{ __( 'Last full check', 'helix' ) } <RelativeTime date={ state.last_run_finished } />
								{ state.checked_last_run
									? ' · ' + sprintf( /* translators: %d: count */ _n( '%d link tested', '%d links tested', state.checked_last_run, 'helix' ), state.checked_last_run )
									: '' }
							</>
						) : (
							__( 'No check has finished yet', 'helix' )
						) }
					</span>
					{ state.left_for_next > 0 && ! runner.running ? (
						<span>
							{ sprintf(
								/* translators: 1: links waiting, 2: per-run cap */
								__( '%1$d links wait for the next run (limit %2$d per run).', 'helix' ),
								state.left_for_next,
								settings.max_per_run || 500
							) }{ ' ' }
							<Button variant="ghost" size="sm" onClick={ () => runner.start( 'check' ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) ) }>
								{ __( 'Continue now', 'helix' ) }
							</Button>
						</span>
					) : null }
					<span className="hlx-f-links__disclosure">
						<Icon name="globe" size={ 16 } />
						{ settings.external_active
							? sprintf(
									/* translators: %s: user agent */
									__( 'External links are requested from this server as “%s”. Only the address is sent.', 'helix' ),
									settings.user_agent || 'Helix link checker (WordPress)'
							  )
							: __( 'External links are not checked (switched off in settings). Only internal links are tested.', 'helix' ) }
					</span>
				</div>
			) : (
				<Skeleton width="60%" height={ 14 } />
			) }

			<Card pad={ false } className="hlx-f-links__table-card">
				<div className="hlx-f-links__toolbar">
					<SegmentedControl
						label={ __( 'Which links', 'helix' ) }
						size="sm"
						value={ view }
						onChange={ ( v ) => setParams( { view: v === 'ignored' ? 'ignored' : undefined, paged: undefined } ) }
						options={ [
							{ value: 'active', label: __( 'Active', 'helix' ) },
							{
								value: 'ignored',
								label: counts && counts.ignored
									? sprintf( /* translators: %d: count */ __( 'Ignored (%d)', 'helix' ), counts.ignored )
									: __( 'Ignored', 'helix' ),
							},
						] }
					/>
					<Button
						size="sm"
						variant="ghost"
						icon="download"
						loading={ busy === 'export' }
						disabled={ !! busy || ! total }
						onClick={ exportCsv }
					>
						{ __( 'Export CSV', 'helix' ) }
					</Button>
				</div>
				<FilterBar
					filters={ filters }
					values={ filterValues }
					onChange={ setValues }
					onClear={ clear }
					searchPlaceholder={ __( 'Search URL or link text…', 'helix' ) }
					resultCount={ list.data ? total : undefined }
				/>
				{ selected.length ? (
					<div className="hlx-f-links__bulk" role="region" aria-label={ __( 'Bulk actions', 'helix' ) }>
						<span className="hlx-f-links__bulk-count">
							{ sprintf( /* translators: %d: count */ _n( '%d selected', '%d selected', selected.length, 'helix' ), selected.length ) }
						</span>
						<Button size="sm" icon="refresh" loading={ busy === 'recheck' } disabled={ !! busy } onClick={ () => bulk( 'recheck' ) }>
							{ __( 'Recheck', 'helix' ) }
						</Button>
						{ view === 'ignored' ? (
							<Button size="sm" icon="eye" loading={ busy === 'unignore' } disabled={ !! busy } onClick={ () => bulk( 'unignore' ) }>
								{ __( 'Stop ignoring', 'helix' ) }
							</Button>
						) : (
							<Button size="sm" icon="eye-off" loading={ busy === 'ignore' } disabled={ !! busy } onClick={ () => bulk( 'ignore' ) }>
								{ __( 'Ignore', 'helix' ) }
							</Button>
						) }
						<Button size="sm" variant="ghost" onClick={ () => setSelected( [] ) }>
							{ __( 'Clear selection', 'helix' ) }
						</Button>
					</div>
				) : null }
				{ list.error && ! list.data ? (
					<ErrorState error={ list.error } onRetry={ list.refetch } compact />
				) : (
					<DataTable
						caption={ __( 'Links found in published content', 'helix' ) }
						columns={ columns }
						rows={ rows }
						loading={ list.loading && ! list.data }
						skeletonRows={ 8 }
						sort={ sort }
						onSort={ ( next ) => setParams( { sort: next.key, order: next.order, paged: undefined } ) }
						selectable
						selected={ selected }
						onSelect={ setSelected }
						onRowClick={ ( r ) => setParams( { link: String( r.id ) }, { replace: false } ) }
						rowLabel={ ( r ) => displayUrl( r.url ) }
						page={ page }
						perPage={ PER_PAGE }
						total={ total }
						onPage={ ( p ) => setParams( { paged: p > 1 ? String( p ) : undefined } ) }
						maxHeight="70vh"
						empty={ emptyNode }
					/>
				) }
			</Card>

			<p className="hlx-f-links__hint">
				<Kbd keys="esc" /> { __( 'closes the detail panel.', 'helix' ) }{ ' ' }
				{ __( 'Server errors and timeouts are tested again on the next run before a link is marked broken.', 'helix' ) }
			</p>

			<LinkDrawer
				id={ values.link ? parseInt( values.link, 10 ) : 0 }
				onClose={ () => setParams( { link: undefined } ) }
				onChanged={ refreshAll }
			/>

			<SettingsPanel
				asDrawer
				open={ settingsOpen }
				onClose={ () => setSettingsOpen( false ) }
				onSaved={ () => summary.refetch() }
			/>
		</div>
	);
}

