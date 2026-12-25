/**
 * Staging page: availability and pre-checks, the opt-in, staging copies with
 * open / push / repair / delete, the running job, push history with undo, and
 * settings.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	Badge,
	Callout,
	EmptyState,
	ErrorState,
	ProgressBar,
	RelativeTime,
	Skeleton,
	SkeletonCard,
	Stack,
	Grid,
	Icon,
	Modal,
	Input,
	Checkbox,
	Switch,
	Select,
	DataTable,
	CodeBlock,
	KeyValue,
} from '../../components';
import { useApi, request, errorMessage, formatBytes } from '../../app';
import { useShell } from '../../app/shell';
import { useRoute, setParams } from '../../app/router';
import useStagingJob from './useStagingJob';
import PushDrawer from './PushDrawer';
import { SITE_STATUS, PUSH_STATUS, AREAS, JOB_KIND, statusOf } from './labels';

const size = ( b ) => ( formatBytes ? formatBytes( b || 0 ) : ( b || 0 ) + ' B' );

function StatusBadge( { map, status } ) {
	const s = statusOf( map, status );
	return (
		<Badge tone={ s.tone } icon={ s.icon } size="sm">
			{ s.label }
		</Badge>
	);
}

/* ------------------------------------------------------------------ */
/* Unavailable (WordPress.com, multisite, read-only, inside a copy).   */
/* ------------------------------------------------------------------ */

function Unavailable( { blockers, isStaging, liveUrl } ) {
	const wpcom = blockers.find( ( b ) => b.code === 'wpcom' );
	if ( isStaging ) {
		return (
			<Card className="hlx-f-staging__notice">
				<EmptyState
					illustration="scan"
					title={ __( 'You are in a staging copy', 'helix' ) }
					description={ __( 'Changes you make here stay here. To send them to the live site, open Helix on the live site and use Push to live. Email is switched off and search engines are blocked in this copy.', 'helix' ) }
					action={
						liveUrl ? (
							<Button variant="primary" href={ liveUrl + '/wp-admin/admin.php?page=helix&p=/staging' } iconRight="external">
								{ __( 'Open Helix on the live site', 'helix' ) }
							</Button>
						) : null
					}
				/>
			</Card>
		);
	}
	return (
		<Stack gap={ 4 }>
			{ wpcom ? (
				<Card className="hlx-f-staging__wpcom">
					<CardHeader title={ wpcom.title } icon="check-circle" subtitle={ __( 'Helix staging is turned off on this site.', 'helix' ) } />
					<p className="hlx-f-staging__lead">{ wpcom.body }</p>
					<ol className="hlx-f-staging__steps">
						<li>{ __( 'In your WordPress.com dashboard, go to Sites and open this site.', 'helix' ) }</li>
						<li>{ __( 'Open the Staging tab (Sites › Staging) and choose "Add staging site". WordPress.com copies files and the database for you.', 'helix' ) }</li>
						<li>{ __( 'Work on the staging site. It has its own address and is hidden from search engines.', 'helix' ) }</li>
						<li>{ __( 'When you are happy, use Sync › Push to production and pick what to send (files, database or both). WordPress.com keeps a backup first.', 'helix' ) }</li>
					</ol>
					<p className="hlx-f-staging__muted">{ __( 'Staging sites are available on WordPress.com Business and Commerce plans.', 'helix' ) }</p>
					<div>
						<Button variant="secondary" href="https://wordpress.com/support/hosting-staging-site/" iconRight="external" target="_blank" rel="noopener noreferrer">
							{ __( 'WordPress.com staging guide', 'helix' ) }
						</Button>
					</div>
				</Card>
			) : null }
			{ blockers
				.filter( ( b ) => b.code !== 'wpcom' )
				.map( ( b ) => (
					<Callout key={ b.code } tone="warning" title={ b.title }>
						{ b.body }
					</Callout>
				) ) }
		</Stack>
	);
}

/* ------------------------------------------------------------------ */
/* Opt-in and pre-checks.                                              */
/* ------------------------------------------------------------------ */

const CHECK_ICON = { pass: 'check-circle', warn: 'alert-triangle', info: 'info' };

function Checks( { checks } ) {
	return (
		<ul className="hlx-f-staging__checks">
			{ checks.map( ( c ) => (
				<li key={ c.code } className={ 'hlx-f-staging__check is-' + c.status }>
					<Icon name={ CHECK_ICON[ c.status ] || 'info' } size={ 16 } title={ c.status === 'warn' ? __( 'Warning', 'helix' ) : undefined } />
					<span>
						<strong>{ c.title }</strong>
						<span className="hlx-f-staging__muted">{ c.body }</span>
					</span>
				</li>
			) ) }
		</ul>
	);
}

function OptIn( { data, onSaved } ) {
	const shell = useShell();
	const [ busy, setBusy ] = useState( false );
	const toggle = ( on ) => {
		setBusy( true );
		request( '/staging/settings', { method: 'POST', data: { opt_in: on } } )
			.then( ( next ) => {
				onSaved( next );
				shell.toast.success( on ? __( 'Staging copies are allowed.', 'helix' ) : __( 'Staging copies are turned off.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Card className="hlx-f-staging__optin">
			<CardHeader title={ __( 'Before you start', 'helix' ) } icon="info" />
			<div className="hlx-f-staging__optin-grid">
				<div>
					<p className="hlx-f-staging__lead">{ __( 'A staging copy is a private duplicate of this site for testing updates, new plugins or design changes.', 'helix' ) }</p>
					<ul className="hlx-f-staging__bullets">
						<li>{ __( 'Files are copied to a folder named helix-staging in the WordPress folder.', 'helix' ) }</li>
						<li>{ __( 'Tables are copied to new tables (hlxstg1_…) in the same database. Live tables are only read.', 'helix' ) }</li>
						<li>{ __( 'The copy requires login, is hidden from search engines and never sends email.', 'helix' ) }</li>
						<li>{ __( 'Nothing goes to live until you preview and confirm a push, and every push can be undone.', 'helix' ) }</li>
						<li>{ __( 'Deleting a copy removes only its own tables and folder.', 'helix' ) }</li>
					</ul>
				</div>
				<Checks checks={ data.checks || [] } />
			</div>
			<div className="hlx-f-staging__optin-switch">
				<Switch
					label={ __( 'Allow Helix to create staging copies', 'helix' ) }
					help={ __( 'Turning this off stops new copies. Existing copies stay until you delete them.', 'helix' ) }
					checked={ !! data.settings.opt_in }
					disabled={ busy }
					onChange={ toggle }
				/>
			</div>
		</Card>
	);
}

/* ------------------------------------------------------------------ */
/* Running job.                                                        */
/* ------------------------------------------------------------------ */

function ActiveJob( { runner, kind, onCancel } ) {
	const job = runner.job;
	if ( ! job || ! runner.running ) {
		return null;
	}
	const canCancel = kind !== 'staging_undo';
	return (
		<Card className="hlx-f-staging__job" aria-live="polite">
			<div className="hlx-f-staging__job-row">
				<div className="hlx-f-staging__job-text">
					<strong>{ JOB_KIND[ kind ] || __( 'Working', 'helix' ) }</strong>
					<span className="hlx-f-staging__muted">{ job.message || __( 'Starting…', 'helix' ) }</span>
				</div>
				{ canCancel ? (
					<Button variant="ghost" size="sm" icon="stop" onClick={ onCancel }>
						{ __( 'Stop', 'helix' ) }
					</Button>
				) : null }
			</div>
			<ProgressBar value={ job.percent || 0 } max={ 100 } label={ JOB_KIND[ kind ] || __( 'Progress', 'helix' ) } />
			<p className="hlx-f-staging__muted hlx-f-staging__small">
				{ __( 'This keeps running in the background if you leave the page; it just goes faster while the page is open.', 'helix' ) }
			</p>
		</Card>
	);
}

/* ------------------------------------------------------------------ */
/* One staging copy.                                                   */
/* ------------------------------------------------------------------ */

function SiteCard( { site, busy, onPush, onDelete, onRepair, available } ) {
	const total = ( site.files_bytes || 0 ) + ( site.db_bytes || 0 );
	const ready = site.status === 'ready';
	return (
		<Card className={ 'hlx-f-staging__site is-' + site.status }>
			<div className="hlx-f-staging__site-head">
				<div className="hlx-f-staging__site-title">
					<span className="hlx-f-staging__site-name">{ site.name }</span>
					<StatusBadge map={ SITE_STATUS } status={ site.status } />
					{ site.stale ? (
						<Badge tone="warning" icon="clock" size="sm">
							{ sprintf( /* translators: %d: days */ _n( '%d day old', '%d days old', site.age_days, 'helix' ), site.age_days ) }
						</Badge>
					) : null }
				</div>
				{ ready ? (
					<a className="hlx-f-staging__url" href={ site.url } target="_blank" rel="noreferrer noopener">
						{ site.url.replace( /^https?:\/\//, '' ) }
						<Icon name="external" size={ 16 } title={ __( '(opens in a new tab)', 'helix' ) } />
					</a>
				) : null }
			</div>

			{ site.status === 'failed' && site.error ? (
				<Callout tone="danger" title={ __( 'This copy did not finish', 'helix' ) }>
					{ site.error } { __( 'Delete it to clean up, then try again.', 'helix' ) }
				</Callout>
			) : null }
			{ ready && site.visibility && site.visibility.length ? (
				<Callout
					tone="danger"
					title={ __( 'Search engines could index this copy', 'helix' ) }
					action={
						<Button size="sm" onClick={ onRepair } loading={ busy === 'repair' }>
							{ __( 'Repair protection', 'helix' ) }
						</Button>
					}
				>
					{ site.visibility.join( ' ' ) }
				</Callout>
			) : null }
			{ ready && site.warnings && site.warnings.length ? (
				<Callout tone="warning" title={ __( 'Copied with notes', 'helix' ) }>
					{ site.warnings.join( ' ' ) }
					{ site.failed_files && site.failed_files.length ? (
						<details className="hlx-f-staging__details">
							<summary>{ __( 'Files that could not be copied', 'helix' ) }</summary>
							<ul className="hlx-f-staging__paths">
								{ site.failed_files.map( ( f ) => (
									<li key={ f }>{ f }</li>
								) ) }
							</ul>
						</details>
					) : null }
				</Callout>
			) : null }

			<KeyValue
				columns={ 2 }
				className="hlx-f-staging__facts"
				items={ [
					{ key: 'created', label: __( 'Created', 'helix' ), render: <RelativeTime date={ site.created_at } /> },
					{ key: 'size', label: __( 'Size', 'helix' ), value: total ? size( total ) : '—' },
					{
						key: 'files',
						label: __( 'Files', 'helix' ),
						value: site.files_count ? sprintf( /* translators: 1: count, 2: size */ __( '%1$s files, %2$s', 'helix' ), site.files_count.toLocaleString(), size( site.files_bytes ) ) : '—',
					},
					{ key: 'db', label: __( 'Tables', 'helix' ), value: site.prefix + '*' + ( site.db_bytes ? ' · ' + size( site.db_bytes ) : '' ) },
					{ key: 'media', label: __( 'Media', 'helix' ), value: site.include_uploads ? __( 'Copied', 'helix' ) : __( 'Loaded from the live site', 'helix' ) },
					{
						key: 'push',
						label: __( 'Last push', 'helix' ),
						render: site.last_push_at ? <RelativeTime date={ site.last_push_at } /> : <span className="hlx-f-staging__muted">{ __( 'Never', 'helix' ) }</span>,
					},
				] }
			/>

			{ ready ? (
				<details className="hlx-f-staging__details">
					<summary>{ __( 'Links do not work on Nginx?', 'helix' ) }</summary>
					<p className="hlx-f-staging__muted">
						{ __( 'Apache reads the .htaccess file Helix put in the copy. Nginx needs this rule in the server block (ask your host). Helix never edits server files.', 'helix' ) }
					</p>
					<CodeBlock code={ site.nginx_rule } language="nginx" label={ __( 'Nginx rule for the staging folder', 'helix' ) } />
				</details>
			) : null }

			<div className="hlx-f-staging__site-actions">
				{ ready ? (
					<>
						<Button variant="secondary" size="sm" icon="log-in" href={ site.login_url } iconRight="external" target="_blank" rel="noopener noreferrer">
							{ __( 'Log in to staging', 'helix' ) }
						</Button>
						<Button variant="primary" size="sm" icon="upload" onClick={ onPush } disabled={ !! busy || ! available }>
							{ __( 'Push to live…', 'helix' ) }
						</Button>
					</>
				) : null }
				<span className="hlx-f-staging__spacer" />
				<Button variant="ghost" size="sm" icon="trash" onClick={ onDelete } disabled={ !! busy || site.status === 'building' || site.status === 'deleting' }>
					{ __( 'Delete', 'helix' ) }
				</Button>
			</div>
		</Card>
	);
}

/* ------------------------------------------------------------------ */
/* Create and delete dialogs.                                          */
/* ------------------------------------------------------------------ */

function CreateModal( { open, onClose, onCreate, defaults, existing } ) {
	const [ name, setName ] = useState( 'staging' );
	const [ uploads, setUploads ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		if ( open ) {
			let n = 'staging';
			let i = 2;
			while ( existing.indexOf( n ) !== -1 ) {
				n = 'staging-' + i++;
			}
			setName( n );
			setUploads( defaults.include_uploads !== false );
			setError( '' );
		}
	}, [ open ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const clean = name.toLowerCase().replace( /[^a-z0-9-]/g, '' );
	const valid = /^[a-z][a-z0-9-]{1,19}$/.test( clean );

	const submit = () => {
		if ( ! valid ) {
			setError( __( 'Use 2 to 20 lower-case letters, numbers or dashes, starting with a letter.', 'helix' ) );
			return;
		}
		setBusy( true );
		onCreate( clean, uploads )
			.then( onClose )
			.catch( ( e ) => setError( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<Modal
			open={ open }
			onClose={ onClose }
			title={ __( 'Create a staging copy', 'helix' ) }
			description={ __( 'Helix measures the site first and stops before copying anything if there is not enough disk space.', 'helix' ) }
			footer={
				<>
					<Button variant="secondary" onClick={ onClose }>
						{ __( 'Cancel', 'helix' ) }
					</Button>
					<Button variant="primary" icon="layers" onClick={ submit } loading={ busy } disabled={ ! valid }>
						{ __( 'Create copy', 'helix' ) }
					</Button>
				</>
			}
		>
			<Stack gap={ 4 }>
				<Input
					label={ __( 'Name', 'helix' ) }
					value={ name }
					onChange={ ( v ) => {
						setName( v );
						setError( '' );
					} }
					error={ error || undefined }
					help={ sprintf( /* translators: %s: address */ __( 'Address: %s', 'helix' ), ( window.helixData && window.helixData.siteUrl ? window.helixData.siteUrl.replace( /\/$/, '' ) : '' ) + '/helix-staging/' + ( clean || '…' ) ) }
					required
				/>
				<Checkbox
					label={ __( 'Copy the media library', 'helix' ) }
					help={ __( 'Off: the copy shows images straight from the live site, which saves disk space. Media you upload on staging still goes into the copy.', 'helix' ) }
					checked={ uploads }
					onChange={ setUploads }
				/>
			</Stack>
		</Modal>
	);
}

function DeleteModal( { site, onClose, onDelete } ) {
	const [ typed, setTyped ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => setTyped( '' ), [ site && site.name ] );
	const match = site && typed.trim() === site.name;
	const submit = () => {
		setBusy( true );
		onDelete( site, typed.trim() )
			.then( onClose )
			.finally( () => setBusy( false ) );
	};
	return (
		<Modal
			open={ !! site }
			onClose={ onClose }
			size="sm"
			role="alertdialog"
			title={ site ? sprintf( /* translators: %s: name */ __( 'Delete staging copy "%s"?', 'helix' ), site.name ) : '' }
			description={ __( 'This removes the copy\'s own tables and its folder. The live site is not touched. Anything you changed on staging and did not push is lost.', 'helix' ) }
			footer={
				<>
					<Button variant="secondary" onClick={ onClose }>
						{ __( 'Keep it', 'helix' ) }
					</Button>
					<Button variant="danger" icon="trash" onClick={ submit } disabled={ ! match } loading={ busy }>
						{ __( 'Delete copy', 'helix' ) }
					</Button>
				</>
			}
		>
			{ site ? (
				<Input
					label={ sprintf( /* translators: %s: name */ __( 'Type %s to confirm', 'helix' ), site.name ) }
					value={ typed }
					onChange={ setTyped }
				/>
			) : null }
		</Modal>
	);
}

/* ------------------------------------------------------------------ */
/* Push history.                                                       */
/* ------------------------------------------------------------------ */

function History( { pushes, busy, onUndo, onForget } ) {
	if ( ! pushes.length ) {
		return null;
	}
	const columns = [
		{ key: 'id', label: __( 'Push', 'helix' ), width: '72px', render: ( p ) => '#' + p.id },
		{
			key: 'when',
			label: __( 'When', 'helix' ),
			width: '140px',
			render: ( p ) => <RelativeTime date={ p.finished_at || p.started_at } />,
		},
		{
			key: 'what',
			label: __( 'What was pushed', 'helix' ),
			primary: true,
			render: ( p ) => {
				const parts = p.areas.map( ( a ) => ( AREAS[ a ] ? AREAS[ a ].label : a ) );
				if ( p.tables.length ) {
					parts.push( sprintf( /* translators: %d: tables */ _n( '%d table', '%d tables', p.tables.length, 'helix' ), p.tables.length ) );
				}
				return (
					<span className="hlx-f-staging__what">
						<span>{ parts.join( ', ' ) || '—' }</span>
						<span className="hlx-f-staging__muted">
							{ p.site }
							{ p.user ? ' · ' + p.user : '' }
							{ p.error ? ' · ' + p.error : '' }
						</span>
					</span>
				);
			},
		},
		{ key: 'status', label: __( 'Status', 'helix' ), width: '120px', render: ( p ) => <StatusBadge map={ PUSH_STATUS } status={ p.status } /> },
		{
			key: 'actions',
			label: __( 'Actions', 'helix' ),
			hideLabel: true,
			align: 'end',
			width: '220px',
			render: ( p ) => (
				<span className="hlx-f-staging__row-actions">
					{ p.can_undo ? (
						<Button size="sm" variant="secondary" icon="rotate-ccw" onClick={ () => onUndo( p ) } disabled={ !! busy }>
							{ __( 'Undo push', 'helix' ) }
						</Button>
					) : null }
					{ p.has_backup && p.status !== 'running' ? (
						<Button size="sm" variant="ghost" onClick={ () => onForget( p ) } disabled={ !! busy }>
							{ __( 'Remove backup', 'helix' ) }
						</Button>
					) : null }
				</span>
			),
		},
	];
	return (
		<Card pad={ false } className="hlx-f-staging__history">
			<div className="hlx-f-staging__history-head">
				<CardHeader
					title={ __( 'Push history', 'helix' ) }
					icon="history"
					subtitle={ __( 'The latest push can be undone while its backup is kept.', 'helix' ) }
				/>
			</div>
			<DataTable columns={ columns } rows={ pushes } rowKey={ ( p ) => p.id } caption={ __( 'Pushes from staging to live', 'helix' ) } density="compact" />
		</Card>
	);
}

/* ------------------------------------------------------------------ */
/* Settings.                                                           */
/* ------------------------------------------------------------------ */

function SettingsCard( { settings, onSaved } ) {
	const shell = useShell();
	const [ draft, setDraft ] = useState( settings );
	const [ saving, setSaving ] = useState( false );
	useEffect( () => setDraft( settings ), [ JSON.stringify( settings ) ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const set = ( k ) => ( v ) => setDraft( { ...draft, [ k ]: v } );
	const dirty = JSON.stringify( draft ) !== JSON.stringify( settings );
	const save = () => {
		setSaving( true );
		request( '/staging/settings', {
			method: 'POST',
			data: {
				include_uploads: !! draft.include_uploads,
				keep_backups: parseInt( draft.keep_backups, 10 ),
				max_file_mb: parseInt( draft.max_file_mb, 10 ),
				stale_days: parseInt( draft.stale_days, 10 ),
			},
		} )
			.then( ( next ) => {
				onSaved( next );
				shell.toast.success( __( 'Staging settings saved.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSaving( false ) );
	};
	return (
		<Card className="hlx-f-staging__settings">
			<CardHeader title={ __( 'Settings', 'helix' ) } icon="settings" />
			<Grid min="220px" gap={ 4 }>
				<Select
					label={ __( 'Push backups kept', 'helix' ) }
					value={ String( draft.keep_backups ) }
					onChange={ set( 'keep_backups' ) }
					options={ [ 1, 2, 3, 4, 5 ].map( ( n ) => ( { value: String( n ), label: String( n ) } ) ) }
				/>
				<Select
					label={ __( 'Largest file copied', 'helix' ) }
					value={ String( draft.max_file_mb ) }
					onChange={ set( 'max_file_mb' ) }
					options={ [ 64, 128, 256, 512, 1024, 2048 ].map( ( n ) => ( { value: String( n ), label: n >= 1024 ? n / 1024 + ' GB' : n + ' MB' } ) ) }
				/>
				<Select
					label={ __( 'Flag copies older than', 'helix' ) }
					value={ String( draft.stale_days ) }
					onChange={ set( 'stale_days' ) }
					options={ [ 14, 30, 60, 90 ].map( ( n ) => ( { value: String( n ), label: sprintf( /* translators: %d: days */ __( '%d days', 'helix' ), n ) } ) ) }
				/>
			</Grid>
			<Checkbox
				label={ __( 'Copy the media library by default', 'helix' ) }
				checked={ !! draft.include_uploads }
				onChange={ set( 'include_uploads' ) }
			/>
			<div className="hlx-f-staging__settings-foot">
				<Switch
					label={ __( 'Allow Helix to create staging copies', 'helix' ) }
					checked={ !! settings.opt_in }
					onChange={ ( on ) =>
						request( '/staging/settings', { method: 'POST', data: { opt_in: on } } )
							.then( onSaved )
							.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
					}
				/>
				<Button variant="primary" size="sm" onClick={ save } loading={ saving } disabled={ ! dirty }>
					{ __( 'Save settings', 'helix' ) }
				</Button>
			</div>
		</Card>
	);
}

/* ------------------------------------------------------------------ */
/* Page.                                                               */
/* ------------------------------------------------------------------ */

export default function StagingPage() {
	const shell = useShell();
	const route = useRoute();
	const params = ( route && route.params ) || {};
	const summary = useApi( () => request( '/staging' ), [] );
	const [ createOpen, setCreateOpen ] = useState( false );
	const [ deleting, setDeleting ] = useState( null );
	const [ pushSite, setPushSite ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ kind, setKind ] = useState( '' );

	useEffect( () => {
		shell.setPageTitle( __( 'Staging site', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const data = summary.data;
	const active = data && data.active;

	const runner = useStagingJob( active && active.job, {
		onProgress: ( job ) => {
			if ( job.progress % 5 === 0 ) {
				summary.refetch();
			}
		},
		onDone: ( job ) => {
			summary.refetch();
			if ( ! job ) {
				return;
			}
			const k = kind || ( active && active.kind );
			if ( job.status === 'done' ) {
				if ( k === 'staging_plan' ) {
					shell.toast.info( __( 'Preview ready. Review the changes before pushing.', 'helix' ) );
				} else {
					shell.toast.success( job.message || __( 'Done.', 'helix' ) );
				}
				if ( k === 'staging_push' || k === 'staging_undo' ) {
					shell.bus.emit( 'refresh:/rating' );
					shell.bus.emit( 'refresh:/notifications' );
				}
			} else if ( job.status === 'failed' ) {
				shell.toast.error( job.message || __( 'The task stopped with an error.', 'helix' ) );
			} else if ( job.status === 'cancelled' ) {
				shell.toast.info( __( 'Stopped.', 'helix' ) );
			}
			setKind( '' );
		},
	} );

	useEffect( () => {
		if ( active && active.kind ) {
			setKind( active.kind );
		}
	}, [ active && active.kind ] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if ( params.create === '1' && data && data.available && data.settings.opt_in ) {
			setCreateOpen( true );
			setParams( { create: undefined } );
		}
	}, [ params.create, !! data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const startJob = ( k, promise ) =>
		promise.then( ( res ) => {
			setKind( k );
			if ( res && res.job ) {
				runner.track( res.job );
			}
			summary.refetch();
			return res;
		} );

	const create = ( name, uploads ) =>
		startJob( 'staging_build', request( '/staging/sites', { method: 'POST', data: { name, include_uploads: uploads } } ) ).then( () =>
			shell.toast.info( __( 'Creating the staging copy. You can leave this page; it keeps going.', 'helix' ) )
		);

	const remove = ( site, confirm ) =>
		startJob( 'staging_remove', request( '/staging/sites/' + site.name + '/delete', { method: 'POST', data: { confirm } } ) ).catch( ( e ) => {
			shell.toast.error( errorMessage( e ) );
			throw e;
		} );

	const repair = ( site ) => {
		setBusy( 'repair' );
		request( '/staging/sites/' + site.name + '/repair', { method: 'POST' } )
			.then( () => {
				shell.toast.success( __( 'Protection restored on the staging copy.', 'helix' ) );
				summary.refetch();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	const undo = async ( push ) => {
		const ok = await shell.confirm( {
			title: sprintf( /* translators: %d: push number */ __( 'Undo push #%d?', 'helix' ), push.id ),
			message: __( 'Helix puts back the live files and tables it kept before this push. Changes made on the live site since the push, in those tables, will be lost.', 'helix' ),
			confirmLabel: __( 'Undo push', 'helix' ),
			danger: true,
		} );
		if ( ok ) {
			startJob( 'staging_undo', request( '/staging/pushes/' + push.id + '/undo', { method: 'POST' } ) ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};

	const forget = async ( push ) => {
		const ok = await shell.confirm( {
			title: __( 'Remove this backup?', 'helix' ),
			message: __( 'The push can no longer be undone after its backup is removed.', 'helix' ),
			confirmLabel: __( 'Remove backup', 'helix' ),
			danger: true,
		} );
		if ( ok ) {
			startJob( 'staging_remove', request( '/staging/pushes/' + push.id + '/backup', { method: 'DELETE' } ) ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};

	const cancel = async () => {
		const k = kind || ( active && active.kind );
		const ok = await shell.confirm( {
			title: __( 'Stop this task?', 'helix' ),
			message:
				k === 'staging_push'
					? __( 'Live tables are only swapped at the very end, so stopping now leaves them as they are. Files already copied stay changed; use "Undo push" in the history to put them back.', 'helix' )
					: __( 'You can delete the unfinished copy afterwards to clean up.', 'helix' ),
			confirmLabel: __( 'Stop', 'helix' ),
			danger: k === 'staging_push',
		} );
		if ( ok ) {
			runner.cancel().catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};

	if ( summary.error && ! data ) {
		return (
			<div className="hlx-f-staging">
				<PageHeader title={ __( 'Staging site', 'helix' ) } icon="layers" />
				<ErrorState error={ summary.error } onRetry={ summary.refetch } />
			</div>
		);
	}

	if ( ! data ) {
		return (
			<div className="hlx-f-staging">
				<PageHeader title={ __( 'Staging site', 'helix' ) } icon="layers" description={ __( 'Test changes on a private copy, then push them to live.', 'helix' ) } />
				<Skeleton width="50%" height={ 16 } />
				<SkeletonCard lines={ 5 } />
				<SkeletonCard lines={ 3 } />
			</div>
		);
	}

	const sites = data.sites || [];
	const pushes = data.pushes || [];
	const working = runner.running || !! active;
	const canCreate = data.available && data.settings.opt_in && sites.length < data.limits.max_sites && ! working;

	return (
		<div className="hlx-f-staging">
			<PageHeader
				title={ __( 'Staging site', 'helix' ) }
				icon="layers"
				description={ __( 'Test updates and changes on a private copy of this site, then push what you choose back to live, with a backup and undo.', 'helix' ) }
				actions={
					data.available && data.settings.opt_in ? (
						<Button variant="primary" icon="plus" onClick={ () => setCreateOpen( true ) } disabled={ ! canCreate }>
							{ __( 'Create staging copy', 'helix' ) }
						</Button>
					) : null
				}
			/>

			{ ! data.available ? <Unavailable blockers={ data.blockers } isStaging={ data.is_staging } liveUrl={ data.is_staging ? null : data.live_url } /> : null }


			<ActiveJob runner={ runner } kind={ kind || ( active && active.kind ) } onCancel={ cancel } />

			{ runner.error ? (
				<Callout
					tone="danger"
					title={ __( 'Lost contact with the background task', 'helix' ) }
					action={
						<Button size="sm" onClick={ runner.retry }>
							{ __( 'Retry', 'helix' ) }
						</Button>
					}
				>
					{ errorMessage( runner.error ) }
				</Callout>
			) : null }

			{ data.available && ! data.settings.opt_in ? <OptIn data={ data } onSaved={ summary.setData } /> : null }

			{ data.available && data.settings.opt_in ? (
				sites.length ? (
					<div className="hlx-f-staging__sites">
						{ sites.map( ( s ) => (
							<SiteCard
								key={ s.name }
								site={ s }
								busy={ working ? 'job' : busy }
								available={ data.available }
								onPush={ () => setPushSite( s ) }
								onDelete={ () => setDeleting( s ) }
								onRepair={ () => repair( s ) }
							/>
						) ) }
					</div>
				) : (
					<Card>
						<EmptyState
							illustration="scan"
							title={ __( 'No staging copy yet', 'helix' ) }
							description={ __( 'Create one to try updates, a new plugin or design changes without touching the live site.', 'helix' ) }
							action={
								<Button variant="primary" icon="plus" onClick={ () => setCreateOpen( true ) } disabled={ ! canCreate }>
									{ __( 'Create staging copy', 'helix' ) }
								</Button>
							}
						>
							<Checks checks={ data.checks || [] } />
						</EmptyState>
					</Card>
				)
			) : null }

			{ /* Opt-in off or host blocked: existing copies stay listed so they can still be deleted; pushing is off. */ }
			{ ( ! data.available || ! data.settings.opt_in ) && sites.length ? (
				<div className="hlx-f-staging__sites">
					{ sites.map( ( s ) => (
						<SiteCard key={ s.name } site={ s } busy={ working ? 'job' : busy } available={ false } onPush={ () => {} } onDelete={ () => setDeleting( s ) } onRepair={ () => repair( s ) } />
					) ) }
				</div>
			) : null }

			<History pushes={ pushes } busy={ working ? 'job' : busy } onUndo={ undo } onForget={ forget } />

			{ data.available && data.settings.opt_in ? <SettingsCard settings={ data.settings } onSaved={ summary.setData } /> : null }

			<CreateModal
				open={ createOpen }
				onClose={ () => setCreateOpen( false ) }
				onCreate={ create }
				defaults={ data.settings }
				existing={ sites.map( ( s ) => s.name ) }
			/>
			<DeleteModal site={ deleting } onClose={ () => setDeleting( null ) } onDelete={ remove } />
			<PushDrawer
				site={ pushSite }
				onClose={ () => setPushSite( null ) }
				plan={ data.plan }
				planning={ ( kind || ( active && active.kind ) ) === 'staging_plan' && working }
				pushing={ ( kind || ( active && active.kind ) ) === 'staging_push' && working }
				runner={ runner }
				onStart={ ( k, promise ) => startJob( k, promise ) }
			/>
		</div>
	);
}
