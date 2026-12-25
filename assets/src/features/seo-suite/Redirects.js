/**
 * Redirects tab: server-paged rules with hit counters, loop badges, bulk
 * actions, add/edit drawer, CSV import (with a dry run) and export, and a tester.
 */
import { useState } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import { Card, CardHeader, Button, DataTable, EmptyState, ErrorState, Badge, Stack, RelativeTime, SearchField, SegmentedControl, Modal, Textarea, Callout, Input, Tooltip } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import RuleForm from './RuleForm';
import { EnableHint } from './Page';
import { fmtInt, downloadText } from './util';
import { setParams } from '../../app/router';

const PER_PAGE = 25;

function Importer( { open, onClose, onDone } ) {
	const shell = useShell();
	const [ csv, setCsv ] = useState( '' );
	const [ preview, setPreview ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const run = ( dry ) => {
		setBusy( true );
		request( '/seo-suite/redirects/import', { method: 'POST', data: { csv, dry_run: dry } } )
			.then( ( r ) => {
				if ( dry ) {
					setPreview( r );
				} else {
					shell.toast.success( sprintf( /* translators: %d: count */ _n( '%d redirect imported.', '%d redirects imported.', r.added, 'helix' ), r.added ) );
					setCsv( '' );
					setPreview( null );
					onDone();
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	const file = ( e ) => {
		const f = e.target.files && e.target.files[ 0 ];
		if ( f ) {
			f.text().then( ( t ) => {
				setCsv( t );
				setPreview( null );
			} );
		}
	};
	return (
		<Modal open={ open } onClose={ onClose } size="lg" title={ __( 'Import redirects from CSV', 'helix' ) } description={ __( 'Columns: source, target, code, match, query, enabled, note. Only source and target are required; a header row is optional. Helix CSV exports import as they are.', 'helix' ) }
			footer={ <Stack direction="row" gap={ 2 } justify="flex-end"><Button variant="ghost" onClick={ onClose }>{ __( 'Cancel', 'helix' ) }</Button><Button variant="secondary" onClick={ () => run( true ) } disabled={ ! csv || busy }>{ __( 'Check file', 'helix' ) }</Button><Button variant="primary" onClick={ () => run( false ) } disabled={ ! preview || ! preview.added || busy } loading={ busy }>{ preview ? sprintf( /* translators: %d: count */ __( 'Import %d', 'helix' ), preview.added ) : __( 'Import', 'helix' ) }</Button></Stack> }>
			<Stack gap={ 3 }>
				<label className="hlx-f-seo-suite__file">
					<span>{ __( 'Choose a .csv file', 'helix' ) }</span>
					<input type="file" accept=".csv,text/csv" onChange={ file } />
				</label>
				<Textarea label={ __( 'Or paste CSV', 'helix' ) } rows={ 8 } mono value={ csv } onChange={ ( v ) => { setCsv( v ); setPreview( null ); } } />
				{ preview ? (
					<Callout tone={ preview.errors.length ? 'warning' : 'success' } title={ sprintf( /* translators: 1: valid, 2: rows */ __( '%1$d of %2$d rows are valid', 'helix' ), preview.added, preview.rows ) }>
						{ preview.errors.length ? <ul className="hlx-f-seo-suite__errors">{ preview.errors.slice( 0, 12 ).map( ( e, i ) => <li key={ i }>{ sprintf( /* translators: 1: line, 2: message */ __( 'Line %1$d: %2$s', 'helix' ), e.line, e.message ) }</li> ) }</ul> : __( 'Duplicates and loops are checked again while importing.', 'helix' ) }
					</Callout>
				) : null }
			</Stack>
		</Modal>
	);
}

function Tester() {
	const [ url, setUrl ] = useState( '' );
	const [ res, setRes ] = useState( null );
	const test = ( e ) => {
		e.preventDefault();
		request( '/seo-suite/redirects/test', { method: 'POST', data: { url } } ).then( setRes ).catch( () => setRes( null ) );
	};
	return (
		<Card>
			<CardHeader title={ __( 'Test an address', 'helix' ) } subtitle={ __( 'Shows which rule would answer, even while redirects are switched off.', 'helix' ) } icon="play" />
			<form className="hlx-f-seo-suite__inline" onSubmit={ test }>
				<Input label={ __( 'Address', 'helix' ) } hideLabel value={ url } onChange={ setUrl } placeholder="/old-page/" />
				<Button type="submit" variant="secondary" disabled={ ! url }>{ __( 'Test', 'helix' ) }</Button>
			</form>
			{ res ? (
				<p className="hlx-f-seo-suite__result" aria-live="polite">
					{ res.match ? sprintf( /* translators: 1: code, 2: target */ __( 'Rule #%3$d answers with %1$d → %2$s', 'helix' ), res.match.code, res.match.target_abs || __( '(no target)', 'helix' ), res.match.id ) : res.reason === 'external' ? __( 'That address is on another site.', 'helix' ) : __( 'No rule matches. WordPress handles the address as usual.', 'helix' ) }
				</p>
			) : null }
		</Card>
	);
}

export default function Redirects( { summary, refreshSummary } ) {
	const shell = useShell();
	const [ page, setPage ] = useState( 1 );
	const [ q, setQ ] = useState( '' );
	const [ status, setStatus ] = useState( '' );
	const [ selected, setSelected ] = useState( [] );
	const [ importing, setImporting ] = useState( false );
	const query = { page, per_page: PER_PAGE, q, status };
	const list = useApi( () => request( '/seo-suite/redirects', { query } ), [ JSON.stringify( query ) ] );
	const rows = ( list.data && list.data.items ) || [];
	const reload = () => {
		list.refetch();
		refreshSummary();
		setSelected( [] );
	};

	const openForm = ( rule ) => {
		shell.openDrawer( {
			title: rule && rule.id ? __( 'Edit redirect', 'helix' ) : __( 'Add a redirect', 'helix' ),
			width: 520,
			content: <div className="hlx-f-seo-suite"><RuleForm initial={ rule || {} } onCancel={ shell.closeDrawer } onSaved={ () => { shell.closeDrawer(); shell.toast.success( __( 'Redirect saved.', 'helix' ) ); reload(); } } /></div>,
		} );
	};
	const bulk = async ( action ) => {
		if ( action === 'delete' && ! ( await shell.confirm( { title: __( 'Delete redirects?', 'helix' ), message: __( 'Visitors to these old addresses will get WordPress\'s normal response again. Export a CSV first if you may need them.', 'helix' ), confirmLabel: __( 'Delete', 'helix' ), danger: true } ) ) ) {
			return;
		}
		request( '/seo-suite/redirects/bulk', { method: 'POST', data: { action, ids: selected } } ).then( reload ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};
	const exportCsv = () => request( '/seo-suite/redirects/export' ).then( ( r ) => downloadText( r.filename, r.csv ) );

	const columns = [
		{ key: 'source', label: __( 'From', 'helix' ), primary: true, render: ( r ) => (
			<span className="hlx-f-seo-suite__rule-cell">
				<code>{ r.source }</code>
				<span className="hlx-f-seo-suite__badges">
					{ r.match_type === 'regex' ? <Badge size="sm" tone="info">{ __( 'Regex', 'helix' ) }</Badge> : null }
					{ ! r.enabled ? <Badge size="sm" tone="neutral">{ __( 'Off', 'helix' ) }</Badge> : null }
					{ r.loop ? <Tooltip content={ r.loop.join( ' → ' ) }><Badge size="sm" tone="danger" icon="alert-triangle">{ __( 'Loop', 'helix' ) }</Badge></Tooltip> : null }
				</span>
				{ r.note ? <span className="hlx-f-seo-suite__sub">{ r.note }</span> : null }
			</span>
		) },
		{ key: 'target', label: __( 'To', 'helix' ), render: ( r ) => ( r.target ? <code className="hlx-f-seo-suite__target">{ r.target }</code> : <span className="hlx-f-seo-suite__muted">{ __( 'No target', 'helix' ) }</span> ) },
		{ key: 'status_code', label: __( 'Code', 'helix' ), numeric: true, render: ( r ) => <Badge size="sm" tone={ r.status_code >= 400 ? 'warning' : 'neutral' }>{ r.status_code }</Badge> },
		{ key: 'hits', label: __( 'Hits', 'helix' ), numeric: true, render: ( r ) => fmtInt( r.hits ) },
		{ key: 'last_hit', label: __( 'Last used', 'helix' ), render: ( r ) => ( r.last_hit ? <RelativeTime date={ r.last_hit } /> : <span className="hlx-f-seo-suite__muted">{ __( 'Never', 'helix' ) }</span> ) },
	];

	return (
		<div className="hlx-f-seo-suite__stack">
			{ ! summary.output.redirects ? <EnableHint what={ __( 'Redirecting', 'helix' ) } onOpen={ () => setParams( { tab: 'settings' } ) } /> : null }
			{ summary.host.wpcom ? <Callout tone="info" title={ __( 'On WordPress.com', 'helix' ) }>{ __( 'Redirects run inside WordPress, so they work with the edge cache. A cached page may keep its old answer for a few minutes after you add a rule.', 'helix' ) }</Callout> : null }
			<Card>
				<CardHeader
					title={ __( 'Redirect rules', 'helix' ) }
					subtitle={ summary.loops ? sprintf( /* translators: %d: count */ _n( '%d rule is part of a loop.', '%d rules are part of a loop.', summary.loops, 'helix' ), summary.loops ) : null }
					actions={ <Stack direction="row" gap={ 2 } wrap><Button variant="ghost" size="sm" icon="upload" onClick={ () => setImporting( true ) }>{ __( 'Import CSV', 'helix' ) }</Button><Button variant="ghost" size="sm" icon="download" onClick={ exportCsv } disabled={ ! summary.redirects.total }>{ __( 'Export CSV', 'helix' ) }</Button><Button variant="primary" size="sm" icon="plus" onClick={ () => openForm( null ) }>{ __( 'Add redirect', 'helix' ) }</Button></Stack> }
				/>
				<div className="hlx-f-seo-suite__toolbar">
					<SearchField label={ __( 'Search redirects', 'helix' ) } value={ q } onChange={ ( v ) => { setQ( v ); setPage( 1 ); } } placeholder={ __( 'Search addresses and notes', 'helix' ) } />
					<SegmentedControl size="sm" label={ __( 'Show', 'helix' ) } value={ status } onChange={ ( v ) => { setStatus( v ); setPage( 1 ); } } options={ [ { value: '', label: __( 'All', 'helix' ) }, { value: 'enabled', label: __( 'On', 'helix' ) }, { value: 'disabled', label: __( 'Off', 'helix' ) } ] } />
				</div>
				{ selected.length ? (
					<div className="hlx-f-seo-suite__bulk" role="region" aria-label={ __( 'Bulk actions', 'helix' ) }>
						<span>{ sprintf( /* translators: %d: count */ __( '%d selected', 'helix' ), selected.length ) }</span>
						<Button size="sm" variant="secondary" onClick={ () => bulk( 'enable' ) }>{ __( 'Turn on', 'helix' ) }</Button>
						<Button size="sm" variant="secondary" onClick={ () => bulk( 'disable' ) }>{ __( 'Turn off', 'helix' ) }</Button>
						<Button size="sm" variant="ghost" onClick={ () => bulk( 'reset_hits' ) }>{ __( 'Reset hits', 'helix' ) }</Button>
						<Button size="sm" variant="danger" icon="trash" onClick={ () => bulk( 'delete' ) }>{ __( 'Delete', 'helix' ) }</Button>
					</div>
				) : null }
				{ list.error ? <ErrorState error={ list.error } onRetry={ list.refetch } /> : (
					<DataTable
						caption={ __( 'Redirect rules', 'helix' ) }
						columns={ columns }
						rows={ rows }
						rowKey={ ( r ) => r.id }
						rowLabel={ ( r ) => r.source }
						loading={ list.loading && ! list.data }
						selectable
						selected={ selected }
						onSelect={ setSelected }
						onRowClick={ openForm }
						page={ page }
						perPage={ PER_PAGE }
						total={ ( list.data && list.data.total ) || 0 }
						onPage={ setPage }
						empty={ <EmptyState compact title={ q || status ? __( 'No rules match', 'helix' ) : __( 'No redirects yet', 'helix' ) } description={ __( 'Add a rule when a page moves, or create one straight from the 404 log.', 'helix' ) } action={ <Button variant="primary" icon="plus" onClick={ () => openForm( null ) }>{ __( 'Add redirect', 'helix' ) }</Button> } /> }
					/>
				) }
			</Card>
			<Tester />
			<Importer open={ importing } onClose={ () => setImporting( false ) } onDone={ () => { setImporting( false ); reload(); } } />
		</div>
	);
}
