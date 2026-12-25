/**
 * Dashboard card (span 1): last backup, next run and off-site status.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, RelativeTime, Skeleton, ErrorState, Icon } from '../../components';
import { useApi, request, formatBytes } from '../../app';
import { kindOf } from './labels';

export default function BackupsCard() {
	const { data, error, loading, refetch } = useApi( () => request( '/backups/summary' ), [] );

	let body;
	if ( error && ! data ) {
		body = <ErrorState error={ error } onRetry={ refetch } compact />;
	} else if ( loading && ! data ) {
		body = (
			<div className="hlx-f-backups__card-skeleton">
				<Skeleton width="50%" height={ 24 } />
				<Skeleton lines={ 2 } />
			</div>
		);
	} else if ( ! data.last ) {
		body = (
			<div className="hlx-f-backups__card-empty">
				<p className="hlx-f-backups__muted">
					{ data.host.wpcom
						? __( 'WordPress.com backs up this site daily. Make an extra copy you can download.', 'helix' )
						: __( 'No backup yet. The first one runs in the background.', 'helix' ) }
				</p>
				<Button variant="secondary" size="sm" icon="play" to="/backups" params={ { run: '1' } }>
					{ __( 'Back up now', 'helix' ) }
				</Button>
			</div>
		);
	} else {
		const offsite = ( data.last.remote || [] ).some( ( r ) => r.status === 'uploaded' );
		body = (
			<>
				<div className="hlx-f-backups__card-hero">
					<span className={ 'hlx-f-backups__card-big' + ( data.last_failed ? ' is-bad' : '' ) }>
						<RelativeTime date={ data.last.created_at } />
					</span>
					<span className="hlx-f-backups__muted">
						{ sprintf( /* translators: 1: kind, 2: size */ __( '%1$s · %2$s', 'helix' ), kindOf( data.last.kind ).label, formatBytes( data.last.size ) ) }
					</span>
				</div>
				<ul className="hlx-f-backups__card-list">
					<li>
						<Icon name={ offsite ? 'cloud' : 'server' } size={ 16 } />
						{ offsite ? __( 'Copy stored off-site', 'helix' ) : __( 'On this server only', 'helix' ) }
					</li>
					<li>
						<Icon name="calendar" size={ 16 } />
						{ data.next_run ? (
							<>
								{ __( 'Next', 'helix' ) } <RelativeTime date={ data.next_run } />
							</>
						) : (
							__( 'No schedule', 'helix' )
						) }
					</li>
					{ data.last_failed ? (
						<li className="is-bad">
							<Icon name="x-circle" size={ 16 } />
							{ __( 'The latest backup failed', 'helix' ) }
						</li>
					) : null }
				</ul>
			</>
		);
	}

	return (
		<Card className="hlx-f-backups hlx-f-backups__card">
			<CardHeader
				title={ __( 'Backups', 'helix' ) }
				icon="archive"
				actions={
					<Button variant="ghost" size="sm" to="/backups" iconRight="arrow-right">
						{ __( 'Open', 'helix' ) }
					</Button>
				}
			/>
			{ body }
		</Card>
	);
}
