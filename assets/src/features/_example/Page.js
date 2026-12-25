/**
 * Example page: PageHeader + FilterBar (URL-synced) + DataTable + actions.
 */
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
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
	EarlyAccessTag,
} from '../../components';
import { useApi, request } from '../../app';
import { useShell } from '../../app/shell';
import './style.scss';

const FILTERS = [
	{
		key: 'severity',
		label: __( 'Severity', 'helix' ),
		multiple: true,
		options: [
			{ value: 'critical', label: __( 'Critical', 'helix' ) },
			{ value: 'high', label: __( 'High', 'helix' ) },
			{ value: 'medium', label: __( 'Medium', 'helix' ) },
			{ value: 'low', label: __( 'Low', 'helix' ) },
		],
	},
];

export default function ExamplePage( { routeParams = {} } ) {
	const shell = useShell();
	const [ values, setValues, clear ] = useUrlFilters( [ 'severity' ] );
	const { data, loading } = useApi(
		() => request( '/example', { query: values } ),
		[ JSON.stringify( values ) ]
	);
	useEffect( () => {
		shell.setPageTitle( __( 'Example', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps
	const rows = ( data && data.items ) || [];
	return (
		<div className="hlx-f-example">
			<PageHeader
				title={ __( 'Example', 'helix' ) }
				description={ __( 'A template for feature pages.', 'helix' ) }
				actions={ <EarlyAccessTag /> }
			/>
			<Card>
				<FilterBar
					filters={ FILTERS }
					values={ values }
					onChange={ setValues }
					onClear={ clear }
					resultCount={ rows.length }
				/>
				<DataTable
					caption={ __( 'Example rows', 'helix' ) }
					loading={ loading }
					rows={ rows }
					defaultSort={ { key: 'created', order: 'desc' } }
					perPage={ 25 }
					columns={ [
						{ key: 'title', label: __( 'Title', 'helix' ), sortable: true, primary: true },
						{ key: 'severity', label: __( 'Severity', 'helix' ), render: ( r ) => <SeverityBadge severity={ r.severity } size="sm" /> },
						{ key: 'count', label: __( 'Count', 'helix' ), numeric: true, sortable: true },
						{ key: 'created', label: __( 'Created', 'helix' ), sortable: true, render: ( r ) => <RelativeTime date={ r.created } /> },
					] }
					onRowClick={ ( r ) => shell.navigate( '/example/' + r.id ) }
					empty={
						<EmptyState
							compact
							title={ __( 'Nothing here yet', 'helix' ) }
							description={ __( 'Run a scan to populate this list.', 'helix' ) }
							action={ <Button variant="primary" to="scan">{ __( 'Run scan', 'helix' ) }</Button> }
						/>
					}
				/>
			</Card>
			{ routeParams.id ? <p>{ routeParams.id }</p> : null }
		</div>
	);
}
