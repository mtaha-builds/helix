/**
 * /client-portal — switch the portal on, create and revoke per-client read-only links,
 * and preview exactly what a client will see.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	Badge,
	Input,
	Select,
	Switch,
	Callout,
	DataTable,
	Modal,
	Stack,
	EmptyState,
	ErrorState,
	SkeletonCard,
	RelativeTime,
	CopyButton,
	CodeBlock,
	GradeChip,
	KeyValue,
} from '../../components';
import { useApi, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { teams, money, fmtDate, STATUS } from './api';

const LINK_TONE = { active: 'success', expired: 'neutral', revoked: 'danger' };

function CreateLink( { open, clients, onClose, onCreated } ) {
	const [ clientId, setClientId ] = useState( '' );
	const [ label, setLabel ] = useState( '' );
	const [ days, setDays ] = useState( '90' );
	const [ busy, setBusy ] = useState( false );
	const [ err, setErr ] = useState( '' );
	const [ url, setUrl ] = useState( '' );
	useEffect( () => {
		if ( open ) {
			setClientId( clients[ 0 ] ? String( clients[ 0 ].id ) : '' );
			setLabel( '' );
			setDays( '90' );
			setErr( '' );
			setUrl( '' );
		}
	}, [ open ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const create = () => {
		setBusy( true );
		teams
			.createPortal( { client_id: parseInt( clientId, 10 ), label, days: parseInt( days, 10 ) } )
			.then( ( res ) => {
				setUrl( res.url );
				onCreated();
			} )
			.catch( ( e ) => setErr( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Modal
			open={ open }
			onClose={ onClose }
			title={ url ? __( 'Copy the portal link now', 'helix' ) : __( 'New portal link', 'helix' ) }
			description={ url ? __( 'For safety Helix stores only a fingerprint of this link, so it is shown once. Copy it and send it to your client.', 'helix' ) : __( 'Anyone with the link can view this client\'s portal, so send it only to them.', 'helix' ) }
			footer={
				url ? (
					<Button variant="primary" onClick={ onClose }>{ __( 'Done', 'helix' ) }</Button>
				) : (
					<>
						<Button variant="secondary" onClick={ onClose }>{ __( 'Cancel', 'helix' ) }</Button>
						<Button variant="primary" onClick={ create } loading={ busy } disabled={ ! clientId }>{ __( 'Create link', 'helix' ) }</Button>
					</>
				)
			}
		>
			{ url ? (
				<Stack gap={ 3 }>
					<CodeBlock code={ url } label={ __( 'Portal link', 'helix' ) } />
					<CopyButton text={ url } showLabel label={ __( 'Copy link', 'helix' ) } copiedLabel={ __( 'Copied', 'helix' ) } />
				</Stack>
			) : (
				<div className="hlx-f-teams__form">
					{ err ? <Callout tone="danger">{ err }</Callout> : null }
					<Select label={ __( 'Client', 'helix' ) } value={ clientId } onChange={ setClientId } options={ clients.map( ( c ) => ( { value: String( c.id ), label: c.company || c.name } ) ) } />
					<Input label={ __( 'Label (optional)', 'helix' ) } value={ label } onChange={ setLabel } help={ __( 'Only you see this, e.g. "Sent to Sarah, March".', 'helix' ) } />
					<Select
						label={ __( 'Expires', 'helix' ) }
						value={ days }
						onChange={ setDays }
						options={ [
							{ value: '30', label: __( 'After 30 days', 'helix' ) },
							{ value: '90', label: __( 'After 90 days', 'helix' ) },
							{ value: '365', label: __( 'After one year', 'helix' ) },
							{ value: '0', label: __( 'Never (revoke by hand)', 'helix' ) },
						] }
					/>
				</div>
			) }
		</Modal>
	);
}

function Preview( { clientId } ) {
	const { data, loading, error, refetch } = useApi( () => ( clientId ? teams.previewPortal( clientId ) : Promise.resolve( null ) ), [ clientId ] );
	if ( ! clientId ) {
		return null;
	}
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	if ( loading || ! data ) {
		return <SkeletonCard lines={ 5 } />;
	}
	return (
		<Stack gap={ 3 }>
			<KeyValue
				items={ [
					{ label: __( 'Site health', 'helix' ), value: data.score ? <Stack direction="row" gap={ 2 } align="center"><GradeChip grade={ data.score.grade } score={ data.score.score } size="sm" /><span>{ data.score.label }</span></Stack> : __( 'Not shown (no finished scan, or switched off)', 'helix' ) },
					{ label: __( 'Latest report', 'helix' ), value: data.report ? `${ data.report.title } · ${ fmtDate( data.report.created_at ) }` : __( 'None yet', 'helix' ) },
					{ label: __( 'Uptime', 'helix' ), value: data.uptime ? `${ data.uptime.uptime_percent }% · ${ sprintf( /* translators: %d: days */ __( 'last %d days', 'helix' ), data.uptime.period_days ) }` : __( 'Not available on this site', 'helix' ) },
					{ label: __( 'Support requests', 'helix' ), value: Array.isArray( data.tickets ) ? sprintf( /* translators: %d: count */ __( '%d shown', 'helix' ), data.tickets.length ) : __( 'Support desk not installed', 'helix' ) },
				] }
			/>
			<DataTable
				caption={ __( 'Invoices the client sees', 'helix' ) }
				density="compact"
				rows={ data.invoices || [] }
				rowKey={ ( r ) => r.id }
				columns={ [
					{ key: 'number', label: __( 'Invoice', 'helix' ), primary: true },
					{ key: 'status', label: __( 'Status', 'helix' ), render: ( r ) => <Badge size="sm" tone={ ( STATUS[ r.status ] || {} ).tone }>{ ( STATUS[ r.status ] || {} ).label }</Badge> },
					{ key: 'total', label: __( 'Amount', 'helix' ), numeric: true, render: ( r ) => money( r.total, r.currency ) },
				] }
				empty={ <EmptyState compact title={ __( 'No invoices to show', 'helix' ) } description={ __( 'Drafts are never shown to clients.', 'helix' ) } /> }
			/>
		</Stack>
	);
}

export default function PortalPage() {
	const shell = useShell();
	const settingsQ = useApi( () => teams.settings(), [] );
	const links = useApi( () => teams.portal( 0 ), [] );
	const clientsQ = useApi( () => teams.clients( { per_page: 100 } ), [] );
	const [ creating, setCreating ] = useState( false );
	const [ previewId, setPreviewId ] = useState( '' );
	useEffect( () => {
		shell.setPageTitle( __( 'Client portal', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps
	const s = ( settingsQ.data && settingsQ.data.settings ) || {};
	const clients = ( clientsQ.data && clientsQ.data.items ) || [];
	const save = ( patch, msg ) =>
		teams.saveSettings( patch ).then( () => { settingsQ.refetch(); shell.toast.success( msg ); } ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	const toggle = async ( on ) => {
		if ( on && ! ( await shell.confirm( { title: __( 'Switch the client portal on?', 'helix' ), message: __( 'Helix will answer portal links on your public site. Pages are read-only, hidden from search engines, never cached and rate limited. Nothing changes for normal visitors.', 'helix' ), confirmLabel: __( 'Switch on', 'helix' ) } ) ) ) {
			return;
		}
		save( { portal_enabled: on }, on ? __( 'Client portal is on', 'helix' ) : __( 'Client portal is off. Existing links stop working until you switch it back on.', 'helix' ) );
	};
	const revoke = async ( row ) => {
		if ( await shell.confirm( { title: __( 'Revoke this link?', 'helix' ), message: __( 'It stops working immediately. You can create a new one at any time.', 'helix' ), confirmLabel: __( 'Revoke', 'helix' ), danger: true } ) ) {
			teams.revokePortal( row.id ).then( () => { links.refetch(); shell.toast.success( __( 'Link revoked', 'helix' ) ); } ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};
	if ( settingsQ.error ) {
		return <div className="hlx-f-teams"><ErrorState error={ settingsQ.error } onRetry={ settingsQ.refetch } /></div>;
	}
	return (
		<div className="hlx-f-teams">
			<PageHeader title={ __( 'Client portal', 'helix' ) } description={ __( 'A private, read-only page per client with their site score, latest report, invoices and support requests. No WordPress login needed.', 'helix' ) } icon="globe" badge={ s.portal_enabled ? <Badge tone="success">{ __( 'On', 'helix' ) }</Badge> : <Badge tone="neutral">{ __( 'Off', 'helix' ) }</Badge> } />
			{ ! settingsQ.data ? <SkeletonCard lines={ 4 } /> : (
				<Card>
					<Stack gap={ 3 }>
						<Switch label={ __( 'Turn on the client portal', 'helix' ) } checked={ !! s.portal_enabled } onChange={ toggle } help={ __( 'Off by default. When off, every portal link shows "not available" and nothing runs on your public pages.', 'helix' ) } />
						<div className="hlx-f-teams__checks">
							<Switch label={ __( 'Show the Helix Score and grades', 'helix' ) } checked={ !! s.portal_show_score } onChange={ ( v ) => save( { portal_show_score: v }, __( 'Saved', 'helix' ) ) } />
							<Switch label={ __( 'Show the latest client report', 'helix' ) } checked={ !! s.portal_show_report } onChange={ ( v ) => save( { portal_show_report: v }, __( 'Saved', 'helix' ) ) } />
							<Switch label={ __( 'Show uptime (when available)', 'helix' ) } checked={ !! s.portal_show_uptime } onChange={ ( v ) => save( { portal_show_uptime: v }, __( 'Saved', 'helix' ) ) } />
							<Switch label={ __( 'Show invoices', 'helix' ) } checked={ !! s.portal_show_invoices } onChange={ ( v ) => save( { portal_show_invoices: v }, __( 'Saved', 'helix' ) ) } />
							<Switch label={ __( 'Show support requests (when the support desk is installed)', 'helix' ) } checked={ !! s.portal_show_tickets } onChange={ ( v ) => save( { portal_show_tickets: v }, __( 'Saved', 'helix' ) ) } />
						</div>
						{ settingsQ.data.host && settingsQ.data.host.wpcom ? (
							<Callout tone="info">{ __( 'On WordPress.com the portal sends "do not cache" headers, so the edge cache never stores a client\'s page.', 'helix' ) }</Callout>
						) : null }
					</Stack>
				</Card>
			) }
			<Card pad={ false }>
				<CardHeader
					title={ __( 'Portal links', 'helix' ) }
					subtitle={ __( 'Each link belongs to one client. Revoke it any time; archived clients lose their links automatically.', 'helix' ) }
					actions={ <Button variant="primary" icon="plus" onClick={ () => setCreating( true ) } disabled={ ! clients.length }>{ __( 'New link', 'helix' ) }</Button> }
				/>
				{ links.error ? <ErrorState error={ links.error } onRetry={ links.refetch } /> : (
					<DataTable
						caption={ __( 'Client portal links', 'helix' ) }
						rows={ ( links.data && links.data.items ) || [] }
						rowKey={ ( r ) => r.id }
						loading={ links.loading }
						columns={ [
							{ key: 'client_name', label: __( 'Client', 'helix' ), primary: true, render: ( r ) => <span><strong>{ r.client_name }</strong>{ r.label ? <span className="hlx-f-teams__muted hlx-f-teams__block">{ r.label }</span> : null }</span> },
							{ key: 'status', label: __( 'Status', 'helix' ), render: ( r ) => <Badge size="sm" tone={ LINK_TONE[ r.status ] }>{ { active: __( 'Active', 'helix' ), expired: __( 'Expired', 'helix' ), revoked: __( 'Revoked', 'helix' ) }[ r.status ] }</Badge> },
							{ key: 'expires_at', label: __( 'Expires', 'helix' ), render: ( r ) => ( r.expires_at ? <RelativeTime date={ r.expires_at } /> : __( 'Never', 'helix' ) ) },
							{ key: 'last_used_at', label: __( 'Last opened', 'helix' ), render: ( r ) => ( r.last_used_at ? <RelativeTime date={ r.last_used_at } /> : __( 'Not yet', 'helix' ) ) },
							{ key: 'uses', label: __( 'Views', 'helix' ), numeric: true },
							{ key: 'actions', label: __( 'Actions', 'helix' ), hideLabel: true, align: 'end', render: ( r ) => ( r.status === 'active' ? <Button size="sm" variant="ghost" onClick={ () => revoke( r ) }>{ __( 'Revoke', 'helix' ) }</Button> : null ) },
						] }
						empty={ <EmptyState title={ __( 'No portal links yet', 'helix' ) } description={ clients.length ? __( 'Create a link for a client, then send it to them.', 'helix' ) : __( 'Add a client in Billing first.', 'helix' ) } action={ clients.length ? <Button variant="primary" icon="plus" onClick={ () => setCreating( true ) }>{ __( 'New link', 'helix' ) }</Button> : <Button variant="secondary" to="/billing" params={ { tab: 'clients' } }>{ __( 'Open billing', 'helix' ) }</Button> } /> }
					/>
				) }
			</Card>
			<Card>
				<CardHeader title={ __( 'Preview what a client sees', 'helix' ) } subtitle={ __( 'The same data the portal page shows, without creating a link.', 'helix' ) } level={ 3 } actions={ <Select hideLabel label={ __( 'Client to preview', 'helix' ) } value={ previewId } onChange={ setPreviewId } options={ [ { value: '', label: __( 'Choose a client', 'helix' ) }, ...clients.map( ( c ) => ( { value: String( c.id ), label: c.company || c.name } ) ) ] } /> } />
				{ previewId ? <Preview clientId={ parseInt( previewId, 10 ) } /> : <p className="hlx-f-teams__muted">{ __( 'Pick a client to preview their portal.', 'helix' ) }</p> }
			</Card>
			<CreateLink open={ creating } clients={ clients.filter( ( c ) => ! c.archived ) } onClose={ () => setCreating( false ) } onCreated={ links.refetch } />
		</div>
	);
}
