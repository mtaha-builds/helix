/**
 * Hardening & fix center: reversible rules (all off by default), detection of
 * protections already provided elsewhere, copy-only server snippets, login
 * limiter settings and lockouts.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	Tag,
	Callout,
	Toggle,
	CodeBlock,
	RelativeTime,
	DataTable,
	EmptyState,
	ErrorState,
	Skeleton,
	Input,
	Tooltip,
} from '../../components';
import { useApi, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import mntApi from './api';

const RISK = {
	low: { tone: 'neutral', label: __( 'Low risk', 'helix' ) },
	medium: { tone: 'warning', label: __( 'Medium risk', 'helix' ) },
	high: { tone: 'danger', label: __( 'High risk', 'helix' ) },
};

const HANDLED_BY = {
	theme: __( 'Handled by the theme or a plugin', 'helix' ),
	plugin: __( 'Handled by a plugin', 'helix' ),
	host: __( 'Handled by the host', 'helix' ),
	config: __( 'Set in wp-config.php', 'helix' ),
	server: __( 'Handled by the server', 'helix' ),
	site: __( 'Already unavailable', 'helix' ),
};

const PROBED = [ 'headers', 'user_enum' ];

function StatusTags( { rule, probing } ) {
	const tags = [];
	if ( rule.applied ) {
		tags.push( <Tag key="on" tone="success" dot>{ __( 'On', 'helix' ) }</Tag> );
	} else if ( rule.enabled ) {
		tags.push( <Tag key="paused" tone="warning" dot>{ __( 'On, not applied', 'helix' ) }</Tag> );
	}
	if ( rule.blocked && ! rule.enabled ) {
		tags.push( <Tag key="blocked" tone="neutral" icon="lock">{ __( 'Not available here', 'helix' ) }</Tag> );
	}
	if ( rule.handled ) {
		tags.push(
			<Tooltip key="handled" content={ rule.handled.note }>
				<Tag tone="info" icon="check">
					{ rule.handled.partial ? __( 'Partly handled elsewhere', 'helix' ) : HANDLED_BY[ rule.handled.by ] || __( 'Handled elsewhere', 'helix' ) }
				</Tag>
			</Tooltip>
		);
	} else if ( probing && PROBED.indexOf( rule.id ) !== -1 && ! rule.enabled ) {
		tags.push( <Tag key="probe" tone="neutral">{ __( 'Checking…', 'helix' ) }</Tag> );
	}
	const risk = RISK[ rule.risk ] || RISK.low;
	tags.push( <Tag key="risk" tone={ risk.tone }>{ risk.label }</Tag> );
	return <span className="hlx-f-maintenance__tags">{ tags }</span>;
}

function RuleRow( { rule, probing, busy, onToggle } ) {
	const [ open, setOpen ] = useState( false );
	const panelId = 'hlx-mnt-rule-' + rule.id;
	const disabled = busy || ( !! rule.blocked && ! rule.enabled );
	return (
		<li className={ 'hlx-f-maintenance__rule' + ( rule.applied ? ' is-on' : '' ) }>
			<div className="hlx-f-maintenance__rule-main">
				<Toggle
					label={ rule.title }
					hideLabel
					checked={ !! rule.enabled }
					disabled={ disabled }
					onChange={ ( v ) => onToggle( rule, v ) }
				/>
				<div className="hlx-f-maintenance__rule-text">
					<div className="hlx-f-maintenance__row-title">
						<h4>{ rule.title }</h4>
						<StatusTags rule={ rule } probing={ probing } />
					</div>
					<p className="hlx-f-maintenance__row-desc">{ rule.summary }</p>
					{ rule.blocked ? (
						<p className="hlx-f-maintenance__blocked">
							{ rule.blocked }
						</p>
					) : null }
					{ rule.warnings && rule.warnings.length ? (
						<ul className="hlx-f-maintenance__warnings">
							{ rule.warnings.map( ( w ) => (
								<li key={ w }>{ w }</li>
							) ) }
						</ul>
					) : null }
				</div>
				<Button
					size="sm"
					variant="ghost"
					iconRight={ open ? 'chevron-up' : 'chevron-down' }
					aria-expanded={ open }
					aria-controls={ panelId }
					onClick={ () => setOpen( ! open ) }
				>
					{ __( 'Details', 'helix' ) }
				</Button>
			</div>
			{ open ? (
				<div id={ panelId } className="hlx-f-maintenance__rule-panel">
					<dl className="hlx-f-maintenance__dl">
						<dt>{ __( 'Why', 'helix' ) }</dt>
						<dd>{ rule.why }</dd>
						<dt>{ __( 'What changes', 'helix' ) }</dt>
						<dd>{ rule.changes }</dd>
						<dt>{ __( 'Risk', 'helix' ) }</dt>
						<dd>{ rule.risk_text }</dd>
						{ rule.handled ? (
							<>
								<dt>{ __( 'Already in place', 'helix' ) }</dt>
								<dd>{ rule.handled.note }</dd>
							</>
						) : null }
						{ rule.changed ? (
							<>
								<dt>{ __( 'Last changed', 'helix' ) }</dt>
								<dd>
									<RelativeTime date={ rule.changed.at } />
									{ rule.changed.user ? ' · ' + rule.changed.user : '' }
								</dd>
							</>
						) : null }
					</dl>
					{ rule.snippets && rule.snippets.length ? (
						<div className="hlx-f-maintenance__snippets">
							<p className="hlx-f-maintenance__footnote">
								{ rule.snippet_note || __( 'Optional server-level equivalent. Helix never edits these files; copy the snippet if you prefer to apply it yourself.', 'helix' ) }
							</p>
							{ rule.snippets.map( ( s ) => (
								<CodeBlock key={ s.label } code={ s.code } language={ s.lang } label={ s.label } maxHeight={ 200 } />
							) ) }
						</div>
					) : null }
				</div>
			) : null }
		</li>
	);
}

function LoginPanel( { status, onSaved } ) {
	const shell = useShell();
	const [ form, setForm ] = useState( status.login );
	const [ saving, setSaving ] = useState( false );
	const [ page, setPage ] = useState( 1 );
	const { data, loading, error, refetch } = useApi( () => mntApi.lockouts( { page, per_page: 20 } ), [ page ] );
	useEffect( () => setForm( status.login ), [ JSON.stringify( status.login ) ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const rule = status.rules.find( ( r ) => r.id === 'login_limit' );
	if ( ! rule || ( rule.blocked && ! rule.enabled ) ) {
		return null;
	}
	const save = ( e ) => {
		e.preventDefault();
		setSaving( true );
		mntApi
			.loginSettings( {
				attempts: parseInt( form.attempts, 10 ),
				window: parseInt( form.window, 10 ),
				lockout: parseInt( form.lockout, 10 ),
			} )
			.then( () => {
				shell.toast.success( __( 'Login limiter settings saved.', 'helix' ) );
				onSaved();
			} )
			.catch( ( err ) => shell.toast.error( errorMessage( err ) ) )
			.finally( () => setSaving( false ) );
	};
	const unlock = ( id ) =>
		mntApi
			.unlock( id )
			.then( ( res ) => {
				shell.toast.success(
					res.unlocked
						? __( 'Unlocked.', 'helix' )
						: __( 'Nothing to unlock.', 'helix' )
				);
				refetch();
			} )
			.catch( ( err ) => shell.toast.error( errorMessage( err ) ) );
	const items = ( data && data.items ) || [];
	return (
		<Card padding="none" className="hlx-f-maintenance__login">
			<CardHeader
				title={ __( 'Login limiter', 'helix' ) }
				subtitle={ rule.applied ? __( 'Counting failed logins now.', 'helix' ) : __( 'Settings apply once the rule is switched on.', 'helix' ) }
				actions={
					<Button size="sm" variant="secondary" icon="unlock" onClick={ () => unlock( 0 ) } disabled={ ! data || ! data.active }>
						{ __( 'Unlock all', 'helix' ) }
					</Button>
				}
			/>
			<form className="hlx-f-maintenance__login-form" onSubmit={ save }>
				<Input type="number" min={ 3 } max={ 20 } label={ __( 'Failed attempts allowed', 'helix' ) } value={ form.attempts } onChange={ ( v ) => setForm( { ...form, attempts: v } ) } />
				<Input type="number" min={ 5 } max={ 120 } label={ __( 'Counting window', 'helix' ) } suffix={ __( 'min', 'helix' ) } value={ form.window } onChange={ ( v ) => setForm( { ...form, window: v } ) } />
				<Input type="number" min={ 5 } max={ 1440 } label={ __( 'Lockout length', 'helix' ) } suffix={ __( 'min', 'helix' ) } value={ form.lockout } onChange={ ( v ) => setForm( { ...form, lockout: v } ) } />
				<Button type="submit" variant="primary" loading={ saving }>
					{ __( 'Save', 'helix' ) }
				</Button>
			</form>
			{ error && ! data ? (
				<ErrorState error={ error } onRetry={ refetch } title={ __( 'Could not load lockouts', 'helix' ) } />
			) : (
				<DataTable
					caption={ __( 'Recent login failures and lockouts', 'helix' ) }
					loading={ loading && ! data }
					rows={ items }
					page={ page }
					perPage={ 20 }
					total={ ( data && data.total ) || 0 }
					onPage={ setPage }
					columns={ [
						{
							key: 'visitor',
							label: __( 'Address (hashed)', 'helix' ),
							primary: true,
							render: ( r ) => (
								<span className="hlx-f-maintenance__table-name">
									<code>{ r.visitor }</code>
									{ r.is_you ? <Tag tone="brand">{ __( 'You', 'helix' ) }</Tag> : null }
								</span>
							),
						},
						{ key: 'locked', label: __( 'State', 'helix' ), render: ( r ) => ( r.locked ? <Tag tone="danger" dot>{ __( 'Locked', 'helix' ) }</Tag> : <Tag tone="neutral">{ __( 'Watching', 'helix' ) }</Tag> ) },
						{ key: 'failures', label: __( 'Recent failures', 'helix' ), numeric: true },
						{ key: 'lockouts', label: __( 'Lockouts', 'helix' ), numeric: true },
						{ key: 'locked_until', label: __( 'Locked until', 'helix' ), render: ( r ) => ( r.locked ? <RelativeTime date={ r.locked_until } /> : '—' ) },
						{ key: 'updated_at', label: __( 'Last attempt', 'helix' ), render: ( r ) => <RelativeTime date={ r.updated_at } /> },
						{
							key: 'act',
							label: __( 'Actions', 'helix' ),
							hideLabel: true,
							align: 'right',
							render: ( r ) => ( r.locked || r.failures ? (
								<Button size="sm" variant="ghost" onClick={ () => unlock( r.id ) } aria-label={ sprintf( /* translators: %s: hash */ __( 'Unlock %s', 'helix' ), r.visitor ) }>
									{ __( 'Unlock', 'helix' ) }
								</Button>
							) : null ),
						},
					] }
					empty={
						<EmptyState
							compact
							illustration="success"
							title={ __( 'No failed logins recorded', 'helix' ) }
							description={ rule.applied ? __( 'Failed attempts appear here as hashed addresses. Raw IP addresses are never stored.', 'helix' ) : __( 'Switch on Limit login attempts to start counting failures.', 'helix' ) }
						/>
					}
				/>
			) }
			<div className="hlx-f-maintenance__escape">
				<Callout tone="neutral" title={ __( 'If you lock yourself out', 'helix' ) }>
					{ __( 'Add this line to wp-config.php to pause the limiter, or rename the helix plugin folder over SFTP, or wait for the lockout to end:', 'helix' ) }
					<CodeBlock code="define( 'HELIX_DISABLE_LOGIN_GUARD', true );" language="php" />
				</Callout>
			</div>
		</Card>
	);
}

export default function HardeningPage() {
	const shell = useShell();
	const { data, error, loading, refetch, setData } = useApi( () => mntApi.hardening( false ), [] );
	const [ probing, setProbing ] = useState( true );
	const [ busy, setBusy ] = useState( '' );

	const probe = () => {
		setProbing( true );
		mntApi
			.hardening( true )
			.then( ( d ) => setData( d ) )
			.catch( () => {} )
			.finally( () => setProbing( false ) );
	};

	const probed = useRef( false );
	useEffect( () => {
		shell.setPageTitle( __( 'Hardening', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps
	useEffect( () => {
		if ( data && ! probed.current ) {
			probed.current = true;
			probe();
		}
	}, [ data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const apply = ( rule, enabled ) => {
		setBusy( rule.id );
		return mntApi
			.setRule( rule.id, enabled )
			.then( ( d ) => {
				setData( d );
				const msg = enabled
					? sprintf( /* translators: %s: rule */ __( '%s is on.', 'helix' ), rule.title )
					: sprintf( /* translators: %s: rule */ __( '%s is off.', 'helix' ), rule.title );
				shell.undoToast( msg, () => apply( rule, ! enabled ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	const toggle = ( rule, enabled ) => {
		if ( enabled && rule.risk !== 'low' ) {
			shell
				.confirm( {
					title: sprintf( /* translators: %s: rule */ __( 'Switch on “%s”?', 'helix' ), rule.title ),
					message: (
						<>
							<p>{ rule.changes }</p>
							<p><strong>{ __( 'Risk:', 'helix' ) }</strong> { rule.risk_text }</p>
							{ ( rule.warnings || [] ).map( ( w ) => <p key={ w }>{ w }</p> ) }
						</>
					),
					confirmLabel: __( 'Switch on', 'helix' ),
				} )
				.then( ( ok ) => ok && apply( rule, true ) );
			return;
		}
		apply( rule, enabled );
	};

	const revert = () => {
		shell
			.confirm( {
				title: __( 'Switch every rule off?', 'helix' ),
				message: __( 'All Helix hardening rules stop applying immediately. Nothing else on the site changes.', 'helix' ),
				confirmLabel: __( 'Revert all', 'helix' ),
				danger: true,
			} )
			.then( ( ok ) => {
				if ( ! ok ) {
					return;
				}
				mntApi
					.revertAll()
					.then( ( d ) => {
						setData( d );
						shell.toast.success( __( 'All hardening rules are off.', 'helix' ) );
					} )
					.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
			} );
	};

	const rules = ( data && data.rules ) || [];
	const onCount = data ? data.on_count : 0;

	return (
		<div className="hlx-f-maintenance">
			<PageHeader
				title={ __( 'Hardening', 'helix' ) }
				description={ __( 'Optional protections you can switch on one at a time. Each rule starts off, works through WordPress hooks only (no files are edited) and stops the moment you switch it off.', 'helix' ) }
				actions={
					<Button variant="secondary" icon="rotate-ccw" onClick={ revert } disabled={ ! onCount }>
						{ __( 'Revert all', 'helix' ) }
					</Button>
				}
			/>
			{ data && data.killed ? (
				<Callout tone="warning" title={ __( 'Hardening is paused', 'helix' ) }>
					{ __( 'HELIX_DISABLE_HARDENING is set in wp-config.php, so no rule is applied. Remove the line to resume.', 'helix' ) }
				</Callout>
			) : null }
			{ data && data.wpcom ? (
				<Callout tone="info" title={ __( 'Running on WordPress.com', 'helix' ) }>
					{ __( 'The host already manages the web server, login protection and core updates. Rules that would conflict with Jetpack or the platform are not available, and server snippets are shown for reference only.', 'helix' ) }
				</Callout>
			) : null }
			{ error && ! data ? (
				<Card>
					<ErrorState error={ error } onRetry={ refetch } title={ __( 'Could not load hardening rules', 'helix' ) } />
				</Card>
			) : (
				<Card padding="none">
					<CardHeader
						title={ __( 'Rules', 'helix' ) }
						subtitle={
							data
								? sprintf(
									/* translators: 1: rules on, 2: total */
									__( '%1$d of %2$d switched on', 'helix' ),
									onCount,
									rules.length
								)
								: null
						}
						actions={
							<Button size="sm" variant="ghost" icon="refresh" loading={ probing && !! data } onClick={ probe }>
								{ __( 'Re-check', 'helix' ) }
							</Button>
						}
					/>
					{ loading && ! data ? (
						<ul className="hlx-f-maintenance__rows">
							{ [ 0, 1, 2, 3, 4 ].map( ( i ) => (
								<li key={ i } className="hlx-f-maintenance__rule">
									<div className="hlx-f-maintenance__skeleton-row">
										<Skeleton width="35%" height={ 14 } />
										<Skeleton width="70%" height={ 12 } />
									</div>
								</li>
							) ) }
						</ul>
					) : (
						<ul className="hlx-f-maintenance__rows">
							{ rules.map( ( rule ) => (
								<RuleRow key={ rule.id } rule={ rule } probing={ probing } busy={ busy === rule.id } onToggle={ toggle } />
							) ) }
						</ul>
					) }
				</Card>
			) }
			{ data ? <LoginPanel status={ data } onSaved={ refetch } /> : null }
		</div>
	);
}
