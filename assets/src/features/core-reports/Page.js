/**
 * Reports & Exports: choose a snapshot and a format, download a redacted
 * report, and (when enabled in Settings) manage expiring share links.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Card,
	CardHeader,
	CodeBlock,
	EmptyState,
	Icon,
	Link,
	Modal,
	PageHeader,
	RelativeTime,
	Reveal,
	Select,
	SkeletonCard,
	Table,
	TextField,
	useToast,
} from '../../components';
import {
	api,
	errorMessage,
	formatDate,
	formatDateTime,
	formatNumber,
	isMissingRoute,
	setParams,
	toDate,
	useApi,
	useRoute,
} from '../../app';
import {
	MiniRing,
	SeverityCounts,
	TypeBadge,
	UnavailableCard,
	asList,
	snapshotName,
} from '../core-snapshots/parts';
import '../core-snapshots/style.scss';
import './style.scss';

const FORMATS = [
	{
		value: 'pdf',
		label: __( 'PDF report', 'helix' ),
		icon: 'file',
		description: __(
			'Formatted report for clients and managers: summary, findings, recommendations and limitations.',
			'helix'
		),
	},
	{
		value: 'json',
		label: __( 'JSON', 'helix' ),
		icon: 'code',
		description: __(
			'Complete structured data for developers, support tools and automation.',
			'helix'
		),
	},
	{
		value: 'csv',
		label: __( 'CSV issue list', 'helix' ),
		icon: 'table',
		description: __(
			'One row per issue for spreadsheets and ticket systems.',
			'helix'
		),
	},
	{
		value: 'txt',
		label: __( 'Plain text', 'helix' ),
		icon: 'note',
		description: __(
			'Readable text to paste into a support ticket, chat or email.',
			'helix'
		),
	},
];
const FORMAT_MAP = FORMATS.reduce( ( m, f ) => {
	m[ f.value ] = f;
	return m;
}, {} );

function FormatCards( { value, onChange } ) {
	return (
		<div
			className="hlx-rep-formats"
			role="radiogroup"
			aria-label={ __( 'Report format', 'helix' ) }
		>
			{ FORMATS.map( ( f ) => {
				const on = value === f.value;
				const id = 'hlx-rep-format-' + f.value;
				return (
					<label
						key={ f.value }
						htmlFor={ id }
						className={
							'hlx-rep-format' + ( on ? ' is-selected' : '' )
						}
					>
						<input
							type="radio"
							id={ id }
							name="hlx-report-format"
							value={ f.value }
							checked={ on }
							onChange={ () => onChange( f.value ) }
							className="hlx-rep-format__input"
						/>
						<span
							className="hlx-rep-format__icon"
							aria-hidden="true"
						>
							<Icon name={ f.icon } size={ 22 } />
						</span>
						<span className="hlx-rep-format__text">
							<span className="hlx-rep-format__label">
								{ f.label }
								<span className="hlx-rep-format__ext">
									.{ f.value }
								</span>
							</span>
							<span className="hlx-rep-format__desc">
								{ f.description }
							</span>
						</span>
						<span
							className="hlx-rep-format__check"
							aria-hidden="true"
						>
							<Icon name="check" size={ 14 } />
						</span>
					</label>
				);
			} ) }
		</div>
	);
}

function shareState( s ) {
	if ( s.revoked && Number( s.revoked ) ) {
		return 'revoked';
	}
	const exp = toDate( s.expires_at );
	if ( exp && exp.getTime() <= Date.now() ) {
		return 'expired';
	}
	return 'active';
}

const SHARE_STATES = {
	active: {
		label: __( 'Active', 'helix' ),
		tone: 'success',
		icon: 'check-circle',
	},
	expired: {
		label: __( 'Expired', 'helix' ),
		tone: 'neutral',
		icon: 'clock',
	},
	revoked: {
		label: __( 'Revoked', 'helix' ),
		tone: 'danger',
		icon: 'x-circle',
	},
};

function SharePanel( { snapshot, settings } ) {
	const toast = useToast();
	const defaultHours = Number( settings.share_link_hours ) || 24;
	const [ hours, setHours ] = useState( String( defaultHours ) );
	const [ format, setFormat ] = useState( 'pdf' );
	const [ hoursError, setHoursError ] = useState( '' );
	const [ creating, setCreating ] = useState( false );
	const [ created, setCreated ] = useState( null );
	const [ revoke, setRevoke ] = useState( null );
	const [ revoking, setRevoking ] = useState( false );
	const [ refresh, setRefresh ] = useState( 0 );

	const snapId = snapshot ? snapshot.id : 0;
	useEffect( () => {
		setCreated( null );
	}, [ snapId ] );

	const shares = useApi(
		() => ( snapId ? api.getShares( snapId ) : Promise.resolve( [] ) ),
		[ snapId, refresh ]
	);
	const list = asList( shares.data, 1, 100 ).items;

	const create = async ( e ) => {
		e.preventDefault();
		const n = parseInt( hours, 10 );
		if ( ! /^\d+$/.test( String( hours ).trim() ) || n < 1 || n > 720 ) {
			setHoursError(
				__(
					'Enter a number of hours between 1 and 720.',
					'helix'
				)
			);
			return;
		}
		setHoursError( '' );
		setCreating( true );
		try {
			const res = await api.createShare( {
				snapshot_id: snapshot.id,
				format,
				hours: n,
			} );
			setCreated( res );
			toast.success(
				__(
					'Share link created. Copy it now; it is shown only once.',
					'helix'
				)
			);
			setRefresh( ( x ) => x + 1 );
		} catch ( err ) {
			toast.error(
				errorMessage(
					err,
					__( 'The share link could not be created.', 'helix' )
				)
			);
		}
		setCreating( false );
	};

	const doRevoke = async () => {
		if ( ! revoke ) {
			return;
		}
		setRevoking( true );
		try {
			await api.deleteShare( revoke.id );
			toast.success(
				__( 'Share link revoked. It no longer works.', 'helix' )
			);
			setRevoke( null );
			setRefresh( ( x ) => x + 1 );
		} catch ( err ) {
			toast.error(
				errorMessage(
					err,
					__( 'The share link could not be revoked.', 'helix' )
				)
			);
		}
		setRevoking( false );
	};

	return (
		<Card className="hlx-rep-share">
			<CardHeader
				title={ __( 'Share links', 'helix' ) }
				subtitle={ __(
					'Give someone without a login read access to one report. Links use a random token, expire automatically and can be revoked at any time.',
					'helix'
				) }
				icon="link"
			/>
			{ snapshot ? (
				<form
					className="hlx-rep-share__form"
					onSubmit={ create }
					noValidate
				>
					<TextField
						label={ __( 'Expires after (hours)', 'helix' ) }
						type="number"
						min={ 1 }
						max={ 720 }
						step={ 1 }
						value={ hours }
						onChange={ ( v ) => {
							setHours( v );
							setHoursError( '' );
						} }
						error={ hoursError }
						help={ __(
							'From 1 to 720 hours (30 days).',
							'helix'
						) }
					/>
					<Select
						label={ __( 'Format', 'helix' ) }
						value={ format }
						options={ FORMATS.map( ( f ) => ( {
							value: f.value,
							label: f.label,
						} ) ) }
						onChange={ setFormat }
					/>
					<Button
						type="submit"
						variant="secondary"
						icon="link"
						loading={ creating }
					>
						{ __( 'Create share link', 'helix' ) }
					</Button>
				</form>
			) : null }
			{ created && created.url ? (
				<div className="hlx-rep-share__created">
					<p className="hlx-rep-share__created-title">
						<Icon name="check-circle" size={ 16 } />
						{ created.expires_at
							? sprintf(
									/* translators: %s: expiry date and time */
									__(
										'New link, valid until %s. It is shown only once.',
										'helix'
									),
									formatDateTime( created.expires_at )
								)
							: __(
									'New link. It is shown only once.',
									'helix'
								) }
					</p>
					<CodeBlock
						code={ created.url }
						label={ __( 'Share link', 'helix' ) }
						maxHeight={ 80 }
					/>
				</div>
			) : null }

			<h3 className="hlx-rep-share__list-title">
				{ __( 'Links for this snapshot', 'helix' ) }
			</h3>
			{ shares.error ? (
				<p className="hlx-muted">
					{ isMissingRoute( shares.error )
						? __(
								'Share links are not available in this build.',
								'helix'
							)
						: errorMessage( shares.error ) }
				</p>
			) : (
				<Table
					compact
					caption={ __(
						'Share links for this snapshot',
						'helix'
					) }
					loading={ shares.loading }
					rows={ list }
					emptyMessage={ __(
						'No share links for this snapshot.',
						'helix'
					) }
					columns={ [
						{
							key: 'format',
							label: __( 'Format', 'helix' ),
							render: ( r ) => (
								<Badge
									tone="neutral"
									size="sm"
									icon={
										( FORMAT_MAP[ r.format ] || {} ).icon ||
										'file'
									}
								>
									{ String( r.format || '' ).toUpperCase() }
								</Badge>
							),
						},
						{
							key: 'state',
							label: __( 'Status', 'helix' ),
							render: ( r ) => {
								const st = SHARE_STATES[ shareState( r ) ];
								return (
									<Badge
										tone={ st.tone }
										icon={ st.icon }
										size="sm"
									>
										{ st.label }
									</Badge>
								);
							},
						},
						{
							key: 'created_at',
							label: __( 'Created', 'helix' ),
							hideSmall: true,
							render: ( r ) => (
								<RelativeTime date={ r.created_at } />
							),
						},
						{
							key: 'expires_at',
							label: __( 'Expires', 'helix' ),
							render: ( r ) => (
								<span title={ formatDateTime( r.expires_at ) }>
									<RelativeTime date={ r.expires_at } />
								</span>
							),
						},
						{
							key: 'uses',
							label: __( 'Uses', 'helix' ),
							align: 'right',
							render: ( r ) => formatNumber( r.uses || 0 ),
						},
						{
							key: 'last_used_at',
							label: __( 'Last used', 'helix' ),
							hideSmall: true,
							render: ( r ) =>
								r.last_used_at ? (
									<RelativeTime date={ r.last_used_at } />
								) : (
									__( 'Never', 'helix' )
								),
						},
						{
							key: 'actions',
							label: __( 'Actions', 'helix' ),
							srOnly: true,
							align: 'right',
							render: ( r ) =>
								shareState( r ) === 'active' ? (
									<Button
										size="sm"
										variant="ghost"
										icon="x-circle"
										onClick={ () => setRevoke( r ) }
									>
										{ __( 'Revoke', 'helix' ) }
									</Button>
								) : null,
						},
					] }
				/>
			) }
			<Modal
				open={ !! revoke }
				onClose={ () => ! revoking && setRevoke( null ) }
				role="alertdialog"
				size="sm"
				title={ __( 'Revoke share link?', 'helix' ) }
				description={ __(
					'Anyone who has this link will no longer be able to open the report. This cannot be undone; you can create a new link later.',
					'helix'
				) }
				footer={
					<>
						<Button
							variant="secondary"
							onClick={ () => setRevoke( null ) }
							disabled={ revoking }
						>
							{ __( 'Cancel', 'helix' ) }
						</Button>
						<Button
							variant="danger"
							icon="x-circle"
							loading={ revoking }
							onClick={ doRevoke }
						>
							{ __( 'Revoke link', 'helix' ) }
						</Button>
					</>
				}
			>
				<p className="hlx-muted">
					{ revoke
						? sprintf(
								/* translators: 1: format, 2: expiry */
								__( '%1$s link, expires %2$s.', 'helix' ),
								String( revoke.format || '' ).toUpperCase(),
								formatDateTime( revoke.expires_at )
							)
						: '' }
				</p>
			</Modal>
		</Card>
	);
}

export default function Reports() {
	const toast = useToast();
	const route = useRoute();
	const wanted = parseInt( ( route.params || {} ).snapshot, 10 ) || 0;
	const [ format, setFormat ] = useState( 'pdf' );
	const [ busy, setBusy ] = useState( false );
	const [ lastUrl, setLastUrl ] = useState( '' );

	const snaps = useApi(
		() => api.getSnapshots( { per_page: 100, status: 'complete' } ),
		[]
	);
	const settings = useApi( () => api.getSettings(), [] );
	const items = useMemo(
		() => asList( snaps.data, 1, 100 ).items,
		[ snaps.data ]
	);
	const sorted = useMemo(
		() =>
			items
				.slice()
				.sort(
					( a, b ) =>
						( toDate( b.created_at ) || 0 ) -
						( toDate( a.created_at ) || 0 )
				),
		[ items ]
	);
	const current =
		sorted.find( ( s ) => Number( s.id ) === wanted ) ||
		sorted[ 0 ] ||
		null;

	const download = async () => {
		if ( ! current ) {
			return;
		}
		setBusy( true );
		try {
			const res = await api.createReport( current.id, format );
			if ( res && res.url ) {
				setLastUrl( res.url );
				toast.success(
					sprintf(
						/* translators: 1: format, 2: snapshot number */
						__(
							'%1$s report for %2$s is downloading.',
							'helix'
						),
						FORMAT_MAP[ format ].label,
						snapshotName( current )
					)
				);
				window.location.assign( res.url );
			} else {
				toast.error(
					__(
						'The server did not return a download link.',
						'helix'
					)
				);
			}
		} catch ( err ) {
			toast.error(
				errorMessage(
					err,
					__( 'The report could not be created.', 'helix' )
				)
			);
		}
		setBusy( false );
	};

	const s = settings.data || {};
	let body;
	if ( snaps.error && ! snaps.data ) {
		body = <UnavailableCard error={ snaps.error } />;
	} else if ( ! snaps.data ) {
		body = (
			<div className="hlx-grid hlx-grid--2">
				<SkeletonCard lines={ 4 } />
				<SkeletonCard lines={ 4 } />
			</div>
		);
	} else if ( ! sorted.length ) {
		body = (
			<Card>
				<EmptyState
					illustration="scan"
					title={ __( 'No completed snapshots yet', 'helix' ) }
					description={ __(
						'Reports are created from a snapshot. Run a scan first; it saves a numbered snapshot you can export here.',
						'helix'
					) }
					action={
						<Button variant="primary" icon="scan" to="scan">
							{ __( 'Run a scan', 'helix' ) }
						</Button>
					}
				/>
			</Card>
		);
	} else {
		body = (
			<>
				<Reveal
					stagger={ 70 }
					className="hlx-grid hlx-grid--3 hlx-rep-main"
				>
					<Card className="hlx-rep-pick">
						<CardHeader
							title={ __(
								'1. Choose a snapshot',
								'helix'
							) }
							subtitle={ __(
								'The latest one is selected.',
								'helix'
							) }
							icon="history"
						/>
						<Select
							label={ __( 'Snapshot', 'helix' ) }
							value={ current ? String( current.id ) : '' }
							options={ sorted.map( ( x, i ) => ( {
								value: String( x.id ),
								label:
									i === 0
										? sprintf(
												/* translators: 1: snapshot number, 2: date */
												__(
													'%1$s · %2$s · latest',
													'helix'
												),
												snapshotName( x ),
												formatDate( x.created_at )
											)
										: sprintf(
												/* translators: 1: snapshot number, 2: date */
												__(
													'%1$s · %2$s',
													'helix'
												),
												snapshotName( x ),
												formatDate( x.created_at )
											),
							} ) ) }
							onChange={ ( v ) => setParams( { snapshot: v } ) }
						/>
						{ current ? (
							<div className="hlx-rep-snap" key={ current.id }>
								<MiniRing
									score={ current.score }
									status={ current.overall_status }
									size={ 56 }
									stroke={ 5 }
								/>
								<div className="hlx-rep-snap__text">
									<strong>{ snapshotName( current ) }</strong>
									<span className="hlx-muted">
										{ formatDateTime( current.created_at ) }
									</span>
									<TypeBadge type={ current.type } />
								</div>
								<div className="hlx-rep-snap__sev">
									<SeverityCounts
										counts={ current.counts }
										size="sm"
									/>
								</div>
								<Link
									to="snapshots"
									params={ {
										view: 'detail',
										id: current.id,
									} }
								>
									{ __( 'View snapshot', 'helix' ) }
								</Link>
							</div>
						) : null }
					</Card>
					<Card className="hlx-span-2 hlx-rep-formatcard">
						<CardHeader
							title={ __( '2. Choose a format', 'helix' ) }
							icon="file"
						/>
						<FormatCards value={ format } onChange={ setFormat } />
						<div className="hlx-rep-download">
							<Button
								variant="primary"
								size="lg"
								icon="download"
								loading={ busy }
								disabled={ ! current }
								onClick={ download }
							>
								{ sprintf(
									/* translators: %s: format label */
									__( 'Download %s', 'helix' ),
									FORMAT_MAP[ format ].label
								) }
							</Button>
							<span className="hlx-muted hlx-rep-download__hint">
								{ __(
									'The download link works only for you and expires shortly.',
									'helix'
								) }
							</span>
							{ lastUrl ? (
								<a
									className="hlx-link hlx-rep-download__again"
									href={ lastUrl }
								>
									{ __(
										'Download did not start? Try again',
										'helix'
									) }
								</a>
							) : null }
						</div>
					</Card>
				</Reveal>

				<Reveal>
					{ settings.data && s.share_links_enabled ? (
						<SharePanel snapshot={ current } settings={ s } />
					) : settings.data ? (
						<Card className="hlx-rep-share hlx-rep-share--off">
							<CardHeader
								title={ __(
									'Share links are off',
									'helix'
								) }
								subtitle={ __(
									'Expiring, revocable links let someone without a login open one report. They are off by default and can be turned on in Settings.',
									'helix'
								) }
								icon="link"
								actions={
									<Button
										variant="secondary"
										size="sm"
										to="settings"
										iconRight="arrow-right"
									>
										{ __( 'Open Settings', 'helix' ) }
									</Button>
								}
							/>
						</Card>
					) : null }
				</Reveal>
			</>
		);
	}

	return (
		<div className="hlx-page hlx-stack hlx-stack--lg hlx-rep-page">
			<PageHeader
				icon="download"
				title={ __( 'Reports', 'helix' ) }
				description={ __(
					'Download a snapshot as a report for clients, developers or support.',
					'helix'
				) }
			/>
			{ body }
			<Reveal>
				<div className="hlx-rep-privacy" role="note">
					<span className="hlx-rep-privacy__icon" aria-hidden="true">
						<Icon name="shield-check" size={ 20 } />
					</span>
					<div>
						<h2 className="hlx-rep-privacy__title">
							{ __( 'Privacy and redaction', 'helix' ) }
						</h2>
						<p>
							{ __(
								'Reports never contain passwords, password hashes, cookies, session tokens, API keys, salts, database or SMTP passwords, private keys or Authorization headers. Secrets inside error messages, URLs and configuration values are replaced with [redacted], and server paths are shown relative to the WordPress folder.',
								'helix'
							) }
						</p>
						<p>
							{ settings.data
								? s.redact_emails
									? __(
											'Email addresses are masked (a***@example.com).',
											'helix'
										)
									: __(
											'Email addresses are included in full. You can mask them in Settings.',
											'helix'
										)
								: null }{ ' ' }
							{ sprintf(
								/* translators: %s: count of formats */
								_n(
									'Review a report before sharing it: %s format is available, and all of them use the same redaction.',
									'Review a report before sharing it: %s formats are available, and all of them use the same redaction.',
									FORMATS.length,
									'helix'
								),
								formatNumber( FORMATS.length )
							) }
						</p>
					</div>
				</div>
			</Reveal>
		</div>
	);
}
