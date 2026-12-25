/**
 * Content page: summary, problem breakdown and a server-paginated scorecard table.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	IconButton,
	DataTable,
	FilterBar,
	useUrlFilters,
	RelativeTime,
	EmptyState,
	ErrorState,
	Tag,
	Tooltip,
	ScoreRing,
	StackedBar,
	ProgressBar,
	Callout,
	Skeleton,
	LiveRegion,
} from '../../components';
import { useApi, request, setParams, useRoute, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import useContentScan from './useContentScan';
import ContentSettings from './Settings';
import {
	FLAGS,
	FLAG_ORDER,
	BANDS,
	LANGS,
	flagLabel,
	scoreTone,
	postsCount,
	problemFlags,
} from './labels';

const PER_PAGE = 25;

function ScoreCell( { score } ) {
	const tone = scoreTone( score );
	return (
		<span className={ 'hlx-f-content-intel__score is-' + tone }>
			<span
				className="hlx-f-content-intel__score-dot"
				aria-hidden="true"
			/>
			<span className="hlx-f-content-intel__num">{ score }</span>
		</span>
	);
}

function FlagTags( { flags, max = 2 } ) {
	const list = problemFlags( flags );
	if ( ! list.length ) {
		return (
			<span className="hlx-f-content-intel__muted">
				{ __( 'No problems', 'helix' ) }
			</span>
		);
	}
	const shown = FLAG_ORDER.filter( ( f ) => list.indexOf( f ) !== -1 ).slice(
		0,
		max
	);
	const more = list.length - shown.length;
	return (
		<span className="hlx-f-content-intel__tags">
			{ shown.map( ( f ) => (
				<Tag
					key={ f }
					tone={ FLAGS[ f ] ? FLAGS[ f ].tone : 'neutral' }
				>
					{ flagLabel( f ) }
				</Tag>
			) ) }
			{ more > 0 ? (
				<Tooltip
					content={ list
						.filter( ( f ) => shown.indexOf( f ) === -1 )
						.map( flagLabel )
						.join( ', ' ) }
				>
					<span className="hlx-f-content-intel__more" tabIndex={ 0 }>
						{ sprintf(
							/* translators: %d: number of further problems */
							__( '+%d', 'helix' ),
							more
						) }
					</span>
				</Tooltip>
			) : null }
		</span>
	);
}

function AiCell( { row } ) {
	if ( row.ai_score === null ) {
		return <span className="hlx-f-content-intel__muted">–</span>;
	}
	const band = BANDS[ row.ai_band ] || BANDS.unlikely;
	return (
		<span className="hlx-f-content-intel__ai">
			<span className="hlx-f-content-intel__num">{ row.ai_score }</span>
			{ row.ai_band !== 'unlikely' ? (
				<Tag tone={ band.tone }>{ band.label }</Tag>
			) : null }
		</span>
	);
}

function DuplicatePairs( { onOpen } ) {
	const [ page, setPage ] = useState( 1 );
	const { data, error, loading, refetch } = useApi(
		() =>
			request( '/content/duplicates', { query: { page, per_page: 10 } } ),
		[ page ]
	);
	const post = ( p ) => (
		<button
			type="button"
			className="hlx-f-content-intel__linkbtn"
			onClick={ ( e ) => {
				e.stopPropagation();
				onOpen( p.id );
			} }
		>
			{ p.title || __( '(no title)', 'helix' ) }
			<span className="hlx-f-content-intel__meta">{ ' #' + p.id }</span>
		</button>
	);
	return (
		<Card padding="none">
			<div className="hlx-f-content-intel__pairs-head">
				<CardHeader
					title={ __( 'Near-duplicate pairs', 'helix' ) }
					subtitle={ __(
						'Same-language posts sharing most of their five-word phrases (estimated). Translations are not counted.',
						'helix'
					) }
				/>
			</div>
			{ error ? (
				<ErrorState compact error={ error } onRetry={ refetch } />
			) : (
				<DataTable
					caption={ __( 'Near-duplicate pairs', 'helix' ) }
					loading={ loading && ! data }
					skeletonRows={ 3 }
					rows={ ( data && data.items ) || [] }
					rowKey={ ( r ) => r.a.id + '-' + r.b.id }
					page={ page }
					perPage={ 10 }
					total={ data ? data.total : 0 }
					onPage={ setPage }
					density="compact"
					columns={ [
						{
							key: 'a',
							label: __( 'Post', 'helix' ),
							primary: true,
							render: ( r ) => post( r.a ),
						},
						{
							key: 'b',
							label: __( 'Similar to', 'helix' ),
							render: ( r ) => post( r.b ),
						},
						{
							key: 'similarity',
							label: __( 'Similarity', 'helix' ),
							numeric: true,
							render: ( r ) => (
								<span className="hlx-f-content-intel__num">
									{ r.similarity + '%' }
								</span>
							),
						},
					] }
					empty={
						<EmptyState
							compact
							illustration="success"
							title={ __( 'No pairs left', 'helix' ) }
							description={ __(
								'Rescan after editing to refresh this list.',
								'helix'
							) }
						/>
					}
				/>
			) }
		</Card>
	);
}

function SummarySkeleton() {
	return (
		<div className="hlx-f-content-intel__summary" aria-hidden="true">
			{ [ 0, 1, 2 ].map( ( i ) => (
				<Card key={ i } className="hlx-f-content-intel__sum-card">
					<Skeleton width="40%" height={ 12 } />
					<div style={ { height: 12 } } />
					<Skeleton width="70%" height={ 28 } />
					<div style={ { height: 12 } } />
					<Skeleton width="100%" height={ 8 } />
				</Card>
			) ) }
		</div>
	);
}

function Summary( { summary, onFlag } ) {
	const s = summary;
	const attention = s.total - s.clean;
	const top = FLAG_ORDER.filter(
		( f ) => f !== 'ai_possible' && f !== 'ai_likely' && s.flags[ f ] > 0
	)
		.sort( ( a, b ) => s.flags[ b ] - s.flags[ a ] )
		.slice( 0, 5 );
	const aiFlagged = ( s.ai.likely || 0 ) + ( s.ai.possible || 0 );
	return (
		<div className="hlx-f-content-intel__summary">
			<Card className="hlx-f-content-intel__sum-card">
				<CardHeader
					title={ __( 'Content score', 'helix' ) }
					level={ 2 }
				/>
				<div className="hlx-f-content-intel__sum-row">
					<ScoreRing
						score={ s.avg_score }
						size={ 64 }
						sublabel={ __( 'avg', 'helix' ) }
					/>
					<div className="hlx-f-content-intel__sum-text">
						<div className="hlx-f-content-intel__big">
							{ attention.toLocaleString() }
							<span className="hlx-f-content-intel__big-of">
								{ ' / ' + s.total.toLocaleString() }
							</span>
						</div>
						<div className="hlx-f-content-intel__muted">
							{ 1 === attention
								? __( 'post needs attention', 'helix' )
								: __( 'posts need attention', 'helix' ) }
						</div>
					</div>
				</div>
				<StackedBar
					label={ __( 'Score distribution', 'helix' ) }
					segments={ [
						{
							key: 'good',
							label: __( 'Good (85+)', 'helix' ),
							value: s.distribution.good,
							tone: 'success',
						},
						{
							key: 'fair',
							label: __( 'Fair (60–84)', 'helix' ),
							value: s.distribution.fair,
							tone: 'warning',
						},
						{
							key: 'poor',
							label: __( 'Poor (<60)', 'helix' ),
							value: s.distribution.poor,
							tone: 'danger',
						},
					] }
				/>
			</Card>
			<Card className="hlx-f-content-intel__sum-card">
				<CardHeader
					title={ __( 'Top problems', 'helix' ) }
					level={ 2 }
				/>
				{ top.length ? (
					<ul className="hlx-f-content-intel__top">
						{ top.map( ( f ) => (
							<li key={ f }>
								<button
									type="button"
									className="hlx-f-content-intel__top-row"
									onClick={ () => onFlag( f ) }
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
								</button>
							</li>
						) ) }
					</ul>
				) : (
					<p className="hlx-f-content-intel__muted">
						{ __( 'No problems found in the last scan.', 'helix' ) }
					</p>
				) }
			</Card>
			<Card className="hlx-f-content-intel__sum-card">
				<CardHeader
					title={ __( 'Writing-style estimate', 'helix' ) }
					level={ 2 }
					actions={
						<Tag tone="neutral">{ __( 'Estimate', 'helix' ) }</Tag>
					}
				/>
				<div className="hlx-f-content-intel__sum-text">
					<div className="hlx-f-content-intel__big">
						{ aiFlagged.toLocaleString() }
					</div>
					<div className="hlx-f-content-intel__muted">
						{ __(
							'posts read like machine-written text',
							'helix'
						) }
					</div>
				</div>
				<StackedBar
					label={ __( 'Writing-style estimate', 'helix' ) }
					segments={ [
						{
							key: 'likely',
							label: BANDS.likely.label,
							value: s.ai.likely,
							tone: 'violet',
						},
						{
							key: 'possible',
							label: BANDS.possible.label,
							value: s.ai.possible,
							tone: 'info',
						},
						{
							key: 'unlikely',
							label: BANDS.unlikely.label,
							value: s.ai.unlikely,
							tone: 'neutral',
						},
						{
							key: 'insufficient',
							label: BANDS.insufficient.label,
							value: s.ai.insufficient,
							tone: 'neutral',
						},
					] }
				/>
				<p className="hlx-f-content-intel__fine">
					{ __(
						'Heuristic, computed on this site. It cannot prove who wrote a text.',
						'helix'
					) }
				</p>
			</Card>
		</div>
	);
}

export default function ContentPage() {
	const shell = useShell();
	const route = useRoute();
	const params = route.params || {};
	const [ values, setValues, clear ] = useUrlFilters( [
		'flag',
		'type',
		'lang',
		'band',
	] );
	const page = Math.max( 1, parseInt( params.paged, 10 ) || 1 );
	const sort = {
		key: params.orderby || 'score',
		order: params.order === 'desc' ? 'desc' : 'asc',
	};

	useEffect( () => {
		shell.setPageTitle( __( 'Content', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const summaryApi = useApi( () => request( '/content/summary' ), [] );
	const query = {
		page,
		per_page: PER_PAGE,
		flag: values.flag,
		type: values.type,
		lang: values.lang,
		band: values.band,
		search: values.q,
		orderby: sort.key,
		order: sort.order,
	};
	const listApi = useApi(
		() => request( '/content/posts', { query } ),
		[ JSON.stringify( query ) ]
	);

	const scan = useContentScan(
		summaryApi.data && summaryApi.data.job,
		( job ) => {
			summaryApi.refetch();
			listApi.refetch();
			if ( job && job.status === 'done' ) {
				shell.toast.success( __( 'Content scan complete.', 'helix' ) );
			} else if ( job && job.status === 'failed' ) {
				shell.toast.error(
					job.message || __( 'The content scan failed.', 'helix' )
				);
			}
		}
	);

	const data = summaryApi.data;
	const summary = data && data.summary;
	const hasScan =
		!! ( summary && summary.total > 0 ) || !! ( data && data.last );

	const filters = useMemo( () => {
		const flagCounts = summary ? summary.flags : {};
		const types = summary ? summary.types : [];
		return [
			{
				key: 'flag',
				label: __( 'Problem', 'helix' ),
				options: FLAG_ORDER.map( ( f ) => ( {
					value: f,
					label: FLAGS[ f ].label,
					count: flagCounts[ f ] || 0,
				} ) ),
			},
			{
				key: 'type',
				label: __( 'Type', 'helix' ),
				options: types.map( ( t ) => ( {
					value: t.type,
					label: t.label,
					count: t.count,
				} ) ),
			},
			{
				key: 'lang',
				label: __( 'Language', 'helix' ),
				options: Object.keys( LANGS ).map( ( l ) => ( {
					value: l,
					label: LANGS[ l ],
					count:
						summary && summary.langs
							? summary.langs[ l ] || 0
							: undefined,
				} ) ),
			},
			{
				key: 'band',
				label: __( 'Writing style', 'helix' ),
				options: Object.keys( BANDS ).map( ( b ) => ( {
					value: b,
					label: BANDS[ b ].label,
					count: summary ? summary.ai[ b ] || 0 : undefined,
				} ) ),
			},
		];
	}, [ summary ] );

	const openSettings = () =>
		shell.openDrawer( {
			title: __( 'Content settings', 'helix' ),
			subtitle: __( 'Changes apply from the next scan.', 'helix' ),
			width: 480,
			content: (
				<div className="hlx-f-content-intel">
					<ContentSettings
						onSaved={ () => {
							shell.closeDrawer();
							summaryApi.refetch();
						} }
					/>
				</div>
			),
		} );

	const startScan = () =>
		scan
			.start()
			.catch( ( e ) =>
				shell.toast.error(
					errorMessage(
						e,
						__( 'Could not start the scan.', 'helix' )
					)
				)
			);

	const list = listApi.data;
	const rows = ( list && list.items ) || [];
	const job = scan.job;
	const anyFilter = !! (
		values.flag ||
		values.type ||
		values.lang ||
		values.band ||
		values.q
	);

	let body;
	if ( summaryApi.error ) {
		body = (
			<Card>
				<ErrorState
					error={ summaryApi.error }
					onRetry={ summaryApi.refetch }
				/>
			</Card>
		);
	} else if ( summaryApi.loading && ! data ) {
		body = <SummarySkeleton />;
	} else if ( ! hasScan && ! scan.running ) {
		body = (
			<Card>
				<EmptyState
					illustration="scan"
					title={ __( 'No content scan yet', 'helix' ) }
					description={ sprintf(
						/* translators: %s: list of post types */
						__(
							'Helix reads published %s on this site and checks for placeholder text, near-duplicates, stale and thin pages, readability and missing alt text. Nothing is changed and no text leaves the site.',
							'helix'
						),
						( data && data.scope
							? data.scope.map( ( t ) => t.label.toLowerCase() )
							: []
						).join( ', ' ) || __( 'posts and pages', 'helix' )
					) }
					action={
						<Button
							variant="primary"
							icon="scan"
							onClick={ startScan }
						>
							{ __( 'Scan content', 'helix' ) }
						</Button>
					}
				/>
			</Card>
		);
	} else {
		body = (
			<>
				{ summary && summary.total > 0 ? (
					<Summary
						summary={ summary }
						onFlag={ ( f ) => setValues( { flag: f } ) }
					/>
				) : null }
				{ summary && summary.flags.duplicate > 0 ? (
					<DuplicatePairs
						onOpen={ ( id ) => shell.navigate( '/content/' + id ) }
					/>
				) : null }
				<Card
					padding="none"
					className="hlx-f-content-intel__table-card"
				>
					<div className="hlx-f-content-intel__filters">
						<FilterBar
							filters={ filters }
							values={ values }
							onChange={ setValues }
							onClear={ clear }
							searchPlaceholder={ __(
								'Filter by title…',
								'helix'
							) }
							resultCount={ list ? list.total : undefined }
						/>
					</div>
					{ listApi.error ? (
						<ErrorState
							compact
							error={ listApi.error }
							onRetry={ listApi.refetch }
						/>
					) : (
						<DataTable
							caption={ __(
								'Published content with scores and problems',
								'helix'
							) }
							loading={ listApi.loading && ! list }
							rows={ rows }
							sort={ sort }
							onSort={ ( next ) =>
								setParams( {
									orderby: next.key,
									order: next.order,
									paged: undefined,
								} )
							}
							page={ page }
							perPage={ PER_PAGE }
							total={ list ? list.total : 0 }
							onPage={ ( p ) =>
								setParams(
									{ paged: p > 1 ? p : undefined },
									{ replace: false }
								)
							}
							rowLabel={ ( r ) =>
								r.title || __( '(no title)', 'helix' )
							}
							onRowClick={ ( r ) =>
								shell.navigate( '/content/' + r.id )
							}
							columns={ [
								{
									key: 'title',
									label: __( 'Title', 'helix' ),
									sortable: true,
									primary: true,
									render: ( r ) => (
										<span className="hlx-f-content-intel__title-cell">
											<span className="hlx-f-content-intel__title">
												{ r.title ||
													__(
														'(no title)',
														'helix'
													) }
											</span>
											<span className="hlx-f-content-intel__meta">
												{ r.type }
												{ r.lang && r.lang !== 'other'
													? ' · ' +
														r.lang.toUpperCase()
													: '' }
												{ ' · #' + r.id }
											</span>
										</span>
									),
								},
								{
									key: 'score',
									label: __( 'Score', 'helix' ),
									sortable: true,
									numeric: true,
									render: ( r ) => (
										<ScoreCell score={ r.score } />
									),
								},
								{
									key: 'flags',
									label: __( 'Problems', 'helix' ),
									render: ( r ) => (
										<FlagTags flags={ r.flags } />
									),
								},
								{
									key: 'words',
									label: __( 'Words', 'helix' ),
									sortable: true,
									numeric: true,
									render: ( r ) => (
										<span className="hlx-f-content-intel__num">
											{ r.words.toLocaleString() }
										</span>
									),
								},
								{
									key: 'read_score',
									label: __( 'Reading ease', 'helix' ),
									sortable: true,
									numeric: true,
									render: ( r ) => (
										<span className="hlx-f-content-intel__num">
											{ r.read_score === null
												? '–'
												: r.read_score }
										</span>
									),
								},
								{
									key: 'ai_score',
									label: __( 'Style', 'helix' ),
									sortable: true,
									numeric: true,
									render: ( r ) => <AiCell row={ r } />,
								},
								{
									key: 'modified_gmt',
									label: __( 'Updated', 'helix' ),
									sortable: true,
									render: ( r ) =>
										r.modified ? (
											<span className="hlx-f-content-intel__nowrap">
												<RelativeTime
													date={ r.modified }
												/>
											</span>
										) : (
											'–'
										),
								},
							] }
							empty={
								<EmptyState
									compact
									illustration="search"
									title={
										anyFilter
											? __(
													'No posts match these filters',
													'helix'
												)
											: __(
													'No published content in scope',
													'helix'
												)
									}
									description={
										anyFilter
											? __(
													'Clear a filter to see more posts.',
													'helix'
												)
											: __(
													'Publish a post or page, then scan again.',
													'helix'
												)
									}
									action={
										anyFilter ? (
											<Button onClick={ clear }>
												{ __(
													'Clear filters',
													'helix'
												) }
											</Button>
										) : null
									}
								/>
							}
						/>
					) }
				</Card>
			</>
		);
	}

	return (
		<div className="hlx-f-content-intel">
			<PageHeader
				title={ __( 'Content', 'helix' ) }
				description={
					summary && summary.total
						? sprintf(
								/* translators: 1: number of posts, 2: number of words */
								__(
									'%1$s analysed · %2$s words. Read-only: Helix never edits your content.',
									'helix'
								),
								postsCount( summary.total ),
								summary.words.toLocaleString()
							)
						: __(
								'Placeholder text, duplicates, freshness, readability and alt text in published content.',
								'helix'
							)
				}
				actions={
					hasScan || scan.running ? (
						<div className="hlx-f-content-intel__actions">
							{ summary && summary.last_scanned ? (
								<span className="hlx-f-content-intel__muted">
									{ __( 'Scanned', 'helix' ) }{ ' ' }
									<RelativeTime
										date={ summary.last_scanned }
									/>
								</span>
							) : null }
							<IconButton
								icon="settings"
								label={ __( 'Content settings', 'helix' ) }
								onClick={ openSettings }
							/>
							<Button
								variant="primary"
								icon="refresh"
								onClick={ startScan }
								loading={ scan.running }
								disabled={ scan.running }
							>
								{ scan.running
									? __( 'Scanning…', 'helix' )
									: __( 'Rescan', 'helix' ) }
							</Button>
						</div>
					) : null
				}
			/>
			{ scan.running && job ? (
				<Card className="hlx-f-content-intel__progress">
					<div className="hlx-f-content-intel__progress-row">
						<span>
							{ job.message || __( 'Preparing…', 'helix' ) }
						</span>
						<span className="hlx-f-content-intel__num">
							{ job.percent + '%' }
						</span>
						<Button
							size="sm"
							variant="ghost"
							onClick={ scan.cancel }
						>
							{ __( 'Cancel', 'helix' ) }
						</Button>
					</div>
					<ProgressBar
						value={ job.percent }
						label={ __( 'Content scan progress', 'helix' ) }
						active
					/>
					<p className="hlx-f-content-intel__fine">
						{ __(
							'You can leave this page; the scan continues in the background in small batches.',
							'helix'
						) }
					</p>
				</Card>
			) : null }
			{ scan.error ? (
				<Callout
					tone="danger"
					title={ __( 'The scan stopped', 'helix' ) }
				>
					{ errorMessage( scan.error ) }
				</Callout>
			) : null }
			<LiveRegion
				message={
					job && ! scan.running && job.status === 'done'
						? __( 'Content scan complete.', 'helix' )
						: ''
				}
			/>
			{ body }
		</div>
	);
}
