/**
 * /schedules — weekly / monthly client reports by email or to a channel (opt-in).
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
	Textarea,
	Select,
	Switch,
	SegmentedControl,
	DataTable,
	Badge,
	EmptyState,
	ErrorState,
	EarlyAccessTag,
	RelativeTime,
	Callout,
	Stack,
	Menu,
	Drawer,
} from '../../components';
import { useApi, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { agency } from './api';
import { WEEKDAYS, STATUS_LABELS, STATUS_TONES } from './parts';

const EMPTY = {
	name: '',
	template_id: 0,
	frequency: 'monthly',
	weekday: 1,
	monthday: 1,
	hour: 8,
	target: 'email',
	recipients: [],
	channel_id: 0,
	format: 'pdf',
	enabled: false,
};

const HOURS = Array.from( { length: 24 }, ( _, h ) => ( {
	value: String( h ),
	label: ( h < 10 ? '0' : '' ) + h + ':00',
} ) );

function when( s ) {
	const hour = ( s.hour < 10 ? '0' : '' ) + s.hour + ':00';
	if ( s.frequency === 'weekly' ) {
		return sprintf( /* translators: 1: weekday, 2: time */ __( 'Every %1$s at %2$s', 'helix' ), WEEKDAYS[ s.weekday ] || '', hour );
	}
	return sprintf( /* translators: 1: day of month, 2: time */ __( 'Monthly on day %1$d at %2$s', 'helix' ), s.monthday, hour );
}

function Editor( { open, schedule, templates, channels, onClose, onSaved } ) {
	const shell = useShell();
	const [ form, setForm ] = useState( EMPTY );
	const [ recipients, setRecipients ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ err, setErr ] = useState( '' );

	useEffect( () => {
		if ( open ) {
			const f = schedule ? { ...EMPTY, ...schedule } : EMPTY;
			setForm( f );
			setRecipients( ( f.recipients || [] ).join( ', ' ) );
			setErr( '' );
		}
	}, [ open, schedule ] );

	const set = ( patch ) => setForm( ( f ) => ( { ...f, ...patch } ) );

	const save = () => {
		setSaving( true );
		setErr( '' );
		const data = { ...form, recipients };
		delete data.id;
		delete data.next_run_at;
		delete data.last_run_at;
		delete data.last_status;
		agency
			.saveSchedule( schedule ? schedule.id : 0, data )
			.then( ( s ) => {
				shell.toast.success( s.enabled ? __( 'Schedule saved and on.', 'helix' ) : __( 'Schedule saved. It stays off until you turn it on.', 'helix' ) );
				onSaved( s );
			} )
			.catch( ( x ) => setErr( errorMessage( x ) ) )
			.finally( () => setSaving( false ) );
	};

	return (
		<Drawer
			open={ open }
			onClose={ onClose }
			title={ schedule ? __( 'Edit schedule', 'helix' ) : __( 'New schedule', 'helix' ) }
			subtitle={ __( 'Times use the site timezone from Settings › General.', 'helix' ) }
			width={ 520 }
			footer={
				<Stack direction="row" gap={ 2 } justify="end">
					<Button variant="ghost" onClick={ onClose }>{ __( 'Cancel', 'helix' ) }</Button>
					<Button variant="primary" loading={ saving } disabled={ ! form.name.trim() } onClick={ save }>{ __( 'Save schedule', 'helix' ) }</Button>
				</Stack>
			}
		>
			<div className="hlx-f-agency__fields">
				<Input label={ __( 'Name', 'helix' ) } value={ form.name } maxLength={ 120 } placeholder={ __( 'e.g. Monthly report for Acme', 'helix' ) } onChange={ ( v ) => set( { name: v } ) } required />
				<Select
					label={ __( 'Report template', 'helix' ) }
					value={ String( form.template_id || '' ) }
					options={ [ { value: '', label: __( 'All sections (default)', 'helix' ) }, ...templates.map( ( t ) => ( { value: String( t.id ), label: t.name } ) ) ] }
					help={ __( 'Weekly schedules cover the last 7 days, monthly ones the last 30, unless the template sets a period.', 'helix' ) }
					onChange={ ( v ) => set( { template_id: parseInt( v, 10 ) || 0 } ) }
				/>
				<SegmentedControl
					label={ __( 'Frequency', 'helix' ) }
					value={ form.frequency }
					onChange={ ( v ) => set( { frequency: v } ) }
					options={ [
						{ value: 'weekly', label: __( 'Weekly', 'helix' ) },
						{ value: 'monthly', label: __( 'Monthly', 'helix' ) },
					] }
				/>
				<Stack direction="row" gap={ 2 }>
					{ form.frequency === 'weekly' ? (
						<Select label={ __( 'Day', 'helix' ) } value={ String( form.weekday ) } options={ WEEKDAYS.map( ( d, i ) => ( { value: String( i ), label: d } ) ) } onChange={ ( v ) => set( { weekday: parseInt( v, 10 ) } ) } />
					) : (
						<Select
							label={ __( 'Day of month', 'helix' ) }
							value={ String( form.monthday ) }
							options={ Array.from( { length: 28 }, ( _, i ) => ( { value: String( i + 1 ), label: String( i + 1 ) } ) ) }
							onChange={ ( v ) => set( { monthday: parseInt( v, 10 ) } ) }
						/>
					) }
					<Select label={ __( 'Time', 'helix' ) } value={ String( form.hour ) } options={ HOURS } onChange={ ( v ) => set( { hour: parseInt( v, 10 ) } ) } />
				</Stack>
				<SegmentedControl
					label={ __( 'Send to', 'helix' ) }
					value={ form.target }
					onChange={ ( v ) => set( { target: v } ) }
					options={ [
						{ value: 'email', label: __( 'Email', 'helix' ), icon: 'mail' },
						{ value: 'channel', label: __( 'Channel', 'helix' ), icon: 'webhook' },
					] }
				/>
				{ form.target === 'email' ? (
					<>
						<Textarea
							label={ __( 'Recipients', 'helix' ) }
							rows={ 2 }
							value={ recipients }
							help={ __( 'Up to 10 addresses, separated by commas.', 'helix' ) }
							onChange={ setRecipients }
						/>
						<Select
							label={ __( 'Attachment', 'helix' ) }
							value={ form.format }
							options={ [
								{ value: 'pdf', label: __( 'HTML email + PDF attachment', 'helix' ) },
								{ value: 'md', label: __( 'HTML email + Markdown attachment', 'helix' ) },
								{ value: 'html', label: __( 'HTML email only', 'helix' ) },
							] }
							onChange={ ( v ) => set( { format: v } ) }
						/>
					</>
				) : (
					<Select
						label={ __( 'Channel', 'helix' ) }
						value={ String( form.channel_id || '' ) }
						options={ [ { value: '', label: channels.length ? __( 'Choose a channel', 'helix' ) : __( 'No channels yet', 'helix' ) }, ...channels.map( ( c ) => ( { value: String( c.id ), label: c.name } ) ) ] }
						help={ __( 'A short digest with the headline numbers and a link back here.', 'helix' ) }
						onChange={ ( v ) => set( { channel_id: parseInt( v, 10 ) || 0 } ) }
					/>
				) }
				<Switch label={ __( 'Schedule on', 'helix' ) } checked={ !! form.enabled } onChange={ ( v ) => set( { enabled: v } ) } help={ __( 'Nothing is sent until this is on.', 'helix' ) } />
				{ err ? <Callout tone="danger" icon="alert-triangle">{ err }</Callout> : null }
			</div>
		</Drawer>
	);
}

export default function Schedules() {
	const shell = useShell();
	const { data, loading, error, refetch } = useApi( () => agency.schedules(), [] );
	const templates = useApi( () => agency.templates(), [] );
	const channels = useApi( () => agency.channels(), [] );
	const [ open, setOpen ] = useState( false );
	const [ editing, setEditing ] = useState( null );
	const [ running, setRunning ] = useState( 0 );

	useEffect( () => {
		shell.setPageTitle( __( 'Schedules', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const items = ( data && data.items ) || [];
	const tpl = ( templates.data && templates.data.items ) || [];
	const chans = ( channels.data && channels.data.items ) || [];
	const add = () => {
		setEditing( null );
		setOpen( true );
	};

	const run = async ( s ) => {
		const target = s.target === 'email' ? s.recipients.join( ', ' ) : ( chans.find( ( c ) => c.id === s.channel_id ) || {} ).name;
		const ok = await shell.confirm( {
			title: __( 'Send this report now?', 'helix' ),
			message: sprintf( /* translators: %s: recipients or channel */ __( 'The report is built now and sent to %s.', 'helix' ), target || __( 'its destination', 'helix' ) ),
			confirmLabel: __( 'Send now', 'helix' ),
		} );
		if ( ! ok ) {
			return;
		}
		setRunning( s.id );
		agency
			.runSchedule( s.id )
			.then( ( r ) => {
				if ( r.ok ) {
					shell.toast.success( r.message );
				} else {
					shell.toast.error( r.message || __( 'Sending failed.', 'helix' ) );
				}
				refetch();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setRunning( 0 ) );
	};

	const toggle = ( s, enabled ) =>
		agency
			.saveSchedule( s.id, { enabled } )
			.then( () => refetch() )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );

	const remove = async ( s ) => {
		const ok = await shell.confirm( {
			title: __( 'Delete schedule?', 'helix' ),
			message: sprintf( /* translators: %s: name */ __( '"%s" will stop sending. Reports already sent stay in the history.', 'helix' ), s.name ),
			confirmLabel: __( 'Delete', 'helix' ),
			danger: true,
		} );
		if ( ok ) {
			agency
				.deleteSchedule( s.id )
				.then( () => {
					refetch();
					shell.toast.success( __( 'Schedule deleted.', 'helix' ) );
				} )
				.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};

	const cron = data && data.cron;

	return (
		<div className="hlx-f-agency">
			<PageHeader
				title={ __( 'Schedules', 'helix' ) }
				description={ __( 'Send client reports automatically. Every schedule is off until you turn it on.', 'helix' ) }
				badge={ <EarlyAccessTag /> }
				actions={ <Button variant="primary" icon="plus" onClick={ add }>{ __( 'New schedule', 'helix' ) }</Button> }
			/>
			{ cron && cron.disabled ? (
				<Callout tone="warning" icon="clock" title={ __( 'WP-Cron is disabled', 'helix' ) }>
					{ __( 'DISABLE_WP_CRON is set, so schedules run only if the host triggers wp-cron.php (WordPress.com does this for you).', 'helix' ) }
				</Callout>
			) : null }
			<Card>
				<CardHeader
					title={ __( 'Report schedules', 'helix' ) }
					subtitle={ data ? sprintf( /* translators: %s: timezone */ __( 'Site timezone: %s. Checked hourly while a schedule is on.', 'helix' ), data.timezone ) : undefined }
				/>
				{ error ? (
					<ErrorState error={ error } onRetry={ refetch } />
				) : (
					<DataTable
						caption={ __( 'Scheduled reports', 'helix' ) }
						loading={ loading }
						skeletonRows={ 3 }
						rows={ items }
						onRowClick={ ( s ) => {
							setEditing( s );
							setOpen( true );
						} }
						rowLabel={ ( s ) => sprintf( /* translators: %s: name */ __( 'Edit %s', 'helix' ), s.name ) }
						columns={ [
							{
								key: 'name',
								label: __( 'Schedule', 'helix' ),
								primary: true,
								render: ( s ) => (
									<span className="hlx-f-agency__msg">
										<span className="hlx-f-agency__msg-title">{ s.name }</span>
										<span className="hlx-f-agency__hint">{ when( s ) }</span>
									</span>
								),
							},
							{
								key: 'target',
								label: __( 'Destination', 'helix' ),
								render: ( s ) =>
									s.target === 'email' ? (
										<span title={ s.recipients.join( ', ' ) }>
											{ sprintf( /* translators: %d: count */ __( 'Email · %d recipients', 'helix' ), s.recipients.length ) }
										</span>
									) : (
										( chans.find( ( c ) => c.id === s.channel_id ) || {} ).name || __( 'Missing channel', 'helix' )
									),
							},
							{
								key: 'next_run_at',
								label: __( 'Next run', 'helix' ),
								render: ( s ) => ( s.enabled && s.next_run_at ? <RelativeTime date={ s.next_run_at } /> : <span className="hlx-f-agency__hint">{ __( 'Off', 'helix' ) }</span> ),
							},
							{
								key: 'last_run_at',
								label: __( 'Last run', 'helix' ),
								render: ( s ) =>
									s.last_run_at ? (
										<Stack direction="row" gap={ 2 } align="center">
											<Badge size="sm" tone={ STATUS_TONES[ s.last_status ] || 'neutral' }>{ STATUS_LABELS[ s.last_status ] || s.last_status }</Badge>
											<RelativeTime date={ s.last_run_at } />
										</Stack>
									) : (
										<span className="hlx-f-agency__hint">{ __( 'Never', 'helix' ) }</span>
									),
							},
							{
								key: 'enabled',
								label: __( 'On', 'helix' ),
								render: ( s ) => (
									<span onClick={ ( e ) => e.stopPropagation() } onKeyDown={ ( e ) => e.stopPropagation() } role="presentation">
										<Switch hideLabel label={ sprintf( /* translators: %s: name */ __( 'Turn on %s', 'helix' ), s.name ) } checked={ s.enabled } onChange={ ( v ) => toggle( s, v ) } />
									</span>
								),
							},
							{
								key: 'actions',
								label: __( 'Actions', 'helix' ),
								hideLabel: true,
								align: 'end',
								render: ( s ) => (
									<span onClick={ ( e ) => e.stopPropagation() } onKeyDown={ ( e ) => e.stopPropagation() } role="presentation">
										<Stack direction="row" gap={ 1 } justify="end">
											<Button size="sm" variant="secondary" icon="send" loading={ running === s.id } disabled={ !! running } onClick={ () => run( s ) }>
												{ __( 'Send now', 'helix' ) }
											</Button>
											<Menu
												label={ sprintf( /* translators: %s: name */ __( 'Actions for %s', 'helix' ), s.name ) }
												trigger={ <IconButton icon="more" size="sm" variant="ghost" label={ sprintf( /* translators: %s: name */ __( 'Actions for %s', 'helix' ), s.name ) } /> }
												items={ [
													{
														id: 'edit',
														label: __( 'Edit', 'helix' ),
														icon: 'pencil',
														onSelect: () => {
															setEditing( s );
															setOpen( true );
														},
													},
													{ separator: true },
													{ id: 'delete', label: __( 'Delete', 'helix' ), icon: 'trash', danger: true, onSelect: () => remove( s ) },
												] }
											/>
										</Stack>
									</span>
								),
							},
						] }
						empty={
							<EmptyState
								title={ __( 'No schedules yet', 'helix' ) }
								description={ __( 'Send a monthly report to a client, or a weekly digest to your team channel.', 'helix' ) }
								action={ <Button variant="primary" icon="plus" onClick={ add }>{ __( 'New schedule', 'helix' ) }</Button> }
								secondary={ <Button variant="ghost" to="/reports-builder">{ __( 'Design a report first', 'helix' ) }</Button> }
							/>
						}
					/>
				) }
			</Card>
			<Editor
				open={ open }
				schedule={ editing }
				templates={ tpl }
				channels={ chans }
				onClose={ () => setOpen( false ) }
				onSaved={ () => {
					setOpen( false );
					refetch();
				} }
			/>
		</div>
	);
}
