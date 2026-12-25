/**
 * Dashboard card (span 1): mode, options on, cache and image savings.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, Skeleton, ErrorState } from '../../components';
import { useApi, request, formatBytes, formatNumber } from '../../app';
import { ModeBadge, activeCount } from './parts';

export default function SpeedCard() {
	const { data, error, loading, refetch } = useApi( () => request( '/speed/summary' ), [] );

	let body;
	if ( error && ! data ) {
		body = <ErrorState error={ error } onRetry={ refetch } compact />;
	} else if ( loading && ! data ) {
		body = (
			<div className="hlx-f-speed__card-skeleton">
				<Skeleton width="45%" height={ 24 } />
				<Skeleton lines={ 3 } />
			</div>
		);
	} else {
		const blocked = data.blocked || {};
		const active = activeCount( data.settings, blocked );
		const imgs = data.images.stats;
		const results = data.results || [];
		const last = results[ 0 ];
		const saving = last && last.before.total_bytes ? Math.round( ( 1 - last.after.total_bytes / last.before.total_bytes ) * 100 ) : null;
		body = (
			<>
				<div className="hlx-f-speed__card-mode">
					<ModeBadge live={ !! data.settings.live } active={ active } />
				</div>
				<ul className="hlx-f-speed__card-list">
					<li>
						<span>{ __( 'Options on', 'helix' ) }</span>
						<strong>{ formatNumber( active ) }</strong>
					</li>
					<li>
						<span>{ __( 'Page cache', 'helix' ) }</span>
						<strong>
							{ data.host.wpcom
								? __( 'WordPress.com edge', 'helix' )
								: data.cache.active
								? sprintf( /* translators: %s: pages */ __( '%s pages', 'helix' ), formatNumber( data.cache.stats.files ) )
								: __( 'Off', 'helix' ) }
						</strong>
					</li>
					<li>
						<span>{ __( 'Image savings', 'helix' ) }</span>
						<strong>{ imgs.saved ? formatBytes( imgs.saved ) : '—' }</strong>
					</li>
					{ saving !== null ? (
						<li>
							<span>{ __( 'Last measured page', 'helix' ) }</span>
							<strong>
								{ saving > 0
									? sprintf( /* translators: %d: percent */ __( '%d%% lighter', 'helix' ), saving )
									: __( 'No change', 'helix' ) }
							</strong>
						</li>
					) : null }
				</ul>
				{ ! active && ! data.cache.active ? (
					<p className="hlx-f-speed__muted">{ __( 'Everything is off. Test options on one page before applying them to visitors.', 'helix' ) }</p>
				) : null }
			</>
		);
	}

	return (
		<Card className="hlx-f-speed hlx-f-speed__card">
			<CardHeader
				title={ __( 'Speed toolkit', 'helix' ) }
				icon="zap"
				level={ 3 }
				actions={
					<Button variant="ghost" size="sm" to="/speed" iconRight="arrow-right">
						{ __( 'Open', 'helix' ) }
					</Button>
				}
			/>
			{ body }
		</Card>
	);
}
