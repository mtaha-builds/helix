/**
 * Activity log: filterable, searchable, server-paged, CSV export.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	Button,
	DataTable,
	FilterBar,
	useUrlFilters,
	SeverityBadge,
	RelativeTime,
	EmptyState,
	ErrorState,
	Icon,
	Badge,
	Tooltip,
	KeyValue,
	CopyButton,
} from '../../components';
import { useApi, errorMessage, setParams, formatNumber } from '../../app';
import { useShell } from '../../app/shell';
import {
	su,
	CATEGORY_LABELS,
	CATEGORY_ICONS,
	actionLabel,
	detailText,
	downloadText,
} from './shared';

const PER_PAGE = 50;

const RANGE_OPTIONS = [
	{ value: '1', label: __( 'Last 24 hours', 'helix' ) },
	{ value: '7', label: __( 'Last 7 days', 'helix' ) },
	{ value: '30', label: __( 'Last 30 days', 'helix' ) },
];

function sinceFromRange( days ) {
	const n = parseInt( days, 10 );
	if ( ! n ) {
		return undefined;
	}
	return new Date( Date.now() - n * 86400000 ).toISOString();
}

function Details( { row } ) {
	const items = [
		{ label: __( 'What', 'helix' ), value: actionLabel( row.action ) },
		{ label: __( 'Object', 'helix' ), value: row.object_name || '—' },
		{ label: __( 'Type', 'helix' ), value: row.object_type || '—' },
		{ label: __( 'Identifier', 'helix' ), value: row.object_id || '—' },
		{
			label: __( 'By', 'helix' ),
			value: row.user_name
				? `${ row.user_name }${ row.user_role ? ' (' + row.user_role + ')' : '' }`
				: __( 'Not logged in / system', 'helix' ),
		},
		{
			label: __( 'When', 'helix' ),
			value: new Date( row.created_at ).toLocaleString(),
		},
	];
	if ( row.count > 1 ) {
		items.push( {
			label: __( 'Last seen', 'helix' ),
			value: new Date( row.updated_at ).toLocaleString(),
		} );
		items.push( { label: __( 'Occurrences', 'helix' ), value: formatNumber( row.count ) } );
	}
	if ( row.source ) {
		items.push( {
			label: __( 'Source', 'helix' ),
			value: (
				<span className="hlx-f-safe-updates__mono">
					{ row.source }{ ' ' }
					<CopyButton text={ row.source } label={ __( 'Copy source hash', 'helix' ) } size="sm" />
				</span>
			),
		} );
	}
	const extra = Object.keys( row.details || {} ).map( ( k ) => ( {
		label: k,
		value: String( row.details[ k ] ),
	} ) );
	return (
		<div className="hlx-f-safe-updates hlx-f-safe-updates__details">
			<KeyValue items={ items.concat( extra ) } />
			{ row.source ? (
				<p className="hlx-f-safe-updates__note">
					{ __( 'The source is a salted hash of the IP address, so repeated attempts can be grouped without storing the address itself.', 'helix' ) }
				</p>
			) : null }
		</div>
	);
}

export default function ActivityPage( { params = {} } ) {
	const shell = useShell();
	const [ values, setValues, clear ] = useUrlFilters( [ 'category', 'severity', 'range', 'user' ] );
	const page = Math.max( 1, parseInt( params.paged, 10 ) || 1 );
	const [ exporting, setExporting ] = useState( false );
	const facets = useApi( () => su.facets(), [] );
	const query = {
		category: values.category,
		severity: values.severity,
		user: values.user,
		q: values.q,
		since: sinceFromRange( values.range ),
		page,
		per_page: PER_PAGE,
	};
	const key = JSON.stringify( { ...query, since: values.range } );
	const { data, error, loading, refetch } = useApi( () => su.activity( query ), [ key ] );

	useEffect( () => {
		shell.setPageTitle( __( 'Activity log', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const f = facets.data || {};
	const cats = f.categories || {};
	const filters = [
		{
			key: 'category',
			label: __( 'Area', 'helix' ),
			multiple: true,
			options: Object.keys( CATEGORY_LABELS ).map( ( c ) => ( {
				value: c,
				label: CATEGORY_LABELS[ c ],
				count: cats[ c ] || 0,
			} ) ),
		},
		{
			key: 'severity',
			label: __( 'Severity', 'helix' ),
			multiple: true,
			options: [
				{ value: 'high', label: __( 'High', 'helix' ) },
				{ value: 'medium', label: __( 'Medium', 'helix' ) },
				{ value: 'low', label: __( 'Low', 'helix' ) },
				{ value: 'info', label: __( 'Info', 'helix' ) },
			],
		},
		{ key: 'range', label: __( 'Time', 'helix' ), options: RANGE_OPTIONS },
	];
	if ( f.users && f.users.length ) {
		filters.push( {
			key: 'user',
			label: __( 'User', 'helix' ),
			options: f.users.map( ( u ) => ( {
				value: String( u.id ),
				label: u.name,
				count: u.count,
			} ) ),
		} );
	}

	const doExport = async () => {
		setExporting( true );
		try {
			const res = await su.exportCsv( {
				category: values.category,
				severity: values.severity,
				user: values.user,
				q: values.q,
				since: sinceFromRange( values.range ),
			} );
			downloadText( res.filename, res.csv );
			shell.toast.success(
				sprintf(
					/* translators: %s: number of rows */
					__( 'Exported %s rows.', 'helix' ),
					formatNumber( res.rows )
				)
			);
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		}
		setExporting( false );
	};

	const rows = ( data && data.items ) || [];
	const total = data ? data.total : 0;
	const filtered = Object.keys( values ).some( ( k ) => values[ k ] );

	const columns = [
		{
			key: 'created_at',
			label: __( 'When', 'helix' ),
			width: '132px',
			render: ( r ) => <RelativeTime date={ r.created_at } />,
		},
		{
			key: 'action',
			label: __( 'What', 'helix' ),
			primary: true,
			render: ( r ) => (
				<span className="hlx-f-safe-updates__what">
					<Icon name={ CATEGORY_ICONS[ r.category ] || 'circle-dot' } size={ 16 } />
					<span>
						<span className="hlx-f-safe-updates__action">{ actionLabel( r.action ) }</span>
						{ r.count > 1 ? (
							<Badge tone="neutral" size="sm">
								{ '×' + formatNumber( r.count ) }
							</Badge>
						) : null }
						<span className="hlx-f-safe-updates__object" title={ r.object_name }>
							{ r.object_name }
						</span>
					</span>
				</span>
			),
		},
		{
			key: 'details',
			label: __( 'Details', 'helix' ),
			render: ( r ) => (
				<span className="hlx-f-safe-updates__detail" title={ detailText( r ) }>
					{ detailText( r ) || '—' }
				</span>
			),
		},
		{
			key: 'user',
			label: __( 'By', 'helix' ),
			width: '180px',
			render: ( r ) =>
				r.user_name ? (
					<Tooltip content={ r.user_role || __( 'No role', 'helix' ) }>
						<span className="hlx-f-safe-updates__user">{ r.user_name }</span>
					</Tooltip>
				) : (
					<span className="hlx-f-safe-updates__muted">{ __( 'Visitor / system', 'helix' ) }</span>
				),
		},
		{
			key: 'severity',
			label: __( 'Severity', 'helix' ),
			width: '110px',
			render: ( r ) => <SeverityBadge severity={ r.severity } size="sm" />,
		},
	];

	return (
		<div className="hlx-f-safe-updates">
			<PageHeader
				title={ __( 'Activity log', 'helix' ) }
				description={ sprintf(
					/* translators: %d: days */
					__( 'Logins, plugin, theme and core changes, users, key settings and content, kept for %d days. Only user IDs, roles and a salted IP hash are stored.', 'helix' ),
					f.retention_days || 90
				) }
				actions={
					<>
						<Button variant="secondary" icon="calendar" to="/timeline">
							{ __( 'Timeline', 'helix' ) }
						</Button>
						<Button
							variant="secondary"
							icon="download"
							loading={ exporting }
							disabled={ ! total }
							onClick={ doExport }
						>
							{ __( 'Export CSV', 'helix' ) }
						</Button>
					</>
				}
			/>
			<Card>
				<FilterBar
					filters={ filters }
					values={ values }
					onChange={ setValues }
					onClear={ clear }
					searchPlaceholder={ __( 'Search names, actions, details…', 'helix' ) }
					resultCount={ data ? total : undefined }
				/>
				{ error ? (
					<ErrorState error={ error } onRetry={ refetch } />
				) : (
					<DataTable
						caption={ __( 'Activity log entries, newest first', 'helix' ) }
						loading={ loading && ! data }
						rows={ rows }
						columns={ columns }
						page={ page }
						perPage={ PER_PAGE }
						total={ total }
						onPage={ ( p ) => setParams( { paged: p > 1 ? p : undefined } ) }
						maxHeight="calc(100vh - 320px)"
						density="compact"
						rowLabel={ ( r ) => `${ actionLabel( r.action ) } ${ r.object_name }` }
						onRowClick={ ( r ) =>
							shell.openDrawer( {
								title: actionLabel( r.action ),
								subtitle: r.object_name,
								content: <Details row={ r } />,
								width: 520,
							} )
						}
						empty={
							filtered ? (
								<EmptyState
									compact
									title={ __( 'No entries match these filters', 'helix' ) }
									description={ __( 'Try a wider time range or clear the filters.', 'helix' ) }
									action={ <Button onClick={ clear }>{ __( 'Clear filters', 'helix' ) }</Button> }
								/>
							) : (
								<EmptyState
									compact
									title={ __( 'Nothing recorded yet', 'helix' ) }
									description={ __( 'Helix records changes from now on: the next login, plugin change or published post will appear here.', 'helix' ) }
									action={ <Button to="/updates">{ __( 'Review updates', 'helix' ) }</Button> }
								/>
							)
						}
					/>
				) }
			</Card>
		</div>
	);
}
