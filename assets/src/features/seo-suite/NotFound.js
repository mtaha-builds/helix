/**
 * 404 log tab: missing addresses grouped by path with hit counts and the last
 * referrer; ignore, delete, or create a redirect straight from a row.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, DataTable, EmptyState, ErrorState, Badge, RelativeTime, SearchField, SegmentedControl, Toggle, Callout, Menu } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { setParams } from '../../app/router';
import RuleForm from './RuleForm';
import { EnableHint } from './Page';
import { fmtInt, displayUrl } from './util';

const PER_PAGE = 25;

export default function NotFound( { summary, refreshSummary } ) {
	const shell = useShell();
	const [ page, setPage ] = useState( 1 );
	const [ q, setQ ] = useState( '' );
	const [ view, setView ] = useState( 'open' );
	const [ bots, setBots ] = useState( false );
	const [ selected, setSelected ] = useState( [] );
	const query = { page, per_page: PER_PAGE, q, view, bots: bots ? 1 : 0 };
	const list = useApi( () => request( '/seo-suite/404', { query } ), [ JSON.stringify( query ) ] );
	const rows = ( list.data && list.data.items ) || [];
	const reload = () => {
		list.refetch();
		refreshSummary();
		setSelected( [] );
	};
	const act = ( action, ids ) => {
		request( '/seo-suite/404/bulk', { method: 'POST', data: { action, ids } } )
			.then( () => {
				reload();
				if ( action === 'ignore' ) {
					shell.undoToast( __( 'Ignored. It will not be reported again.', 'helix' ), () => request( '/seo-suite/404/bulk', { method: 'POST', data: { action: 'unignore', ids } } ).then( reload ) );
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};
	const redirect = ( row ) =>
		shell.openDrawer( {
			title: __( 'Create a redirect', 'helix' ),
			subtitle: row.path,
			width: 520,
			content: <div className="hlx-f-seo-suite"><RuleForm fromPath={ row.path } fromId={ row.id } onCancel={ shell.closeDrawer } onSaved={ () => { shell.closeDrawer(); shell.toast.success( __( 'Redirect created. The address leaves the open list.', 'helix' ) ); reload(); } } /></div>,
		} );

	const columns = [
		{ key: 'path', label: __( 'Missing address', 'helix' ), primary: true, render: ( r ) => (
			<span className="hlx-f-seo-suite__rule-cell">
				<code>{ r.path }</code>
				<span className="hlx-f-seo-suite__badges">
					{ r.is_bot ? <Badge size="sm" tone="neutral">{ __( 'Bot', 'helix' ) }</Badge> : null }
					{ r.redirect_id ? <Badge size="sm" tone="success" icon="arrow-right">{ __( 'Redirected', 'helix' ) }</Badge> : null }
				</span>
			</span>
		) },
		{ key: 'hits', label: __( 'Visits', 'helix' ), numeric: true, render: ( r ) => fmtInt( r.hits ) },
		{ key: 'referrer', label: __( 'Last came from', 'helix' ), render: ( r ) => ( r.referrer ? <span title={ r.referrer }>{ displayUrl( r.referrer ) }</span> : <span className="hlx-f-seo-suite__muted">{ __( 'Direct or unknown', 'helix' ) }</span> ) },
		{ key: 'last_seen', label: __( 'Last seen', 'helix' ), render: ( r ) => <RelativeTime date={ r.last_seen } /> },
		{ key: 'actions', label: __( 'Actions', 'helix' ), hideLabel: true, align: 'end', render: ( r ) => (
			<span className="hlx-f-seo-suite__row-actions">
				{ ! r.redirect_id ? <Button size="sm" variant="secondary" icon="arrow-right" onClick={ ( e ) => { e.stopPropagation(); redirect( r ); } }>{ __( 'Create redirect', 'helix' ) }</Button> : null }
				<Menu label={ sprintf( /* translators: %s: path */ __( 'More actions for %s', 'helix' ), r.path ) } items={ [
					r.ignored ? { id: 'un', label: __( 'Stop ignoring', 'helix' ), icon: 'eye', onSelect: () => act( 'unignore', [ r.id ] ) } : { id: 'ig', label: __( 'Ignore', 'helix' ), icon: 'eye-off', onSelect: () => act( 'ignore', [ r.id ] ) },
					{ id: 'del', label: __( 'Delete entry', 'helix' ), icon: 'trash', danger: true, onSelect: () => act( 'delete', [ r.id ] ) },
				] } />
			</span>
		) },
	];

	return (
		<div className="hlx-f-seo-suite__stack">
			{ ! summary.output.log_404 ? <EnableHint what={ __( 'The 404 log', 'helix' ) } onOpen={ () => setParams( { tab: 'settings' } ) } /> : null }
			<Callout tone="neutral" icon="lock" title={ __( 'What is recorded', 'helix' ) }>
				{ __( 'The missing path, the number of visits, the last referring page and a shortened browser name (to tell bots from people). No IP addresses. Old entries are pruned daily.', 'helix' ) }
			</Callout>
			<Card>
				<CardHeader title={ __( 'Pages not found', 'helix' ) } subtitle={ sprintf( /* translators: 1: paths, 2: visits */ __( '%1$s addresses, %2$s visits in total', 'helix' ), fmtInt( summary.log404.paths ), fmtInt( summary.log404.hits ) ) } />
				<div className="hlx-f-seo-suite__toolbar">
					<SearchField label={ __( 'Search paths', 'helix' ) } value={ q } onChange={ ( v ) => { setQ( v ); setPage( 1 ); } } />
					<SegmentedControl size="sm" label={ __( 'Show', 'helix' ) } value={ view } onChange={ ( v ) => { setView( v ); setPage( 1 ); } } options={ [ { value: 'open', label: __( 'Open', 'helix' ) }, { value: 'redirected', label: __( 'Redirected', 'helix' ) }, { value: 'ignored', label: __( 'Ignored', 'helix' ) } ] } />
					<Toggle label={ __( 'Include bots', 'helix' ) } checked={ bots } onChange={ ( v ) => { setBots( v ); setPage( 1 ); } } />
				</div>
				{ selected.length ? (
					<div className="hlx-f-seo-suite__bulk" role="region" aria-label={ __( 'Bulk actions', 'helix' ) }>
						<span>{ sprintf( /* translators: %d: count */ __( '%d selected', 'helix' ), selected.length ) }</span>
						<Button size="sm" variant="secondary" icon="eye-off" onClick={ () => act( 'ignore', selected ) }>{ __( 'Ignore', 'helix' ) }</Button>
						<Button size="sm" variant="danger" icon="trash" onClick={ () => act( 'delete', selected ) }>{ __( 'Delete', 'helix' ) }</Button>
					</div>
				) : null }
				{ list.error ? <ErrorState error={ list.error } onRetry={ list.refetch } /> : (
					<DataTable
						caption={ __( '404 log', 'helix' ) }
						columns={ columns }
						rows={ rows }
						rowKey={ ( r ) => r.id }
						rowLabel={ ( r ) => r.path }
						loading={ list.loading && ! list.data }
						selectable
						selected={ selected }
						onSelect={ setSelected }
						page={ page }
						perPage={ PER_PAGE }
						total={ ( list.data && list.data.total ) || 0 }
						onPage={ setPage }
						empty={ <EmptyState compact title={ view === 'open' ? __( 'No missing pages recorded', 'helix' ) : __( 'Nothing here', 'helix' ) } description={ summary.output.log_404 ? __( 'Addresses that return "not found" appear here as visitors request them.', 'helix' ) : __( 'Switch the 404 log on in Settings to start recording.', 'helix' ) } /> }
					/>
				) }
			</Card>
		</div>
	);
}
