/**
 * Privacy tab: cookie scan (server loopback + in-browser iframe), cookie table with
 * categories, tracker scripts, consent records and export.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Button,
	Badge,
	Card,
	CardHeader,
	DataTable,
	StatCard,
	Grid,
	EmptyState,
	ErrorState,
	Callout,
	ProgressBar,
	Select,
	RelativeTime,
	Stack,
	CodeBlock,
	Tag,
	Section,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { setParams } from '../../app/router';
import { COOKIE_CATEGORY } from './labels';

function CategoryBadge( { cat } ) {
	const c = COOKIE_CATEGORY[ cat ] || COOKIE_CATEGORY.unknown;
	return (
		<Badge tone={ c.tone } size="sm">
			{ c.label }
		</Badge>
	);
}

function useJob( initial, onDone ) {
	const [ job, setJob ] = useState( null );
	const timer = useRef( null );
	const done = useRef( onDone );
	done.current = onDone;
	useEffect( () => () => window.clearTimeout( timer.current ), [] );
	const run = ( j ) => {
		setJob( j );
		if ( ! j || [ 'queued', 'running' ].indexOf( j.status ) === -1 ) {
			if ( j && done.current ) {
				done.current( j );
			}
			return;
		}
		timer.current = window.setTimeout( () => {
			request( '/jobs/' + encodeURIComponent( j.id ) + '/tick', { method: 'POST' } )
				.then( run )
				.catch( () => setJob( null ) );
		}, 400 );
	};
	useEffect( () => {
		if ( initial && ! job ) {
			run( initial );
		}
	}, [ initial ] ); // eslint-disable-line react-hooks/exhaustive-deps
	return [ job, run ];
}

/**
 * Loads each page in a hidden same-origin iframe, waits for scripts to settle, then reads
 * document.cookie and the third-party script/iframe sources.
 */
function browserScan( urls, onStep ) {
	const cookies = new Set();
	const scripts = new Set();
	const host = window.location.host;
	const one = ( url ) =>
		new Promise( ( resolve ) => {
			const f = document.createElement( 'iframe' );
			f.setAttribute( 'aria-hidden', 'true' );
			f.setAttribute( 'tabindex', '-1' );
			f.className = 'hlx-f-care__probe';
			let finished = false;
			const finish = () => {
				if ( finished ) {
					return;
				}
				finished = true;
				try {
					const d = f.contentDocument;
					( d.cookie || '' ).split( ';' ).forEach( ( c ) => {
						const n = c.split( '=' )[ 0 ].trim();
						if ( n ) {
							cookies.add( n );
						}
					} );
					d.querySelectorAll( 'script[src], iframe[src], iframe[data-helix-src]' ).forEach( ( n ) => {
						const src = n.getAttribute( 'src' ) || n.getAttribute( 'data-helix-src' ) || '';
						try {
							const u = new URL( src, url );
							if ( u.host !== host ) {
								scripts.add( u.href );
							}
						} catch ( e ) {}
					} );
				} catch ( e ) {}
				f.remove();
				resolve();
			};
			f.onload = () => window.setTimeout( finish, 3500 );
			window.setTimeout( finish, 15000 );
			f.src = url + ( url.indexOf( '?' ) > -1 ? '&' : '?' ) + 'hlx_cookie_probe=1';
			document.body.appendChild( f );
		} );
	let chain = Promise.resolve();
	urls.forEach( ( u, i ) => {
		chain = chain.then( () => {
			onStep( i + 1, urls.length );
			return one( u );
		} );
	} );
	return chain.then( () => ( { cookies: Array.from( cookies ), scripts: Array.from( scripts ) } ) );
}

function ConsentLog() {
	const shell = useShell();
	const [ page, setPage ] = useState( 1 );
	const [ choice, setChoice ] = useState( '' );
	const list = useApi( () => request( '/care/consents', { query: { page, per_page: 20, choice } } ), [ page, choice ] );
	const [ busy, setBusy ] = useState( false );
	const exportCsv = () => {
		setBusy( true );
		request( '/care/consents/export' )
			.then( ( r ) => {
				const blob = new window.Blob( [ r.csv ], { type: 'text/csv;charset=utf-8' } );
				const url = window.URL.createObjectURL( blob );
				const a = document.createElement( 'a' );
				a.href = url;
				a.download = r.filename;
				document.body.appendChild( a );
				a.click();
				a.remove();
				window.setTimeout( () => window.URL.revokeObjectURL( url ), 2000 );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	const CHOICES = {
		all: __( 'Accepted all', 'helix' ),
		necessary: __( 'Necessary only', 'helix' ),
		custom: __( 'Custom choice', 'helix' ),
		optout: __( 'Opted out', 'helix' ),
		optin: __( 'Acknowledged', 'helix' ),
	};
	return (
		<Card pad={ false }>
			<CardHeader
				title={ __( 'Consent records', 'helix' ) }
				subtitle={ __( 'Proof of each choice: time, choice, banner version, a hashed network id and the browser family. No IP addresses are stored.', 'helix' ) }
				actions={
					<Stack direction="row" gap={ 2 }>
						<Select label={ __( 'Choice', 'helix' ) } hideLabel value={ choice } onChange={ ( v ) => { setChoice( v ); setPage( 1 ); } } options={ [ { value: '', label: __( 'All choices', 'helix' ) } ].concat( Object.keys( CHOICES ).map( ( k ) => ( { value: k, label: CHOICES[ k ] } ) ) ) } />
						<Button variant="secondary" size="sm" icon="download" loading={ busy } onClick={ exportCsv }>
							{ __( 'Export CSV', 'helix' ) }
						</Button>
					</Stack>
				}
			/>
			<DataTable
				caption={ __( 'Consent records', 'helix' ) }
				density="compact"
				columns={ [
					{ key: 'time', label: __( 'Time', 'helix' ), render: ( r ) => <RelativeTime date={ r.created_at } /> },
					{ key: 'choice', label: __( 'Choice', 'helix' ), render: ( r ) => CHOICES[ r.choice ] || r.choice },
					{ key: 'cats', label: __( 'Allowed', 'helix' ), render: ( r ) => ( r.categories.length ? r.categories.map( ( c ) => <CategoryBadge key={ c } cat={ c } /> ) : <span className="hlx-f-care__muted">{ __( 'Necessary only', 'helix' ) }</span> ) },
					{ key: 'version', label: __( 'Banner', 'helix' ), numeric: true, render: ( r ) => 'v' + r.banner_version },
					{ key: 'id', label: __( 'Consent id', 'helix' ), render: ( r ) => <code>{ r.consent_id.slice( 0, 12 ) }</code> },
					{ key: 'ua', label: __( 'Browser', 'helix' ), render: ( r ) => r.ua_family + ( r.gpc ? ' · GPC' : '' ) },
				] }
				rows={ list.data ? list.data.items : [] }
				rowKey={ ( r ) => r.id }
				loading={ list.loading && ! list.data }
				page={ page }
				perPage={ 20 }
				total={ list.data ? list.data.total : 0 }
				onPage={ setPage }
				empty={ <EmptyState compact title={ __( 'No consent records yet', 'helix' ) } description={ __( 'Records appear here once the banner is on and visitors make a choice.', 'helix' ) } /> }
			/>
		</Card>
	);
}

export default function PrivacyTab() {
	const shell = useShell();
	const p = useApi( () => request( '/care/privacy' ), [] );
	const [ browser, setBrowser ] = useState( null );
	const [ job, runJob ] = useJob( p.data ? p.data.job : null, ( j ) => {
		p.refetch();
		shell.bus.emit( 'refresh:/rating' );
		if ( j.status === 'done' ) {
			shell.toast.success( __( 'Cookie scan finished.', 'helix' ) );
		} else if ( j.status === 'failed' ) {
			shell.toast.error( j.message || __( 'Cookie scan failed.', 'helix' ) );
		}
	} );
	const running = job && [ 'queued', 'running' ].indexOf( job.status ) > -1;

	if ( p.error && ! p.data ) {
		return <ErrorState error={ p.error } onRetry={ p.refetch } />;
	}
	const d = p.data;
	const start = () =>
		request( '/care/cookies/scan', { method: 'POST' } )
			.then( ( r ) => runJob( r.job ) )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	const scanBrowser = () => {
		const urls = ( d.scan_urls || [] ).slice( 0, 6 );
		setBrowser( { step: 0, total: urls.length } );
		browserScan( urls, ( step, total ) => setBrowser( { step, total } ) )
			.then( ( r ) => request( '/care/cookies/browser', { method: 'POST', data: { ...r, pages: urls } } ) )
			.then( ( next ) => {
				p.setData( next );
				shell.toast.success( __( 'Browser scan saved.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBrowser( null ) );
	};
	const override = ( row, category ) =>
		request( '/care/cookies/override', { method: 'POST', data: { name: row.name, category, provider: row.provider, purpose: row.purpose, duration: row.duration } } )
			.then( ( next ) => p.setData( next ) )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );

	const cookies = d ? d.cookies : [];
	const counts = { necessary: 0, preferences: 0, statistics: 0, marketing: 0, unknown: 0 };
	cookies.forEach( ( c ) => {
		counts[ c.category ] = ( counts[ c.category ] || 0 ) + 1;
	} );
	const scanned = d && d.scan && d.scan.finished_at;

	return (
		<div className="hlx-f-care__tab">
			{ d && d.host.wpcom ? (
				<Callout tone="info" title={ __( 'On WordPress.com', 'helix' ) }>
					{ __( 'WordPress.com does not block cookies for you. Jetpack offers a simple Cookie Consent block, but it does not hold back scripts or keep consent records. Helix does both; hard-coded tag rewriting stays off here because pages are served from the WordPress.com edge cache.', 'helix' ) }
				</Callout>
			) : null }
			{ d && ! d.policy.published ? (
				<Callout tone="warning" title={ __( 'No published privacy policy', 'helix' ) } action={ <Button size="sm" variant="secondary" href={ d.policy.edit }>{ __( 'Set up privacy policy', 'helix' ) }</Button> }>
					{ __( 'Choose or publish a privacy policy page in Settings > Privacy. The banner links to it.', 'helix' ) }
				</Callout>
			) : null }
			{ d && d.pre_consent.length ? (
				<Callout tone="danger" title={ __( 'Tracking cookies are set before consent', 'helix' ) }>
					{ d.pre_consent.join( ', ' ) }
				</Callout>
			) : null }
			<Grid min={ 170 } gap={ 3 }>
				<StatCard label={ __( 'Cookies found', 'helix' ) } value={ cookies.length } icon="database" loading={ ! d } hint={ scanned ? undefined : __( 'Not scanned yet', 'helix' ) } />
				<StatCard label={ __( 'Statistics and marketing', 'helix' ) } value={ counts.statistics + counts.marketing } icon="target" tone={ counts.statistics + counts.marketing ? 'warning' : 'neutral' } loading={ ! d } />
				<StatCard label={ __( 'Not yet classified', 'helix' ) } value={ counts.unknown } icon="help-circle" loading={ ! d } />
				<StatCard label={ __( 'Consent choices (30 days)', 'helix' ) } value={ d && d.consent ? d.consent.total : 0 } icon="check-circle" loading={ ! d } hint={ d && d.settings.banner_enabled ? __( 'Banner is on', 'helix' ) : __( 'Banner is off', 'helix' ) } />
			</Grid>
			<Card>
				<CardHeader
					title={ __( 'Cookie scan', 'helix' ) }
					subtitle={
						scanned
							? sprintf( /* translators: %d: pages */ _n( 'Checked %d page as a first-time visitor.', 'Checked %d pages as a first-time visitor.', d.scan.pages.length, 'helix' ), d.scan.pages.length )
							: __( 'Fetches up to 15 of your pages as a new visitor would (no cookies sent) and records what each page sets.', 'helix' )
					}
					actions={
						<Stack direction="row" gap={ 2 } wrap>
							<Button variant="secondary" icon="monitor" loading={ !! browser } disabled={ ! d || running } onClick={ scanBrowser }>
								{ __( 'Scan in this browser', 'helix' ) }
							</Button>
							<Button variant="primary" icon="play" loading={ running } disabled={ ! d || !! browser } onClick={ start }>
								{ scanned ? __( 'Scan again', 'helix' ) : __( 'Scan cookies', 'helix' ) }
							</Button>
						</Stack>
					}
				/>
				{ running ? <ProgressBar value={ job.progress || 0 } max={ job.total || 1 } label={ job.message || __( 'Scanning…', 'helix' ) } /> : null }
				{ browser ? <ProgressBar value={ browser.step } max={ browser.total || 1 } label={ sprintf( /* translators: 1: page, 2: total */ __( 'Loading page %1$d of %2$d in a hidden frame…', 'helix' ), browser.step, browser.total ) } /> : null }
				{ scanned ? (
					<p className="hlx-f-care__muted">
						{ __( 'Server scan', 'helix' ) } <RelativeTime date={ d.scan.finished_at } />
						{ d.scan.browser && d.scan.browser.at ? (
							<>
								{ ' · ' }
								{ __( 'Browser scan', 'helix' ) } <RelativeTime date={ d.scan.browser.at } />
							</>
						) : null }
						{ ' · ' }
						{ sprintf( /* translators: %d: entries */ __( 'Matched against %d known cookies and trackers', 'helix' ), d.db_size ) }
					</p>
				) : null }
				<p className="hlx-f-care__muted">
					{ __( 'The browser scan opens your pages in a hidden frame in this tab to catch cookies set by JavaScript. Your own sign-in cookies are left out. If you already accepted cookies on this site, the browser scan shows the after-consent state.', 'helix' ) }
				</p>
			</Card>
			<Card pad={ false }>
				<CardHeader title={ __( 'Cookies', 'helix' ) } subtitle={ __( 'Categories decide what the banner holds back. Change any that look wrong; the cookie table on your privacy policy updates straight away.', 'helix' ) } />
				<DataTable
					caption={ __( 'Cookies found on the site', 'helix' ) }
					columns={ [
						{ key: 'name', label: __( 'Cookie', 'helix' ), primary: true, render: ( r ) => <code>{ r.name }</code> },
						{ key: 'provider', label: __( 'Provider', 'helix' ), render: ( r ) => r.provider || <span className="hlx-f-care__muted">{ __( 'Unknown', 'helix' ) }</span> },
						{
							key: 'category',
							label: __( 'Category', 'helix' ),
							render: ( r ) => (
								<Select
									label={ sprintf( /* translators: %s: cookie */ __( 'Category for %s', 'helix' ), r.name ) }
									hideLabel
									value={ r.category }
									onChange={ ( v ) => v !== 'unknown' && override( r, v ) }
									options={ Object.keys( COOKIE_CATEGORY ).filter( ( k ) => k !== 'unknown' || r.category === 'unknown' ).map( ( k ) => ( { value: k, label: COOKIE_CATEGORY[ k ].label } ) ) }
								/>
							),
						},
						{ key: 'purpose', label: __( 'Purpose', 'helix' ), render: ( r ) => r.purpose || '—' },
						{ key: 'duration', label: __( 'Duration', 'helix' ), render: ( r ) => r.duration || '—' },
						{ key: 'source', label: __( 'Seen by', 'helix' ), render: ( r ) => ( { server: __( 'Server', 'helix' ), browser: __( 'Browser', 'helix' ), both: __( 'Both', 'helix' ) }[ r.source ] || r.source ) },
					] }
					rows={ cookies }
					rowKey={ ( r ) => r.name }
					loading={ ! d }
					perPage={ 25 }
					empty={
						<EmptyState
							illustration="database"
							title={ scanned ? __( 'No cookies found', 'helix' ) : __( 'No scan yet', 'helix' ) }
							description={ scanned ? __( 'A first-time visitor gets no cookies at all. Run the browser scan too, to catch cookies set by JavaScript.', 'helix' ) : __( 'Run a cookie scan to list every cookie, its provider and its purpose.', 'helix' ) }
							action={ <Button variant="primary" icon="play" onClick={ start } disabled={ running }>{ __( 'Scan cookies', 'helix' ) }</Button> }
						/>
					}
				/>
			</Card>
			{ d && d.scan && d.scan.scripts && d.scan.scripts.length ? (
				<Card>
					<CardHeader title={ __( 'Tracker scripts and embeds', 'helix' ) } subtitle={ __( 'Known third-party tags found in your pages. "Held back" means they wait for consent.', 'helix' ) } />
					<ul className="hlx-f-care__trackers">
						{ d.scan.scripts.map( ( s ) => (
							<li key={ s.provider + s.kind }>
								<strong>{ s.provider }</strong>
								<CategoryBadge cat={ s.category } />
								{ s.category === 'necessary' ? null : s.blocked ? <Tag tone="success" icon="lock">{ __( 'Held back', 'helix' ) }</Tag> : <Tag tone="warning" icon="unlock">{ __( 'Loads straight away', 'helix' ) }</Tag> }
								<span className="hlx-f-care__muted">{ ( s.pages || [] ).join( ', ' ) }</span>
							</li>
						) ) }
					</ul>
				</Card>
			) : null }
			<Section title={ __( 'Privacy policy', 'helix' ) } description={ __( 'Paste these into your privacy policy (a Shortcode block works).', 'helix' ) }>
				<Grid min={ 260 } gap={ 3 }>
					<CodeBlock code="[helix_cookie_table]" language="text" label={ __( 'Cookie table', 'helix' ) } />
					<CodeBlock code='[helix_cookie_settings label="Cookie settings"]' language="text" label={ __( 'Re-open the banner', 'helix' ) } />
				</Grid>
				<p className="hlx-f-care__muted">
					{ __( 'Any link to #helix-consent also re-opens the banner, so a footer menu item works too.', 'helix' ) }{ ' ' }
					<Button variant="ghost" size="sm" onClick={ () => setParams( { tab: 'settings' } ) }>
						{ __( 'Banner settings', 'helix' ) }
					</Button>
				</p>
			</Section>
			<ConsentLog />
		</div>
	);
}
