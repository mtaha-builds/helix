/**
 * Performance: everything from the latest snapshot that ran the performance
 * module. Timing cards (TTFB, total, HTML size), request counts, largest
 * assets, third-party domains by purpose, cache status (page / object /
 * OPcache / browser / compression), autoload gauge with the largest options,
 * render-blocking scripts and an image-format donut.
 *
 * These are server-side measurements (loopback requests from the server to
 * itself), never a Lighthouse score or Core Web Vitals data.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	BarList,
	Button,
	Card,
	CardHeader,
	CheckStatusIcon,
	Donut,
	ErrorState,
	Icon,
	IssueTable,
	PageHeader,
	RelativeTime,
	Reveal,
	Section,
	Skeleton,
	Table,
} from '../../components';
import { formatBytes, formatDuration, formatNumber, humanize } from '../../app';
import {
	useLatestResults,
	asArray,
	asObject,
	num,
	shortUrl,
	baseName,
} from '../core-shared/data';
import {
	AuditNotice,
	CheckList,
	Gauge,
	MetricTile,
	NoData,
	NotScanned,
	StatePill,
	useAuditScan,
} from '../core-shared/components';
import './style.scss';

const M = 'performance';

function timeTone( ms, good, bad ) {
	if ( ms === null || ms === undefined ) {
		return 'neutral';
	}
	if ( ms <= good ) {
		return 'success';
	}
	return ms >= bad ? 'danger' : 'warning';
}

function secs( ms ) {
	return ms === null || ms === undefined ? null : Number( ms ) / 1000;
}

const KIND_ICON = {
	image: 'image',
	script: 'code',
	style: 'palette',
	font: 'file',
};

const FORMAT_TONES = {
	webp: 'success',
	avif: 'violet',
	svg: 'info',
	png: 'warning',
	jpg: 'orange',
	jpeg: 'orange',
	gif: 'danger',
};

function TimingCards( { res } ) {
	const fr = asObject( res.data( M, 'frontend_response' ).page );
	const second = res.data( M, 'second_url' );
	const sp = asObject( second.page );
	const mem = res.data( M, 'memory' );
	const lat = res.data( M, 'db_latency' );
	const ttfb = fr.ttfb_ms !== undefined ? num( fr.ttfb_ms, null ) : null;
	const total = fr.total_ms !== undefined ? num( fr.total_ms, null ) : null;
	const html =
		fr.html_bytes !== undefined ? num( fr.html_bytes, null ) : null;
	const htmlTone =
		html === null ? 'neutral' : html > 500 * 1024 ? 'warning' : 'success';
	return (
		<Reveal stagger className="hlx-grid hlx-grid--4">
			<MetricTile
				label={ __( 'Time to first byte', 'helix' ) }
				icon="zap"
				tone={ timeTone( ttfb, 600, 1800 ) }
				value={ secs( ttfb ) }
				decimals={ 2 }
				unit={ __( 's', 'helix' ) }
				hint={
					sp.ttfb_ms
						? sprintf(
								/* translators: 1: path, 2: duration */
								__( '%1$s: %2$s', 'helix' ),
								shortUrl( sp.url ),
								formatDuration( sp.ttfb_ms )
							)
						: __( 'Home page, server waiting time', 'helix' )
				}
			/>
			<MetricTile
				label={ __( 'Complete response', 'helix' ) }
				icon="clock"
				tone={ timeTone( total, 1000, 3000 ) }
				value={ secs( total ) }
				decimals={ 2 }
				unit={ __( 's', 'helix' ) }
				hint={
					fr.code
						? sprintf(
								/* translators: %s: HTTP status code */
								__(
									'HTTP %s, one request without cache',
									'helix'
								),
								fr.code
							)
						: null
				}
			/>
			<MetricTile
				label={ __( 'HTML size', 'helix' ) }
				icon="file"
				tone={ htmlTone }
				display={ html === null ? '—' : formatBytes( html ) }
				hint={
					fr.content_encoding
						? sprintf(
								/* translators: %s: encoding, e.g. gzip */
								__( 'Sent with %s', 'helix' ),
								fr.content_encoding
							)
						: __(
								'Uncompressed size of the home page',
								'helix'
							)
				}
			/>
			<MetricTile
				label={ __( 'Database round trip', 'helix' ) }
				icon="database"
				tone={ timeTone( num( lat.median_ms, null ), 2, 10 ) }
				value={
					lat.median_ms !== undefined ? num( lat.median_ms ) : null
				}
				decimals={ 2 }
				unit={ __( 'ms', 'helix' ) }
				hint={
					mem.peak_bytes
						? sprintf(
								/* translators: 1: peak memory, 2: memory limit */
								__(
									'Peak PHP memory %1$s of %2$s',
									'helix'
								),
								formatBytes( mem.peak_bytes ),
								mem.memory_limit || '—'
							)
						: __( 'Median of 5 samples', 'helix' )
				}
			/>
		</Reveal>
	);
}

function RequestsPanel( { res } ) {
	const d = res.data( M, 'page_assets' );
	const r = res.get( M, 'page_assets' );
	const la = asObject( res.data( M, 'large_assets' ).totals );
	if ( ! r ) {
		return (
			<Card>
				<CardHeader
					title={ __( 'Requests', 'helix' ) }
					icon="layers"
				/>
				<NoData />
			</Card>
		);
	}
	const items = [
		{
			key: 'images',
			label: __( 'Images', 'helix' ),
			value: num( d.images ),
			tone: 'violet',
			hint: sprintf(
				/* translators: 1: lazy loaded count, 2: with srcset */
				__( '%1$s lazy · %2$s responsive', 'helix' ),
				formatNumber( num( d.images_lazy ) ),
				formatNumber( num( d.images_srcset ) )
			),
			display: la.image
				? `${ formatNumber( num( d.images ) ) } · ${ la.image.size }`
				: undefined,
		},
		{
			key: 'styles',
			label: __( 'Stylesheets', 'helix' ),
			value: num( d.styles ),
			tone: 'info',
			hint: sprintf(
				/* translators: %s: number of inline style blocks */
				__( '%s inline blocks', 'helix' ),
				formatNumber( num( d.inline_styles ) )
			),
			display: la.style
				? `${ formatNumber( num( d.styles ) ) } · ${ la.style.size }`
				: undefined,
		},
		{
			key: 'scripts',
			label: __( 'Scripts', 'helix' ),
			value: num( d.scripts ),
			tone: 'brand',
			hint: sprintf(
				/* translators: 1: deferred, 2: async, 3: third-party */
				__(
					'%1$s defer · %2$s async · %3$s third-party',
					'helix'
				),
				formatNumber( num( d.scripts_defer ) ),
				formatNumber( num( d.scripts_async ) ),
				formatNumber( num( d.scripts_third_party ) )
			),
			display: la.script
				? `${ formatNumber( num( d.scripts ) ) } · ${ la.script.size }`
				: undefined,
		},
		{
			key: 'inline',
			label: __( 'Inline scripts', 'helix' ),
			value: num( d.inline_scripts ),
			tone: 'neutral',
			hint: formatBytes( num( d.inline_script_bytes ) ),
		},
		{
			key: 'iframes',
			label: __( 'Iframes & embeds', 'helix' ),
			value: num( d.iframes ) + num( d.media ),
			tone: 'orange',
			hint: sprintf(
				/* translators: %s: number of eager iframes */
				__( '%s load eagerly', 'helix' ),
				formatNumber( num( d.iframes_eager ) )
			),
		},
	];
	return (
		<Card>
			<CardHeader
				title={ __( 'Requests on the home page', 'helix' ) }
				subtitle={ sprintf(
					/* translators: %s: estimated number of requests */
					__(
						'About %s requests referenced in the HTML.',
						'helix'
					),
					formatNumber( num( d.requests_estimate ) )
				) }
				icon="layers"
			/>
			<BarList
				items={ items }
				label={ __( 'Request counts by type', 'helix' ) }
			/>
			{ r.limitation ? (
				<p className="hlx-perf-note">
					<Icon name="info" size={ 14 } />
					<span>{ r.limitation }</span>
				</p>
			) : null }
		</Card>
	);
}

function ImageFormats( { res } ) {
	const d = res.data( M, 'image_formats' );
	const dims = res.data( M, 'image_dimensions' );
	const formats = asObject( d.formats );
	const segments = Object.keys( formats )
		.map( ( k ) => ( {
			key: k,
			label: k.toUpperCase(),
			value: num( formats[ k ] ),
			tone: FORMAT_TONES[ k ] || 'neutral',
		} ) )
		.sort( ( a, b ) => b.value - a.value );
	return (
		<Card>
			<CardHeader
				title={ __( 'Image formats', 'helix' ) }
				subtitle={
					d.raster_images !== undefined
						? sprintf(
								/* translators: 1: modern images, 2: raster images, 3: percent */
								__(
									'%1$s of %2$s raster images use WebP or AVIF (%3$s%%).',
									'helix'
								),
								formatNumber( num( d.modern_images ) ),
								formatNumber( num( d.raster_images ) ),
								formatNumber(
									Math.round( num( d.modern_percent ) )
								)
							)
						: null
				}
				icon="image"
			/>
			{ segments.length ? (
				<Donut
					segments={ segments }
					label={ __( 'Image formats', 'helix' ) }
					centerLabel={ __( 'images', 'helix' ) }
					size={ 150 }
					stroke={ 20 }
				/>
			) : (
				<NoData />
			) }
			<div className="hlx-audit-chips">
				{ d.server_webp !== undefined ? (
					<StatePill
						on={ !! d.server_webp }
						onLabel={ __(
							'Server can create WebP',
							'helix'
						) }
						offLabel={ __( 'No WebP support', 'helix' ) }
					/>
				) : null }
				{ d.server_avif !== undefined ? (
					<StatePill
						on={ !! d.server_avif }
						onLabel={ __(
							'Server can create AVIF',
							'helix'
						) }
						offLabel={ __( 'No AVIF support', 'helix' ) }
						warnOff={ false }
					/>
				) : null }
				{ dims.images !== undefined ? (
					<StatePill
						on={ ! num( dims.missing ) }
						onLabel={ __(
							'All images have width/height',
							'helix'
						) }
						offLabel={ sprintf(
							/* translators: %s: count */
							_n(
								'%s image without width/height',
								'%s images without width/height',
								num( dims.missing ),
								'helix'
							),
							formatNumber( num( dims.missing ) )
						) }
					/>
				) : null }
			</div>
		</Card>
	);
}

function CachePanel( { res } ) {
	const pc = res.data( M, 'page_cache' );
	const oc = res.data( M, 'object_cache' );
	const op = res.data( M, 'opcache' );
	const bc = res.data( M, 'browser_cache' );
	const cmp = res.data( M, 'compression' );
	const pcR = res.get( M, 'page_cache' );
	const ocR = res.get( M, 'object_cache' );
	const opR = res.get( M, 'opcache' );
	const bcR = res.get( M, 'browser_cache' );
	const cmpR = res.get( M, 'compression' );
	const assets = asArray( bc.assets );
	const min = num( bc.min_lifetime, 604800 );
	const longLived = assets.filter( ( a ) => num( a.lifetime ) >= min ).length;
	const rows = [
		{
			key: 'page',
			icon: 'layers',
			label: __( 'Page cache', 'helix' ),
			result: pcR,
			on: pc.detected && pc.detected !== 'none',
			onLabel:
				pc.detected && pc.detected !== 'none'
					? humanize( String( pc.detected ) )
					: '',
			detail:
				asArray( pc.cache_plugins ).join( ', ' ) ||
				asArray( pc.host_cache ).join( ', ' ) ||
				( pc.advanced_cache
					? __( 'advanced-cache.php drop-in', 'helix' )
					: __(
							'No cache headers, drop-in or cache plugin found',
							'helix'
						) ),
		},
		{
			key: 'object',
			icon: 'database',
			label: __( 'Persistent object cache', 'helix' ),
			result: ocR,
			on: !! oc.persistent,
			onLabel: oc.dropin_name || __( 'Active', 'helix' ),
			detail: oc.persistent
				? asArray( oc.extensions ).join( ', ' )
				: __( 'Data is cached for one request only', 'helix' ),
		},
		{
			key: 'opcache',
			icon: 'zap',
			label: __( 'OPcache', 'helix' ),
			result: opR,
			on: !! op.enabled,
			onLabel: __( 'Enabled', 'helix' ),
			offLabel: op.loaded
				? __( 'Loaded, disabled', 'helix' )
				: __( 'Not enabled', 'helix' ),
			detail: opR && opR.limitation ? opR.limitation : '',
		},
		{
			key: 'browser',
			icon: 'globe',
			label: __( 'Browser caching', 'helix' ),
			result: bcR,
			on: assets.length > 0 && longLived === assets.length,
			onLabel: __( 'Long lifetimes', 'helix' ),
			offLabel: assets.length
				? sprintf(
						/* translators: 1: files with long cache, 2: files sampled */
						__(
							'%1$s of %2$s files cached ≥ 7 days',
							'helix'
						),
						formatNumber( longLived ),
						formatNumber( assets.length )
					)
				: __( 'Not measured', 'helix' ),
			detail: bcR ? bcR.message : '',
		},
		{
			key: 'compression',
			icon: 'download',
			label: __( 'Compression', 'helix' ),
			result: cmpR,
			on: !! cmp.html_encoding,
			onLabel: String( cmp.html_encoding || '' ).toUpperCase(),
			offLabel: __( 'Not compressed', 'helix' ),
			detail: cmpR ? cmpR.message : '',
		},
	];
	return (
		<Card>
			<CardHeader
				title={ __( 'Caching & delivery', 'helix' ) }
				subtitle={ __(
					'What speeds up repeat views and saves server work.',
					'helix'
				) }
				icon="zap"
			/>
			<ul className="hlx-perf-cache">
				{ rows.map( ( r ) => (
					<li key={ r.key } className="hlx-perf-cache__row">
						<span
							className="hlx-perf-cache__icon"
							aria-hidden="true"
						>
							<Icon name={ r.icon } size={ 16 } />
						</span>
						<span className="hlx-perf-cache__text">
							<strong>{ r.label }</strong>
							{ r.detail ? (
								<span className="hlx-muted">{ r.detail }</span>
							) : null }
						</span>
						{ r.result ? (
							<StatePill
								on={ !! r.on }
								onLabel={ r.onLabel }
								offLabel={ r.offLabel }
							/>
						) : (
							<StatePill unknown />
						) }
					</li>
				) ) }
			</ul>
		</Card>
	);
}

function AutoloadPanel( { res } ) {
	const d = res.data( M, 'autoload' );
	const r = res.get( M, 'autoload' );
	const bytes = num( d.total_bytes );
	const limit = num( d.limit_bytes, 800000 );
	const largest = asArray( d.largest ).slice( 0, 8 );
	return (
		<Card>
			<CardHeader
				title={ __( 'Autoloaded options', 'helix' ) }
				subtitle={ __(
					'Loaded from the database on every request.',
					'helix'
				) }
				icon="database"
				actions={
					r ? <CheckStatusIcon status={ r.status } withLabel /> : null
				}
			/>
			{ r ? (
				<div className="hlx-audit-split">
					<Gauge
						value={ bytes }
						max={ limit }
						label={ __( 'of limit', 'helix' ) }
						caption={ sprintf(
							/* translators: 1: size, 2: limit, 3: option count */
							__( '%1$s of %2$s · %3$s options', 'helix' ),
							formatBytes( bytes ),
							formatBytes( limit ),
							formatNumber( num( d.count ) )
						) }
						size={ 180 }
					/>
					<BarList
						label={ __(
							'Largest autoloaded options',
							'helix'
						) }
						items={ largest.map( ( o ) => ( {
							key: o.name,
							label: (
								<span className="hlx-audit-mono">
									{ o.name }
								</span>
							),
							value: num( o.bytes ),
							display: o.size || formatBytes( o.bytes ),
							tone: 'violet',
						} ) ) }
					/>
				</div>
			) : (
				<NoData />
			) }
		</Card>
	);
}

function LargestAssets( { res } ) {
	const d = res.data( M, 'large_assets' );
	const r = res.get( M, 'large_assets' );
	const list = asArray( d.largest ).slice( 0, 12 );
	const limits = asObject( d.limits );
	const toneFor = ( a ) => {
		const lim = asArray( limits[ a.kind ] );
		if ( lim.length === 2 ) {
			if ( num( a.bytes ) >= num( lim[ 1 ] ) ) {
				return 'danger';
			}
			if ( num( a.bytes ) >= num( lim[ 0 ] ) ) {
				return 'warning';
			}
		}
		return 'success';
	};
	return (
		<Card>
			<CardHeader
				title={ __( 'Largest local files', 'helix' ) }
				subtitle={
					d.local_total
						? sprintf(
								/* translators: %s: total size */
								__(
									'Local files referenced by the home page total %s on disk.',
									'helix'
								),
								d.local_total
							)
						: null
				}
				icon="download"
				actions={
					r ? <CheckStatusIcon status={ r.status } withLabel /> : null
				}
			/>
			{ list.length ? (
				<Table
					compact
					caption={ __(
						'Largest local files on the home page',
						'helix'
					) }
					rowKey={ ( a ) => a.url }
					columns={ [
						{
							key: 'file',
							label: __( 'File', 'helix' ),
							render: ( a ) => (
								<span className="hlx-perf-file">
									<span
										className="hlx-perf-file__icon"
										aria-hidden="true"
									>
										<Icon
											name={
												KIND_ICON[ a.kind ] || 'file'
											}
											size={ 14 }
										/>
									</span>
									<span className="hlx-perf-file__text">
										<span
											className="hlx-perf-file__name"
											title={ shortUrl( a.url ) }
										>
											{ baseName( a.url ) }
										</span>
										<span className="hlx-muted">
											{ a.component ||
												humanize( a.kind ) }
										</span>
									</span>
								</span>
							),
						},
						{
							key: 'kind',
							label: __( 'Type', 'helix' ),
							hideSmall: true,
							render: ( a ) => humanize( a.kind ),
						},
						{
							key: 'srcset',
							label: __( 'Responsive', 'helix' ),
							hideSmall: true,
							render: ( a ) =>
								a.kind === 'image' ? (
									a.srcset ? (
										<Badge
											tone="success"
											icon="check"
											size="sm"
										>
											{ __( 'srcset', 'helix' ) }
										</Badge>
									) : (
										<Badge
											tone="neutral"
											icon="minus-circle"
											size="sm"
										>
											{ __(
												'single size',
												'helix'
											) }
										</Badge>
									)
								) : (
									'—'
								),
						},
						{
							key: 'bytes',
							label: __( 'Size', 'helix' ),
							align: 'end',
							render: ( a ) => (
								<span
									className={
										'hlx-perf-size hlx-tone--' +
										toneFor( a )
									}
								>
									{ a.size || formatBytes( a.bytes ) }
								</span>
							),
						},
					] }
					rows={ list }
				/>
			) : (
				<NoData />
			) }
		</Card>
	);
}

function ThirdParty( { res } ) {
	const d = res.data( M, 'third_party' );
	const r = res.get( M, 'third_party' );
	const groups = asArray( d.groups );
	return (
		<Card>
			<CardHeader
				title={ __( 'Third-party domains', 'helix' ) }
				subtitle={
					r
						? sprintf(
								/* translators: 1: domains, 2: third-party requests, 3: own requests */
								__(
									'%1$s domains · %2$s third-party requests · %3$s from this site',
									'helix'
								),
								formatNumber( num( d.domains_total ) ),
								formatNumber( num( d.requests_third ) ),
								formatNumber( num( d.requests_own ) )
							)
						: null
				}
				icon="globe"
			/>
			{ ! r ? (
				<NoData />
			) : groups.length ? (
				<div className="hlx-perf-groups">
					{ groups.map( ( g ) => (
						<div key={ g.purpose } className="hlx-perf-group">
							<div className="hlx-perf-group__head">
								<strong>{ g.label }</strong>
								<span className="hlx-muted">
									{ sprintf(
										/* translators: %s: number of requests */
										_n(
											'%s request',
											'%s requests',
											num( g.requests ),
											'helix'
										),
										formatNumber( num( g.requests ) )
									) }
								</span>
							</div>
							<ul className="hlx-audit-list">
								{ asArray( g.domains ).map( ( dm ) => (
									<li key={ dm.host }>
										<Icon name="external" size={ 14 } />
										<span className="hlx-audit-list__main hlx-audit-mono">
											{ dm.host }
										</span>
										<span className="hlx-muted">
											{ Object.keys(
												asObject( dm.kinds )
											)
												.map(
													( k ) =>
														`${ dm.kinds[ k ] } ${ k }`
												)
												.join( ' · ' ) }
										</span>
									</li>
								) ) }
							</ul>
						</div>
					) ) }
				</div>
			) : (
				<p className="hlx-perf-good">
					<Icon name="check-circle" size={ 16 } />
					<span>
						{ __(
							'The home page loads nothing from other domains.',
							'helix'
						) }
					</span>
				</p>
			) }
			{ asArray( d.resource_hints ).length ? (
				<p className="hlx-perf-note">
					<Icon name="link" size={ 14 } />
					<span>
						{ sprintf(
							/* translators: %s: list of resource hints */
							__( 'Resource hints: %s', 'helix' ),
							asArray( d.resource_hints ).join( ', ' )
						) }
					</span>
				</p>
			) : null }
		</Card>
	);
}

function RenderBlocking( { res } ) {
	const d = res.data( M, 'render_blocking' );
	const r = res.get( M, 'render_blocking' );
	const fonts = res.data( M, 'fonts' );
	const comps = asArray( d.by_component );
	return (
		<Card>
			<CardHeader
				title={ __( 'Render-blocking scripts', 'helix' ) }
				subtitle={ __(
					'External scripts in <head> without async or defer delay the first paint.',
					'helix'
				) }
				icon="stop"
				actions={
					r ? <CheckStatusIcon status={ r.status } withLabel /> : null
				}
			/>
			{ ! r ? (
				<NoData />
			) : comps.length ? (
				<ul className="hlx-audit-list">
					{ comps.map( ( c ) =>
						asArray( c.scripts ).map( ( s, i ) => (
							<li key={ c.component + i }>
								<Icon
									name="code"
									size={ 14 }
									className="hlx-tone--warning"
								/>
								<span className="hlx-audit-list__main">
									<span className="hlx-audit-mono">
										{ baseName( s.url ) }
									</span>
									<br />
									<span className="hlx-muted">
										{ c.component }
									</span>
								</span>
								<span className="hlx-audit-list__value">
									{ s.bytes ? formatBytes( s.bytes ) : '—' }
								</span>
							</li>
						) )
					) }
				</ul>
			) : (
				<p className="hlx-perf-good">
					<Icon name="check-circle" size={ 16 } />
					<span>
						{ __(
							'No render-blocking external scripts in <head>.',
							'helix'
						) }
					</span>
				</p>
			) }
			{ fonts.font_faces !== undefined ? (
				<div className="hlx-audit-chips">
					<StatePill
						on={ ! asArray( fonts.google_fonts ).length }
						onLabel={ __(
							'No Google Fonts requests',
							'helix'
						) }
						offLabel={ sprintf(
							/* translators: %s: count */
							__( '%s Google Fonts stylesheets', 'helix' ),
							formatNumber( asArray( fonts.google_fonts ).length )
						) }
					/>
					<StatePill
						on={ ! asArray( fonts.without_font_display ).length }
						onLabel={ __(
							'font-display set everywhere',
							'helix'
						) }
						offLabel={ sprintf(
							/* translators: %s: count */
							__(
								'%s @font-face without font-display',
								'helix'
							),
							formatNumber(
								asArray( fonts.without_font_display ).length
							)
						) }
					/>
					<Badge tone="neutral" icon="file" size="sm">
						{ sprintf(
							/* translators: 1: font faces, 2: preloads */
							__(
								'%1$s @font-face · %2$s preloaded',
								'helix'
							),
							formatNumber( num( fonts.font_faces ) ),
							formatNumber(
								asArray( fonts.font_preloads ).length
							)
						) }
					</Badge>
				</div>
			) : null }
		</Card>
	);
}

function ServerPanel( { res } ) {
	const q = res.data( M, 'db_queries' );
	const cron = res.data( M, 'cron_workload' );
	const heavy = res.data( M, 'heavy_tables' );
	const tables = asArray( heavy.tables ).slice( 0, 6 );
	const queries = asArray( q.standard_queries );
	return (
		<Card>
			<CardHeader
				title={ __( 'Server workload', 'helix' ) }
				subtitle={ __(
					'Timers measured inside the diagnostics request.',
					'helix'
				) }
				icon="server"
			/>
			<div className="hlx-audit-kpis">
				<div className="hlx-audit-kpi">
					<span className="hlx-audit-kpi__label">
						{ __( 'Standard queries', 'helix' ) }
					</span>
					<span className="hlx-audit-kpi__value">
						{ q.standard_total_ms !== undefined
							? formatDuration( q.standard_total_ms )
							: '—' }
					</span>
					<span className="hlx-audit-kpi__hint">
						{ sprintf(
							/* translators: %s: number of queries */
							__( '%s reference queries', 'helix' ),
							formatNumber( queries.length )
						) }
					</span>
				</div>
				<div className="hlx-audit-kpi">
					<span className="hlx-audit-kpi__label">
						{ __( 'Cron runs / hour', 'helix' ) }
					</span>
					<span className="hlx-audit-kpi__value">
						{ cron.runs_per_hour !== undefined
							? formatNumber( num( cron.runs_per_hour ), {
									maximumFractionDigits: 1,
								} )
							: '—' }
					</span>
					<span className="hlx-audit-kpi__hint">
						{ sprintf(
							/* translators: %s: number of events */
							__( '%s scheduled events', 'helix' ),
							formatNumber( num( cron.events ) )
						) }
					</span>
				</div>
			</div>
			{ queries.length ? (
				<BarList
					label={ __( 'Reference query timings', 'helix' ) }
					items={ queries.map( ( x ) => ( {
						key: x.key,
						label: x.label,
						value: num( x.ms ),
						display: formatDuration( x.ms ),
						tone: num( x.ms ) > 50 ? 'warning' : 'brand',
						hint: sprintf(
							/* translators: %s: rows */
							__( '%s rows', 'helix' ),
							formatNumber( num( x.rows ) )
						),
					} ) ) }
				/>
			) : null }
			{ tables.length ? (
				<p className="hlx-perf-note">
					<Icon name="database" size={ 14 } />
					<span>
						{ sprintf(
							/* translators: %s: list of tables with sizes */
							__( 'Heaviest tables: %s', 'helix' ),
							tables
								.map( ( t ) => `${ t.name } (${ t.size })` )
								.join( ', ' )
						) }
					</span>
				</p>
			) : null }
		</Card>
	);
}

export default function Performance() {
	const [ refresh, setRefresh ] = useState( 0 );
	const res = useLatestResults( [ M ], refresh );
	const scan = useAuditScan( {
		modules: [ M ],
		type: 'performance',
		label: __( 'Performance', 'helix' ),
		onDone: () => setRefresh( ( k ) => k + 1 ),
	} );
	const snap = res.snapshotFor[ M ];
	const frontend = res.get( M, 'frontend_response' );
	const frontendDown =
		frontend &&
		[ 'skip', 'error', 'fail' ].includes( frontend.status ) &&
		! res.data( M, 'frontend_response' ).page;

	return (
		<div className="hlx-page hlx-performance-page hlx-stack hlx-stack--lg">
			<PageHeader
				icon="gauge"
				eyebrow={ __( 'Performance', 'helix' ) }
				title={ __( 'Performance', 'helix' ) }
				description={ __(
					'Response times, page weight, caching, third parties and database load, measured from the server.',
					'helix'
				) }
				actions={ scan.button( 'hero' ) }
			/>

			<AuditNotice
				tone="brand"
				icon="gauge"
				title={ __(
					'Server-side measurement, not Lighthouse',
					'helix'
				) }
			>
				{ __(
					'These numbers come from the server requesting its own pages and timing PHP and database work. They are not a Lighthouse score or Core Web Vitals field data: real visitors also depend on their network, device, CDN and browser cache.',
					'helix'
				) }
			</AuditNotice>

			{ scan.panel }

			{ res.error ? (
				<ErrorState error={ res.error } onRetry={ res.refetch } />
			) : null }

			{ res.loading ? (
				<div className="hlx-grid hlx-grid--4">
					{ [ 0, 1, 2, 3 ].map( ( i ) => (
						<Card key={ i }>
							<Skeleton lines={ 3 } height={ 16 } />
						</Card>
					) ) }
				</div>
			) : null }

			{ ! res.loading && ! res.scanned ? (
				<NotScanned
					missingRoute={ res.missingRoute }
					title={ __( 'No performance scan yet', 'helix' ) }
					description={ __(
						'Run a performance scan to time the home page, count requests and check caching. It makes a few requests to the site itself.',
						'helix'
					) }
					action={ scan.button( 'primary' ) }
				/>
			) : null }

			{ res.scanned ? (
				<>
					{ snap ? (
						<div className="hlx-audit-meta">
							<span>
								<Icon name="history" size={ 14 } />
								{ __( 'Measured', 'helix' ) }{ ' ' }
								<RelativeTime
									date={
										snap.completed_at || snap.created_at
									}
								/>
							</span>
							{ snap.number ? (
								<span>
									<Icon name="file" size={ 14 } />
									{ snap.number }
								</span>
							) : null }
							{ res.data( M, 'frontend_response' ).page ? (
								<span>
									<Icon name="globe" size={ 14 } />
									{ shortUrl(
										res.data( M, 'frontend_response' ).page
											.url
									) || '/' }
								</span>
							) : null }
						</div>
					) : null }

					{ frontendDown ? (
						<div className="hlx-notice hlx-notice--warning">
							<Icon name="alert-triangle" size={ 16 } />
							<span>
								{ frontend.message ||
									__(
										'The home page could not be requested from the server.',
										'helix'
									) }
							</span>
						</div>
					) : null }

					<TimingCards res={ res } />

					<div className="hlx-grid hlx-grid--2">
						<RequestsPanel res={ res } />
						<CachePanel res={ res } />
					</div>

					<div className="hlx-grid hlx-grid--3 hlx-perf-row">
						<div className="hlx-span-2">
							<LargestAssets res={ res } />
						</div>
						<ImageFormats res={ res } />
					</div>

					<div className="hlx-grid hlx-grid--2">
						<AutoloadPanel res={ res } />
						<RenderBlocking res={ res } />
					</div>

					<div className="hlx-grid hlx-grid--2">
						<ThirdParty res={ res } />
						<ServerPanel res={ res } />
					</div>

					<Section
						title={ __( 'All performance checks', 'helix' ) }
						icon="list"
					>
						<Card>
							<details className="hlx-audit-all">
								<summary>
									<Icon name="chevron-down" size={ 16 } />
									<span>
										{ sprintf(
											/* translators: %s: number of checks */
											__(
												'Show the %s check results with limitations',
												'helix'
											),
											formatNumber(
												res.results( M ).length
											)
										) }
									</span>
								</summary>
								<CheckList results={ res.results( M ) } />
							</details>
						</Card>
					</Section>
				</>
			) : null }

			<Section
				title={ __( 'Performance issues', 'helix' ) }
				icon="bug"
				actions={
					<Button
						size="sm"
						variant="secondary"
						to="issues"
						params={ { cat: 'performance' } }
						iconRight="arrow-right"
					>
						{ __( 'Open in Issues', 'helix' ) }
					</Button>
				}
			>
				<Card padding="none">
					<IssueTable
						query={ { category: 'performance' } }
						initialSort={ { key: 'severity', order: 'desc' } }
						hideColumns={ [ 'category' ] }
						caption={ __( 'Performance issues', 'helix' ) }
						refreshKey={ refresh }
						emptyMessage={ __(
							'No performance issues recorded.',
							'helix'
						) }
					/>
				</Card>
			</Section>
		</div>
	);
}
