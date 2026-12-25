/**
 * Uptime settings: monitoring and alerts. Used as tabs on the Uptime page and
 * inline on the Helix settings page. Every switch that sends a request or a
 * message starts off.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Toggle, Select, Input, Callout, Skeleton, ErrorState, Stack, Section, RelativeTime } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { INTERVALS } from './labels';

const MONITOR_KEYS = [ 'hub_monitoring', 'default_interval', 'timeout', 'fail_threshold', 'slow_ms', 'ssl_warn_days', 'heartbeat' ];
const ALERT_KEYS = [ 'alert_channels', 'alert_email', 'alert_emails', 'alert_sms', 'sms_to', 'sms_ssl', 'alert_recovery', 'alert_ssl', 'quiet_enabled', 'quiet_start', 'quiet_end' ];

function pick( obj, keys ) {
	const out = {};
	keys.forEach( ( k ) => {
		out[ k ] = obj[ k ];
	} );
	return out;
}

function useDraft( summary, keys ) {
	const [ draft, setDraft ] = useState( null );
	useEffect( () => {
		if ( summary && ! draft ) {
			setDraft( pick( summary.settings, keys ) );
		}
	}, [ summary ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const dirty = !! draft && !! summary && keys.some( ( k ) => String( draft[ k ] ) !== String( summary.settings[ k ] ) );
	return [ draft, setDraft, dirty ];
}

function SaveBar( { dirty, saving, onSave, onReset } ) {
	return (
		<Stack direction="row" gap={ 2 } justify="flex-end" className="hlx-f-uptime__savebar">
			{ dirty ? <span className="hlx-f-uptime__muted">{ __( 'Unsaved changes', 'helix' ) }</span> : null }
			<Button variant="ghost" disabled={ ! dirty || saving } onClick={ onReset }>
				{ __( 'Reset', 'helix' ) }
			</Button>
			<Button variant="primary" loading={ saving } disabled={ ! dirty || saving } onClick={ onSave }>
				{ __( 'Save', 'helix' ) }
			</Button>
		</Stack>
	);
}

function useSave( summaryApi, draft, setDraft, keys, message, onSaved ) {
	const shell = useShell();
	const [ saving, setSaving ] = useState( false );
	const save = () => {
		setSaving( true );
		const data = { ...draft };
		[ 'default_interval', 'timeout', 'fail_threshold', 'slow_ms', 'ssl_warn_days' ].forEach( ( k ) => {
			if ( data[ k ] !== undefined ) {
				data[ k ] = parseInt( data[ k ], 10 );
			}
		} );
		return request( '/uptime/settings', { method: 'POST', data } )
			.then( ( next ) => {
				summaryApi.setData( next );
				setDraft( pick( next.settings, keys ) );
				shell.toast.success( message );
				if ( onSaved ) {
					onSaved( next );
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSaving( false ) );
	};
	return [ saving, save ];
}

export function MonitoringSettings( { summaryApi, onSaved } ) {
	const data = summaryApi.data;
	const [ draft, setDraft, dirty ] = useDraft( data, MONITOR_KEYS );
	const [ saving, save ] = useSave( summaryApi, draft, setDraft, MONITOR_KEYS, __( 'Monitoring settings saved.', 'helix' ), onSaved );
	if ( ! draft ) {
		return <Skeleton lines={ 8 } />;
	}
	const set = ( k ) => ( v ) => setDraft( { ...draft, [ k ]: v } );
	const hub = data.hub || {};
	const hb = data.heartbeat || {};
	return (
		<div className="hlx-f-uptime__settings">
			<Section
				title={ __( 'Hub mode', 'helix' ) }
				description={ __( 'This site checks every site connected in Hub from the outside, so an outage is noticed even when the site itself cannot run anything.', 'helix' ) }
			>
				<Toggle
					label={ __( 'Check connected Hub sites', 'helix' ) }
					checked={ !! draft.hub_monitoring }
					onChange={ set( 'hub_monitoring' ) }
					disabled={ ! hub.available && ! draft.hub_monitoring }
					help={
						hub.available
							? sprintf(
									/* translators: %d: number of sites */
									__( '%d connected sites. Each check is one GET request to the site’s home page from this server; nothing else is sent.', 'helix' ),
									hub.sites
							  )
							: __( 'Hub is not set up on this site. Turn on the Hub feature and connect a site first.', 'helix' )
					}
				/>
				<Select
					label={ __( 'Check new monitors', 'helix' ) }
					value={ String( draft.default_interval ) }
					onChange={ set( 'default_interval' ) }
					options={ INTERVALS }
					help={ __( 'Each monitor can have its own interval. WP-Cron runs the checks; on sites without a real server cron, checks can run late when nobody visits the hub.', 'helix' ) }
				/>
				<Select
					label={ __( 'Mark a site down after', 'helix' ) }
					value={ String( draft.fail_threshold ) }
					onChange={ set( 'fail_threshold' ) }
					options={ [ 1, 2, 3, 4, 5 ].map( ( n ) => ( {
						value: String( n ),
						/* translators: %d: number of failed checks */
						label: n === 1 ? __( '1 failed check (no confirmation)', 'helix' ) : sprintf( __( '%d failed checks in a row', 'helix' ), n ),
					} ) ) }
					help={ __( 'Two in a row avoids alerts for a single dropped request. The incident still starts at the first failed check.', 'helix' ) }
				/>
				<Select
					label={ __( 'Timeout per check', 'helix' ) }
					value={ String( draft.timeout ) }
					onChange={ set( 'timeout' ) }
					options={ [ 5, 10, 15, 20, 30 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %d: seconds */ __( '%d seconds', 'helix' ), n ) } ) ) }
				/>
				<Select
					label={ __( 'Report a slow response above', 'helix' ) }
					value={ String( draft.slow_ms ) }
					onChange={ set( 'slow_ms' ) }
					options={ [ 1000, 2000, 3000, 5000, 8000 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %s: seconds */ __( '%s s average over 24 hours', 'helix' ), n / 1000 ) } ) ) }
				/>
				<Select
					label={ __( 'Warn about SSL certificates', 'helix' ) }
					value={ String( draft.ssl_warn_days ) }
					onChange={ set( 'ssl_warn_days' ) }
					options={ [ 7, 14, 21, 30 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %d: days */ __( '%d days before expiry', 'helix' ), n ) } ) ) }
					help={ __( 'Later reminders follow at 7, 3 and 1 days.', 'helix' ) }
				/>
			</Section>
			<Section
				title={ __( 'Heartbeat', 'helix' ) }
				description={ __( 'A site cannot tell you it is down, but it can record when it was last alive.', 'helix' ) }
			>
				<Toggle
					label={ __( 'Record a heartbeat every 5 minutes', 'helix' ) }
					checked={ !! draft.heartbeat }
					onChange={ set( 'heartbeat' ) }
					help={
						hb.last_seen ? (
							<>
								{ __( 'Stores one timestamp in the database each time WP-Cron runs. Last heartbeat', 'helix' ) } <RelativeTime date={ hb.last_seen } />.
							</>
						) : (
							__( 'Stores one timestamp in the database each time WP-Cron runs. Nothing is sent anywhere.', 'helix' )
						)
					}
				/>
			</Section>
			<SaveBar dirty={ dirty } saving={ saving } onSave={ save } onReset={ () => setDraft( pick( data.settings, MONITOR_KEYS ) ) } />
		</div>
	);
}

function TestButton( { channel, label, disabled } ) {
	const shell = useShell();
	const [ busy, setBusy ] = useState( false );
	const run = async () => {
		const ok = await shell.confirm( {
			title: __( 'Send a test alert?', 'helix' ),
			message: channel === 'sms' ? __( 'Twilio charges your account for each message.', 'helix' ) : __( 'A real message is sent to the recipients configured here.', 'helix' ),
			confirmLabel: __( 'Send test', 'helix' ),
		} );
		if ( ! ok ) {
			return;
		}
		setBusy( true );
		request( '/uptime/test', { method: 'POST', data: { channel } } )
			.then( ( res ) => shell.toast.success( ( res && res.note ) || __( 'Test alert sent.', 'helix' ) ) )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Button size="sm" variant="secondary" icon="send" loading={ busy } disabled={ disabled || busy } onClick={ run }>
			{ label }
		</Button>
	);
}

export function AlertSettings( { summaryApi, onSaved, onOpenIntegrations } ) {
	const data = summaryApi.data;
	const [ draft, setDraft, dirty ] = useDraft( data, ALERT_KEYS );
	const [ saving, save ] = useSave( summaryApi, draft, setDraft, ALERT_KEYS, __( 'Alert settings saved.', 'helix' ), onSaved );
	if ( ! draft ) {
		return <Skeleton lines={ 8 } />;
	}
	const set = ( k ) => ( v ) => setDraft( { ...draft, [ k ]: v } );
	const twilio = ( data.secrets && data.secrets.twilio ) || {};
	const twilioReady = twilio.sid && twilio.sid.set && twilio.token && twilio.token.set && twilio.from && twilio.from.set;
	const recipients = data.recipients || [];
	const savedS = data.settings;
	return (
		<div className="hlx-f-uptime__settings">
			<Callout tone="neutral" icon="bell" title={ __( 'Always on: the Helix bell', 'helix' ) }>
				{ __( 'Every outage, recovery and certificate warning appears in the notification bell. The channels below are extra and start switched off.', 'helix' ) }
			</Callout>
			<Section title={ __( 'Channels', 'helix' ) }>
				<Toggle
					label={ __( 'Send to Integrations channels (Slack, Teams, Discord, webhook)', 'helix' ) }
					checked={ !! draft.alert_channels }
					onChange={ set( 'alert_channels' ) }
					help={
						data.agency
							? __( 'Sends uptime.down, uptime.up and uptime.ssl_expiring events. Each channel decides in Integrations whether it listens to “Uptime” events and from which severity.', 'helix' )
							: __( 'The Agency feature that delivers to channels is switched off. Events are still recorded in the activity log.', 'helix' )
					}
				/>
				<Toggle label={ __( 'Email', 'helix' ) } checked={ !! draft.alert_email } onChange={ set( 'alert_email' ) } help={ __( 'Sent with wp_mail() from this site.', 'helix' ) } />
				{ draft.alert_email ? (
					<Input
						label={ __( 'Email addresses', 'helix' ) }
						value={ draft.alert_emails || '' }
						onChange={ set( 'alert_emails' ) }
						help={
							recipients.length && ! draft.alert_emails
								? sprintf( /* translators: %s: email list */ __( 'Leave empty to use the Helix alert recipients: %s', 'helix' ), recipients.join( ', ' ) )
								: __( 'Comma-separated, up to 10.', 'helix' )
						}
					/>
				) : null }
				<Toggle
					label={ __( 'SMS through your Twilio account', 'helix' ) }
					checked={ !! draft.alert_sms }
					onChange={ set( 'alert_sms' ) }
					disabled={ ! twilioReady && ! draft.alert_sms }
					help={
						twilioReady
							? __( 'Down and recovery alerts only, at most 10 messages per hour. Your Twilio account is charged per message.', 'helix' )
							: __( 'Add your Twilio credentials in Integrations first.', 'helix' )
					}
				/>
				{ ! twilioReady && onOpenIntegrations ? (
					<div>
						<Button size="sm" variant="ghost" iconRight="arrow-right" onClick={ onOpenIntegrations }>
							{ __( 'Set up Twilio', 'helix' ) }
						</Button>
					</div>
				) : null }
				{ draft.alert_sms ? (
					<>
						<Input
							label={ __( 'Numbers to text', 'helix' ) }
							value={ draft.sms_to || '' }
							onChange={ set( 'sms_to' ) }
							help={ __( 'International format, comma-separated, up to 5. Example: +15551234567', 'helix' ) }
						/>
						<Toggle label={ __( 'Also text certificate warnings', 'helix' ) } checked={ !! draft.sms_ssl } onChange={ set( 'sms_ssl' ) } />
					</>
				) : null }
			</Section>
			<Section title={ __( 'What to alert', 'helix' ) }>
				<Toggle label={ __( 'When a site comes back up', 'helix' ) } checked={ !! draft.alert_recovery } onChange={ set( 'alert_recovery' ) } help={ __( 'Includes how long it was down.', 'helix' ) } />
				<Toggle label={ __( 'When a certificate is about to expire', 'helix' ) } checked={ !! draft.alert_ssl } onChange={ set( 'alert_ssl' ) } />
			</Section>
			<Section
				title={ __( 'Quiet hours', 'helix' ) }
				description={ __( 'Channel, email and SMS alerts wait until quiet hours end. Incidents are still recorded at the real time, and the bell still updates.', 'helix' ) }
			>
				<Toggle label={ __( 'Hold alerts during quiet hours', 'helix' ) } checked={ !! draft.quiet_enabled } onChange={ set( 'quiet_enabled' ) } />
				{ draft.quiet_enabled ? (
					<div className="hlx-f-uptime__quiet">
						<Input label={ __( 'From', 'helix' ) } type="time" value={ draft.quiet_start } onChange={ set( 'quiet_start' ) } />
						<Input label={ __( 'Until', 'helix' ) } type="time" value={ draft.quiet_end } onChange={ set( 'quiet_end' ) } />
						<p className="hlx-f-uptime__muted">{ __( 'In the site’s time zone (Settings > General).', 'helix' ) }</p>
					</div>
				) : null }
				{ data.quiet_now ? <p className="hlx-f-uptime__muted">{ __( 'Quiet hours are active right now.', 'helix' ) }</p> : null }
			</Section>
			<Section title={ __( 'Test', 'helix' ) } description={ __( 'Uses the saved settings. Save first if you changed something.', 'helix' ) }>
				<Stack direction="row" gap={ 2 } wrap>
					<TestButton channel="channels" label={ __( 'Test channels', 'helix' ) } disabled={ ! savedS.alert_channels || dirty } />
					<TestButton channel="email" label={ __( 'Send test email', 'helix' ) } disabled={ ! savedS.alert_email || dirty } />
					<TestButton channel="sms" label={ __( 'Send test SMS', 'helix' ) } disabled={ ! savedS.alert_sms || dirty } />
				</Stack>
			</Section>
			<SaveBar dirty={ dirty } saving={ saving } onSave={ save } onReset={ () => setDraft( pick( data.settings, ALERT_KEYS ) ) } />
		</div>
	);
}

/**
 * Settings page entry (inline on Helix > Settings).
 */
export default function UptimeSettings() {
	const summaryApi = useApi( () => request( '/uptime/summary' ), [] );
	if ( summaryApi.error && ! summaryApi.data ) {
		return <ErrorState error={ summaryApi.error } onRetry={ summaryApi.refetch } compact />;
	}
	if ( ! summaryApi.data ) {
		return <Skeleton lines={ 8 } />;
	}
	return (
		<div className="hlx-f-uptime">
			<MonitoringSettings summaryApi={ summaryApi } />
			<AlertSettings summaryApi={ summaryApi } />
		</div>
	);
}
