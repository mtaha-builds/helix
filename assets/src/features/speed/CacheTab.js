/**
 * Page cache: switch, lifetime, exclusions, preload and the optional drop-in.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	Select,
	Textarea,
	Toggle,
	StatCard,
	Grid,
	Callout,
	CodeBlock,
	Badge,
	Stack,
	RelativeTime,
} from '../../components';
import { request, errorMessage, formatBytes, formatNumber } from '../../app';
import { useSpeed, Option, useJob, JobCard } from './parts';

function DropIn() {
	const { summary, refresh, shell } = useSpeed();
	const d = summary.cache.dropin;
	const [ busy, setBusy ] = useState( false );

	const act = ( action ) => {
		setBusy( true );
		request( '/speed/cache/dropin', { method: 'POST', data: { action } } )
			.then( () => {
				shell.toast.success( action === 'install' ? __( 'Drop-in installed.', 'helix' ) : __( 'Drop-in removed.', 'helix' ) );
				return refresh();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};

	let state;
	if ( d.state === 'ours' ) {
		state = d.wp_cache ? (
			<Badge tone="success" icon="check-circle">
				{ __( 'Installed and active', 'helix' ) }
			</Badge>
		) : (
			<Badge tone="warning" icon="alert-triangle">
				{ __( 'Installed, waiting for WP_CACHE', 'helix' ) }
			</Badge>
		);
	} else if ( d.state === 'other' ) {
		state = <Badge tone="neutral">{ __( 'Another plugin\'s drop-in', 'helix' ) }</Badge>;
	} else {
		state = <Badge tone="neutral">{ __( 'Not installed', 'helix' ) }</Badge>;
	}

	return (
		<Card>
			<CardHeader
				title={ __( 'Faster serving (optional)', 'helix' ) }
				subtitle={ __( 'Without the drop-in, Helix serves cached pages as soon as plugins load, which is already fast. The drop-in (wp-content/advanced-cache.php) serves them even earlier, before WordPress loads.', 'helix' ) }
				level={ 3 }
				actions={ state }
			/>
			{ d.reason && d.state !== 'ours' ? <p className="hlx-f-speed__muted">{ d.reason }</p> : null }
			{ d.state === 'ours' && ! d.wp_cache ? (
				<Callout tone="warning" title={ __( 'One manual step left', 'helix' ) }>
					<p className="hlx-f-speed__callout-text">
						{ __( 'WordPress only loads the drop-in when WP_CACHE is on. Helix never edits wp-config.php, so add this line yourself, above the line that says “That\'s all, stop editing!”.', 'helix' ) }
					</p>
					<CodeBlock code={ d.snippet } language="php" label="wp-config.php" />
				</Callout>
			) : null }
			<Stack direction="row" gap={ 2 }>
				{ d.state === 'ours' ? (
					<Button variant="secondary" icon="trash" loading={ busy } disabled={ busy } onClick={ () => act( 'remove' ) }>
						{ __( 'Remove drop-in', 'helix' ) }
					</Button>
				) : (
					<Button variant="secondary" icon="download" loading={ busy } disabled={ busy || ! d.can_install } onClick={ () => act( 'install' ) }>
						{ __( 'Install drop-in', 'helix' ) }
					</Button>
				) }
			</Stack>
		</Card>
	);
}

export default function CacheTab() {
	const { summary, draft, set, refresh, purge, shell } = useSpeed();
	const cache = summary.cache;
	const blocked = summary.blocked || {};
	const runner = useJob( summary.jobs.preload, ( job ) => {
		refresh();
		if ( job && job.status === 'done' ) {
			shell.toast.success( job.message || __( 'Preload finished.', 'helix' ) );
		}
	} );

	const preload = () =>
		request( '/speed/cache/preload', { method: 'POST' } )
			.then( runner.track )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );

	const stats = cache.stats || {};

	return (
		<div className="hlx-f-speed__tab">
			<Card>
				<CardHeader
					title={ __( 'Page cache', 'helix' ) }
					subtitle={ __( 'Saves the finished HTML of each page and serves it to the next visitor without running PHP or database queries.', 'helix' ) }
					level={ 3 }
				/>
				<Option
					k="cache_enabled"
					label={ __( 'Page cache', 'helix' ) }
					help={ __( 'Only for visitors who are not logged in, on GET requests without a query string (tracking tags such as utm_source are ignored). Never cached: logged-in users, carts and checkouts, comment authors, password-protected posts, searches, 404 pages and responses that set a cookie. Stored in wp-content/cache/helix/. Unlike the other options, the cache has no preview: it serves visitors as soon as you save, and switching it off deletes every cached page.', 'helix' ) }
				/>
				{ ! blocked.cache_enabled && ! cache.writable ? (
					<Callout tone="warning" title={ __( 'The cache folder is not writable', 'helix' ) }>
						{ __( 'WordPress cannot write to wp-content/cache/helix/, so pages would never be stored. Ask your host to make wp-content writable, or keep the cache off.', 'helix' ) }
					</Callout>
				) : null }
				{ ! blocked.cache_enabled ? (
					<div className="hlx-f-speed__fields">
						<Select
							label={ __( 'Keep cached pages for', 'helix' ) }
							value={ String( draft.cache_lifetime ) }
							onChange={ ( v ) => set( 'cache_lifetime', parseInt( v, 10 ) ) }
							options={ [ 1, 2, 6, 10, 24, 48, 168 ].map( ( h ) => ( {
								value: String( h ),
								label: h === 168 ? __( '1 week', 'helix' ) : sprintf( /* translators: %d: hours */ __( '%d hours', 'helix' ), h ),
							} ) ) }
							help={ __( 'Pages are also cleared automatically when you publish or update content, approve a comment, or change the theme, menus or widgets. Forms on a cached page carry a security token that WordPress expires after 12 to 24 hours, so keep 10 hours or less if the site has forms.', 'helix' ) }
						/>
						<Toggle
							label={ __( 'Separate cache for phones', 'helix' ) }
							checked={ !! draft.cache_mobile_separate }
							onChange={ ( v ) => set( 'cache_mobile_separate', v ) }
							help={ __( 'Only needed if the theme sends different HTML to phones (most responsive themes do not).', 'helix' ) }
						/>
						<Textarea
							label={ __( 'Never cache when these cookies are present', 'helix' ) }
							mono
							rows={ 3 }
							value={ draft.cache_exclude_cookies }
							onChange={ ( v ) => set( 'cache_exclude_cookies', v ) }
							help={ __( 'Cookie name prefixes, one per line. Logged-in, cart, comment and password cookies are always excluded.', 'helix' ) }
						/>
					</div>
				) : null }
			</Card>

			{ cache.active ? (
				<>
					<Grid min="180px" gap={ 3 }>
						<StatCard label={ __( 'Cached pages', 'helix' ) } value={ stats.files } icon="layers" tone="success" />
						<StatCard label={ __( 'Cache size', 'helix' ) } value={ formatBytes( stats.bytes || 0 ) } icon="database" tone="neutral" />
						<StatCard
							label={ __( 'Last purge', 'helix' ) }
							value={ stats.last_purge_all || stats.last_purge ? <RelativeTime date={ stats.last_purge_all || stats.last_purge } /> : '—' }
							icon="clock"
							tone="neutral"
						/>
					</Grid>
					<JobCard runner={ runner } title={ __( 'Preloading the cache', 'helix' ) } note={ __( 'Visits one page at a time from this server, as an anonymous visitor.', 'helix' ) } />
					<Card>
						<CardHeader
							title={ __( 'Purge and preload', 'helix' ) }
							subtitle={ __( 'Purging deletes every cached page; they are rebuilt on their next visit. Preloading visits the pages in your sitemap so the first real visitor already gets a cached copy.', 'helix' ) }
							level={ 3 }
						/>
						<div className="hlx-f-speed__fields">
							<Toggle
								label={ __( 'Preload after each purge', 'helix' ) }
								checked={ !! draft.cache_preload }
								onChange={ ( v ) => set( 'cache_preload', v ) }
								help={ __( 'Runs in the background with WP-Cron, at most once a minute.', 'helix' ) }
							/>
							<Select
								label={ __( 'Pages to preload', 'helix' ) }
								value={ String( draft.cache_preload_limit ) }
								onChange={ ( v ) => set( 'cache_preload_limit', parseInt( v, 10 ) ) }
								options={ [ 50, 100, 200, 500, 1000, 2000 ].map( ( n ) => ( { value: String( n ), label: formatNumber( n ) } ) ) }
							/>
						</div>
						<Stack direction="row" gap={ 2 } wrap>
							<Button variant="secondary" icon="trash" onClick={ purge }>
								{ __( 'Purge cache', 'helix' ) }
							</Button>
							<Button variant="secondary" icon="play" onClick={ preload } disabled={ runner.running }>
								{ __( 'Preload now', 'helix' ) }
							</Button>
						</Stack>
						<p className="hlx-f-speed__muted">
							{ __( 'Tip: the admin bar on the front end also has a “Purge page cache” button while the cache is on.', 'helix' ) }
						</p>
					</Card>
					<DropIn />
					<Card>
						<CardHeader title={ __( 'How to check it works', 'helix' ) } level={ 3 } />
						<p className="hlx-f-speed__muted">
							{ __( 'Open the site in a private window (logged out), load a page twice, and look at the response headers in the browser\'s developer tools: X-Helix-Cache: HIT means the page came from the cache.', 'helix' ) }
						</p>
					</Card>
				</>
			) : null }
		</div>
	);
}
