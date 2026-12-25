/**
 * Tickets tab: stats, filters, server-paged table, new-ticket modal and a ticket drawer
 * with the conversation, internal notes, attachments, SLA timers and the snapshot.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Badge,
	Card,
	DataTable,
	FilterBar,
	useUrlFilters,
	StatCard,
	Grid,
	EmptyState,
	ErrorState,
	Modal,
	Drawer,
	Input,
	Textarea,
	Select,
	Checkbox,
	SegmentedControl,
	RelativeTime,
	Avatar,
	Callout,
	Skeleton,
	Stack,
	CodeBlock,
	Icon,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { setParams } from '../../app/router';
import { PriorityBadge } from './PriorityBadge';
import { STATUS, CATEGORY, PRIORITY, timerText } from './labels';

const PER_PAGE = 25;

export function StatusBadge( { status } ) {
	const s = STATUS[ status ] || STATUS.open;
	return (
		<Badge tone={ s.tone } icon={ s.icon } size="sm">
			{ s.label }
		</Badge>
	);
}

function Timer( { t, label } ) {
	const x = timerText( t );
	return (
		<span className={ 'hlx-f-care__timer is-' + ( t ? t.state : 'none' ) }>
			<Icon name={ x.icon } size={ 16 } />
			<span>
				{ label ? <span className="hlx-f-care__sr">{ label }: </span> : null }
				{ x.text }
			</span>
		</span>
	);
}

function UploadField( { files, setFiles, maxMb } ) {
	const shell = useShell();
	const input = useRef( null );
	const [ busy, setBusy ] = useState( false );
	const pick = ( e ) => {
		const list = Array.prototype.slice.call( e.target.files || [] ).slice( 0, 10 - files.length );
		if ( ! list.length ) {
			return;
		}
		setBusy( true );
		let chain = Promise.resolve( [] );
		list.forEach( ( f ) => {
			chain = chain.then( ( acc ) => {
				const body = new window.FormData();
				body.append( 'file', f );
				return request( '/care/uploads', { method: 'POST', body } )
					.then( ( meta ) => acc.concat( [ meta ] ) )
					.catch( ( err ) => {
						shell.toast.error( f.name + ': ' + errorMessage( err ) );
						return acc;
					} );
			} );
		} );
		chain.then( ( added ) => setFiles( files.concat( added ) ) ).finally( () => {
			setBusy( false );
			if ( input.current ) {
				input.current.value = '';
			}
		} );
	};
	return (
		<div className="hlx-f-care__upload">
			<input ref={ input } type="file" multiple className="hlx-f-care__sr" id="hlx-care-file" onChange={ pick } />
			<Button variant="secondary" size="sm" icon="upload" loading={ busy } onClick={ () => input.current && input.current.click() }>
				{ __( 'Attach files', 'helix' ) }
			</Button>
			<span className="hlx-f-care__muted">
				{ sprintf( /* translators: %d: MB */ __( 'Images, PDF, text, CSV, ZIP or Office files, up to %d MB each.', 'helix' ), maxMb || 5 ) }
			</span>
			{ files.length ? (
				<ul className="hlx-f-care__files">
					{ files.map( ( f ) => (
						<li key={ f.id }>
							<Icon name="file" size={ 16 } />
							<span>{ f.name }</span>
							<button type="button" className="hlx-f-care__file-x" aria-label={ sprintf( /* translators: %s: file */ __( 'Remove %s', 'helix' ), f.name ) } onClick={ () => setFiles( files.filter( ( x ) => x.id !== f.id ) ) }>
								<Icon name="x-circle" size={ 16 } />
							</button>
						</li>
					) ) }
				</ul>
			) : null }
		</div>
	);
}

function NewTicket( { open, onClose, onCreated, summary, preset } ) {
	const shell = useShell();
	const s = ( summary && summary.settings ) || {};
	const blank = {
		subject: preset.subject || '',
		description: preset.ref ? sprintf( /* translators: %s: issue reference */ __( 'About Helix issue %s.', 'helix' ), preset.ref ) + '\n\n' : '',
		priority: 'normal',
		category: 'question',
		assignee_id: 0,
		snapshot: s.attach_snapshot !== false,
	};
	const [ d, setD ] = useState( blank );
	const [ files, setFiles ] = useState( [] );
	const [ saving, setSaving ] = useState( false );
	const [ err, setErr ] = useState( {} );
	useEffect( () => {
		if ( open ) {
			setD( blank );
			setFiles( [] );
			setErr( {} );
		}
	}, [ open ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const set = ( k ) => ( v ) => setD( { ...d, [ k ]: v } );
	const sla = summary && summary.sla && summary.sla.targets ? summary.sla.targets[ d.priority ] : null;
	const submit = () => {
		const e = {};
		if ( ! d.subject.trim() ) {
			e.subject = __( 'Add a short subject.', 'helix' );
		}
		if ( ! d.description.trim() ) {
			e.description = __( 'Describe what happened and what you expected.', 'helix' );
		}
		setErr( e );
		if ( Object.keys( e ).length ) {
			return;
		}
		setSaving( true );
		request( '/care/tickets', { method: 'POST', data: { ...d, attachments: files } } )
			.then( ( t ) => {
				shell.toast.success( sprintf( /* translators: %s: ticket number */ __( 'Ticket %s created.', 'helix' ), t.number ) );
				onCreated( t );
			} )
			.catch( ( x ) => shell.toast.error( errorMessage( x ) ) )
			.finally( () => setSaving( false ) );
	};
	const team = ( summary && summary.team ) || [];
	return (
		<Modal
			open={ open }
			onClose={ onClose }
			size="lg"
			title={ __( 'New support ticket', 'helix' ) }
			description={ __( 'The more detail you give, the faster this gets fixed: what you did, what you saw, and on which page.', 'helix' ) }
			footer={
				<Stack direction="row" gap={ 2 } justify="end">
					<Button variant="ghost" onClick={ onClose }>
						{ __( 'Cancel', 'helix' ) }
					</Button>
					<Button variant="primary" icon="send" loading={ saving } onClick={ submit }>
						{ __( 'Create ticket', 'helix' ) }
					</Button>
				</Stack>
			}
		>
			<div className="hlx-f-care__form">
				<Input label={ __( 'Subject', 'helix' ) } value={ d.subject } onChange={ set( 'subject' ) } error={ err.subject } required />
				<Grid columns={ 3 } gap={ 3 } min={ 160 }>
					<Select label={ __( 'Priority', 'helix' ) } value={ d.priority } onChange={ set( 'priority' ) } options={ Object.keys( PRIORITY ).map( ( k ) => ( { value: k, label: PRIORITY[ k ] } ) ) } />
					<Select label={ __( 'Category', 'helix' ) } value={ d.category } onChange={ set( 'category' ) } options={ Object.keys( CATEGORY ).map( ( k ) => ( { value: k, label: CATEGORY[ k ] } ) ) } />
					<Select
						label={ __( 'Assignee', 'helix' ) }
						value={ String( d.assignee_id ) }
						onChange={ ( v ) => set( 'assignee_id' )( parseInt( v, 10 ) || 0 ) }
						options={ [ { value: '0', label: __( 'Unassigned', 'helix' ) } ].concat( team.map( ( u ) => ( { value: String( u.id ), label: u.name } ) ) ) }
					/>
				</Grid>
				{ sla ? (
					<p className="hlx-f-care__muted hlx-f-care__sla-hint">
						<Icon name="timer" size={ 16 } />{ ' ' }
						{ sla.calendar === '24x7'
							? __( 'Targets for this priority count around the clock.', 'helix' )
							: __( 'Targets for this priority count business hours only.', 'helix' ) }
					</p>
				) : null }
				<Textarea label={ __( 'Description', 'helix' ) } rows={ 8 } value={ d.description } onChange={ set( 'description' ) } error={ err.description } />
				<UploadField files={ files } setFiles={ setFiles } maxMb={ s.max_upload_mb } />
				<Checkbox
					label={ __( 'Attach a diagnostic snapshot', 'helix' ) }
					help={ __( 'WordPress, PHP, theme and plugin versions plus open Helix issues. Passwords, keys and email addresses are removed.', 'helix' ) }
					checked={ !! d.snapshot }
					onChange={ set( 'snapshot' ) }
				/>
			</div>
		</Modal>
	);
}

function download( att ) {
	apiFetch( { path: '/helix/v1/care/files/' + att.id, parse: false } )
		.then( ( res ) => res.blob() )
		.then( ( blob ) => {
			const url = window.URL.createObjectURL( blob );
			const a = document.createElement( 'a' );
			a.href = url;
			a.download = att.name;
			document.body.appendChild( a );
			a.click();
			a.remove();
			window.setTimeout( () => window.URL.revokeObjectURL( url ), 2000 );
		} );
}

function Message( { m } ) {
	if ( m.kind === 'system' ) {
		return (
			<li className="hlx-f-care__msg is-system">
				<Icon name="history" size={ 16 } />
				<span>{ m.body }</span>
				<RelativeTime date={ m.created_at } />
			</li>
		);
	}
	return (
		<li className={ 'hlx-f-care__msg is-' + m.kind + ' is-' + m.side }>
			<div className="hlx-f-care__msg-head">
				<Avatar name={ m.author_name || __( 'Agency', 'helix' ) } src={ m.avatar } size={ 28 } />
				<strong>{ m.author_name || __( 'Agency', 'helix' ) }</strong>
				{ m.kind === 'note' ? (
					<Badge tone="warning" icon="lock" size="sm">
						{ __( 'Internal note', 'helix' ) }
					</Badge>
				) : null }
				{ m.side === 'agency' ? (
					<Badge tone="brand" size="sm">
						{ __( 'Agency', 'helix' ) }
					</Badge>
				) : null }
				<RelativeTime date={ m.created_at } />
			</div>
			<div className="hlx-f-care__msg-body">{ m.body }</div>
			{ m.attachments && m.attachments.length ? (
				<ul className="hlx-f-care__files">
					{ m.attachments.map( ( a ) => (
						<li key={ a.id }>
							<Icon name="file" size={ 16 } />
							<button type="button" className="hlx-f-care__linkbtn" onClick={ () => download( a ) }>
								{ a.name }
							</button>
							<span className="hlx-f-care__muted">{ Math.max( 1, Math.round( a.size / 1024 ) ) } KB</span>
						</li>
					) ) }
				</ul>
			) : null }
		</li>
	);
}

function TicketDrawer( { id, onClose, onChanged, summary } ) {
	const shell = useShell();
	const t = useApi( () => ( id ? request( '/care/tickets/' + id ) : Promise.resolve( null ) ), [ id ] );
	const [ kind, setKind ] = useState( 'reply' );
	const [ side, setSide ] = useState( 'client' );
	const [ body, setBody ] = useState( '' );
	const [ files, setFiles ] = useState( [] );
	const [ busy, setBusy ] = useState( false );
	const [ showSnap, setShowSnap ] = useState( false );
	useEffect( () => {
		setBody( '' );
		setFiles( [] );
		setKind( 'reply' );
		setShowSnap( false );
	}, [ id ] );
	const team = ( summary && summary.team ) || [];
	const data = t.data;
	const change = ( patch ) => {
		request( '/care/tickets/' + id, { method: 'POST', data: patch } )
			.then( ( next ) => {
				t.setData( next );
				onChanged();
			} )
			.catch( ( x ) => shell.toast.error( errorMessage( x ) ) );
	};
	const send = ( status ) => {
		if ( ! body.trim() && ! files.length ) {
			return;
		}
		setBusy( true );
		request( '/care/tickets/' + id + '/messages', { method: 'POST', data: { kind, side, body, attachments: files, status: status || '' } } )
			.then( ( next ) => {
				t.setData( next );
				setBody( '' );
				setFiles( [] );
				onChanged();
				shell.toast.success( kind === 'note' ? __( 'Note added.', 'helix' ) : __( 'Reply sent.', 'helix' ) );
			} )
			.catch( ( x ) => shell.toast.error( errorMessage( x ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Drawer
			open={ !! id }
			onClose={ onClose }
			width={ 640 }
			title={ data ? data.subject : __( 'Ticket', 'helix' ) }
			subtitle={ data ? data.number : '' }
		>
			{ t.error && ! data ? <ErrorState error={ t.error } onRetry={ t.refetch } /> : null }
			{ ! data && ! t.error ? <Skeleton lines={ 10 } /> : null }
			{ data ? (
				<div className="hlx-f-care__ticket">
					<Grid columns={ 3 } gap={ 3 } min={ 150 }>
						<Select label={ __( 'Status', 'helix' ) } value={ data.status } onChange={ ( v ) => change( { status: v } ) } options={ Object.keys( STATUS ).map( ( k ) => ( { value: k, label: STATUS[ k ].label } ) ) } />
						<Select label={ __( 'Priority', 'helix' ) } value={ data.priority } onChange={ ( v ) => change( { priority: v } ) } options={ Object.keys( PRIORITY ).map( ( k ) => ( { value: k, label: PRIORITY[ k ] } ) ) } />
						<Select
							label={ __( 'Assignee', 'helix' ) }
							value={ String( data.assignee ? data.assignee.id : 0 ) }
							onChange={ ( v ) => change( { assignee_id: parseInt( v, 10 ) || 0 } ) }
							options={ [ { value: '0', label: __( 'Unassigned', 'helix' ) } ].concat( team.map( ( u ) => ( { value: String( u.id ), label: u.name } ) ) ) }
						/>
					</Grid>
					<div className="hlx-f-care__timers" role="group" aria-label={ __( 'Response targets', 'helix' ) }>
						<div>
							<span className="hlx-f-care__label">{ __( 'First response', 'helix' ) }</span>
							<Timer t={ data.timers.response } />
						</div>
						<div>
							<span className="hlx-f-care__label">{ __( 'Resolution', 'helix' ) }</span>
							<Timer t={ data.timers.resolution } />
						</div>
						<div>
							<span className="hlx-f-care__label">{ __( 'Opened', 'helix' ) }</span>
							<RelativeTime date={ data.created_at } />
						</div>
					</div>
					<ol className="hlx-f-care__thread" aria-label={ __( 'Conversation', 'helix' ) }>
						{ data.messages.map( ( m ) => (
							<Message key={ m.id } m={ m } />
						) ) }
					</ol>
					{ data.snapshot ? (
						<div className="hlx-f-care__snap">
							<Button variant="ghost" size="sm" icon={ showSnap ? 'chevron-up' : 'chevron-down' } onClick={ () => setShowSnap( ! showSnap ) } aria-expanded={ showSnap }>
								{ __( 'Diagnostic snapshot', 'helix' ) }
							</Button>
							{ showSnap ? <CodeBlock code={ JSON.stringify( data.snapshot, null, 2 ) } language="json" label={ __( 'Snapshot', 'helix' ) } maxHeight={ 280 } /> : null }
						</div>
					) : null }
					<div className="hlx-f-care__composer">
						<SegmentedControl
							label={ __( 'Message type', 'helix' ) }
							size="sm"
							value={ kind }
							onChange={ setKind }
							options={ [
								{ value: 'reply', label: __( 'Reply', 'helix' ), icon: 'message' },
								{ value: 'note', label: __( 'Internal note', 'helix' ), icon: 'lock' },
							] }
						/>
						{ kind === 'note' ? (
							<p className="hlx-f-care__muted">{ __( 'Notes are only visible to people with Helix access on this site. They are never sent to the agency.', 'helix' ) }</p>
						) : null }
						<Textarea label={ kind === 'note' ? __( 'Note', 'helix' ) : __( 'Reply', 'helix' ) } hideLabel rows={ 4 } value={ body } onChange={ setBody } />
						<UploadField files={ files } setFiles={ setFiles } maxMb={ summary && summary.settings ? summary.settings.max_upload_mb : 5 } />
						<Stack direction="row" gap={ 2 } justify="space-between" wrap>
							<Checkbox label={ __( 'I am replying for the agency', 'helix' ) } checked={ side === 'agency' } onChange={ ( v ) => setSide( v ? 'agency' : 'client' ) } />
							<Stack direction="row" gap={ 2 }>
								{ data.status !== 'resolved' && kind === 'reply' ? (
									<Button variant="secondary" disabled={ busy || ( ! body.trim() && ! files.length ) } onClick={ () => send( 'resolved' ) }>
										{ __( 'Send and resolve', 'helix' ) }
									</Button>
								) : null }
								<Button variant="primary" icon={ kind === 'note' ? 'note' : 'send' } loading={ busy } disabled={ ! body.trim() && ! files.length } onClick={ () => send() }>
									{ kind === 'note' ? __( 'Add note', 'helix' ) : __( 'Send reply', 'helix' ) }
								</Button>
							</Stack>
						</Stack>
					</div>
				</div>
			) : null }
		</Drawer>
	);
}

export default function TicketsTab( { params } ) {
	const [ values, setValues, clear ] = useUrlFilters( [ 'status', 'priority', 'assignee', 'view', 'only' ], { search: 'q' } );
	const page = Math.max( 1, parseInt( params.paged, 10 ) || 1 );
	const summary = useApi( () => request( '/care/summary' ), [] );
	const query = {
		page,
		per_page: PER_PAGE,
		view: values.view || 'active',
		status: values.status || '',
		priority: values.priority || '',
		assignee: values.assignee || '',
		only: values.only || '',
		q: values.q || '',
	};
	const list = useApi( () => request( '/care/tickets', { query } ), [ JSON.stringify( query ) ] );
	const openId = parseInt( params.ticket, 10 ) || 0;
	const refresh = () => {
		summary.refetch();
		list.refetch();
	};
	const c = summary.data ? summary.data.counts : null;
	const stats = summary.data ? summary.data.stats : null;
	const active = c ? c.open + c.pending + c.waiting : 0;

	const columns = [
		{
			key: 'subject',
			label: __( 'Ticket', 'helix' ),
			primary: true,
			render: ( r ) => (
				<span className="hlx-f-care__subject">
					<strong>{ r.subject }</strong>
					<span className="hlx-f-care__muted">
						{ r.number } · { CATEGORY[ r.category ] || r.category }
						{ r.message_count > 1 ? ' · ' + sprintf( /* translators: %d: messages */ _n( '%d message', '%d messages', r.message_count, 'helix' ), r.message_count ) : '' }
					</span>
				</span>
			),
		},
		{ key: 'priority', label: __( 'Priority', 'helix' ), render: ( r ) => <PriorityBadge priority={ r.priority } /> },
		{ key: 'status', label: __( 'Status', 'helix' ), render: ( r ) => <StatusBadge status={ r.status } /> },
		{
			key: 'sla',
			label: __( 'Next target', 'helix' ),
			render: ( r ) => ( r.timers.response.state === 'running' || r.timers.response.state === 'warning' || r.timers.response.state === 'breached' ? <Timer t={ r.timers.response } label={ __( 'First response', 'helix' ) } /> : <Timer t={ r.timers.resolution } label={ __( 'Resolution', 'helix' ) } /> ),
		},
		{
			key: 'assignee',
			label: __( 'Assignee', 'helix' ),
			render: ( r ) => ( r.assignee ? (
				<span className="hlx-f-care__who">
					<Avatar name={ r.assignee.name } src={ r.assignee.avatar } size={ 20 } />
					{ r.assignee.name }
				</span>
			) : <span className="hlx-f-care__muted">{ __( 'Unassigned', 'helix' ) }</span> ),
		},
		{ key: 'updated', label: __( 'Updated', 'helix' ), render: ( r ) => <RelativeTime date={ r.updated_at } /> },
	];

	if ( summary.error && ! summary.data ) {
		return <ErrorState error={ summary.error } onRetry={ summary.refetch } />;
	}
	const filtered = !! ( values.status || values.priority || values.assignee || values.q || values.only );
	const team = summary.data ? summary.data.team : [];

	return (
		<div className="hlx-f-care__tab">
			<Grid min={ 180 } gap={ 3 }>
				<StatCard label={ __( 'Open tickets', 'helix' ) } value={ active } icon="inbox" loading={ ! c } onClick={ () => setValues( { view: 'active', status: '', only: '' } ) } />
				<StatCard label={ __( 'Overdue', 'helix' ) } value={ c ? c.breached : 0 } icon="alert-octagon" tone={ c && c.breached ? 'danger' : 'neutral' } loading={ ! c } onClick={ () => setValues( { only: 'overdue', view: 'active' } ) } hint={ __( 'Past a response or resolution target', 'helix' ) } />
				<StatCard label={ __( 'Assigned to me', 'helix' ) } value={ c ? c.mine : 0 } icon="user" loading={ ! c } onClick={ () => setValues( { assignee: 'me' } ) } />
				<StatCard
					label={ __( 'First response on time', 'helix' ) }
					value={ stats && stats.met_percent !== null ? stats.met_percent : '—' }
					suffix={ stats && stats.met_percent !== null ? '%' : '' }
					icon="timer"
					loading={ ! summary.data }
					hint={ __( 'Last 30 days', 'helix' ) }
				/>
			</Grid>
			<Card pad={ false }>
				<FilterBar
					filters={ [
						{ key: 'view', label: __( 'Show', 'helix' ), options: [ { value: 'active', label: __( 'Open', 'helix' ) }, { value: 'done', label: __( 'Resolved and closed', 'helix' ) }, { value: 'all', label: __( 'All', 'helix' ) } ] },
						{ key: 'status', label: __( 'Status', 'helix' ), options: Object.keys( STATUS ).map( ( k ) => ( { value: k, label: STATUS[ k ].label, count: c ? c[ k ] : undefined } ) ) },
						{ key: 'priority', label: __( 'Priority', 'helix' ), options: Object.keys( PRIORITY ).map( ( k ) => ( { value: k, label: PRIORITY[ k ] } ) ) },
						{ key: 'assignee', label: __( 'Assignee', 'helix' ), options: [ { value: 'me', label: __( 'Me', 'helix' ) }, { value: '0', label: __( 'Unassigned', 'helix' ) } ].concat( ( team || [] ).map( ( u ) => ( { value: String( u.id ), label: u.name } ) ) ) },
					] }
					values={ values }
					onChange={ ( v ) => setValues( { ...v, paged: undefined } ) }
					onClear={ clear }
					search
					searchKey="q"
					searchPlaceholder={ __( 'Search subject or ticket number', 'helix' ) }
					resultCount={ list.data ? list.data.total : undefined }
					actions={
						<Button variant="primary" icon="plus" onClick={ () => setParams( { new: '1' } ) }>
							{ __( 'New ticket', 'helix' ) }
						</Button>
					}
				/>
				<DataTable
					caption={ __( 'Support tickets', 'helix' ) }
					columns={ columns }
					rows={ list.data ? list.data.items : [] }
					rowKey={ ( r ) => r.id }
					rowLabel={ ( r ) => r.number + ' ' + r.subject }
					onRowClick={ ( r ) => setParams( { ticket: String( r.id ) } ) }
					loading={ list.loading && ! list.data }
					skeletonRows={ 6 }
					page={ page }
					perPage={ PER_PAGE }
					total={ list.data ? list.data.total : 0 }
					onPage={ ( p ) => setParams( { paged: p > 1 ? String( p ) : undefined } ) }
					empty={
						filtered ? (
							<EmptyState compact title={ __( 'No tickets match these filters', 'helix' ) } action={ <Button variant="secondary" onClick={ clear }>{ __( 'Clear filters', 'helix' ) }</Button> } />
						) : (
							<EmptyState
								illustration="inbox"
								title={ __( 'No open tickets', 'helix' ) }
								description={ __( 'When something on the site needs the agency, open a ticket here. Each one gets a response target based on its priority.', 'helix' ) }
								action={ <Button variant="primary" icon="plus" onClick={ () => setParams( { new: '1' } ) }>{ __( 'New ticket', 'helix' ) }</Button> }
							/>
						)
					}
				/>
			</Card>
			{ summary.data && ! summary.data.settings.email_notify && ! summary.data.settings.deliver_channels ? (
				<Callout tone="info" title={ __( 'Tickets stay on this site for now', 'helix' ) } action={ <Button variant="secondary" size="sm" onClick={ () => setParams( { tab: 'settings' } ) }>{ __( 'Set up delivery', 'helix' ) }</Button> }>
					{ __( 'Email and channel delivery to the agency are off, so the agency only sees tickets when they sign in here. Turn on delivery in Settings.', 'helix' ) }
				</Callout>
			) : null }
			<NewTicket
				open={ params.new === '1' }
				onClose={ () => setParams( { new: undefined, subject: undefined, ref: undefined } ) }
				onCreated={ ( t ) => {
					setParams( { new: undefined, subject: undefined, ref: undefined, ticket: String( t.id ) } );
					refresh();
				} }
				summary={ summary.data }
				preset={ { subject: params.subject || '', ref: params.ref || '' } }
			/>
			<TicketDrawer id={ openId } summary={ summary.data } onClose={ () => setParams( { ticket: undefined } ) } onChanged={ refresh } />
		</div>
	);
}

