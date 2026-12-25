/**
 * Backups page: status stats, live job progress, backup list with a detail
 * drawer, destinations, and schedule + retention settings.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	DataTable,
	Badge,
	RelativeTime,
	EmptyState,
	ErrorState,
	StatCard,
	Grid,
	Callout,
	ProgressBar,
	Tabs,
	Menu,
	IconButton,
	Skeleton,
} from '../../components';
import { useApi, request, errorMessage, formatBytes } from '../../app';
import { useShell } from '../../app/shell';
import { setParams, useRoute } from '../../app/router';
import useBackupJob from './useBackupJob';
import ArchiveDrawer from './ArchiveDrawer';
import RestoreModal from './RestoreModal';
import RunModal from './RunModal';
import Destinations from './Destinations';
import { SettingsForm } from './Settings';
import { kindOf, TRIGGERS } from './labels';
import StatusBadge from './StatusBadge';

const PER_PAGE = 20;

function whereStored( row ) {
	const places = [];
	if ( row.has_local ) {
		places.push( __( 'This server', 'helix' ) );
	}
	( row.remote || [] ).forEach( ( r ) => {
		if ( r.status === 'uploaded' ) {
			places.push( r.label );
		}
	} );
	return places.length ? places.join( ', ' ) : '—';
}

function JobCard( { runner, onCancel } ) {
	const job = runner.job;
	if ( ! job || ! runner.running ) {
		return null;
	}
	const restore = job.id.indexOf( 'backups_restore' ) === 0;
	return (
		<Card className="hlx-f-backups__job" aria-live="polite">
			<div className="hlx-f-backups__job-row">
				<div className="hlx-f-backups__job-text">
					<strong>{ restore ? __( 'Restore in progress', 'helix' ) : __( 'Backup in progress', 'helix' ) }</strong>
					<span className="hlx-f-backups__muted">{ job.message || __( 'Starting…', 'helix' ) }</span>
				</div>
				<Button variant="ghost" size="sm" icon="stop" onClick={ onCancel }>
					{ __( 'Cancel', 'helix' ) }
				</Button>
			</div>
			<ProgressBar value={ job.percent } max={ 100 } label={ restore ? __( 'Restore progress', 'helix' ) : __( 'Backup progress', 'helix' ) } />
			<p className="hlx-f-backups__fine">
				{ restore
					? __( 'Keep this tab open for the fastest restore. The live database is only switched at the very end, in one step.', 'helix' )
					: __( 'You can leave this page: the backup keeps running in the background with WP-Cron, only slower.', 'helix' ) }
			</p>
			{ runner.error ? (
				<Callout tone="warning" title={ __( 'Lost contact with the job', 'helix' ) }>
					{ errorMessage( runner.error ) }{ ' ' }
					{ __( 'Helix keeps retrying. If a restore just switched the database, you may need to log in again.', 'helix' ) }
				</Callout>
			) : null }
		</Card>
	);
}

export default function BackupsPage() {
	const shell = useShell();
	const route = useRoute();
	const params = ( route && route.params ) || {};
	const tab = [ 'archives', 'destinations', 'settings' ].indexOf( params.tab ) !== -1 ? params.tab : 'archives';
	const page = Math.max( 1, parseInt( params.paged, 10 ) || 1 );
	const [ drawer, setDrawer ] = useState( null );
	const [ restoreFor, setRestoreFor ] = useState( null );
	const [ runOpen, setRunOpen ] = useState( params.run === '1' );

	useEffect( () => {
		shell.setPageTitle( __( 'Backups', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const summary = useApi( () => request( '/backups/summary', { query: { probe: 1 } } ), [] );
	const list = useApi( () => request( '/backups/archives', { query: { page, per_page: PER_PAGE } } ), [ page ] );
	const refresh = () => {
		summary.refetch();
		list.refetch();
	};

	const runner = useBackupJob( summary.data && summary.data.job, {
		onDone: ( job ) => {
			refresh();
			shell.bus.emit( 'refresh:/rating' );
			shell.bus.emit( 'refresh:/notifications' );
			const restore = job && job.id.indexOf( 'backups_restore' ) === 0;
			const failed = job && ( job.status === 'failed' || ( job.result && job.result.error ) );
			if ( job && job.status === 'cancelled' ) {
				shell.toast.info( restore ? __( 'Restore cancelled.', 'helix' ) : __( 'Backup cancelled.', 'helix' ) );
			} else if ( failed ) {
				shell.toast.error( job.message || __( 'The job failed.', 'helix' ) );
			} else if ( job ) {
				shell.toast.success( job.message || __( 'Done.', 'helix' ) );
				if ( restore && job.result && job.result.relogin ) {
					shell.toast.info( __( 'The database was restored. If WordPress asks you to log in, use the users and passwords from the backup.', 'helix' ) );
				}
			}
		},
	} );

	const data = summary.data;
	const rows = ( list.data && list.data.items ) || [];
	const total = ( list.data && list.data.total ) || 0;

	const cancelJob = async () => {
		const restore = runner.job && runner.job.id.indexOf( 'backups_restore' ) === 0;
		const ok = await shell.confirm( {
			title: restore ? __( 'Cancel the restore?', 'helix' ) : __( 'Cancel the backup?', 'helix' ),
			message: restore
				? __( 'If the database was not switched yet, nothing on the live site changes. If files are being restored, the files written so far stay.', 'helix' )
				: __( 'The partial backup is deleted.', 'helix' ),
			confirmLabel: __( 'Cancel job', 'helix' ),
			danger: restore,
		} );
		if ( ok ) {
			runner.cancel().catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};

	const onStarted = ( job ) => {
		runner.track( job );
		summary.refetch();
		list.refetch();
	};

	const remove = async ( row ) => {
		const hasRemote = ( row.remote || [] ).some( ( r ) => r.status === 'uploaded' );
		const ok = await shell.confirm( {
			title: sprintf( /* translators: %s: backup number */ __( 'Delete %s?', 'helix' ), row.number ),
			message: hasRemote
				? __( 'The copy on this server is deleted, and so are the off-site copies of this backup. This cannot be undone.', 'helix' )
				: __( 'The backup files on this server are deleted. This cannot be undone.', 'helix' ),
			confirmLabel: __( 'Delete backup', 'helix' ),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		request( '/backups/archives/' + row.id + '/delete', { method: 'POST', data: { remote: hasRemote } } )
			.then( () => {
				shell.toast.success( __( 'Backup deleted.', 'helix' ) );
				setDrawer( null );
				refresh();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};

	if ( summary.error && ! data ) {
		return (
			<div className="hlx-f-backups">
				<PageHeader title={ __( 'Backups', 'helix' ) } icon="archive" />
				<ErrorState error={ summary.error } onRetry={ summary.refetch } />
			</div>
		);
	}

	const busy = runner.running;
	const destinations = ( data && data.destinations ) || [];
	const unreachable = destinations.filter( ( d ) => d.last_test && ! d.last_test.ok ).length;
	const settings = ( data && data.settings ) || {};

	const columns = [
		{
			key: 'number',
			label: __( 'Backup', 'helix' ),
			primary: true,
			render: ( r ) => (
				<span className="hlx-f-backups__name">
					<span className="hlx-f-backups__number">{ r.number }</span>
					{ r.note ? <span className="hlx-f-backups__muted">{ r.note }</span> : null }
				</span>
			),
		},
		{
			key: 'kind',
			label: __( 'Type', 'helix' ),
			render: ( r ) => (
				<Badge tone={ r.kind === 'safety' ? 'warning' : 'neutral' } icon={ kindOf( r.kind ).icon } size="sm">
					{ kindOf( r.kind ).short }
				</Badge>
			),
		},
		{ key: 'status', label: __( 'Status', 'helix' ), render: ( r ) => <StatusBadge status={ r.status } /> },
		{ key: 'size', label: __( 'Size', 'helix' ), numeric: true, render: ( r ) => ( r.size ? formatBytes( r.size ) : '—' ) },
		{ key: 'where', label: __( 'Stored on', 'helix' ), render: ( r ) => <span className="hlx-f-backups__where">{ whereStored( r ) }</span> },
		{
			key: 'created_at',
			label: __( 'Created', 'helix' ),
			render: ( r ) => (
				<span className="hlx-f-backups__when">
					<RelativeTime date={ r.created_at } />
					<span className="hlx-f-backups__muted">{ TRIGGERS[ r.trigger ] || r.trigger }</span>
				</span>
			),
		},
		{
			key: 'actions',
			label: __( 'Actions', 'helix' ),
			hideLabel: true,
			align: 'end',
			render: ( r ) => (
				<span className="hlx-f-backups__row-actions" onClick={ ( e ) => e.stopPropagation() } onKeyDown={ ( e ) => e.stopPropagation() } role="presentation">
					{ r.status === 'complete' || r.status === 'remote' ? (
						<Button size="sm" variant="secondary" icon="rotate-ccw" disabled={ busy } onClick={ () => setRestoreFor( r ) }>
							{ __( 'Restore', 'helix' ) }
							<span className="screen-reader-text"> { r.number }</span>
						</Button>
					) : null }
					<Menu
						label={ sprintf( /* translators: %s: backup number */ __( 'More actions for %s', 'helix' ), r.number ) }
						placement="bottom-end"
						trigger={ <IconButton icon="dots-vertical" label={ sprintf( /* translators: %s: backup number */ __( 'More actions for %s', 'helix' ), r.number ) } size="sm" variant="ghost" /> }
						items={ [
							{ id: 'details', label: __( 'Details and downloads', 'helix' ), icon: 'file-text', onSelect: () => setDrawer( r.id ) },
							{ separator: true },
							{ id: 'delete', label: __( 'Delete', 'helix' ), icon: 'trash', danger: true, disabled: r.status === 'running', onSelect: () => remove( r ) },
						] }
					/>
				</span>
			),
		},
	];

	const archivesTab = (
		<Card pad={ false } className="hlx-f-backups__table-card">
			<DataTable
				caption={ __( 'Backups made by Helix, newest first', 'helix' ) }
				columns={ columns }
				rows={ rows }
				rowKey={ ( r ) => r.id }
				rowLabel={ ( r ) => r.number }
				onRowClick={ ( r ) => setDrawer( r.id ) }
				loading={ list.loading && ! list.data }
				skeletonRows={ 4 }
				page={ page }
				perPage={ PER_PAGE }
				total={ total }
				onPage={ ( p ) => setParams( { paged: p > 1 ? p : undefined } ) }
				empty={
					<EmptyState
						compact
						title={ __( 'No backups yet', 'helix' ) }
						description={
							data && data.host && data.host.wpcom
								? __( 'WordPress.com already backs up this site every day. Make an extra database or uploads copy here when you want one you can download.', 'helix' )
								: __( 'Make the first backup now. It runs in the background and you can keep working.', 'helix' )
						}
						action={
							<Button variant="primary" icon="play" disabled={ busy } onClick={ () => setRunOpen( true ) }>
								{ __( 'Back up now', 'helix' ) }
							</Button>
						}
					/>
				}
			/>
		</Card>
	);

	return (
		<div className="hlx-f-backups">
			<PageHeader
				title={ __( 'Backups', 'helix' ) }
				icon="archive"
				description={ __( 'Database and file backups, off-site copies with your own storage, and a restore that checks every file first.', 'helix' ) }
				actions={
					<Button variant="primary" icon="play" disabled={ busy || ! data } onClick={ () => setRunOpen( true ) }>
						{ __( 'Back up now', 'helix' ) }
					</Button>
				}
			/>

			{ data && data.host.wpcom ? (
				<Callout tone="info" icon="shield-check" title={ __( 'WordPress.com already backs up this site', 'helix' ) }>
					{ __( 'WordPress.com (Jetpack VaultPress Backup) saves the whole site every day, with a restore button in the WordPress.com dashboard. Helix adds database and uploads copies you can download or send to your own storage. Full-site file backups and plugin or theme restores stay with WordPress.com, so Helix never overwrites files the host manages.', 'helix' ) }
				</Callout>
			) : null }
			{ data && data.storage && data.storage.web === 'obscured' ? (
				<Callout tone="warning" icon="lock" title={ __( 'This server ignores the folder protection rules', 'helix' ) }>
					{ __( 'Your web server (often nginx, as on WordPress.com) does not read the .htaccess rules Helix puts in the backup folder. The files are still hidden behind long random folder names that are never linked anywhere, but they are not locked. Send backups to off-site storage and turn off “Keep a copy on this server after uploading” for the strongest protection.', 'helix' ) }
				</Callout>
			) : null }
			{ data && ! data.capabilities.zip ? (
				<Callout tone="warning" title={ __( 'File backups are not available on this server', 'helix' ) }>
					{ __( 'The PHP zip extension is missing. Database backups still work. Ask your host to enable “zip” for file backups.', 'helix' ) }
				</Callout>
			) : null }
			{ data && data.last_failed ? (
				<Callout
					tone="danger"
					title={ sprintf( /* translators: %s: backup number */ __( 'The last backup (%s) failed', 'helix' ), data.last_failed.number ) }
					action={
						<Button size="sm" variant="secondary" onClick={ () => setDrawer( data.last_failed.id ) }>
							{ __( 'See details', 'helix' ) }
						</Button>
					}
				>
					{ data.last_failed.error || __( 'The backup stopped before it was complete.', 'helix' ) }
				</Callout>
			) : null }

			<Grid min={ 200 } gap={ 4 } className="hlx-f-backups__stats">
				<StatCard
					label={ __( 'Last backup', 'helix' ) }
					icon="history"
					loading={ ! data }
					value={ data && data.last ? <RelativeTime date={ data.last.created_at } /> : __( 'Never', 'helix' ) }
					hint={ data && data.last ? kindOf( data.last.kind ).label + ' · ' + formatBytes( data.last.size ) : __( 'No complete backup yet', 'helix' ) }
					tone={ data && data.last ? 'success' : 'warning' }
				/>
				<StatCard
					label={ __( 'Next scheduled', 'helix' ) }
					icon="calendar"
					loading={ ! data }
					value={ data && data.next_run ? <RelativeTime date={ data.next_run } /> : __( 'Off', 'helix' ) }
					hint={ data && data.next_run ? kindOf( settings.schedule_kind ).label : __( 'Turn on a schedule in Settings', 'helix' ) }
					onClick={ () => setParams( { tab: 'settings' } ) }
				/>
				<StatCard
					label={ __( 'Stored on this server', 'helix' ) }
					icon="server"
					loading={ ! data }
					value={ data ? formatBytes( data.storage.used ) : '' }
					hint={ data && data.storage.free !== null ? sprintf( /* translators: %s: free space */ __( '%s free on the disk', 'helix' ), formatBytes( data.storage.free ) ) : __( 'Free space not reported by the host', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Off-site destinations', 'helix' ) }
					icon="cloud"
					loading={ ! data }
					value={ destinations.length }
					tone={ unreachable ? 'danger' : undefined }
					hint={
						unreachable
							? sprintf( /* translators: %d: count */ __( '%d unreachable', 'helix' ), unreachable )
							: destinations.length
							? __( 'All answered last time', 'helix' )
							: __( 'Backups stay on this server', 'helix' )
					}
					onClick={ () => setParams( { tab: 'destinations' } ) }
				/>
			</Grid>

			<JobCard runner={ runner } onCancel={ cancelJob } />

			{ ! data ? (
				<Skeleton height={ 240 } />
			) : (
				<Tabs
					label={ __( 'Backup sections', 'helix' ) }
					selected={ tab }
					onSelect={ ( id ) => setParams( { tab: id === 'archives' ? undefined : id, paged: undefined } ) }
					tabs={ [
						{ id: 'archives', label: __( 'Backups', 'helix' ), icon: 'archive', count: data.counts.total, content: archivesTab },
						{
							id: 'destinations',
							label: __( 'Destinations', 'helix' ),
							icon: 'cloud',
							count: destinations.length,
							content: <Destinations summary={ data } onChange={ refresh } />,
						},
						{
							id: 'settings',
							label: __( 'Schedule and settings', 'helix' ),
							icon: 'settings',
							content: (
								<Card>
									<CardHeader title={ __( 'Schedule and settings', 'helix' ) } icon="calendar" />
									<SettingsForm summary={ data } onSaved={ ( next ) => summary.setData( next ) } />
								</Card>
							),
						},
					] }
				/>
			) }

			<ArchiveDrawer
				id={ drawer }
				onClose={ () => setDrawer( null ) }
				busy={ busy }
				onRestore={ ( row ) => {
					setDrawer( null );
					setRestoreFor( row );
				} }
				onDelete={ remove }
			/>
			<RestoreModal
				archive={ restoreFor }
				onClose={ () => setRestoreFor( null ) }
				onStarted={ ( job ) => {
					setRestoreFor( null );
					onStarted( job );
					shell.toast.info( __( 'Restore started. A safety backup of the current database is taken first.', 'helix' ) );
				} }
			/>
			<RunModal
				open={ runOpen }
				summary={ data }
				onClose={ () => {
					setRunOpen( false );
					if ( params.run ) {
						setParams( { run: undefined } );
					}
				} }
				onStarted={ ( res ) => {
					setRunOpen( false );
					onStarted( res.job );
					shell.toast.info( __( 'Backup started. It keeps running in the background if you leave this page.', 'helix' ) );
				} }
			/>
		</div>
	);
}
