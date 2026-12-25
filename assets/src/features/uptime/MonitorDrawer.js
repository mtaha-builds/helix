/**
 * Monitor detail drawer: uptime windows, response-time chart, certificate,
 * recent checks, incidents and the monitor's own settings.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Drawer,
	Button,
	Badge,
	SegmentedControl,
	TrendChart,
	Skeleton,
	ErrorState,
	EmptyState,
	RelativeTime,
	Input,
	Select,
	Toggle,
	Stack,
	Callout,
	Icon,
	Sparkline,
} from '../../components';
import { useApi, request, errorMessage, formatDateTime } from '../../app';
import { useShell } from '../../app/shell';
import Kb from './Kb';
import { MonitorStatus, SOURCE, CAUSES, CAUSE_KB, RANGES, INTERVALS, pct, pctTone, ms, duration, sslLabel, sslTone, host } from './labels';

function niceMax( v ) {
	if ( ! v || v <= 0 ) {
		return 1000;
	}
	const steps = [ 250, 500, 1000, 2000, 3000, 5000, 10000, 20000, 30000 ];
	for ( let i = 0; i < steps.length; i++ ) {
		if ( v * 1.15 <= steps[ i ] ) {
			return steps[ i ];
		}
	}
	return Math.ceil( v / 10000 ) * 10000;
}

function chartLabel( iso, range ) {
	const d = new Date( iso );
	if ( range === '24h' || range === '7d' ) {
		return d.toLocaleString( undefined, range === '24h' ? { hour: '2-digit', minute: '2-digit' } : { weekday: 'short', hour: '2-digit' } );
	}
	return d.toLocaleDateString( undefined, { month: 'short', day: 'numeric' } );
}

function Windows( { uptime, robot } ) {
	return (
		<div className="hlx-f-uptime__windows" role="list" aria-label={ __( 'Uptime by period', 'helix' ) }>
			{ [ '24h', '7d', '30d', '90d' ].map( ( k ) => {
				const u = ( uptime && uptime[ k ] ) || {};
				return (
					<div key={ k } className={ 'hlx-f-uptime__window is-' + pctTone( u.pct ) } role="listitem">
						<span className="hlx-f-uptime__window-label">{ RANGES.find( ( r ) => r.value === k ).label }</span>
						<span className="hlx-f-uptime__window-value">{ pct( u.pct ) }</span>
						<span className="hlx-f-uptime__window-hint">
							{ robot
								? __( 'from UptimeRobot', 'helix' )
								: u.down_s
								? sprintf( /* translators: %s: duration */ __( '%s down', 'helix' ), duration( u.down_s ) )
								: u.partial && u.pct !== null
								? __( 'since monitoring began', 'helix' )
								: __( 'no downtime', 'helix' ) }
						</span>
					</div>
				);
			} ) }
		</div>
	);
}

function EditForm( { monitor, onSaved } ) {
	const shell = useShell();
	const robot = monitor.source === 'robot';
	const [ draft, setDraft ] = useState( {
		name: monitor.name,
		interval: String( monitor.interval ),
		keyword_mode: monitor.keyword_mode || 'none',
		keyword: monitor.keyword || '',
		is_public: !! monitor.is_public,
		public_label: monitor.public_label || '',
	} );
	const [ saving, setSaving ] = useState( false );
	const set = ( k ) => ( v ) => setDraft( { ...draft, [ k ]: v } );
	const save = () => {
		setSaving( true );
		const data = robot
			? { is_public: draft.is_public, public_label: draft.public_label }
			: { ...draft, interval: parseInt( draft.interval, 10 ) };
		request( '/uptime/monitors/' + monitor.id, { method: 'POST', data } )
			.then( ( next ) => {
				shell.toast.success( __( 'Monitor saved.', 'helix' ) );
				onSaved( next );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSaving( false ) );
	};
	return (
		<div className="hlx-f-uptime__edit">
			{ ! robot ? (
				<>
					<Input label={ __( 'Name', 'helix' ) } value={ draft.name } onChange={ set( 'name' ) } />
					<Select label={ __( 'Check', 'helix' ) } value={ draft.interval } onChange={ set( 'interval' ) } options={ INTERVALS } />
					<Select
						label={ __( 'Content check', 'helix' ) }
						value={ draft.keyword_mode }
						onChange={ set( 'keyword_mode' ) }
						options={ [
							{ value: 'none', label: __( 'Status code only', 'helix' ) },
							{ value: 'present', label: __( 'Page must contain text', 'helix' ) },
							{ value: 'absent', label: __( 'Page must not contain text', 'helix' ) },
						] }
						help={ __( 'Catches blank pages and database errors that still answer 200.', 'helix' ) }
					/>
					{ draft.keyword_mode !== 'none' ? (
						<Input
							label={ __( 'Text', 'helix' ) }
							value={ draft.keyword }
							onChange={ set( 'keyword' ) }
							help={ __( 'Not case sensitive. Matched against the page HTML (first 512 KB).', 'helix' ) }
						/>
					) : null }
				</>
			) : (
				<Callout tone="info" title={ __( 'Managed in UptimeRobot', 'helix' ) }>
					{ __( 'Interval, address and alert contacts for this monitor are set in your UptimeRobot account.', 'helix' ) }
				</Callout>
			) }
			<Toggle
				label={ __( 'Show on the public status summary', 'helix' ) }
				checked={ draft.is_public }
				onChange={ set( 'is_public' ) }
				help={ __( 'Only the label below and the status are shown, never the address.', 'helix' ) }
			/>
			{ draft.is_public ? <Input label={ __( 'Public label', 'helix' ) } value={ draft.public_label } onChange={ set( 'public_label' ) } placeholder={ __( 'Website', 'helix' ) } /> : null }
			<Stack direction="row" justify="flex-end">
				<Button variant="primary" loading={ saving } disabled={ saving } onClick={ save }>
					{ __( 'Save monitor', 'helix' ) }
				</Button>
			</Stack>
		</div>
	);
}

function Body( { id, onChanged, onClose } ) {
	const shell = useShell();
	const [ range, setRange ] = useState( '24h' );
	const [ busy, setBusy ] = useState( '' );
	const [ editing, setEditing ] = useState( false );
	const [ showKb, setShowKb ] = useState( false );
	const api = useApi( () => request( '/uptime/monitors/' + id, { query: { range } } ), [ id, range ] );
	const m = api.data;

	useEffect( () => {
		setEditing( false );
	}, [ id ] );

	if ( api.error && ! m ) {
		return <ErrorState error={ api.error } onRetry={ api.refetch } compact />;
	}
	if ( ! m ) {
		return (
			<div className="hlx-f-uptime__drawer-skeleton">
				<Skeleton height={ 72 } />
				<Skeleton height={ 220 } />
				<Skeleton lines={ 5 } />
			</div>
		);
	}

	const robot = m.source === 'robot';
	const act = ( what, fn, msg ) => {
		setBusy( what );
		return fn()
			.then( ( res ) => {
				if ( msg ) {
					shell.toast.success( typeof msg === 'function' ? msg( res ) : msg );
				}
				api.refetch();
				onChanged();
				return res;
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};
	const checkNow = () =>
		act(
			'check',
			() => request( '/uptime/monitors/' + m.id + '/check', { method: 'POST', data: {} } ),
			( res ) =>
				res && res.status === 'down'
					? __( 'Check failed: the site looks down.', 'helix' )
					: res && res.fail_streak > 0
					? __( 'Check failed. It will be checked again before an alert goes out.', 'helix' )
					: __( 'Check passed.', 'helix' )
		);
	const togglePause = () =>
		act(
			'pause',
			() => request( '/uptime/monitors/' + m.id, { method: 'POST', data: { enabled: ! m.enabled } } ),
			m.enabled ? __( 'Monitor paused.', 'helix' ) : __( 'Monitor resumed.', 'helix' )
		);
	const remove = async () => {
		const ok = await shell.confirm( {
			title: __( 'Delete this monitor?', 'helix' ),
			message: __( 'Its checks, incidents and uptime history are deleted too.', 'helix' ),
			confirmLabel: __( 'Delete monitor', 'helix' ),
			danger: true,
		} );
		if ( ok ) {
			act( 'delete', () => request( '/uptime/monitors/' + m.id, { method: 'DELETE' } ), __( 'Monitor deleted.', 'helix' ) ).then( onClose );
		}
	};

	const series = ( m.series || [] ).filter( ( p ) => p.avg_ms !== null );
	const chart = robot
		? ( m.robot_spark || [] ).map( ( v, i ) => ( { label: String( i + 1 ), value: v } ) )
		: series.map( ( p ) => ( { label: chartLabel( p.at, range ), value: p.avg_ms, date: p.at } ) );
	const peak = chart.reduce( ( a, p ) => Math.max( a, p.value ), 0 );
	const top = niceMax( peak );
	const causeKb = CAUSE_KB[ m.last_cause ];

	return (
		<div className="hlx-f-uptime__drawer-body">
			<div className="hlx-f-uptime__drawer-head">
				<MonitorStatus monitor={ m } size="md" />
				<span className="hlx-f-uptime__muted">
					<Icon name={ ( SOURCE[ m.source ] || SOURCE.url ).icon } size={ 16 } /> { ( SOURCE[ m.source ] || SOURCE.url ).label }
					{ m.last_check_at ? (
						<>
							{ ' · ' }
							{ __( 'Checked', 'helix' ) } <RelativeTime date={ m.last_check_at } />
						</>
					) : null }
				</span>
				<Stack direction="row" gap={ 2 } wrap className="hlx-f-uptime__drawer-actions">
					<Button size="sm" variant="secondary" icon="refresh" loading={ busy === 'check' } disabled={ !! busy || ! m.enabled } onClick={ checkNow }>
						{ robot ? __( 'Read from UptimeRobot', 'helix' ) : __( 'Check now', 'helix' ) }
					</Button>
					{ ! robot ? (
						<Button size="sm" variant="ghost" icon={ m.enabled ? 'pause' : 'play' } loading={ busy === 'pause' } disabled={ !! busy } onClick={ togglePause }>
							{ m.enabled ? __( 'Pause', 'helix' ) : __( 'Resume', 'helix' ) }
						</Button>
					) : null }
					<Button size="sm" variant="ghost" icon="pencil" onClick={ () => setEditing( ! editing ) } aria-expanded={ editing }>
						{ __( 'Edit', 'helix' ) }
					</Button>
					{ m.source === 'url' ? (
						<Button size="sm" variant="ghost" icon="trash" loading={ busy === 'delete' } disabled={ !! busy } onClick={ remove }>
							{ __( 'Delete', 'helix' ) }
						</Button>
					) : null }
				</Stack>
			</div>

			{ m.paused_reason === 'hub_off' ? (
				<Callout tone="neutral" title={ __( 'Hub mode is off', 'helix' ) }>
					{ __( 'Hub sites are not checked while Hub mode is off. Turn it on in Uptime > Settings. History is kept.', 'helix' ) }
				</Callout>
			) : null }

			{ editing ? (
				<EditForm
					monitor={ m }
					onSaved={ () => {
						setEditing( false );
						api.refetch();
						onChanged();
					} }
				/>
			) : null }

			{ m.status === 'down' || m.fail_streak > 0 ? (
				<Callout
					tone={ m.status === 'down' ? 'danger' : 'warning' }
					title={ CAUSES[ m.last_cause ] || CAUSES.error }
					action={
						causeKb ? (
							<Button size="sm" variant="ghost" icon={ showKb ? 'chevron-up' : 'chevron-down' } aria-expanded={ showKb } onClick={ () => setShowKb( ! showKb ) }>
								{ showKb ? __( 'Hide fix guide', 'helix' ) : __( 'How to fix', 'helix' ) }
							</Button>
						) : null
					}
				>
					{ m.last_error || __( 'The last check failed.', 'helix' ) }
					{ showKb && causeKb ? <Kb code={ causeKb } /> : null }
				</Callout>
			) : null }

			<Windows uptime={ m.uptime } robot={ robot } />

			<section className="hlx-f-uptime__panel" aria-labelledby={ 'hlx-up-rt-' + m.id }>
				<div className="hlx-f-uptime__panel-head">
					<h3 id={ 'hlx-up-rt-' + m.id }>{ __( 'Response time', 'helix' ) }</h3>
					{ ! robot ? (
						<SegmentedControl label={ __( 'Period', 'helix' ) } size="sm" value={ range } onChange={ setRange } options={ RANGES } />
					) : null }
				</div>
				{ chart.length >= 2 ? (
					<TrendChart
						data={ chart }
						min={ 0 }
						max={ top }
						yTicks={ [ 0, top / 4, top / 2, ( 3 * top ) / 4, top ] }
						valueLabel={ __( 'Average response', 'helix' ) }
						xLabel={ robot ? __( 'Check', 'helix' ) : __( 'Time', 'helix' ) }
						caption={ robot ? __( 'Latest response times reported by UptimeRobot', 'helix' ) : __( 'Average response time of successful checks', 'helix' ) }
						formatValue={ ( v ) => ms( v ) }
						tone="info"
						height={ 200 }
					/>
				) : (
					<EmptyState compact title={ __( 'Not enough checks yet', 'helix' ) } description={ __( 'The chart appears after a few successful checks.', 'helix' ) } />
				) }
				<p className="hlx-f-uptime__muted">
					{ m.avg_24h
						? sprintf( /* translators: %s: duration */ __( 'Average over 24 hours: %s, measured from this server. Network distance is included, so treat it as an estimate.', 'helix' ), ms( m.avg_24h ) )
						: __( 'Measured from this server; network distance is included.', 'helix' ) }
				</p>
			</section>

			<section className="hlx-f-uptime__panel">
				<h3>{ __( 'Certificate and domain', 'helix' ) }</h3>
				<dl className="hlx-f-uptime__facts">
					<div>
						<dt>{ __( 'SSL certificate', 'helix' ) }</dt>
						<dd>
							{ m.url.indexOf( 'https://' ) !== 0 ? (
								<Badge tone="warning" size="sm">{ __( 'Not HTTPS', 'helix' ) }</Badge>
							) : (
								<Badge tone={ sslTone( m.ssl_days ) } size="sm">
									{ sslLabel( m.ssl_days ) }
								</Badge>
							) }
							{ m.ssl_expires_at ? <span className="hlx-f-uptime__muted"> { formatDateTime( m.ssl_expires_at ) }</span> : null }
						</dd>
					</div>
					{ m.ssl_issuer ? (
						<div>
							<dt>{ __( 'Issued by', 'helix' ) }</dt>
							<dd>{ m.ssl_issuer }</dd>
						</div>
					) : null }
					{ m.ssl_error ? (
						<div>
							<dt>{ __( 'Certificate note', 'helix' ) }</dt>
							<dd>{ m.ssl_error === 'name_mismatch' ? __( 'The certificate does not list this domain.', 'helix' ) : m.ssl_error }</dd>
						</div>
					) : null }
					{ m.source === 'hub' ? (
						<div>
							<dt>{ __( 'Site’s own heartbeat', 'helix' ) }</dt>
							<dd>
								{ m.child_heartbeat ? (
									<>
										{ __( 'Last seen', 'helix' ) } <RelativeTime date={ m.child_heartbeat } />
										<span className="hlx-f-uptime__muted"> { __( '(as of the last Hub refresh)', 'helix' ) }</span>
									</>
								) : (
									<span className="hlx-f-uptime__muted">{ __( 'Not reported by this site yet', 'helix' ) }</span>
								) }
							</dd>
						</div>
					) : null }
					{ ! robot ? (
						<div>
							<dt>{ __( 'Domain', 'helix' ) }</dt>
							<dd>
								{ m.dns_ok ? (
									<Badge tone="success" icon="check-circle" size="sm">{ __( 'Resolves', 'helix' ) }</Badge>
								) : (
									<Badge tone="danger" icon="x-circle" size="sm">{ __( 'Does not resolve', 'helix' ) }</Badge>
								) }{ ' ' }
								<span className="hlx-f-uptime__muted">{ host( m.url ) }</span>
							</dd>
						</div>
					) : null }
					<div>
						<dt>{ __( 'Content check', 'helix' ) }</dt>
						<dd>
							{ m.keyword_mode === 'present'
								? sprintf( /* translators: %s: text */ __( 'Must contain “%s”', 'helix' ), m.keyword )
								: m.keyword_mode === 'absent'
								? sprintf( /* translators: %s: text */ __( 'Must not contain “%s”', 'helix' ), m.keyword )
								: __( 'Status code only', 'helix' ) }
						</dd>
					</div>
				</dl>
			</section>

			{ ! robot && m.checks && m.checks.length ? (
				<section className="hlx-f-uptime__panel">
					<h3>{ __( 'Latest checks', 'helix' ) }</h3>
					<div className="hlx-f-uptime__beads" role="img" aria-label={ sprintf( /* translators: 1: passed, 2: total */ __( '%1$d of the last %2$d checks passed', 'helix' ), m.checks.filter( ( c ) => c.ok ).length, m.checks.length ) }>
						{ m.checks
							.slice()
							.reverse()
							.map( ( c, i ) => (
								<span key={ i } className={ 'hlx-f-uptime__bead ' + ( c.ok ? ( c.cause === 'blocked' ? 'is-warn' : 'is-ok' ) : 'is-bad' ) } title={ formatDateTime( c.at ) + ' · ' + ( c.code ? 'HTTP ' + c.code : CAUSES[ c.cause ] || c.cause ) + ( c.ms ? ' · ' + ms( c.ms ) : '' ) } />
							) ) }
					</div>
					{ m.spark && m.spark.length > 1 ? <Sparkline data={ m.spark } width={ 200 } height={ 28 } tone="info" label={ __( 'Hourly average response time, last 24 hours', 'helix' ) } /> : null }
				</section>
			) : null }

			<section className="hlx-f-uptime__panel">
				<h3>{ __( 'Recent incidents', 'helix' ) }</h3>
				{ m.incidents && m.incidents.length ? (
					<ul className="hlx-f-uptime__incident-list">
						{ m.incidents.map( ( i ) => (
							<li key={ i.id }>
								<span className={ 'hlx-f-uptime__dot ' + ( i.open ? 'is-bad' : 'is-ok' ) } aria-hidden="true" />
								<span className="hlx-f-uptime__incident-main">
									<strong>{ CAUSES[ i.cause ] || CAUSES.error }</strong>
									<span className="hlx-f-uptime__muted">
										{ formatDateTime( i.started_at ) } · { i.open ? __( 'ongoing', 'helix' ) : duration( i.duration_s ) }
									</span>
								</span>
							</li>
						) ) }
					</ul>
				) : (
					<p className="hlx-f-uptime__muted">{ __( 'No incidents recorded for this monitor.', 'helix' ) }</p>
				) }
			</section>
		</div>
	);
}

export default function MonitorDrawer( { id, monitor, onClose, onChanged } ) {
	return (
		<Drawer
			open={ !! id }
			onClose={ onClose }
			width={ 600 }
			title={ monitor ? monitor.name || host( monitor.url ) : __( 'Monitor', 'helix' ) }
			subtitle={ monitor ? monitor.url : undefined }
			className="hlx-f-uptime hlx-f-uptime__drawer"
		>
			{ id ? <Body id={ id } onChanged={ onChanged } onClose={ onClose } /> : null }
		</Drawer>
	);
}
