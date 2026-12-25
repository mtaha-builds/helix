/**
 * Backup detail drawer: summary, files with authenticated downloads, off-site
 * copies with a remote check, and restore / delete.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Drawer, Button, Badge, KeyValue, RelativeTime, Callout, Skeleton, ErrorState, Icon, Stack, CopyButton } from '../../components';
import { useApi, request, errorMessage, formatBytes, formatNumber } from '../../app';
import { useShell } from '../../app/shell';
import { kindOf, TRIGGERS, ROOTS } from './labels';
import StatusBadge from './StatusBadge';

function Files( { files } ) {
	if ( ! files.length ) {
		return <p className="hlx-f-backups__muted">{ __( 'No files are listed for this backup.', 'helix' ) }</p>;
	}
	return (
		<ul className="hlx-f-backups__files">
			{ files.map( ( f ) => (
				<li key={ f.name } className="hlx-f-backups__file">
					<Icon name={ f.role === 'database' ? 'database' : f.role === 'manifest' ? 'file-text' : 'package' } size={ 16 } />
					<span className="hlx-f-backups__file-main">
						<span className="hlx-f-backups__file-name">{ f.name }</span>
						<span className="hlx-f-backups__muted">
							{ formatBytes( f.size ) }
							{ f.sha256 ? (
								<>
									{ ' · ' }
									<span title={ f.sha256 }>{ 'SHA-256 ' + f.sha256.slice( 0, 12 ) + '…' }</span>
									<CopyButton text={ f.sha256 } label={ sprintf( /* translators: %s: file */ __( 'Copy the checksum of %s', 'helix' ), f.name ) } size="sm" />
								</>
							) : null }
						</span>
					</span>
					{ f.local && f.download ? (
						<Button size="sm" variant="secondary" icon="download" href={ f.download }>
							{ __( 'Download', 'helix' ) }
							<span className="screen-reader-text"> { f.name }</span>
						</Button>
					) : (
						<Badge size="sm" tone="neutral" icon="cloud">
							{ __( 'Off-site only', 'helix' ) }
						</Badge>
					) }
				</li>
			) ) }
		</ul>
	);
}

function Body( { id, busy, onRestore, onDelete } ) {
	const shell = useShell();
	const { data, error, loading, refetch } = useApi( () => request( '/backups/archives/' + id ), [ id ] );
	const [ checking, setChecking ] = useState( false );
	const [ checks, setChecks ] = useState( null );

	if ( error && ! data ) {
		return <ErrorState error={ error } onRetry={ refetch } compact />;
	}
	if ( loading || ! data ) {
		return <Skeleton lines={ 8 } />;
	}
	const restorable = data.status === 'complete' || data.status === 'remote';
	const check = () => {
		setChecking( true );
		request( '/backups/archives/' + id + '/check', { method: 'POST' } )
			.then( ( res ) => setChecks( res.results ) )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setChecking( false ) );
	};
	const m = data.manifest || {};
	return (
		<div className="hlx-f-backups__drawer-body">
			{ data.error ? (
				<Callout tone={ data.status === 'failed' ? 'danger' : 'neutral' } title={ data.status === 'failed' ? __( 'Why it failed', 'helix' ) : __( 'Note', 'helix' ) }>
					{ data.error }
				</Callout>
			) : null }
			<KeyValue
				items={ [
					{ label: __( 'Status', 'helix' ), value: <StatusBadge status={ data.status } /> },
					{ label: __( 'Type', 'helix' ), value: kindOf( data.kind ).label },
					{ label: __( 'Started by', 'helix' ), value: TRIGGERS[ data.trigger ] || data.trigger },
					{ label: __( 'Created', 'helix' ), value: <RelativeTime date={ data.created_at } /> },
					{ label: __( 'Size', 'helix' ), value: data.size ? formatBytes( data.size ) : '—' },
					{ label: __( 'Database', 'helix' ), value: data.tables ? sprintf( /* translators: 1: tables, 2: rows */ __( '%1$s tables, %2$s rows', 'helix' ), formatNumber( data.tables ), formatNumber( data.rows ) ) : __( 'Not included', 'helix' ) },
					{ label: __( 'Files', 'helix' ), value: data.roots.length ? sprintf( /* translators: 1: files, 2: folders */ __( '%1$s files from %2$s', 'helix' ), formatNumber( data.file_count ), data.roots.map( ( r ) => ROOTS[ r ] || r ).join( ', ' ) ) : __( 'Not included', 'helix' ) },
					{ label: __( 'Site address', 'helix' ), value: data.site_url || '—' },
					{ label: __( 'WordPress', 'helix' ), value: data.wp_version || '—' },
				] }
			/>
			{ data.skipped ? (
				<Callout tone="warning" title={ sprintf( /* translators: %d: count */ __( '%d items were skipped', 'helix' ), data.skipped ) }>
					<ul className="hlx-f-backups__skipped">
						{ ( m.skipped || [] ).slice( 0, 10 ).map( ( s ) => (
							<li key={ s[ 0 ] }>
								<code>{ s[ 0 ] }</code> — { s[ 1 ] }
							</li>
						) ) }
					</ul>
				</Callout>
			) : null }

			<h3 className="hlx-f-backups__h3">{ __( 'Files in this backup', 'helix' ) }</h3>
			<Files files={ data.files } />
			<p className="hlx-f-backups__fine">
				{ __( 'Downloads go through your logged-in session; the backup folder itself is never public. The database file is plain SQL (gzip) and imports with phpMyAdmin or “wp db import”. The ZIP parts unpack with any unzip tool.', 'helix' ) }
			</p>

			<h3 className="hlx-f-backups__h3">{ __( 'Off-site copies', 'helix' ) }</h3>
			{ data.remote.length ? (
				<>
					<ul className="hlx-f-backups__remote">
						{ data.remote.map( ( r ) => {
							const result = checks && checks.find( ( c ) => c.destination === r.destination );
							return (
								<li key={ r.destination }>
									<Icon name="cloud" size={ 16 } />
									<span className="hlx-f-backups__file-main">
										<strong>{ r.label }</strong>
										<span className="hlx-f-backups__muted">
											{ r.status === 'uploaded'
												? r.verified === 'checksum'
													? __( 'Uploaded, checksum confirmed by the storage', 'helix' )
													: __( 'Uploaded, size confirmed', 'helix' )
												: r.status === 'deleted'
												? __( 'Removed by retention', 'helix' )
												: r.status === 'failed'
												? __( 'Upload failed', 'helix' ) + ( r.error ? ': ' + r.error : '' )
												: r.status }
											{ r.at ? (
												<>
													{ ' · ' }
													<RelativeTime date={ r.at } />
												</>
											) : null }
										</span>
										{ result ? (
											<span className={ 'hlx-f-backups__check ' + ( result.ok ? 'is-ok' : 'is-bad' ) }>
												<Icon name={ result.ok ? 'check-circle' : 'x-circle' } size={ 14 } /> { result.message }
											</span>
										) : null }
									</span>
								</li>
							);
						} ) }
					</ul>
					<Button size="sm" variant="secondary" icon="refresh" loading={ checking } disabled={ checking } onClick={ check }>
						{ __( 'Check the off-site copy', 'helix' ) }
					</Button>
				</>
			) : (
				<p className="hlx-f-backups__muted">{ __( 'This backup was kept on this server only.', 'helix' ) }</p>
			) }

			<Stack direction="row" gap={ 2 } justify="space-between" className="hlx-f-backups__drawer-actions">
				<Button variant="ghost" icon="trash" onClick={ () => onDelete( data ) } disabled={ data.status === 'running' }>
					{ __( 'Delete', 'helix' ) }
				</Button>
				{ restorable ? (
					<Button variant="primary" icon="rotate-ccw" disabled={ busy } onClick={ () => onRestore( data ) }>
						{ __( 'Restore this backup', 'helix' ) }
					</Button>
				) : null }
			</Stack>
		</div>
	);
}

export default function ArchiveDrawer( { id, onClose, busy, onRestore, onDelete } ) {
	return (
		<Drawer open={ !! id } onClose={ onClose } width={ 560 } title={ __( 'Backup details', 'helix' ) } className="hlx-f-backups hlx-f-backups__drawer">
			{ id ? <Body id={ id } busy={ busy } onRestore={ onRestore } onDelete={ onDelete } /> : null }
		</Drawer>
	);
}
