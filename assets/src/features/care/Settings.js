/**
 * Settings: agency delivery, inbound webhook, SLA policy, consent banner.
 * Rendered in the Settings tab and on the Helix settings page.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardHeader,
	Input,
	Textarea,
	Select,
	Toggle,
	Checkbox,
	Callout,
	Skeleton,
	ErrorState,
	Grid,
	Stack,
	CodeBlock,
	SegmentedControl,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { PRIORITY, minutesLabel } from './labels';

const DAYS = [
	[ 1, __( 'Mon', 'helix' ) ],
	[ 2, __( 'Tue', 'helix' ) ],
	[ 3, __( 'Wed', 'helix' ) ],
	[ 4, __( 'Thu', 'helix' ) ],
	[ 5, __( 'Fri', 'helix' ) ],
	[ 6, __( 'Sat', 'helix' ) ],
	[ 7, __( 'Sun', 'helix' ) ],
];

function SlaEditor( { sla, onSave, saving, siteTz } ) {
	const [ d, setD ] = useState( sla );
	useEffect( () => setD( sla ), [ sla ] );
	const setT = ( p, k, v ) => setD( { ...d, targets: { ...d.targets, [ p ]: { ...d.targets[ p ], [ k ]: v } } } );
	const toggleDay = ( n ) => setD( { ...d, days: d.days.indexOf( n ) > -1 ? d.days.filter( ( x ) => x !== n ) : d.days.concat( [ n ] ).sort() } );
	return (
		<Card>
			<CardHeader title={ __( 'Response targets', 'helix' ) } subtitle={ __( 'How fast the agency should first respond and resolve, by priority. Business-hours targets pause outside the hours below.', 'helix' ) } />
			<div className="hlx-f-care__sla">
				<table className="hlx-f-care__sla-table">
					<caption className="hlx-f-care__sr">{ __( 'Targets by priority, in minutes', 'helix' ) }</caption>
					<thead>
						<tr>
							<th scope="col">{ __( 'Priority', 'helix' ) }</th>
							<th scope="col">{ __( 'First response (min)', 'helix' ) }</th>
							<th scope="col">{ __( 'Resolution (min)', 'helix' ) }</th>
							<th scope="col">{ __( 'Clock', 'helix' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ Object.keys( PRIORITY ).map( ( p ) => (
							<tr key={ p }>
								<th scope="row">{ PRIORITY[ p ] }</th>
								<td>
									<Input type="number" label={ sprintf( /* translators: %s: priority */ __( '%s first response in minutes', 'helix' ), PRIORITY[ p ] ) } hideLabel value={ String( d.targets[ p ].response ) } onChange={ ( v ) => setT( p, 'response', parseInt( v, 10 ) || 0 ) } suffix={ minutesLabel( d.targets[ p ].response ) } />
								</td>
								<td>
									<Input type="number" label={ sprintf( /* translators: %s: priority */ __( '%s resolution in minutes', 'helix' ), PRIORITY[ p ] ) } hideLabel value={ String( d.targets[ p ].resolution ) } onChange={ ( v ) => setT( p, 'resolution', parseInt( v, 10 ) || 0 ) } suffix={ minutesLabel( d.targets[ p ].resolution ) } />
								</td>
								<td>
									<SegmentedControl
										label={ sprintf( /* translators: %s: priority */ __( '%s clock', 'helix' ), PRIORITY[ p ] ) }
										size="sm"
										value={ d.targets[ p ].calendar }
										onChange={ ( v ) => setT( p, 'calendar', v ) }
										options={ [ { value: '24x7', label: __( '24/7', 'helix' ) }, { value: 'business', label: __( 'Business hours', 'helix' ) } ] }
									/>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
				<fieldset className="hlx-f-care__days">
					<legend>{ __( 'Business days', 'helix' ) }</legend>
					{ DAYS.map( ( [ n, l ] ) => (
						<Checkbox key={ n } label={ l } checked={ d.days.indexOf( n ) > -1 } onChange={ () => toggleDay( n ) } />
					) ) }
				</fieldset>
				<Grid min={ 160 } gap={ 3 }>
					<Input type="time" label={ __( 'Opens', 'helix' ) } value={ d.start } onChange={ ( v ) => setD( { ...d, start: v } ) } />
					<Input type="time" label={ __( 'Closes', 'helix' ) } value={ d.end } onChange={ ( v ) => setD( { ...d, end: v } ) } />
					<Input label={ __( 'Time zone', 'helix' ) } value={ d.timezone } onChange={ ( v ) => setD( { ...d, timezone: v } ) } help={ sprintf( /* translators: %s: time zone */ __( 'For example Europe/London. Empty uses the site time zone (%s).', 'helix' ), siteTz ) } />
					<Input type="number" label={ __( 'Warn at (% of target)', 'helix' ) } value={ String( d.warn_at ) } onChange={ ( v ) => setD( { ...d, warn_at: parseInt( v, 10 ) || 80 } ) } />
				</Grid>
				<Textarea label={ __( 'Holidays', 'helix' ) } rows={ 2 } value={ ( d.holidays || [] ).join( '\n' ) } onChange={ ( v ) => setD( { ...d, holidays: v.split( /[\s,]+/ ).filter( Boolean ) } ) } help={ __( 'One date per line, as YYYY-MM-DD. Business-hours clocks skip these days.', 'helix' ) } />
				<Stack direction="row" justify="end">
					<Button variant="primary" loading={ saving } onClick={ () => onSave( d ) }>
						{ __( 'Save targets', 'helix' ) }
					</Button>
				</Stack>
			</div>
		</Card>
	);
}

export function SettingsForm() {
	const shell = useShell();
	const sum = useApi( () => request( '/care/summary' ), [] );
	const [ d, setD ] = useState( null );
	const [ saving, setSaving ] = useState( '' );
	const [ secret, setSecret ] = useState( '' );
	useEffect( () => {
		if ( sum.data && ! d ) {
			setD( { ...sum.data.settings } );
		}
	}, [ sum.data ] ); // eslint-disable-line react-hooks/exhaustive-deps
	if ( sum.error && ! sum.data ) {
		return <ErrorState error={ sum.error } onRetry={ sum.refetch } />;
	}
	if ( ! d ) {
		return <Skeleton lines={ 10 } />;
	}
	const wpcom = sum.data.host && sum.data.host.wpcom;
	const set = ( k ) => ( v ) => setD( { ...d, [ k ]: v } );
	const save = ( extra ) => {
		setSaving( 'settings' );
		request( '/care/settings', { method: 'POST', data: { ...d, ...( extra || {} ) } } )
			.then( ( next ) => {
				sum.setData( next );
				setD( { ...next.settings } );
				shell.toast.success( __( 'Settings saved.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSaving( '' ) );
	};
	const saveSla = ( policy ) => {
		setSaving( 'sla' );
		request( '/care/sla', { method: 'POST', data: policy } )
			.then( ( next ) => {
				sum.setData( next );
				shell.toast.success( __( 'Response targets saved. New tickets use them; existing ones keep their due times.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSaving( '' ) );
	};
	const rotate = () =>
		shell
			.confirm( {
				title: __( 'Create a new secret?', 'helix' ),
				message: __( 'Any tool using the old secret stops working. The new secret is shown once.', 'helix' ),
				confirmLabel: __( 'Create secret', 'helix' ),
			} )
			.then( ( ok ) => ok && request( '/care/inbound/secret', { method: 'POST' } ).then( ( r ) => setSecret( r.secret ) ) );
	const inboundExample = JSON.stringify( { ticket: 'HLX-TKT-000012', body: 'We are on it.', author: 'Support team', status: 'pending' }, null, 2 );

	return (
		<div className="hlx-f-care__tab hlx-f-care__settings">
			<Card>
				<CardHeader title={ __( 'Agency delivery', 'helix' ) } subtitle={ __( 'Who hears about new tickets and replies. Both options are off until you turn them on.', 'helix' ) } />
				<div className="hlx-f-care__form">
					<Grid min={ 220 } gap={ 3 }>
						<Input label={ __( 'Agency name', 'helix' ) } value={ d.agency_name } onChange={ set( 'agency_name' ) } help={ __( 'Shown on replies that come in through the webhook.', 'helix' ) } />
						<Input type="email" label={ __( 'Agency email', 'helix' ) } value={ d.agency_email } onChange={ set( 'agency_email' ) } />
					</Grid>
					<Toggle label={ __( 'Email new tickets and replies to the agency', 'helix' ) } checked={ !! d.email_notify } onChange={ set( 'email_notify' ) } help={ __( 'Sends the subject, priority, due time and message text. Internal notes and snapshots are never emailed.', 'helix' ) } />
					<Toggle label={ __( 'Send ticket events to Agency channels', 'helix' ) } checked={ !! d.deliver_channels } onChange={ set( 'deliver_channels' ) } help={ __( 'Slack, Teams, Discord or webhook channels set up under Agency receive the ticket number, subject, priority and a link. Message text is not included.', 'helix' ) } />
					<Toggle label={ __( 'Attach a diagnostic snapshot by default', 'helix' ) } checked={ !! d.attach_snapshot } onChange={ set( 'attach_snapshot' ) } />
					<Toggle label={ __( 'Warn before targets are missed', 'helix' ) } checked={ !! d.sla_enabled } onChange={ set( 'sla_enabled' ) } help={ __( 'Checks open tickets every hour and adds a notification when a target is close or missed.', 'helix' ) } />
					<Input type="number" label={ __( 'Largest attachment (MB)', 'helix' ) } value={ String( d.max_upload_mb ) } onChange={ ( v ) => set( 'max_upload_mb' )( parseInt( v, 10 ) || 5 ) } />
				</div>
			</Card>
			<Card>
				<CardHeader title={ __( 'Inbound replies', 'helix' ) } subtitle={ __( 'Lets the agency\'s helpdesk post replies back into a ticket.', 'helix' ) } />
				<div className="hlx-f-care__form">
					<Toggle label={ __( 'Accept replies from agency tools', 'helix' ) } checked={ !! d.inbound_enabled } onChange={ set( 'inbound_enabled' ) } />
					<CodeBlock code={ 'POST ' + sum.data.inbound.url + '\nX-Helix-Care-Token: <secret>\nContent-Type: application/json\n\n' + inboundExample } language="http" label={ __( 'Request format', 'helix' ) } />
					{ secret ? (
						<Callout tone="warning" title={ __( 'Copy this secret now', 'helix' ) }>
							<CodeBlock code={ secret } language="text" label={ __( 'Secret', 'helix' ) } />
							{ __( 'Only a hash is kept on the site, so it cannot be shown again.', 'helix' ) }
						</Callout>
					) : null }
					<Stack direction="row" gap={ 2 }>
						<Button variant="secondary" icon="key" onClick={ rotate }>
							{ sum.data.inbound.has_secret ? __( 'Replace secret', 'helix' ) : __( 'Create secret', 'helix' ) }
						</Button>
					</Stack>
				</div>
			</Card>
			<SlaEditor sla={ sum.data.sla } onSave={ saveSla } saving={ saving === 'sla' } siteTz={ sum.data.timezone } />
			<Card>
				<CardHeader title={ __( 'Consent banner', 'helix' ) } subtitle={ __( 'Off by default. When on, a small banner (about 10 KB, no outside requests) asks visitors before non-essential cookies are used.', 'helix' ) } />
				<div className="hlx-f-care__form">
					<Toggle label={ __( 'Show the consent banner on the site', 'helix' ) } checked={ !! d.banner_enabled } onChange={ set( 'banner_enabled' ) } help={ __( 'Turning it off removes the banner and all script changes straight away. If you use a page cache, clear it after changing this.', 'helix' ) } />
					<SegmentedControl
						label={ __( 'Law', 'helix' ) }
						value={ d.banner_mode }
						onChange={ set( 'banner_mode' ) }
						options={ [ { value: 'gdpr', label: __( 'Opt-in (GDPR, UK)', 'helix' ) }, { value: 'ccpa', label: __( 'Opt-out (CCPA)', 'helix' ) } ] }
					/>
					<Toggle label={ __( 'Hold back known trackers until consent', 'helix' ) } checked={ !! d.block_scripts } onChange={ set( 'block_scripts' ) } help={ __( 'Known statistics and marketing scripts that WordPress loads are changed to wait for consent.', 'helix' ) } />
					<Toggle
						label={ __( 'Also rewrite hard-coded tags', 'helix' ) }
						checked={ !! d.block_buffer && ! wpcom }
						disabled={ wpcom || ! d.block_scripts }
						onChange={ set( 'block_buffer' ) }
						help={ wpcom ? __( 'Not available on WordPress.com: pages are cached at the edge, so rewriting every page is left off.', 'helix' ) : __( 'Catches tags pasted into the theme or a header plugin, and YouTube or Vimeo embeds. Rewrites each page as it is sent, so test the site after turning it on.', 'helix' ) }
					/>
					<Toggle label={ __( 'Google Consent Mode v2', 'helix' ) } checked={ !! d.consent_mode } onChange={ set( 'consent_mode' ) } help={ __( 'Tells Google tags the visitor\'s choice. Defaults are "denied" in opt-in mode.', 'helix' ) } />
					<Toggle label={ __( 'Treat Global Privacy Control as an opt-out', 'helix' ) } checked={ !! d.respect_gpc } onChange={ set( 'respect_gpc' ) } />
					<Toggle label={ __( 'Keep consent records', 'helix' ) } checked={ !! d.log_consent } onChange={ set( 'log_consent' ) } />
					<Grid min={ 200 } gap={ 3 }>
						<Input label={ __( 'Title', 'helix' ) } value={ d.banner_title } onChange={ set( 'banner_title' ) } help={ __( 'Empty uses the default.', 'helix' ) } />
						<Select label={ __( 'Position', 'helix' ) } value={ d.banner_position } onChange={ set( 'banner_position' ) } options={ [ { value: 'bottom', label: __( 'Bottom bar', 'helix' ) }, { value: 'bottom-left', label: __( 'Bottom left', 'helix' ) }, { value: 'bottom-right', label: __( 'Bottom right', 'helix' ) } ] } />
						<Input type="number" label={ __( 'Remember choice (days)', 'helix' ) } value={ String( d.consent_expiry ) } onChange={ ( v ) => set( 'consent_expiry' )( parseInt( v, 10 ) || 180 ) } />
						<Input type="number" label={ __( 'Keep records (days)', 'helix' ) } value={ String( d.consent_retention ) } onChange={ ( v ) => set( 'consent_retention' )( parseInt( v, 10 ) || 365 ) } />
					</Grid>
					<Textarea label={ __( 'Message', 'helix' ) } rows={ 3 } value={ d.banner_message } onChange={ set( 'banner_message' ) } help={ __( 'Empty uses the default text for the chosen law.', 'helix' ) } />
					<Grid min={ 160 } gap={ 3 }>
						<Input type="color" label={ __( 'Background', 'helix' ) } value={ d.color_bg } onChange={ set( 'color_bg' ) } />
						<Input type="color" label={ __( 'Text', 'helix' ) } value={ d.color_text } onChange={ set( 'color_text' ) } />
						<Input type="color" label={ __( 'Buttons', 'helix' ) } value={ d.color_accent } onChange={ set( 'color_accent' ) } />
					</Grid>
					<Stack direction="row" gap={ 2 } justify="space-between" wrap>
						<Button
							variant="ghost"
							onClick={ () => save( { banner_version: ( parseInt( d.banner_version, 10 ) || 1 ) + 1 } ) }
						>
							{ sprintf( /* translators: %d: version */ __( 'Ask everyone again (version %d)', 'helix' ), d.banner_version ) }
						</Button>
						<Button variant="primary" loading={ saving === 'settings' } onClick={ () => save() }>
							{ __( 'Save settings', 'helix' ) }
						</Button>
					</Stack>
				</div>
			</Card>
		</div>
	);
}

export default function CareSettings() {
	return <SettingsForm />;
}
