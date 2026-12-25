/**
 * Drawer contents for the SEO page: one issue type, one crawled page.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Tag,
	Callout,
	ErrorState,
	Skeleton,
	SeverityBadge,
	KeyValue,
	Icon,
	RelativeTime,
	Sparkline,
} from '../../components';
import { useApi } from '../../app';
import auditsApi from './api';
import { shortUrl } from './shared';

function Steps( { steps } ) {
	if ( ! steps || ! steps.length ) {
		return null;
	}
	return (
		<ol className="hlx-f-audits__steps">
			{ steps.map( ( s, i ) => (
				<li key={ i }>{ s }</li>
			) ) }
		</ol>
	);
}

export function SeoIssueDetail( { issue, hint, onShowPages } ) {
	const editorial = /^(title_|desc_)/.test( issue.code );
	return (
		<div className="hlx-f-audits hlx-f-audits__drawer">
			<div className="hlx-f-audits__drawer-meta">
				<SeverityBadge severity={ issue.severity } size="sm" />
				<Tag>
					{ issue.scope === 'site'
						? __( 'Site-wide', 'helix' )
						: sprintf(
								/* translators: %d: pages */ __(
									'%d pages',
									'helix'
								),
								issue.pages
							) }
				</Tag>
			</div>
			<p className="hlx-f-audits__prose">{ issue.summary }</p>
			<h3 className="hlx-f-audits__h">{ __( 'How to fix', 'helix' ) }</h3>
			<Steps steps={ issue.steps } />
			{ editorial && hint ? (
				<Callout tone="neutral">{ hint }</Callout>
			) : null }
			{ onShowPages ? (
				<div>
					<Button
						variant="primary"
						icon="list"
						onClick={ onShowPages }
					>
						{ __( 'Show affected pages', 'helix' ) }
					</Button>
				</div>
			) : null }
		</div>
	);
}

export function SeoPageDetail( { id, home } ) {
	const { data, error, loading, refetch } = useApi(
		() => auditsApi.seoPage( id ),
		[ id ]
	);
	if ( error ) {
		return <ErrorState compact error={ error } onRetry={ refetch } />;
	}
	if ( loading || ! data ) {
		return (
			<div className="hlx-f-audits__drawer">
				<Skeleton lines={ 3 } />
				<Skeleton height={ 120 } />
				<Skeleton height={ 60 } />
			</div>
		);
	}
	const d = data.data || {};
	const ld = d.jsonld || {};
	const hreflang = d.hreflang || {};
	const history = ( data.history || [] ).map( ( h ) => h.issue_count );
	const items = [
		{
			key: 'status',
			label: __( 'HTTP status', 'helix' ),
			value: String( data.status_code || '–' ),
		},
		{
			key: 'ttfb',
			label: __( 'Time to first byte (est.)', 'helix' ),
			value: data.ttfb_ms + ' ms',
		},
		{
			key: 'title',
			label: __( 'Title', 'helix' ),
			value: data.title
				? `${ data.title } (${ data.title_len })`
				: __( 'Missing', 'helix' ),
		},
		{
			key: 'desc',
			label: __( 'Meta description', 'helix' ),
			value: data.desc
				? `${ data.desc } (${ data.desc_len })`
				: __( 'Missing', 'helix' ),
		},
		{
			key: 'h1',
			label: __( 'H1 headings', 'helix' ),
			value: String( data.h1_count ),
		},
		{
			key: 'words',
			label: __( 'Words in main content', 'helix' ),
			value: String( data.words ),
		},
		{
			key: 'canonical',
			label: __( 'Canonical', 'helix' ),
			value: data.canonical
				? shortUrl( data.canonical, home )
				: __( 'None', 'helix' ),
		},
		{
			key: 'index',
			label: __( 'Indexing', 'helix' ),
			value: data.noindex
				? __( 'noindex', 'helix' )
				: __( 'Indexable', 'helix' ),
		},
		{
			key: 'sitemap',
			label: __( 'In sitemap', 'helix' ),
			value: data.in_sitemap ? __( 'Yes', 'helix' ) : __( 'No', 'helix' ),
		},
		{
			key: 'images',
			label: __( 'Images without alt', 'helix' ),
			value: sprintf(
				/* translators: 1: missing, 2: total */ __(
					'%1$d of %2$d',
					'helix'
				),
				data.img_no_alt,
				data.img_total
			),
		},
		{
			key: 'jsonld',
			label: __( 'Structured data', 'helix' ),
			value: ld.blocks
				? sprintf(
						/* translators: 1: blocks, 2: types */ __(
							'%1$d block(s): %2$s',
							'helix'
						),
						ld.blocks,
						( ld.types || [] ).join( ', ' ) || '–'
					) +
					( ld.invalid
						? ' · ' +
							sprintf(
								/* translators: %d: invalid */ __(
									'%d invalid',
									'helix'
								),
								ld.invalid
							)
						: '' )
				: __( 'None', 'helix' ),
		},
		{
			key: 'hreflang',
			label: 'hreflang',
			value: Object.keys( hreflang ).length
				? Object.keys( hreflang ).join( ', ' )
				: __( 'None', 'helix' ),
		},
		{
			key: 'redirects',
			label: __( 'Redirect hops', 'helix' ),
			value: String( data.redirects ),
		},
	];
	return (
		<div className="hlx-f-audits hlx-f-audits__drawer">
			<div className="hlx-f-audits__drawer-meta">
				<a
					href={ data.url }
					target="_blank"
					rel="noopener noreferrer"
					className="hlx-f-audits__ext"
				>
					{ __( 'Open page', 'helix' ) }
					<Icon name="external" size={ 12 } />
					<span className="screen-reader-text">
						{ __( '(opens in a new tab)', 'helix' ) }
					</span>
				</a>
				<span className="hlx-f-audits__muted">
					{ __( 'Crawled', 'helix' ) }{ ' ' }
					<RelativeTime date={ data.crawled_at } />
				</span>
				{ history.length > 1 ? (
					<Sparkline
						data={ history }
						width={ 96 }
						height={ 24 }
						label={ sprintf(
							/* translators: %s: values */ __(
								'Issues over the last crawls: %s',
								'helix'
							),
							history.join( ', ' )
						) }
					/>
				) : null }
			</div>
			{ d.blocked_by_host ? (
				<Callout
					tone="info"
					title={ __(
						'Host protection answered instead of the page',
						'helix'
					) }
				>
					{ __(
						'WordPress.com returned 401/403 to the check. Open the page in a private window; if it loads, nothing is wrong.',
						'helix'
					) }
				</Callout>
			) : null }
			{ ( data.rules || [] ).length ? (
				<ul className="hlx-f-audits__issue-list">
					{ data.rules.map( ( r ) => (
						<li key={ r.code }>
							<SeverityBadge severity={ r.severity } size="sm" />
							<div>
								<strong>{ r.title }</strong>
								<p className="hlx-f-audits__muted">
									{ r.summary }
								</p>
							</div>
						</li>
					) ) }
				</ul>
			) : (
				<Callout
					tone="success"
					title={ __( 'No issues on this page', 'helix' ) }
				/>
			) }
			<KeyValue items={ items } />
			{ d.chain && d.chain.length ? (
				<>
					<h3 className="hlx-f-audits__h">
						{ __( 'Redirects', 'helix' ) }
					</h3>
					<ol className="hlx-f-audits__steps">
						{ d.chain.map( ( c, i ) => (
							<li key={ i }>
								<code>{ c[ 0 ] }</code> →{ ' ' }
								{ shortUrl( c[ 1 ], home ) }
							</li>
						) ) }
					</ol>
				</>
			) : null }
		</div>
	);
}
