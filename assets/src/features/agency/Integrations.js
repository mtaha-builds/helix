/**
 * /integrations — Slack, Teams, Discord and signed JSON webhook channels + delivery log.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	IconButton,
	Input,
	Select,
	Switch,
	Checkbox,
	DataTable,
	FilterBar,
	useUrlFilters,
	Badge,
	Tag,
	EmptyState,
	ErrorState,
	EarlyAccessTag,
	RelativeTime,
	Callout,
	Stack,
	Menu,
	Drawer,
	CodeBlock,
	CopyButton,
	Tooltip,
} from '../../components';
import { useApi, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { agency } from './api';
import { CHANNEL_TYPES, SEVERITIES, STATUS_LABELS, STATUS_TONES, ERROR_LABELS } from './parts';

const EMPTY = {
	name: '',
	type: 'slack',
	url: '',
	min_severity: 'high',
	events: [],
	rate_limit: 20,
	enabled: true,
};

const VERIFY_SNIPPET = `// Verify a Helix webhook (PHP)
$body     = file_get_contents( 'php://input' );
$expected = 'sha256=' . hash_hmac( 'sha256', $body, HELIX_WEBHOOK_SECRET );
if ( ! hash_equals( $expected, $_SERVER['HTTP_X_HELIX_SIGNATURE'] ?? '' ) ) {
	http_response_code( 401 );
	exit;
}`;

function ChannelEditor( { open, channel, meta, onClose, onSaved } ) {
	const shell = useShell();
	const [ form, setForm ] = useState( EMPTY );
	const [ saving, setSaving ] = useState( false );
	const [ err, setErr ] = useState( '' );
	const [ secret, setSecret ] = useState( '' );

	useEffect( () => {
		if ( open ) {
			setForm( channel ? { ...EMPTY, ...channel, url: '' } : EMPTY );
			setErr( '' );
			setSecret( '' );
		}
	}, [ open, channel ] );

	const set = ( patch ) => setForm( ( f ) => ( { ...f, ...patch } ) );
	const type = CHANNEL_TYPES[ form.type ] || CHANNEL_TYPES.webhook;

	const save = ( e ) => {
		if ( e ) {
			e.preventDefault();
		}
		setSaving( true );
		setErr( '' );
		const data = {
			name: form.name,
			type: form.type,
			min_severity: form.min_severity,
			events: form.events,
			rate_limit: form.rate_limit,
			enabled: form.enabled,
		};
		if ( form.url ) {
			data.url = form.url;
		}
		agency
			.saveChannel( channel ? channel.id : 0, data )
			.then( ( saved ) => {
				shell.toast.success( channel ? __( 'Channel updated.', 'helix' ) : __( 'Channel added. Send a test to confirm it works.', 'helix' ) );
				onSaved( saved );
			} )
			.catch( ( x ) => setErr( errorMessage( x ) ) )
			.finally( () => setSaving( false ) );
	};

	const reveal = () =>
		agency
			.channelSecret( channel.id )
			.then( ( r ) => setSecret( r.secret ) )
			.catch( ( x ) => shell.toast.error( errorMessage( x ) ) );

	return (
		<Drawer
			open={ open }
			onClose={ onClose }
			title={ channel ? __( 'Edit channel', 'helix' ) : __( 'Add channel', 'helix' ) }
			subtitle={ __( 'Messages leave this site only for channels you turn on.', 'helix' ) }
			width={ 520 }
			footer={
				<Stack direction="row" gap={ 2 } justify="end">
					<Button variant="ghost" onClick={ onClose }>{ __( 'Cancel', 'helix' ) }</Button>
					<Button variant="primary" loading={ saving } disabled={ ! form.name.trim() || ( ! channel && ! form.url.trim() ) } onClick={ save }>
						{ channel ? __( 'Save channel', 'helix' ) : __( 'Add channel', 'helix' ) }
					</Button>
				</Stack>
			}
		>
			<form className="hlx-f-agency__fields" onSubmit={ save }>
				<Select
					label={ __( 'Service', 'helix' ) }
					value={ form.type }
					options={ ( meta.types || [] ).map( ( t ) => ( { value: t, label: ( CHANNEL_TYPES[ t ] || {} ).label || t } ) ) }
					onChange={ ( v ) => set( { type: v } ) }
				/>
				<Input label={ __( 'Name', 'helix' ) } value={ form.name } maxLength={ 120 } placeholder={ __( 'e.g. #client-alerts', 'helix' ) } onChange={ ( v ) => set( { name: v } ) } required />
				<Input
					label={ __( 'Webhook URL', 'helix' ) }
					type="url"
					value={ form.url }
					placeholder={ channel ? channel.url_masked + ' ' + __( '(unchanged)', 'helix' ) : type.placeholder }
					help={ type.help }
					onChange={ ( v ) => set( { url: v } ) }
					autoComplete="off"
					spellCheck={ false }
				/>
				<Select label={ __( 'Minimum severity', 'helix' ) } value={ form.min_severity } options={ SEVERITIES } onChange={ ( v ) => set( { min_severity: v } ) } />
				<fieldset className="hlx-f-agency__events">
					<legend className="hlx-field__label">{ __( 'Event types', 'helix' ) }</legend>
					<p className="hlx-f-agency__hint">{ __( 'None selected = every event type that meets the severity.', 'helix' ) }</p>
					<div className="hlx-f-agency__event-grid">
						{ ( meta.event_groups || [] ).map( ( g ) => (
							<Checkbox
								key={ g.value }
								label={ g.label }
								checked={ form.events.indexOf( g.value ) !== -1 }
								onChange={ ( v ) =>
									set( { events: v ? [ ...form.events, g.value ] : form.events.filter( ( x ) => x !== g.value ) } )
								}
							/>
						) ) }
					</div>
				</fieldset>
				<Input
					label={ __( 'Hourly limit', 'helix' ) }
					type="number"
					min={ 1 }
					max={ meta.max_rate || 120 }
					value={ String( form.rate_limit ) }
					help={ __( 'Extra messages in the same hour are skipped and logged. A failed message is retried once after 5 minutes.', 'helix' ) }
					onChange={ ( v ) => set( { rate_limit: parseInt( v, 10 ) || 1 } ) }
				/>
				<Switch label={ __( 'Send notifications', 'helix' ) } checked={ !! form.enabled } onChange={ ( v ) => set( { enabled: v } ) } />
				{ form.type === 'webhook' && channel ? (
					<div className="hlx-field">
						<span className="hlx-field__label">{ __( 'Signing secret', 'helix' ) }</span>
						{ secret ? (
							<Stack direction="row" gap={ 2 } align="center">
								<code className="hlx-f-agency__secret">{ secret }</code>
								<CopyButton text={ secret } label={ __( 'Copy secret', 'helix' ) } />
							</Stack>
						) : (
							<Button size="sm" variant="secondary" icon="key" onClick={ reveal }>{ __( 'Reveal secret', 'helix' ) }</Button>
						) }
					</div>
				) : null }
				{ form.type === 'webhook' ? <CodeBlock language="php" label={ __( 'Verify the signature', 'helix' ) } code={ VERIFY_SNIPPET } /> : null }
				{ err ? <Callout tone="danger" icon="alert-triangle">{ err }</Callout> : null }
				<button type="submit" hidden aria-hidden="true" tabIndex={ -1 } />
			</form>
		</Drawer>
	);
}

const LOG_FILTERS = [
	{
		key: 'status',
		label: __( 'Status', 'helix' ),
		options: Object.keys( STATUS_LABELS ).map( ( k ) => ( { value: k, label: STATUS_LABELS[ k ] } ) ),
	},
];

function DeliveryLog( { channels, refreshKey } ) {
	const [ values, setValues, clear ] = useUrlFilters( [ 'status', 'channel' ] );
	const [ page, setPage ] = useState( 1 );
	useEffect( () => setPage( 1 ), [ values.status, values.channel ] );
	const { data, loading, error, refetch } = useApi(
		() => agency.deliveries( { page, per_page: 25, status: values.status, channel: values.channel } ),
		[ page, values.status, values.channel, refreshKey ]
	);
	const filters = [
		...LOG_FILTERS,
		{
			key: 'channel',
			label: __( 'Channel', 'helix' ),
			options: channels.map( ( c ) => ( { value: String( c.id ), label: c.name } ) ),
		},
	];
	return (
		<Card>
			<CardHeader
				title={ __( 'Delivery log', 'helix' ) }
				subtitle={ __( 'The last 2,000 delivery attempts. Payloads are deleted once delivered.', 'helix' ) }
				actions={ <IconButton icon="refresh" label={ __( 'Refresh log', 'helix' ) } variant="ghost" size="sm" onClick={ refetch } /> }
			/>
			<FilterBar filters={ filters } values={ values } onChange={ setValues } onClear={ clear } resultCount={ data ? data.total : undefined } />
			{ error ? (
				<ErrorState error={ error } onRetry={ refetch } />
			) : (
				<DataTable
					caption={ __( 'Notification deliveries', 'helix' ) }
					loading={ loading }
					rows={ ( data && data.items ) || [] }
					page={ page }
					perPage={ 25 }
					total={ ( data && data.total ) || 0 }
					onPage={ setPage }
					maxHeight={ 520 }
					density="compact"
					columns={ [
						{
							key: 'status',
							label: __( 'Status', 'helix' ),
							render: ( r ) => (
								<Badge size="sm" tone={ STATUS_TONES[ r.status ] || 'neutral' }>
									{ STATUS_LABELS[ r.status ] || r.status }
								</Badge>
							),
						},
						{
							key: 'title',
							label: __( 'Message', 'helix' ),
							primary: true,
							render: ( r ) => (
								<span className="hlx-f-agency__msg">
									<span className="hlx-f-agency__msg-title">{ r.title || r.event_type }</span>
									<code className="hlx-f-agency__type">{ r.event_type }</code>
								</span>
							),
						},
						{ key: 'channel', label: __( 'Channel', 'helix' ), render: ( r ) => r.channel || '–' },
						{
							key: 'response_code',
							label: __( 'Result', 'helix' ),
							render: ( r ) => {
								if ( r.error ) {
									const label = ERROR_LABELS[ r.error ] || r.error;
									return (
										<Tooltip content={ label }>
											<span className="hlx-f-agency__err" tabIndex={ 0 }>
												{ r.response_code ? 'HTTP ' + r.response_code : label }
											</span>
										</Tooltip>
									);
								}
								return r.response_code ? 'HTTP ' + r.response_code : '–';
							},
						},
						{ key: 'attempts', label: __( 'Tries', 'helix' ), numeric: true },
						{ key: 'duration_ms', label: __( 'Time', 'helix' ), numeric: true, render: ( r ) => ( r.duration_ms ? r.duration_ms + ' ms' : '–' ) },
						{ key: 'created_at', label: __( 'When', 'helix' ), render: ( r ) => <RelativeTime date={ r.created_at } /> },
					] }
					empty={
						<EmptyState
							compact
							title={ values.status || values.channel ? __( 'No deliveries match', 'helix' ) : __( 'Nothing delivered yet', 'helix' ) }
							description={
								values.status || values.channel
									? __( 'Clear the filters to see every delivery.', 'helix' )
									: __( 'Deliveries appear here after a test message or the first matching event.', 'helix' )
							}
							action={ values.status || values.channel ? <Button variant="secondary" onClick={ clear }>{ __( 'Clear filters', 'helix' ) }</Button> : null }
						/>
					}
				/>
			) }
		</Card>
	);
}

export default function Integrations() {
	const shell = useShell();
	const { data, loading, error, refetch } = useApi( () => agency.channels(), [] );
	const [ editing, setEditing ] = useState( null );
	const [ open, setOpen ] = useState( false );
	const [ testing, setTesting ] = useState( 0 );
	const [ logKey, setLogKey ] = useState( 0 );

	useEffect( () => {
		shell.setPageTitle( __( 'Integrations', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const channels = ( data && data.items ) || [];
	const add = () => {
		setEditing( null );
		setOpen( true );
	};

	const test = ( c ) => {
		setTesting( c.id );
		agency
			.testChannel( c.id )
			.then( ( r ) => {
				if ( r.ok ) {
					shell.toast.success( sprintf( /* translators: 1: channel, 2: ms */ __( 'Test delivered to %1$s in %2$d ms.', 'helix' ), c.name, r.ms ) );
				} else {
					shell.toast.error( sprintf( /* translators: 1: channel, 2: error */ __( 'Test to %1$s failed: %2$s', 'helix' ), c.name, r.error || 'HTTP ' + r.code ) );
				}
				refetch();
				setLogKey( ( k ) => k + 1 );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setTesting( 0 ) );
	};

	const toggle = ( c, enabled ) =>
		agency
			.saveChannel( c.id, { enabled } )
			.then( () => {
				refetch();
				shell.toast.info( enabled ? __( 'Channel on.', 'helix' ) : __( 'Channel off.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );

	const remove = async ( c ) => {
		const ok = await shell.confirm( {
			title: __( 'Delete channel?', 'helix' ),
			message: sprintf( /* translators: %s: channel */ __( '"%s" and its delivery log will be removed. Schedules that post to it will fail until you choose another channel.', 'helix' ), c.name ),
			confirmLabel: __( 'Delete channel', 'helix' ),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		agency
			.deleteChannel( c.id )
			.then( () => {
				refetch();
				setLogKey( ( k ) => k + 1 );
				shell.toast.success( __( 'Channel deleted.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};

	return (
		<div className="hlx-f-agency">
			<PageHeader
				title={ __( 'Integrations', 'helix' ) }
				description={ __( 'Post Helix events to Slack, Microsoft Teams, Discord or your own endpoint. Off until you add and turn on a channel.', 'helix' ) }
				badge={ <EarlyAccessTag /> }
				actions={ <Button variant="primary" icon="plus" onClick={ add }>{ __( 'Add channel', 'helix' ) }</Button> }
			/>
			<Card>
				<CardHeader title={ __( 'Channels', 'helix' ) } subtitle={ __( 'Each channel has its own severity, event and rate filters.', 'helix' ) } />
				{ error ? (
					<ErrorState error={ error } onRetry={ refetch } />
				) : (
					<DataTable
						caption={ __( 'Notification channels', 'helix' ) }
						loading={ loading }
						skeletonRows={ 3 }
						rows={ channels }
						onRowClick={ ( c ) => {
							setEditing( c );
							setOpen( true );
						} }
						rowLabel={ ( c ) => sprintf( /* translators: %s: channel */ __( 'Edit %s', 'helix' ), c.name ) }
						columns={ [
							{
								key: 'name',
								label: __( 'Channel', 'helix' ),
								primary: true,
								render: ( c ) => (
									<span className="hlx-f-agency__msg">
										<span className="hlx-f-agency__msg-title">{ c.name }</span>
										<span className="hlx-f-agency__hint">{ ( CHANNEL_TYPES[ c.type ] || {} ).label } · { c.url_masked }</span>
									</span>
								),
							},
							{
								key: 'filters',
								label: __( 'Sends', 'helix' ),
								render: ( c ) => (
									<Stack direction="row" gap={ 1 } wrap>
										<Tag>{ ( SEVERITIES.find( ( s ) => s.value === c.min_severity ) || {} ).label }</Tag>
										<Tag>
											{ c.events.length
												? sprintf( /* translators: %d: count */ __( '%d event types', 'helix' ), c.events.length )
												: __( 'All events', 'helix' ) }
										</Tag>
									</Stack>
								),
							},
							{
								key: 'last',
								label: __( 'Last delivery', 'helix' ),
								render: ( c ) =>
									c.last_sent_at || c.last_status ? (
										<Stack direction="row" gap={ 2 } align="center">
											{ c.last_status ? <Badge size="sm" tone={ STATUS_TONES[ c.last_status ] || 'neutral' }>{ STATUS_LABELS[ c.last_status ] || c.last_status }</Badge> : null }
											{ c.last_sent_at ? <RelativeTime date={ c.last_sent_at } /> : null }
										</Stack>
									) : (
										<span className="hlx-f-agency__hint">{ __( 'Never', 'helix' ) }</span>
									),
							},
							{
								key: 'sent_24h',
								label: __( '24 h sent / failed', 'helix' ),
								numeric: true,
								render: ( c ) => c.sent_24h + ' / ' + c.failed_24h,
							},
							{
								key: 'enabled',
								label: __( 'On', 'helix' ),
								render: ( c ) => (
									<span onClick={ ( e ) => e.stopPropagation() } onKeyDown={ ( e ) => e.stopPropagation() } role="presentation">
										<Switch hideLabel label={ sprintf( /* translators: %s: channel */ __( 'Send to %s', 'helix' ), c.name ) } checked={ c.enabled } onChange={ ( v ) => toggle( c, v ) } />
									</span>
								),
							},
							{
								key: 'actions',
								label: __( 'Actions', 'helix' ),
								hideLabel: true,
								align: 'end',
								render: ( c ) => (
									<span onClick={ ( e ) => e.stopPropagation() } onKeyDown={ ( e ) => e.stopPropagation() } role="presentation">
										<Stack direction="row" gap={ 1 } justify="end">
											<Button size="sm" variant="secondary" icon="send" loading={ testing === c.id } disabled={ !! testing } onClick={ () => test( c ) }>
												{ __( 'Send test', 'helix' ) }
											</Button>
											<Menu
												label={ sprintf( /* translators: %s: channel */ __( 'Actions for %s', 'helix' ), c.name ) }
												trigger={ <IconButton icon="more" size="sm" variant="ghost" label={ sprintf( /* translators: %s: channel */ __( 'Actions for %s', 'helix' ), c.name ) } /> }
												items={ [
													{
														id: 'edit',
														label: __( 'Edit', 'helix' ),
														icon: 'pencil',
														onSelect: () => {
															setEditing( c );
															setOpen( true );
														},
													},
													{ id: 'log', label: __( 'Show deliveries', 'helix' ), icon: 'list', onSelect: () => shell.navigate( '/integrations', { channel: String( c.id ) } ) },
													{ separator: true },
													{ id: 'delete', label: __( 'Delete', 'helix' ), icon: 'trash', danger: true, onSelect: () => remove( c ) },
												] }
											/>
										</Stack>
									</span>
								),
							},
						] }
						empty={
							<EmptyState
								title={ __( 'No channels yet', 'helix' ) }
								description={ __( 'Add a Slack, Teams or Discord webhook to hear about critical issues where your team already works.', 'helix' ) }
								action={ <Button variant="primary" icon="plus" onClick={ add }>{ __( 'Add channel', 'helix' ) }</Button> }
							/>
						}
					/>
				) }
				<Callout tone="neutral" icon="lock">
					{ __( 'Only https:// URLs on public addresses are accepted (this site’s own address is allowed for testing). Webhook URLs are never shown in full after saving.', 'helix' ) }
				</Callout>
			</Card>

			<DeliveryLog channels={ channels } refreshKey={ logKey } />

			<ChannelEditor
				open={ open }
				channel={ editing }
				meta={ data || {} }
				onClose={ () => setOpen( false ) }
				onSaved={ () => {
					setOpen( false );
					refetch();
				} }
			/>
		</div>
	);
}
