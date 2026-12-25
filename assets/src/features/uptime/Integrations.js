/**
 * Owner-provided keys: UptimeRobot (outside monitoring without a hub) and Twilio (SMS).
 * Keys are sent once, stored encrypted, and only shown back as "…last 4".
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, CardHeader, Input, Callout, Stack, Badge, RelativeTime, Toggle } from '../../components';
import { request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';

function SecretField( { label, state, value, onChange, help, type = 'password' } ) {
	const set = state && state.set;
	return (
		<Input
			label={ label }
			type={ type }
			value={ value }
			onChange={ onChange }
			autoComplete="off"
			placeholder={ set ? sprintf( /* translators: %s: last characters */ __( 'Saved (%s). Type to replace.', 'helix' ), state.hint || '••••' ) : '' }
			help={ set && ! state.readable ? __( 'Saved, but it can no longer be decrypted (the site’s security keys changed). Enter it again.', 'helix' ) : help }
		/>
	);
}

function RobotCard( { summaryApi } ) {
	const shell = useShell();
	const data = summaryApi.data;
	const robot = data.robot || {};
	const secret = ( data.secrets && data.secrets.robot ) || {};
	const [ key, setKey ] = useState( '' );
	const [ url, setUrl ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );

	const call = ( what, path, body, okMsg ) => {
		setBusy( what );
		return request( path, { method: 'POST', data: body } )
			.then( ( next ) => {
				if ( next && next.monitors ) {
					summaryApi.setData( next );
				} else {
					summaryApi.refetch();
				}
				shell.toast.success( okMsg );
				return true;
			} )
			.catch( ( e ) => {
				shell.toast.error( errorMessage( e ) );
				return false;
			} )
			.finally( () => setBusy( '' ) );
	};

	const disconnect = async () => {
		const ok = await shell.confirm( {
			title: __( 'Disconnect UptimeRobot?', 'helix' ),
			message: __( 'Helix deletes the stored key and the UptimeRobot monitors and incidents it copied. Your UptimeRobot account is not changed.', 'helix' ),
			confirmLabel: __( 'Disconnect', 'helix' ),
			danger: true,
		} );
		if ( ok ) {
			call( 'clear', '/uptime/secrets', { clear: 'robot' }, __( 'UptimeRobot disconnected.', 'helix' ) );
		}
	};

	return (
		<Card className="hlx-f-uptime__integration">
			<CardHeader
				title={ __( 'UptimeRobot', 'helix' ) }
				subtitle={ __( 'Outside monitoring for sites without a Helix hub, with your own free or paid UptimeRobot account.', 'helix' ) }
				icon="cloud"
				actions={ robot.configured ? <Badge tone="success" icon="check-circle" size="sm">{ __( 'Connected', 'helix' ) }</Badge> : <Badge size="sm">{ __( 'Not connected', 'helix' ) }</Badge> }
			/>
			<div className="hlx-f-uptime__integration-body">
				{ robot.configured ? (
					<>
						<p className="hlx-f-uptime__muted">
							{ robot.last_sync ? (
								<>
									{ sprintf( /* translators: %d: monitors */ __( '%d monitors read. Last read', 'helix' ), robot.monitors ) } <RelativeTime date={ robot.last_sync } />
									{ __( '; Helix reads them every 5 minutes.', 'helix' ) }
								</>
							) : (
								__( 'Waiting for the first read.', 'helix' )
							) }
						</p>
						{ robot.error ? (
							<Callout tone="warning" title={ __( 'Last read failed', 'helix' ) }>
								{ robot.error }
							</Callout>
						) : null }
						<Toggle
							label={ __( 'Read monitors from UptimeRobot', 'helix' ) }
							checked={ !! data.settings.robot_enabled }
							onChange={ ( v ) =>
								call( 'toggle', '/uptime/settings', { robot_enabled: v }, v ? __( 'UptimeRobot reading resumed.', 'helix' ) : __( 'UptimeRobot reading paused.', 'helix' ) )
							}
						/>
						<div className="hlx-f-uptime__inline-form">
							<Input
								label={ __( 'Add an address to UptimeRobot', 'helix' ) }
								type="url"
								value={ url }
								onChange={ setUrl }
								placeholder="https://"
								help={ __( 'Creates an HTTP monitor with a 5-minute interval in your UptimeRobot account (needs the main, read-write API key).', 'helix' ) }
							/>
							<Button
								variant="secondary"
								icon="plus"
								loading={ busy === 'create' }
								disabled={ ! url || !! busy }
								onClick={ () => call( 'create', '/uptime/robot/monitors', { url }, __( 'Monitor created in UptimeRobot.', 'helix' ) ).then( ( ok ) => ok && setUrl( '' ) ) }
							>
								{ __( 'Create monitor', 'helix' ) }
							</Button>
						</div>
					</>
				) : null }
				<SecretField
					label={ robot.configured ? __( 'Replace API key', 'helix' ) : __( 'API key', 'helix' ) }
					state={ secret }
					value={ key }
					onChange={ setKey }
					help={ __( 'UptimeRobot > Integrations & API. Helix checks the key with UptimeRobot before saving it, then stores it encrypted.', 'helix' ) }
				/>
				<Stack direction="row" gap={ 2 } justify="space-between" wrap>
					<span className="hlx-f-uptime__disclosure">{ __( 'Sent to api.uptimerobot.com: your key and the addresses you monitor. Nothing else.', 'helix' ) }</span>
					<Stack direction="row" gap={ 2 }>
						{ robot.configured ? (
							<Button variant="ghost" loading={ busy === 'clear' } disabled={ !! busy } onClick={ disconnect }>
								{ __( 'Disconnect', 'helix' ) }
							</Button>
						) : null }
						<Button
							variant="primary"
							loading={ busy === 'key' }
							disabled={ ! key || !! busy }
							onClick={ () => call( 'key', '/uptime/secrets', { robot_key: key }, __( 'UptimeRobot connected.', 'helix' ) ).then( ( ok ) => ok && setKey( '' ) ) }
						>
							{ robot.configured ? __( 'Save new key', 'helix' ) : __( 'Connect', 'helix' ) }
						</Button>
					</Stack>
				</Stack>
			</div>
		</Card>
	);
}

function TwilioCard( { summaryApi } ) {
	const shell = useShell();
	const data = summaryApi.data;
	const t = ( data.secrets && data.secrets.twilio ) || {};
	const [ form, setForm ] = useState( { twilio_sid: '', twilio_token: '', twilio_from: '' } );
	const [ busy, setBusy ] = useState( '' );
	const ready = t.sid && t.sid.set && t.token && t.token.set && t.from && t.from.set;
	const set = ( k ) => ( v ) => setForm( { ...form, [ k ]: v } );
	const any = form.twilio_sid || form.twilio_token || form.twilio_from;

	const save = ( body, msg, what ) => {
		setBusy( what );
		request( '/uptime/secrets', { method: 'POST', data: body } )
			.then( ( next ) => {
				summaryApi.setData( next );
				setForm( { twilio_sid: '', twilio_token: '', twilio_from: '' } );
				shell.toast.success( msg );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	const remove = async () => {
		const ok = await shell.confirm( {
			title: __( 'Remove Twilio credentials?', 'helix' ),
			message: __( 'SMS alerts are switched off and the stored credentials are deleted.', 'helix' ),
			confirmLabel: __( 'Remove', 'helix' ),
			danger: true,
		} );
		if ( ok ) {
			save( { clear: 'twilio' }, __( 'Twilio credentials removed.', 'helix' ), 'clear' );
		}
	};

	return (
		<Card className="hlx-f-uptime__integration">
			<CardHeader
				title={ __( 'Twilio SMS', 'helix' ) }
				subtitle={ __( 'Text-message alerts sent through your own Twilio account.', 'helix' ) }
				icon="message"
				actions={ ready ? <Badge tone="success" icon="check-circle" size="sm">{ __( 'Ready', 'helix' ) }</Badge> : <Badge size="sm">{ __( 'Not set up', 'helix' ) }</Badge> }
			/>
			<div className="hlx-f-uptime__integration-body">
				<SecretField label={ __( 'Account SID', 'helix' ) } state={ t.sid } value={ form.twilio_sid } onChange={ set( 'twilio_sid' ) } type="text" help={ __( 'Starts with AC. Twilio Console > Account info.', 'helix' ) } />
				<SecretField label={ __( 'Auth Token', 'helix' ) } state={ t.token } value={ form.twilio_token } onChange={ set( 'twilio_token' ) } />
				<SecretField
					label={ __( 'Sender', 'helix' ) }
					state={ t.from }
					value={ form.twilio_from }
					onChange={ set( 'twilio_from' ) }
					type="text"
					help={ __( 'A Twilio number in international format (+15551234567) or a Messaging Service SID (MG…).', 'helix' ) }
				/>
				<Stack direction="row" gap={ 2 } justify="space-between" wrap>
					<span className="hlx-f-uptime__disclosure">{ __( 'Sent to api.twilio.com only when an alert goes out: the message text and the numbers to text.', 'helix' ) }</span>
					<Stack direction="row" gap={ 2 }>
						{ ready ? (
							<Button variant="ghost" loading={ busy === 'clear' } disabled={ !! busy } onClick={ remove }>
								{ __( 'Remove', 'helix' ) }
							</Button>
						) : null }
						<Button variant="primary" loading={ busy === 'save' } disabled={ ! any || !! busy } onClick={ () => save( form, __( 'Twilio credentials saved.', 'helix' ), 'save' ) }>
							{ __( 'Save', 'helix' ) }
						</Button>
					</Stack>
				</Stack>
			</div>
		</Card>
	);
}

export default function Integrations( { summaryApi } ) {
	const data = summaryApi.data;
	return (
		<div className="hlx-f-uptime__integrations">
			{ ! data.encryption ? (
				<Callout tone="danger" title={ __( 'Keys cannot be stored safely on this server', 'helix' ) }>
					{ __( 'PHP has neither libsodium nor OpenSSL, so Helix refuses to save API keys. Ask the host to enable one of them.', 'helix' ) }
				</Callout>
			) : null }
			<RobotCard summaryApi={ summaryApi } />
			<TwilioCard summaryApi={ summaryApi } />
			<p className="hlx-f-uptime__muted">
				{ __( 'Keys are encrypted with this site’s security keys, never shown again, never written to logs and left out of exports.', 'helix' ) }
			</p>
		</div>
	);
}
