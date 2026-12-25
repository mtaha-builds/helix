/**
 * Dashboard card: channel health, next scheduled report, last report.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	Badge,
	RelativeTime,
	Skeleton,
	ErrorState,
	EmptyState,
} from '../../components';
import { useApi } from '../../app';
import { agency } from './api';

export default function AgencyCard() {
	const { data, loading, error, refetch } = useApi( () => agency.overview(), [] );
	const ch = data && data.channels;
	const sc = data && data.schedules;
	const last = data && data.reports && data.reports.items && data.reports.items[ 0 ];
	const nothing = data && ! ch.total && ! sc.total && ! last;
	return (
		<Card className="hlx-f-agency-card">
			<CardHeader
				title={ __( 'Client care', 'helix' ) }
				icon="briefcase"
				actions={ <Button size="sm" variant="ghost" to="/reports-builder">{ __( 'Reports', 'helix' ) }</Button> }
			/>
			{ error ? <ErrorState error={ error } onRetry={ refetch } /> : null }
			{ loading && ! data ? <Skeleton lines={ 3 } /> : null }
			{ nothing ? (
				<EmptyState
					compact
					title={ __( 'No client reporting yet', 'helix' ) }
					description={ __( 'Build a branded report or connect Slack, Teams or Discord.', 'helix' ) }
					action={ <Button size="sm" variant="secondary" to="/reports-builder">{ __( 'Build a report', 'helix' ) }</Button> }
				/>
			) : null }
			{ data && ! nothing ? (
				<dl className="hlx-f-agency-card__list">
					<div>
						<dt>{ __( 'Channels', 'helix' ) }</dt>
						<dd>
							{ sprintf( /* translators: 1: on, 2: total */ __( '%1$d of %2$d on', 'helix' ), ch.enabled, ch.total ) }
							{ ch.failed_24h ? (
								<Badge size="sm" tone="danger" icon="alert-triangle">
									{ sprintf( /* translators: %d: failures */ __( '%d failed today', 'helix' ), ch.failed_24h ) }
								</Badge>
							) : null }
						</dd>
					</div>
					<div>
						<dt>{ __( 'Next report', 'helix' ) }</dt>
						<dd>
							{ sc.next ? (
								<>
									<span className="hlx-f-agency-card__name">{ sc.next.name }</span> <RelativeTime date={ sc.next.next_run_at } />
								</>
							) : (
								<Button size="sm" variant="ghost" to="/schedules">{ __( 'Schedule one', 'helix' ) }</Button>
							) }
						</dd>
					</div>
					<div>
						<dt>{ __( 'Last report', 'helix' ) }</dt>
						<dd>{ last ? <RelativeTime date={ last.created_at } /> : '–' }</dd>
					</div>
				</dl>
			) : null }
		</Card>
	);
}
