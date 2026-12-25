/**
 * Dashboard card (span 1): removable database clutter + hardening coverage.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	Skeleton,
	RelativeTime,
	ErrorState,
	ProgressBar,
} from '../../components';
import { useApi, formatBytes, formatNumber } from '../../app';
import mntApi from './api';

export default function DashboardCard() {
	const { data, error, loading, refetch } = useApi( () => mntApi.summary(), [] );
	return (
		<Card className="hlx-f-maintenance hlx-f-maintenance__card">
			<CardHeader
				title={ __( 'Maintenance', 'helix' ) }
				subtitle={ __( 'Database clutter and hardening', 'helix' ) }
				icon="broom"
			/>
			{ error && ! data ? (
				<ErrorState error={ error } onRetry={ refetch } title={ __( 'Could not load maintenance status', 'helix' ) } />
			) : loading && ! data ? (
				<div className="hlx-f-maintenance__card-body" aria-hidden="true">
					<Skeleton width="50%" height={ 24 } />
					<Skeleton width="80%" height={ 12 } />
					<Skeleton width="100%" height={ 6 } />
					<Skeleton width="60%" height={ 12 } />
				</div>
			) : (
				<div className="hlx-f-maintenance__card-body">
					<div className="hlx-f-maintenance__card-metric">
						<span className="hlx-f-maintenance__card-value">{ formatNumber( data.cleanable_items ) }</span>
						<span className="hlx-f-maintenance__card-label">
							{ data.cleanable_items
								? sprintf(
									/* translators: %s: size */
									__( 'removable rows · about %s', 'helix' ),
									formatBytes( data.cleanable_bytes )
								)
								: __( 'removable rows · database is tidy', 'helix' ) }
						</span>
					</div>
					{ data.top && data.top.length ? (
						<ul className="hlx-f-maintenance__card-list">
							{ data.top.map( ( t ) => (
								<li key={ t.id }>
									<span>{ t.label }</span>
									<span className="hlx-f-maintenance__num">{ formatNumber( t.count ) }</span>
								</li>
							) ) }
						</ul>
					) : null }
					<div className="hlx-f-maintenance__card-hardening">
						<ProgressBar
							value={ data.hardening_on }
							max={ Math.max( 1, data.hardening_total ) }
							size="sm"
							label={ __( 'Hardening rules on', 'helix' ) }
							valueText={ sprintf(
								/* translators: 1: on, 2: total */
								__( '%1$d of %2$d', 'helix' ),
								data.hardening_on,
								data.hardening_total
							) }
							showValue
						/>
					</div>
					<p className="hlx-f-maintenance__card-foot">
						{ data.last_cleanup ? (
							<>
								{ __( 'Last cleanup', 'helix' ) } <RelativeTime date={ data.last_cleanup } />
							</>
						) : (
							__( 'No cleanup run yet', 'helix' )
						) }
					</p>
					<div className="hlx-f-maintenance__card-actions">
						<Button size="sm" variant="secondary" to="/cleanup">
							{ __( 'Review cleanup', 'helix' ) }
						</Button>
						<Button size="sm" variant="ghost" to="/hardening">
							{ __( 'Hardening', 'helix' ) }
						</Button>
					</div>
				</div>
			) }
		</Card>
	);
}
