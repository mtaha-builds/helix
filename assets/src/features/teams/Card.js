/**
 * Dashboard card: outstanding and overdue invoices.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, Skeleton, EmptyState, Badge, Stack } from '../../components';
import { useApi, isMissingRoute } from '../../app';
import { teams, money } from './api';

export default function BillingCard() {
	const { data, loading, error } = useApi( () => teams.summary( '' ), [] );
	if ( error && ( isMissingRoute( error ) || ( error.data && error.data.status === 403 ) ) ) {
		return null;
	}
	return (
		<Card className="hlx-f-teams hlx-f-teams__card">
			<CardHeader title={ __( 'Billing', 'helix' ) } icon="file-text" actions={ <Button size="sm" variant="ghost" to="/billing">{ __( 'Open', 'helix' ) }</Button> } />
			{ loading && ! data ? <Skeleton lines={ 3 } /> : null }
			{ data && ! data.clients ? (
				<EmptyState compact title={ __( 'No clients yet', 'helix' ) } description={ __( 'Bill clients for site care right from Helix.', 'helix' ) } action={ <Button size="sm" variant="secondary" to="/billing" params={ { tab: 'clients' } }>{ __( 'Add a client', 'helix' ) }</Button> } />
			) : null }
			{ data && data.clients ? (
				<Stack gap={ 2 }>
					<p className="hlx-f-teams__big">{ money( data.outstanding, data.currency ) }</p>
					<p className="hlx-f-teams__muted">{ sprintf( /* translators: %d: count */ __( 'outstanding on %d invoices', 'helix' ), data.outstanding_count ) }</p>
					{ data.overdue_count ? (
						<Button size="sm" variant="secondary" to="/billing" params={ { status: 'overdue' } }>
							<Badge tone="danger" size="sm">{ sprintf( /* translators: 1: count, 2: amount */ __( '%1$d overdue · %2$s', 'helix' ), data.overdue_count, money( data.overdue, data.currency ) ) }</Badge>
						</Button>
					) : <p className="hlx-f-teams__muted">{ __( 'Nothing overdue.', 'helix' ) }</p> }
				</Stack>
			) : null }
		</Card>
	);
}
