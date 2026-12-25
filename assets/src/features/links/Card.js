/**
 * Dashboard card (span 1): broken / warning / redirect counts and last check.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, Link, RelativeTime, Skeleton, ErrorState, Icon } from '../../components';
import { useApi, request, formatNumber } from '../../app';
import { STATUS } from './labels';

function Row( { status, value, to } ) {
	const s = STATUS[ status ];
	return (
		<li>
			<Link to="/links" params={ { status: to } } className="hlx-f-links__card-row">
				<span className="hlx-f-links__card-label">
					<Icon name={ s.icon } size={ 16 } />
					{ s.label }
				</span>
				<span className="hlx-f-links__card-value">{ formatNumber ? formatNumber( value ) : value }</span>
			</Link>
		</li>
	);
}

export default function LinksCard() {
	const { data, error, loading, refetch } = useApi( () => request( '/links/summary' ), [] );
	const counts = data && data.counts;
	const state = ( data && data.state ) || {};
	const running = data && data.job && ( data.job.status === 'running' || data.job.status === 'queued' );

	let body;
	if ( error && ! data ) {
		body = <ErrorState error={ error } onRetry={ refetch } compact />;
	} else if ( loading && ! data ) {
		body = (
			<div className="hlx-f-links__card-skeleton">
				<Skeleton width="40%" height={ 28 } />
				<Skeleton lines={ 3 } />
			</div>
		);
	} else if ( ! state.last_run_finished && ! running && ( ! counts || ! counts.total ) ) {
		body = (
			<div className="hlx-f-links__card-empty">
				<p className="hlx-f-links__muted">{ __( 'Find broken links in posts, pages, menus and widgets.', 'helix' ) }</p>
				<Button variant="secondary" size="sm" icon="play" to="/links">
					{ __( 'Check links', 'helix' ) }
				</Button>
			</div>
		);
	} else {
		body = (
			<>
				<div className="hlx-f-links__card-hero">
					<span className={ 'hlx-f-links__card-big' + ( counts.broken ? ' is-bad' : '' ) }>{ formatNumber ? formatNumber( counts.broken ) : counts.broken }</span>
					<span className="hlx-f-links__muted">
						{ counts.broken
							? __( 'broken links', 'helix' )
							: sprintf( /* translators: %d: links */ __( 'broken of %d links', 'helix' ), counts.total ) }
					</span>
				</div>
				<ul className="hlx-f-links__card-list">
					<Row status="warning" value={ counts.warning } to="warning" />
					<Row status="redirect" value={ counts.redirect } to="redirect" />
				</ul>
				<p className="hlx-f-links__card-foot">
					{ running ? (
						__( 'Check in progress…', 'helix' )
					) : state.last_run_finished ? (
						<>
							{ __( 'Checked', 'helix' ) } <RelativeTime date={ state.last_run_finished } />
						</>
					) : null }
				</p>
			</>
		);
	}

	return (
		<Card className="hlx-f-links hlx-f-links__card">
			<CardHeader
				title={ __( 'Links', 'helix' ) }
				icon="link"
				actions={
					<Button variant="ghost" size="sm" to="/links" iconRight="arrow-right">
						{ __( 'Open', 'helix' ) }
					</Button>
				}
			/>
			{ body }
		</Card>
	);
}
