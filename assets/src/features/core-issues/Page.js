/**
 * Issues & Errors: every issue Helix has recorded, with filters that
 * live in the URL (so dashboard cards deep-link, e.g. ?severity=critical),
 * debounced search by number or title, sorting, pagination, bulk status
 * changes, the shared IssueDrawer and a CSV export of the current filter.
 *
 * URL parameters: severity (comma list), status (active|all|<status>), cat,
 * confidence, type, search, orderby, order, paged, per_page, issue.
 * (`category` is not used here because ?category= opens the category view.)
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	ConfidenceBadge,
	CountUp,
	EmptyState,
	ErrorState,
	Icon,
	LiveRegion,
	PageHeader,
	Pagination,
	RelativeTime,
	Reveal,
	SearchInput,
	Select,
	SeverityBadge,
	StatusBadge,
	Table,
	useToast,
	useId,
} from '../../components';
import {
	api,
	useApi,
	useRoute,
	setParams,
	errorMessage,
	isMissingRoute,
	formatNumber,
} from '../../app';
import {
	CATEGORIES,
	CONFIDENCES,
	ISSUE_STATUSES,
	ISSUE_TYPES,
	SEVERITIES,
	categoryLabel,
} from '../../app/labels';
import {
	buildCsv,
	downloadText,
	fetchAllIssues,
	EXPORT_CAP,
} from './csv';
import IssueDrawer from './TriageDrawer';
import CategoryPage from './CategoryPage';
import '../core-shared/style.scss';
import './style.scss';

const SEVERITY_VALUES = SEVERITIES.map( ( s ) => s.value );
const STATUS_VALUES = ISSUE_STATUSES.map( ( s ) => s.value );
const CATEGORY_VALUES = CATEGORIES.map( ( c ) => c.slug );
const CONFIDENCE_VALUES = CONFIDENCES.map( ( c ) => c.value );
const PILLAR_LABELS = ( window.helixData && window.helixData.pillars ) || {};
const PILLAR_VALUES = Object.keys( PILLAR_LABELS );
const TYPE_VALUES = Object.keys( ISSUE_TYPES );
const ORDERBY = [
	'severity',
	'last_detected',
	'first_detected',
	'occurrence_count',
	'number',
];
const PER_PAGE = [ 20, 50, 100 ];

function listParam( value, allowed, upper = false ) {
	return String( value || '' )
		.split( ',' )
		.map( ( v ) =>
			upper ? v.trim().toUpperCase() : v.trim().toLowerCase()
		)
		.filter( ( v ) => allowed.includes( v ) );
}

/**
 * Normalised filter state from URL parameters.
 *
 * @param {Object} params Route params.
 */
function readFilters( params ) {
	const p = params || {};
	let status = String( p.status || 'active' ).toLowerCase();
	if (
		status !== 'active' &&
		status !== 'all' &&
		! STATUS_VALUES.includes( status )
	) {
		status = 'active';
	}
	const orderby = ORDERBY.includes( p.orderby ) ? p.orderby : 'severity';
	const order = p.order === 'asc' ? 'asc' : 'desc';
	const perPage = PER_PAGE.includes( parseInt( p.per_page, 10 ) )
		? parseInt( p.per_page, 10 )
		: 20;
	return {
		severity: listParam( p.severity, SEVERITY_VALUES ),
		status,
		category: listParam( p.cat, CATEGORY_VALUES )[ 0 ] || '',
		confidence: listParam( p.confidence, CONFIDENCE_VALUES )[ 0 ] || '',
		pillar: listParam( p.pillar, PILLAR_VALUES )[ 0 ] || '',
		type: listParam( p.type, TYPE_VALUES, true )[ 0 ] || '',
		search: String( p.search || '' ).slice( 0, 190 ),
		orderby,
		order,
		page: Math.max( 1, parseInt( p.paged, 10 ) || 1 ),
		perPage,
		issue: parseInt( p.issue, 10 ) || null,
	};
}

/**
 * GET /issues query (without paging) for a filter state.
 *
 * @param {Object} f                    Filters.
 * @param {Object} options              { withSeverity }.
 * @param          options.withSeverity
 */
function toQuery( f, { withSeverity = true } = {} ) {
	return {
		severity: withSeverity && f.severity.length ? f.severity : undefined,
		status: f.status === 'all' ? undefined : f.status,
		category: f.category || undefined,
		confidence: f.confidence || undefined,
		pillar: f.pillar || undefined,
		type: f.type || undefined,
		search: f.search || undefined,
	};
}

function isFiltered( f ) {
	return (
		f.severity.length > 0 ||
		f.status !== 'active' ||
		!! f.category ||
		!! f.confidence ||
		!! f.pillar ||
		!! f.type ||
		!! f.search
	);
}

function SeverityChips( { selected, counts, onToggle, onClear } ) {
	return (
		<div
			className="hlx-issues-sev"
			role="group"
			aria-label={ __( 'Filter by severity', 'helix' ) }
		>
			<button
				type="button"
				className={
					'hlx-sev-chip hlx-sev-chip--all' +
					( ! selected.length ? ' is-on' : '' )
				}
				aria-pressed={ ! selected.length ? 'true' : 'false' }
				onClick={ onClear }
			>
				<Icon name="layers" size={ 14 } />
				<span>{ __( 'All severities', 'helix' ) }</span>
			</button>
			{ SEVERITIES.map( ( s ) => {
				const on = selected.includes( s.value );
				const count = counts ? counts[ s.value ] : undefined;
				return (
					<button
						key={ s.value }
						type="button"
						className={
							`hlx-sev-chip hlx-sev-chip--${ s.value }` +
							( on ? ' is-on' : '' )
						}
						aria-pressed={ on ? 'true' : 'false' }
						onClick={ () => onToggle( s.value ) }
					>
						<span
							className="hlx-sev-chip__shape"
							aria-hidden="true"
						>
							<Icon
								name={ s.shape }
								size={ 12 }
								strokeWidth={ 0 }
							/>
						</span>
						<span>{ s.label }</span>
						{ count !== undefined ? (
							<span className="hlx-sev-chip__count">
								<span className="screen-reader-text">
									{ __( 'Matching issues:', 'helix' ) +
										' ' }
								</span>
								{ formatNumber( count ) }
							</span>
						) : null }
						{ on ? (
							<Icon
								name="check"
								size={ 12 }
								className="hlx-sev-chip__tick"
							/>
						) : null }
					</button>
				);
			} ) }
		</div>
	);
}

function SelectBox( { checked, indeterminate, onChange, label } ) {
	const ref = useRef( null );
	const id = useId( 'hlx-issue-select' );
	useEffect( () => {
		if ( ref.current ) {
			ref.current.indeterminate = !! indeterminate;
		}
	}, [ indeterminate ] );
	return (
		<label className="hlx-issues-check" htmlFor={ id }>
			<input
				ref={ ref }
				id={ id }
				type="checkbox"
				checked={ !! checked }
				onChange={ ( e ) => onChange( e.target.checked ) }
			/>
			<span className="screen-reader-text">{ label }</span>
		</label>
	);
}

function IssuesTriage() {
	const toast = useToast();
	const route = useRoute();
	const f = useMemo( () => readFilters( route.params ), [ route.params ] );
	const [ refreshKey, setRefreshKey ] = useState( 0 );
	const [ selected, setSelected ] = useState( [] );
	const [ bulkStatus, setBulkStatus ] = useState( 'resolved' );
	const [ bulkSaving, setBulkSaving ] = useState( false );
	const [ exporting, setExporting ] = useState( null );
	const [ openRow, setOpenRow ] = useState( null );

	const query = useMemo( () => toQuery( f ), [ f ] );
	const queryKey = JSON.stringify( query );

	const list = useApi(
		() =>
			api.getIssues( {
				...query,
				page: f.page,
				per_page: f.perPage,
				orderby: f.orderby,
				order: f.order,
			} ),
		[ queryKey, f.page, f.perPage, f.orderby, f.order, refreshKey ]
	);

	// Severity facet counts for the other filters (one tiny request per severity).
	const facetQuery = useMemo(
		() => toQuery( f, { withSeverity: false } ),
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ f.status, f.category, f.confidence, f.pillar, f.type, f.search ]
	);
	const facetKey = JSON.stringify( facetQuery );
	const facets = useApi(
		() =>
			Promise.all(
				SEVERITY_VALUES.map( ( s ) =>
					api
						.getIssues( {
							...facetQuery,
							severity: s,
							per_page: 1,
						} )
						.then( ( r ) => [ s, ( r && r.total ) || 0 ] )
				)
			).then( ( pairs ) =>
				pairs.reduce( ( o, [ k, v ] ) => {
					o[ k ] = v;
					return o;
				}, {} )
			),
		[ facetKey, refreshKey ]
	);

	// Clear the selection when the visible set changes.
	useEffect( () => {
		setSelected( [] );
	}, [ queryKey, f.page, f.perPage, f.orderby, f.order ] );

	const rows = ( list.data && list.data.items ) || [];
	const total = list.data ? list.data.total || 0 : 0;
	const pages = list.data ? list.data.pages || 1 : 1;

	// Out-of-range page (e.g. after a bulk change): go to the last page.
	useEffect( () => {
		if ( list.data && f.page > 1 && f.page > pages ) {
			setParams( { paged: pages > 1 ? pages : '' } );
		}
	}, [ list.data, f.page, pages ] );

	const update = ( changes, resetPage = true ) => {
		const next = { ...changes };
		if ( resetPage ) {
			next.paged = '';
		}
		setParams( next );
	};

	const toggleSeverity = ( s ) => {
		const set = f.severity.includes( s )
			? f.severity.filter( ( x ) => x !== s )
			: [ ...f.severity, s ];
		update( {
			severity: SEVERITY_VALUES.filter( ( x ) => set.includes( x ) ).join(
				','
			),
		} );
	};

	const resetFilters = () =>
		update( {
			severity: '',
			status: '',
			cat: '',
			confidence: '',
			pillar: '',
			type: '',
			search: '',
		} );

	const openIssue = ( row ) => {
		setOpenRow( row );
		setParams( { issue: row.id } );
	};
	const closeIssue = () => setParams( { issue: '' } );

	const pageIds = rows.map( ( r ) => r.id );
	const allOnPage =
		pageIds.length > 0 &&
		pageIds.every( ( id ) => selected.includes( id ) );
	const someOnPage = pageIds.some( ( id ) => selected.includes( id ) );

	const applyBulk = async () => {
		if ( ! selected.length ) {
			return;
		}
		setBulkSaving( true );
		try {
			const res = await api.bulkUpdateIssues( selected, bulkStatus );
			const n =
				res && res.updated !== undefined
					? Number( res.updated )
					: selected.length;
			const label =
				( ISSUE_STATUSES.find( ( s ) => s.value === bulkStatus ) || {} )
					.label || bulkStatus;
			toast.success(
				sprintf(
					/* translators: 1: number of issues, 2: status label */
					_n(
						'%1$d issue marked as %2$s.',
						'%1$d issues marked as %2$s.',
						n,
						'helix'
					),
					n,
					label
				)
			);
			setSelected( [] );
			setRefreshKey( ( k ) => k + 1 );
		} catch ( e ) {
			toast.error(
				errorMessage(
					e,
					__( 'The issues could not be updated.', 'helix' )
				)
			);
		}
		setBulkSaving( false );
	};

	const exportCsv = async () => {
		setExporting( { done: 0, total } );
		try {
			const { items, total: all } = await fetchAllIssues(
				{ ...query, orderby: f.orderby, order: f.order },
				( done, t ) => setExporting( { done, total: t } )
			);
			const csv = buildCsv( items, [
				__( 'Number', 'helix' ),
				__( 'Severity', 'helix' ),
				__( 'Confidence', 'helix' ),
				__( 'Status', 'helix' ),
				__( 'Category', 'helix' ),
				__( 'Type', 'helix' ),
				__( 'Title', 'helix' ),
				__( 'First detected (UTC)', 'helix' ),
				__( 'Last detected (UTC)', 'helix' ),
				__( 'Occurrences', 'helix' ),
				__( 'Detections', 'helix' ),
				__( 'How to resolve', 'helix' ),
			] );
			const stamp = new Date().toISOString().slice( 0, 10 );
			downloadText( csv, `helix-issues-${ stamp }.csv` );
			toast.success(
				all > EXPORT_CAP
					? sprintf(
							/* translators: 1: exported rows, 2: total matching */
							__(
								'Exported the first %1$s of %2$s issues.',
								'helix'
							),
							formatNumber( items.length ),
							formatNumber( all )
						)
					: sprintf(
							/* translators: %s: number of issues */
							__( 'Exported %s issues to CSV.', 'helix' ),
							formatNumber( items.length )
						)
			);
		} catch ( e ) {
			toast.error(
				errorMessage( e, __( 'Export failed.', 'helix' ) )
			);
		}
		setExporting( null );
	};

	const columns = [
		{
			key: 'select',
			label: (
				<SelectBox
					checked={ allOnPage }
					indeterminate={ ! allOnPage && someOnPage }
					onChange={ ( on ) =>
						setSelected( ( prev ) =>
							on
								? Array.from(
										new Set( [ ...prev, ...pageIds ] )
									)
								: prev.filter(
										( id ) => ! pageIds.includes( id )
									)
						)
					}
					label={ __(
						'Select all issues on this page',
						'helix'
					) }
				/>
			),
			className: 'hlx-col-select',
			render: ( r ) => (
				<SelectBox
					checked={ selected.includes( r.id ) }
					onChange={ ( on ) =>
						setSelected( ( prev ) =>
							on
								? [ ...prev, r.id ]
								: prev.filter( ( id ) => id !== r.id )
						)
					}
					label={ sprintf(
						/* translators: %s: issue number */
						__( 'Select %s', 'helix' ),
						r.number
					) }
				/>
			),
		},
		{
			key: 'number',
			label: __( 'ID', 'helix' ),
			sortable: true,
			className: 'hlx-col-number',
			render: ( r ) => (
				<code className="hlx-issue-number">{ r.number }</code>
			),
		},
		{
			key: 'severity',
			label: __( 'Severity', 'helix' ),
			sortable: true,
			render: ( r ) => (
				<SeverityBadge
					severity={ r.severity }
					status={ r.status }
					size="sm"
				/>
			),
		},
		{
			key: 'title',
			label: __( 'Issue', 'helix' ),
			primary: true,
			className: 'hlx-col-title',
			render: ( r ) => (
				<span className="hlx-issues-title">
					<span className="hlx-issue-title">{ r.title }</span>
					<span className="hlx-issues-title__meta">
						{ r.category_label || categoryLabel( r.category ) }
						{ r.type &&
						( ISSUE_TYPES[ r.type ] || r.type ) !==
							( r.category_label || categoryLabel( r.category ) )
							? ' · ' + ( ISSUE_TYPES[ r.type ] || r.type )
							: '' }
					</span>
				</span>
			),
		},
		{
			key: 'pillar',
			label: __( 'Pillar', 'helix' ),
			hideSmall: true,
			render: ( r ) =>
				r.pillar ? (
					<span className="hlx-issues-pillar">
						{ ( ( window.helixData && window.helixData.pillars ) || {} )[ r.pillar ] || r.pillar }
					</span>
				) : (
					<span className="hlx-muted">—</span>
				),
		},
		{
			key: 'confidence',
			label: __( 'Confidence', 'helix' ),
			hideSmall: true,
			render: ( r ) => (
				<ConfidenceBadge confidence={ r.confidence } size="sm" />
			),
		},
		{
			key: 'status',
			label: __( 'Status', 'helix' ),
			render: ( r ) => (
				<StatusBadge status={ r.status } type="issue" size="sm" />
			),
		},
		{
			key: 'last_detected',
			label: __( 'Last seen', 'helix' ),
			sortable: true,
			hideSmall: true,
			render: ( r ) => <RelativeTime date={ r.last_detected } />,
		},
		{
			key: 'occurrence_count',
			label: __( 'Seen', 'helix' ),
			sortable: true,
			align: 'end',
			hideSmall: true,
			render: ( r ) => formatNumber( r.occurrence_count || 0 ),
		},
	];

	const statusOptions = [
		{
			value: 'active',
			label: __(
				'Active (new, open, investigating, reopened)',
				'helix'
			),
		},
		{ value: 'all', label: __( 'All statuses', 'helix' ) },
		...ISSUE_STATUSES.map( ( s ) => ( {
			value: s.value,
			label: s.label,
		} ) ),
	];
	const categoryOptions = [
		{ value: '', label: __( 'All categories', 'helix' ) },
		...CATEGORIES.map( ( c ) => ( { value: c.slug, label: c.label } ) ),
	];
	const confidenceOptions = [
		{ value: '', label: __( 'Any confidence', 'helix' ) },
		...CONFIDENCES.map( ( c ) => ( { value: c.value, label: c.label } ) ),
	];
	const pillarOptions = [
		{ value: '', label: __( 'All areas', 'helix' ) },
		...PILLAR_VALUES.map( ( v ) => ( { value: v, label: PILLAR_LABELS[ v ] } ) ),
	];
	const typeOptions = [
		{ value: '', label: __( 'All types', 'helix' ) },
		...TYPE_VALUES.map( ( t ) => ( {
			value: t,
			label: `${ ISSUE_TYPES[ t ] } (HLX-${ t })`,
		} ) ),
	];
	const sortOptions = [
		{ value: 'severity', label: __( 'Severity', 'helix' ) },
		{
			value: 'last_detected',
			label: __( 'Last detected', 'helix' ),
		},
		{
			value: 'first_detected',
			label: __( 'First detected', 'helix' ),
		},
		{
			value: 'occurrence_count',
			label: __( 'Occurrences', 'helix' ),
		},
		{ value: 'number', label: __( 'Issue number', 'helix' ) },
	];

	const filtered = isFiltered( f );
	const missing = list.error && isMissingRoute( list.error );
	const facetTotal = facets.data
		? SEVERITY_VALUES.reduce( ( s, k ) => s + ( facets.data[ k ] || 0 ), 0 )
		: null;

	const announcement = list.loading
		? ''
		: sprintf(
				/* translators: %s: number of issues */
				_n(
					'%s issue matches the filters.',
					'%s issues match the filters.',
					total,
					'helix'
				),
				formatNumber( total )
			);

	const headerActions = (
		<>
			<Button
				variant="secondary"
				icon="download"
				onClick={ exportCsv }
				loading={ !! exporting }
				disabled={ ! total || !! exporting }
			>
				{ exporting
					? sprintf(
							/* translators: 1: fetched, 2: total */
							__( 'Exporting %1$s/%2$s…', 'helix' ),
							formatNumber( exporting.done ),
							formatNumber( exporting.total || 0 )
						)
					: __( 'Export CSV', 'helix' ) }
			</Button>
			<Button variant="secondary" icon="scan" to="scan">
				{ __( 'Run diagnostics', 'helix' ) }
			</Button>
		</>
	);

	let body;
	if ( missing ) {
		body = (
			<EmptyState
				illustration="error"
				title={ __( 'The issues API is not available', 'helix' ) }
				description={ __(
					'The REST route for issues is not registered on this site.',
					'helix'
				) }
			/>
		);
	} else if ( list.error && ! list.data ) {
		body = <ErrorState error={ list.error } onRetry={ list.refetch } />;
	} else if ( ! list.loading && list.data && ! total && filtered ) {
		body = (
			<EmptyState
				illustration="search"
				title={ __( 'No issues match these filters', 'helix' ) }
				description={ __(
					'Try another severity or status, or clear the search.',
					'helix'
				) }
				action={
					<Button
						variant="primary"
						icon="refresh"
						onClick={ resetFilters }
					>
						{ __( 'Reset filters', 'helix' ) }
					</Button>
				}
			/>
		);
	} else if ( ! list.loading && list.data && ! total ) {
		body = (
			<EmptyState
				illustration="success"
				title={ __( 'No active issues', 'helix' ) }
				description={ __(
					'Nothing is open right now. This only covers what the scans could check, so run diagnostics regularly and review the scan limitations.',
					'helix'
				) }
				action={
					<Button variant="primary" icon="scan" to="scan">
						{ __( 'Run diagnostics', 'helix' ) }
					</Button>
				}
				secondary={
					<Button
						variant="ghost"
						onClick={ () => update( { status: 'all' } ) }
					>
						{ __( 'Show resolved and ignored', 'helix' ) }
					</Button>
				}
			/>
		);
	} else {
		body = (
			<>
				{ list.error ? (
					<div className="hlx-notice hlx-notice--error hlx-issues-table__err">
						<Icon name="alert-triangle" size={ 16 } />
						<span>{ errorMessage( list.error ) }</span>
						<Button
							size="sm"
							variant="secondary"
							onClick={ list.refetch }
						>
							{ __( 'Retry', 'helix' ) }
						</Button>
					</div>
				) : null }
				<Table
					columns={ columns }
					rows={ rows }
					caption={ __(
						'Issues matching the current filters',
						'helix'
					) }
					sort={ { key: f.orderby, order: f.order } }
					onSort={ ( s ) =>
						update( {
							orderby: s.key === 'severity' ? '' : s.key,
							order: s.order === 'asc' ? 'asc' : '',
						} )
					}
					onRowClick={ openIssue }
					rowLabel={ ( r ) =>
						sprintf(
							/* translators: 1: issue number, 2: issue title */
							__( 'Open %1$s: %2$s', 'helix' ),
							r.number,
							r.title
						)
					}
					rowClassName={ ( r ) =>
						'hlx-row--' +
						r.severity +
						( selected.includes( r.id ) ? ' is-selected' : '' )
					}
					loading={ list.loading }
					skeletonRows={ 8 }
				/>
				<div className="hlx-issues-table__foot">
					<Pagination
						page={ list.data ? list.data.page || f.page : f.page }
						pages={ pages }
						total={ list.data ? total : undefined }
						perPage={ f.perPage }
						onChange={ ( n ) => {
							update( { paged: n > 1 ? n : '' }, false );
							window.scrollTo( 0, 0 );
						} }
						label={ __( 'Issue pages', 'helix' ) }
					/>
					<Select
						label={ __( 'Per page', 'helix' ) }
						value={ String( f.perPage ) }
						options={ PER_PAGE.map( ( n ) => ( {
							value: String( n ),
							label: String( n ),
						} ) ) }
						onChange={ ( v ) =>
							update( { per_page: v === '20' ? '' : v } )
						}
						className="hlx-issues-table__per"
					/>
				</div>
			</>
		);
	}

	return (
		<div className="hlx-page hlx-issues-page hlx-stack hlx-stack--lg">
			<PageHeader
				icon="bug"
				eyebrow={ __( 'Findings', 'helix' ) }
				title={ __( 'Issues', 'helix' ) }
				description={ __(
					'Every problem Helix has found, numbered and tracked across scans. Filter, search, open an issue for evidence and advice, and change its status.',
					'helix'
				) }
				actions={ headerActions }
			/>

			<LiveRegion message={ announcement } />

			<Reveal stagger className="hlx-issues-summary">
				<div className="hlx-issues-summary__total">
					<span className="hlx-issues-summary__num">
						{ list.data ? <CountUp value={ total } /> : '—' }
					</span>
					<span className="hlx-issues-summary__label">
						{ filtered
							? __( 'matching issues', 'helix' )
							: __( 'active issues', 'helix' ) }
					</span>
				</div>
				{ SEVERITIES.map( ( s ) => {
					const c = facets.data ? facets.data[ s.value ] || 0 : null;
					const pct = facetTotal ? ( c || 0 ) / facetTotal : 0;
					const on =
						f.severity.length === 1 && f.severity[ 0 ] === s.value;
					return (
						<button
							type="button"
							key={ s.value }
							className={
								`hlx-issues-summary__sev hlx-issues-summary__sev--${ s.value }` +
								( on ? ' is-on' : '' )
							}
							aria-pressed={ on ? 'true' : 'false' }
							onClick={ () =>
								update( { severity: on ? '' : s.value } )
							}
						>
							<span className="screen-reader-text">
								{ __( 'Show only', 'helix' ) + ' ' }
							</span>
							<SeverityBadge
								severity={ s.value }
								size="sm"
								pulse={ false }
							/>
							<span className="hlx-issues-summary__count">
								{ c === null ? '—' : <CountUp value={ c } /> }
							</span>
							<span
								className="hlx-issues-summary__bar"
								aria-hidden="true"
							>
								<span
									className={ 'hlx-fill--' + s.value }
									style={ { transform: `scaleX(${ pct })` } }
								/>
							</span>
						</button>
					);
				} ) }
			</Reveal>

			<Card className="hlx-issues-filters" padding="md">
				<div className="hlx-issues-filters__top">
					<SearchInput
						value={ f.search }
						onChange={ ( v ) => update( { search: v.trim() } ) }
						label={ __(
							'Search issues by number or title',
							'helix'
						) }
						placeholder={ __(
							'Search HLX-SEC-000012 or a title…',
							'helix'
						) }
						className="hlx-issues-filters__search"
					/>
					<SeverityChips
						selected={ f.severity }
						counts={ facets.data }
						onToggle={ toggleSeverity }
						onClear={ () => update( { severity: '' } ) }
					/>
				</div>
				<div className="hlx-issues-filters__row">
					<Select
						label={ __( 'Status', 'helix' ) }
						value={ f.status }
						options={ statusOptions }
						onChange={ ( v ) =>
							update( { status: v === 'active' ? '' : v } )
						}
					/>
					<Select
						label={ __( 'Category', 'helix' ) }
						value={ f.category }
						options={ categoryOptions }
						onChange={ ( v ) => update( { cat: v } ) }
					/>
					<Select
						label={ __( 'Confidence', 'helix' ) }
						value={ f.confidence }
						options={ confidenceOptions }
						onChange={ ( v ) => update( { confidence: v } ) }
					/>
					<Select
						label={ __( 'Area', 'helix' ) }
						value={ f.pillar }
						options={ pillarOptions }
						onChange={ ( v ) => update( { pillar: v } ) }
					/>
					<Select
						label={ __( 'Type', 'helix' ) }
						value={ f.type }
						options={ typeOptions }
						onChange={ ( v ) => update( { type: v } ) }
					/>
					<Select
						label={ __( 'Sort by', 'helix' ) }
						value={ f.orderby }
						options={ sortOptions }
						onChange={ ( v ) =>
							update( { orderby: v === 'severity' ? '' : v } )
						}
					/>
					<div className="hlx-field hlx-issues-filters__order">
						<span className="hlx-field__label" aria-hidden="true">
							{ __( 'Order', 'helix' ) }
						</span>
						<Button
							variant="secondary"
							icon={
								f.order === 'asc' ? 'arrow-up' : 'arrow-down'
							}
							onClick={ () =>
								update( {
									order: f.order === 'asc' ? '' : 'asc',
								} )
							}
							aria-label={
								f.order === 'asc'
									? __(
											'Ascending order. Switch to descending',
											'helix'
										)
									: __(
											'Descending order. Switch to ascending',
											'helix'
										)
							}
						>
							{ f.order === 'asc'
								? __( 'Ascending', 'helix' )
								: __( 'Descending', 'helix' ) }
						</Button>
					</div>
				</div>
				{ filtered ? (
					<div className="hlx-issues-filters__active">
						<Icon name="filter" size={ 14 } />
						<span>
							{ list.data
								? sprintf(
										/* translators: %s: number of issues */
										_n(
											'%s issue matches.',
											'%s issues match.',
											total,
											'helix'
										),
										formatNumber( total )
									)
								: __( 'Filtering…', 'helix' ) }
						</span>
						<button
							type="button"
							className="hlx-linkbtn"
							onClick={ resetFilters }
						>
							{ __( 'Reset filters', 'helix' ) }
						</button>
					</div>
				) : null }
			</Card>

			{ selected.length ? (
				<div
					className="hlx-issues-bulk hlx-fade-in"
					role="region"
					aria-label={ __( 'Bulk actions', 'helix' ) }
				>
					<span className="hlx-issues-bulk__count">
						<Icon name="check-circle" size={ 16 } />
						{ sprintf(
							/* translators: %s: number of selected issues */
							_n(
								'%s selected',
								'%s selected',
								selected.length,
								'helix'
							),
							formatNumber( selected.length )
						) }
					</span>
					<Select
						label={ __( 'New status', 'helix' ) }
						hideLabel
						value={ bulkStatus }
						options={ ISSUE_STATUSES.filter(
							( s ) => s.value !== 'new'
						).map( ( s ) => ( {
							value: s.value,
							label: s.label,
						} ) ) }
						onChange={ setBulkStatus }
					/>
					<Button
						variant="primary"
						icon="check"
						onClick={ applyBulk }
						loading={ bulkSaving }
					>
						{ __( 'Apply status', 'helix' ) }
					</Button>
					<Button variant="ghost" onClick={ () => setSelected( [] ) }>
						{ __( 'Clear selection', 'helix' ) }
					</Button>
				</div>
			) : null }

			<Card padding="none" className="hlx-issues-table">
				{ body }
			</Card>

			<p className="hlx-footnote">
				<Icon name="info" size={ 14 } />
				<span>
					{ __(
						'Issues come from the checks that could run. Some errors are never written to a log Helix can read, so an empty list is not proof that the site has no bugs.',
						'helix'
					) }
				</span>
			</p>

			<IssueDrawer
				open={ !! f.issue }
				issueId={ f.issue }
				initial={ openRow && openRow.id === f.issue ? openRow : null }
				onClose={ closeIssue }
				onUpdated={ () => setRefreshKey( ( k ) => k + 1 ) }
			/>
		</div>
	);
}

/**
 * Route component: ?category=<slug> opens the category view, everything
 * else the triage table.
 */
export default function Issues( { params } ) {
	const route = useRoute();
	const p = params || route.params || {};
	if ( p.category ) {
		return <CategoryPage category={ p.category } />;
	}
	return <IssuesTriage />;
}
