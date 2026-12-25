/**
 * Dashboard card (span 1): sites down, average uptime, heartbeat.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, Link, RelativeTime, Skeleton, ErrorState, Icon } from '../../components';
import { useApi, request } from '../../app';
import { pct, pctTone, host } from './labels';

export default function UptimeCard() {
	const { data, error, loading, refetch } = useApi( () => request( '/uptime/summary' ), [] );

	let body;
	if ( error && ! data ) {
		body = <ErrorState error={ error } onRetry={ refetch } compact />;
	} else if ( loading && ! data ) {
		body = (
			<div className="hlx-f-uptime__card-skeleton">
				<Skeleton width="40%" height={ 28 } />
				<Skeleton lines={ 3 } />
			</div>
		);
	} else if ( ! data.monitors.length ) {
		body = (
			<div className="hlx-f-uptime__card-empty">
				<p className="hlx-f-uptime__muted">{ __( 'Get told when a site goes down, from outside the site.', 'helix' ) }</p>
				<Button variant="secondary" size="sm" icon="pulse" to="/uptime">
					{ __( 'Set up monitoring', 'helix' ) }
				</Button>
				{ data.heartbeat && data.heartbeat.last_seen ? (
					<p className="hlx-f-uptime__card-foot">
						{ __( 'This site last seen', 'helix' ) } <RelativeTime date={ data.heartbeat.last_seen } />
					</p>
				) : null }
			</div>
		);
	} else {
		const down = data.monitors.filter( ( m ) => m.status === 'down' );
		body = (
			<>
				<div className="hlx-f-uptime__card-hero">
					{ down.length ? (
						<>
							<span className="hlx-f-uptime__card-big is-bad">{ down.length }</span>
							<span className="hlx-f-uptime__muted">{ _n( 'site down now', 'sites down now', down.length, 'helix' ) }</span>
						</>
					) : (
						<>
							<span className={ 'hlx-f-uptime__card-big is-' + pctTone( data.avg_30d ) }>{ pct( data.avg_30d ) }</span>
							<span className="hlx-f-uptime__muted">
								{ sprintf( /* translators: %d: monitors */ _n( 'uptime over 30 days, %d site', 'uptime over 30 days, %d sites', data.monitors.length, 'helix' ), data.monitors.length ) }
							</span>
						</>
					) }
				</div>
				{ down.length ? (
					<ul className="hlx-f-uptime__card-list">
						{ down.slice( 0, 3 ).map( ( m ) => (
							<li key={ m.id }>
								<Link to="/uptime" params={ { monitor: String( m.id ) } } className="hlx-f-uptime__card-row">
									<span className="hlx-f-uptime__card-label">
										<Icon name="x-circle" size={ 16 } />
										{ m.name || host( m.url ) }
									</span>
								</Link>
							</li>
						) ) }
					</ul>
				) : null }
				<p className="hlx-f-uptime__card-foot">
					{ data.open
						? sprintf( /* translators: %d: count */ _n( '%d ongoing incident', '%d ongoing incidents', data.open, 'helix' ), data.open )
						: __( 'No ongoing incidents', 'helix' ) }
					{ data.last_tick ? (
						<>
							{ ' · ' }
							{ __( 'checked', 'helix' ) } <RelativeTime date={ data.last_tick } />
						</>
					) : null }
				</p>
			</>
		);
	}

	return (
		<Card className="hlx-f-uptime hlx-f-uptime__card">
			<CardHeader
				title={ __( 'Uptime', 'helix' ) }
				icon="pulse"
				actions={
					<Button variant="ghost" size="sm" to="/uptime" iconRight="arrow-right">
						{ __( 'Open', 'helix' ) }
					</Button>
				}
			/>
			{ body }
		</Card>
	);
}
