/**
 * Structured data tab: site-wide templates and per-page JSON-LD, edited with
 * forms, a live JSON preview and validation (client hints + server rules).
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, IconButton, Input, Textarea, Select, Toggle, Callout, CodeBlock, EmptyState, ErrorState, Badge, Stack, SegmentedControl, SearchField, DataTable, Skeleton } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { setParams } from '../../app/router';
import { TYPES, PLACEHOLDERS, defaults, toNode, toValues, quickErrors } from './schemaTypes';
import { EnableHint } from './Page';
import { conflictText } from './util';

const TYPE_OPTIONS = Object.keys( TYPES ).map( ( k ) => ( { value: k, label: TYPES[ k ].label } ) );

function Field( { f, value, error, onChange } ) {
	const common = { label: f.label + ( f.required ? ' *' : '' ), help: error ? undefined : f.help, error };
	if ( f.kind === 'textarea' || f.kind === 'lines' ) {
		return <Textarea { ...common } rows={ 3 } value={ value || '' } onChange={ onChange } />;
	}
	if ( f.kind === 'select' ) {
		return <Select { ...common } value={ value || '' } onChange={ onChange } options={ f.options.map( ( o ) => ( { value: o[ 0 ], label: o[ 1 ] } ) ) } />;
	}
	if ( f.kind === 'search' ) {
		return <Toggle label={ f.label } checked={ !! value } onChange={ onChange } help={ __( 'Tells Google how your site search works (/?s=).', 'helix' ) } />;
	}
	if ( f.kind === 'auto' ) {
		return <Callout tone="neutral" icon="sitemap" title={ f.label }>{ __( 'Home › parent pages or first category › this page. Built for each page when it is printed; nothing to fill in.', 'helix' ) }</Callout>;
	}
	if ( f.kind === 'faq' ) {
		const list = value && value.length ? value : [ { q: '', a: '' } ];
		const set = ( i, k, v ) => onChange( list.map( ( x, j ) => ( j === i ? { ...x, [ k ]: v } : x ) ) );
		return (
			<fieldset className="hlx-f-seo-suite__faq">
				<legend>{ f.label }</legend>
				{ error ? <p className="hlx-f-seo-suite__error" role="alert">{ error }</p> : null }
				{ list.map( ( x, i ) => (
					<div key={ i } className="hlx-f-seo-suite__faq-item">
						<Input label={ sprintf( /* translators: %d: number */ __( 'Question %d', 'helix' ), i + 1 ) } value={ x.q } onChange={ ( v ) => set( i, 'q', v ) } />
						<Textarea label={ __( 'Answer', 'helix' ) } rows={ 2 } value={ x.a } onChange={ ( v ) => set( i, 'a', v ) } />
						{ list.length > 1 ? <IconButton icon="trash" label={ sprintf( /* translators: %d: number */ __( 'Remove question %d', 'helix' ), i + 1 ) } onClick={ () => onChange( list.filter( ( _, j ) => j !== i ) ) } /> : null }
					</div>
				) ) }
				<Button size="sm" variant="ghost" icon="plus" onClick={ () => onChange( [ ...list, { q: '', a: '' } ] ) }>{ __( 'Add question', 'helix' ) }</Button>
				<p className="hlx-f-seo-suite__muted">{ __( 'Google requires the same questions and answers to be visible on the page.', 'helix' ) }</p>
			</fieldset>
		);
	}
	return <Input { ...common } type={ f.kind === 'url' ? 'text' : 'text' } value={ value || '' } onChange={ onChange } />;
}

/** One node: form + live preview + server validation. */
export function NodeEditor( { node, postId = 0, onSave, onCancel, saveLabel } ) {
	const [ type, setType ] = useState( node[ '@type' ] || 'Organization' );
	const [ values, setValues ] = useState( node[ '@type' ] ? toValues( node ) : defaults( node[ '@type' ] || 'Organization' ) );
	const [ check, setCheck ] = useState( null );
	const built = toNode( type, values );
	const errs = quickErrors( type, values );
	const fields = TYPES[ type ].fields || [];

	useEffect( () => {
		const t = window.setTimeout( () => {
			request( '/seo-suite/schema/validate', { method: 'POST', data: { node: built, post_id: postId } } ).then( setCheck ).catch( () => setCheck( null ) );
		}, 450 );
		return () => window.clearTimeout( t );
	}, [ JSON.stringify( built ), postId ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const changeType = ( t ) => {
		setType( t );
		setValues( defaults( t ) );
	};
	const preview = JSON.stringify( { '@context': 'https://schema.org', ...( check && check.filled ? check.filled : built ) }, null, 2 );
	const serverErrors = ( check && check.errors ) || [];
	const warnings = ( check && check.warnings ) || [];

	return (
		<div className="hlx-f-seo-suite__editor">
			<div className="hlx-f-seo-suite__editor-form">
				<Select label={ __( 'Type', 'helix' ) } value={ type } onChange={ changeType } options={ TYPE_OPTIONS } help={ TYPES[ type ].hint } />
				{ fields.map( ( f ) => (
					<Field key={ f.key } f={ f } value={ values[ f.key ] } error={ errs[ f.key ] } onChange={ ( v ) => setValues( { ...values, [ f.key ]: v } ) } />
				) ) }
				<p className="hlx-f-seo-suite__muted">
					{ __( 'Placeholders filled per page:', 'helix' ) } { PLACEHOLDERS.map( ( p ) => <code key={ p }>{ '{{' + p + '}}' }</code> ) }
				</p>
			</div>
			<div className="hlx-f-seo-suite__editor-preview">
				<div className="hlx-f-seo-suite__check" aria-live="polite">
					{ serverErrors.length ? (
						<Callout tone="danger" title={ __( 'Fix before it can be printed', 'helix' ) }><ul>{ serverErrors.map( ( e ) => <li key={ e }>{ e }</li> ) }</ul></Callout>
					) : check ? (
						<Badge tone="success" icon="check-circle">{ __( 'Valid', 'helix' ) }</Badge>
					) : null }
					{ warnings.length ? <Callout tone="warning" title={ __( 'Recommended', 'helix' ) }><ul>{ warnings.map( ( e ) => <li key={ e }>{ e }</li> ) }</ul></Callout> : null }
				</div>
				<CodeBlock code={ preview } language="json" label={ postId ? __( 'JSON-LD preview for this page', 'helix' ) : __( 'JSON-LD preview (placeholders shown with site values)', 'helix' ) } maxHeight={ 420 } />
				<Stack direction="row" gap={ 2 } justify="flex-end">
					{ onCancel ? <Button variant="ghost" onClick={ onCancel }>{ __( 'Cancel', 'helix' ) }</Button> : null }
					<Button variant="primary" onClick={ () => onSave( built ) } disabled={ Object.keys( errs ).length > 0 }>{ saveLabel || __( 'Save', 'helix' ) }</Button>
				</Stack>
			</div>
		</div>
	);
}

function Templates( { summary } ) {
	const shell = useShell();
	const tpl = useApi( () => request( '/seo-suite/schema/templates' ), [] );
	const [ editing, setEditing ] = useState( null );
	const items = ( tpl.data && tpl.data.items ) || [];
	const types = summary.types || [];
	const save = ( next, msg ) =>
		request( '/seo-suite/schema/templates', { method: 'POST', data: { items: next } } )
			.then( ( r ) => {
				tpl.setData( r );
				setEditing( null );
				if ( msg ) {
					shell.toast.success( msg );
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	const scopeOptions = [ { value: 'site', label: __( 'Every page', 'helix' ) }, { value: 'front', label: __( 'Home page only', 'helix' ) }, ...types.map( ( t ) => ( { value: 'post_type:' + t, label: sprintf( /* translators: %s: post type */ __( 'Every %s', 'helix' ), t ) } ) ) ];

	if ( tpl.error ) {
		return <ErrorState error={ tpl.error } onRetry={ tpl.refetch } />;
	}
	if ( ! tpl.data ) {
		return <Skeleton lines={ 6 } />;
	}
	if ( editing ) {
		return (
			<Card>
				<CardHeader title={ editing.index === -1 ? __( 'New template', 'helix' ) : editing.item.label } />
				<Stack gap={ 3 }>
					<div className="hlx-f-seo-suite__form">
						<Input label={ __( 'Name', 'helix' ) } value={ editing.item.label } onChange={ ( v ) => setEditing( { ...editing, item: { ...editing.item, label: v } } ) } />
						<Select label={ __( 'Print on', 'helix' ) } value={ editing.item.scope } onChange={ ( v ) => setEditing( { ...editing, item: { ...editing.item, scope: v } } ) } options={ scopeOptions } />
					</div>
					<NodeEditor
						node={ editing.item.node }
						saveLabel={ __( 'Save template', 'helix' ) }
						onCancel={ () => setEditing( null ) }
						onSave={ ( node ) => {
							const item = { ...editing.item, node, label: editing.item.label || TYPES[ node[ '@type' ] ].label };
							const next = editing.index === -1 ? [ ...items, item ] : items.map( ( x, i ) => ( i === editing.index ? item : x ) );
							save( next, __( 'Template saved.', 'helix' ) );
						} }
					/>
				</Stack>
			</Card>
		);
	}
	return (
		<Card>
			<CardHeader title={ __( 'Site-wide templates', 'helix' ) } subtitle={ __( 'Printed on every matching page. Typical set: Organization and WebSite on every page, Article on every post, Breadcrumbs on pages.', 'helix' ) } actions={ <Button variant="primary" size="sm" icon="plus" onClick={ () => setEditing( { index: -1, item: { label: '', scope: 'site', enabled: true, node: { '@type': 'Organization', ...toNode( 'Organization', defaults( 'Organization' ) ) } } } ) }>{ __( 'Add template', 'helix' ) }</Button> } />
			{ items.length ? (
				<ul className="hlx-f-seo-suite__tpl-list">
					{ items.map( ( t, i ) => (
						<li key={ t.id } className="hlx-f-seo-suite__tpl">
							<div>
								<strong>{ t.label }</strong>
								<span className="hlx-f-seo-suite__sub">{ TYPES[ t.node[ '@type' ] ] ? TYPES[ t.node[ '@type' ] ].label : t.node[ '@type' ] } · { ( scopeOptions.find( ( o ) => o.value === t.scope ) || { label: t.scope } ).label }</span>
								{ t.errors && t.errors.length ? <Badge tone="danger" size="sm" icon="alert-triangle">{ sprintf( /* translators: %d: count */ __( '%d errors', 'helix' ), t.errors.length ) }</Badge> : null }
							</div>
							<Stack direction="row" gap={ 2 } align="center">
								<Toggle label={ sprintf( /* translators: %s: template */ __( 'Enable %s', 'helix' ), t.label ) } hideLabel checked={ !! t.enabled } onChange={ ( v ) => save( items.map( ( x, j ) => ( j === i ? { ...x, enabled: v } : x ) ) ) } />
								<Button size="sm" variant="secondary" onClick={ () => setEditing( { index: i, item: t } ) }>{ __( 'Edit', 'helix' ) }</Button>
								<IconButton icon="trash" label={ sprintf( /* translators: %s: template */ __( 'Delete %s', 'helix' ), t.label ) } onClick={ () => save( items.filter( ( _, j ) => j !== i ), __( 'Template deleted.', 'helix' ) ) } />
							</Stack>
						</li>
					) ) }
				</ul>
			) : (
				<EmptyState compact title={ __( 'No templates yet', 'helix' ) } description={ __( 'Start with Organization: it tells search engines your name, logo and social profiles.', 'helix' ) } />
			) }
		</Card>
	);
}

function PagePicker( { onPick } ) {
	const [ q, setQ ] = useState( '' );
	const list = useApi( () => request( '/seo-suite/meta', { query: { q, per_page: 10 } } ), [ q ] );
	return (
		<Card>
			<CardHeader title={ __( 'Choose a page', 'helix' ) } />
			<SearchField label={ __( 'Search pages and posts', 'helix' ) } value={ q } onChange={ setQ } />
			<DataTable
				caption={ __( 'Pages', 'helix' ) }
				density="compact"
				rows={ ( list.data && list.data.items ) || [] }
				rowKey={ ( r ) => r.id }
				rowLabel={ ( r ) => r.post_title }
				loading={ list.loading && ! list.data }
				onRowClick={ ( r ) => onPick( r.id ) }
				columns={ [
					{ key: 'post_title', label: __( 'Title', 'helix' ), primary: true, render: ( r ) => r.post_title || __( '(no title)', 'helix' ) },
					{ key: 'type', label: __( 'Type', 'helix' ) },
					{ key: 'has_schema', label: __( 'Structured data', 'helix' ), render: ( r ) => ( r.has_schema ? <Badge size="sm" tone="success">{ __( 'Yes', 'helix' ) }</Badge> : '—' ) },
				] }
				empty={ <EmptyState compact title={ __( 'No pages found', 'helix' ) } /> }
			/>
		</Card>
	);
}

function PageSchema( { postId, onBack } ) {
	const shell = useShell();
	const data = useApi( () => request( '/seo-suite/schema/post/' + postId ), [ postId ] );
	const [ editing, setEditing ] = useState( null );
	if ( data.error ) {
		return <ErrorState error={ data.error } onRetry={ data.refetch } />;
	}
	if ( ! data.data ) {
		return <Skeleton lines={ 6 } />;
	}
	const nodes = data.data.nodes || [];
	const save = ( next ) =>
		request( '/seo-suite/schema/post/' + postId, { method: 'POST', data: { nodes: next } } )
			.then( ( r ) => {
				data.setData( r );
				setEditing( null );
				shell.toast.success( __( 'Structured data saved for this page.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	return (
		<Card>
			<CardHeader title={ data.data.post.title } subtitle={ data.data.post.url } actions={ <Stack direction="row" gap={ 2 }><Button size="sm" variant="ghost" icon="arrow-left" onClick={ onBack }>{ __( 'Other page', 'helix' ) }</Button>{ editing === null ? <Button size="sm" variant="primary" icon="plus" onClick={ () => setEditing( -1 ) }>{ __( 'Add item', 'helix' ) }</Button> : null }</Stack> } />
			{ editing !== null ? (
				<NodeEditor node={ editing === -1 ? { '@type': 'FAQPage' } : nodes[ editing ] } postId={ postId } onCancel={ () => setEditing( null ) } saveLabel={ __( 'Save for this page', 'helix' ) } onSave={ ( n ) => save( editing === -1 ? [ ...nodes, n ] : nodes.map( ( x, i ) => ( i === editing ? n : x ) ) ) } />
			) : nodes.length ? (
				<ul className="hlx-f-seo-suite__tpl-list">
					{ nodes.map( ( n, i ) => (
						<li key={ i } className="hlx-f-seo-suite__tpl">
							<strong>{ TYPES[ n[ '@type' ] ] ? TYPES[ n[ '@type' ] ].label : n[ '@type' ] }</strong>
							<Stack direction="row" gap={ 2 }>
								<Button size="sm" variant="secondary" onClick={ () => setEditing( i ) }>{ __( 'Edit', 'helix' ) }</Button>
								<IconButton icon="trash" label={ __( 'Remove item', 'helix' ) } onClick={ () => save( nodes.filter( ( _, j ) => j !== i ) ) } />
							</Stack>
						</li>
					) ) }
				</ul>
			) : (
				<EmptyState compact title={ __( 'No page-specific structured data', 'helix' ) } description={ __( 'Site-wide templates still apply. Add an FAQ, Product, Event or Service item that only belongs on this page.', 'helix' ) } />
			) }
		</Card>
	);
}

export default function SchemaTab( { summary } ) {
	const [ mode, setMode ] = useState( 'templates' );
	const [ postId, setPostId ] = useState( 0 );
	const conflict = summary.conflicts.seo;
	return (
		<div className="hlx-f-seo-suite__stack">
			{ conflict && ! summary.settings.override_conflicts ? <Callout tone="info" title={ __( 'Output paused', 'helix' ) }>{ conflictText( conflict ) }</Callout> : ! summary.output.schema ? <EnableHint what={ __( 'Structured data output', 'helix' ) } onOpen={ () => setParams( { tab: 'settings' } ) } /> : null }
			<SegmentedControl label={ __( 'Edit', 'helix' ) } value={ mode } onChange={ setMode } options={ [ { value: 'templates', label: __( 'Site-wide templates', 'helix' ) }, { value: 'page', label: __( 'A single page', 'helix' ) } ] } />
			{ mode === 'templates' ? <Templates summary={ summary } /> : postId ? <PageSchema postId={ postId } onBack={ () => setPostId( 0 ) } /> : <PagePicker onPick={ setPostId } /> }
			<p className="hlx-f-seo-suite__muted">{ __( 'Items with errors are never printed. After switching output on, check a page with Google\'s Rich Results Test.', 'helix' ) }</p>
		</div>
	);
}
