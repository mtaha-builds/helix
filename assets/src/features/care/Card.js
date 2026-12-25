/**
 * Dashboard card: open and overdue tickets, plus tracking-before-consent status.
 */
import { __ } from '@wordpress/i18n';
import { Card, CardHeader, Button, Skeleton, ErrorState, Stack, Badge } from '../../components';
import { useApi, request } from '../../app';

export default function CareCard() {
	const s = useApi( () => request( '/care/summary' ), [] );
	const c = s.data && s.data.counts;
	return (
		<Card className="hlx-f-care hlx-f-care__card">
			<CardHeader title={ __( 'Support desk', 'helix' ) } icon="lifebuoy" actions={ <Button variant="ghost" size="sm" to="/care">{ __( 'Open', 'helix' ) }</Button> } />
			{ s.error && ! s.data ? <ErrorState error={ s.error } onRetry={ s.refetch } /> : null }
			{ ! c && ! s.error ? <Skeleton lines={ 3 } /> : null }
			{ c ? (
				<Stack gap={ 2 }>
					<div className="hlx-f-care__card-num">
						<strong>{ c.open + c.pending + c.waiting }</strong>
						<span>{ __( 'open tickets', 'helix' ) }</span>
					</div>
					<Stack direction="row" gap={ 2 } wrap>
						{ c.breached ? <Badge tone="danger" icon="alert-octagon">{ c.breached + ' ' + __( 'overdue', 'helix' ) }</Badge> : <Badge tone="success" icon="check-circle">{ __( 'All on time', 'helix' ) }</Badge> }
						{ c.waiting ? <Badge tone="warning" icon="message">{ c.waiting + ' ' + __( 'waiting on you', 'helix' ) }</Badge> : null }
					</Stack>
					<Button variant="secondary" size="sm" icon="plus" to="/care" params={ { new: '1' } }>
						{ __( 'New ticket', 'helix' ) }
					</Button>
				</Stack>
			) : null }
		</Card>
	);
}
