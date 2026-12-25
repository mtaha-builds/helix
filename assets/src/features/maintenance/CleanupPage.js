/**
 * Database cleanup: per-category previews, confirmed batched cleanups with
 * backups, table sizes / overhead, and backup + run history.
 */
import { useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	Tabs,
	Tag,
	Callout,
	StatCard,
	Grid,
	DataTable,
	Modal,
	Checkbox,
	ProgressBar,
	RelativeTime,
	EmptyState,
	ErrorState,
	Skeleton,
	SearchField,
	Tooltip,
	LiveRegion,
} from '../../components';
import {
	useApi,
	formatBytes,
	formatNumber,
	errorMessage,
	useRoute,
	setParams,
} from '../../app';
import { useShell } from '../../app/shell';
import mntApi from './api';

const GROUPS = [
	{ id: 'content', label: __( 'Content', 'helix' ) },
	{ id: 'comments', label: __( 'Comments', 'helix' ) },
	{ id: 'orphans', label: __( 'Orphaned data', 'helix' ) },
	{ id: 'cache', label: __( 'Caches and logs', 'helix' ) },
];

const TABS = [ 'categories', 'tables', 'history' ];

const RUN_TONES = {
	done: 'success',
	running: 'info',
	queued: 'info',
	failed: 'danger',
	cancelled: 'neutral',
};

const RUN_LABELS = {
	done: __( 'Completed', 'helix' ),
	running: __( 'Running', 'helix' ),
	queued: __( 'Queued', 'helix' ),
	failed: __( 'Stopped', 'helix' ),
	cancelled: __( 'Cancelled', 'helix' ),
};

/**
 * Run async tasks with a small concurrency limit (gentle on shared hosts).
 *
 * @param {Array}    items Items.
 * @param {number}   limit Parallel tasks.
 * @param {Function} fn    Task.
 */
async function pool( items, limit, fn ) {
	const queue = items.slice();
	const workers = Array.from( { length: Math.min( limit, queue.length ) } ).map(
		async () => {
			while ( queue.length ) {
				await fn( queue.shift() );
			}
		}
	);
	await Promise.all( workers );
}

function usePreviews( categories ) {
	const [ state, setState ] = useState( {} );
	const load = useCallback(
		( ids, refresh = false ) => {
			setState( ( s ) => {
				const next = { ...s };
				ids.forEach( ( id ) => {
					next[ id ] = { ...( s[ id ] || {} ), loading: true, error: null };
				} );
				return next;
			} );
			return pool( ids, 3, ( id ) =>
				mntApi
					.preview( id, refresh )
					.then( ( data ) =>
						setState( ( s ) => ( {
							...s,
							[ id ]: { data, loading: false, error: null },
						} ) )
					)
					.catch( ( error ) =>
						setState( ( s ) => ( {
							...s,
							[ id ]: { ...( s[ id ] || {} ), loading: false, error },
						} ) )
					)
			);
		},
		[]
	);
	const ids = useMemo( () => categories.map( ( c ) => c.id ), [ categories ] );
	useEffect( () => {
		if ( ids.length ) {
			load( ids );
		}
	}, [ ids.join( ',' ) ] ); // eslint-disable-line react-hooks/exhaustive-deps
	return [ state, load ];
}

function SampleTable( { sample, id } ) {
	if ( ! sample || ! sample.length ) {
		return null;
	}
	const sized = sample.some( ( r ) => r.bytes !== null && r.bytes !== undefined );
	return (
		<div className="hlx-f-maintenance__sample">
			<table className="hlx-f-maintenance__sample-table">
				<caption className="screen-reader-text">
					{ __( 'Sample of rows that would be removed', 'helix' ) }
				</caption>
				<thead>
					<tr>
						<th scope="col">{ __( 'Item', 'helix' ) }</th>
						<th scope="col">{ id === 'revisions' ? __( 'Revisions', 'helix' ) : __( 'Date', 'helix' ) }</th>
						{ sized ? <th scope="col" className="is-num">{ __( 'Size', 'helix' ) }</th> : null }
					</tr>
				</thead>
				<tbody>
					{ sample.map( ( row ) => (
						<tr key={ row.id }>
							<td>
								<span className="hlx-f-maintenance__sample-label" title={ row.label }>
									{ row.label }
								</span>
								<span className="hlx-f-maintenance__sample-id">{ row.id }</span>
							</td>
							<td>
								{ row.detail ? row.detail : row.date ? <RelativeTime date={ row.date } /> : <span className="hlx-f-maintenance__muted">—</span> }
							</td>
							{ sized ? (
								<td className="is-num">
									{ row.bytes === null || row.bytes === undefined ? '—' : formatBytes( row.bytes ) }
								</td>
							) : null }
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
}

function CategoryRow( { cat, preview, run, onClean, onRetry, onCancel, busy } ) {
	const [ open, setOpen ] = useState( false );
	const data = preview && preview.data;
	const loading = ! data && ( ! preview || preview.loading );
	const count = data ? data.count : 0;
	const active = run && ( run.status === 'running' || run.status === 'queued' );
	const panelId = 'hlx-mnt-sample-' + cat.id;
	return (
		<li className={ 'hlx-f-maintenance__row' + ( active ? ' is-active' : '' ) }>
			<div className="hlx-f-maintenance__row-main">
				<div className="hlx-f-maintenance__row-text">
					<div className="hlx-f-maintenance__row-title">
						<h4>{ cat.label }</h4>
						{ cat.risk === 'medium' ? (
							<Tooltip content={ __( 'Removes content people may still want back. Check the sample first.', 'helix' ) }>
								<Tag tone="warning" dot>{ __( 'Review first', 'helix' ) }</Tag>
							</Tooltip>
						) : null }
					</div>
					<p className="hlx-f-maintenance__row-desc">{ cat.description }</p>
				</div>
				<div className="hlx-f-maintenance__row-metrics" aria-live="polite">
					{ loading ? (
						<>
							<Skeleton width={ 56 } height={ 16 } />
							<Skeleton width={ 48 } height={ 12 } />
						</>
					) : preview && preview.error && ! data ? (
						<span className="hlx-f-maintenance__row-error">
							{ __( 'Could not count', 'helix' ) }
							<Button size="sm" variant="ghost" onClick={ onRetry }>
								{ __( 'Retry', 'helix' ) }
							</Button>
						</span>
					) : (
						<>
							<span className={ 'hlx-f-maintenance__count' + ( count ? '' : ' is-zero' ) }>
								{ formatNumber( count ) }
							</span>
							<span className="hlx-f-maintenance__bytes">
								{ count ? sprintf(
									/* translators: %s: size */
									__( '≈ %s', 'helix' ),
									formatBytes( data.bytes )
								) : __( 'Nothing to clean', 'helix' ) }
							</span>
						</>
					) }
				</div>
				<div className="hlx-f-maintenance__row-actions">
					<Button
						size="sm"
						variant="ghost"
						icon={ open ? 'chevron-up' : 'chevron-down' }
						aria-expanded={ open }
						aria-controls={ panelId }
						disabled={ ! count }
						onClick={ () => setOpen( ! open ) }
					>
						{ __( 'Preview', 'helix' ) }
					</Button>
					<Button
						size="sm"
						variant="secondary"
						icon="broom"
						disabled={ ! count || active || busy }
						onClick={ () => onClean( cat, data ) }
					>
						{ __( 'Clean', 'helix' ) }
					</Button>
				</div>
			</div>
			{ active ? (
				<div className="hlx-f-maintenance__progress">
					<ProgressBar
						value={ run.removed || 0 }
						max={ Math.max( run.total || 0, run.removed || 0, 1 ) }
						active
						size="sm"
						label={ sprintf(
							/* translators: %s: category */
							__( 'Cleaning %s', 'helix' ),
							cat.label
						) }
						valueText={ sprintf(
							/* translators: 1: removed, 2: total */
							__( '%1$s of %2$s removed', 'helix' ),
							formatNumber( run.removed || 0 ),
							formatNumber( run.total || 0 )
						) }
						showValue
					/>
					<Button size="sm" variant="ghost" onClick={ onCancel }>
						{ __( 'Stop', 'helix' ) }
					</Button>
				</div>
			) : null }
			{ open && data ? (
				<div id={ panelId } className="hlx-f-maintenance__row-panel">
					<SampleTable sample={ data.sample } id={ cat.id } />
					<p className="hlx-f-maintenance__footnote">
						{ count > data.sample.length
							? sprintf(
								/* translators: 1: shown, 2: total */
								__( 'Showing %1$s of %2$s. Sizes are estimates from column lengths.', 'helix' ),
								formatNumber( data.sample.length ),
								formatNumber( count )
							)
							: __( 'Sizes are estimates from column lengths.', 'helix' ) }
						{ data.checked_at ? (
							<>
								{ ' ' }
								{ __( 'Counted', 'helix' ) } <RelativeTime date={ data.checked_at } />.
							</>
						) : null }
					</p>
				</div>
			) : null }
		</li>
	);
}

function CleanDialog( { target, onClose, onConfirm, busy, keepBackups } ) {
	const [ ack, setAck ] = useState( false );
	useEffect( () => setAck( false ), [ target && target.cat.id ] ); // eslint-disable-line react-hooks/exhaustive-deps
	if ( ! target ) {
		return null;
	}
	const { cat, data } = target;
	return (
		<Modal
			open={ !! target }
			onClose={ onClose }
			role="alertdialog"
			size="sm"
			title={ sprintf(
				/* translators: %s: category */
				__( 'Clean %s?', 'helix' ),
				cat.label.toLowerCase()
			) }
			footer={
				<>
					<Button variant="secondary" onClick={ onClose } data-autofocus="">
						{ __( 'Cancel', 'helix' ) }
					</Button>
					<Button variant="danger" disabled={ ! ack } loading={ busy } onClick={ () => onConfirm( cat ) }>
						{ sprintf(
							/* translators: %s: number of items */
							_n( 'Remove %s item', 'Remove %s items', data.count, 'helix' ),
							formatNumber( data.count )
						) }
					</Button>
				</>
			}
		>
			<div className="hlx-f-maintenance__dialog">
				<p>
					{ sprintf(
						/* translators: 1: number, 2: size */
						_n( '%1$s item (about %2$s) will be permanently removed from the database.', '%1$s items (about %2$s) will be permanently removed from the database, in batches of 500.', data.count, 'helix' ),
						formatNumber( data.count ),
						formatBytes( data.bytes )
					) }
				</p>
				<p>
					{ sprintf(
						/* translators: %d: number of backups kept */
						__( 'Before each batch is deleted, Helix writes its rows to a compressed SQL backup that you can download and import to restore. The last %d backups are kept.', 'helix' ),
						keepBackups
					) }
				</p>
				<Checkbox
					label={ __( 'I understand these items will be deleted', 'helix' ) }
					checked={ ack }
					onChange={ setAck }
				/>
			</div>
		</Modal>
	);
}

function CategoriesTab( { index, previews, loadPreviews, onRunsChanged } ) {
	const shell = useShell();
	const [ target, setTarget ] = useState( null );
	const [ starting, setStarting ] = useState( false );
	const [ active, setActive ] = useState( null );
	const [ announce, setAnnounce ] = useState( '' );
	const stop = useRef( false );

	const categories = index.categories || [];

	const drive = useCallback(
		( run ) => {
			stop.current = false;
			setActive( run );
			const step = () => {
				if ( stop.current ) {
					return;
				}
				mntApi
					.tick( run.job )
					.then( ( job ) => {
						const next = { ...run, status: job.status, removed: job.progress, total: Math.max( run.total || 0, job.total || 0 ) };
						setActive( next );
						if ( job.status === 'running' || job.status === 'queued' ) {
							window.setTimeout( step, 400 );
							return;
						}
						setActive( null );
						loadPreviews( [ run.category ], true );
						onRunsChanged();
						const result = job.result || {};
						if ( job.status === 'done' && result.status === 'done' ) {
							const msg = sprintf(
								/* translators: %s: number */
								_n( 'Removed %s item. A backup was saved first.', 'Removed %s items. A backup was saved first.', result.removed || job.progress || 0, 'helix' ),
								formatNumber( result.removed || job.progress || 0 )
							);
							shell.toast.success( msg );
							setAnnounce( msg );
						} else if ( job.status === 'cancelled' ) {
							shell.toast.info( __( 'Cleanup stopped. Items removed so far are in the backup.', 'helix' ) );
						} else {
							shell.toast.error( job.message || __( 'The cleanup stopped early.', 'helix' ) );
						}
					} )
					.catch( ( e ) => {
						// Keep polling slowly on transient network errors; cron continues the job anyway.
						setAnnounce( errorMessage( e ) );
						window.setTimeout( step, 3000 );
					} );
			};
			step();
		},
		[ loadPreviews, onRunsChanged, shell ]
	);

	// Resume a cleanup that was running when the page was opened.
	useEffect( () => {
		const running = ( index.runs || [] ).find(
			( r ) => r.status === 'running' || r.status === 'queued'
		);
		if ( running && ! active ) {
			drive( running );
		}
		return () => {
			stop.current = true;
		};
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const start = ( cat ) => {
		setStarting( true );
		mntApi
			.run( cat.id )
			.then( ( res ) => {
				setTarget( null );
				drive( {
					id: res.run,
					job: res.job,
					category: cat.id,
					status: 'running',
					removed: 0,
					total: res.total,
				} );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setStarting( false ) );
	};

	const cancel = () => {
		if ( active ) {
			stop.current = true;
			mntApi.cancel( active.job ).finally( () => {
				setActive( null );
				onRunsChanged();
				loadPreviews( [ active.category ], true );
			} );
		}
	};

	const total = categories.reduce( ( n, c ) => n + ( ( previews[ c.id ] && previews[ c.id ].data && previews[ c.id ].data.count ) || 0 ), 0 );
	const allLoaded = categories.every( ( c ) => previews[ c.id ] && ! previews[ c.id ].loading );

	return (
		<div className="hlx-f-maintenance__stack">
			<LiveRegion message={ announce } />
			{ index.object_cache ? (
				<Callout tone="info" title={ __( 'Persistent object cache detected', 'helix' ) }>
					{ __( 'Live transients are kept in the object cache, not the database. Expired transient rows listed here are leftovers and safe to remove.', 'helix' ) }
				</Callout>
			) : null }
			{ ! index.gzip ? (
				<Callout tone="warning" title={ __( 'Backups will not be compressed', 'helix' ) }>
					{ __( 'The PHP zlib extension is missing, so backups are written as plain .sql files.', 'helix' ) }
				</Callout>
			) : null }
			{ allLoaded && total === 0 ? (
				<Card>
					<EmptyState
						compact
						illustration="success"
						title={ __( 'The database is already tidy', 'helix' ) }
						description={ __( 'No category has anything to remove right now. Counts refresh every 10 minutes, or when you press Refresh counts.', 'helix' ) }
						action={
							<Button variant="secondary" icon="refresh" onClick={ () => loadPreviews( categories.map( ( c ) => c.id ), true ) }>
								{ __( 'Refresh counts', 'helix' ) }
							</Button>
						}
					/>
				</Card>
			) : null }
			{ GROUPS.map( ( g ) => {
				const cats = categories.filter( ( c ) => c.group === g.id );
				if ( ! cats.length ) {
					return null;
				}
				return (
					<Card key={ g.id } padding="none" className="hlx-f-maintenance__group">
						<div className="hlx-f-maintenance__group-head">
							<h3>{ g.label }</h3>
						</div>
						<ul className="hlx-f-maintenance__rows">
							{ cats.map( ( cat ) => (
								<CategoryRow
									key={ cat.id }
									cat={ cat }
									preview={ previews[ cat.id ] }
									run={ active && active.category === cat.id ? active : null }
									busy={ !! active }
									onClean={ ( c, data ) => setTarget( { cat: c, data } ) }
									onRetry={ () => loadPreviews( [ cat.id ], true ) }
									onCancel={ cancel }
								/>
							) ) }
						</ul>
					</Card>
				);
			} ) }
			<CleanDialog
				target={ target }
				busy={ starting }
				keepBackups={ index.keep_backups || 5 }
				onClose={ () => setTarget( null ) }
				onConfirm={ start }
			/>
		</div>
	);
}

function TablesTab( { onOverhead } ) {
	const shell = useShell();
	const [ search, setSearch ] = useState( '' );
	const { data, error, loading, refetch } = useApi( () => mntApi.tables( { per_page: 200 } ), [] );
	const [ working, setWorking ] = useState( '' );
	const rows = useMemo( () => {
		const items = ( data && data.items ) || [];
		const q = search.trim().toLowerCase();
		return q ? items.filter( ( t ) => t.name.toLowerCase().indexOf( q ) !== -1 ) : items;
	}, [ data, search ] );
	useEffect( () => {
		if ( data && data.totals ) {
			onOverhead( data.totals.overhead );
		}
	}, [ data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const maintain = ( t ) => {
		setWorking( t.name );
		mntApi
			.optimize( t.name )
			.then( ( res ) => {
				shell.toast.success(
					res.action === 'optimize'
						? sprintf( /* translators: %s: table */ __( 'Optimized %s.', 'helix' ), t.name )
						: sprintf( /* translators: %s: table */ __( 'Index statistics refreshed for %s.', 'helix' ), t.name )
				);
				refetch();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setWorking( '' ) );
	};

	if ( error && ! data ) {
		return (
			<Card>
				<ErrorState error={ error } onRetry={ refetch } title={ __( 'Could not read the table list', 'helix' ) } />
			</Card>
		);
	}
	const totals = ( data && data.totals ) || { size: 0, overhead: 0, rows: 0 };
	return (
		<div className="hlx-f-maintenance__stack">
			<Callout tone="neutral" title={ __( 'How table maintenance works', 'helix' ) }>
				{ __( 'MyISAM and Aria tables are defragmented with OPTIMIZE TABLE, which locks the table for a moment. InnoDB tables manage free space themselves; for them Helix only runs ANALYZE TABLE to refresh index statistics, which is quick and safe on a live site.', 'helix' ) }
			</Callout>
			<Card padding="none">
				<div className="hlx-f-maintenance__toolbar">
					<SearchField
						value={ search }
						onChange={ setSearch }
						label={ __( 'Filter tables', 'helix' ) }
						placeholder={ __( 'Filter tables', 'helix' ) }
					/>
					<span className="hlx-f-maintenance__totals">
						{ loading && ! data ? (
							<Skeleton width={ 220 } height={ 14 } />
						) : (
							sprintf(
								/* translators: 1: tables, 2: size, 3: overhead */
								__( '%1$s tables · %2$s · %3$s overhead', 'helix' ),
								formatNumber( ( data && data.total ) || 0 ),
								formatBytes( totals.size ),
								formatBytes( totals.overhead )
							)
						) }
					</span>
				</div>
				<DataTable
					caption={ __( 'Database tables', 'helix' ) }
					loading={ loading && ! data }
					rows={ rows }
					rowKey={ ( r ) => r.name }
					defaultSort={ { key: 'size', order: 'desc' } }
					perPage={ 50 }
					maxHeight={ 560 }
					density="compact"
					columns={ [
						{
							key: 'name',
							label: __( 'Table', 'helix' ),
							sortable: true,
							primary: true,
							render: ( r ) => (
								<span className="hlx-f-maintenance__table-name">
									<code>{ r.name }</code>
									{ r.core ? <Tag tone="neutral">{ __( 'Core', 'helix' ) }</Tag> : null }
									{ r.helix ? <Tag tone="brand">Helix</Tag> : null }
								</span>
							),
						},
						{ key: 'engine', label: __( 'Engine', 'helix' ), sortable: true },
						{ key: 'rows', label: __( 'Rows', 'helix' ), sortable: true, numeric: true, render: ( r ) => formatNumber( r.rows ) },
						{ key: 'size', label: __( 'Size', 'helix' ), sortable: true, numeric: true, render: ( r ) => formatBytes( r.size ) },
						{
							key: 'overhead',
							label: __( 'Overhead', 'helix' ),
							sortable: true,
							numeric: true,
							render: ( r ) => ( r.overhead ? <strong>{ formatBytes( r.overhead ) }</strong> : <span className="hlx-f-maintenance__muted">—</span> ),
						},
						{
							key: 'action',
							label: __( 'Action', 'helix' ),
							hideLabel: true,
							align: 'right',
							render: ( r ) =>
								r.action ? (
									<Button
										size="sm"
										variant="ghost"
										loading={ working === r.name }
										disabled={ !! working }
										onClick={ () => maintain( r ) }
										aria-label={ sprintf(
											/* translators: 1: action, 2: table */
											__( '%1$s %2$s', 'helix' ),
											r.action === 'optimize' ? __( 'Optimize', 'helix' ) : __( 'Analyze', 'helix' ),
											r.name
										) }
									>
										{ r.action === 'optimize' ? __( 'Optimize', 'helix' ) : __( 'Analyze', 'helix' ) }
									</Button>
								) : null,
						},
					] }
					empty={
						<EmptyState
							compact
							illustration="search"
							title={ search ? __( 'No table matches this filter', 'helix' ) : __( 'No tables found', 'helix' ) }
							action={ search ? <Button variant="secondary" onClick={ () => setSearch( '' ) }>{ __( 'Clear filter', 'helix' ) }</Button> : null }
						/>
					}
				/>
			</Card>
		</div>
	);
}

function HistoryTab( { index, onChanged } ) {
	const shell = useShell();
	const labels = useMemo( () => {
		const out = {};
		( index.categories || [] ).forEach( ( c ) => ( out[ c.id ] = c.label ) );
		return out;
	}, [ index ] );
	const remove = ( b ) => {
		shell
			.confirm( {
				title: __( 'Delete this backup?', 'helix' ),
				message: __( 'The file is removed from the server. You can no longer restore the rows it contains.', 'helix' ),
				confirmLabel: __( 'Delete backup', 'helix' ),
				danger: true,
			} )
			.then( ( ok ) => {
				if ( ! ok ) {
					return;
				}
				mntApi
					.deleteBackup( b.id )
					.then( () => {
						shell.toast.success( __( 'Backup deleted.', 'helix' ) );
						onChanged();
					} )
					.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
			} );
	};
	return (
		<div className="hlx-f-maintenance__stack">
			<Card padding="none">
				<CardHeader
					title={ __( 'Backups', 'helix' ) }
					subtitle={ sprintf(
						/* translators: %d: number kept */
						__( 'Rows removed by each cleanup, as gzip-compressed SQL. The newest %d are kept.', 'helix' ),
						index.keep_backups || 5
					) }
				/>
				<DataTable
					caption={ __( 'Cleanup backups', 'helix' ) }
					rows={ index.backups || [] }
					defaultSort={ { key: 'created', order: 'desc' } }
					columns={ [
						{ key: 'created', label: __( 'Created', 'helix' ), sortable: true, render: ( b ) => <RelativeTime date={ b.created } /> },
						{ key: 'category', label: __( 'Category', 'helix' ), sortable: true, primary: true, render: ( b ) => labels[ b.category ] || b.category },
						{ key: 'rows', label: __( 'Rows', 'helix' ), numeric: true, sortable: true, render: ( b ) => formatNumber( b.rows ) },
						{ key: 'bytes', label: __( 'File size', 'helix' ), numeric: true, sortable: true, render: ( b ) => ( b.exists ? formatBytes( b.bytes ) : <Tag tone="warning">{ __( 'File missing', 'helix' ) }</Tag> ) },
						{
							key: 'actions',
							label: __( 'Actions', 'helix' ),
							hideLabel: true,
							align: 'right',
							render: ( b ) => (
								<span className="hlx-f-maintenance__actions">
									{ b.exists ? (
										<Button size="sm" variant="ghost" icon="download" href={ b.download_url } aria-label={ sprintf( /* translators: %s: file */ __( 'Download %s', 'helix' ), b.file ) }>
											{ __( 'Download', 'helix' ) }
										</Button>
									) : null }
									<Button size="sm" variant="ghost" icon="trash" onClick={ () => remove( b ) } aria-label={ sprintf( /* translators: %s: file */ __( 'Delete %s', 'helix' ), b.file ) } />
								</span>
							),
						},
					] }
					empty={
						<EmptyState
							compact
							title={ __( 'No backups yet', 'helix' ) }
							description={ __( 'A backup is written automatically the first time you clean a category.', 'helix' ) }
						/>
					}
				/>
				<p className="hlx-f-maintenance__footnote hlx-f-maintenance__footnote--pad">
					{ __( 'To restore, import the downloaded file into the same database with phpMyAdmin, WP-CLI (wp db import) or your host\'s database tool. Rows use INSERT IGNORE, so rows that still exist are left untouched.', 'helix' ) }
				</p>
			</Card>
			<Card padding="none">
				<CardHeader title={ __( 'Recent cleanups', 'helix' ) } subtitle={ __( 'The last 20 runs.', 'helix' ) } />
				<DataTable
					caption={ __( 'Recent cleanup runs', 'helix' ) }
					rows={ index.runs || [] }
					defaultSort={ { key: 'started', order: 'desc' } }
					columns={ [
						{ key: 'started', label: __( 'Started', 'helix' ), sortable: true, render: ( r ) => <RelativeTime date={ r.started } /> },
						{ key: 'label', label: __( 'Category', 'helix' ), sortable: true, primary: true },
						{ key: 'status', label: __( 'Status', 'helix' ), sortable: true, render: ( r ) => <Tag tone={ RUN_TONES[ r.status ] || 'neutral' } dot>{ RUN_LABELS[ r.status ] || r.status }</Tag> },
						{ key: 'removed', label: __( 'Removed', 'helix' ), numeric: true, sortable: true, render: ( r ) => formatNumber( r.removed ) },
						{ key: 'user', label: __( 'By', 'helix' ) },
						{ key: 'message', label: __( 'Note', 'helix' ), render: ( r ) => <span className="hlx-f-maintenance__note">{ r.message }</span> },
					] }
					empty={
						<EmptyState
							compact
							title={ __( 'No cleanups yet', 'helix' ) }
							description={ __( 'Runs appear here with what they removed and who started them.', 'helix' ) }
							action={ <Button variant="secondary" onClick={ () => setParams( { tab: undefined } ) }>{ __( 'Review categories', 'helix' ) }</Button> }
						/>
					}
				/>
			</Card>
		</div>
	);
}

export default function CleanupPage() {
	const shell = useShell();
	const route = useRoute();
	const tab = TABS.indexOf( route.params && route.params.tab ) !== -1 ? route.params.tab : 'categories';
	const { data: index, error, loading, refetch } = useApi( () => mntApi.cleanupIndex(), [] );
	const categories = useMemo( () => ( index && index.categories ) || [], [ index ] );
	const [ previews, loadPreviews ] = usePreviews( categories );
	const [ overhead, setOverhead ] = useState( null );

	useEffect( () => {
		shell.setPageTitle( __( 'Database cleanup', 'helix' ) );
		mntApi.tables( { per_page: 1 } ).then( ( t ) => setOverhead( t.totals.overhead ) ).catch( () => {} );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const sums = useMemo( () => {
		let items = 0;
		let bytes = 0;
		let pending = 0;
		categories.forEach( ( c ) => {
			const p = previews[ c.id ];
			if ( p && p.data ) {
				items += p.data.count;
				bytes += p.data.bytes;
			} else {
				pending++;
			}
		} );
		return { items, bytes, pending };
	}, [ categories, previews ] );

	const refreshAll = () => loadPreviews( categories.map( ( c ) => c.id ), true );
	const countsLoading = ! index || sums.pending > 0;

	if ( error && ! index ) {
		return (
			<div className="hlx-f-maintenance">
				<PageHeader title={ __( 'Database cleanup', 'helix' ) } />
				<Card>
					<ErrorState error={ error } onRetry={ refetch } title={ __( 'Could not load database cleanup', 'helix' ) } />
				</Card>
			</div>
		);
	}

	return (
		<div className="hlx-f-maintenance">
			<PageHeader
				title={ __( 'Database cleanup', 'helix' ) }
				description={ __( 'Preview what can be removed, then clean one category at a time. Every removed row is saved to a backup first.', 'helix' ) }
				actions={
					<Button variant="secondary" icon="refresh" onClick={ refreshAll } disabled={ ! index } loading={ !! index && sums.pending > 0 && Object.keys( previews ).length > 0 }>
						{ __( 'Refresh counts', 'helix' ) }
					</Button>
				}
			/>
			<Grid min={ 200 } className="hlx-f-maintenance__stats">
				<StatCard
					label={ __( 'Removable items', 'helix' ) }
					value={ formatNumber( sums.items ) }
					icon="broom"
					tone="neutral"
					loading={ countsLoading }
					hint={ __( 'Across all categories', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Space to reclaim', 'helix' ) }
					value={ formatBytes( sums.bytes ) }
					icon="database"
					tone="neutral"
					loading={ countsLoading }
					hint={ __( 'Estimated from column lengths', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Table overhead', 'helix' ) }
					value={ overhead === null ? '—' : formatBytes( overhead ) }
					icon="layers"
					tone="neutral"
					loading={ overhead === null }
					hint={ __( 'MyISAM tables only', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Backups kept', 'helix' ) }
					value={ index ? sprintf( '%d / %d', ( index.backups || [] ).length, index.keep_backups || 5 ) : '—' }
					icon="archive"
					tone="neutral"
					loading={ loading && ! index }
					hint={ __( 'Newest first', 'helix' ) }
				/>
			</Grid>
			<Tabs
				label={ __( 'Database cleanup sections', 'helix' ) }
				selected={ tab }
				onSelect={ ( id ) => setParams( { tab: id === 'categories' ? undefined : id } ) }
				tabs={ [
					{ id: 'categories', label: __( 'Categories', 'helix' ), count: countsLoading ? undefined : sums.items },
					{ id: 'tables', label: __( 'Tables', 'helix' ) },
					{ id: 'history', label: __( 'Backups and history', 'helix' ), count: index ? ( index.backups || [] ).length : undefined },
				] }
			>
				<div className="hlx-f-maintenance__panel">
				{ ! index ? (
					<div className="hlx-f-maintenance__stack">
						{ [ 0, 1, 2 ].map( ( i ) => (
							<Card key={ i } className="hlx-f-maintenance__skeleton">
								<Skeleton width={ 120 } height={ 14 } />
								{ [ 0, 1, 2 ].map( ( j ) => (
									<div key={ j } className="hlx-f-maintenance__skeleton-row">
										<Skeleton width="40%" height={ 14 } />
										<Skeleton width="65%" height={ 12 } />
									</div>
								) ) }
							</Card>
						) ) }
					</div>
				) : tab === 'tables' ? (
					<TablesTab onOverhead={ setOverhead } />
				) : tab === 'history' ? (
					<HistoryTab index={ index } onChanged={ refetch } />
				) : (
					<CategoriesTab index={ index } previews={ previews } loadPreviews={ loadPreviews } onRunsChanged={ refetch } />
				) }
				</div>
			</Tabs>
		</div>
	);
}
