/**
 * Dashboard card "Speed": field p75 when collected, else the last profile.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, Skeleton, ErrorState, Badge, RelativeTime } from '../../components';
import { useApi, request } from '../../app';
import { METRICS, RATING, formatMetric, formatMs, shortUrl } from './labels';

export default function SpeedCard() {
	const o = useApi( () => request( '/performance-lab/overview' ), [] );
	let body;
	if ( o.loading && ! o.data ) {
		body = <Skeleton lines={ 4 } />;
	} else if ( o.error && ! o.data ) {
		body = <ErrorState error={ o.error } onRetry={ o.refetch } compact />;
	} else {
		const v = o.data.vitals;
		const p = o.data.profile;
		if ( v && v.samples > 0 ) {
			body = (
				<>
					<ul className="hlx-f-performance-lab__card-list">
						{ METRICS.filter( ( m ) => m.core ).map( ( m ) => {
							const s = v.metrics[ m.id ];
							const r = RATING[ s.rating ];
							return (
								<li key={ m.id }>
									<span className="hlx-f-performance-lab__card-label">{ m.short }</span>
									<span className="hlx-f-performance-lab__num">{ formatMetric( m.id, s.p75 ) }</span>
									{ r ? <Badge size="sm" tone={ r.tone } icon={ r.icon }>{ r.label }</Badge> : <Badge size="sm" tone="neutral">{ __( 'No data', 'helix' ) }</Badge> }
								</li>
							);
						} ) }
					</ul>
					<p className="hlx-muted hlx-f-performance-lab__fine">
						{ sprintf( /* translators: %d: samples */ __( 'p75 from %d visitor samples, last 7 days', 'helix' ), v.samples ) }
					</p>
				</>
			);
		} else if ( p && p.status === 'done' ) {
			const top = ( p.data.components || [] ).find( ( c ) => c.type !== 'core' && c.slug !== 'helix' );
			body = (
				<>
					<div className="hlx-f-performance-lab__card-big">
						<span className="hlx-f-performance-lab__num">{ formatMs( p.total_ms ) }</span>
						<span className="hlx-muted">{ sprintf( /* translators: %s: path */ __( 'server time for %s', 'helix' ), shortUrl( p.url ) ) }</span>
					</div>
					{ top ? (
						<p className="hlx-f-performance-lab__fine">
							{ sprintf( /* translators: 1: name, 2: time */ __( 'Heaviest: %1$s (%2$s)', 'helix' ), top.name, formatMs( top.hook_ms ) ) }
						</p>
					) : null }
					<p className="hlx-muted hlx-f-performance-lab__fine">
						{ __( 'Profiled', 'helix' ) } <RelativeTime date={ p.created_at } />
					</p>
				</>
			);
		} else {
			body = (
				<p className="hlx-muted">
					{ __( 'No speed data yet. Profile a page to see what each plugin costs, or turn on real-user Web Vitals.', 'helix' ) }
				</p>
			);
		}
	}
	const hasVitals = o.data && o.data.vitals && o.data.vitals.samples > 0;
	return (
		<Card className="hlx-f-performance-lab hlx-f-performance-lab__card">
			<CardHeader
				title={ __( 'Speed', 'helix' ) }
				icon="gauge"
				actions={
					<Button variant="ghost" size="sm" iconRight="arrow-right" to={ hasVitals ? '/vitals' : '/profiler' }>
						{ hasVitals ? __( 'Web Vitals', 'helix' ) : __( 'Profiler', 'helix' ) }
					</Button>
				}
			/>
			{ body }
		</Card>
	);
}
