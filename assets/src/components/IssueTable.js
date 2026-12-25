/**
 * Issue table. Static (`items`) or self-fetching (`query` → GET /issues with
 * pagination and server-side sorting). Row click opens the IssueDrawer.
 *
 * Columns: number, severity, title, category, confidence, status, last detected, occurrences.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Table from './Table';
import Pagination from './Pagination';
import IssueDrawer from './IssueDrawer';
import { SeverityBadge, StatusBadge, ConfidenceBadge } from './Badge';
import { RelativeTime } from './Misc';
import { ErrorState } from './EmptyState';
import api, { isMissingRoute } from '../app/api';
import useApi from '../app/useApi';
import { categoryLabel } from '../app/labels';
import { formatNumber, severityOrder } from '../app/formatters';

const CLIENT_SORT = {
	number: ( a, b ) => String( a.number ).localeCompare( String( b.number ) ),
	severity: ( a, b ) =>
		( severityOrder[ a.severity ] ?? 9 ) -
		( severityOrder[ b.severity ] ?? 9 ),
	last_detected: ( a, b ) =>
		String( a.last_detected || '' ).localeCompare(
			String( b.last_detected || '' )
		),
	occurrence_count: ( a, b ) =>
		( a.occurrence_count || 0 ) - ( b.occurrence_count || 0 ),
};

export default function IssueTable( {
	items,
	query,
	perPage = 20,
	caption = __( 'Issues', 'helix' ),
	hideColumns = [],
	initialSort = { key: 'last_detected', order: 'desc' },
	onChange,
	onLoaded,
	compact = false,
	emptyMessage = __( 'No issues found.', 'helix' ),
	refreshKey = 0,
	openIssueId,
	onOpenChange,
	className = '',
} ) {
	const fetching = ! items;
	const [ page, setPage ] = useState( 1 );
	const [ sort, setSort ] = useState( initialSort );
	const [ openId, setOpenId ] = useState( openIssueId || null );
	const [ openRow, setOpenRow ] = useState( null );
	const queryKey = JSON.stringify( query || {} );

	useEffect( () => {
		setPage( 1 );
	}, [ queryKey ] );

	useEffect( () => {
		if ( openIssueId !== undefined ) {
			setOpenId( openIssueId || null );
		}
	}, [ openIssueId ] );

	const { data, error, loading, refetch } = useApi(
		() =>
			fetching
				? api.getIssues( {
						...( query || {} ),
						page,
						per_page: perPage,
						orderby: sort.key,
						order: sort.order,
					} )
				: Promise.resolve( null ),
		[ fetching, queryKey, page, perPage, sort.key, sort.order, refreshKey ],
		{ immediate: fetching }
	);

	useEffect( () => {
		if ( data && onLoaded ) {
			onLoaded( data );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ data ] );

	const rows = useMemo( () => {
		if ( ! fetching ) {
			const list = [ ...( items || [] ) ];
			const fn = CLIENT_SORT[ sort.key ];
			if ( fn ) {
				list.sort( ( a, b ) =>
					sort.order === 'asc' ? fn( a, b ) : -fn( a, b )
				);
			}
			return list;
		}
		return ( data && data.items ) || [];
	}, [ fetching, items, data, sort ] );

	const columns = [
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
				<span className="hlx-issue-title">{ r.title }</span>
			),
		},
		{
			key: 'category',
			label: __( 'Category', 'helix' ),
			hideSmall: true,
			render: ( r ) => (
				<span className="hlx-muted">
					{ r.category_label || categoryLabel( r.category ) }
				</span>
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
	].filter( ( c ) => ! hideColumns.includes( c.key ) );

	const open = ( row ) => {
		setOpenRow( row );
		setOpenId( row.id );
		if ( onOpenChange ) {
			onOpenChange( row.id );
		}
	};
	const close = () => {
		setOpenId( null );
		if ( onOpenChange ) {
			onOpenChange( null );
		}
	};

	if ( fetching && error && ! data && ! isMissingRoute( error ) ) {
		return <ErrorState error={ error } onRetry={ refetch } compact />;
	}

	return (
		<div className={ 'hlx-issue-table ' + className }>
			<Table
				columns={ columns }
				rows={ rows }
				caption={ caption }
				sort={ sort }
				onSort={ ( s ) => {
					setSort( s );
					setPage( 1 );
				} }
				onRowClick={ open }
				rowLabel={ ( r ) =>
					sprintf(
						/* translators: 1: issue number, 2: issue title */
						__( 'Open %1$s: %2$s', 'helix' ),
						r.number,
						r.title
					)
				}
				rowClassName={ ( r ) => 'hlx-row--' + r.severity }
				loading={ fetching && loading }
				emptyMessage={ emptyMessage }
				compact={ compact }
			/>
			{ fetching && data ? (
				<Pagination
					page={ data.page || page }
					pages={ data.pages || 1 }
					total={ data.total }
					perPage={ data.per_page || perPage }
					onChange={ setPage }
					label={ __( 'Issue pages', 'helix' ) }
				/>
			) : null }
			<IssueDrawer
				open={ !! openId }
				issueId={ openId }
				initial={ openRow }
				onClose={ close }
				onUpdated={ () => {
					if ( fetching ) {
						refetch();
					}
					if ( onChange ) {
						onChange();
					}
				} }
			/>
		</div>
	);
}
