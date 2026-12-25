/**
 * Fix guides: searchable knowledge base (server-side search + paging, URL-synced filters)
 * with a detail drawer showing steps, snippet, official docs and matching open issues.
 */
import { useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	Button,
	DataTable,
	FilterBar,
	useUrlFilters,
	Badge,
	Tag,
	Drawer,
	CodeBlock,
	Callout,
	CopyButton,
	Skeleton,
	EmptyState,
	ErrorState,
	SeverityBadge,
	Icon,
} from '../../components';
import { useApi, request } from '../../app';
import { setParams, useRoute } from '../../app/router';
import { useShell, openAssistant } from '../../app/shell';
import {
	pillarLabel,
	EFFORT,
	IMPACT,
	IMPACT_TONE,
	DISCLAIMER,
} from './util';
import './style.scss';

const PER_PAGE = 25;

function GuideDetail( { detail } ) {
	const shell = useShell();
	const { data, error, loading, refetch } = detail;
	if ( loading ) {
		return (
			<div className="hlx-f-assistant__detail">
				<Skeleton height={ 16 } width="70%" />
				<Skeleton lines={ 3 } />
				<Skeleton lines={ 4 } />
			</div>
		);
	}
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	const g = data || {};
	const link =
		window.location.origin +
		window.location.pathname +
		'?page=helix&p=/guides&code=' +
		encodeURIComponent( g.code );
	return (
		<div className="hlx-f-assistant__detail">
			<div className="hlx-f-assistant__detail-tags">
				<Tag>{ pillarLabel( g.pillar ) }</Tag>
				<Tag tone={ IMPACT_TONE[ g.impact ] || 'neutral' }>
					{ sprintf(
						/* translators: %s: impact level */
						__( 'Impact: %s', 'helix' ),
						IMPACT[ g.impact ] || g.impact
					) }
				</Tag>
				<Tag icon="clock">{ EFFORT[ g.effort ] || g.effort }</Tag>
				<span className="hlx-f-assistant__code">{ g.code }</span>
				<CopyButton text={ link } label={ __( 'Copy link', 'helix' ) } />
			</div>
			{ g.issues && g.issues.length ? (
				<Callout
					tone="warning"
					title={ __( 'This applies to your site', 'helix' ) }
				>
					<ul className="hlx-f-assistant__rows">
						{ g.issues.map( ( it ) => (
							<li key={ it.id }>
								<button
									type="button"
									className="hlx-f-assistant__row"
									onClick={ () =>
										shell.navigate( 'issues', {
											issue: it.id,
										} )
									}
								>
									<SeverityBadge
										severity={ it.severity }
										size="sm"
									/>
									<span className="hlx-f-assistant__num">
										{ it.number }
									</span>
									<span className="hlx-f-assistant__rowtitle">
										{ it.title }
									</span>
									<Icon name="chevron-right" size={ 16 } />
								</button>
							</li>
						) ) }
					</ul>
				</Callout>
			) : null }
			<section>
				<h3>{ __( 'What it means', 'helix' ) }</h3>
				<p>{ g.summary }</p>
			</section>
			{ g.why ? (
				<section>
					<h3>{ __( 'Why it matters', 'helix' ) }</h3>
					<p>{ g.why }</p>
				</section>
			) : null }
			{ g.steps && g.steps.length ? (
				<section>
					<h3>{ __( 'How to fix it', 'helix' ) }</h3>
					<ol className="hlx-f-assistant__steps">
						{ g.steps.map( ( s, i ) => (
							<li key={ i }>{ s }</li>
						) ) }
					</ol>
				</section>
			) : null }
			{ g.snippet ? (
				<CodeBlock code={ g.snippet } language={ g.snippet_lang } />
			) : null }
			{ g.host_note ? (
				<Callout tone="neutral" title={ __( 'On WordPress.com', 'helix' ) }>
					{ g.host_note }
				</Callout>
			) : null }
			{ g.docs && g.docs.length ? (
				<section>
					<h3>{ __( 'Official documentation', 'helix' ) }</h3>
					<ul className="hlx-f-assistant__doclist">
						{ g.docs.map( ( d ) => (
							<li key={ d[ 1 ] }>
								<a
									href={ d[ 1 ] }
									target="_blank"
									rel="noopener noreferrer"
								>
									{ d[ 0 ] }
									<Icon name="external" size={ 16 } />
									<span className="screen-reader-text">
										{ __( '(opens in a new tab)', 'helix' ) }
									</span>
								</a>
							</li>
						) ) }
					</ul>
				</section>
			) : null }
			{ g.related && g.related.length ? (
				<section>
					<h3>{ __( 'Related guides', 'helix' ) }</h3>
					<ul className="hlx-f-assistant__doclist">
						{ g.related.map( ( r ) => (
							<li key={ r.code }>
								<button
									type="button"
									className="hlx-f-assistant__textbtn"
									onClick={ () => setParams( { code: r.code } ) }
								>
									{ r.title }
								</button>
							</li>
						) ) }
					</ul>
				</section>
			) : null }
		</div>
	);
}

export default function GuidesPage() {
	const shell = useShell();
	const route = useRoute();
	const params = route.params || {};
	const [ values, setValues, clear ] = useUrlFilters( [ 'pillar' ], {
		search: 'q',
	} );
	const page = Math.max( 1, parseInt( params.paged, 10 ) || 1 );
	const code = params.code || '';
	const { data, error, loading, refetch } = useApi(
		() =>
			request( '/assistant/guides', {
				query: {
					q: values.q,
					pillar: values.pillar,
					page,
					per_page: PER_PAGE,
				},
			} ),
		[ values.q, values.pillar, page ]
	);
	useEffect( () => {
		shell.setPageTitle( __( 'Fix guides', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const counts = ( data && data.pillar_counts ) || {};
	const pillars = ( window.helixData && window.helixData.pillars ) || {};
	const filters = [
		{
			key: 'pillar',
			label: __( 'Area', 'helix' ),
			options: Object.keys( pillars ).map( ( p ) => ( {
				value: p,
				label: pillars[ p ],
				count: counts[ p ] || 0,
			} ) ),
		},
	];
	const rows = ( data && data.items ) || [];
	const openGuide = ( row ) => setParams( { code: row.code } );
	const detail = useApi(
		() =>
			code
				? request( '/assistant/guides/' + encodeURIComponent( code ) )
				: Promise.resolve( null ),
		[ code ]
	);
	const current =
		( detail.data && detail.data.code === code && detail.data ) ||
		rows.find( ( r ) => r.code === code );

	return (
		<div className="hlx-f-assistant hlx-f-assistant__page">
			<PageHeader
				title={ __( 'Fix guides', 'helix' ) }
				description={ __(
					'Plain-language guides for every check Helix runs: what it means, why it matters and the steps to fix it, with links to the official WordPress and PHP documentation.',
					'helix'
				) }
				actions={
					<Button
						variant="secondary"
						icon="help-chat"
						onClick={ () => openAssistant( {} ) }
					>
						{ __( 'Ask Helix', 'helix' ) }
					</Button>
				}
			/>
			<Card>
				<FilterBar
					filters={ filters }
					values={ values }
					onChange={ setValues }
					onClear={ clear }
					searchPlaceholder={ __(
						'Search guides (English or French)…',
						'helix'
					) }
					resultCount={ data ? data.total : undefined }
				/>
				{ error ? (
					<ErrorState error={ error } onRetry={ refetch } />
				) : (
					<DataTable
						caption={ __( 'Fix guides', 'helix' ) }
						loading={ loading && ! data }
						rows={ rows }
						rowKey={ ( r ) => r.code }
						maxHeight={ 640 }
						page={ page }
						perPage={ PER_PAGE }
						total={ data ? data.total : 0 }
						onPage={ ( p ) => setParams( { paged: p > 1 ? p : undefined } ) }
						onRowClick={ openGuide }
						rowLabel={ ( r ) => r.title }
						columns={ [
							{
								key: 'title',
								label: __( 'Guide', 'helix' ),
								primary: true,
								render: ( r ) => (
									<span className="hlx-f-assistant__cell">
										<strong>{ r.title }</strong>
										<span>{ r.summary }</span>
									</span>
								),
							},
							{
								key: 'pillar',
								label: __( 'Area', 'helix' ),
								width: 140,
								render: ( r ) => pillarLabel( r.pillar ),
							},
							{
								key: 'impact',
								label: __( 'Impact', 'helix' ),
								width: 110,
								render: ( r ) => (
									<Badge tone={ IMPACT_TONE[ r.impact ] } size="sm">
										{ IMPACT[ r.impact ] || r.impact }
									</Badge>
								),
							},
							{
								key: 'effort',
								label: __( 'Effort', 'helix' ),
								width: 140,
								render: ( r ) => EFFORT[ r.effort ] || r.effort,
							},
							{
								key: 'open',
								label: __( 'On this site', 'helix' ),
								numeric: true,
								width: 120,
								render: ( r ) =>
									r.open ? (
										<Badge tone="warning" size="sm">
											{ sprintf(
												/* translators: %d: number of open issues */
												__( '%d open', 'helix' ),
												r.open
											) }
										</Badge>
									) : (
										<span className="hlx-muted">—</span>
									),
							},
						] }
						empty={
							<EmptyState
								compact
								title={ __( 'No guide matches', 'helix' ) }
								description={ __(
									'Try fewer or different words, or ask Helix in your own words.',
									'helix'
								) }
								action={
									<Button
										variant="primary"
										onClick={ () =>
											openAssistant( { question: values.q } )
										}
									>
										{ __( 'Ask Helix', 'helix' ) }
									</Button>
								}
								secondary={
									<Button variant="ghost" onClick={ clear }>
										{ __( 'Clear filters', 'helix' ) }
									</Button>
								}
							/>
						}
					/>
				) }
				<p className="hlx-f-assistant__foot">{ DISCLAIMER }</p>
			</Card>
			<Drawer
				open={ !! code }
				onClose={ () => setParams( { code: undefined } ) }
				title={ current ? current.title : __( 'Guide', 'helix' ) }
				subtitle={ current ? pillarLabel( current.pillar ) : code }
				width={ 600 }
				className="hlx-f-assistant"
				footer={
					code ? (
						<div className="hlx-f-assistant__drawer-foot">
							<Button
								variant="secondary"
								icon="help-chat"
								onClick={ () =>
									openAssistant( {
										question: sprintf(
											/* translators: %s: guide title */
											__( 'How do I fix "%s"?', 'helix' ),
											current ? current.title : code
										),
									} )
								}
							>
								{ __( 'Ask Helix about this', 'helix' ) }
							</Button>
							<Button
								variant="ghost"
								onClick={ () => setParams( { code: undefined } ) }
							>
								{ __( 'Close', 'helix' ) }
							</Button>
						</div>
					) : null
				}
			>
				{ code ? <GuideDetail detail={ detail } /> : null }
			</Drawer>
		</div>
	);
}
