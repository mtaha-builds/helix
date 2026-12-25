/**
 * Uptime page: stats, monitors, incidents, heartbeat, alerts, integrations,
 * public status summary and monitoring settings.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	Button,
	DataTable,
	Badge,
	RelativeTime,
	EmptyState,
	ErrorState,
	StatCard,
	Grid,
	Callout,
	SegmentedControl,
	Tabs,
	Icon,
	Stack,
	Skeleton,
	Sparkline,
	Modal,
	Input,
	Select,
	Toggle,
	CodeBlock,
} from '../../components';
import { useApi, request, errorMessage, formatDateTime } from '../../app';
import { useShell } from '../../app/shell';
import { setParams, useRoute } from '../../app/router';
import MonitorDrawer from './MonitorDrawer';
import Integrations from './Integrations';
import { MonitoringSettings, AlertSettings } from './Settings';
import { MonitorStatus, SOURCE, CAUSES, INTERVALS, pct, pctTone, ms, duration, sslLabel, sslTone, host } from './labels';

const TABS = [ 'monitors', 'incidents', 'heartbeat', 'alerts', 'integrations', 'status', 'settings' ];

function AddMonitor( { open, onClose, onAdded, defaultInterval } ) {
	const shell = useShell();
	const [ form, setForm ] = useState( { url: '', name: '', interval: String( defaultInterval || 5 ), keyword_mode: 'none', keyword: '' } );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		if ( open ) {
			setForm( { url: '', name: '', interval: String( defaultInterval || 5 ), keyword_mode: 'none', keyword: '' } );
			setError( '' );
		}
	}, [ open ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const set = ( k ) => ( v ) => setForm( { ...form, [ k ]: v } );
	const submit = ( e ) => {
		if ( e ) {
			e.preventDefault();
		}
		let url = form.url.trim();
		if ( url && ! /^https?:\/\//i.test( url ) ) {
			url = 'https://' + url;
		}
		setBusy( true );
		setError( '' );
		request( '/uptime/monitors', { method: 'POST', data: { ...form, url, interval: parseInt( form.interval, 10 ) } } )
			.then( ( m ) => {
				shell.toast.success(
					m && m.status === 'up'
						? __( 'Monitor added. The first check passed.', 'helix' )
						: __( 'Monitor added. The first check did not pass; it is checked again shortly.', 'helix' )
				);
				onAdded( m );
			} )
			.catch( ( err ) => setError( errorMessage( err ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Modal
			open={ open }
			onClose={ onClose }
			title={ __( 'Monitor an address', 'helix' ) }
			description={ __( 'This site requests the address on a schedule and records whether it answers. Use it for sites that are not connected to Hub.', 'helix' ) }
			footer={
				<Stack direction="row" gap={ 2 } justify="flex-end">
					<Button variant="ghost" onClick={ onClose }>
						{ __( 'Cancel', 'helix' ) }
					</Button>
					<Button variant="primary" loading={ busy } disabled={ busy || ! form.url.trim() } onClick={ submit }>
						{ __( 'Add and check now', 'helix' ) }
					</Button>
				</Stack>
			}
		>
			<form className="hlx-f-uptime__add" onSubmit={ submit }>
				<Input label={ __( 'Address', 'helix' ) } type="url" value={ form.url } onChange={ set( 'url' ) } placeholder="https://example.com/" required error={ error || undefined } />
				<Input label={ __( 'Name', 'helix' ) } value={ form.name } onChange={ set( 'name' ) } help={ __( 'Optional. Defaults to the domain.', 'helix' ) } />
				<Select label={ __( 'Check', 'helix' ) } value={ form.interval } onChange={ set( 'interval' ) } options={ INTERVALS } />
				<Select
					label={ __( 'Content check', 'helix' ) }
					value={ form.keyword_mode }
					onChange={ set( 'keyword_mode' ) }
					options={ [
						{ value: 'none', label: __( 'Status code only', 'helix' ) },
						{ value: 'present', label: __( 'Page must contain text', 'helix' ) },
						{ value: 'absent', label: __( 'Page must not contain text', 'helix' ) },
					] }
				/>
				{ form.keyword_mode !== 'none' ? <Input label={ __( 'Text', 'helix' ) } value={ form.keyword } onChange={ set( 'keyword' ) } /> : null }
				<button type="submit" hidden aria-hidden="true" tabIndex={ -1 } />
			</form>
		</Modal>
	);
}

function Onboarding( { data, onAdd, onTab, onEnableHub, busy } ) {
	const hub = data.hub || {};
	return (
		<Card className="hlx-f-uptime__onboarding">
			<EmptyState
				title={ __( 'Nothing is monitored yet', 'helix' ) }
				description={ __( 'A site cannot report its own outage, so monitoring has to run from somewhere else. Pick one or combine them.', 'helix' ) }
			/>
			<div className="hlx-f-uptime__paths">
				<div className="hlx-f-uptime__path">
					<Icon name="layers" />
					<h3>{ __( 'Hub mode', 'helix' ) }</h3>
					<p>
						{ hub.available
							? sprintf( /* translators: %d: count */ _n( 'Check the %d site connected to this hub every few minutes.', 'Check the %d sites connected to this hub every few minutes.', hub.sites, 'helix' ), hub.sites )
							: __( 'Run Helix Hub on one site and it checks every connected site from the outside.', 'helix' ) }
					</p>
					<Button variant="primary" size="sm" disabled={ ! hub.available || busy } loading={ busy } onClick={ onEnableHub }>
						{ __( 'Turn on Hub mode', 'helix' ) }
					</Button>
				</div>
				<div className="hlx-f-uptime__path">
					<Icon name="cloud" />
					<h3>{ __( 'UptimeRobot', 'helix' ) }</h3>
					<p>{ __( 'Use your own UptimeRobot account for sites without a hub. Helix shows its history and alerts in the same place.', 'helix' ) }</p>
					<Button variant="secondary" size="sm" onClick={ () => onTab( 'integrations' ) }>
						{ __( 'Connect UptimeRobot', 'helix' ) }
					</Button>
				</div>
				<div className="hlx-f-uptime__path">
					<Icon name="globe" />
					<h3>{ __( 'Any address', 'helix' ) }</h3>
					<p>{ __( 'Watch another site, an API or a landing page from this server.', 'helix' ) }</p>
					<Button variant="secondary" size="sm" icon="plus" onClick={ onAdd }>
						{ __( 'Add an address', 'helix' ) }
					</Button>
				</div>
			</div>
		</Card>
	);
}

function MonitorsTable( { data, loading, onOpen, onAdd } ) {
	const monitors = ( data && data.monitors ) || [];
	const warn = ( data && data.settings && data.settings.ssl_warn_days ) || 14;
	const columns = [
		{
			key: 'name',
			label: __( 'Site', 'helix' ),
			primary: true,
			sortable: true,
			sortValue: ( r ) => ( r.name || host( r.url ) ).toLowerCase(),
			render: ( r ) => (
				<span className="hlx-f-uptime__site">
					<span className="hlx-f-uptime__site-name">{ r.name || host( r.url ) }</span>
					<span className="hlx-f-uptime__site-url">
						<Icon name={ ( SOURCE[ r.source ] || SOURCE.url ).icon } size={ 16 } title={ ( SOURCE[ r.source ] || SOURCE.url ).label } />
						{ host( r.url ) }
					</span>
				</span>
			),
		},
		{
			key: 'status',
			label: __( 'Status', 'helix' ),
			width: '150px',
			sortable: true,
			sortValue: ( r ) => ( { down: 0, pending: 1, up: 2, paused: 3 }[ r.status ] || 1 ),
			render: ( r ) => (
				<span className="hlx-f-uptime__status-cell">
					<MonitorStatus monitor={ r } />
					{ r.status === 'down' || r.fail_streak > 0 ? <span className="hlx-f-uptime__muted">{ CAUSES[ r.last_cause ] || '' }</span> : null }
				</span>
			),
		},
		{
			key: 'u24',
			label: __( '24 h', 'helix' ),
			numeric: true,
			width: '84px',
			sortable: true,
			sortValue: ( r ) => ( r.uptime[ '24h' ].pct === null ? -1 : r.uptime[ '24h' ].pct ),
			render: ( r ) => <span className={ 'hlx-f-uptime__pct is-' + pctTone( r.uptime[ '24h' ].pct ) }>{ pct( r.uptime[ '24h' ].pct ) }</span>,
		},
		{
			key: 'u7',
			label: __( '7 d', 'helix' ),
			numeric: true,
			width: '84px',
			sortable: true,
			sortValue: ( r ) => ( r.uptime[ '7d' ].pct === null ? -1 : r.uptime[ '7d' ].pct ),
			render: ( r ) => <span className={ 'hlx-f-uptime__pct is-' + pctTone( r.uptime[ '7d' ].pct ) }>{ pct( r.uptime[ '7d' ].pct ) }</span>,
		},
		{
			key: 'u30',
			label: __( '30 d', 'helix' ),
			numeric: true,
			width: '84px',
			sortable: true,
			sortValue: ( r ) => ( r.uptime[ '30d' ].pct === null ? -1 : r.uptime[ '30d' ].pct ),
			render: ( r ) => <span className={ 'hlx-f-uptime__pct is-' + pctTone( r.uptime[ '30d' ].pct ) }>{ pct( r.uptime[ '30d' ].pct ) }</span>,
		},
		{
			key: 'u90',
			label: __( '90 d', 'helix' ),
			numeric: true,
			width: '84px',
			sortable: true,
			sortValue: ( r ) => ( r.uptime[ '90d' ].pct === null ? -1 : r.uptime[ '90d' ].pct ),
			render: ( r ) => <span className={ 'hlx-f-uptime__pct is-' + pctTone( r.uptime[ '90d' ].pct ) }>{ pct( r.uptime[ '90d' ].pct ) }</span>,
		},
		{
			key: 'ms',
			label: __( 'Response', 'helix' ),
			width: '150px',
			sortable: true,
			sortValue: ( r ) => r.last_ms || 0,
			render: ( r ) => (
				<span className="hlx-f-uptime__rt">
					{ r.spark && r.spark.length > 1 ? <Sparkline data={ r.spark } width={ 64 } height={ 20 } tone="info" /> : null }
					<span>{ ms( r.last_ms ) }</span>
				</span>
			),
		},
		{
			key: 'ssl',
			label: __( 'SSL', 'helix' ),
			width: '120px',
			sortable: true,
			sortValue: ( r ) => ( r.ssl_days === null ? 9999 : r.ssl_days ),
			render: ( r ) =>
				r.url.indexOf( 'https://' ) !== 0 ? (
					<span className="hlx-f-uptime__muted">{ __( 'No HTTPS', 'helix' ) }</span>
				) : (
					<Badge size="sm" tone={ sslTone( r.ssl_days, warn ) }>
						{ sslLabel( r.ssl_days ) }
					</Badge>
				),
		},
		{
			key: 'checked',
			label: __( 'Checked', 'helix' ),
			width: '110px',
			sortable: true,
			sortValue: ( r ) => r.last_check_at || '',
			render: ( r ) =>
				r.last_check_at ? (
					<span className="hlx-f-uptime__when">
						<RelativeTime date={ r.last_check_at } />
					</span>
				) : (
					<span className="hlx-f-uptime__muted">{ __( 'Not yet', 'helix' ) }</span>
				),
		},
	];
	return (
		<Card pad={ false } className="hlx-f-uptime__table-card">
			<div className="hlx-f-uptime__toolbar">
				<span className="hlx-f-uptime__muted">
					{ sprintf( /* translators: %d: count */ _n( '%d monitor', '%d monitors', monitors.length, 'helix' ), monitors.length ) }
				</span>
				<Button size="sm" variant="ghost" icon="plus" onClick={ onAdd }>
					{ __( 'Add an address', 'helix' ) }
				</Button>
			</div>
			<DataTable
				caption={ __( 'Monitored sites with uptime by period, response time and certificate', 'helix' ) }
				columns={ columns }
				rows={ monitors }
				loading={ loading }
				skeletonRows={ 5 }
				defaultSort={ { key: 'status', order: 'asc' } }
				onRowClick={ ( r ) => onOpen( r ) }
				rowLabel={ ( r ) => r.name || host( r.url ) }
				rowClassName={ ( r ) => ( r.status === 'down' ? 'is-down' : r.enabled ? '' : 'is-paused' ) }
				perPage={ 50 }
				maxHeight="70vh"
				empty={ <EmptyState compact title={ __( 'No monitors', 'helix' ) } description={ __( 'Add an address or turn on Hub mode.', 'helix' ) } action={ <Button onClick={ onAdd }>{ __( 'Add an address', 'helix' ) }</Button> } /> }
			/>
		</Card>
	);
}

function IncidentsTab( { monitors, onOpenMonitor } ) {
	const route = useRoute();
	const params = ( route && route.params ) || {};
	const page = Math.max( 1, parseInt( params.ipage, 10 ) || 1 );
	const state = params.istate === 'open' || params.istate === 'closed' ? params.istate : '';
	const monitor = parseInt( params.imonitor, 10 ) || 0;
	const query = { page, per_page: 25, state, monitor };
	const list = useApi( () => request( '/uptime/incidents', { query } ), [ JSON.stringify( query ) ] );
	const rows = ( list.data && list.data.items ) || [];
	const columns = [
		{
			key: 'site',
			label: __( 'Site', 'helix' ),
			primary: true,
			render: ( r ) => (
				<span className="hlx-f-uptime__site">
					<span className="hlx-f-uptime__site-name">{ r.monitor_name || host( r.monitor_url ) || __( 'Removed monitor', 'helix' ) }</span>
					{ r.source === 'robot' ? <span className="hlx-f-uptime__site-url">{ __( 'Reported by UptimeRobot', 'helix' ) }</span> : null }
				</span>
			),
		},
		{
			key: 'state',
			label: __( 'State', 'helix' ),
			width: '120px',
			render: ( r ) =>
				r.open ? (
					<Badge tone="danger" icon="x-circle" size="sm">{ __( 'Ongoing', 'helix' ) }</Badge>
				) : (
					<Badge tone="success" icon="check-circle" size="sm">{ __( 'Resolved', 'helix' ) }</Badge>
				),
		},
		{ key: 'cause', label: __( 'Cause', 'helix' ), render: ( r ) => <span title={ r.detail || undefined }>{ CAUSES[ r.cause ] || CAUSES.error }</span> },
		{ key: 'start', label: __( 'Started', 'helix' ), width: '180px', render: ( r ) => formatDateTime( r.started_at ) },
		{ key: 'end', label: __( 'Ended', 'helix' ), width: '180px', render: ( r ) => ( r.ended_at ? formatDateTime( r.ended_at ) : '—' ) },
		{ key: 'duration', label: __( 'Duration', 'helix' ), width: '130px', numeric: true, render: ( r ) => duration( r.duration_s ) },
		{
			key: 'alert',
			label: __( 'Alert', 'helix' ),
			width: '120px',
			render: ( r ) => {
				const map = { sent: __( 'Sent', 'helix' ), muted: __( 'Held (quiet hours)', 'helix' ), none: __( 'Not sent', 'helix' ), pending: __( 'Pending', 'helix' ) };
				return <span className="hlx-f-uptime__muted">{ map[ r.alert_state ] || r.alert_state }</span>;
			},
		},
	];
	const monitorOptions = [ { value: '0', label: __( 'All monitors', 'helix' ) } ].concat( ( monitors || [] ).map( ( m ) => ( { value: String( m.id ), label: m.name || host( m.url ) } ) ) );
	return (
		<Card pad={ false } className="hlx-f-uptime__table-card">
			<div className="hlx-f-uptime__toolbar">
				<SegmentedControl
					label={ __( 'Which incidents', 'helix' ) }
					size="sm"
					value={ state || 'all' }
					onChange={ ( v ) => setParams( { istate: v === 'all' ? undefined : v, ipage: undefined } ) }
					options={ [
						{ value: 'all', label: __( 'All', 'helix' ) },
						{ value: 'open', label: __( 'Ongoing', 'helix' ) },
						{ value: 'closed', label: __( 'Resolved', 'helix' ) },
					] }
				/>
				<Select hideLabel label={ __( 'Monitor', 'helix' ) } value={ String( monitor ) } onChange={ ( v ) => setParams( { imonitor: v === '0' ? undefined : v, ipage: undefined } ) } options={ monitorOptions } />
			</div>
			{ list.error && ! list.data ? (
				<ErrorState error={ list.error } onRetry={ list.refetch } compact />
			) : (
				<DataTable
					caption={ __( 'Uptime incidents, newest first', 'helix' ) }
					columns={ columns }
					rows={ rows }
					loading={ list.loading && ! list.data }
					skeletonRows={ 6 }
					onRowClick={ ( r ) => r.monitor_name && onOpenMonitor( r.monitor_id ) }
					rowLabel={ ( r ) => ( r.monitor_name || '' ) + ' ' + formatDateTime( r.started_at ) }
					page={ page }
					perPage={ 25 }
					total={ ( list.data && list.data.total ) || 0 }
					onPage={ ( p ) => setParams( { ipage: p > 1 ? String( p ) : undefined } ) }
					empty={
						<EmptyState
							compact
							illustration="success"
							title={ state || monitor ? __( 'No incidents match', 'helix' ) : __( 'No incidents recorded', 'helix' ) }
							description={ __( 'An incident starts when a site fails the set number of checks in a row and ends at the first successful check.', 'helix' ) }
						/>
					}
				/>
			) }
		</Card>
	);
}

function HeartbeatTab( { data, onTab } ) {
	const h = data.heartbeat || {};
	const tones = { ok: 'success', late: 'warning', stale: 'danger', waiting: 'neutral', off: 'neutral' };
	const labels = {
		ok: __( 'On time', 'helix' ),
		late: __( 'Running late', 'helix' ),
		stale: __( 'Stopped', 'helix' ),
		waiting: __( 'Waiting for the first beat', 'helix' ),
		off: __( 'Off', 'helix' ),
	};
	return (
		<div className="hlx-f-uptime__heartbeat">
			<Card>
				<div className="hlx-f-uptime__hb-hero">
					<span className={ 'hlx-f-uptime__pulse is-' + ( h.state || 'off' ) } aria-hidden="true" />
					<div>
						<p className="hlx-f-uptime__hb-label">{ __( 'This site was last seen', 'helix' ) }</p>
						<p className="hlx-f-uptime__hb-value">{ h.last_seen ? <RelativeTime date={ h.last_seen } /> : __( 'Not yet', 'helix' ) }</p>
						<Badge tone={ tones[ h.state ] || 'neutral' } size="sm">
							{ labels[ h.state ] || h.state }
						</Badge>
					</div>
				</div>
				<p className="hlx-f-uptime__muted">
					{ __( 'Each time WP-Cron runs (every 5 minutes), this site writes down the time. If the site or its scheduler stops, the time stops moving. It is not outside monitoring: a hub or UptimeRobot is still needed to be told while the site is down.', 'helix' ) }
				</p>
				{ h.state === 'off' ? (
					<Button size="sm" variant="secondary" onClick={ () => onTab( 'settings' ) }>
						{ __( 'Turn on in settings', 'helix' ) }
					</Button>
				) : null }
				<dl className="hlx-f-uptime__facts">
					<div>
						<dt>{ __( 'Scheduler', 'helix' ) }</dt>
						<dd>{ h.real_cron ? __( 'Server cron (DISABLE_WP_CRON is set)', 'helix' ) : __( 'WP-Cron, triggered by visits', 'helix' ) }</dd>
					</div>
					{ h.since ? (
						<div>
							<dt>{ __( 'Recording since', 'helix' ) }</dt>
							<dd>{ formatDateTime( h.since ) }</dd>
						</div>
					) : null }
					{ h.next ? (
						<div>
							<dt>{ __( 'Next beat due', 'helix' ) }</dt>
							<dd>
								<RelativeTime date={ h.next } />
							</dd>
						</div>
					) : null }
					<div>
						<dt>{ __( 'This site’s certificate', 'helix' ) }</dt>
						<dd>
							{ h.ssl_expires ? (
								<>
									<Badge size="sm" tone={ sslTone( h.ssl_days ) }>{ sslLabel( h.ssl_days ) }</Badge> <span className="hlx-f-uptime__muted">{ h.ssl_issuer }</span>
								</>
							) : data.host && data.host.local ? (
								__( 'Not checked on local sites', 'helix' )
							) : (
								h.ssl_error || __( 'Checked once a day', 'helix' )
							) }
						</dd>
					</div>
				</dl>
				{ data.host && data.host.wpcom ? (
					<Callout tone="info" title={ __( 'WordPress.com runs scheduled tasks for you', 'helix' ) }>
						{ __( 'On WordPress.com, WP-Cron is triggered by the platform, and certificates renew automatically. Gaps here are rare and usually mean a platform incident.', 'helix' ) }
					</Callout>
				) : null }
			</Card>
			<Card>
				<h3 className="hlx-f-uptime__card-title">{ __( 'Gaps of 15 minutes or more', 'helix' ) }</h3>
				{ h.gaps && h.gaps.length ? (
					<ul className="hlx-f-uptime__incident-list">
						{ h.gaps.map( ( g, i ) => (
							<li key={ i }>
								<span className="hlx-f-uptime__dot is-warn" aria-hidden="true" />
								<span className="hlx-f-uptime__incident-main">
									<strong>{ duration( g.duration_s ) }</strong>
									<span className="hlx-f-uptime__muted">
										{ formatDateTime( g.from ) } → { formatDateTime( g.to ) }
									</span>
								</span>
							</li>
						) ) }
					</ul>
				) : (
					<p className="hlx-f-uptime__muted">{ __( 'No gaps recorded.', 'helix' ) }</p>
				) }
			</Card>
		</div>
	);
}

function StatusTab( { summaryApi, onOpen } ) {
	const shell = useShell();
	const data = summaryApi.data;
	const [ busy, setBusy ] = useState( false );
	const on = !! data.settings.status_block;
	const st = data.status || { overall: 'none', items: [] };
	const toggle = ( v ) => {
		setBusy( true );
		request( '/uptime/settings', { method: 'POST', data: { status_block: v } } )
			.then( ( next ) => {
				summaryApi.setData( next );
				shell.toast.success( v ? __( 'Status summary switched on.', 'helix' ) : __( 'Status summary switched off. It no longer renders anywhere.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	const overall = {
		up: __( 'All systems operational', 'helix' ),
		partial: __( 'Some services are having problems', 'helix' ),
		down: __( 'Service disruption', 'helix' ),
		none: __( 'Status not available yet', 'helix' ),
	};
	return (
		<div className="hlx-f-uptime__status-tab">
			<Card>
				<Toggle
					label={ __( 'Allow a public status summary', 'helix' ) }
					checked={ on }
					disabled={ busy }
					onChange={ toggle }
					help={ __( 'Adds the “Status summary” block and the [helix_status] shortcode. They show only monitors you mark public, by their public label, never their address. Rendered on the server, no scripts, refreshed every 2 minutes. Switching this off removes it from every page at once.', 'helix' ) }
				/>
				{ on ? (
					<div className="hlx-f-uptime__shortcode">
						<CodeBlock code="[helix_status title=&quot;Service status&quot; bars=&quot;yes&quot;]" language="text" label={ __( 'Shortcode', 'helix' ) } />
					</div>
				) : null }
			</Card>
			<Card>
				<h3 className="hlx-f-uptime__card-title">{ __( 'Preview', 'helix' ) }</h3>
				<div className={ 'hlx-f-uptime__preview is-' + st.overall }>
					<p className="hlx-f-uptime__preview-overall">
						<span className="hlx-f-uptime__dot" aria-hidden="true" />
						{ overall[ st.overall ] }
					</p>
					{ st.items.length ? (
						<ul>
							{ st.items.map( ( it, i ) => (
								<li key={ i }>
									<span className="hlx-f-uptime__preview-name">{ it.label }</span>
									<MonitorStatus monitor={ { status: it.status === 'unknown' ? 'pending' : it.status } } />
									<span className="hlx-f-uptime__muted">{ it.uptime !== null ? sprintf( /* translators: %s: percentage */ __( '%s uptime (90 days)', 'helix' ), pct( it.uptime ) ) : '' }</span>
								</li>
							) ) }
						</ul>
					) : (
						<p className="hlx-f-uptime__muted">{ __( 'No monitor is marked public yet. Open a monitor, choose Edit, and switch on “Show on the public status summary”.', 'helix' ) }</p>
					) }
				</div>
			</Card>
			<Card pad={ false }>
				<DataTable
					caption={ __( 'Which monitors appear on the status summary', 'helix' ) }
					columns={ [
						{ key: 'name', label: __( 'Monitor', 'helix' ), primary: true, render: ( r ) => r.name || host( r.url ) },
						{ key: 'pub', label: __( 'Public', 'helix' ), width: '100px', render: ( r ) => ( r.is_public ? <Badge tone="info" size="sm">{ __( 'Shown', 'helix' ) }</Badge> : <span className="hlx-f-uptime__muted">{ __( 'Hidden', 'helix' ) }</span> ) },
						{ key: 'label', label: __( 'Public label', 'helix' ), render: ( r ) => ( r.is_public ? r.public_label || __( 'Website', 'helix' ) : '—' ) },
					] }
					rows={ data.monitors || [] }
					onRowClick={ ( r ) => onOpen( r ) }
					rowLabel={ ( r ) => r.name || host( r.url ) }
					density="compact"
					empty={ <EmptyState compact title={ __( 'No monitors yet', 'helix' ) } description={ __( 'Add monitors first.', 'helix' ) } /> }
				/>
			</Card>
		</div>
	);
}

export default function UptimePage() {
	const shell = useShell();
	const route = useRoute();
	const params = ( route && route.params ) || {};
	const tab = TABS.indexOf( params.tab ) >= 0 ? params.tab : 'monitors';
	const openId = parseInt( params.monitor, 10 ) || 0;
	const [ adding, setAdding ] = useState( false );
	const [ busy, setBusy ] = useState( '' );
	const summaryApi = useApi( () => request( '/uptime/summary' ), [] );
	const data = summaryApi.data;

	useEffect( () => {
		shell.setPageTitle( __( 'Uptime', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Light auto-refresh while the page is visible (monitors change every minute).
	useEffect( () => {
		const t = window.setInterval( () => {
			if ( document.visibilityState === 'visible' ) {
				summaryApi.refetch();
			}
		}, 60000 );
		return () => window.clearInterval( t );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const goTab = ( id ) => setParams( { tab: id === 'monitors' ? undefined : id } );
	const openMonitor = ( m ) => setParams( { monitor: String( typeof m === 'object' ? m.id : m ) }, { replace: false } );
	const monitors = ( data && data.monitors ) || [];
	const current = monitors.find( ( m ) => m.id === openId );
	const counts = ( data && data.counts ) || {};

	const sync = () => {
		setBusy( 'sync' );
		request( '/uptime/sync', { method: 'POST', data: {} } )
			.then( ( res ) => {
				const parts = [];
				if ( res.hub ) {
					parts.push( sprintf( /* translators: %d: count */ _n( '%d hub site', '%d hub sites', res.hub.total, 'helix' ), res.hub.total ) );
				}
				if ( res.robot ) {
					parts.push( res.robot.error ? res.robot.error : sprintf( /* translators: %d: count */ _n( '%d UptimeRobot monitor', '%d UptimeRobot monitors', res.robot.monitors, 'helix' ), res.robot.monitors ) );
				}
				shell.toast.success( parts.length ? sprintf( /* translators: %s: list */ __( 'Refreshed: %s.', 'helix' ), parts.join( ', ' ) ) : __( 'Nothing to refresh: Hub mode and UptimeRobot are off.', 'helix' ) );
				summaryApi.refetch();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	const enableHub = () => {
		setBusy( 'hub' );
		request( '/uptime/settings', { method: 'POST', data: { hub_monitoring: true } } )
			.then( ( next ) => {
				summaryApi.setData( next );
				shell.toast.success( __( 'Hub mode is on. Connected sites are checked from now on.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	if ( summaryApi.error && ! data ) {
		return (
			<div className="hlx-f-uptime">
				<PageHeader title={ __( 'Uptime', 'helix' ) } icon="pulse" />
				<Card>
					<ErrorState error={ summaryApi.error } onRetry={ summaryApi.refetch } />
				</Card>
			</div>
		);
	}

	const empty = data && ! monitors.length;
	const hb = ( data && data.heartbeat ) || {};
	const tabs = [
		{ id: 'monitors', label: __( 'Monitors', 'helix' ), icon: 'pulse', count: monitors.length || undefined },
		{ id: 'incidents', label: __( 'Incidents', 'helix' ), icon: 'history', count: data && data.open ? data.open : undefined },
		{ id: 'heartbeat', label: __( 'Heartbeat', 'helix' ), icon: 'heart' },
		{ id: 'alerts', label: __( 'Alerts', 'helix' ), icon: 'bell' },
		{ id: 'integrations', label: __( 'Integrations', 'helix' ), icon: 'plug' },
		{ id: 'status', label: __( 'Status summary', 'helix' ), icon: 'globe' },
		{ id: 'settings', label: __( 'Settings', 'helix' ), icon: 'settings' },
	];

	let body = null;
	if ( ! data ) {
		body = (
			<Card>
				<Skeleton lines={ 6 } />
			</Card>
		);
	} else if ( tab === 'monitors' ) {
		body = empty ? (
			<Onboarding data={ data } onAdd={ () => setAdding( true ) } onTab={ goTab } onEnableHub={ enableHub } busy={ busy === 'hub' } />
		) : (
			<MonitorsTable data={ data } loading={ false } onOpen={ openMonitor } onAdd={ () => setAdding( true ) } />
		);
	} else if ( tab === 'incidents' ) {
		body = <IncidentsTab monitors={ monitors } onOpenMonitor={ openMonitor } />;
	} else if ( tab === 'heartbeat' ) {
		body = <HeartbeatTab data={ data } onTab={ goTab } />;
	} else if ( tab === 'alerts' ) {
		body = (
			<Card>
				<AlertSettings summaryApi={ summaryApi } onOpenIntegrations={ () => goTab( 'integrations' ) } />
			</Card>
		);
	} else if ( tab === 'integrations' ) {
		body = <Integrations summaryApi={ summaryApi } />;
	} else if ( tab === 'status' ) {
		body = <StatusTab summaryApi={ summaryApi } onOpen={ openMonitor } />;
	} else {
		body = (
			<Card>
				<MonitoringSettings summaryApi={ summaryApi } />
			</Card>
		);
	}

	return (
		<div className="hlx-f-uptime">
			<PageHeader
				title={ __( 'Uptime', 'helix' ) }
				icon="pulse"
				description={ __( 'Outages, response times and certificates, measured from outside each site: by this site as a Helix hub, or by your UptimeRobot account.', 'helix' ) }
				actions={
					<Stack direction="row" gap={ 2 } align="center">
						<Button variant="secondary" icon="refresh" loading={ busy === 'sync' } disabled={ !! busy || ! data } onClick={ sync }>
							{ __( 'Refresh', 'helix' ) }
						</Button>
						<Button variant="primary" icon="plus" disabled={ ! data } onClick={ () => setAdding( true ) }>
							{ __( 'Add monitor', 'helix' ) }
						</Button>
					</Stack>
				}
			/>

			{ data && data.host && data.host.wpcom ? (
				<Callout tone="info" title={ __( 'WordPress.com already watches this site', 'helix' ) }>
					{ __( 'Jetpack Monitor (Jetpack > Settings > Security > Downtime monitoring) checks this site every 5 minutes and emails you when it goes down. Use Helix here to watch your other sites as a hub, keep incident history, and send alerts to Slack, Teams, Discord or SMS.', 'helix' ) }
				</Callout>
			) : null }
			{ data && data.host && data.host.local ? (
				<Callout tone="neutral" title={ __( 'This is a local site', 'helix' ) }>
					{ __( 'Checks from this site work, but outside services such as UptimeRobot cannot reach a local address.', 'helix' ) }
				</Callout>
			) : null }

			<Grid min="170px" gap={ 3 } className="hlx-f-uptime__stats">
				<StatCard label={ __( 'Down now', 'helix' ) } value={ data ? counts.down || 0 : null } icon="x-circle" tone={ counts.down ? 'danger' : 'neutral' } loading={ ! data } onClick={ () => goTab( 'monitors' ) } />
				<StatCard label={ __( 'Up', 'helix' ) } value={ data ? counts.up || 0 : null } icon="check-circle" tone="success" loading={ ! data } hint={ counts.paused ? sprintf( /* translators: %d: count */ __( '%d paused', 'helix' ), counts.paused ) : undefined } />
				<StatCard
					label={ __( 'Average uptime, 30 days', 'helix' ) }
					value={ data && data.avg_30d !== null ? Number( data.avg_30d.toFixed( 2 ) ) : null }
					suffix={ data && data.avg_30d !== null ? '%' : undefined }
					icon="activity"
					tone={ data ? pctTone( data.avg_30d ) : 'neutral' }
					loading={ ! data }
					hint={ data && data.avg_30d === null ? __( 'No data yet', 'helix' ) : undefined }
				/>
				<StatCard label={ __( 'Ongoing incidents', 'helix' ) } value={ data ? data.open : null } icon="alert-triangle" tone={ data && data.open ? 'danger' : 'neutral' } loading={ ! data } onClick={ () => setParams( { tab: 'incidents', istate: 'open' } ) } />
				<StatCard
					label={ __( 'This site last seen', 'helix' ) }
					value={ hb.last_seen ? <RelativeTime date={ hb.last_seen } /> : '—' }
					icon="heart"
					tone={ hb.state === 'stale' ? 'danger' : hb.state === 'late' ? 'warning' : 'neutral' }
					loading={ ! data }
					hint={ hb.state === 'off' ? __( 'Heartbeat off', 'helix' ) : hb.last_seen ? __( 'Scheduled tasks heartbeat', 'helix' ) : __( 'Waiting for the first beat', 'helix' ) }
					onClick={ () => goTab( 'heartbeat' ) }
				/>
			</Grid>

			{ data ? (
				<div className="hlx-f-uptime__meta">
					<span>
						{ data.last_tick ? (
							<>
								{ __( 'Last monitoring run', 'helix' ) } <RelativeTime date={ data.last_tick } />
							</>
						) : data.next_tick ? (
							__( 'Monitoring starts with the next scheduled run.', 'helix' )
						) : (
							__( 'Monitoring is idle until a monitor is added or Hub mode is on.', 'helix' )
						) }
					</span>
					{ data.settings.quiet_enabled ? (
						<span>
							<Icon name="moon" size={ 16 } />{ ' ' }
							{ data.quiet_now
								? __( 'Quiet hours now: alerts are held.', 'helix' )
								: sprintf( /* translators: 1: start, 2: end */ __( 'Quiet hours %1$s–%2$s', 'helix' ), data.settings.quiet_start, data.settings.quiet_end ) }
						</span>
					) : null }
					<span className="hlx-f-uptime__disclosure">
						<Icon name="globe" size={ 16 } />
						{ sprintf( /* translators: %s: user agent */ __( 'Checks are GET requests from this server as “%s”, with a cache-busting query so the origin is tested, not a cached copy.', 'helix' ), data.user_agent ) }
					</span>
				</div>
			) : (
				<Skeleton width="60%" height={ 14 } />
			) }

			<Tabs label={ __( 'Uptime sections', 'helix' ) } tabs={ tabs } selected={ tab } onSelect={ goTab } className="hlx-f-uptime__tabs">
				{ body }
			</Tabs>

			<MonitorDrawer id={ openId } monitor={ current } onClose={ () => setParams( { monitor: undefined } ) } onChanged={ summaryApi.refetch } />
			<AddMonitor
				open={ adding }
				onClose={ () => setAdding( false ) }
				defaultInterval={ data && data.settings.default_interval }
				onAdded={ ( m ) => {
					setAdding( false );
					summaryApi.refetch();
					if ( m && m.id ) {
						openMonitor( m );
					}
				} }
			/>
		</div>
	);
}
