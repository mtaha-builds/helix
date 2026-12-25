/**
 * Monitoring & Alerts: opt-in scheduled scans, alert preferences (saved via
 * POST /settings), recent events and notification history.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Card,
	CardHeader,
	Heartbeat,
	Icon,
	PageHeader,
	Pagination,
	RelativeTime,
	Reveal,
	Select,
	SeverityBadge,
	SkeletonCard,
	Table,
	TextField,
	Toggle,
	useToast,
} from '../../components';
import {
	formatDateTime,
	formatNumber,
	humanize,
	isMissingRoute,
	request,
	api,
	useApi,
} from '../../app';
import { SEVERITIES } from '../../app/labels';
import useSettingsForm from '../core-settings/useSettingsForm';
import { SaveBar, SettingNumber } from '../core-settings/fields';
import { UnavailableCard, asList } from '../core-snapshots/parts';
import '../core-settings/style.scss';
import './style.scss';

const KEYS = [
	'monitoring_enabled',
	'schedule_daily',
	'schedule_weekly',
	'alert_emails',
	'alert_min_severity',
	'alert_throttle_hours',
	'disk_threshold_mb',
	'db_growth_percent',
];

const PER_PAGE = 10;

const EVENT_TYPES = {
	php_error: __( 'PHP error', 'helix' ),
	js_error: __( 'JavaScript error', 'helix' ),
	monitor: __( 'Monitoring check', 'helix' ),
	alert: __( 'Alert', 'helix' ),
};

function ScheduleRow( { form, name, title, description, next, disabled } ) {
	const on = !! form.draft[ name ];
	return (
		<div
			className={
				'hlx-mon-schedule' + ( on && ! disabled ? ' is-on' : '' )
			}
		>
			<span className="hlx-mon-schedule__icon" aria-hidden="true">
				<Icon
					name={ name === 'schedule_daily' ? 'clock' : 'calendar' }
					size={ 18 }
				/>
			</span>
			<div className="hlx-mon-schedule__text">
				<Toggle
					label={ title }
					help={ description }
					checked={ on }
					disabled={ form.saving }
					onChange={ ( v ) => form.set( name, v ) }
				/>
			</div>
			<div className="hlx-mon-schedule__next">
				<span className="hlx-mon-schedule__next-label">
					{ __( 'Next run', 'helix' ) }
				</span>
				{ disabled || ! on ? (
					<span className="hlx-muted">
						{ __( 'Not scheduled', 'helix' ) }
					</span>
				) : next ? (
					<span>
						<strong>{ formatDateTime( next ) }</strong>{ ' ' }
						<span className="hlx-muted">
							(<RelativeTime date={ next } />)
						</span>
					</span>
				) : (
					<span className="hlx-muted">
						{ __( 'Scheduled after saving', 'helix' ) }
					</span>
				) }
			</div>
		</div>
	);
}

function eventMessage( ev ) {
	return ev.message || ev.subject || humanize( ev.type );
}

export default function Monitoring() {
	const toast = useToast();
	const form = useSettingsForm( KEYS );
	const [ evPage, setEvPage ] = useState( 1 );
	const [ ntPage, setNtPage ] = useState( 1 );
	const [ refresh, setRefresh ] = useState( 0 );

	const mon = useApi(
		() =>
			request( '/monitoring', {
				query: {
					events_page: evPage,
					notifications_page: ntPage,
					events_per_page: PER_PAGE,
					notifications_per_page: PER_PAGE,
				},
			} ),
		[ evPage, ntPage, refresh ]
	);
	const monMissing = mon.error && isMissingRoute( mon.error );
	// Fallback for events while the monitoring route is not installed.
	const events = useApi(
		() =>
			monMissing
				? api.getErrorEvents( { page: evPage, per_page: PER_PAGE } )
				: Promise.resolve( null ),
		[ monMissing, evPage ]
	);

	const submit = async ( e ) => {
		e.preventDefault();
		const ok = await form.save();
		if ( ok ) {
			toast.success( __( 'Monitoring settings saved.', 'helix' ) );
			setRefresh( ( n ) => n + 1 );
		}
	};

	const s = form.settings;
	const enabled = !! form.draft.monitoring_enabled;
	const storedEnabled = !! ( s && s.monitoring_enabled );
	// GET /monitoring returns { daily: { next_run } }; GET /settings returns { daily_next }.
	const nextRun = ( key ) => {
		const m = mon.data && mon.data.schedules;
		if ( m && m[ key ] && typeof m[ key ] === 'object' ) {
			return m[ key ].next_run || m[ key ].next_retry || null;
		}
		if ( m && m[ key + '_next' ] ) {
			return m[ key + '_next' ];
		}
		const fromSettings = s && s.schedules;
		return ( fromSettings && fromSettings[ key + '_next' ] ) || null;
	};

	const eventList = monMissing
		? asList( events.data, evPage, PER_PAGE )
		: asList( mon.data && mon.data.events, evPage, PER_PAGE );
	const notifList = asList(
		mon.data && mon.data.notifications,
		ntPage,
		PER_PAGE
	);

	let settingsBody;
	if ( form.error && ! s ) {
		settingsBody = <UnavailableCard error={ form.error } />;
	} else if ( ! s ) {
		settingsBody = (
			<div className="hlx-grid hlx-grid--2">
				<SkeletonCard lines={ 4 } />
				<SkeletonCard lines={ 4 } />
			</div>
		);
	} else {
		settingsBody = (
			<form
				className="hlx-stack hlx-stack--lg"
				onSubmit={ submit }
				noValidate
			>
				<Reveal>
					<Card
						padding="lg"
						className={
							'hlx-mon-hero' + ( storedEnabled ? ' is-on' : '' )
						}
					>
						<div className="hlx-mon-hero__pulse">
							<Heartbeat
								status={ storedEnabled ? 'healthy' : 'unknown' }
								flat={ ! storedEnabled }
								height={ 56 }
							/>
						</div>
						<div className="hlx-mon-hero__main">
							<div className="hlx-mon-hero__state">
								<Badge
									tone={
										storedEnabled ? 'success' : 'neutral'
									}
									icon={
										storedEnabled
											? 'check-circle'
											: 'minus-circle'
									}
								>
									{ storedEnabled
										? __(
												'Monitoring is on',
												'helix'
											)
										: __(
												'Monitoring is off',
												'helix'
											) }
								</Badge>
							</div>
							<Toggle
								label={ __(
									'Enable scheduled monitoring',
									'helix'
								) }
								help={ __(
									'Runs the scans below on a schedule and emails you when new problems appear. Scans are read-only and run in small batches so they do not slow the site. Off by default; nothing is scheduled or sent until you turn it on and save.',
									'helix'
								) }
								checked={ enabled }
								disabled={ form.saving }
								onChange={ ( v ) =>
									form.set( 'monitoring_enabled', v )
								}
							/>
						</div>
					</Card>
				</Reveal>

				<div className="hlx-notice hlx-notice--info" role="note">
					<Icon name="info" size={ 18 } />
					<span>
						{ __(
							'Schedules use WP-Cron, which only runs when someone visits the site. On low-traffic sites a scan can start later than planned, and alerts are not real-time. For exact timing, ask your host to call wp-cron.php from a server cron job.',
							'helix'
						) }
					</span>
				</div>

				<Reveal stagger={ 60 } className="hlx-grid hlx-grid--2">
					<Card className="hlx-mon-group">
						<CardHeader
							title={ __( 'Schedules', 'helix' ) }
							subtitle={ __(
								'Times are shown in your browser’s time zone.',
								'helix'
							) }
							icon="calendar"
						/>
						<ScheduleRow
							form={ form }
							name="schedule_daily"
							title={ __(
								'Daily health check (light)',
								'helix'
							) }
							description={ __(
								'WordPress core, server & PHP, errors & logs, security and cron. Also watches disk space and database growth.',
								'helix'
							) }
							next={ nextRun( 'daily' ) }
							disabled={ ! storedEnabled }
						/>
						<ScheduleRow
							form={ form }
							name="schedule_weekly"
							title={ __( 'Weekly full scan', 'helix' ) }
							description={ __(
								'All 15 categories. Saves a numbered snapshot you can compare in Snapshots.',
								'helix'
							) }
							next={ nextRun( 'weekly' ) }
							disabled={ ! storedEnabled }
						/>
						{ ! storedEnabled ? (
							<p className="hlx-muted hlx-mon-hint">
								{ __(
									'Next run times appear once monitoring is enabled and saved.',
									'helix'
								) }
							</p>
						) : null }
					</Card>

					<Card className="hlx-mon-group">
						<CardHeader
							title={ __( 'Alert preferences', 'helix' ) }
							subtitle={ __(
								'One email per problem per throttle window. You are alerted again if a resolved issue comes back or its severity rises.',
								'helix'
							) }
							icon="bell"
						/>
						<TextField
							label={ __( 'Recipients', 'helix' ) }
							value={ form.draft.alert_emails }
							onChange={ ( v ) => form.set( 'alert_emails', v ) }
							onBlur={ () => form.blur( 'alert_emails' ) }
							placeholder={ __(
								'ops@example.com, dev@example.com',
								'helix'
							) }
							help={ __(
								'Comma-separated, up to 20. Leave empty to use the site admin email address.',
								'helix'
							) }
							error={ form.errors.alert_emails }
							disabled={ form.saving }
						/>
						<Select
							label={ __( 'Minimum severity', 'helix' ) }
							value={ form.draft.alert_min_severity }
							options={ SEVERITIES.map( ( x ) => ( {
								value: x.value,
								label: x.label,
							} ) ) }
							onChange={ ( v ) =>
								form.set( 'alert_min_severity', v )
							}
							help={ __(
								'Only issues at this severity or higher trigger an email.',
								'helix'
							) }
							disabled={ form.saving }
						/>
						<div className="hlx-settings-pair">
							<SettingNumber
								form={ form }
								name="alert_throttle_hours"
								label={ __(
									'Repeat alerts after (hours)',
									'helix'
								) }
								help={ __(
									'From 1 to 720 hours.',
									'helix'
								) }
							/>
							<SettingNumber
								form={ form }
								name="disk_threshold_mb"
								label={ __(
									'Low disk space alert (MB free)',
									'helix'
								) }
								help={ __(
									'0 turns this alert off. Only where the host exposes free space.',
									'helix'
								) }
							/>
							<SettingNumber
								form={ form }
								name="db_growth_percent"
								label={ __(
									'Database growth alert (%)',
									'helix'
								) }
								help={ __(
									'Alert when the database grows by more than this between two daily checks.',
									'helix'
								) }
							/>
						</div>
						{ form.errors.monitoring_enabled ||
						form.errors.schedule_daily ||
						form.errors.schedule_weekly ||
						form.errors.alert_min_severity ? (
							<p className="hlx-field__help is-error">
								{ form.errors.monitoring_enabled ||
									form.errors.schedule_daily ||
									form.errors.schedule_weekly ||
									form.errors.alert_min_severity }
							</p>
						) : null }
					</Card>
				</Reveal>
				<SaveBar
					form={ form }
					label={ __( 'Save monitoring settings', 'helix' ) }
				/>
			</form>
		);
	}

	const eventsError = monMissing ? events.error : mon.error;

	return (
		<div className="hlx-page hlx-stack hlx-stack--lg hlx-mon-page">
			<PageHeader
				icon="bell"
				title={ __( 'Monitoring', 'helix' ) }
				description={ __(
					'Optional scheduled scans with email alerts. Nothing runs or is sent until you enable it.',
					'helix'
				) }
			/>
			{ settingsBody }

			<Reveal>
				<Card padding="none" className="hlx-mon-table">
					<div className="hlx-mon-table__head">
						<CardHeader
							title={ __( 'Recent events', 'helix' ) }
							subtitle={ __(
								'Monitoring checks and captured errors, newest first. Identical events are grouped.',
								'helix'
							) }
							icon="activity"
						/>
					</div>
					{ eventsError && ! isMissingRoute( eventsError ) ? (
						<p className="hlx-notice hlx-notice--error hlx-mon-table__msg">
							{ eventsError.message ||
								__(
									'Events could not be loaded.',
									'helix'
								) }
						</p>
					) : eventsError ? (
						<p className="hlx-muted hlx-mon-table__msg">
							{ __(
								'The events list is not available in this build.',
								'helix'
							) }
						</p>
					) : (
						<>
							<Table
								caption={ __( 'Recent events', 'helix' ) }
								loading={
									monMissing ? events.loading : mon.loading
								}
								rows={ eventList.items }
								emptyMessage={ __(
									'No events recorded yet. Events appear when monitoring runs or error capture is on.',
									'helix'
								) }
								columns={ [
									{
										key: 'type',
										label: __( 'Type', 'helix' ),
										render: ( r ) => (
											<Badge tone="neutral" size="sm">
												{ EVENT_TYPES[ r.type ] ||
													humanize( r.type ) }
											</Badge>
										),
									},
									{
										key: 'severity',
										label: __( 'Severity', 'helix' ),
										render: ( r ) =>
											r.severity ? (
												<SeverityBadge
													severity={ r.severity }
													size="sm"
												/>
											) : (
												'—'
											),
									},
									{
										key: 'message',
										label: __( 'Message', 'helix' ),
										render: ( r ) => (
											<span className="hlx-mon-msg">
												{ eventMessage( r ) }
											</span>
										),
									},
									{
										key: 'count',
										label: __( 'Count', 'helix' ),
										align: 'right',
										hideSmall: true,
										render: ( r ) =>
											formatNumber( r.count || 1 ),
									},
									{
										key: 'last_at',
										label: __( 'Last seen', 'helix' ),
										render: ( r ) => (
											<RelativeTime
												date={
													r.last_at || r.created_at
												}
											/>
										),
									},
								] }
							/>
							<div className="hlx-mon-table__foot">
								<Pagination
									page={ eventList.page }
									pages={ eventList.pages }
									total={ eventList.total }
									perPage={ eventList.perPage }
									label={ __( 'Event pages', 'helix' ) }
									onChange={ setEvPage }
								/>
							</div>
						</>
					) }
				</Card>
			</Reveal>

			<Reveal>
				<Card padding="none" className="hlx-mon-table">
					<div className="hlx-mon-table__head">
						<CardHeader
							title={ __(
								'Notification history',
								'helix'
							) }
							subtitle={ __(
								'Alerts Helix sent or held back (throttled or duplicate).',
								'helix'
							) }
							icon="mail"
						/>
					</div>
					{ mon.error ? (
						<p className="hlx-muted hlx-mon-table__msg">
							{ isMissingRoute( mon.error )
								? __(
										'Notification history is not available in this build.',
										'helix'
									)
								: mon.error.message }
						</p>
					) : (
						<>
							<Table
								caption={ __(
									'Notification history',
									'helix'
								) }
								loading={ mon.loading }
								rows={ notifList.items }
								emptyMessage={ __(
									'No notifications yet.',
									'helix'
								) }
								columns={ [
									{
										key: 'created_at',
										label: __( 'Date', 'helix' ),
										render: ( r ) =>
											formatDateTime( r.created_at ),
									},
									{
										key: 'subject',
										label: __( 'Subject', 'helix' ),
										render: ( r ) => (
											<span className="hlx-mon-msg">
												{ r.subject ||
													humanize( r.type ) }
											</span>
										),
									},
									{
										key: 'recipient',
										label: __( 'Recipient', 'helix' ),
										hideSmall: true,
										render: ( r ) => r.recipient || '—',
									},
									{
										key: 'channel',
										label: __( 'Channel', 'helix' ),
										hideSmall: true,
										render: ( r ) =>
											humanize( r.channel || 'email' ),
									},
									{
										key: 'status',
										label: __( 'Status', 'helix' ),
										render: ( r ) => {
											const st = r.status || '';
											const tone =
												st === 'sent'
													? 'success'
													: st === 'failed'
														? 'danger'
														: 'neutral';
											const icon =
												st === 'sent'
													? 'check-circle'
													: st === 'failed'
														? 'x-circle'
														: 'minus-circle';
											return (
												<Badge
													tone={ tone }
													icon={ icon }
													size="sm"
												>
													{ humanize(
														st || 'unknown'
													) }
												</Badge>
											);
										},
									},
								] }
							/>
							<div className="hlx-mon-table__foot">
								<Pagination
									page={ notifList.page }
									pages={ notifList.pages }
									total={ notifList.total }
									perPage={ notifList.perPage }
									label={ __(
										'Notification pages',
										'helix'
									) }
									onChange={ setNtPage }
								/>
							</div>
						</>
					) }
				</Card>
			</Reveal>
			<p className="hlx-footnote">
				<Icon name="info" size={ 14 } />
				<span>
					{ sprintf(
						/* translators: %s: number of days */
						__(
							'Events and notifications are kept for the retention period set in Settings (currently %s days).',
							'helix'
						),
						formatNumber( ( s && s.retention_days ) || 90 )
					) }
				</span>
			</p>
		</div>
	);
}
