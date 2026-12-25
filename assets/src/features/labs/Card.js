/**
 * Dashboard card: latest mobile Lighthouse score and the last visual check.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Card, CardHeader, ScoreRing, Skeleton, Stack, RelativeTime } from '../../components';
import { useApi } from '../../app';
import { api } from './visualApi';
import { scoreTone } from './labels';

export default function LabsCard() {
	const latest = useApi( () => api.psiLatest(), [] );
	const caps = useApi( () => api.captures( { per_page: 1 } ), [] );
	const mobile = ( ( latest.data && latest.data.items ) || [] ).filter( ( r ) => r.strategy === 'mobile' && r.scores.performance !== null );
	const avg = mobile.length ? Math.round( mobile.reduce( ( s, r ) => s + r.scores.performance, 0 ) / mobile.length ) : null;
	const last = caps.data && caps.data.items && caps.data.items[ 0 ];
	return (
		<Card className="hlx-f-labs hlx-f-labs__card">
			<CardHeader title={ __( 'Speed and visual check', 'helix' ) } icon="gauge" />
			{ latest.loading && ! latest.data ? (
				<Skeleton height={ 96 } />
			) : (
				<Stack direction="row" gap={ 4 } align="center">
					<ScoreRing score={ avg } size={ 72 } stroke={ 6 } tone={ scoreTone( avg ) } label={ avg === null ? __( 'No mobile speed score yet', 'helix' ) : sprintf( /* translators: %d: score */ __( 'Average mobile speed score: %d of 100', 'helix' ), avg ) } />
					<div>
						<p className="hlx-f-labs__card-line">
							{ avg === null
								? __( 'No speed test yet.', 'helix' )
								: sprintf( /* translators: %d: pages */ _n( 'Mobile Lighthouse score of %d page', 'Average mobile Lighthouse score of %d pages', mobile.length, 'helix' ), mobile.length ) }
						</p>
						<p className="hlx-f-labs__muted">
							{ last ? (
								<span>
									{ __( 'Last screenshots', 'helix' ) } <RelativeTime date={ last.created_at } />
								</span>
							) : (
								__( 'No screenshots yet.', 'helix' )
							) }
						</p>
					</div>
				</Stack>
			) }
			<Stack direction="row" gap={ 2 } className="hlx-f-labs__card-actions">
				<Button size="sm" variant="secondary" to="/speed-tests">
					{ __( 'Speed tests', 'helix' ) }
				</Button>
				<Button size="sm" variant="ghost" to="/visual-check">
					{ __( 'Visual check', 'helix' ) }
				</Button>
			</Stack>
		</Card>
	);
}
