/**
 * Dashboard card: images needing alt text, fixes on, last check.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, RelativeTime, Skeleton, ErrorState } from '../../components';
import { useApi, request, formatNumber } from '../../app';

export default function A11yFixCard() {
	const { data, error, loading, refetch } = useApi( () => request( '/a11y-fix/overview' ), [] );
	let body;
	if ( error && ! data ) {
		body = <ErrorState error={ error } onRetry={ refetch } compact />;
	} else if ( loading && ! data ) {
		body = <Skeleton lines={ 3 } />;
	} else {
		const open = data.images.open;
		body = (
			<div className="hlx-f-a11y-fix__card">
				<div className="hlx-f-a11y-fix__card-value">
					<strong>{ data.scan.last_run_finished ? formatNumber( open ) : '—' }</strong>
					<span>{ __( 'images need alt text', 'helix' ) }</span>
				</div>
				<p className="hlx-f-a11y-fix__muted">
					{ sprintf( /* translators: 1: fixes on, 2: total fixes */ __( '%1$d of %2$d front-end fixes on', 'helix' ), data.enabled.length, data.fixes.length ) }
					{ data.scan.last_run_finished ? (
						<>
							{ ' · ' }
							{ __( 'checked', 'helix' ) } <RelativeTime date={ data.scan.last_run_finished } />
						</>
					) : null }
				</p>
				<Button size="sm" variant="secondary" to="/a11y-fix" params={ data.scan.last_run_finished ? { tab: 'alt' } : {} }>
					{ data.scan.last_run_finished ? __( 'Review images', 'helix' ) : __( 'Open accessibility fixes', 'helix' ) }
				</Button>
			</div>
		);
	}
	return (
		<Card>
			<CardHeader title={ __( 'Accessibility fixes', 'helix' ) } icon="accessibility" />
			{ body }
		</Card>
	);
}
