/**
 * Backup schedule, retention, folders, exclusions and alerts. Rendered in the
 * Backups page (tab) and on the Helix settings page (default export).
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Toggle, Select, Input, Textarea, Checkbox, Callout, Skeleton, ErrorState, Stack, RelativeTime } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { KINDS, ROOTS, WEEKDAYS } from './labels';

const KEYS = [
	'schedule',
	'schedule_time',
	'schedule_weekday',
	'schedule_monthday',
	'schedule_kind',
	'schedule_dest',
	'keep_local',
	'keep_remote',
	'keep_local_copy',
	'include_uploads',
	'include_themes',
	'include_plugins',
	'include_mu_plugins',
	'exclude',
	'part_size_mb',
	'email_on_failure',
	'stale_days',
];

const nums = ( list ) => list.map( ( n ) => ( { value: String( n ), label: String( n ) } ) );

export function SettingsForm( { summary, onSaved } ) {
	const shell = useShell();
	const [ draft, setDraft ] = useState( null );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		if ( summary && ! draft ) {
			const d = {};
			KEYS.forEach( ( k ) => ( d[ k ] = summary.settings[ k ] ) );
			if ( summary.kinds && summary.kinds.indexOf( d.schedule_kind ) === -1 ) {
				d.schedule_kind = summary.kinds[ 0 ];
			}
			setDraft( d );
		}
	}, [ summary ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( ! draft ) {
		return <Skeleton lines={ 8 } />;
	}
	const set = ( k ) => ( v ) => setDraft( { ...draft, [ k ]: v } );
	const wpcom = summary.host && summary.host.wpcom;
	const kinds = summary.kinds || [];
	const dests = summary.destinations || [];
	const scheduled = draft.schedule !== 'off';

	const save = () => {
		setSaving( true );
		const body = { ...draft };
		[ 'schedule_weekday', 'schedule_monthday', 'keep_local', 'keep_remote', 'part_size_mb', 'stale_days' ].forEach( ( k ) => ( body[ k ] = parseInt( body[ k ], 10 ) ) );
		request( '/backups/settings', { method: 'POST', data: body } )
			.then( ( next ) => {
				shell.toast.success( __( 'Backup settings saved.', 'helix' ) );
				if ( onSaved ) {
					onSaved( next );
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSaving( false ) );
	};

	return (
		<div className="hlx-f-backups__settings">
			<fieldset className="hlx-f-backups__fieldset">
				<legend>{ __( 'Schedule', 'helix' ) }</legend>
				<Select
					label={ __( 'Automatic backups', 'helix' ) }
					value={ draft.schedule }
					onChange={ set( 'schedule' ) }
					options={ [
						{ value: 'off', label: __( 'Off', 'helix' ) },
						{ value: 'daily', label: __( 'Every day', 'helix' ) },
						{ value: 'weekly', label: __( 'Every week', 'helix' ) },
						{ value: 'monthly', label: __( 'Every month', 'helix' ) },
					] }
					help={
						summary.next_run && scheduled ? (
							<>
								{ __( 'Next run', 'helix' ) } <RelativeTime date={ summary.next_run } />. { __( 'Runs with WP-Cron, so it starts with the first visit after that time.', 'helix' ) }
							</>
						) : (
							__( 'Off by default. Runs in the background with WP-Cron in the site’s time zone.', 'helix' )
						)
					}
				/>
				{ scheduled ? (
					<div className="hlx-f-backups__grid">
						<Input label={ __( 'Time', 'helix' ) } type="time" value={ draft.schedule_time } onChange={ set( 'schedule_time' ) } />
						{ draft.schedule === 'weekly' ? (
							<Select label={ __( 'Day', 'helix' ) } value={ String( draft.schedule_weekday ) } onChange={ set( 'schedule_weekday' ) } options={ WEEKDAYS.map( ( w, i ) => ( { value: String( i ), label: w } ) ) } />
						) : null }
						{ draft.schedule === 'monthly' ? (
							<Select label={ __( 'Day of the month', 'helix' ) } value={ String( draft.schedule_monthday ) } onChange={ set( 'schedule_monthday' ) } options={ nums( Array.from( { length: 28 }, ( _, i ) => i + 1 ) ) } />
						) : null }
						<Select label={ __( 'What to back up', 'helix' ) } value={ draft.schedule_kind } onChange={ set( 'schedule_kind' ) } options={ kinds.map( ( k ) => ( { value: k, label: KINDS[ k ].label } ) ) } />
						<Select
							label={ __( 'Send a copy to', 'helix' ) }
							value={ draft.schedule_dest }
							onChange={ set( 'schedule_dest' ) }
							options={ [ { value: '', label: __( 'Nowhere (this server only)', 'helix' ) } ].concat( dests.map( ( d ) => ( { value: d.id, label: d.label } ) ) ) }
						/>
					</div>
				) : null }
			</fieldset>

			<fieldset className="hlx-f-backups__fieldset">
				<legend>{ __( 'Retention', 'helix' ) }</legend>
				<div className="hlx-f-backups__grid">
					<Select label={ __( 'Copies kept on this server', 'helix' ) } value={ String( draft.keep_local ) } onChange={ set( 'keep_local' ) } options={ nums( [ 1, 2, 3, 5, 7, 10, 14, 30 ] ) } help={ __( 'Older copies on this server are deleted after each backup.', 'helix' ) } />
					<Select label={ __( 'Copies kept off-site', 'helix' ) } value={ String( draft.keep_remote ) } onChange={ set( 'keep_remote' ) } options={ nums( [ 3, 5, 7, 10, 14, 30, 60, 90 ] ) } help={ __( 'Per destination. Only backups made by this site are removed.', 'helix' ) } />
				</div>
				<Toggle
					label={ __( 'Keep a copy on this server after uploading', 'helix' ) }
					checked={ !! draft.keep_local_copy }
					onChange={ set( 'keep_local_copy' ) }
					help={ __( 'Off saves disk space: the files stay only on the destination and are downloaded again for a restore.', 'helix' ) }
				/>
				<Select label={ __( 'Warn when the last backup is older than', 'helix' ) } value={ String( draft.stale_days ) } onChange={ set( 'stale_days' ) } options={ [ 1, 2, 3, 7, 14, 30 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %d: days */ __( '%d days', 'helix' ), n ) } ) ) } />
			</fieldset>

			<fieldset className="hlx-f-backups__fieldset">
				<legend>{ __( 'Folders in file backups', 'helix' ) }</legend>
				{ wpcom ? (
					<Callout tone="info" title={ __( 'WordPress.com manages plugins and themes', 'helix' ) }>
						{ __( 'Only the uploads folder is backed up by Helix on WordPress.com. The host’s daily backups cover the rest.', 'helix' ) }
					</Callout>
				) : null }
				{ Object.keys( ROOTS ).map( ( r ) => {
					const key = 'include_' + r.replace( '-', '_' );
					return <Checkbox key={ r } label={ ROOTS[ r ] } checked={ !! draft[ key ] } onChange={ set( key ) } disabled={ wpcom && r !== 'uploads' } />;
				} ) }
				<Textarea
					label={ __( 'Leave out', 'helix' ) }
					value={ draft.exclude }
					onChange={ set( 'exclude' ) }
					rows={ 6 }
					mono
					help={ __( 'One per line, relative to wp-content, for example uploads/cache or *.log. Helix’s own working folders are always left out.', 'helix' ) }
				/>
				<Select
					label={ __( 'ZIP part size', 'helix' ) }
					value={ String( draft.part_size_mb ) }
					onChange={ set( 'part_size_mb' ) }
					options={ [ 25, 50, 100, 250, 500 ].map( ( n ) => ( { value: String( n ), label: n + ' MB' } ) ) }
					help={ __( 'Smaller parts are easier on shared hosting and slow uploads.', 'helix' ) }
				/>
			</fieldset>

			<fieldset className="hlx-f-backups__fieldset">
				<legend>{ __( 'Alerts', 'helix' ) }</legend>
				<p className="hlx-f-backups__fine">{ __( 'A failed backup or restore always shows in the Helix notification bell.', 'helix' ) }</p>
				<Toggle
					label={ __( 'Also email when a backup fails', 'helix' ) }
					checked={ !! draft.email_on_failure }
					onChange={ set( 'email_on_failure' ) }
					help={ __( 'Off by default. Sent to the alert recipients from Helix settings, or the site admin email.', 'helix' ) }
				/>
			</fieldset>

			<Stack direction="row" gap={ 2 } justify="flex-end">
				<Button variant="primary" loading={ saving } disabled={ saving } onClick={ save }>
					{ __( 'Save settings', 'helix' ) }
				</Button>
			</Stack>
		</div>
	);
}

export default function BackupsSettings() {
	const summary = useApi( () => request( '/backups/summary' ), [] );
	if ( summary.error && ! summary.data ) {
		return <ErrorState error={ summary.error } onRetry={ summary.refetch } compact />;
	}
	if ( ! summary.data ) {
		return <Skeleton lines={ 8 } />;
	}
	return <SettingsForm summary={ summary.data } onSaved={ ( next ) => summary.setData( next ) } />;
}
