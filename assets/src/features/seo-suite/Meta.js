/**
 * Titles and descriptions tab: bulk table of pages with their search title and
 * description, an editor drawer with a Google-style snippet preview.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, Input, Textarea, DataTable, EmptyState, ErrorState, Badge, Stack, SearchField, Select, SegmentedControl, Callout, StatCard, Grid } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { setParams } from '../../app/router';
import { EnableHint } from './Page';
import { conflictText, displayUrl } from './util';

const PER_PAGE = 20;
const TITLE_MAX = 60;
const DESC_MAX = 155;

function Counter( { value, max, min = 0 } ) {
	const n = ( value || '' ).length;
	const tone = n > max ? 'warning' : n && n < min ? 'info' : 'neutral';
	return <span className={ 'hlx-f-seo-suite__count is-' + tone } aria-live="polite">{ sprintf( /* translators: 1: chars, 2: recommended max */ __( '%1$d / about %2$d characters', 'helix' ), n, max ) }</span>;
}

export function Snippet( { url, title, description } ) {
	const t = title.length > TITLE_MAX + 5 ? title.slice( 0, TITLE_MAX ) + '…' : title;
	const d = description.length > DESC_MAX + 5 ? description.slice( 0, DESC_MAX ) + '…' : description;
	let host = url;
	let crumbs = '';
	try {
		const u = new URL( url );
		host = u.host;
		crumbs = u.pathname.split( '/' ).filter( Boolean ).join( ' › ' );
	} catch ( e ) {}
	return (
		<figure className="hlx-f-seo-suite__snippet" aria-label={ __( 'Search result preview', 'helix' ) }>
			<div className="hlx-f-seo-suite__snippet-url">{ host }{ crumbs ? ' › ' + crumbs : '' }</div>
			<div className="hlx-f-seo-suite__snippet-title">{ t || __( '(no title)', 'helix' ) }</div>
			<div className="hlx-f-seo-suite__snippet-desc">{ d || __( 'Google will pick text from the page.', 'helix' ) }</div>
			<figcaption className="hlx-f-seo-suite__muted">{ __( 'Approximate preview. Google may rewrite titles and descriptions.', 'helix' ) }</figcaption>
		</figure>
	);
}

function MetaForm( { row, onSaved, onCancel } ) {
	const shell = useShell();
	const [ title, setTitle ] = useState( row.title );
	const [ desc, setDesc ] = useState( row.description );
	const [ busy, setBusy ] = useState( false );
	const save = () => {
		setBusy( true );
		request( '/seo-suite/meta/' + row.id, { method: 'POST', data: { title, description: desc } } )
			.then( ( next ) => {
				shell.toast.success( __( 'Saved.', 'helix' ) );
				onSaved( next );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Stack gap={ 4 }>
			<Snippet url={ row.url } title={ title || row.default_title } description={ desc || row.default_description } />
			<div>
				<Input label={ __( 'Search title', 'helix' ) } value={ title } onChange={ setTitle } help={ sprintf( /* translators: %s: default title */ __( 'Empty uses: %s', 'helix' ), row.default_title ) } />
				<Counter value={ title || row.default_title } max={ TITLE_MAX } min={ 30 } />
			</div>
			<div>
				<Textarea label={ __( 'Meta description', 'helix' ) } rows={ 4 } value={ desc } onChange={ setDesc } help={ __( 'Empty uses the excerpt or the start of the content.', 'helix' ) } />
				<Counter value={ desc || row.default_description } max={ DESC_MAX } min={ 70 } />
			</div>
			<Stack direction="row" gap={ 2 } justify="flex-end">
				<Button variant="ghost" onClick={ onCancel }>{ __( 'Cancel', 'helix' ) }</Button>
				<Button variant="primary" loading={ busy } onClick={ save }>{ __( 'Save', 'helix' ) }</Button>
			</Stack>
		</Stack>
	);
}

export default function MetaTab( { summary } ) {
	const shell = useShell();
	const [ page, setPage ] = useState( 1 );
	const [ q, setQ ] = useState( '' );
	const [ type, setType ] = useState( '' );
	const [ missing, setMissing ] = useState( '' );
	const query = { page, per_page: PER_PAGE, q, type, missing };
	const list = useApi( () => request( '/seo-suite/meta', { query } ), [ JSON.stringify( query ) ] );
	const rows = ( list.data && list.data.items ) || [];
	const cov = summary.coverage || {};
	const conflict = summary.conflicts.seo;

	const edit = ( row ) =>
		shell.openDrawer( {
			title: row.post_title || __( '(no title)', 'helix' ),
			subtitle: displayUrl( row.url ),
			width: 560,
			content: <div className="hlx-f-seo-suite"><MetaForm row={ row } onCancel={ shell.closeDrawer } onSaved={ () => { shell.closeDrawer(); list.refetch(); } } /></div>,
		} );

	const len = ( v, max ) => ( v.length > max ? <Badge size="sm" tone="warning">{ v.length }</Badge> : <span className="hlx-f-seo-suite__muted">{ v.length }</span> );
	const columns = [
		{ key: 'post_title', label: __( 'Page', 'helix' ), primary: true, render: ( r ) => <span><strong>{ r.post_title || __( '(no title)', 'helix' ) }</strong><span className="hlx-f-seo-suite__sub">{ r.type } · { displayUrl( r.url ) }</span></span> },
		{ key: 'title', label: __( 'Search title', 'helix' ), render: ( r ) => ( r.title ? <span>{ r.title } { len( r.title, TITLE_MAX ) }</span> : <span className="hlx-f-seo-suite__muted">{ __( 'Default', 'helix' ) }</span> ) },
		{ key: 'description', label: __( 'Description', 'helix' ), render: ( r ) => ( r.description ? <span className="hlx-f-seo-suite__clamp">{ r.description } { len( r.description, DESC_MAX ) }</span> : <span className="hlx-f-seo-suite__muted">{ __( 'From excerpt', 'helix' ) }</span> ) },
		{ key: 'edit', label: __( 'Edit', 'helix' ), hideLabel: true, align: 'end', render: ( r ) => <Button size="sm" variant="secondary" onClick={ ( e ) => { e.stopPropagation(); edit( r ); } }>{ __( 'Edit', 'helix' ) }</Button> },
	];

	return (
		<div className="hlx-f-seo-suite__stack">
			{ conflict && ! summary.settings.override_conflicts ? <Callout tone="info" title={ __( 'Output paused', 'helix' ) }>{ conflictText( conflict ) }</Callout> : ! summary.output.meta ? <EnableHint what={ __( 'Title and description output', 'helix' ) } onOpen={ () => setParams( { tab: 'settings' } ) } /> : null }
			<Grid min={ 180 } gap={ 3 }>
				<StatCard label={ __( 'Published pages', 'helix' ) } value={ ( cov.published || 0 ).toLocaleString() } icon="file-text" />
				<StatCard label={ __( 'With a custom title', 'helix' ) } value={ ( cov.with_title || 0 ).toLocaleString() } icon="type" />
				<StatCard label={ __( 'With a description', 'helix' ) } value={ ( cov.with_desc || 0 ).toLocaleString() } icon="note" />
			</Grid>
			<Card>
				<CardHeader title={ __( 'Titles and descriptions', 'helix' ) } subtitle={ __( 'Select a row to edit it with a search preview.', 'helix' ) } />
				<div className="hlx-f-seo-suite__toolbar">
					<SearchField label={ __( 'Search pages', 'helix' ) } value={ q } onChange={ ( v ) => { setQ( v ); setPage( 1 ); } } />
					<Select label={ __( 'Type', 'helix' ) } hideLabel value={ type } onChange={ ( v ) => { setType( v ); setPage( 1 ); } } options={ [ { value: '', label: __( 'All types', 'helix' ) }, ...( summary.types || [] ).map( ( t ) => ( { value: t, label: t } ) ) ] } />
					<SegmentedControl size="sm" label={ __( 'Show', 'helix' ) } value={ missing } onChange={ ( v ) => { setMissing( v ); setPage( 1 ); } } options={ [ { value: '', label: __( 'All', 'helix' ) }, { value: 'description', label: __( 'No description', 'helix' ) }, { value: 'title', label: __( 'No custom title', 'helix' ) } ] } />
				</div>
				{ list.error ? <ErrorState error={ list.error } onRetry={ list.refetch } /> : (
					<DataTable
						caption={ __( 'Search titles and descriptions', 'helix' ) }
						columns={ columns }
						rows={ rows }
						rowKey={ ( r ) => r.id }
						rowLabel={ ( r ) => r.post_title }
						onRowClick={ edit }
						loading={ list.loading && ! list.data }
						page={ page }
						perPage={ PER_PAGE }
						total={ ( list.data && list.data.total ) || 0 }
						onPage={ setPage }
						empty={ <EmptyState compact title={ __( 'No pages match', 'helix' ) } description={ __( 'Try another search or filter.', 'helix' ) } /> }
					/>
				) }
			</Card>
		</div>
	);
}
