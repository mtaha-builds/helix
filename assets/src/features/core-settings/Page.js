/**
 * Settings, in tabs synced to ?tab=: General (error capture, test email),
 * Scans, Privacy & external checks (with a disclosure of every outside
 * request), Appearance, Features (enable/disable with tier tags), Feature
 * settings (components registered by features) and Data & uninstall.
 */
import { Component, Suspense, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardHeader,
	Icon,
	Link,
	PageHeader,
	Reveal,
	SkeletonCard,
	TextField,
	useToast,
	Tabs,
	SegmentedControl,
	Toggle,
	Tag,
	EarlyAccessTag,
	Callout,
	ErrorState,
	Skeleton,
} from '../../components';
import {
	api,
	request,
	useApi,
	useRoute,
	setParams,
	errorMessage,
	formatDateTime,
} from '../../app';
import { setThemePreference } from '../../app/theme';
import { getFeatures } from '../../app/features';
import useSettingsForm from './useSettingsForm';
import { SaveBar, SettingNumber, SettingToggle } from './fields';
import { UnavailableCard } from '../core-snapshots/parts';
import './style.scss';

const KEYS = [
	'external_checks',
	'log_max_mb',
	'capture_php_errors',
	'capture_js_errors',
	'redact_emails',
	'share_links_enabled',
	'share_link_hours',
	'retention_days',
	'max_snapshots',
	'delete_data_on_uninstall',
	'appearance',
];

const TAB_IDS = [ 'general', 'scans', 'privacy', 'appearance', 'features', 'feature-settings', 'data' ];

const EXTERNAL_REQUESTS = [
	{
		host: 'api.wordpress.org',
		what: __( 'Core file checksums, plugin and theme version information.', 'helix' ),
	},
	{
		host: 'downloads.wordpress.org',
		what: __( 'Reference copies used to compare plugin files, when a check needs them.', 'helix' ),
	},
	{
		host: __( 'DNS resolvers', 'helix' ),
		what: __( 'SPF, DKIM and DMARC lookups for your domain in the email checks.', 'helix' ),
	},
	{
		host: __( 'Vulnerability feed', 'helix' ),
		what: __( 'Only when a vulnerability feature is on: the slugs and versions of installed plugins and themes.', 'helix' ),
	},
];

const EMAIL_RE = /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]+$/;

function PrivacyNote( { children } ) {
	return (
		<p className="hlx-setting-note">
			<Icon name="lock" size={ 14 } />
			<span>{ children }</span>
		</p>
	);
}

function TestEmail() {
	const [ to, setTo ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ sending, setSending ] = useState( false );
	const [ result, setResult ] = useState( null );

	const send = async ( e ) => {
		e.preventDefault();
		const addr = to.trim();
		if ( ! EMAIL_RE.test( addr ) ) {
			setError( __( 'Enter one valid email address.', 'helix' ) );
			return;
		}
		setError( '' );
		setSending( true );
		setResult( null );
		try {
			const res = await api.sendTestEmail( addr );
			setResult( {
				ok: !! ( res && res.sent ),
				message:
					res && res.sent
						? sprintf(
								/* translators: %s: email address */
								__(
									'WordPress accepted the message for %s. Check that inbox (and spam folder) to confirm delivery.',
									'helix'
								),
								addr
							)
						: ( res && res.error ) ||
							__(
								'WordPress could not send the message.',
								'helix'
							),
				at: new Date(),
			} );
		} catch ( err ) {
			setResult( {
				ok: false,
				message: errorMessage(
					err,
					__( 'The test email could not be sent.', 'helix' )
				),
				at: new Date(),
			} );
		}
		setSending( false );
	};

	return (
		<Card className="hlx-settings-tool">
			<CardHeader
				title={ __( 'Send test email', 'helix' ) }
				subtitle={ __(
					'Checks that this site can send email with wp_mail(). Nothing is sent until you press the button. Limited to 5 per hour.',
					'helix'
				) }
				icon="mail"
			/>
			<form
				className="hlx-settings-tool__form"
				onSubmit={ send }
				noValidate
			>
				<TextField
					label={ __( 'Send to', 'helix' ) }
					type="email"
					autoComplete="email"
					placeholder={ __( 'name@example.com', 'helix' ) }
					value={ to }
					onChange={ ( v ) => {
						setTo( v );
						setError( '' );
					} }
					error={ error }
					help={ __(
						'Type the address yourself; Helix never sends to addresses it finds on the site.',
						'helix'
					) }
				/>
				<Button
					type="submit"
					variant="secondary"
					icon="mail"
					loading={ sending }
					disabled={ ! to.trim() }
				>
					{ __( 'Send test email', 'helix' ) }
				</Button>
			</form>
			<div role="status" aria-live="polite">
				{ result ? (
					<div
						className={
							'hlx-notice hlx-settings-tool__result ' +
							( result.ok
								? 'hlx-notice--success'
								: 'hlx-notice--error' )
						}
					>
						<Icon
							name={
								result.ok ? 'check-circle' : 'alert-octagon'
							}
							size={ 18 }
						/>
						<span>
							{ result.message }{ ' ' }
							<span className="hlx-settings-tool__time">
								{ formatDateTime( result.at ) }
							</span>
						</span>
					</div>
				) : null }
			</div>
		</Card>
	);
}


class SettingsBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { error: null };
	}
	static getDerivedStateFromError( error ) {
		return { error };
	}
	render() {
		if ( this.state.error ) {
			return (
				<Callout tone="danger" title={ __( 'These settings could not be displayed', 'helix' ) }>
					{ String( this.state.error.message || this.state.error ) }
				</Callout>
			);
		}
		return this.props.children;
	}
}

function TierTag( { tier } ) {
	return tier === 'early-access' ? (
		<EarlyAccessTag />
	) : (
		<Tag tone="neutral">{ __( 'Core', 'helix' ) }</Tag>
	);
}

function FeaturesPanel() {
	const toast = useToast();
	const { data, error, loading, refetch, setData } = useApi( () => request( '/features' ), [] );
	const [ busy, setBusy ] = useState( '' );
	const items = ( data && data.items ) || [];

	const toggle = async ( f, enabled ) => {
		setBusy( f.id );
		try {
			const row = await request( '/features/' + encodeURIComponent( f.id ), {
				method: 'POST',
				data: { enabled },
			} );
			setData( {
				...data,
				items: items.map( ( x ) => ( x.id === f.id ? { ...x, ...( row || {} ), enabled } : x ) ),
			} );
			toast.show(
				enabled
					? sprintf( /* translators: %s: feature title */ __( '%s turned on.', 'helix' ), f.title )
					: sprintf( /* translators: %s: feature title */ __( '%s turned off.', 'helix' ), f.title ),
				{
					type: 'success',
					action: {
						label: __( 'Reload', 'helix' ),
						onClick: () => window.location.reload(),
					},
				}
			);
		} catch ( e ) {
			toast.error( errorMessage( e, __( 'The feature could not be changed.', 'helix' ) ) );
		}
		setBusy( '' );
	};

	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	return (
		<Card className="hlx-settings-group hlx-settings-features">
			<CardHeader
				title={ __( 'Features', 'helix' ) }
				subtitle={ __(
					'Every feature is free. Turning one off stops its checks, background jobs and pages; its data is kept. Reload the page to update the navigation.',
					'helix'
				) }
				icon="puzzle"
			/>
			{ loading && ! data ? <Skeleton lines={ 6 } /> : null }
			<ul className="hlx-feature-list">
				{ items.map( ( f ) => (
					<li key={ f.id } className="hlx-feature-row">
						<div className="hlx-feature-row__text">
							<p className="hlx-feature-row__title">
								<span>{ f.title }</span>
								<TierTag tier={ f.tier } />
							</p>
							{ f.description ? (
								<p className="hlx-muted hlx-feature-row__desc">{ f.description }</p>
							) : null }
							{ f.error ? (
								<p className="hlx-feature-row__error" role="note">
									<Icon name="alert-triangle" size={ 16 } />
									<span>
										{ __( 'This feature failed to load and was skipped:', 'helix' ) } { f.error }
									</span>
								</p>
							) : null }
						</div>
						<Toggle
							label={ sprintf( /* translators: %s: feature title */ __( 'Enable %s', 'helix' ), f.title ) }
							hideLabel
							checked={ f.enabled !== false }
							disabled={ busy === f.id }
							onChange={ ( v ) => toggle( f, v ) }
						/>
					</li>
				) ) }
			</ul>
		</Card>
	);
}

function FeatureSettingsPanel() {
	const { settings } = getFeatures();
	const list = ( settings || [] ).filter( ( s ) => s && s.component );
	const [ current, setCurrent ] = useState( list[ 0 ] ? list[ 0 ].feature : '' );
	if ( ! list.length ) {
		return (
			<Card>
				<p className="hlx-muted">
					{ __( 'No enabled feature has its own settings.', 'helix' ) }
				</p>
			</Card>
		);
	}
	const active = list.find( ( s ) => s.feature === current ) || list[ 0 ];
	const View = active.component;
	return (
		<div className="hlx-feature-settings">
			<nav className="hlx-feature-settings__nav" aria-label={ __( 'Feature settings', 'helix' ) }>
				{ list.map( ( s ) => (
					<button
						key={ s.feature }
						type="button"
						className={ 'hlx-feature-settings__item' + ( s === active ? ' is-active' : '' ) }
						aria-current={ s === active ? 'page' : undefined }
						onClick={ () => setCurrent( s.feature ) }
					>
						{ s.icon ? <Icon name={ s.icon } size={ 16 } /> : null }
						<span>{ s.title }</span>
						{ s.tier === 'early-access' ? <EarlyAccessTag /> : null }
					</button>
				) ) }
			</nav>
			<div className="hlx-feature-settings__body">
				<SettingsBoundary key={ active.feature }>
					<Suspense fallback={ <SkeletonCard lines={ 5 } /> }>
						<View />
					</Suspense>
				</SettingsBoundary>
			</div>
		</div>
	);
}

function Disclosure( { on } ) {
	return (
		<Card className="hlx-settings-group">
			<CardHeader
				title={ __( 'What Helix contacts', 'helix' ) }
				subtitle={
					on
						? __( 'External checks are on. These are the only outside requests Helix makes:', 'helix' )
						: __( 'External checks are off. Helix makes no outside requests; the checks below are skipped.', 'helix' )
				}
				icon="globe"
			/>
			<table className="hlx-disclosure">
				<caption className="screen-reader-text">{ __( 'Outside requests', 'helix' ) }</caption>
				<thead>
					<tr>
						<th scope="col">{ __( 'Destination', 'helix' ) }</th>
						<th scope="col">{ __( 'What is requested', 'helix' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ EXTERNAL_REQUESTS.map( ( r ) => (
						<tr key={ r.host }>
							<td><code>{ r.host }</code></td>
							<td>{ r.what }</td>
						</tr>
					) ) }
				</tbody>
			</table>
			<PrivacyNote>
				{ __(
					'No visitor data, content, user data or credentials are ever sent. Loopback checks to your own site stay on your server.',
					'helix'
				) }
			</PrivacyNote>
		</Card>
	);
}

function AppearancePanel( { form } ) {
	const value = form.draft.appearance || 'auto';
	const change = ( v ) => {
		form.set( 'appearance', v );
		setThemePreference( v );
	};
	return (
		<Card className="hlx-settings-group">
			<CardHeader
				title={ __( 'Appearance', 'helix' ) }
				subtitle={ __( 'Applies to the Helix screens only. System follows your operating system setting.', 'helix' ) }
				icon="contrast"
			/>
			<SegmentedControl
				label={ __( 'Theme', 'helix' ) }
				value={ value }
				onChange={ change }
				options={ [
					{ value: 'auto', label: __( 'System', 'helix' ), icon: 'monitor' },
					{ value: 'light', label: __( 'Light', 'helix' ), icon: 'sun' },
					{ value: 'dark', label: __( 'Dark', 'helix' ), icon: 'moon' },
				] }
			/>
		</Card>
	);
}

export default function Settings( { params } ) {
	const toast = useToast();
	const route = useRoute();
	const form = useSettingsForm( KEYS );
	const p = params || route.params || {};
	const tab = TAB_IDS.indexOf( p.tab ) !== -1 ? p.tab : 'general';

	const submit = async ( e ) => {
		e.preventDefault();
		const ok = await form.save();
		if ( ok ) {
			toast.success( __( 'Settings saved.', 'helix' ) );
		}
	};

	const formTab = ( content ) => {
		if ( form.error && ! form.settings ) {
			return <UnavailableCard error={ form.error } />;
		}
		if ( ! form.settings ) {
			return (
				<div className="hlx-grid hlx-grid--2">
					<SkeletonCard lines={ 4 } />
					<SkeletonCard lines={ 4 } />
				</div>
			);
		}
		const d = form.draft;
		return (
			<form className="hlx-stack hlx-stack--lg" onSubmit={ submit } noValidate>
				<div className="hlx-grid hlx-grid--2 hlx-settings-grid">{ content( d ) }</div>
				<SaveBar form={ form } />
			</form>
		);
	};

	const tabs = [
		{
			id: 'general',
			label: __( 'General', 'helix' ),
			content: (
				<div className="hlx-stack hlx-stack--lg">
					{ formTab( () => (
						<>
							<Card
											as="section"
											aria-labelledby="hlx-set-capture"
											className="hlx-settings-group"
										>
											<CardHeader
												id="hlx-set-capture"
												title={ __( 'Error capture', 'helix' ) }
												subtitle={ __(
													'Optional. Records future errors so they can be grouped into issues. Off by default.',
													'helix'
												) }
												icon="bug"
											/>
											<SettingToggle
												form={ form }
												name="capture_php_errors"
												label={ __( 'Capture PHP errors', 'helix' ) }
												help={ __(
													'Records PHP warnings, notices and fatal errors as they happen into the Helix events table. It adds a small amount of work to each request that triggers an error.',
													'helix'
												) }
											/>
											<PrivacyNote>
												{ __(
													'Messages are redacted before they are stored: passwords, keys, tokens, cookies and full server paths are removed.',
													'helix'
												) }
											</PrivacyNote>
											<SettingToggle
												form={ form }
												name="capture_js_errors"
												label={ __(
													'Capture JavaScript errors for administrators',
													'helix'
												) }
												help={ __(
													'Records browser errors seen by logged-in administrators only, rate-limited. Visitors are never tracked.',
													'helix'
												) }
											/>
											<PrivacyNote>
												{ __(
													'Only the error message, script location and a short stack trace are kept. The change applies after the next page load.',
													'helix'
												) }
											</PrivacyNote>
										</Card>
						</>
					) ) }
					<TestEmail />
				</div>
			),
		},
		{
			id: 'scans',
			label: __( 'Scans', 'helix' ),
			content: formTab( () => (
				<>
					<Card
									as="section"
									aria-labelledby="hlx-set-scanning"
									className="hlx-settings-group"
								>
									<CardHeader
										id="hlx-set-scanning"
										title={ __( 'Scanning', 'helix' ) }
										subtitle={ __(
											'What scans may read and fetch.',
											'helix'
										) }
										icon="scan"
									/>
									
									<SettingNumber
										form={ form }
										name="log_max_mb"
										label={ __(
											'Maximum log size read (MB)',
											'helix'
										) }
										help={ __(
											'How much of each debug or PHP error log is read, starting from the newest entries. From 1 to 100 MB.',
											'helix'
										) }
									/>
								</Card>
					<Card as="section" className="hlx-settings-group">
						<CardHeader
							title={ __( 'History', 'helix' ) }
							subtitle={ __( 'How long scan results are kept.', 'helix' ) }
							icon="history"
						/>
						<div className="hlx-settings-pair">
											<SettingNumber
												form={ form }
												name="retention_days"
												label={ __(
													'Keep snapshots and events (days)',
													'helix'
												) }
												help={ __(
													'Older snapshots and events are removed by the daily cleanup. Issues are kept.',
													'helix'
												) }
											/>
											<SettingNumber
												form={ form }
												name="max_snapshots"
												label={ __(
													'Maximum snapshots kept',
													'helix'
												) }
												help={ __(
													'The oldest snapshots are removed first. From 1 to 1,000.',
													'helix'
												) }
											/>
										</div>
					</Card>
				</>
			) ),
		},
		{
			id: 'privacy',
			label: __( 'Privacy & external checks', 'helix' ),
			content: formTab( ( d ) => (
				<>
					<Card as="section" className="hlx-settings-group">
						<CardHeader
							title={ __( 'External checks', 'helix' ) }
							subtitle={ __( 'Off means Helix never leaves your server.', 'helix' ) }
							icon="globe"
						/>
						<SettingToggle
							form={ form }
							name="external_checks"
							label={ __( 'External reference checks', 'helix' ) }
							help={ __(
								'Fetch public reference data that WordPress itself uses: core file checksums and plugin information from wordpress.org, DNS records for email checks. No site data is sent. When off, these checks are skipped and listed as limitations.',
								'helix'
							) }
						/>
					</Card>
					<Disclosure on={ !! d.external_checks } />
					<Card
									as="section"
									aria-labelledby="hlx-set-reports"
									className="hlx-settings-group"
								>
									<CardHeader
										id="hlx-set-reports"
										title={ __( 'Reports & privacy', 'helix' ) }
										subtitle={ __(
											'How exports are written and kept.',
											'helix'
										) }
										icon="file"
									/>
									<SettingToggle
										form={ form }
										name="redact_emails"
										label={ __(
											'Mask email addresses in exports',
											'helix'
										) }
										help={ __(
											'Email addresses in reports become a***@example.com. Secrets are always removed, whatever this setting.',
											'helix'
										) }
									/>
									<SettingToggle
										form={ form }
										name="share_links_enabled"
										label={ __( 'Allow share links', 'helix' ) }
										help={ __(
											'Lets administrators create expiring, revocable links to a report for people without a login. Off by default.',
											'helix'
										) }
									/>
									<SettingNumber
										form={ form }
										name="share_link_hours"
										label={ __(
											'Default share link lifetime (hours)',
											'helix'
										) }
										disabled={ ! d.share_links_enabled }
									/>
									
								</Card>
				</>
			) ),
		},
		{
			id: 'appearance',
			label: __( 'Appearance', 'helix' ),
			content: formTab( () => <AppearancePanel form={ form } /> ),
		},
		{
			id: 'features',
			label: __( 'Features', 'helix' ),
			content: <FeaturesPanel />,
		},
		{
			id: 'feature-settings',
			label: __( 'Feature settings', 'helix' ),
			content: <FeatureSettingsPanel />,
		},
		{
			id: 'data',
			label: __( 'Data & uninstall', 'helix' ),
			content: formTab( ( d ) => (
				<>
					<Card
									as="section"
									aria-labelledby="hlx-set-data"
									className="hlx-settings-group hlx-settings-group--danger"
								>
									<CardHeader
										id="hlx-set-data"
										title={ __( 'Data', 'helix' ) }
										subtitle={ __(
											'What happens to Helix data when the plugin is deleted.',
											'helix'
										) }
										icon="database"
									/>
									<SettingToggle
										form={ form }
										name="delete_data_on_uninstall"
										label={ __(
											'Delete all data on uninstall',
											'helix'
										) }
										help={ __(
											'When the plugin is deleted from the Plugins screen, its tables (snapshots, issues, events, notifications, share links) and settings are removed. Deactivating keeps everything.',
											'helix'
										) }
									/>
									{ d.delete_data_on_uninstall ? (
										<div
											className="hlx-notice hlx-notice--warning"
											role="note"
										>
											<Icon name="alert-triangle" size={ 18 } />
											<span>
												{ __(
													'Warning: deleting the plugin will permanently erase all snapshots, issue history and reports. This cannot be undone. Export the reports you need first.',
													'helix'
												) }
											</span>
										</div>
									) : null }
									<p className="hlx-muted hlx-settings-hint">
										{ __(
											'Monitoring and alert options are on the Monitoring page.',
											'helix'
										) }{ ' ' }
										<Link to="monitoring">
											{ __(
												'Open monitoring',
												'helix'
											) }
										</Link>
									</p>
								</Card>
				</>
			) ),
		},
	];

	return (
		<div className="hlx-page hlx-stack hlx-stack--lg hlx-settings-page hlx-f-core-settings">
			<PageHeader
				icon="settings"
				title={ __( 'Settings', 'helix' ) }
				description={ __(
					'Helix is read-only by default. These options control what it reads, records and keeps.',
					'helix'
				) }
			/>
			<Tabs
				label={ __( 'Settings sections', 'helix' ) }
				tabs={ tabs }
				selected={ tab }
				onSelect={ ( id ) => setParams( { tab: id === 'general' ? undefined : id } ) }
			/>
		</div>
	);
}
