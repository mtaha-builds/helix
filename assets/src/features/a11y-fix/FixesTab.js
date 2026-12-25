/**
 * Switchable front-end fixes. Changes are drafted locally, previewed on the live site
 * (only for the signed-in admin), then saved after a confirmation.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Callout,
	Card,
	CardHeader,
	CodeBlock,
	DataTable,
	EmptyState,
	RelativeTime,
	Stack,
	Tag,
	Toggle,
	Icon,
} from '../../components';
import { request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import HowToDrawer from './HowTo';
import { IMPACT_TONES } from './labels';

function openPreview( shell, ids ) {
	// Open the tab synchronously (popup blockers), then point it at the signed URL.
	const win = window.open( '', '_blank' );
	request( '/a11y-fix/preview-url', { query: { fixes: ids.join( ',' ) } } )
		.then( ( res ) => {
			if ( win ) {
				win.opener = null;
				win.location.href = res.url;
			} else {
				window.location.href = res.url;
			}
		} )
		.catch( ( e ) => {
			if ( win ) {
				win.close();
			}
			shell.toast.error( errorMessage( e ) );
		} );
}

function FixCard( { fix, checked, onChange, failing, disabled, highlight } ) {
	const shell = useShell();
	const [ open, setOpen ] = useState( false );
	const ref = useRef( null );
	useEffect( () => {
		if ( highlight && ref.current ) {
			ref.current.scrollIntoView( { block: 'center' } );
		}
	}, [ highlight ] );
	const changed = checked !== fix.enabled;
	return (
		<Card className={ 'hlx-f-a11y-fix__fix' + ( checked ? ' is-on' : '' ) + ( highlight ? ' is-highlight' : '' ) }>
			<div className="hlx-f-a11y-fix__fix-head" ref={ ref }>
				<div className="hlx-f-a11y-fix__fix-text">
					<h3 className="hlx-f-a11y-fix__fix-title">
						{ fix.title }
						{ changed ? <Badge tone="warning" size="sm">{ __( 'Unsaved', 'helix' ) }</Badge> : null }
					</h3>
					<p>{ fix.summary }</p>
				</div>
				<Toggle
					label={ fix.title }
					hideLabel
					checked={ checked }
					disabled={ disabled }
					onChange={ onChange }
				/>
			</div>
			<Stack direction="row" gap={ 2 } wrap align="center" className="hlx-f-a11y-fix__fix-meta">
				<Tag>{ sprintf( /* translators: %s: WCAG success criterion */ __( 'WCAG %s', 'helix' ), fix.wcag ) }</Tag>
				{ fix.rules.map( ( r ) => (
					<Tag key={ r } icon="code">
						{ r }
					</Tag>
				) ) }
				{ failing && failing.pages ? (
					<Badge tone="warning" icon="alert-triangle" size="sm">
						{ sprintf(
							/* translators: %d: pages */
							_n( 'Fails on %d audited page', 'Fails on %d audited pages', failing.pages, 'helix' ),
							failing.pages
						) }
					</Badge>
				) : null }
			</Stack>
			<div className="hlx-f-a11y-fix__fix-actions">
				<Button size="sm" variant="secondary" icon="eye" onClick={ () => openPreview( shell, [ fix.id ] ) }>
					{ __( 'Preview on site', 'helix' ) }
				</Button>
				<Button size="sm" variant="ghost" icon={ open ? 'chevron-up' : 'chevron-down' } aria-expanded={ open } onClick={ () => setOpen( ! open ) }>
					{ open ? __( 'Hide details', 'helix' ) : __( 'What it changes', 'helix' ) }
				</Button>
			</div>
			{ open ? (
				<div className="hlx-f-a11y-fix__fix-details">
					<p>{ fix.changes }</p>
					{ fix.host ? (
						<p className="hlx-f-a11y-fix__muted">
							<Icon name="cloud" size={ 16 } /> { fix.host }
						</p>
					) : null }
					<div className="hlx-f-a11y-fix__compare">
						<CodeBlock code={ fix.before } language="html" label={ __( 'Before', 'helix' ) } />
						<CodeBlock code={ fix.after } language="html" label={ __( 'After', 'helix' ) } />
					</div>
					<Button
						size="sm"
						variant="ghost"
						icon="list"
						onClick={ () =>
							shell.openDrawer( {
								title: __( 'The lasting fix', 'helix' ),
								subtitle: fix.title,
								width: 560,
								content: <HowToDrawer code={ fix.guide } />,
							} )
						}
					>
						{ __( 'How to fix it in the theme', 'helix' ) }
					</Button>
				</div>
			) : null }
		</Card>
	);
}

function AuditTable( { audit, fixes } ) {
	const shell = useShell();
	const titles = useMemo( () => {
		const m = {};
		fixes.forEach( ( f ) => ( m[ f.id ] = f.title ) );
		return m;
	}, [ fixes ] );
	if ( ! audit.available ) {
		return null;
	}
	if ( ! audit.run_at ) {
		return (
			<Card>
				<EmptyState
					compact
					title={ __( 'No accessibility audit yet', 'helix' ) }
					description={ __( 'Run an accessibility audit to see which failing rules a fix here can address.', 'helix' ) }
					action={ <Button onClick={ () => shell.navigate( '/audits' ) }>{ __( 'Open Audits', 'helix' ) }</Button> }
				/>
			</Card>
		);
	}
	const columns = [
		{
			key: 'help',
			label: __( 'Failing rule', 'helix' ),
			primary: true,
			render: ( r ) => (
				<span className="hlx-f-a11y-fix__rule">
					<span>{ r.help }</span>
					<code>{ r.id }</code>
				</span>
			),
		},
		{
			key: 'impact',
			label: __( 'Impact', 'helix' ),
			width: '110px',
			render: ( r ) => <Badge tone={ IMPACT_TONES[ r.impact ] || 'neutral' } size="sm">{ r.impact || '—' }</Badge>,
		},
		{ key: 'pages', label: __( 'Pages', 'helix' ), numeric: true, width: '80px', sortable: true },
		{
			key: 'fix',
			label: __( 'Addressed by', 'helix' ),
			render: ( r ) => {
				if ( r.fixes.length ) {
					return (
						<Stack direction="row" gap={ 1 } wrap>
							{ r.fixes.map( ( id ) => (
								<Badge key={ id } tone={ r.fixes_on.indexOf( id ) !== -1 ? 'success' : 'info' } icon={ r.fixes_on.indexOf( id ) !== -1 ? 'check' : 'wrench' } size="sm">
									{ titles[ id ] || id }
									{ r.fixes_on.indexOf( id ) !== -1 ? ' · ' + __( 'on', 'helix' ) : '' }
								</Badge>
							) ) }
						</Stack>
					);
				}
				if ( r.tool === 'alt' ) {
					return (
						<Button size="sm" variant="ghost" onClick={ () => shell.navigate( '/a11y-fix', { tab: 'alt' } ) }>
							{ __( 'Alt text editor', 'helix' ) }
						</Button>
					);
				}
				if ( r.tool === 'markup' ) {
					return (
						<Button size="sm" variant="ghost" onClick={ () => shell.navigate( '/a11y-fix', { tab: 'markup' } ) }>
							{ __( 'Markup report', 'helix' ) }
						</Button>
					);
				}
				return <span className="hlx-f-a11y-fix__muted">{ __( 'Needs a change in the theme or content', 'helix' ) }</span>;
			},
		},
		{
			key: 'guide',
			label: __( 'Guide', 'helix' ),
			hideLabel: true,
			width: '120px',
			render: ( r ) => (
				<Button
					size="sm"
					variant="ghost"
					icon="list"
					onClick={ () =>
						shell.openDrawer( {
							title: __( 'How to fix', 'helix' ),
							subtitle: r.help,
							width: 560,
							content: <HowToDrawer code={ r.guide } />,
						} )
					}
				>
					{ __( 'Steps', 'helix' ) }
				</Button>
			),
		},
	];
	return (
		<Card pad={ false }>
			<div className="hlx-f-a11y-fix__card-head">
				<CardHeader
					title={ __( 'From your last accessibility audit', 'helix' ) }
					subtitle={
						<>
							{ __( 'Finished', 'helix' ) } <RelativeTime date={ audit.run_at } />
						</>
					}
					icon="accessibility"
				/>
			</div>
			<DataTable
				caption={ __( 'Failing accessibility rules and what in Helix addresses them', 'helix' ) }
				columns={ columns }
				rows={ audit.rules }
				rowKey={ ( r ) => r.id }
				defaultSort={ { key: 'pages', order: 'desc' } }
				perPage={ 10 }
				density="compact"
				empty={ <EmptyState compact illustration="success" title={ __( 'No failing rules in the last audit', 'helix' ) } description={ __( 'Run the audit again after changes to the theme or content.', 'helix' ) } action={ <Button onClick={ () => shell.navigate( '/audits' ) }>{ __( 'Open Audits', 'helix' ) }</Button> } /> }
			/>
		</Card>
	);
}

export default function FixesTab( { overview, params } ) {
	const shell = useShell();
	const data = overview.data;
	const [ draft, setDraft ] = useState( () => {
		const d = {};
		data.fixes.forEach( ( f ) => ( d[ f.id ] = f.enabled ) );
		return d;
	} );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		const d = {};
		data.fixes.forEach( ( f ) => ( d[ f.id ] = f.enabled ) );
		setDraft( d );
	}, [ data ] );

	const failingByFix = useMemo( () => {
		const m = {};
		( data.audit.rules || [] ).forEach( ( r ) =>
			r.fixes.forEach( ( id ) => {
				m[ id ] = { pages: Math.max( m[ id ] ? m[ id ].pages : 0, r.pages ) };
			} )
		);
		return m;
	}, [ data ] );

	const dirty = data.fixes.filter( ( f ) => draft[ f.id ] !== f.enabled );
	const turningOn = dirty.filter( ( f ) => draft[ f.id ] );
	const draftOn = data.fixes.filter( ( f ) => draft[ f.id ] ).map( ( f ) => f.id );

	const save = async () => {
		if ( turningOn.length ) {
			const ok = await shell.confirm( {
				title: _n( 'Switch on this fix for visitors?', 'Switch on these fixes for visitors?', turningOn.length, 'helix' ),
				message: (
					<>
						<p>{ __( 'Visitors will get these changes on every page right away:', 'helix' ) }</p>
						<ul className="hlx-f-a11y-fix__confirm-list">
							{ turningOn.map( ( f ) => (
								<li key={ f.id }>{ f.title }</li>
							) ) }
						</ul>
						<p>{ __( 'You can switch any fix off again at any time; it leaves nothing behind. If a page cache is in use, cached pages update when the cache refreshes.', 'helix' ) }</p>
					</>
				),
				confirmLabel: __( 'Switch on', 'helix' ),
			} );
			if ( ! ok ) {
				return;
			}
		}
		const fixes = {};
		dirty.forEach( ( f ) => ( fixes[ f.id ] = !! draft[ f.id ] ) );
		setSaving( true );
		const before = {};
		dirty.forEach( ( f ) => ( before[ f.id ] = f.enabled ) );
		request( '/a11y-fix/fixes', { method: 'POST', data: { fixes, confirm: true } } )
			.then( ( next ) => {
				overview.setData( next );
				shell.undoToast( __( 'Accessibility fixes saved.', 'helix' ), () =>
					request( '/a11y-fix/fixes', { method: 'POST', data: { fixes: before, confirm: true } } ).then( ( back ) => overview.setData( back ) )
				);
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSaving( false ) );
	};

	const reset = () => {
		const d = {};
		data.fixes.forEach( ( f ) => ( d[ f.id ] = f.enabled ) );
		setDraft( d );
	};

	return (
		<div className="hlx-f-a11y-fix__tab">
			{ data.killed ? (
				<Callout tone="warning" title={ __( 'Fixes are switched off by HELIX_DISABLE_A11Y_FIXES', 'helix' ) }>
					{ __( 'The constant is set in wp-config.php, so no fix reaches visitors whatever the switches below say. Remove it to use the fixes again.', 'helix' ) }
				</Callout>
			) : null }
			<Callout tone="info" title={ __( 'Why not an overlay toolbar?', 'helix' ) }>
				{ __( 'Overlay widgets guess at fixes on top of a broken page and often get in the way of screen reader users. These fixes are small, specific and only add what is missing. Use them while the theme is fixed properly, and check each one with Preview first.', 'helix' ) }
			</Callout>
			{ data.host && data.host.wpcom ? (
				<Callout tone="neutral" title={ __( 'WordPress.com hosting', 'helix' ) }>
					{ __( 'The fixes run in the visitor’s browser from one small file, so they work behind the WordPress.com page cache and change nothing on the server. After switching a fix on, cached pages pick it up when the cache refreshes.', 'helix' ) }
				</Callout>
			) : null }

			<div className="hlx-f-a11y-fix__bar" role="region" aria-label={ __( 'Save fixes', 'helix' ) }>
				<span className="hlx-f-a11y-fix__bar-text" aria-live="polite">
					{ dirty.length
						? sprintf( /* translators: %d: count */ _n( '%d unsaved change', '%d unsaved changes', dirty.length, 'helix' ), dirty.length )
						: sprintf(
								/* translators: 1: fixes on, 2: size in KB */
								_n( '%1$d fix on. Visitors load one %2$s KB file.', '%1$d fixes on. Visitors load one %2$s KB file.', data.enabled.length, 'helix' ),
								data.enabled.length,
								String( data.payload_kb || 0 )
						  ) }
					{ ! dirty.length && ! data.enabled.length ? ' ' + __( 'Nothing is added to your pages.', 'helix' ) : '' }
				</span>
				<Stack direction="row" gap={ 2 } wrap>
					<Button size="sm" variant="secondary" icon="eye" disabled={ ! draftOn.length } onClick={ () => openPreview( shell, draftOn ) }>
						{ __( 'Preview selected', 'helix' ) }
					</Button>
					{ dirty.length ? (
						<Button size="sm" variant="ghost" onClick={ reset }>
							{ __( 'Discard', 'helix' ) }
						</Button>
					) : null }
					<Button size="sm" variant="primary" loading={ saving } disabled={ ! dirty.length || saving } onClick={ save }>
						{ __( 'Save', 'helix' ) }
					</Button>
				</Stack>
			</div>

			<div className="hlx-f-a11y-fix__fixes">
				{ data.fixes.map( ( f ) => (
					<FixCard
						key={ f.id }
						fix={ f }
						checked={ !! draft[ f.id ] }
						disabled={ saving }
						failing={ failingByFix[ f.id ] }
						highlight={ params.focus === f.id }
						onChange={ ( v ) => setDraft( { ...draft, [ f.id ]: v } ) }
					/>
				) ) }
			</div>

			<AuditTable audit={ data.audit } fixes={ data.fixes } />
		</div>
	);
}

