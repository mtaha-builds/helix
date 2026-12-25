/**
 * Dashboard cards: Helix Score hero (span 2), top actions (span 1), pillars grid (span 3).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	GradeChip,
	ScoreRing,
	Sparkline,
	Skeleton,
	EmptyState,
	ErrorState,
	RelativeTime,
	Icon,
} from '../../components';
import { request } from '../../app';
import { useShell } from '../../app/shell';
import {
	fetchRating,
	useLive,
	Delta,
	PILLAR_ICONS,
	gradeTone,
	pts,
} from './shared';

function NoScan( { compact = false } ) {
	return (
		<EmptyState
			compact={ compact }
			title={ __( 'No rating yet', 'helix' ) }
			description={ __(
				'The Helix Score is calculated from scan results. Run a first scan to get grades for all seven pillars.',
				'helix'
			) }
			action={
				<Button variant="primary" icon="scan" to="scan">
					{ __( 'Run scan', 'helix' ) }
				</Button>
			}
		/>
	);
}

export function ScoreCard() {
	const { data, error, loading, refetch } = useLive( fetchRating );
	let body;
	if ( loading && ! data ) {
		body = (
			<div className="hlx-f-site-rating__hero" aria-busy="true">
				<Skeleton circle width={ 112 } height={ 112 } />
				<div className="hlx-f-site-rating__hero-text">
					<Skeleton width={ 140 } height={ 24 } />
					<Skeleton width={ 220 } height={ 12 } />
					<Skeleton width={ 180 } height={ 12 } />
				</div>
			</div>
		);
	} else if ( error ) {
		body = <ErrorState compact error={ error } onRetry={ refetch } />;
	} else if ( ! data || data.state !== 'ok' ) {
		body = <NoScan compact />;
	} else {
		const next = data.next_grade;
		body = (
			<div className="hlx-f-site-rating__hero">
				<ScoreRing
					score={ data.score }
					size={ 112 }
					stroke={ 8 }
					sublabel={ __( 'of 100', 'helix' ) }
					label={ sprintf(
						/* translators: 1: score, 2: grade */
						__( 'Helix Score %1$d of 100, grade %2$s', 'helix' ),
						data.score,
						data.grade
					) }
				/>
				<div className="hlx-f-site-rating__hero-text">
					<div className="hlx-f-site-rating__hero-grade">
						<GradeChip grade={ data.grade } score={ data.score } size="lg" />
						<span className="hlx-f-site-rating__hero-label">
							{ data.label }
						</span>
						<Delta value={ data.delta } label={ __( 'since the previous scan', 'helix' ) } />
					</div>
					<dl className="hlx-f-site-rating__facts">
						<div>
							<dt>{ __( 'Last scan', 'helix' ) }</dt>
							<dd>
								<RelativeTime date={ data.last_scan && data.last_scan.completed_at } />
							</dd>
						</div>
						<div>
							<dt>{ __( 'Open issues', 'helix' ) }</dt>
							<dd className="hlx-num">{ data.open }</dd>
						</div>
						<div>
							<dt>{ __( 'Next grade', 'helix' ) }</dt>
							<dd>
								{ next
									? sprintf(
											/* translators: 1: points, 2: grade */
											_n( '%1$d point to %2$s', '%1$d points to %2$s', next.needed, 'helix' ),
											next.needed,
											next.grade
									  )
									: __( 'Top grade', 'helix' ) }
							</dd>
						</div>
					</dl>
					<div className="hlx-f-site-rating__hero-actions">
						<Button variant="secondary" size="sm" icon="scan" to="scan">
							{ __( 'Run scan', 'helix' ) }
						</Button>
						<Button variant="ghost" size="sm" iconRight="arrow-right" to="/rating">
							{ __( 'How this is calculated', 'helix' ) }
						</Button>
					</div>
				</div>
			</div>
		);
	}
	return (
		<Card className="hlx-f-site-rating hlx-f-site-rating__card">
			<CardHeader
				title={ __( 'Helix Score', 'helix' ) }
				subtitle={ __( 'From open issues across seven pillars', 'helix' ) }
				icon="target"
			/>
			{ body }
		</Card>
	);
}

export function PillarsCard() {
	const shell = useShell();
	const rating = useLive( fetchRating );
	const history = useLive( () =>
		request( '/rating/history', { query: { days: 30, per_page: 1 } } )
	);
	const data = rating.data;
	let body;
	if ( rating.loading && ! data ) {
		body = (
			<ul className="hlx-f-site-rating__pillars" aria-busy="true">
				{ Array.from( { length: 7 } ).map( ( _, i ) => (
					<li key={ i } className="hlx-f-site-rating__pillar">
						<Skeleton width={ 90 } height={ 12 } />
						<Skeleton width={ 36 } height={ 28 } />
						<Skeleton width={ 100 } height={ 24 } />
					</li>
				) ) }
			</ul>
		);
	} else if ( rating.error ) {
		body = <ErrorState compact error={ rating.error } onRetry={ rating.refetch } />;
	} else if ( ! data || data.state !== 'ok' ) {
		body = <NoScan compact />;
	} else {
		const series = ( history.data && history.data.series ) || [];
		body = (
			<ul className="hlx-f-site-rating__pillars">
				{ data.pillars.map( ( p ) => {
					const spark = series
						.map( ( r ) => ( r.pillars ? r.pillars[ p.id ] : null ) )
						.filter( ( v ) => v !== null && v !== undefined );
					return (
						<li key={ p.id } className="hlx-f-site-rating__pillar">
							<button
								type="button"
								className="hlx-f-site-rating__pillar-btn"
								onClick={ () => shell.navigate( '/rating/' + p.id ) }
								aria-label={
									p.measured
										? sprintf(
												/* translators: 1: pillar, 2: grade, 3: score, 4: open issues */
												__( '%1$s: grade %2$s, score %3$d, %4$d open issues. Open details.', 'helix' ),
												p.label,
												p.grade,
												p.score,
												p.open
										  )
										: sprintf(
												/* translators: %s: pillar */
												__( '%s: not measured yet. Open details.', 'helix' ),
												p.label
										  )
								}
							>
								<span className="hlx-f-site-rating__pillar-name">
									<Icon name={ PILLAR_ICONS[ p.id ] || 'circle-dot' } size={ 16 } />
									{ p.label }
								</span>
								<span className="hlx-f-site-rating__pillar-grade">
									{ p.measured ? (
										<>
											<GradeChip grade={ p.grade } score={ p.score } size="md" />
											<span className="hlx-num hlx-f-site-rating__pillar-score">
												{ p.score }
											</span>
										</>
									) : (
										<span className="hlx-muted">{ __( 'Not measured', 'helix' ) }</span>
									) }
								</span>
								<span className="hlx-f-site-rating__pillar-spark">
									{ spark.length >= 2 ? (
										<Sparkline
											data={ spark }
											width={ 112 }
											height={ 24 }
											min={ 0 }
											max={ 100 }
											tone={ gradeTone( p.grade ) }
											label={ sprintf(
												/* translators: %s: pillar */
												__( '%s score over the last 30 days', 'helix' ),
												p.label
											) }
										/>
									) : (
										<span className="hlx-faint hlx-f-site-rating__pillar-meta">
											{ p.measured
												? sprintf(
														/* translators: %d: open issues */
														_n( '%d open issue', '%d open issues', p.open, 'helix' ),
														p.open
												  )
												: __( 'No checks yet', 'helix' ) }
										</span>
									) }
								</span>
							</button>
						</li>
					);
				} ) }
			</ul>
		);
	}
	return (
		<Card className="hlx-f-site-rating hlx-f-site-rating__card">
			<CardHeader
				title={ __( 'Pillars', 'helix' ) }
				subtitle={ __( 'Grade per area, last 30 days', 'helix' ) }
				icon="grid"
				actions={
					<Button variant="ghost" size="sm" to="/rating">
						{ __( 'Details', 'helix' ) }
					</Button>
				}
			/>
			{ body }
		</Card>
	);
}

export function ActionList( { items, compact = false } ) {
	const shell = useShell();
	return (
		<ol className={ 'hlx-f-site-rating__actions' + ( compact ? ' is-compact' : '' ) }>
			{ items.map( ( a ) => (
				<li key={ a.id } className="hlx-f-site-rating__action">
					<button
						type="button"
						className="hlx-f-site-rating__action-btn"
						onClick={ () =>
							a.issues && a.issues[ 0 ]
								? shell.navigate( 'issues', { issue: a.issues[ 0 ].id } )
								: shell.navigate( '/rating/' + a.pillar )
						}
					>
						<span className="hlx-f-site-rating__action-title">
							{ a.title }
							{ a.count > 1 ? (
								<span className="hlx-muted">
									{ ' ' +
										sprintf(
											/* translators: %d: similar issues */
											__( '+%d similar', 'helix' ),
											a.count - 1
										) }
								</span>
							) : null }
						</span>
						<span className="hlx-f-site-rating__action-meta">
							<span>{ a.pillar_label }</span>
							<span aria-hidden="true">·</span>
							<span className="hlx-num">
								{ sprintf(
									/* translators: %s: points */
									__( '%s pts', 'helix' ),
									pts( a.points )
								) }
							</span>
						</span>
						<span className="hlx-f-site-rating__action-gain">
							<span className="hlx-num">
								{ sprintf(
									/* translators: %s: projected gain */
									__( '+%s', 'helix' ),
									pts( a.gain )
								) }
							</span>
							<span className="screen-reader-text">
								{ sprintf(
									/* translators: 1: gain, 2: projected grade */
									__( 'Projected gain %1$s points, projected grade %2$s', 'helix' ),
									pts( a.gain ),
									a.projected_grade
								) }
							</span>
							<GradeChip grade={ a.projected_grade } size="sm" />
						</span>
					</button>
				</li>
			) ) }
		</ol>
	);
}

export function ActionsCard() {
	const { data, error, loading, refetch } = useLive( fetchRating );
	let body;
	if ( loading && ! data ) {
		body = <Skeleton lines={ 3 } />;
	} else if ( error ) {
		body = <ErrorState compact error={ error } onRetry={ refetch } />;
	} else if ( ! data || data.state !== 'ok' ) {
		body = <NoScan compact />;
	} else if ( ! data.actions || ! data.actions.length ) {
		body = (
			<EmptyState
				compact
				title={ __( 'Nothing left to raise', 'helix' ) }
				description={ __( 'No open issue costs points right now. Run a scan after changes to keep the grade current.', 'helix' ) }
				action={
					<Button variant="secondary" size="sm" icon="scan" to="scan">
						{ __( 'Run scan', 'helix' ) }
					</Button>
				}
			/>
		);
	} else {
		body = <ActionList items={ data.actions } compact />;
	}
	return (
		<Card className="hlx-f-site-rating hlx-f-site-rating__card">
			<CardHeader
				title={ __( 'Raise your grade', 'helix' ) }
				subtitle={ __( 'Best gain for the effort', 'helix' ) }
				icon="trend"
				actions={
					<Button variant="ghost" size="sm" to="/rating" params={ { tab: 'actions' } }>
						{ __( 'All', 'helix' ) }
					</Button>
				}
			/>
			{ body }
		</Card>
	);
}
