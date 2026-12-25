/**
 * Dashboard card "Content" (span 1).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	ScoreRing,
	Skeleton,
	ErrorState,
	RelativeTime,
} from '../../components';
import { useApi, request, pageUrl, linkHandler } from '../../app';
import { FLAGS, FLAG_ORDER } from './labels';

export default function ContentCard() {
	const { data, error, loading, refetch } = useApi(
		() => request( '/content/summary' ),
		[]
	);
	const s = data && data.summary;

	let body;
	if ( error ) {
		body = <ErrorState compact error={ error } onRetry={ refetch } />;
	} else if ( loading && ! data ) {
		body = (
			<div className="hlx-f-content-intel__sum-row" aria-hidden="true">
				<Skeleton circle width={ 56 } height={ 56 } />
				<div style={ { flex: 1 } }>
					<Skeleton width="60%" height={ 14 } />
					<div style={ { height: 8 } } />
					<Skeleton width="80%" height={ 12 } />
				</div>
			</div>
		);
	} else if ( ! s || ! s.total ) {
		body = (
			<div className="hlx-f-content-intel__card-empty">
				<p className="hlx-f-content-intel__muted">
					{ __(
						'Check published posts and pages for placeholder text, duplicates, stale pages and missing alt text.',
						'helix'
					) }
				</p>
				<Button size="sm" variant="primary" to="/content">
					{ __( 'Scan content', 'helix' ) }
				</Button>
			</div>
		);
	} else {
		const attention = s.total - s.clean;
		const top = FLAG_ORDER.filter(
			( f ) =>
				f !== 'ai_possible' && f !== 'ai_likely' && s.flags[ f ] > 0
		)
			.sort( ( a, b ) => s.flags[ b ] - s.flags[ a ] )
			.slice( 0, 3 );
		body = (
			<>
				<div className="hlx-f-content-intel__sum-row">
					<ScoreRing score={ s.avg_score } size={ 56 } stroke={ 5 } />
					<div className="hlx-f-content-intel__sum-text">
						<div className="hlx-f-content-intel__card-line">
							{ sprintf(
								/* translators: 1: posts needing attention, 2: total posts */
								_n(
									'%1$s of %2$s post needs attention',
									'%1$s of %2$s posts need attention',
									s.total,
									'helix'
								),
								attention.toLocaleString(),
								s.total.toLocaleString()
							) }
						</div>
						{ s.last_scanned ? (
							<div className="hlx-f-content-intel__fine">
								{ __( 'Scanned', 'helix' ) }{ ' ' }
								<RelativeTime date={ s.last_scanned } />
							</div>
						) : null }
					</div>
				</div>
				{ top.length ? (
					<ul className="hlx-f-content-intel__top is-compact">
						{ top.map( ( f ) => (
							<li key={ f }>
								<a
									className="hlx-f-content-intel__top-row"
									href={ pageUrl( '/content', { flag: f } ) }
									onClick={ linkHandler( '/content', {
										flag: f,
									} ) }
								>
									<span
										className={
											'hlx-f-content-intel__dot hlx-fill--' +
											FLAGS[ f ].tone
										}
										aria-hidden="true"
									/>
									<span className="hlx-f-content-intel__top-label">
										{ FLAGS[ f ].long }
									</span>
									<span className="hlx-f-content-intel__num">
										{ s.flags[ f ].toLocaleString() }
									</span>
								</a>
							</li>
						) ) }
					</ul>
				) : null }
			</>
		);
	}

	return (
		<Card className="hlx-f-content-intel hlx-f-content-intel__dash">
			<CardHeader
				title={ __( 'Content', 'helix' ) }
				icon="file-text"
				actions={
					s && s.total ? (
						<Button
							size="sm"
							variant="ghost"
							to="/content"
							iconRight="arrow-right"
						>
							{ __( 'Open', 'helix' ) }
						</Button>
					) : null
				}
			/>
			{ body }
		</Card>
	);
}
