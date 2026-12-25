/**
 * Dashboard card: recent changes + pending updates (span 1).
 */
import { __, sprintf, _n } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	Icon,
	RelativeTime,
	Skeleton,
	ErrorState,
	Badge,
} from '../../components';
import { useApi } from '../../app';
import { su, CATEGORY_ICONS, actionLabel } from './shared';

export default function RecentChangesCard() {
	const { data, error, loading, refetch } = useApi( () => su.summary(), [] );
	return (
		<Card className="hlx-f-safe-updates hlx-f-safe-updates__card">
			<CardHeader
				title={ __( 'Recent changes', 'helix' ) }
				icon="history"
				actions={
					<Button variant="ghost" size="sm" to="/activity" iconRight="arrow-right">
						{ __( 'All', 'helix' ) }
					</Button>
				}
			/>
			{ error ? <ErrorState error={ error } onRetry={ refetch } /> : null }
			{ loading && ! data ? (
				<ul className="hlx-f-safe-updates__mini" aria-busy="true">
					{ [ 0, 1, 2, 3 ].map( ( i ) => (
						<li key={ i }>
							<Skeleton width="70%" height={ 12 } />
						</li>
					) ) }
				</ul>
			) : null }
			{ data ? (
				<>
					{ data.recent.length ? (
						<ul className="hlx-f-safe-updates__mini">
							{ data.recent.map( ( r ) => (
								<li key={ r.id }>
									<Icon name={ CATEGORY_ICONS[ r.category ] || 'circle-dot' } size={ 16 } />
									<span className="hlx-f-safe-updates__mini-text" title={ r.object_name }>
										{ actionLabel( r.action ) }
										{ r.object_name ? <span className="hlx-f-safe-updates__muted">{ ' ' + r.object_name }</span> : null }
									</span>
									<RelativeTime date={ r.created_at } className="hlx-f-safe-updates__mini-time" />
								</li>
							) ) }
						</ul>
					) : (
						<p className="hlx-f-safe-updates__note">
							{ __( 'No changes recorded yet. Logins, plugin changes and published posts appear here.', 'helix' ) }
						</p>
					) }
					<div className="hlx-f-safe-updates__card-foot">
						<span className="hlx-f-safe-updates__muted">
							{ sprintf(
								/* translators: %d: number of changes */
								_n( '%d change in 7 days', '%d changes in 7 days', data.changes_7d, 'helix' ),
								data.changes_7d
							) }
						</span>
						<Button variant="secondary" size="sm" to="/updates" icon="package">
							{ data.pending_updates
								? sprintf(
										/* translators: %d: number of updates */
										_n( '%d update', '%d updates', data.pending_updates, 'helix' ),
										data.pending_updates
								  )
								: __( 'Updates', 'helix' ) }
						</Button>
						{ data.vulnerable ? (
							<Badge tone="danger" size="sm" icon="shield">
								{ sprintf(
									/* translators: %d: count */
									__( '%d fix vulnerabilities', 'helix' ),
									data.vulnerable
								) }
							</Badge>
						) : null }
					</div>
				</>
			) : null }
		</Card>
	);
}
