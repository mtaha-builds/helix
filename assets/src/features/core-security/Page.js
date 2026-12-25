/**
 * Security Audit: security + files categories.
 *
 * Posture header (score from the open security/files issues with the contract
 * weights), findings grouped by theme (configuration, exposure, users,
 * integrity, malware indicators, headers) from the latest check results, a
 * security-headers table with impact, exposure test results, an administrator
 * summary (logins only, never e-mail addresses), a core-integrity summary and
 * the category issue table. Malware results are indicators, never proof.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Card,
	CardHeader,
	CheckStatusIcon,
	CountUp,
	HealthRing,
	Icon,
	IssueTable,
	PageHeader,
	RelativeTime,
	Reveal,
	Section,
	Skeleton,
	Table,
	Tabs,
	ErrorState,
} from '../../components';
import { api, useApi, formatNumber, humanize } from '../../app';
import { CHECK_STATUSES } from '../../app/labels';
import {
	useLatestResults,
	worstStatus,
	isProblem,
	postureFromIssues,
	asArray,
	num,
	shortUrl,
} from '../core-shared/data';
import {
	AuditNotice,
	CheckList,
	NoData,
	NotScanned,
	useAuditScan,
} from '../core-shared/components';
import './style.scss';

const GROUPS = [
	{
		id: 'configuration',
		label: __( 'Configuration', 'helix' ),
		icon: 'sliders',
		checks: [
			[ 'security', 'https' ],
			[ 'security', 'ssl_certificate' ],
			[ 'security', 'debug_display' ],
			[ 'security', 'file_editor' ],
			[ 'security', 'registration' ],
			[ 'security', 'application_passwords' ],
			[ 'security', 'login_protection' ],
			[ 'security', 'db_prefix' ],
			[ 'files', 'permissions' ],
		],
	},
	{
		id: 'exposure',
		label: __( 'Exposure', 'helix' ),
		icon: 'globe',
		checks: [
			[ 'security', 'xmlrpc' ],
			[ 'security', 'rest_users' ],
			[ 'security', 'author_enumeration' ],
			[ 'security', 'directory_listing' ],
			[ 'files', 'sensitive_files' ],
		],
	},
	{
		id: 'users',
		label: __( 'Users', 'helix' ),
		icon: 'user',
		checks: [
			[ 'security', 'administrators' ],
			[ 'security', 'admin_username' ],
			[ 'security', 'privileges' ],
			[ 'security', 'duplicate_accounts' ],
			[ 'security', 'registration_bursts' ],
			[ 'security', 'admin_last_login' ],
		],
	},
	{
		id: 'integrity',
		label: __( 'Integrity', 'helix' ),
		icon: 'shield-check',
		checks: [
			[ 'files', 'core_integrity' ],
			[ 'files', 'core_unexpected' ],
			[ 'files', 'critical_files' ],
		],
	},
	{
		id: 'malware',
		label: __( 'Malware indicators', 'helix' ),
		icon: 'search',
		checks: [
			[ 'security', 'uploads_executables' ],
			[ 'security', 'code_patterns' ],
		],
	},
	{
		id: 'headers',
		label: __( 'Headers', 'helix' ),
		icon: 'layers',
		checks: [ [ 'security', 'security_headers' ] ],
	},
];

const KNOWN = new Set(
	GROUPS.reduce(
		( all, g ) => all.concat( g.checks.map( ( c ) => c.join( ':' ) ) ),
		[]
	)
);

const HEADER_INFO = {
	'Strict-Transport-Security': {
		impact: 'medium',
		text: __(
			'Tells browsers to use HTTPS only, which blocks downgrade and cookie-stealing attacks on return visits.',
			'helix'
		),
	},
	'X-Content-Type-Options': {
		impact: 'low',
		text: __(
			'Stops browsers from guessing file types, so an uploaded file cannot be run as a script.',
			'helix'
		),
	},
	'X-Frame-Options': {
		impact: 'medium',
		text: __(
			'Stops other sites from showing your pages in a frame (clickjacking). CSP frame-ancestors does the same.',
			'helix'
		),
	},
	'Content-Security-Policy': {
		impact: 'medium',
		text: __(
			'Limits where scripts, styles and frames may load from, which reduces the damage of an XSS bug.',
			'helix'
		),
	},
	'Referrer-Policy': {
		impact: 'low',
		text: __(
			'Controls how much of the page address is sent to other sites when visitors follow a link.',
			'helix'
		),
	},
	'Permissions-Policy': {
		impact: 'low',
		text: __(
			'Switches off browser features the site does not use (camera, microphone, location…).',
			'helix'
		),
	},
	'Server / X-Powered-By': {
		impact: 'info',
		text: __(
			'Reveals the server and PHP versions, which helps attackers pick known exploits.',
			'helix'
		),
	},
};

const IMPACT = {
	high: {
		label: __( 'High impact', 'helix' ),
		tone: 'orange',
		icon: 'sev-high',
	},
	medium: {
		label: __( 'Medium impact', 'helix' ),
		tone: 'warning',
		icon: 'sev-medium',
	},
	low: {
		label: __( 'Low impact', 'helix' ),
		tone: 'info',
		icon: 'sev-low',
	},
	info: {
		label: __( 'Informational', 'helix' ),
		tone: 'neutral',
		icon: 'sev-info',
	},
};

const HEADER_STATE = {
	ok: {
		label: __( 'Present', 'helix' ),
		tone: 'success',
		icon: 'check-circle',
	},
	missing: {
		label: __( 'Missing', 'helix' ),
		tone: 'warning',
		icon: 'alert-triangle',
	},
	weak: {
		label: __( 'Weak', 'helix' ),
		tone: 'orange',
		icon: 'alert-circle',
	},
	na: {
		label: __( 'Not applicable', 'helix' ),
		tone: 'neutral',
		icon: 'minus-circle',
	},
};

const PROBE_LABELS = {
	debug_log: __( 'Debug log', 'helix' ),
	env: __( 'Environment file (.env)', 'helix' ),
	git: __( 'Git repository', 'helix' ),
	wp_config_bak: __( 'wp-config.php backup (.bak)', 'helix' ),
	wp_config_tilde: __( 'wp-config.php editor backup (~)', 'helix' ),
	wp_config_old: __( 'wp-config.php backup (.old)', 'helix' ),
	wp_config_save: __( 'wp-config.php backup (.save)', 'helix' ),
	wp_config_orig: __( 'wp-config.php backup (.orig)', 'helix' ),
	wp_config_src: __( 'wp-config.php source', 'helix' ),
	readme: __( 'readme.html (reveals WordPress)', 'helix' ),
	install: __( 'Installer (install.php)', 'helix' ),
};

function Probe( { tone, icon, children } ) {
	return (
		<Badge tone={ tone } icon={ icon } size="sm">
			{ children }
		</Badge>
	);
}

function exposureRows( res ) {
	const rows = [];
	const fromCheck = ( module, check, label ) => {
		const r = res.get( module, check );
		if ( ! r ) {
			return;
		}
		const d = res.data( module, check );
		const probes = d.probe ? [ d.probe ] : asArray( d.probes );
		const exposedPaths = asArray( d.exposed );
		probes.forEach( ( p, i ) => {
			const exposed =
				exposedPaths.length > 0
					? exposedPaths.includes( p.path )
					: r.status !== 'pass' &&
						r.status !== 'na' &&
						r.status !== 'skip';
			rows.push( {
				id: check + ':' + i,
				label,
				path: p.path,
				method: p.method,
				code: p.code,
				time: p.time_ms,
				state:
					r.status === 'skip' || p.error
						? 'untested'
						: exposed
							? 'exposed'
							: 'protected',
				status: r.status,
			} );
		} );
	};
	fromCheck( 'security', 'xmlrpc', __( 'XML-RPC endpoint', 'helix' ) );
	fromCheck(
		'security',
		'rest_users',
		__( 'REST users endpoint', 'helix' )
	);
	fromCheck(
		'security',
		'author_enumeration',
		__( 'Author archive (?author=)', 'helix' )
	);
	fromCheck(
		'security',
		'directory_listing',
		__( 'Uploads directory listing', 'helix' )
	);
	const sf = res.get( 'files', 'sensitive_files' );
	if ( sf ) {
		const d = res.data( 'files', 'sensitive_files' );
		const untested = asArray( d.untested );
		asArray( d.probes ).forEach( ( p ) => {
			rows.push( {
				id: 'sf:' + ( p.id || p.path ),
				label: PROBE_LABELS[ p.id ] || humanize( p.id || p.path ),
				path: p.path,
				method: p.method,
				code: p.code,
				time: p.time_ms,
				state: untested.includes( p.path )
					? 'untested'
					: p.exposed
						? 'exposed'
						: 'protected',
				status: sf.status,
			} );
		} );
	}
	return rows;
}

function ExposureState( { row } ) {
	if ( row.state === 'untested' ) {
		return (
			<Probe tone="neutral" icon="skip">
				{ __( 'Not tested', 'helix' ) }
			</Probe>
		);
	}
	if ( row.state === 'exposed' ) {
		const soft = row.status === 'info';
		return (
			<Probe
				tone={ soft ? 'info' : 'danger' }
				icon={ soft ? 'info' : 'alert-octagon' }
			>
				{ soft
					? __( 'Reachable (local: info only)', 'helix' )
					: __( 'Exposed', 'helix' ) }
			</Probe>
		);
	}
	return (
		<Probe tone="success" icon="shield-check">
			{ __( 'Not exposed', 'helix' ) }
		</Probe>
	);
}

function HeadersPanel( { res } ) {
	const r = res.get( 'security', 'security_headers' );
	const d = res.data( 'security', 'security_headers' );
	const headers = asArray( d.headers );
	return (
		<Card className="hlx-sec-panel">
			<CardHeader
				title={ __( 'Security headers', 'helix' ) }
				subtitle={
					d.url
						? sprintf(
								/* translators: %s: page path */
								__(
									'Read from %s. Severity reflects real impact; a missing header is never critical on its own.',
									'helix'
								),
								d.url
							)
						: __(
								'Response headers of the home page.',
								'helix'
							)
				}
				icon="layers"
				actions={
					r ? <CheckStatusIcon status={ r.status } withLabel /> : null
				}
			/>
			{ headers.length ? (
				<Table
					compact
					caption={ __( 'Security headers', 'helix' ) }
					rowKey={ ( h ) => h.header }
					columns={ [
						{
							key: 'header',
							label: __( 'Header', 'helix' ),
							render: ( h ) => (
								<span className="hlx-sec-header">
									<code>{ h.header }</code>
									{ HEADER_INFO[ h.header ] ? (
										<span className="hlx-sec-header__why">
											{ HEADER_INFO[ h.header ].text }
										</span>
									) : null }
								</span>
							),
						},
						{
							key: 'status',
							label: __( 'State', 'helix' ),
							render: ( h ) => {
								const s =
									HEADER_STATE[ h.status ] || HEADER_STATE.na;
								return (
									<Probe tone={ s.tone } icon={ s.icon }>
										{ s.label }
									</Probe>
								);
							},
						},
						{
							key: 'impact',
							label: __( 'Impact if missing', 'helix' ),
							hideSmall: true,
							render: ( h ) => {
								const info = HEADER_INFO[ h.header ];
								const imp =
									IMPACT[ info ? info.impact : 'info' ];
								return (
									<Probe tone={ imp.tone } icon={ imp.icon }>
										{ imp.label }
									</Probe>
								);
							},
						},
						{
							key: 'value',
							label: __( 'Value', 'helix' ),
							hideSmall: true,
							render: ( h ) =>
								h.value ? (
									<span className="hlx-audit-mono">
										{ h.value }
									</span>
								) : (
									<span className="hlx-muted">—</span>
								),
						},
					] }
					rows={ headers }
				/>
			) : (
				<NoData />
			) }
			{ r && r.limitation ? (
				<p className="hlx-sec-panel__note">
					<Icon name="info" size={ 14 } />
					<span>{ r.limitation }</span>
				</p>
			) : null }
		</Card>
	);
}

function ExposurePanel( { res } ) {
	const rows = exposureRows( res );
	const exposed = rows.filter( ( r ) => r.state === 'exposed' ).length;
	return (
		<Card className="hlx-sec-panel">
			<CardHeader
				title={ __( 'Exposure tests', 'helix' ) }
				subtitle={ __(
					'Each URL was requested once from the server itself, without login cookies.',
					'helix'
				) }
				icon="globe"
				actions={
					rows.length ? (
						<Probe
							tone={ exposed ? 'warning' : 'success' }
							icon={ exposed ? 'alert-triangle' : 'check-circle' }
						>
							{ sprintf(
								/* translators: 1: exposed count, 2: tested count */
								__( '%1$s of %2$s reachable', 'helix' ),
								formatNumber( exposed ),
								formatNumber( rows.length )
							) }
						</Probe>
					) : null
				}
			/>
			{ rows.length ? (
				<Table
					compact
					caption={ __( 'Exposure test results', 'helix' ) }
					rowKey={ ( r ) => r.id }
					rowClassName={ ( r ) => 'hlx-sec-exp--' + r.state }
					columns={ [
						{
							key: 'label',
							label: __( 'Test', 'helix' ),
							render: ( r ) => (
								<span className="hlx-sec-header">
									<span>{ r.label }</span>
									<span className="hlx-audit-mono hlx-muted">
										{ ( r.method ? r.method + ' ' : '' ) +
											shortUrl( r.path ) }
									</span>
								</span>
							),
						},
						{
							key: 'code',
							label: __( 'HTTP', 'helix' ),
							align: 'end',
							render: ( r ) =>
								r.code ? <code>{ r.code }</code> : '—',
						},
						{
							key: 'state',
							label: __( 'Result', 'helix' ),
							render: ( r ) => <ExposureState row={ r } />,
						},
					] }
					rows={ rows }
				/>
			) : (
				<NoData />
			) }
		</Card>
	);
}

function AdminsPanel( { res } ) {
	const admins = res.data( 'security', 'administrators' );
	const priv = res.data( 'security', 'privileges' );
	const last = res.data( 'security', 'admin_last_login' );
	const adminName = res.get( 'security', 'admin_username' );
	const apw = res.data( 'security', 'application_passwords' );
	const accounts = asArray( admins.accounts );
	if ( ! res.get( 'security', 'administrators' ) ) {
		return (
			<Card className="hlx-sec-panel">
				<CardHeader
					title={ __( 'Administrators', 'helix' ) }
					icon="user"
				/>
				<NoData />
			</Card>
		);
	}
	return (
		<Card className="hlx-sec-panel">
			<CardHeader
				title={ __( 'Administrators', 'helix' ) }
				subtitle={ __(
					'Login names only; e-mail addresses are never shown.',
					'helix'
				) }
				icon="user"
			/>
			<div className="hlx-audit-kpis hlx-sec-kpis">
				<div className="hlx-audit-kpi">
					<span className="hlx-audit-kpi__label">
						{ __( 'Admins', 'helix' ) }
					</span>
					<span className="hlx-audit-kpi__value">
						<CountUp value={ num( admins.administrators ) } />
					</span>
				</div>
				<div className="hlx-audit-kpi">
					<span className="hlx-audit-kpi__label">
						{ __( 'New in 7 days', 'helix' ) }
					</span>
					<span className="hlx-audit-kpi__value">
						<CountUp value={ num( admins.created_last_7_days ) } />
					</span>
				</div>
				<div className="hlx-audit-kpi">
					<span className="hlx-audit-kpi__label">
						{ __( 'Risky roles', 'helix' ) }
					</span>
					<span className="hlx-audit-kpi__value">
						<CountUp value={ asArray( priv.risky_roles ).length } />
					</span>
				</div>
				<div className="hlx-audit-kpi">
					<span className="hlx-audit-kpi__label">
						{ __( 'App passwords', 'helix' ) }
					</span>
					<span className="hlx-audit-kpi__value">
						{ apw.app_pw_available ? (
							<CountUp value={ num( apw.app_pw_users ) } />
						) : (
							<span className="hlx-sec-off">
								{ __( 'Off', 'helix' ) }
							</span>
						) }
					</span>
				</div>
			</div>
			<ul className="hlx-audit-list hlx-sec-admins">
				{ accounts.slice( 0, 12 ).map( ( a ) => (
					<li key={ a.id || a.login }>
						<span className="hlx-sec-avatar" aria-hidden="true">
							{ String( a.login || '?' )
								.charAt( 0 )
								.toUpperCase() }
						</span>
						<span className="hlx-audit-list__main">
							<strong>{ a.login }</strong>
							{ a.login === 'admin' ? (
								<>
									{ ' ' }
									<Probe
										tone={
											adminName &&
											adminName.status === 'info'
												? 'info'
												: 'warning'
										}
										icon="alert-triangle"
									>
										{ __( 'Default name', 'helix' ) }
									</Probe>
								</>
							) : null }
						</span>
						<span className="hlx-muted">
							{ a.registered ? (
								<>
									{ __( 'Registered', 'helix' ) }{ ' ' }
									<RelativeTime date={ a.registered } />
								</>
							) : (
								sprintf(
									/* translators: %s: user ID */
									__( 'User #%s', 'helix' ),
									a.id
								)
							) }
						</span>
					</li>
				) ) }
			</ul>
			{ accounts.length > 12 ? (
				<p className="hlx-muted">
					{ sprintf(
						/* translators: %s: number of further accounts */
						__( 'and %s more', 'helix' ),
						formatNumber( accounts.length - 12 )
					) }
				</p>
			) : null }
			<p className="hlx-sec-panel__note">
				<Icon name="clock" size={ 14 } />
				<span>
					{ num( last.with_login_data )
						? sprintf(
								/* translators: 1: admins with data, 2: admins */
								__(
									'Last-login data is available for %1$s of %2$s administrators.',
									'helix'
								),
								formatNumber( num( last.with_login_data ) ),
								formatNumber( num( last.administrators ) )
							)
						: __(
								'WordPress does not record last-login times, and no activity plugin was found, so inactive admins cannot be detected.',
								'helix'
							) }
				</span>
			</p>
		</Card>
	);
}

function IntegrityPanel( { res } ) {
	const ci = res.get( 'files', 'core_integrity' );
	const d = res.data( 'files', 'core_integrity' );
	const un = res.data( 'files', 'core_unexpected' );
	const cf = res.data( 'files', 'critical_files' );
	const missingCritical = asArray( cf.files ).filter( ( f ) => ! f.exists );
	const modified = asArray( d.modified_files );
	const missing = asArray( d.missing_files );
	const unexpected = asArray( un.files );
	const checked = num( d.files_checked );
	const bad = num( d.modified ) + num( d.missing );
	const pct = checked
		? Math.max( 0, ( ( checked - bad ) / checked ) * 100 )
		: 0;
	return (
		<Card className="hlx-sec-panel">
			<CardHeader
				title={ __( 'Core integrity', 'helix' ) }
				subtitle={
					d.version
						? sprintf(
								/* translators: 1: WordPress version, 2: locale */
								__(
									'Compared with the official checksums of WordPress %1$s (%2$s).',
									'helix'
								),
								d.version,
								d.locale || 'en_US'
							)
						: __(
								'Core files compared with the official checksums.',
								'helix'
							)
				}
				icon="shield-check"
				actions={
					ci ? (
						<CheckStatusIcon status={ ci.status } withLabel />
					) : null
				}
			/>
			{ ci && ci.status !== 'skip' && ci.status !== 'na' ? (
				<>
					<div className="hlx-sec-integrity">
						<div
							className="hlx-sec-integrity__bar"
							aria-hidden="true"
						>
							<span
								style={ {
									transform: `scaleX(${ pct / 100 })`,
								} }
							/>
						</div>
						<div className="hlx-audit-kpis">
							<div className="hlx-audit-kpi">
								<span className="hlx-audit-kpi__label">
									{ __( 'Checked', 'helix' ) }
								</span>
								<span className="hlx-audit-kpi__value">
									<CountUp value={ checked } />
								</span>
							</div>
							<div className="hlx-audit-kpi">
								<span className="hlx-audit-kpi__label">
									{ __( 'Modified', 'helix' ) }
								</span>
								<span
									className={
										'hlx-audit-kpi__value' +
										( num( d.modified )
											? ' hlx-tone--danger'
											: '' )
									}
								>
									<CountUp value={ num( d.modified ) } />
								</span>
							</div>
							<div className="hlx-audit-kpi">
								<span className="hlx-audit-kpi__label">
									{ __( 'Missing', 'helix' ) }
								</span>
								<span
									className={
										'hlx-audit-kpi__value' +
										( num( d.missing )
											? ' hlx-tone--warning'
											: '' )
									}
								>
									<CountUp value={ num( d.missing ) } />
								</span>
							</div>
							<div className="hlx-audit-kpi">
								<span className="hlx-audit-kpi__label">
									{ __( 'Unexpected', 'helix' ) }
								</span>
								<span
									className={
										'hlx-audit-kpi__value' +
										( num( un.unexpected )
											? ' hlx-tone--warning'
											: '' )
									}
								>
									<CountUp value={ num( un.unexpected ) } />
								</span>
							</div>
						</div>
					</div>
					{ modified.length ||
					missing.length ||
					unexpected.length ||
					missingCritical.length ? (
						<ul className="hlx-audit-list">
							{ modified.slice( 0, 8 ).map( ( f ) => (
								<li key={ 'm' + f }>
									<Icon
										name="alert-octagon"
										size={ 14 }
										className="hlx-tone--danger"
									/>
									<span className="hlx-audit-list__main hlx-audit-mono">
										{ String( f.file || f ) }
									</span>
									<span className="hlx-muted">
										{ __( 'modified', 'helix' ) }
									</span>
								</li>
							) ) }
							{ missing.slice( 0, 8 ).map( ( f ) => (
								<li key={ 'x' + f }>
									<Icon
										name="minus-circle"
										size={ 14 }
										className="hlx-tone--warning"
									/>
									<span className="hlx-audit-list__main hlx-audit-mono">
										{ String( f.file || f ) }
									</span>
									<span className="hlx-muted">
										{ __( 'missing', 'helix' ) }
									</span>
								</li>
							) ) }
							{ unexpected.slice( 0, 8 ).map( ( f ) => (
								<li key={ 'u' + ( f.file || f ) }>
									<Icon
										name="alert-triangle"
										size={ 14 }
										className="hlx-tone--warning"
									/>
									<span className="hlx-audit-list__main hlx-audit-mono">
										{ String( f.file || f ) }
									</span>
									<span className="hlx-muted">
										{ __( 'unexpected', 'helix' ) }
									</span>
								</li>
							) ) }
							{ missingCritical.map( ( f ) => (
								<li key={ 'c' + f.file }>
									<Icon
										name="x-circle"
										size={ 14 }
										className="hlx-tone--danger"
									/>
									<span className="hlx-audit-list__main hlx-audit-mono">
										{ f.file }
									</span>
									<span className="hlx-muted">
										{ __(
											'critical file missing',
											'helix'
										) }
									</span>
								</li>
							) ) }
						</ul>
					) : (
						<p className="hlx-sec-ok">
							<Icon name="check-circle" size={ 16 } />
							<span>
								{ __(
									'Every core file matches the official release.',
									'helix'
								) }
							</span>
						</p>
					) }
				</>
			) : (
				<NoData>
					{ ci && ci.message
						? ci.message
						: __(
								'The integrity check has not run yet.',
								'helix'
							) }
				</NoData>
			) }
		</Card>
	);
}

function patternNames( patterns ) {
	return asArray( patterns )
		.map( ( p ) =>
			p && typeof p === 'object' ? p.pattern || p.name : p
		)
		.filter( Boolean )
		.join( ', ' );
}

function MalwarePanel( { res } ) {
	const up = res.data( 'security', 'uploads_executables' );
	const cp = res.data( 'security', 'code_patterns' );
	const upR = res.get( 'security', 'uploads_executables' );
	const cpR = res.get( 'security', 'code_patterns' );
	const hits = asArray( cp.matches );
	const items = asArray( up.items );
	return (
		<Card className="hlx-sec-panel hlx-sec-malware">
			<CardHeader
				title={ __( 'Malware indicators', 'helix' ) }
				subtitle={ __(
					'Pattern matches are signs to investigate, not proof of infection.',
					'helix'
				) }
				icon="search"
			/>
			{ upR || cpR ? (
				<>
					<div className="hlx-audit-kpis">
						<div className="hlx-audit-kpi">
							<span className="hlx-audit-kpi__label">
								{ __( 'Uploads scanned', 'helix' ) }
							</span>
							<span className="hlx-audit-kpi__value">
								<CountUp value={ num( up.files_checked ) } />
							</span>
						</div>
						<div className="hlx-audit-kpi">
							<span className="hlx-audit-kpi__label">
								{ __(
									'Executables in uploads',
									'helix'
								) }
							</span>
							<span
								className={
									'hlx-audit-kpi__value' +
									( num( up.suspicious )
										? ' hlx-tone--danger'
										: '' )
								}
							>
								<CountUp value={ num( up.suspicious ) } />
							</span>
						</div>
						<div className="hlx-audit-kpi">
							<span className="hlx-audit-kpi__label">
								{ __( 'PHP files scanned', 'helix' ) }
							</span>
							<span className="hlx-audit-kpi__value">
								<CountUp value={ num( cp.files_scanned ) } />
							</span>
						</div>
						<div className="hlx-audit-kpi">
							<span className="hlx-audit-kpi__label">
								{ __( 'Files with matches', 'helix' ) }
							</span>
							<span
								className={
									'hlx-audit-kpi__value' +
									( num( cp.files_with_matches )
										? ' hlx-tone--warning'
										: '' )
								}
							>
								<CountUp
									value={ num( cp.files_with_matches ) }
								/>
							</span>
						</div>
					</div>
					{ hits.length || items.length ? (
						<ul className="hlx-audit-list">
							{ items.slice( 0, 10 ).map( ( it, i ) => (
								<li key={ 'u' + i }>
									<Icon
										name="file"
										size={ 14 }
										className="hlx-tone--danger"
									/>
									<span className="hlx-audit-list__main hlx-audit-mono">
										{ it.file || it.path || String( it ) }
									</span>
									<span className="hlx-muted">
										{ __( 'in uploads', 'helix' ) }
									</span>
								</li>
							) ) }
							{ hits.slice( 0, 10 ).map( ( h, i ) => (
								<li key={ 'p' + i }>
									<Icon
										name="code"
										size={ 14 }
										className="hlx-tone--warning"
									/>
									<span className="hlx-audit-list__main">
										<span className="hlx-audit-mono">
											{ h.file }
										</span>
										<br />
										<span className="hlx-muted">
											{ patternNames( h.patterns ) }
										</span>
									</span>
								</li>
							) ) }
						</ul>
					) : (
						<p className="hlx-sec-ok">
							<Icon name="check-circle" size={ 16 } />
							<span>
								{ sprintf(
									/* translators: %s: number of patterns */
									_n(
										'No matches for the %s indicator pattern checked.',
										'No matches for the %s indicator patterns checked.',
										asArray( cp.patterns_checked ).length,
										'helix'
									),
									formatNumber(
										asArray( cp.patterns_checked ).length
									)
								) }
							</span>
						</p>
					) }
				</>
			) : (
				<NoData />
			) }
		</Card>
	);
}

export default function Security() {
	const [ refresh, setRefresh ] = useState( 0 );
	const res = useLatestResults( [ 'security', 'files' ], refresh );
	const issues = useApi(
		() =>
			api.getIssues( {
				category: [ 'security', 'files' ],
				status: 'active',
				per_page: 100,
			} ),
		[ refresh ]
	);
	const scan = useAuditScan( {
		modules: [ 'security', 'files' ],
		type: 'security',
		label: __( 'Security', 'helix' ),
		onDone: () => setRefresh( ( k ) => k + 1 ),
	} );

	const posture = useMemo(
		() => postureFromIssues( ( issues.data && issues.data.items ) || [] ),
		[ issues.data ]
	);

	const all = [ ...res.results( 'security' ), ...res.results( 'files' ) ];
	const passed = all.filter( ( r ) => r.status === 'pass' ).length;
	const problems = all.filter( isProblem ).length;
	const openCount = issues.data ? issues.data.total || 0 : 0;

	const groups = GROUPS.map( ( g ) => {
		const results = g.checks
			.map( ( [ m, c ] ) => res.get( m, c ) )
			.filter( Boolean );
		return { ...g, results };
	} );
	const extra = all.filter(
		( r ) => ! KNOWN.has( r.module + ':' + r.check )
	);
	if ( extra.length ) {
		groups[ 0 ] = {
			...groups[ 0 ],
			results: [ ...groups[ 0 ].results, ...extra ],
		};
	}
	const [ tab, setTab ] = useState( 'configuration' );

	const lastScan = res.newest
		? res.newest.completed_at || res.newest.created_at
		: null;
	const scoreKnown = res.scanned && ! issues.loading && issues.data;

	return (
		<div className="hlx-page hlx-security-page hlx-stack hlx-stack--lg">
			<PageHeader
				icon="shield"
				eyebrow={ __( 'Security audit', 'helix' ) }
				title={ __( 'Security', 'helix' ) }
				description={ __(
					'Configuration, exposure, users, file integrity, malware indicators and security headers, checked without changing anything on the site.',
					'helix'
				) }
				actions={ scan.button( 'hero' ) }
			/>

			{ scan.panel }

			<Reveal>
				<Card className="hlx-sec-posture" padding="lg">
					<div className="hlx-sec-posture__ring">
						{ res.loading || issues.loading ? (
							<Skeleton
								width={ 168 }
								height={ 168 }
								radius="50%"
							/>
						) : (
							<HealthRing
								score={ scoreKnown ? posture.score : null }
								status={
									scoreKnown ? posture.status : 'unknown'
								}
								size={ 168 }
							/>
						) }
					</div>
					<div className="hlx-sec-posture__body">
						<h2 className="hlx-sec-posture__title">
							{ __( 'Security posture', 'helix' ) }
						</h2>
						<p className="hlx-sec-posture__desc">
							{ scoreKnown
								? __(
										'Calculated from the open security and file issues, weighted by severity and confidence. Information-only findings do not lower it.',
										'helix'
									)
								: __(
										'Run a security scan to calculate the posture score.',
										'helix'
									) }
						</p>
						<div className="hlx-audit-kpis">
							<div className="hlx-audit-kpi">
								<span className="hlx-audit-kpi__label">
									{ __( 'Open issues', 'helix' ) }
								</span>
								<span className="hlx-audit-kpi__value">
									<CountUp value={ openCount } />
								</span>
							</div>
							<div className="hlx-audit-kpi">
								<span className="hlx-audit-kpi__label">
									{ __( 'Checks passed', 'helix' ) }
								</span>
								<span className="hlx-audit-kpi__value">
									<CountUp value={ passed } />
									<small>
										/{ formatNumber( all.length ) }
									</small>
								</span>
							</div>
							<div className="hlx-audit-kpi">
								<span className="hlx-audit-kpi__label">
									{ __( 'Need attention', 'helix' ) }
								</span>
								<span
									className={
										'hlx-audit-kpi__value' +
										( problems ? ' hlx-tone--warning' : '' )
									}
								>
									<CountUp value={ problems } />
								</span>
							</div>
							<div className="hlx-audit-kpi">
								<span className="hlx-audit-kpi__label">
									{ __( 'Last scan', 'helix' ) }
								</span>
								<span className="hlx-audit-kpi__value hlx-audit-kpi__value--text">
									<RelativeTime
										date={ lastScan }
										fallback={ __(
											'Never',
											'helix'
										) }
									/>
								</span>
								{ res.newest && res.newest.number ? (
									<span className="hlx-audit-kpi__hint">
										{ res.newest.number }
									</span>
								) : null }
							</div>
						</div>
					</div>
				</Card>
			</Reveal>

			<AuditNotice
				tone="warning"
				icon="alert-triangle"
				title={ __( 'Indicators, not proof', 'helix' ) }
			>
				{ __(
					'Helix looks for common warning signs. A match needs manual review and may be legitimate code; a clean result does not prove the site is free of malware or vulnerabilities. It is not a firewall or a malware removal tool.',
					'helix'
				) }
			</AuditNotice>

			{ res.error ? (
				<ErrorState error={ res.error } onRetry={ res.refetch } />
			) : null }

			{ ! res.loading && ! res.scanned ? (
				<NotScanned
					missingRoute={ res.missingRoute }
					title={ __( 'No security scan yet', 'helix' ) }
					description={ __(
						'Run a security scan to check configuration, exposed files, users, core integrity and headers. It runs in small batches, so the admin stays responsive.',
						'helix'
					) }
					action={ scan.button( 'primary' ) }
				/>
			) : null }

			{ res.loading ? (
				<Card>
					<Skeleton lines={ 6 } height={ 14 } />
				</Card>
			) : null }

			{ res.scanned ? (
				<>
					<Section
						title={ __( 'Findings by area', 'helix' ) }
						description={ __(
							'Latest result of every security and file check, grouped by theme.',
							'helix'
						) }
						icon="list"
					>
						<Reveal stagger className="hlx-sec-areas">
							{ groups.map( ( g ) => {
								const worst = worstStatus( g.results );
								const def =
									CHECK_STATUSES[ worst ] ||
									CHECK_STATUSES.na;
								const n = g.results.filter( isProblem ).length;
								return (
									<button
										type="button"
										key={ g.id }
										className={
											'hlx-sec-area' +
											( tab === g.id ? ' is-on' : '' )
										}
										aria-pressed={
											tab === g.id ? 'true' : 'false'
										}
										onClick={ () => setTab( g.id ) }
									>
										<span
											className={
												'hlx-sec-area__icon hlx-tone--' +
												def.tone
											}
										>
											<Icon name={ g.icon } size={ 18 } />
										</span>
										<span className="hlx-sec-area__label">
											{ g.label }
										</span>
										<span
											className={
												'hlx-sec-area__state hlx-tone--' +
												def.tone
											}
										>
											<Icon
												name={ def.icon }
												size={ 14 }
											/>
											{ n
												? sprintf(
														/* translators: %d: number of checks needing attention */
														_n(
															'%d to review',
															'%d to review',
															n,
															'helix'
														),
														n
													)
												: worst
													? def.label
													: __(
															'No data',
															'helix'
														) }
										</span>
									</button>
								);
							} ) }
						</Reveal>
						<Card>
							<Tabs
								label={ __( 'Security areas', 'helix' ) }
								selected={ tab }
								onSelect={ setTab }
								tabs={ groups.map( ( g ) => ( {
									id: g.id,
									label: g.label,
									icon: g.icon,
									count:
										g.results.filter( isProblem ).length ||
										undefined,
								} ) ) }
							>
								{ ( id ) => {
									const g = groups.find(
										( x ) => x.id === id
									);
									return (
										<CheckList
											results={ g ? g.results : [] }
											emptyMessage={ __(
												'These checks have not run in the latest scan.',
												'helix'
											) }
										/>
									);
								} }
							</Tabs>
						</Card>
					</Section>

					<div className="hlx-grid hlx-grid--2">
						<HeadersPanel res={ res } />
						<ExposurePanel res={ res } />
					</div>

					<div className="hlx-grid hlx-grid--3 hlx-sec-trio">
						<AdminsPanel res={ res } />
						<IntegrityPanel res={ res } />
						<MalwarePanel res={ res } />
					</div>
				</>
			) : null }

			<Section
				title={ __( 'Security & file issues', 'helix' ) }
				icon="bug"
				actions={
					<Button
						size="sm"
						variant="secondary"
						to="issues"
						params={ { cat: 'security' } }
						iconRight="arrow-right"
					>
						{ __( 'Open in Issues', 'helix' ) }
					</Button>
				}
			>
				<Card padding="none">
					<IssueTable
						query={ { category: [ 'security', 'files' ] } }
						initialSort={ { key: 'severity', order: 'desc' } }
						caption={ __(
							'Security and file issues',
							'helix'
						) }
						refreshKey={ refresh }
						onChange={ () => issues.refetch() }
						emptyMessage={ __(
							'No security or file issues recorded.',
							'helix'
						) }
					/>
				</Card>
			</Section>

			<p className="hlx-footnote">
				<Icon name="info" size={ 14 } />
				<span>
					{ __(
						'Protection at the server, firewall or CDN level is invisible to WordPress and is not covered. On local sites, findings that only matter in production are shown as information.',
						'helix'
					) }
				</span>
			</p>
		</div>
	);
}
