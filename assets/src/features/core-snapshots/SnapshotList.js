/**
 * Snapshot History: score trend, filters, paginated list, selection for
 * comparison and delete with confirmation.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardHeader,
	EmptyState,
	IconButton,
	Modal,
	Pagination,
	Reveal,
	RelativeTime,
	Select,
	Table,
	TrendChart,
	useToast,
} from '../../components';
import {
	api,
	errorMessage,
	formatDate,
	formatDuration,
	formatNumber,
	navigate,
	setParams,
	toDate,
	useApi,
} from '../../app';
import { SNAPSHOT_TYPES, SCAN_STATUSES } from '../../app/labels';
import {
	MiniRing,
	SeverityCounts,
	SnapshotStatus,
	TypeBadge,
	UnavailableCard,
	asList,
	checksSummary,
	hasScore,
	snapshotName,
} from './parts';

const PER_PAGE = 15;

function TrendCard() {
	const { data, error, loading } = useApi(
		() => api.getSnapshots( { per_page: 30, status: 'complete' } ),
		[]
	);
	const points = useMemo( () => {
		const items = ( asList( data ).items || [] ).filter( ( s ) =>
			hasScore( s.score )
		);
		return items
			.slice()
			.sort( ( a, b ) => {
				const da = toDate( a.created_at );
				const db = toDate( b.created_at );
				return ( da ? da.getTime() : 0 ) - ( db ? db.getTime() : 0 );
			} )
			.map( ( s ) => ( {
				label: snapshotName( s ) + ' · ' + formatDate( s.created_at ),
				short: s.number
					? '#' + String( s.number ).replace( /^.*-0*/, '' )
					: formatDate( s.created_at, {
							month: 'short',
							day: 'numeric',
						} ),
				value: Number( s.score ),
			} ) );
	}, [ data ] );

	if ( error ) {
		return null;
	}
	const first = points.length ? points[ 0 ].value : null;
	const last = points.length ? points[ points.length - 1 ].value : null;
	const delta = points.length > 1 ? last - first : null;
	return (
		<Card className="hlx-snaps-trend">
			<CardHeader
				title={ __( 'Health score trend', 'helix' ) }
				subtitle={ __(
					'Completed snapshots, oldest to newest (0–100)',
					'helix'
				) }
				icon="trend"
				actions={
					delta !== null ? (
						<span
							className={
								'hlx-delta ' +
								( delta > 0
									? 'is-up'
									: delta < 0
										? 'is-down'
										: 'is-flat' )
							}
						>
							{ delta === 0
								? sprintf(
										/* translators: %s: number of snapshots */
										__(
											'No change over %s snapshots',
											'helix'
										),
										formatNumber( points.length )
									)
								: sprintf(
										/* translators: 1: signed score change, 2: number of snapshots */
										__(
											'%1$s points over %2$s snapshots',
											'helix'
										),
										( delta > 0 ? '+' : '' ) +
											formatNumber( delta ),
										formatNumber( points.length )
									) }
						</span>
					) : null
				}
			/>
			{ loading && ! data ? (
				<div className="hlx-snaps-trend__loading" aria-hidden="true" />
			) : null }
			{ ! loading || data ? (
				points.length > 1 ? (
					<TrendChart
						data={ points }
						valueLabel={ __( 'Health score', 'helix' ) }
						caption={ __(
							'Health score per snapshot',
							'helix'
						) }
					/>
				) : (
					<EmptyState
						compact
						illustration="scan"
						title={ __(
							'The trend appears after two scans',
							'helix'
						) }
						description={ __(
							'Each completed scan saves a numbered snapshot with its health score.',
							'helix'
						) }
						action={
							<Button variant="primary" icon="scan" to="scan">
								{ __( 'Run a scan', 'helix' ) }
							</Button>
						}
					/>
				)
			) : null }
		</Card>
	);
}

export default function SnapshotList( { params } ) {
	const toast = useToast();
	const page = Math.max( 1, parseInt( params.p, 10 ) || 1 );
	const type = params.type || '';
	const status = params.status || '';
	const [ selected, setSelected ] = useState( [] );
	const [ toDelete, setToDelete ] = useState( null );
	const [ deleting, setDeleting ] = useState( false );
	const [ refresh, setRefresh ] = useState( 0 );

	const { data, error, loading } = useApi(
		() =>
			api.getSnapshots( {
				page,
				per_page: PER_PAGE,
				type: type || undefined,
				status: status || undefined,
			} ),
		[ page, type, status, refresh ]
	);
	const list = asList( data, page, PER_PAGE );

	const toggle = ( row ) => {
		setSelected( ( cur ) => {
			if ( cur.find( ( s ) => s.id === row.id ) ) {
				return cur.filter( ( s ) => s.id !== row.id );
			}
			if ( cur.length >= 2 ) {
				return cur;
			}
			return [ ...cur, row ];
		} );
	};

	const compare = () => {
		if ( selected.length !== 2 ) {
			return;
		}
		const [ x, y ] = selected
			.slice()
			.sort(
				( a, b ) =>
					( toDate( a.created_at ) || 0 ) -
					( toDate( b.created_at ) || 0 )
			);
		navigate( 'snapshots', { view: 'compare', a: x.id, b: y.id } );
	};

	const confirmDelete = async () => {
		if ( ! toDelete ) {
			return;
		}
		setDeleting( true );
		try {
			await api.deleteSnapshot( toDelete.id );
			toast.success(
				sprintf(
					/* translators: %s: snapshot number */
					__( '%s was deleted.', 'helix' ),
					snapshotName( toDelete )
				)
			);
			setSelected( ( cur ) =>
				cur.filter( ( s ) => s.id !== toDelete.id )
			);
			setToDelete( null );
			if ( list.items.length === 1 && page > 1 ) {
				setParams( { p: page - 1 } );
			} else {
				setRefresh( ( n ) => n + 1 );
			}
		} catch ( e ) {
			toast.error(
				errorMessage(
					e,
					__( 'The snapshot could not be deleted.', 'helix' )
				)
			);
		}
		setDeleting( false );
	};

	const isSelected = ( row ) => !! selected.find( ( s ) => s.id === row.id );

	const columns = [
		{
			key: 'select',
			label: __( 'Select for comparison', 'helix' ),
			srOnly: true,
			width: 44,
			render: ( row ) => {
				const on = isSelected( row );
				const disabled =
					( ! on && selected.length >= 2 ) ||
					row.status !== 'complete';
				return (
					<input
						type="checkbox"
						className="hlx-checkbox"
						checked={ on }
						disabled={ disabled }
						onChange={ () => toggle( row ) }
						aria-label={ sprintf(
							/* translators: %s: snapshot number */
							__( 'Select %s for comparison', 'helix' ),
							snapshotName( row )
						) }
					/>
				);
			},
		},
		{
			key: 'number',
			label: __( 'Snapshot', 'helix' ),
			primary: true,
			render: ( row ) => (
				<span className="hlx-snaps-num">
					<strong>{ snapshotName( row ) }</strong>
					<span className="hlx-snaps-num__trigger">
						{ row.trigger === 'cron' || row.trigger === 'scheduled'
							? __( 'Scheduled', 'helix' )
							: __( 'Manual', 'helix' ) }
					</span>
				</span>
			),
		},
		{
			key: 'type',
			label: __( 'Type', 'helix' ),
			render: ( row ) => <TypeBadge type={ row.type } />,
			hideSmall: true,
		},
		{
			key: 'status',
			label: __( 'Status', 'helix' ),
			render: ( row ) => <SnapshotStatus status={ row.status } />,
		},
		{
			key: 'score',
			label: __( 'Score', 'helix' ),
			align: 'center',
			render: ( row ) => (
				<MiniRing score={ row.score } status={ row.overall_status } />
			),
		},
		{
			key: 'counts',
			label: __( 'Issues by severity', 'helix' ),
			render: ( row ) => (
				<SeverityCounts counts={ row.counts } size="sm" hideZero />
			),
			hideSmall: true,
		},
		{
			key: 'checks',
			label: __( 'Checks', 'helix' ),
			hideSmall: true,
			render: ( row ) => {
				const c = checksSummary( row.checks );
				return (
					<span className="hlx-snaps-checks">
						{ sprintf(
							/* translators: 1: passed checks, 2: total checks */
							__( '%1$s / %2$s passed', 'helix' ),
							formatNumber( c.pass ),
							formatNumber( c.total )
						) }
						{ c.failed ? (
							<span className="hlx-snaps-checks__fail">
								{ sprintf(
									/* translators: %s: number of failed checks */
									_n(
										'%s failed',
										'%s failed',
										c.failed,
										'helix'
									),
									formatNumber( c.failed )
								) }
							</span>
						) : null }
					</span>
				);
			},
		},
		{
			key: 'created_at',
			label: __( 'Created', 'helix' ),
			render: ( row ) => <RelativeTime date={ row.created_at } />,
		},
		{
			key: 'duration_ms',
			label: __( 'Duration', 'helix' ),
			hideSmall: true,
			render: ( row ) =>
				row.duration_ms ? <span className="hlx-nowrap">{ formatDuration( row.duration_ms ) }</span> : '—',
		},
		{
			key: 'actions',
			label: __( 'Actions', 'helix' ),
			srOnly: true,
			align: 'right',
			render: ( row ) => (
				<span className="hlx-snaps-actions">
					<IconButton
						icon="eye"
						size="sm"
						label={ sprintf(
							/* translators: %s: snapshot number */
							__( 'View %s', 'helix' ),
							snapshotName( row )
						) }
						onClick={ () =>
							navigate( 'snapshots', {
								view: 'detail',
								id: row.id,
							} )
						}
					/>
					<IconButton
						icon="download"
						size="sm"
						label={ sprintf(
							/* translators: %s: snapshot number */
							__( 'Export %s', 'helix' ),
							snapshotName( row )
						) }
						disabled={ row.status !== 'complete' }
						onClick={ () =>
							navigate( 'reports', { snapshot: row.id } )
						}
					/>
					<IconButton
						icon="trash"
						size="sm"
						className="hlx-btn--danger-ghost"
						label={ sprintf(
							/* translators: %s: snapshot number */
							__( 'Delete %s', 'helix' ),
							snapshotName( row )
						) }
						disabled={ row.status === 'running' }
						onClick={ () => setToDelete( row ) }
					/>
				</span>
			),
		},
	];

	const typeOptions = [
		{ value: '', label: __( 'All types', 'helix' ) },
		...SNAPSHOT_TYPES.map( ( t ) => ( {
			value: t.value,
			label: t.label.replace( / \(.*\)$/, '' ),
		} ) ),
	];
	const statusOptions = [
		{ value: '', label: __( 'All statuses', 'helix' ) },
		...[ 'complete', 'running', 'failed', 'cancelled' ].map( ( s ) => ( {
			value: s,
			label: SCAN_STATUSES[ s ].label,
		} ) ),
	];

	if ( error && ! data ) {
		return <UnavailableCard error={ error } />;
	}

	const filtered = !! ( type || status );

	return (
		<div className="hlx-stack hlx-stack--lg">
			<Reveal>
				<TrendCard key={ refresh } />
			</Reveal>

			<Card padding="none" className="hlx-snaps-listcard">
				<div className="hlx-snaps-toolbar">
					<div className="hlx-snaps-toolbar__filters">
						<Select
							label={ __( 'Type', 'helix' ) }
							value={ type }
							options={ typeOptions }
							onChange={ ( v ) =>
								setParams( { type: v, p: '' } )
							}
						/>
						<Select
							label={ __( 'Status', 'helix' ) }
							value={ status }
							options={ statusOptions }
							onChange={ ( v ) =>
								setParams( { status: v, p: '' } )
							}
						/>
						{ filtered ? (
							<Button
								variant="ghost"
								size="sm"
								icon="x"
								onClick={ () =>
									setParams( { type: '', status: '', p: '' } )
								}
							>
								{ __( 'Clear filters', 'helix' ) }
							</Button>
						) : null }
					</div>
					<div
						className={
							'hlx-snaps-compare' +
							( selected.length ? ' is-active' : '' )
						}
					>
						<span
							className="hlx-snaps-compare__hint"
							role="status"
							aria-live="polite"
						>
							{ selected.length === 0
								? __(
										'Select two completed snapshots to compare them.',
										'helix'
									)
								: selected.length === 1
									? sprintf(
											/* translators: %s: snapshot number */
											__(
												'%s selected. Select one more.',
												'helix'
											),
											snapshotName( selected[ 0 ] )
										)
									: sprintf(
											/* translators: 1: snapshot number, 2: snapshot number */
											__(
												'%1$s and %2$s selected.',
												'helix'
											),
											snapshotName( selected[ 0 ] ),
											snapshotName( selected[ 1 ] )
										) }
						</span>
						{ selected.length ? (
							<Button
								variant="ghost"
								size="sm"
								onClick={ () => setSelected( [] ) }
							>
								{ __( 'Clear', 'helix' ) }
							</Button>
						) : null }
						<Button
							variant="primary"
							size="sm"
							icon="layers"
							disabled={ selected.length !== 2 }
							onClick={ compare }
						>
							{ __( 'Compare', 'helix' ) }
						</Button>
					</div>
				</div>
				<Table
					caption={ __( 'Snapshots', 'helix' ) }
					columns={ columns }
					rows={ list.items }
					loading={ loading }
					onRowClick={ ( row ) =>
						navigate( 'snapshots', { view: 'detail', id: row.id } )
					}
					rowClassName={ ( row ) =>
						isSelected( row ) ? 'is-selected' : ''
					}
					emptyMessage={
						filtered
							? __(
									'No snapshots match these filters.',
									'helix'
								)
							: __(
									'No snapshots yet. Run a scan to create the first one.',
									'helix'
								)
					}
				/>
				<div className="hlx-snaps-pagination">
					<Pagination
						page={ list.page }
						pages={ list.pages }
						total={ list.total }
						perPage={ list.perPage }
						label={ __( 'Snapshot pages', 'helix' ) }
						onChange={ ( p ) => setParams( { p: p > 1 ? p : '' } ) }
					/>
				</div>
			</Card>

			<Modal
				open={ !! toDelete }
				onClose={ () => ! deleting && setToDelete( null ) }
				role="alertdialog"
				size="sm"
				title={ __( 'Delete snapshot?', 'helix' ) }
				description={
					toDelete
						? sprintf(
								/* translators: 1: snapshot number, 2: creation date */
								__(
									'%1$s from %2$s and its exports will be deleted permanently. Issues stay in the issue list; their link to this snapshot is removed.',
									'helix'
								),
								snapshotName( toDelete ),
								formatDate( toDelete.created_at )
							)
						: ''
				}
				footer={
					<>
						<Button
							variant="secondary"
							onClick={ () => setToDelete( null ) }
							disabled={ deleting }
						>
							{ __( 'Cancel', 'helix' ) }
						</Button>
						<Button
							variant="danger"
							icon="trash"
							loading={ deleting }
							onClick={ confirmDelete }
						>
							{ __( 'Delete snapshot', 'helix' ) }
						</Button>
					</>
				}
			>
				<p className="hlx-muted">
					{ __(
						'Snapshot numbers are never reused.',
						'helix'
					) }
				</p>
			</Modal>
		</div>
	);
}
