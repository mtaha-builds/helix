/**
 * Search Console tab: setup guide, OAuth connect, property picker, totals,
 * top / winners / losers / low-CTR tables, sitemaps and URL inspection.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Card, CardHeader, Button, Input, Callout, CodeBlock, CopyButton, StatCard, Grid, SegmentedControl, DataTable,
	EmptyState, ErrorState, Badge, Stack, ProgressBar, RelativeTime, Select, Menu, KeyValue, Skeleton,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { useJob, fmtInt, fmtPct, fmtPos, delta, displayUrl } from './util';

function Setup( { gsc, onSaved } ) {
	const shell = useShell();
	const [ id, setId ] = useState( '' );
	const [ secret, setSecret ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const save = () => {
		setBusy( true );
		request( '/seo-suite/gsc/client', { method: 'POST', data: { client_id: id.trim(), client_secret: secret.trim() } } )
			.then( ( next ) => {
				setSecret( '' );
				shell.toast.success( __( 'OAuth client saved. The secret is stored encrypted.', 'helix' ) );
				onSaved( next );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Card className="hlx-f-seo-suite__setup">
			<CardHeader title={ __( 'Connect Google Search Console', 'helix' ) } subtitle={ __( 'About 10 minutes, once. You use your own Google Cloud OAuth client, so no data passes through anyone else.', 'helix' ) } icon="key" />
			<ol className="hlx-f-seo-suite__steps">
				<li>{ __( 'Open Google Cloud Console (console.cloud.google.com) and create or select a project.', 'helix' ) }</li>
				<li>{ __( 'APIs & Services › Library: search for "Google Search Console API" and choose Enable.', 'helix' ) }</li>
				<li>{ __( 'APIs & Services › OAuth consent screen: choose External (or Internal on Google Workspace), fill in the app name and your email, add the scope …/auth/webmasters.readonly, and add your Google account as a test user.', 'helix' ) }</li>
				<li>{ __( 'APIs & Services › Credentials › Create credentials › OAuth client ID. Application type: Web application.', 'helix' ) }</li>
				<li>
					{ __( 'Under "Authorised redirect URIs" add exactly this address:', 'helix' ) }
					<div className="hlx-f-seo-suite__uri">
						<code>{ gsc.redirect_uri }</code>
						<CopyButton text={ gsc.redirect_uri } label={ __( 'Copy redirect URI', 'helix' ) } />
					</div>
				</li>
				<li>{ __( 'Create, then paste the client ID and client secret below.', 'helix' ) }</li>
			</ol>
			{ ! gsc.crypto ? (
				<Callout tone="danger" title={ __( 'Secrets cannot be stored safely on this server', 'helix' ) }>{ __( 'Neither libsodium nor OpenSSL is available. Ask your host to enable one of them.', 'helix' ) }</Callout>
			) : null }
			<div className="hlx-f-seo-suite__form">
				<Input label={ __( 'Client ID', 'helix' ) } value={ id } onChange={ setId } help={ gsc.client_id_hint ? sprintf( /* translators: %s: masked id */ __( 'Saved: %s', 'helix' ), gsc.client_id_hint ) : __( 'Ends in .apps.googleusercontent.com', 'helix' ) } />
				<Input label={ __( 'Client secret', 'helix' ) } type="password" value={ secret } onChange={ setSecret } help={ gsc.has_client ? __( 'Leave empty to keep the saved secret.', 'helix' ) : __( 'Stored encrypted with your site keys; never shown again or included in exports.', 'helix' ) } />
			</div>
			<Stack direction="row" gap={ 2 } justify="flex-end">
				<Button variant="primary" loading={ busy } disabled={ busy || ! id.trim() || ! gsc.crypto } onClick={ save }>{ __( 'Save client', 'helix' ) }</Button>
			</Stack>
		</Card>
	);
}

function Connect( { gsc, onChange } ) {
	const shell = useShell();
	const [ busy, setBusy ] = useState( false );
	const go = () => {
		setBusy( true );
		request( '/seo-suite/gsc/connect', { method: 'POST' } )
			.then( ( r ) => {
				window.location.href = r.url;
			} )
			.catch( ( e ) => {
				shell.toast.error( errorMessage( e ) );
				setBusy( false );
			} );
	};
	const forget = () =>
		request( '/seo-suite/gsc/forget', { method: 'POST' } ).then( onChange ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	return (
		<Card>
			<CardHeader title={ __( 'Client saved — connect your Google account', 'helix' ) } subtitle={ gsc.client_id_hint } icon="log-in" />
			<p className="hlx-f-seo-suite__muted">{ __( 'Google will ask you to allow read-only access to Search Console. Helix can read reports but cannot change anything in your Google account.', 'helix' ) }</p>
			{ gsc.last_error ? <Callout tone="danger" title={ __( 'Last attempt failed', 'helix' ) }>{ gsc.last_error }</Callout> : null }
			<Stack direction="row" gap={ 2 } justify="flex-end">
				<Button variant="ghost" onClick={ forget }>{ __( 'Use a different client', 'helix' ) }</Button>
				<Button variant="primary" icon="external" loading={ busy } onClick={ go }>{ __( 'Connect with Google', 'helix' ) }</Button>
			</Stack>
		</Card>
	);
}

function PropertyPicker( { onChange } ) {
	const shell = useShell();
	const sites = useApi( () => request( '/seo-suite/gsc/sites' ), [] );
	const [ value, setValue ] = useState( '' );
	if ( sites.error ) {
		return <ErrorState error={ sites.error } onRetry={ sites.refetch } />;
	}
	if ( ! sites.data ) {
		return <Card><Skeleton lines={ 3 } /></Card>;
	}
	const items = sites.data.items || [];
	const current = value || sites.data.suggest || ( items[ 0 ] && items[ 0 ].url ) || '';
	const save = () =>
		request( '/seo-suite/gsc/property', { method: 'POST', data: { property: current } } )
			.then( ( next ) => {
				shell.toast.success( __( 'Property saved. Run the first sync to load data.', 'helix' ) );
				onChange( next );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	return (
		<Card>
			<CardHeader title={ __( 'Choose the Search Console property', 'helix' ) } icon="globe" />
			{ items.length ? (
				<Stack gap={ 3 }>
					<Select label={ __( 'Property', 'helix' ) } value={ current } onChange={ setValue } options={ items.map( ( s ) => ( { value: s.url, label: s.url + ' (' + s.permission.replace( 'site', '' ) + ')' } ) ) } />
					<Stack direction="row" justify="flex-end"><Button variant="primary" onClick={ save } disabled={ ! current }>{ __( 'Use this property', 'helix' ) }</Button></Stack>
				</Stack>
			) : (
				<EmptyState compact title={ __( 'No properties in this Google account', 'helix' ) } description={ __( 'Add and verify the site in Search Console first, or connect the Google account that owns it.', 'helix' ) } action={ <Button href="https://search.google.com/search-console" variant="secondary" icon="external">{ __( 'Open Search Console', 'helix' ) }</Button> } />
			) }
		</Card>
	);
}

const VIEWS = [
	{ value: 'top', label: __( 'Top', 'helix' ) },
	{ value: 'winners', label: __( 'Winners', 'helix' ) },
	{ value: 'losers', label: __( 'Losers', 'helix' ) },
	{ value: 'low_ctr', label: __( 'Low CTR', 'helix' ) },
];

function Report( { days, lastSync } ) {
	const [ dim, setDim ] = useState( 'query' );
	const [ view, setView ] = useState( 'top' );
	const report = useApi( () => request( '/seo-suite/gsc/report', { query: { days, dim, view, limit: 200 } } ), [ days, dim, view, lastSync ] );
	const rows = ( report.data && report.data.items ) || [];
	const isPage = dim === 'page';
	const columns = [
		{ key: 'item', label: isPage ? __( 'Page', 'helix' ) : __( 'Query', 'helix' ), primary: true, sortable: true, render: ( r ) => ( isPage ? <a href={ r.item } target="_blank" rel="noreferrer" title={ r.item }>{ displayUrl( r.item ) }</a> : r.item ) },
		{ key: 'clicks', label: __( 'Clicks', 'helix' ), numeric: true, sortable: true, render: ( r ) => {
			const d = delta( r.clicks, r.prev_clicks );
			return <span className="hlx-f-seo-suite__num">{ fmtInt( r.clicks ) }{ d.text ? <Badge size="sm" tone={ d.tone }>{ d.text }</Badge> : null }</span>;
		} },
		{ key: 'impressions', label: __( 'Impressions', 'helix' ), numeric: true, sortable: true, render: ( r ) => fmtInt( r.impressions ) },
		{ key: 'ctr', label: __( 'CTR', 'helix' ), numeric: true, sortable: true, render: ( r ) => fmtPct( r.ctr ) },
		{ key: 'position', label: __( 'Avg. position', 'helix' ), numeric: true, sortable: true, render: ( r ) => {
			const d = delta( r.position, r.prev_position, true );
			return <span className="hlx-f-seo-suite__num">{ fmtPos( r.position ) }{ d.text ? <Badge size="sm" tone={ d.tone }>{ d.text }</Badge> : null }</span>;
		} },
	];
	const hint = {
		top: __( 'Most clicks first.', 'helix' ),
		winners: sprintf( /* translators: %d: days */ __( 'Biggest gain in clicks compared with the %d days before.', 'helix' ), days ),
		losers: sprintf( /* translators: %d: days */ __( 'Biggest loss in clicks compared with the %d days before.', 'helix' ), days ),
		low_ctr: __( 'At least 100 impressions, average position 15 or better, and under 2% clicked. A better title and description often helps.', 'helix' ),
	}[ view ];
	return (
		<Card>
			<CardHeader
				title={ isPage ? __( 'Pages', 'helix' ) : __( 'Queries', 'helix' ) }
				subtitle={ hint }
				actions={
					<Stack direction="row" gap={ 2 } wrap>
						<SegmentedControl size="sm" label={ __( 'Group by', 'helix' ) } value={ dim } onChange={ setDim } options={ [ { value: 'query', label: __( 'Queries', 'helix' ) }, { value: 'page', label: __( 'Pages', 'helix' ) } ] } />
						<SegmentedControl size="sm" label={ __( 'View', 'helix' ) } value={ view } onChange={ setView } options={ VIEWS } />
					</Stack>
				}
			/>
			{ report.error ? <ErrorState error={ report.error } onRetry={ report.refetch } /> : (
				<DataTable
					caption={ __( 'Search Console performance', 'helix' ) }
					columns={ columns }
					rows={ rows }
					rowKey={ ( r ) => r.item }
					loading={ report.loading && ! report.data }
					defaultSort={ { key: view === 'low_ctr' ? 'impressions' : 'clicks', order: 'desc' } }
					perPage={ 25 }
					maxHeight={ 560 }
					empty={ <EmptyState compact title={ __( 'Nothing to show here yet', 'helix' ) } description={ lastSync ? __( 'No rows match this view for the selected period.', 'helix' ) : __( 'Run a sync to load Search Console data.', 'helix' ) } /> }
				/>
			) }
		</Card>
	);
}

function Sitemaps() {
	const maps = useApi( () => request( '/seo-suite/gsc/sitemaps' ), [] );
	const rows = ( maps.data && maps.data.items ) || [];
	return (
		<Card>
			<CardHeader title={ __( 'Sitemaps', 'helix' ) } subtitle={ __( 'As reported by Search Console (refreshed hourly).', 'helix' ) } icon="sitemap" />
			{ maps.error ? <ErrorState error={ maps.error } onRetry={ maps.refetch } /> : (
				<DataTable
					caption={ __( 'Submitted sitemaps', 'helix' ) }
					density="compact"
					loading={ maps.loading && ! maps.data }
					rows={ rows }
					rowKey={ ( r ) => r.path }
					columns={ [
						{ key: 'path', label: __( 'Sitemap', 'helix' ), primary: true, render: ( r ) => displayUrl( r.path ) },
						{ key: 'status', label: __( 'Status', 'helix' ), render: ( r ) => ( r.errors ? <Badge tone="danger" icon="x-circle" size="sm">{ sprintf( /* translators: %d: errors */ __( '%d errors', 'helix' ), r.errors ) }</Badge> : r.pending ? <Badge tone="info" size="sm">{ __( 'Pending', 'helix' ) }</Badge> : r.warnings ? <Badge tone="warning" size="sm">{ sprintf( /* translators: %d: warnings */ __( '%d warnings', 'helix' ), r.warnings ) }</Badge> : <Badge tone="success" icon="check-circle" size="sm">{ __( 'Success', 'helix' ) }</Badge> ) },
						{ key: 'submitted', label: __( 'URLs submitted', 'helix' ), numeric: true, render: ( r ) => fmtInt( r.submitted ) },
						{ key: 'last_downloaded', label: __( 'Last read', 'helix' ), render: ( r ) => ( r.last_downloaded ? <RelativeTime date={ r.last_downloaded } /> : '—' ) },
					] }
					empty={ <EmptyState compact title={ __( 'No sitemaps submitted', 'helix' ) } description={ __( 'Submit your sitemap (WordPress serves one at /wp-sitemap.xml) in Search Console › Sitemaps.', 'helix' ) } /> }
				/>
			) }
		</Card>
	);
}

function Inspect() {
	const shell = useShell();
	const [ url, setUrl ] = useState( ( window.helixData && window.helixData.siteUrl ) || '' );
	const [ busy, setBusy ] = useState( false );
	const [ res, setRes ] = useState( null );
	const run = () => {
		setBusy( true );
		request( '/seo-suite/gsc/inspect', { method: 'POST', data: { url } } )
			.then( setRes )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	const tone = res && res.verdict === 'PASS' ? 'success' : res && res.verdict === 'FAIL' ? 'danger' : 'warning';
	return (
		<Card>
			<CardHeader title={ __( 'Inspect a URL', 'helix' ) } subtitle={ __( 'Google\'s index status for one page. Counts against a daily quota of 2,000 inspections.', 'helix' ) } icon="file-search" />
			<form className="hlx-f-seo-suite__inline" onSubmit={ ( e ) => { e.preventDefault(); run(); } }>
				<Input label={ __( 'Page address', 'helix' ) } hideLabel value={ url } onChange={ setUrl } type="url" />
				<Button type="submit" variant="secondary" loading={ busy } disabled={ busy || ! url }>{ __( 'Inspect', 'helix' ) }</Button>
			</form>
			{ res ? (
				<div className="hlx-f-seo-suite__inspect" aria-live="polite">
					<Badge tone={ tone } size="md">{ res.coverage || res.verdict || __( 'Unknown', 'helix' ) }</Badge>
					<KeyValue items={ [
						{ label: __( 'Indexing allowed', 'helix' ), value: res.indexing || '—' },
						{ label: __( 'Page fetch', 'helix' ), value: res.fetch || '—' },
						{ label: __( 'robots.txt', 'helix' ), value: res.robots || '—' },
						{ label: __( 'Last crawl', 'helix' ), value: res.last_crawl ? <RelativeTime date={ res.last_crawl } /> : '—' },
						{ label: __( 'Crawled as', 'helix' ), value: res.crawled_as || '—' },
						{ label: __( 'Your canonical', 'helix' ), value: res.user_canonical || '—' },
						{ label: __( 'Google\'s canonical', 'helix' ), value: res.google_canonical || '—' },
						{ label: __( 'Rich results', 'helix' ), value: res.rich_results || '—' },
					] } />
					{ res.link ? <Button href={ res.link } variant="ghost" icon="external" size="sm">{ __( 'Open in Search Console', 'helix' ) }</Button> : null }
				</div>
			) : null }
		</Card>
	);
}

export default function SearchConsole( { summary, refreshSummary } ) {
	const shell = useShell();
	const [ days, setDays ] = useState( '28' );
	const { job, running, track } = useJob( summary.job, ( done ) => {
		refreshSummary();
		if ( done.status === 'done' ) {
			shell.toast.success( done.message || __( 'Search Console data updated.', 'helix' ) );
		} else {
			shell.toast.error( done.message || __( 'Sync failed.', 'helix' ) );
		}
	} );
	const gsc = summary.gsc;

	if ( ! gsc.has_client ) {
		return <Setup gsc={ gsc } onSaved={ refreshSummary } />;
	}
	if ( ! gsc.connected ) {
		return <Connect gsc={ gsc } onChange={ refreshSummary } />;
	}
	if ( ! gsc.property ) {
		return <PropertyPicker onChange={ refreshSummary } />;
	}

	const sync = () =>
		request( '/seo-suite/gsc/sync', { method: 'POST' } )
			.then( ( r ) => track( r.job ) )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	const disconnect = async () => {
		if ( await shell.confirm( { title: __( 'Disconnect Search Console?', 'helix' ), message: __( 'Helix revokes its access at Google and forgets the token. Stored reports and keyword history stay until you delete Helix data.', 'helix' ), confirmLabel: __( 'Disconnect', 'helix' ), danger: true } ) ) {
			request( '/seo-suite/gsc/disconnect', { method: 'POST' } ).then( refreshSummary );
		}
	};
	const t = summary.totals[ days ] || {};
	const cd = delta( t.clicks, t.prev_clicks );
	const id = delta( t.impressions, t.prev_impressions );

	return (
		<div className="hlx-f-seo-suite__stack">
			<div className="hlx-f-seo-suite__toolbar">
				<div className="hlx-f-seo-suite__muted">
					{ gsc.property } ·{ ' ' }
					{ gsc.last_sync ? <>{ __( 'updated', 'helix' ) } <RelativeTime date={ gsc.last_sync } /></> : __( 'not synced yet', 'helix' ) }
				</div>
				<Stack direction="row" gap={ 2 } wrap>
					<SegmentedControl size="sm" label={ __( 'Period', 'helix' ) } value={ days } onChange={ setDays } options={ [ { value: '7', label: __( '7 days', 'helix' ) }, { value: '28', label: __( '28 days', 'helix' ) }, { value: '90', label: __( '90 days', 'helix' ) } ] } />
					<Button variant="primary" icon="refresh" loading={ running } disabled={ running } onClick={ sync }>{ __( 'Sync now', 'helix' ) }</Button>
					<Menu label={ __( 'More Search Console actions', 'helix' ) } items={ [ { id: 'prop', label: __( 'Change property', 'helix' ), icon: 'globe', onSelect: () => request( '/seo-suite/gsc/property', { method: 'POST', data: { property: '-' } } ).then( refreshSummary ) }, { separator: true }, { id: 'dc', label: __( 'Disconnect', 'helix' ), icon: 'power', danger: true, onSelect: disconnect } ] } />
				</Stack>
			</div>
			{ running && job ? <ProgressBar value={ job.progress || 0 } max={ job.total || 1 } label={ job.message || __( 'Syncing…', 'helix' ) } /> : null }
			{ gsc.last_error ? <Callout tone="danger" title={ __( 'The last sync failed', 'helix' ) }>{ gsc.last_error }</Callout> : null }
			<Grid min={ 180 } gap={ 3 }>
				<StatCard label={ __( 'Clicks', 'helix' ) } value={ fmtInt( t.clicks ) } icon="arrow-right" hint={ cd.text ? sprintf( /* translators: %s: change */ __( '%s vs previous period', 'helix' ), cd.text ) : null } tone={ cd.tone === 'danger' ? 'danger' : undefined } />
				<StatCard label={ __( 'Impressions', 'helix' ) } value={ fmtInt( t.impressions ) } icon="eye" hint={ id.text ? sprintf( /* translators: %s: change */ __( '%s vs previous period', 'helix' ), id.text ) : null } />
				<StatCard label={ __( 'Average CTR', 'helix' ) } value={ fmtPct( t.ctr ) } icon="target" />
				<StatCard label={ __( 'Average position', 'helix' ) } value={ fmtPos( t.position ) } icon="bar-chart" hint={ __( 'Weighted by impressions', 'helix' ) } />
			</Grid>
			{ t.capped ? <p className="hlx-f-seo-suite__muted">{ __( 'Totals are estimated from the top 1,000 pages Search Console returns.', 'helix' ) }</p> : null }
			<Report days={ Number( days ) } lastSync={ gsc.last_sync } />
			<div className="hlx-f-seo-suite__two">
				<Sitemaps />
				<Inspect />
			</div>
			<p className="hlx-f-seo-suite__muted">{ __( 'Data comes straight from Google to this server with read-only access. It is about three days behind, like Search Console itself.', 'helix' ) }</p>
		</div>
	);
}
