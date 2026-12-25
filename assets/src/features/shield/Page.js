/**
 * Shield page: overview (stats, chart, safety net, lockouts), firewall rules, login protection
 * (limits, CAPTCHA, two-factor) and the security log. Settings are edited as one draft with a
 * sticky save bar; anything that can block people asks first and shows the recovery link once.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	Badge,
	Callout,
	Tabs,
	StatCard,
	Grid,
	Stack,
	Skeleton,
	SkeletonCard,
	ErrorState,
	EmptyState,
	SegmentedControl,
	Toggle,
	Select,
	Input,
	Textarea,
	Checkbox,
	CodeBlock,
	CopyButton,
	BarList,
	DataTable,
	FilterBar,
	useUrlFilters,
	RelativeTime,
	Modal,
	Icon,
	Section,
} from '../../components';
import { useApi, request, errorMessage, formatNumber } from '../../app';
import { useShell } from '../../app/shell';
import { setParams } from '../../app/router';
import DailyBars from './DailyBars';
import { protectionState } from './Card';
import { RULES, RATES, MODES, KINDS, ACTIONS, IP_SOURCES, ruleLabel } from './labels';


/* ------------------------------------------------------------------ shared */

function useDraft( settings ) {
	const [ draft, setDraft ] = useState( null );
	useEffect( () => {
		if ( settings ) {
			setDraft( { ...settings } );
		}
	}, [ JSON.stringify( settings ) ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const dirtyKeys = draft && settings ? Object.keys( draft ).filter( ( k ) => JSON.stringify( draft[ k ] ) !== JSON.stringify( settings[ k ] ) ) : [];
	return {
		draft,
		set: ( k ) => ( v ) => setDraft( ( d ) => ( { ...d, [ k ]: v } ) ),
		setMany: ( obj ) => setDraft( ( d ) => ( { ...d, ...obj } ) ),
		reset: () => setDraft( { ...settings } ),
		dirtyKeys,
	};
}

function ModeControl( { value, onChange, label, disabled } ) {
	return (
		<div className={ 'hlx-f-shield__mode' + ( disabled ? ' is-disabled' : '' ) }>
			<SegmentedControl size="sm" label={ label } value={ value } onChange={ disabled ? () => {} : onChange } options={ MODES } />
		</div>
	);
}

function ActionBadge( { action } ) {
	const a = ACTIONS[ action ] || { label: action, tone: 'neutral', icon: 'circle-dot' };
	return (
		<Badge tone={ a.tone } icon={ a.icon } size="sm">
			{ a.label }
		</Badge>
	);
}

function SaveBar( { dirty, saving, onSave, onReset, error } ) {
	if ( ! dirty.length && ! error ) {
		return null;
	}
	return (
		<div className="hlx-f-shield__savebar" role="region" aria-label={ __( 'Unsaved changes', 'helix' ) }>
			<span className="hlx-f-shield__savebar-text">
				{ error ? (
					<span className="hlx-f-shield__savebar-error">
						<Icon name="alert-triangle" size={ 16 } /> { error }
					</span>
				) : (
					sprintf( /* translators: %d: count */ _n( '%d unsaved change', '%d unsaved changes', dirty.length, 'helix' ), dirty.length )
				) }
			</span>
			<Stack direction="row" gap={ 2 }>
				<Button variant="ghost" onClick={ onReset } disabled={ saving }>
					{ __( 'Discard', 'helix' ) }
				</Button>
				<Button variant="primary" onClick={ onSave } loading={ saving } disabled={ saving || ! dirty.length }>
					{ __( 'Save changes', 'helix' ) }
				</Button>
			</Stack>
		</div>
	);
}

function RecoveryModal( { url, onClose } ) {
	return (
		<Modal
			open={ !! url }
			onClose={ onClose }
			size="md"
			title={ __( 'Save your recovery link', 'helix' ) }
			description={ __( 'This link is shown only once. Opening it switches the firewall, sign-in limits and CAPTCHA off, clears lockouts for the address you open it from and allow-lists that address. Keep it in your password manager.', 'helix' ) }
			footer={
				<Button variant="primary" onClick={ onClose }>
					{ __( 'I saved it', 'helix' ) }
				</Button>
			}
		>
			<CodeBlock code={ url || '' } language="text" label={ __( 'Recovery link', 'helix' ) } />
			<p className="hlx-f-shield__muted hlx-f-shield__small">
				{ __( 'Other ways back in: add the line below to wp-config.php (it pauses all of Shield), or ask your host to rename the Helix plugin folder.', 'helix' ) }
			</p>
			<CodeBlock code={ "define( 'HELIX_DISABLE_SHIELD', true );" } language="php" label="wp-config.php" />
		</Modal>
	);
}

/* ---------------------------------------------------------------- overview */

function Lockouts( { onChanged } ) {
	const shell = useShell();
	const { data, error, loading, refetch, setData } = useApi( () => request( '/shield/lockouts' ), [] );
	const [ busy, setBusy ] = useState( 0 );
	const items = ( data && data.items ) || [];
	const release = ( body, id = -1 ) => {
		setBusy( id );
		request( '/shield/lockouts/release', { method: 'POST', data: body } )
			.then( ( res ) => {
				setData( { items: res.items } );
				shell.toast.success( sprintf( /* translators: %d: count */ _n( '%d lockout released.', '%d lockouts released.', res.released, 'helix' ), res.released ) );
				if ( onChanged ) {
					onChanged();
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( 0 ) );
	};
	return (
		<Card className="hlx-f-shield__lockouts">
			<CardHeader
				title={ __( 'Active lockouts', 'helix' ) }
				subtitle={ __( 'Addresses that are paused after too many failed sign-ins or too many requests.', 'helix' ) }
				icon="lock"
				actions={
					items.length > 1 ? (
						<Button variant="secondary" size="sm" onClick={ () => release( { all: true } ) } loading={ busy === -2 }>
							{ __( 'Release all', 'helix' ) }
						</Button>
					) : null
				}
			/>
			{ error && ! data ? <ErrorState error={ error } onRetry={ refetch } compact /> : null }
			<DataTable
				caption={ __( 'Active lockouts', 'helix' ) }
				rowKey="id"
				loading={ loading && ! data }
				skeletonRows={ 2 }
				density="compact"
				rows={ items }
				empty={ <EmptyState compact title={ __( 'No one is locked out', 'helix' ) } description={ __( 'Lockouts appear here when sign-in limits or rate limits are on and an address goes over them.', 'helix' ) } /> }
				columns={ [
					{ key: 'ip', label: __( 'Address', 'helix' ), primary: true, render: ( r ) => <code className="hlx-f-shield__mono">{ r.ip }</code> },
					{ key: 'scope', label: __( 'Why', 'helix' ), render: ( r ) => ( r.scope === 'login' ? __( 'Failed sign-ins', 'helix' ) : __( 'Too many requests', 'helix' ) ) },
					{ key: 'reason', label: __( 'Detail', 'helix' ), render: ( r ) => <span className="hlx-f-shield__muted">{ r.reason }</span> },
					{ key: 'until', label: __( 'Ends', 'helix' ), width: '120px', render: ( r ) => <RelativeTime date={ r.until } /> },
					{
						key: 'actions',
						label: __( 'Actions', 'helix' ),
						hideLabel: true,
						align: 'end',
						width: '110px',
						render: ( r ) => (
							<Button variant="ghost" size="sm" icon="unlock" loading={ busy === r.id } onClick={ () => release( { ids: [ r.id ] }, r.id ) }>
								{ __( 'Release', 'helix' ) }
							</Button>
						),
					},
				] }
			/>
		</Card>
	);
}

function SafetyNet( { data, onRecovery } ) {
	const shell = useShell();
	const [ busy, setBusy ] = useState( false );
	const ip = data.ip || {};
	const create = () => {
		setBusy( true );
		request( '/shield/recovery', { method: 'POST' } )
			.then( ( res ) => onRecovery( res.url ) )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Card className="hlx-f-shield__safety">
			<CardHeader title={ __( 'Your way back in', 'helix' ) } subtitle={ __( 'Shield never locks out the person who switched it on.', 'helix' ) } icon="lifebuoy" />
			<dl className="hlx-f-shield__facts">
				<div>
					<dt>{ __( 'Your address', 'helix' ) }</dt>
					<dd>
						<code className="hlx-f-shield__mono">{ ip.detected || __( 'unknown', 'helix' ) }</code>{ ' ' }
						{ ip.allowed ? (
							<Badge tone="success" size="sm" icon="check">
								{ __( 'Allow-listed', 'helix' ) }
							</Badge>
						) : (
							<Badge tone="neutral" size="sm">
								{ __( 'Added when you switch on blocking', 'helix' ) }
							</Badge>
						) }
					</dd>
				</div>
				<div>
					<dt>{ __( 'Recovery link', 'helix' ) }</dt>
					<dd>
						{ data.recovery ? (
							<>
								{ __( 'Created', 'helix' ) } <RelativeTime date={ data.recovery.created } />
								{ '. ' }
								{ __( 'Only its fingerprint is stored.', 'helix' ) }
							</>
						) : (
							__( 'Not created yet. One is made automatically the first time you switch on anything that can block.', 'helix' )
						) }
					</dd>
				</div>
				{ data.recovered_at ? (
					<div>
						<dt>{ __( 'Last recovery', 'helix' ) }</dt>
						<dd>
							<RelativeTime date={ data.recovered_at } />
						</dd>
					</div>
				) : null }
			</dl>
			<Stack direction="row" gap={ 2 } wrap>
				<Button variant="secondary" size="sm" icon="key" loading={ busy } onClick={ create }>
					{ data.recovery ? __( 'Replace recovery link', 'helix' ) : __( 'Create recovery link', 'helix' ) }
				</Button>
				<CopyButton text={ data.snippets ? data.snippets.constant : '' } label={ __( 'Copy the wp-config.php off switch', 'helix' ) } showLabel size="sm" />
			</Stack>
		</Card>
	);
}

function OverviewTab( { data, refetch, onRecovery } ) {
	const st = data.stats || {};
	const top = data.top || { rules: [], ips: [] };
	const cfg = data.settings || {};
	return (
		<div className="hlx-f-shield__stack">
			<Grid min={ 180 } gap={ 4 }>
				<StatCard label={ __( 'Blocked (24 h)', 'helix' ) } value={ formatNumber( st.blocked_24h || 0 ) } icon="shield" tone={ st.blocked_24h ? 'danger' : undefined } onClick={ () => setParams( { tab: 'log', action: 'blocked' } ) } />
				<StatCard label={ __( 'Logged only (24 h)', 'helix' ) } value={ formatNumber( st.logged_24h || 0 ) } icon="eye" tone={ st.logged_24h ? 'warning' : undefined } hint={ cfg.firewall ? undefined : __( 'Firewall is off', 'helix' ) } onClick={ () => setParams( { tab: 'log', action: 'logged' } ) } />
				<StatCard label={ __( 'Failed sign-ins (24 h)', 'helix' ) } value={ formatNumber( st.failed_24h || 0 ) } icon="log-in" onClick={ () => setParams( { tab: 'log', kind: 'login', action: 'failed' } ) } />
				<StatCard label={ __( 'Active lockouts', 'helix' ) } value={ formatNumber( st.lockouts_active || 0 ) } icon="lock" />
			</Grid>
			<Grid columns="minmax(0,2fr) minmax(0,1fr)" gap={ 4 } className="hlx-f-shield__split">
				<Card>
					<CardHeader title={ __( 'Requests caught, last 14 days', 'helix' ) } subtitle={ __( 'Firewall and rate-limit matches. Days are in UTC.', 'helix' ) } icon="bar-chart" />
					<DailyBars days={ data.daily || [] } />
				</Card>
				<Card>
					<CardHeader title={ __( 'Most matched, 7 days', 'helix' ) } icon="target" />
					{ top.rules.length ? (
						<>
							<BarList label={ __( 'Rules', 'helix' ) } items={ top.rules.map( ( r ) => ( { label: ruleLabel( r.rule ), value: r.n, tone: 'danger' } ) ) } />
							<h4 className="hlx-f-shield__minihead">{ __( 'Addresses', 'helix' ) }</h4>
							<BarList label={ __( 'Addresses', 'helix' ) } items={ top.ips.map( ( r ) => ( { label: r.ip, value: r.n, tone: 'warning' } ) ) } />
						</>
					) : (
						<EmptyState compact title={ __( 'Nothing caught yet', 'helix' ) } description={ cfg.firewall ? __( 'Matches show up here as they happen.', 'helix' ) : __( 'Turn on the firewall in log-only mode to see what it would catch.', 'helix' ) } action={ cfg.firewall ? null : <Button size="sm" onClick={ () => setParams( { tab: 'firewall' } ) }>{ __( 'Open firewall', 'helix' ) }</Button> } />
					) }
				</Card>
			</Grid>
			<Grid columns="minmax(0,1fr) minmax(0,1fr)" gap={ 4 } className="hlx-f-shield__split">
				<SafetyNet data={ data } onRecovery={ onRecovery } />
				<Lockouts onChanged={ refetch } />
			</Grid>
		</div>
	);
}

/* ---------------------------------------------------------------- firewall */

function RuleTester() {
	const [ value, setValue ] = useState( '' );
	const [ ip, setIp ] = useState( '' );
	const [ res, setRes ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const run = () => {
		setBusy( true );
		request( '/shield/test', { method: 'POST', data: { value, ip } } )
			.then( setRes )
			.catch( ( e ) => setRes( { error: errorMessage( e ) } ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Card>
			<CardHeader title={ __( 'Try the rules', 'helix' ) } subtitle={ __( 'Paste a search term, form value or address to see which rules would match. Nothing is stored or sent anywhere.', 'helix' ) } icon="search" />
			<div className="hlx-f-shield__tester">
				<Input label={ __( 'Value', 'helix' ) } value={ value } onChange={ setValue } placeholder="1' OR '1'='1" />
				<Input label={ __( 'IP address (optional)', 'helix' ) } value={ ip } onChange={ setIp } placeholder="203.0.113.7" />
				<Button onClick={ run } loading={ busy } disabled={ ! value && ! ip }>
					{ __( 'Test', 'helix' ) }
				</Button>
			</div>
			{ res && res.error ? <Callout tone="danger">{ res.error }</Callout> : null }
			{ res && ! res.error ? (
				<ul className="hlx-f-shield__test-results" aria-live="polite">
					{ ( res.rules || [] ).map( ( r ) => (
						<li key={ r.rule } className={ r.match ? 'is-match' : '' }>
							<Icon name={ r.match ? 'alert-triangle' : 'check' } size={ 16 } />
							<span>{ ruleLabel( r.rule ) }</span>
							<span className="hlx-f-shield__muted">
								{ r.match ? sprintf( /* translators: 1: matched text, 2: mode */ __( 'matches “%1$s” · rule is %2$s', 'helix' ), r.hit, ( MODES.find( ( m ) => m.value === r.mode ) || {} ).label || r.mode ) : __( 'no match', 'helix' ) }
							</span>
						</li>
					) ) }
					{ res.ip && res.ip.invalid ? <li className="is-match">{ __( 'That is not a valid IP address.', 'helix' ) }</li> : null }
					{ res.ip && ! res.ip.invalid ? (
						<li className={ res.ip.blocked || res.ip.lockout ? 'is-match' : '' }>
							<Icon name="globe" size={ 16 } />
							<span>{ res.ip.ip }</span>
							<span className="hlx-f-shield__muted">
								{ [ res.ip.allowed ? __( 'allow-listed', 'helix' ) : null, res.ip.blocked ? __( 'on the block list', 'helix' ) : null, res.ip.lockout ? __( 'locked out now', 'helix' ) : null ].filter( Boolean ).join( ' · ' ) || __( 'not listed', 'helix' ) }
							</span>
						</li>
					) : null }
				</ul>
			) : null }
		</Card>
	);
}

function Loader( { data, onChanged } ) {
	const shell = useShell();
	const [ busy, setBusy ] = useState( false );
	const l = data.loader || {};
	const act = async ( action ) => {
		if ( action === 'install' ) {
			const ok = await shell.confirm( {
				title: __( 'Install the early loader?', 'helix' ),
				message: __( 'Helix will write one small file to wp-content/mu-plugins so the firewall runs before other plugins load. Remove it here at any time, or delete the file.', 'helix' ),
				confirmLabel: __( 'Install', 'helix' ),
			} );
			if ( ! ok ) {
				return;
			}
		}
		setBusy( true );
		request( '/shield/loader', { method: 'POST', data: { action } } )
			.then( () => {
				shell.toast.success( action === 'install' ? __( 'Early loader installed.', 'helix' ) : __( 'Early loader removed.', 'helix' ) );
				onChanged();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Card>
			<CardHeader title={ __( 'When the firewall runs', 'helix' ) } icon="zap" />
			{ l.reason === 'wpcom' ? (
				<Callout tone="info" title={ __( 'WordPress.com runs it from the plugin', 'helix' ) }>
					{ __( 'WordPress.com manages must-use plugins and server settings, so Helix never writes files there. The firewall runs as soon as plugins load, which still comes before themes and page output.', 'helix' ) }
				</Callout>
			) : (
				<>
					<p className="hlx-f-shield__muted">
						{ l.installed
							? __( 'The early loader is installed: the firewall runs before other plugins load. Requests from signed-in users are checked a moment later, once WordPress knows who they are.', 'helix' )
							: __( 'The firewall runs when plugins load. Optionally install a tiny must-use plugin so it runs before every other plugin. Helix never uses auto_prepend_file and never edits wp-config.php or .htaccess.', 'helix' ) }
					</p>
					<Stack direction="row" gap={ 2 } wrap>
						{ l.installed ? (
							l.ours ? (
								<Button variant="secondary" size="sm" loading={ busy } onClick={ () => act( 'remove' ) }>
									{ __( 'Remove early loader', 'helix' ) }
								</Button>
							) : (
								<Callout tone="warning">{ __( 'A file with the loader’s name exists but was not made by Helix. It was left alone.', 'helix' ) }</Callout>
							)
						) : (
							<Button variant="secondary" size="sm" loading={ busy } disabled={ ! l.can_install } onClick={ () => act( 'install' ) }>
								{ __( 'Install early loader', 'helix' ) }
							</Button>
						) }
					</Stack>
					{ l.reason === 'not_writable' && l.source ? (
						<>
							<p className="hlx-f-shield__muted hlx-f-shield__small">{ __( 'The mu-plugins folder is not writable. To use the loader, save this as wp-content/mu-plugins/helix-shield-loader.php:', 'helix' ) }</p>
							<CodeBlock code={ l.source } language="php" maxHeight={ 220 } />
						</>
					) : null }
				</>
			) }
		</Card>
	);
}

function FirewallTab( { data, d, refetch } ) {
	const shell = useShell();
	const draft = d.draft;
	const on = !! draft.firewall;
	const ip = data.ip || {};
	const addMyIp = () => {
		if ( ! ip.detected ) {
			return;
		}
		const lines = ( draft.allow_ips || '' ).split( /\n/ ).map( ( l ) => l.trim() ).filter( Boolean );
		if ( lines.some( ( l ) => l.split( '#' )[ 0 ].trim() === ip.detected ) ) {
			shell.toast.info( __( 'Your address is already on the allow list.', 'helix' ) );
			return;
		}
		d.set( 'allow_ips' )( [ ...lines, ip.detected + ' # ' + __( 'me', 'helix' ) ].join( '\n' ) );
	};
	return (
		<div className="hlx-f-shield__stack">
			<Card className={ 'hlx-f-shield__master' + ( on ? ' is-on' : '' ) }>
				<Toggle
					label={ __( 'Firewall', 'helix' ) }
					checked={ on }
					onChange={ d.set( 'firewall' ) }
					help={ __( 'Checks every request for attack patterns before WordPress builds the page. Each rule below starts in log-only mode, so turning this on blocks nothing until you choose “Block” for a rule. Signed-in editors are never blocked by the content rules.', 'helix' ) }
				/>
			</Card>

			<Section title={ __( 'Rules', 'helix' ) } description={ __( 'Run a rule in “Log only” for about a week, check the Security log for real visitors, then switch it to “Block”.', 'helix' ) }>
				<Card padding="none">
					<ul className="hlx-f-shield__rules">
						{ RULES.map( ( r ) => (
							<li key={ r.id } className="hlx-f-shield__rule">
								<div className="hlx-f-shield__rule-text">
									<strong>{ r.label }</strong>
									<span className="hlx-f-shield__muted">{ r.help }</span>
								</div>
								<ModeControl label={ r.label } value={ draft[ 'rule_' + r.id ] } onChange={ d.set( 'rule_' + r.id ) } disabled={ ! on } />
							</li>
						) ) }
					</ul>
				</Card>
			</Section>

			<Section title={ __( 'Rate limits', 'helix' ) } description={ __( 'Counted per address in one-minute windows. Over the limit, “Block” pauses the address for the time below (answer 429, “too many requests”). Signed-in users are not limited.', 'helix' ) }>
				<Card padding="none">
					<ul className="hlx-f-shield__rules">
						{ RATES.map( ( r ) => (
							<li key={ r.id } className="hlx-f-shield__rule">
								<div className="hlx-f-shield__rule-text">
									<strong>{ r.label }</strong>
									<span className="hlx-f-shield__muted">{ r.help }</span>
								</div>
								<div className="hlx-f-shield__rule-controls">
									<Input type="number" label={ __( 'Per minute', 'helix' ) } value={ String( draft[ 'rate_' + r.id + '_limit' ] ) } onChange={ ( v ) => d.set( 'rate_' + r.id + '_limit' )( parseInt( v, 10 ) || 0 ) } className="hlx-f-shield__num" />
									<ModeControl label={ r.label } value={ draft[ 'rate_' + r.id ] } onChange={ d.set( 'rate_' + r.id ) } disabled={ ! on } />
								</div>
							</li>
						) ) }
						<li className="hlx-f-shield__rule">
							<div className="hlx-f-shield__rule-text">
								<strong>{ __( 'Pause length', 'helix' ) }</strong>
								<span className="hlx-f-shield__muted">{ __( 'How long an address over a rate limit is paused.', 'helix' ) }</span>
							</div>
							<Select hideLabel label={ __( 'Pause length', 'helix' ) } value={ String( draft.rate_block_minutes ) } onChange={ ( v ) => d.set( 'rate_block_minutes' )( parseInt( v, 10 ) ) } options={ [ 5, 10, 30, 60, 240, 1440 ].map( ( n ) => ( { value: String( n ), label: n < 60 ? sprintf( /* translators: %d: minutes */ __( '%d minutes', 'helix' ), n ) : sprintf( /* translators: %d: hours */ _n( '%d hour', '%d hours', n / 60, 'helix' ), n / 60 ) } ) ) } />
						</li>
					</ul>
				</Card>
			</Section>

			<Section title={ __( 'Address lists', 'helix' ) } description={ __( 'One address or range per line (IPv4 or IPv6, CIDR like 203.0.113.0/24). Text after # is a note.', 'helix' ) }>
				<Grid columns="minmax(0,1fr) minmax(0,1fr)" gap={ 4 } className="hlx-f-shield__split">
					<Card>
						<Textarea mono rows={ 7 } label={ __( 'Always allow', 'helix' ) } value={ draft.allow_ips } onChange={ d.set( 'allow_ips' ) } help={ __( 'Never blocked, rate-limited or locked out.', 'helix' ) } />
						<Button variant="ghost" size="sm" icon="plus" onClick={ addMyIp } disabled={ ! ip.detected }>
							{ sprintf( /* translators: %s: IP */ __( 'Add my address (%s)', 'helix' ), ip.detected || '—' ) }
						</Button>
						{ ( data.admin_ips || [] ).length ? (
							<p className="hlx-f-shield__muted hlx-f-shield__small">
								{ __( 'Also allowed automatically (admins who switched on blocking):', 'helix' ) } { data.admin_ips.map( ( a ) => a.ip + ' (' + a.user + ')' ).join( ', ' ) }
							</p>
						) : null }
					</Card>
					<Card>
						<Textarea mono rows={ 7 } label={ __( 'Always block', 'helix' ) } value={ draft.block_ips } onChange={ d.set( 'block_ips' ) } help={ __( 'Used by the “Block list” rule above. Your own address cannot be added.', 'helix' ) } />
					</Card>
				</Grid>
			</Section>

			<Section title={ __( 'Visitor addresses', 'helix' ) } description={ __( 'Behind a proxy or CDN every request seems to come from the proxy. Only trust a forwarding header when you list the proxy’s own addresses, otherwise anyone could fake their address.', 'helix' ) }>
				<Card>
					<Grid columns="minmax(0,1fr) minmax(0,1fr)" gap={ 4 } className="hlx-f-shield__split">
						<div>
							<Select label={ __( 'Where the visitor address comes from', 'helix' ) } value={ draft.ip_source } onChange={ d.set( 'ip_source' ) } options={ IP_SOURCES } help={ data.host && data.host.wpcom ? __( 'WordPress.com passes the visitor address to the site directly, so “Automatic” is right there.', 'helix' ) : __( '“Automatic” uses the direct connection address.', 'helix' ) } />
							{ draft.ip_source !== 'auto' && draft.ip_source !== 'remote_addr' ? (
								<Textarea mono rows={ 4 } label={ __( 'Trusted proxy addresses', 'helix' ) } value={ draft.trusted_proxies } onChange={ d.set( 'trusted_proxies' ) } help={ __( 'Required. The header is ignored for requests that do not come from one of these.', 'helix' ) } />
							) : null }
						</div>
						<dl className="hlx-f-shield__facts">
							<div>
								<dt>{ __( 'Your address as Shield sees it', 'helix' ) }</dt>
								<dd>
									<code className="hlx-f-shield__mono">{ ip.detected || '—' }</code>
								</dd>
							</div>
							<div>
								<dt>{ __( 'Direct connection', 'helix' ) }</dt>
								<dd>
									<code className="hlx-f-shield__mono">{ ip.remote_addr || '—' }</code>
								</dd>
							</div>
							{ Object.keys( ip.headers || {} ).map( ( k ) => (
								<div key={ k }>
									<dt>{ ( IP_SOURCES.find( ( s ) => s.value === k ) || { label: k } ).label }</dt>
									<dd>
										<code className="hlx-f-shield__mono">{ ip.headers[ k ] }</code>
									</dd>
								</div>
							) ) }
						</dl>
					</Grid>
				</Card>
			</Section>

			<Grid columns="minmax(0,1fr) minmax(0,1fr)" gap={ 4 } className="hlx-f-shield__split">
				<Loader data={ data } onChanged={ refetch } />
				<Card>
					<CardHeader title={ __( 'Stop PHP from running in uploads', 'helix' ) } icon="file" />
					<p className="hlx-f-shield__muted">
						{ __( 'The upload rule stops new PHP files arriving through WordPress. A file already sitting in uploads is run by the web server without WordPress, so only a server rule can stop it. Helix never edits server files; copy the one that matches your server.', 'helix' ) }
					</p>
					{ data.host && data.host.wpcom ? (
						<Callout tone="info" title={ __( 'WordPress.com manages this', 'helix' ) }>
							{ __( 'WordPress.com runs the web server, so these server rules cannot be added there and are not needed: its hardened server setup and Jetpack Scan look after the uploads folder. Ask WordPress.com support if you want this confirmed for your plan.', 'helix' ) }
						</Callout>
					) : (
						<>
							<CodeBlock code={ data.snippets.uploads_apache } language="apache" label="Apache (.htaccess)" />
							<CodeBlock code={ data.snippets.uploads_nginx } language="nginx" label="nginx" />
						</>
					) }
				</Card>
			</Grid>
			<RuleTester />
		</div>
	);
}

/* ------------------------------------------------------------------ login */

function TwoFactorUsers( { roles } ) {
	const shell = useShell();
	const [ status, setStatus ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const { data, error, loading, refetch } = useApi( () => request( '/shield/users', { query: { status, page, per_page: 10 } } ), [ status, page ] );
	const roleName = ( r ) => ( roles.find( ( x ) => x.value === r ) || { label: r } ).label;
	const reset = async ( u ) => {
		const ok = await shell.confirm( {
			title: sprintf( /* translators: %s: user */ __( 'Reset two-factor for %s?', 'helix' ), u.name || u.login ),
			message: __( 'Use this when they lost their phone and their backup codes. They can sign in with their password only, until they set two-factor up again (or are asked to, if their role requires it).', 'helix' ),
			confirmLabel: __( 'Reset two-factor', 'helix' ),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		request( '/shield/users/' + u.id + '/reset', { method: 'POST' } )
			.then( () => {
				shell.toast.success( __( 'Two-factor was reset.', 'helix' ) );
				refetch();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};
	return (
		<Card padding="none" className="hlx-f-shield__users">
			<div className="hlx-f-shield__users-head">
				<CardHeader title={ __( 'Who uses two-factor', 'helix' ) } icon="users" />
				<SegmentedControl
					size="sm"
					label={ __( 'Show', 'helix' ) }
					value={ status }
					onChange={ ( v ) => {
						setStatus( v );
						setPage( 1 );
					} }
					options={ [
						{ value: '', label: __( 'All', 'helix' ) },
						{ value: 'off', label: __( 'Off', 'helix' ) },
						{ value: 'on', label: __( 'On', 'helix' ) },
					] }
				/>
			</div>
			{ error && ! data ? <ErrorState error={ error } onRetry={ refetch } compact /> : null }
			<DataTable
				caption={ __( 'Users who can edit content, with their two-factor status', 'helix' ) }
				rowKey="id"
				density="compact"
				loading={ loading && ! data }
				rows={ ( data && data.items ) || [] }
				page={ page }
				perPage={ 10 }
				total={ ( data && data.total ) || 0 }
				onPage={ setPage }
				empty={ <EmptyState compact title={ status === 'off' ? __( 'Everyone has two-factor on', 'helix' ) : __( 'No users here', 'helix' ) } /> }
				columns={ [
					{ key: 'login', label: __( 'User', 'helix' ), primary: true, render: ( u ) => ( <span className="hlx-f-shield__user"><strong>{ u.name || u.login }</strong><span className="hlx-f-shield__muted">{ u.login }</span></span> ) },
					{ key: 'roles', label: __( 'Role', 'helix' ), render: ( u ) => u.roles.map( roleName ).join( ', ' ) },
					{
						key: 'enabled',
						label: __( 'Two-factor', 'helix' ),
						render: ( u ) =>
							u.enabled ? (
								<Badge tone="success" icon="check" size="sm">
									{ sprintf( /* translators: %d: codes */ __( 'On · %d codes left', 'helix' ), u.backup_left ) }
								</Badge>
							) : (
								<Badge tone={ u.required ? 'warning' : 'neutral' } size="sm" icon={ u.required ? 'alert-triangle' : undefined }>
									{ u.required ? __( 'Off · required at next sign-in', 'helix' ) : __( 'Off', 'helix' ) }
								</Badge>
							),
					},
					{
						key: 'actions',
						label: __( 'Actions', 'helix' ),
						hideLabel: true,
						align: 'end',
						render: ( u ) => (
							<Stack direction="row" gap={ 1 } justify="flex-end">
								<Button variant="ghost" size="sm" href={ u.edit_url }>
									{ __( 'Profile', 'helix' ) }
								</Button>
								{ u.enabled ? (
									<Button variant="ghost" size="sm" onClick={ () => reset( u ) }>
										{ __( 'Reset', 'helix' ) }
									</Button>
								) : null }
							</Stack>
						),
					},
				] }
			/>
		</Card>
	);
}

function LoginTab( { data, d } ) {
	const draft = d.draft;
	const wpcom = data.host && data.host.wpcom;
	const me = ( data.twofa && data.twofa.me ) || {};
	const roles = data.roles || [];
	const toggleRole = ( role, checked ) => {
		const cur = draft.twofa_roles || [];
		d.set( 'twofa_roles' )( checked ? [ ...new Set( [ ...cur, role ] ) ] : cur.filter( ( r ) => r !== role ) );
	};
	const requireAdminsWithoutMe = draft.twofa && ( draft.twofa_roles || [] ).includes( 'administrator' ) && ! me.enabled;
	return (
		<div className="hlx-f-shield__stack">
			{ wpcom ? (
				<Callout tone="info" title={ __( 'WordPress.com already blocks brute-force attacks', 'helix' ) }>
					{ __( 'WordPress.com stops large password-guessing attacks at its network edge before they reach the site. Helix sign-in limits are still useful as a second layer for slower attacks, and two-factor protects against stolen passwords, which edge protection cannot.', 'helix' ) }
				</Callout>
			) : null }

			<Section title={ __( 'Limit sign-in attempts', 'helix' ) }>
				<Card>
					<Toggle label={ __( 'Limit sign-in attempts', 'helix' ) } checked={ !! draft.login_limit } onChange={ d.set( 'login_limit' ) } help={ __( 'After too many failed sign-ins from one address, that address waits before it can try again. Each new lockout in 24 hours doubles the wait, up to a day. Limits apply per address, never per username, so nobody can lock you out by typing your username. XML-RPC sign-ins count too.', 'helix' ) } />
					<div className="hlx-f-shield__inline">
						<Select label={ __( 'Failed attempts', 'helix' ) } value={ String( draft.login_max ) } onChange={ ( v ) => d.set( 'login_max' )( parseInt( v, 10 ) ) } options={ [ 3, 4, 5, 8, 10, 20 ].map( ( n ) => ( { value: String( n ), label: String( n ) } ) ) } disabled={ ! draft.login_limit } />
						<Select label={ __( 'Within', 'helix' ) } value={ String( draft.login_window ) } onChange={ ( v ) => d.set( 'login_window' )( parseInt( v, 10 ) ) } options={ [ 5, 15, 30, 60, 240 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %d: minutes */ __( '%d minutes', 'helix' ), n ) } ) ) } disabled={ ! draft.login_limit } />
						<Select label={ __( 'First lockout', 'helix' ) } value={ String( draft.login_lockout ) } onChange={ ( v ) => d.set( 'login_lockout' )( parseInt( v, 10 ) ) } options={ [ 5, 15, 30, 60, 240 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %d: minutes */ __( '%d minutes', 'helix' ), n ) } ) ) } disabled={ ! draft.login_limit } />
					</div>
					<Checkbox label={ __( 'Use one error message for wrong usernames and wrong passwords', 'helix' ) } checked={ !! draft.login_generic_errors } onChange={ d.set( 'login_generic_errors' ) } help={ __( 'Stops the sign-in form from confirming which usernames exist.', 'helix' ) } />
				</Card>
			</Section>

			<Section title={ __( 'Built-in CAPTCHA', 'helix' ) } description={ __( 'No outside service and no puzzles: the browser does a short calculation (about half a second) that is cheap once but expensive for bots sending thousands of requests. Visitors without JavaScript answer a simple sum instead.', 'helix' ) }>
				<Card>
					<div className="hlx-f-shield__checks">
						<Checkbox label={ __( 'Sign-in form', 'helix' ) } checked={ !! draft.captcha_login } onChange={ d.set( 'captcha_login' ) } />
						<Checkbox label={ __( 'Registration form', 'helix' ) } checked={ !! draft.captcha_register } onChange={ d.set( 'captcha_register' ) } />
						<Checkbox label={ __( 'Lost password form', 'helix' ) } checked={ !! draft.captcha_lostpw } onChange={ d.set( 'captcha_lostpw' ) } />
					</div>
					<Select
						label={ __( 'Difficulty', 'helix' ) }
						value={ String( draft.captcha_bits ) }
						onChange={ ( v ) => d.set( 'captcha_bits' )( parseInt( v, 10 ) ) }
						options={ [
							{ value: '14', label: __( 'Light (fastest on old phones)', 'helix' ) },
							{ value: '16', label: __( 'Normal (recommended)', 'helix' ) },
							{ value: '18', label: __( 'Strong (about 4× slower)', 'helix' ) },
						] }
						help={ __( 'Covers wp-login.php only. Sign-ins through apps (application passwords) and XML-RPC are not affected.', 'helix' ) }
					/>
				</Card>
			</Section>

			<Section title={ __( 'Two-factor sign-in', 'helix' ) } description={ __( 'A 6-digit code from an authenticator app after the password. Codes are made on the phone; nothing is sent by SMS or to any outside service.', 'helix' ) }>
				<Card>
					<Toggle label={ __( 'Offer two-factor sign-in', 'helix' ) } checked={ !! draft.twofa } onChange={ d.set( 'twofa' ) } help={ __( 'Adds a “Two-factor sign-in” section to every user’s profile. Users who set it up are asked for a code at each sign-in. Nobody else is affected unless you require it below.', 'helix' ) } />
					<fieldset className="hlx-f-shield__roles" disabled={ ! draft.twofa }>
						<legend>{ __( 'Require for these roles', 'helix' ) }</legend>
						<p className="hlx-f-shield__muted hlx-f-shield__small">{ __( 'Users in these roles who have not set it up are walked through setup at their next sign-in, before they reach the dashboard.', 'helix' ) }</p>
						<div className="hlx-f-shield__checks">
							{ roles.map( ( r ) => (
								<Checkbox key={ r.value } label={ r.label } checked={ ( draft.twofa_roles || [] ).includes( r.value ) } onChange={ ( c ) => toggleRole( r.value, c ) } />
							) ) }
						</div>
					</fieldset>
					{ requireAdminsWithoutMe ? (
						<Callout tone="warning" title={ __( 'Set it up for yourself first', 'helix' ) }>
							{ __( 'You do not have two-factor yet. You will not be locked out: at your next sign-in you will be asked to scan a code. Doing it now on your profile is quicker.', 'helix' ) }
						</Callout>
					) : null }
					<div className="hlx-f-shield__me">
						<Icon name={ me.enabled ? 'shield-check' : 'key' } size={ 20 } />
						<div>
							<strong>{ me.enabled ? __( 'Your account uses two-factor', 'helix' ) : __( 'Your account does not use two-factor yet', 'helix' ) }</strong>
							<span className="hlx-f-shield__muted">
								{ me.enabled
									? sprintf( /* translators: %d: codes */ _n( '%d backup code left.', '%d backup codes left.', me.backup_left, 'helix' ), me.backup_left )
									: data.settings.twofa
										? __( 'Scan a QR code on your profile; it takes a minute.', 'helix' )
										: __( 'Save “Offer two-factor sign-in” first, then set it up on your profile.', 'helix' ) }
							</span>
						</div>
						<Button variant={ me.enabled ? 'ghost' : 'secondary' } size="sm" href={ me.profile_url } disabled={ ! data.settings.twofa }>
							{ me.enabled ? __( 'Manage', 'helix' ) : __( 'Set up on my profile', 'helix' ) }
						</Button>
					</div>
				</Card>
				{ data.settings.twofa ? <TwoFactorUsers roles={ roles } /> : null }
			</Section>

			<Section title={ __( 'New-device alerts', 'helix' ) }>
				<Card>
					<Toggle label={ __( 'Email administrators when they sign in from a new device', 'helix' ) } checked={ !! draft.new_device_email } onChange={ d.set( 'new_device_email' ) } help={ __( 'Once this or any other Shield protection is on, Helix remembers each administrator’s browsers with a cookie and writes a sign-in from an unknown one to the Security log. With this on, the administrator also gets an email (sent by this site, through its normal mail setup).', 'helix' ) } />
				</Card>
			</Section>
		</div>
	);
}

/* -------------------------------------------------------------------- log */

function EventDetail( { e } ) {
	const rows = [
		[ __( 'Reference', 'helix' ), e.ref ],
		[ __( 'When', 'helix' ), new Date( e.created_at ).toLocaleString() ],
		[ __( 'Type', 'helix' ), ( KINDS[ e.kind ] || { label: e.kind } ).label ],
		[ __( 'Rule', 'helix' ), ruleLabel( e.rule ) ],
		[ __( 'Result', 'helix' ), ( ACTIONS[ e.action ] || { label: e.action } ).label ],
		[ __( 'Address', 'helix' ), e.ip ],
		[ __( 'Request', 'helix' ), ( e.method ? e.method + ' ' : '' ) + e.uri ],
		[ __( 'User', 'helix' ), e.user_login ],
		[ __( 'Detail', 'helix' ), e.detail ],
		[ __( 'User agent', 'helix' ), e.ua ],
	].filter( ( r ) => r[ 1 ] );
	return (
		<dl className="hlx-f-shield__facts is-drawer">
			{ rows.map( ( r ) => (
				<div key={ r[ 0 ] }>
					<dt>{ r[ 0 ] }</dt>
					<dd>{ r[ 1 ] }</dd>
				</div>
			) ) }
		</dl>
	);
}

function LogTab( { params, settings } ) {
	const shell = useShell();
	const [ filterValues, , clear ] = useUrlFilters( [ 'kind', 'action' ], { search: 'q' } );
	const values = { ...params, ...filterValues };
	const page = Math.max( 1, parseInt( values.paged, 10 ) || 1 );
	const [ busy, setBusy ] = useState( false );
	const query = { page, per_page: 25, kind: values.kind || '', action: values.action || '', q: values.q || '', ip: values.ip || '', since: values.since ? parseInt( values.since, 10 ) : 0 };
	const list = useApi( () => request( '/shield/events', { query } ), [ JSON.stringify( query ) ] );
	const rows = ( list.data && list.data.items ) || [];
	const total = ( list.data && list.data.total ) || 0;
	const filtered = !! ( values.kind || values.action || values.q || values.ip || values.since );

	const filters = useMemo(
		() => [
			{ key: 'kind', label: __( 'Type', 'helix' ), multiple: true, options: Object.keys( KINDS ).map( ( k ) => ( { value: k, label: KINDS[ k ].label } ) ) },
			{ key: 'action', label: __( 'Result', 'helix' ), multiple: true, options: Object.keys( ACTIONS ).map( ( k ) => ( { value: k, label: ACTIONS[ k ].label } ) ) },
			{
				key: 'since',
				label: __( 'Period', 'helix' ),
				options: [
					{ value: '1', label: __( 'Last 24 hours', 'helix' ) },
					{ value: '7', label: __( 'Last 7 days', 'helix' ) },
					{ value: '30', label: __( 'Last 30 days', 'helix' ) },
				],
			},
		],
		[]
	);

	const exportCsv = () => {
		setBusy( true );
		const { page: _p, per_page: _pp, ...f } = query; // eslint-disable-line no-unused-vars
		request( '/shield/events/export', { query: f } )
			.then( ( res ) => {
				const blob = new window.Blob( [ res.csv ], { type: 'text/csv;charset=utf-8' } );
				const url = window.URL.createObjectURL( blob );
				const a = document.createElement( 'a' );
				a.href = url;
				a.download = res.filename || 'helix-security-log.csv';
				document.body.appendChild( a );
				a.click();
				a.remove();
				window.setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
				shell.toast.success( sprintf( /* translators: %d: rows */ _n( 'Exported %d event.', 'Exported %d events.', res.rows, 'helix' ), res.rows ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};

	const open = ( e ) =>
		shell.openDrawer( {
			title: ruleLabel( e.rule ),
			subtitle: e.ref,
			width: 520,
			content: <EventDetail e={ e } />,
			footer: e.ip ? (
				<Button variant="secondary" onClick={ () => { shell.closeDrawer(); setParams( { tab: 'log', ip: e.ip, paged: undefined } ); } }>
					{ __( 'Show everything from this address', 'helix' ) }
				</Button>
			) : null,
		} );

	return (
		<Card padding="none" className="hlx-f-shield__log">
			<div className="hlx-f-shield__log-bar">
				<FilterBar
					filters={ filters }
					values={ values }
					onChange={ ( partial ) => setParams( { ...partial, paged: undefined } ) }
					onClear={ () => {
						clear();
						setParams( { ip: undefined, since: undefined, paged: undefined } );
					} }
					search={ values.q || '' }
					searchKey="q"
					searchPlaceholder={ __( 'Search address, user, page or detail', 'helix' ) }
					resultCount={ list.data ? total : undefined }
					actions={
						<Button variant="secondary" size="sm" icon="download" loading={ busy } onClick={ exportCsv } disabled={ ! total }>
							{ __( 'Export CSV', 'helix' ) }
						</Button>
					}
				/>
				{ values.ip ? (
					<p className="hlx-f-shield__muted hlx-f-shield__small">
						{ sprintf( /* translators: %s: IP */ __( 'Showing events from %s.', 'helix' ), values.ip ) }{ ' ' }
						<Button variant="ghost" size="sm" onClick={ () => setParams( { ip: undefined, paged: undefined } ) }>
							{ __( 'Show all addresses', 'helix' ) }
						</Button>
					</p>
				) : null }
			</div>
			{ list.error && ! list.data ? <ErrorState error={ list.error } onRetry={ list.refetch } compact /> : null }
			<DataTable
				caption={ __( 'Security log', 'helix' ) }
				rowKey="id"
				rows={ rows }
				loading={ list.loading && ! list.data }
				skeletonRows={ 8 }
				page={ page }
				perPage={ 25 }
				total={ total }
				onPage={ ( p ) => setParams( { paged: p > 1 ? p : undefined } ) }
				onRowClick={ open }
				rowLabel={ ( e ) => sprintf( /* translators: 1: rule, 2: ref */ __( 'Open %1$s (%2$s)', 'helix' ), ruleLabel( e.rule ), e.ref ) }
				empty={
					filtered ? (
						<EmptyState compact illustration="search" title={ __( 'No events match these filters', 'helix' ) } action={ <Button onClick={ clear }>{ __( 'Clear filters', 'helix' ) }</Button> } />
					) : (
						<EmptyState
							compact
							title={ __( 'The security log is empty', 'helix' ) }
							description={ settings.firewall ? __( 'Blocked and logged requests, sign-ins and lockouts will appear here.', 'helix' ) : __( 'Sign-ins are recorded already. Turn on the firewall in log-only mode to see attack traffic here too.', 'helix' ) }
						/>
					)
				}
				columns={ [
					{ key: 'created_at', label: __( 'When', 'helix' ), width: '120px', render: ( e ) => <RelativeTime date={ e.created_at } /> },
					{
						key: 'rule',
						label: __( 'Event', 'helix' ),
						primary: true,
						render: ( e ) => (
							<span className="hlx-f-shield__event">
								<span className="hlx-f-shield__event-title">
									<Icon name={ ( KINDS[ e.kind ] || { icon: 'circle-dot' } ).icon } size={ 16 } />
									{ ruleLabel( e.rule ) }
								</span>
								<span className="hlx-f-shield__muted hlx-f-shield__clip" title={ e.detail || e.uri }>
									{ e.detail || e.uri }
								</span>
							</span>
						),
					},
					{ key: 'action', label: __( 'Result', 'helix' ), width: '130px', render: ( e ) => <ActionBadge action={ e.action } /> },
					{ key: 'ip', label: __( 'Address', 'helix' ), width: '150px', render: ( e ) => <code className="hlx-f-shield__mono">{ e.ip || '—' }</code> },
					{ key: 'user_login', label: __( 'User', 'helix' ), width: '120px', render: ( e ) => e.user_login || <span className="hlx-f-shield__muted">—</span> },
				] }
			/>
		</Card>
	);
}

/* -------------------------------------------------------------------- page */

const BLOCKING_KEYS = [ 'login_limit', 'captcha_login', 'twofa' ];

export default function ShieldPage( { params = {} } ) {
	const shell = useShell();
	const tab = [ 'overview', 'firewall', 'login', 'log' ].includes( params.tab ) ? params.tab : 'overview';
	const summary = useApi( () => request( '/shield/summary' ), [] );
	const data = summary.data;
	const d = useDraft( data && data.settings );
	const [ saving, setSaving ] = useState( false );
	const [ saveError, setSaveError ] = useState( '' );
	const [ recoveryUrl, setRecoveryUrl ] = useState( '' );

	useEffect( () => {
		shell.setPageTitle( __( 'Shield', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const save = async () => {
		const changes = {};
		d.dirtyKeys.forEach( ( k ) => {
			changes[ k ] = d.draft[ k ];
		} );
		const turningOnBlock =
			BLOCKING_KEYS.some( ( k ) => changes[ k ] === true ) ||
			Object.keys( changes ).some( ( k ) => ( /^rule_|^rate_(xmlrpc|rest|404)$/.test( k ) && changes[ k ] === 'block' ) ) ||
			( changes.firewall === true && Object.keys( d.draft ).some( ( k ) => /^rule_/.test( k ) && d.draft[ k ] === 'block' && k !== 'rule_blocklist' ) );
		if ( turningOnBlock ) {
			const ok = await shell.confirm( {
				title: __( 'Switch on blocking?', 'helix' ),
				message: __( 'Some requests or sign-ins will now be refused. Your current address is allow-listed automatically, and if you do not have a recovery link yet one is shown right after saving. Check the Security log over the next days for real visitors being caught.', 'helix' ),
				confirmLabel: __( 'Save and switch on', 'helix' ),
			} );
			if ( ! ok ) {
				return;
			}
		}
		setSaving( true );
		setSaveError( '' );
		request( '/shield/settings', { method: 'POST', data: changes } )
			.then( ( next ) => {
				summary.setData( next );
				if ( next.recovery_url ) {
					setRecoveryUrl( next.recovery_url );
				}
				shell.toast.success( __( 'Shield settings saved.', 'helix' ) );
				shell.bus.emit( 'refresh:/rating' );
			} )
			.catch( ( e ) => {
				setSaveError( errorMessage( e ) );
				shell.toast.error( errorMessage( e ) );
			} )
			.finally( () => setSaving( false ) );
	};

	const state = protectionState( data );

	let body;
	if ( summary.error && ! data ) {
		body = <ErrorState error={ summary.error } onRetry={ summary.refetch } />;
	} else if ( ! data || ! d.draft ) {
		body = (
			<div className="hlx-f-shield__stack">
				<Grid min={ 180 } gap={ 4 }>
					{ [ 0, 1, 2, 3 ].map( ( i ) => (
						<Skeleton key={ i } height={ 92 } radius={ 12 } />
					) ) }
				</Grid>
				<SkeletonCard lines={ 6 } />
			</div>
		);
	} else {
		body = (
			<>
				{ data.disabled ? (
					<Callout tone="warning" title={ __( 'Shield is paused by HELIX_DISABLE_SHIELD', 'helix' ) }>
						{ __( 'wp-config.php defines HELIX_DISABLE_SHIELD, so no rule, limit, CAPTCHA or two-factor check runs. Settings can still be edited. Remove the line to resume.', 'helix' ) }
					</Callout>
				) : null }
				{ data.host && data.host.wpcom && tab === 'overview' ? (
					<Callout tone="info" title={ __( 'Running on WordPress.com', 'helix' ) }>
						{ __( 'WordPress.com already provides edge brute-force protection, malware scanning with Jetpack and a hardened server. Shield adds application rules, sign-in limits and two-factor on top, and never writes files there.', 'helix' ) }
					</Callout>
				) : null }
				<Tabs
					label={ __( 'Shield sections', 'helix' ) }
					selected={ tab }
					onSelect={ ( id ) => setParams( { tab: id === 'overview' ? undefined : id, kind: undefined, action: undefined, q: undefined, ip: undefined, since: undefined, paged: undefined } ) }
					tabs={ [
						{ id: 'overview', label: __( 'Overview', 'helix' ), icon: 'activity' },
						{ id: 'firewall', label: __( 'Firewall', 'helix' ), icon: 'shield' },
						{ id: 'login', label: __( 'Login protection', 'helix' ), icon: 'log-in' },
						{ id: 'log', label: __( 'Security log', 'helix' ), icon: 'list' },
					] }
				>
					{ ( current ) => {
						if ( current === 'firewall' ) {
							return <FirewallTab data={ data } d={ d } refetch={ summary.refetch } />;
						}
						if ( current === 'login' ) {
							return <LoginTab data={ data } d={ d } />;
						}
						if ( current === 'log' ) {
							return <LogTab params={ params } settings={ data.settings } />;
						}
						return <OverviewTab data={ data } refetch={ summary.refetch } onRecovery={ setRecoveryUrl } />;
					} }
				</Tabs>
				<SaveBar dirty={ d.dirtyKeys } saving={ saving } onSave={ save } onReset={ () => { d.reset(); setSaveError( '' ); } } error={ saveError } />
			</>
		);
	}

	return (
		<div className="hlx-f-shield">
			<PageHeader
				title={ __( 'Firewall and login protection', 'helix' ) }
				description={ __( 'Application firewall, rate limits, sign-in limits, two-factor and a built-in CAPTCHA. Everything starts switched off and every change can be undone.', 'helix' ) }
				icon="shield"
				badge={ state ? <Badge tone={ state.tone }>{ state.label }</Badge> : null }
				actions={
					tab !== 'log' ? (
						<Button variant="secondary" icon="list" onClick={ () => setParams( { tab: 'log' } ) }>
							{ __( 'Security log', 'helix' ) }
						</Button>
					) : null
				}
			/>
			{ body }
			<RecoveryModal url={ recoveryUrl } onClose={ () => setRecoveryUrl( '' ) } />
		</div>
	);
}
