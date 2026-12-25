/**
 * Snapshot detail: summary, report sections A–F, check results by module,
 * issues and limitations.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Card,
	CardHeader,
	CheckResults,
	CheckStatusIcon,
	EmptyState,
	HealthRing,
	Icon,
	IssueTable,
	KeyValue,
	Modal,
	Reveal,
	Section,
	SkeletonCard,
	StatusBadge,
	useToast,
} from '../../components';
import {
	api,
	errorMessage,
	formatDateTime,
	formatDuration,
	formatNumber,
	humanize,
	isScalar,
	navigate,
	useApi,
} from '../../app';
import { CATEGORY_MAP, CHECK_STATUSES, categoryLabel } from '../../app/labels';
import {
	SeverityCounts,
	SnapshotStatus,
	TypeBadge,
	UnavailableCard,
	checksSummary,
	snapshotName,
} from './parts';

const SITE_KEYS = [
	'name',
	'url',
	'home',
	'wp',
	'php',
	'theme',
	'theme_version',
	'active_plugins',
	'server',
	'environment',
	'multisite',
	'timezone',
	'language',
];

function siteInfo( env ) {
	if ( ! env || typeof env !== 'object' ) {
		return {};
	}
	const source = env.site && typeof env.site === 'object' ? env.site : env;
	const out = {};
	SITE_KEYS.forEach( ( k ) => {
		if ( source[ k ] !== undefined && isScalar( source[ k ] ) ) {
			out[ k ] = source[ k ];
		}
	} );
	return out;
}

function SectionLetter( { letter } ) {
	return (
		<span className="hlx-snapd-letter" aria-hidden="true">
			{ letter }
		</span>
	);
}

function ReportSection( { letter, title, description, icon, children } ) {
	return (
		<Card className="hlx-snapd-section">
			<CardHeader
				title={
					<>
						<SectionLetter letter={ letter } />
						<span className="screen-reader-text">
							{ sprintf(
								/* translators: %s: section letter */
								__( 'Section %s:', 'helix' ),
								letter
							) + ' ' }
						</span>
						{ title }
					</>
				}
				subtitle={ description }
				icon={ icon }
			/>
			{ children }
		</Card>
	);
}

function ModuleResults( { results } ) {
	const groups = useMemo( () => {
		const map = {};
		( results || [] ).forEach( ( r ) => {
			const m = r.module || 'other';
			if ( ! map[ m ] ) {
				map[ m ] = [];
			}
			map[ m ].push( r );
		} );
		return Object.keys( map ).map( ( slug ) => {
			const items = map[ slug ];
			const count = ( st ) =>
				items.filter( ( r ) => st.includes( r.status ) ).length;
			return {
				slug,
				label: categoryLabel( slug ),
				icon: CATEGORY_MAP[ slug ] ? CATEGORY_MAP[ slug ].icon : 'grid',
				items,
				pass: count( [ 'pass' ] ),
				problems: count( [ 'warn', 'fail', 'error' ] ),
				skipped: count( [ 'skip', 'na' ] ),
			};
		} );
	}, [ results ] );
	if ( ! groups.length ) {
		return (
			<p className="hlx-muted">
				{ __(
					'No check results were stored for this snapshot.',
					'helix'
				) }
			</p>
		);
	}
	return (
		<Reveal as="div" stagger={ 40 } className="hlx-snapd-modules">
			{ groups.map( ( g ) => (
				<details key={ g.slug } className="hlx-snapd-module">
					<summary>
						<span className="hlx-snapd-module__icon">
							<Icon name={ g.icon } size={ 16 } />
						</span>
						<span className="hlx-snapd-module__label">
							{ g.label }
						</span>
						<span className="hlx-snapd-module__stats">
							<span className="hlx-tone--success">
								{ sprintf(
									/* translators: %s: number of passed checks */
									__( '%s passed', 'helix' ),
									formatNumber( g.pass )
								) }
							</span>
							{ g.problems ? (
								<span className="hlx-tone--warning">
									{ sprintf(
										/* translators: %s: number of checks with problems */
										_n(
											'%s problem',
											'%s problems',
											g.problems,
											'helix'
										),
										formatNumber( g.problems )
									) }
								</span>
							) : null }
							{ g.skipped ? (
								<span className="hlx-muted">
									{ sprintf(
										/* translators: %s: number of skipped checks */
										__( '%s skipped / n/a', 'helix' ),
										formatNumber( g.skipped )
									) }
								</span>
							) : null }
						</span>
						<Icon
							name="chevron-down"
							size={ 16 }
							className="hlx-snapd-module__chev"
						/>
					</summary>
					<div className="hlx-snapd-module__body">
						<CheckResults results={ g.items } />
					</div>
				</details>
			) ) }
		</Reveal>
	);
}

function Recommendations( { issues } ) {
	const recs = ( issues || [] )
		.filter(
			( i ) =>
				i.recommendation &&
				typeof i.recommendation === 'object' &&
				( i.recommendation.how || i.recommendation.what )
		)
		.slice( 0, 30 );
	if ( ! recs.length ) {
		return (
			<p className="hlx-muted">
				{ __( 'No recommendations for this snapshot.', 'helix' ) }
			</p>
		);
	}
	return (
		<ol className="hlx-snapd-recs">
			{ recs.map( ( i ) => (
				<li key={ i.id || i.number } className="hlx-snapd-rec">
					<div className="hlx-snapd-rec__head">
						<span className="hlx-snapd-rec__num">{ i.number }</span>
						<strong>{ i.title }</strong>
					</div>
					<p>{ i.recommendation.how || i.recommendation.what }</p>
					{ i.recommendation.developer_required ? (
						<Badge tone="violet" size="sm" icon="code">
							{ __( 'Developer needed', 'helix' ) }
						</Badge>
					) : null }
					{ i.recommendation.hosting_access ? (
						<Badge tone="info" size="sm" icon="server">
							{ __( 'Hosting access needed', 'helix' ) }
						</Badge>
					) : null }
				</li>
			) ) }
		</ol>
	);
}

export default function SnapshotDetail( { id } ) {
	const toast = useToast();
	const [ confirm, setConfirm ] = useState( false );
	const [ deleting, setDeleting ] = useState( false );
	const { data, error, loading } = useApi(
		() => api.getSnapshot( id ),
		[ id ],
		{ keepData: false }
	);

	if ( error ) {
		return <UnavailableCard error={ error } />;
	}
	if ( loading || ! data ) {
		return (
			<div className="hlx-grid hlx-grid--3">
				<SkeletonCard lines={ 4 } />
				<SkeletonCard lines={ 4 } />
				<SkeletonCard lines={ 4 } />
			</div>
		);
	}

	const s = data;
	const c = checksSummary( s.checks );
	const checks = s.checks || {};
	const issues = Array.isArray( s.issues ) ? s.issues : [];
	const limitations = Array.isArray( s.limitations ) ? s.limitations : [];
	const env =
		s.environment && typeof s.environment === 'object' ? s.environment : {};
	const site = siteInfo( env );
	const envRest = {};
	Object.keys( env ).forEach( ( k ) => {
		if ( k !== 'site' && ! SITE_KEYS.includes( k ) ) {
			envRest[ k ] = env[ k ];
		}
	} );
	const openCount = [ 'critical', 'high', 'medium', 'low', 'info' ].reduce(
		( n, k ) => n + Number( ( s.counts || {} )[ k ] || 0 ),
		0
	);

	const remove = async () => {
		setDeleting( true );
		try {
			await api.deleteSnapshot( s.id );
			toast.success(
				sprintf(
					/* translators: %s: snapshot number */
					__( '%s was deleted.', 'helix' ),
					snapshotName( s )
				)
			);
			navigate( 'snapshots', {} );
		} catch ( e ) {
			toast.error(
				errorMessage(
					e,
					__( 'The snapshot could not be deleted.', 'helix' )
				)
			);
			setDeleting( false );
		}
	};

	return (
		<div className="hlx-stack hlx-stack--lg hlx-snapd">
			<Reveal>
				<Card padding="lg" className="hlx-snapd-summary">
					<div className="hlx-snapd-summary__ring">
						<HealthRing
							score={ s.score }
							status={ s.overall_status }
							size={ 148 }
							stroke={ 12 }
						/>
					</div>
					<div className="hlx-snapd-summary__main">
						<div className="hlx-snapd-summary__title">
							<h2>{ snapshotName( s ) }</h2>
							<TypeBadge type={ s.type } />
							<SnapshotStatus status={ s.status } />
						</div>
						<ul className="hlx-snapd-facts">
							<li>
								<Icon name="calendar" size={ 14 } />
								<span>{ __( 'Created', 'helix' ) }</span>
								<strong>
									{ formatDateTime( s.created_at ) }
								</strong>
							</li>
							<li>
								<Icon name="clock" size={ 14 } />
								<span>{ __( 'Duration', 'helix' ) }</span>
								<strong>
									{ s.duration_ms
										? formatDuration( s.duration_ms )
										: '—' }
								</strong>
							</li>
							<li>
								<Icon name="wordpress" size={ 14 } />
								<span>
									{ __( 'WordPress', 'helix' ) }
								</span>
								<strong>{ s.wp_version || '—' }</strong>
							</li>
							<li>
								<Icon name="server" size={ 14 } />
								<span>{ __( 'PHP', 'helix' ) }</span>
								<strong>{ s.php_version || '—' }</strong>
							</li>
							<li>
								<Icon name="helix" size={ 14 } />
								<span>
									{ __( 'Helix', 'helix' ) }
								</span>
								<strong>{ s.plugin_version || '—' }</strong>
							</li>
						</ul>
						<div className="hlx-snapd-summary__sev">
							<SeverityCounts counts={ s.counts } />
						</div>
					</div>
					<div className="hlx-snapd-summary__actions">
						<Button
							variant="primary"
							icon="download"
							to="reports"
							params={ { snapshot: s.id } }
						>
							{ __( 'Export report', 'helix' ) }
						</Button>
						<Button
							variant="secondary"
							icon="trash"
							onClick={ () => setConfirm( true ) }
							disabled={ s.status === 'running' }
						>
							{ __( 'Delete', 'helix' ) }
						</Button>
					</div>
				</Card>
			</Reveal>

			<Reveal stagger={ 60 } className="hlx-grid hlx-grid--2">
				<ReportSection
					letter="A"
					title={ __( 'Website information', 'helix' ) }
					icon="globe"
				>
					<KeyValue
						items={ Object.keys( site ).map( ( k ) => ( {
							key: k,
							label: humanize( k ),
							value: site[ k ],
						} ) ) }
						emptyMessage={ __(
							'No website information was stored.',
							'helix'
						) }
					/>
				</ReportSection>
				<ReportSection
					letter="B"
					title={ __( 'Health summary', 'helix' ) }
					icon="heart"
				>
					<KeyValue
						items={ [
							{
								key: 'status',
								label: __( 'Overall status', 'helix' ),
								render: (
									<StatusBadge
										status={ s.overall_status || 'unknown' }
										type="health"
										size="sm"
									/>
								),
							},
							{
								key: 'score',
								label: __( 'Health score', 'helix' ),
								value:
									s.score === null || s.score === undefined
										? '—'
										: sprintf(
												/* translators: %s: score */
												__( '%s / 100', 'helix' ),
												formatNumber( s.score )
											),
							},
							{
								key: 'total',
								label: __( 'Checks run', 'helix' ),
								value: c.total,
							},
							...[
								'pass',
								'warn',
								'fail',
								'info',
								'skip',
								'na',
								'error',
							]
								.filter(
									( k ) => Number( checks[ k ] || 0 ) > 0
								)
								.map( ( k ) => ( {
									key: 'c-' + k,
									label: CHECK_STATUSES[ k ].label,
									render: (
										<span className="hlx-snapd-checkcount">
											<CheckStatusIcon
												status={ k }
												size={ 14 }
											/>
											{ formatNumber( checks[ k ] ) }
										</span>
									),
								} ) ),
							{
								key: 'issues',
								label: __(
									'Issues in this snapshot',
									'helix'
								),
								value: openCount,
							},
						] }
					/>
				</ReportSection>
			</Reveal>

			<Reveal>
				<ReportSection
					letter="C"
					title={ __( 'Technical environment', 'helix' ) }
					description={ __(
						'Server, PHP, database and WordPress configuration recorded at scan time. Sensitive values are redacted.',
						'helix'
					) }
					icon="server"
				>
					<KeyValue
						items={ envRest }
						columns={ 2 }
						emptyMessage={ __(
							'No environment details were stored.',
							'helix'
						) }
					/>
				</ReportSection>
			</Reveal>

			<Reveal>
				<ReportSection
					letter="D"
					title={ __( 'Findings', 'helix' ) }
					description={ sprintf(
						/* translators: %s: number of issues */
						_n(
							'%s issue recorded in this snapshot',
							'%s issues recorded in this snapshot',
							issues.length,
							'helix'
						),
						formatNumber( issues.length )
					) }
					icon="bug"
				>
					{ issues.length ? (
						<IssueTable
							items={ issues }
							compact
							perPage={ 15 }
							caption={ __(
								'Issues in this snapshot',
								'helix'
							) }
							initialSort={ { key: 'severity', order: 'asc' } }
						/>
					) : (
						<EmptyState
							compact
							illustration="success"
							title={ __( 'No issues recorded', 'helix' ) }
							description={ __(
								'The checks in this snapshot did not report issues. See the limitations below for what could not be checked.',
								'helix'
							) }
						/>
					) }
				</ReportSection>
			</Reveal>

			<Reveal>
				<ReportSection
					letter="E"
					title={ __( 'Recommendations', 'helix' ) }
					icon="wrench"
				>
					<Recommendations issues={ issues } />
				</ReportSection>
			</Reveal>

			<Reveal>
				<ReportSection
					letter="F"
					title={ __( 'Scan limitations', 'helix' ) }
					description={ __(
						'Checks that were skipped, not applicable or could only run partially. A clean result never proves that a site has no problems.',
						'helix'
					) }
					icon="info"
				>
					{ limitations.length ? (
						<ul className="hlx-snapd-limits">
							{ limitations.map( ( l, i ) => (
								<li
									key={
										( l.module || '' ) +
										( l.check || '' ) +
										i
									}
								>
									<CheckStatusIcon
										status={ l.status || 'skip' }
										size={ 16 }
									/>
									<div>
										<strong>
											{ l.title || humanize( l.check ) }
										</strong>
										<span className="hlx-snapd-limits__module">
											{ categoryLabel( l.module ) }
										</span>
										{ l.note ? <p>{ l.note }</p> : null }
									</div>
								</li>
							) ) }
						</ul>
					) : (
						<p className="hlx-muted">
							{ __(
								'No limitations were recorded for this snapshot.',
								'helix'
							) }
						</p>
					) }
				</ReportSection>
			</Reveal>

			<Section
				title={ __( 'Check results by module', 'helix' ) }
				description={ __(
					'Every check that ran in this snapshot, grouped by diagnostic category.',
					'helix'
				) }
				icon="list"
			>
				<ModuleResults results={ s.results } />
			</Section>

			<Modal
				open={ confirm }
				onClose={ () => ! deleting && setConfirm( false ) }
				role="alertdialog"
				size="sm"
				title={ __( 'Delete snapshot?', 'helix' ) }
				description={ sprintf(
					/* translators: %s: snapshot number */
					__(
						'%s and its exports will be deleted permanently. Issues stay in the issue list.',
						'helix'
					),
					snapshotName( s )
				) }
				footer={
					<>
						<Button
							variant="secondary"
							onClick={ () => setConfirm( false ) }
							disabled={ deleting }
						>
							{ __( 'Cancel', 'helix' ) }
						</Button>
						<Button
							variant="danger"
							icon="trash"
							loading={ deleting }
							onClick={ remove }
						>
							{ __( 'Delete snapshot', 'helix' ) }
						</Button>
					</>
				}
			>
				<p className="hlx-muted">
					{ __(
						'Snapshot numbers are never reused.',
						'helix'
					) }
				</p>
			</Modal>
		</div>
	);
}
