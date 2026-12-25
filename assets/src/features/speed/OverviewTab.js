/**
 * Overview: how the toolkit works, the "Apply to visitors" switch, pages to
 * leave alone, and before / after page-weight measurements.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	Toggle,
	Textarea,
	Select,
	DataTable,
	EmptyState,
	StatCard,
	Grid,
	Stack,
	RelativeTime,
	Badge,
	Callout,
} from '../../components';
import { request, errorMessage, formatBytes, formatNumber } from '../../app';
import { useSpeed, activeCount, delta, previewUrl } from './parts';

function Delta( { before, after, unit = 'bytes', lowerIsBetter = true } ) {
	const d = delta( before, after );
	const fmt = unit === 'bytes' ? formatBytes : formatNumber;
	let tone = 'neutral';
	if ( d !== null && d !== 0 ) {
		tone = ( d < 0 ) === lowerIsBetter ? 'success' : 'danger';
	}
	return (
		<span className="hlx-f-speed__delta">
			<span className="hlx-f-speed__delta-values">
				{ fmt( before ) } <span aria-hidden="true">→</span>
				<span className="screen-reader-text">{ __( 'to', 'helix' ) }</span> { fmt( after ) }
			</span>
			{ d !== null && d !== 0 ? (
				<Badge tone={ tone } size="sm">
					{ ( d > 0 ? '+' : '' ) + d + '%' }
				</Badge>
			) : null }
		</span>
	);
}

function Results() {
	const { summary, refresh, shell } = useSpeed();
	const pages = summary.pages || [];
	const [ url, setUrl ] = useState( pages[ 0 ] ? pages[ 0 ].url : '' );
	const [ busy, setBusy ] = useState( false );
	const rows = summary.results || [];

	const measure = () => {
		setBusy( true );
		request( '/speed/measure', { method: 'POST', data: { url } } )
			.then( () => {
				shell.toast.success( __( 'Measured with and without the speed options.', 'helix' ) );
				return refresh();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};

	const clear = () =>
		shell
			.confirm( {
				title: __( 'Delete all measurements?', 'helix' ),
				message: __( 'The before / after history is removed. Settings are not affected.', 'helix' ),
				confirmLabel: __( 'Delete', 'helix' ),
				danger: true,
			} )
			.then( ( ok ) => ok && request( '/speed/results', { method: 'DELETE' } ).then( refresh ) )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );

	const columns = [
		{
			key: 'url',
			label: __( 'Page', 'helix' ),
			primary: true,
			render: ( r ) => {
				let path = r.url;
				try {
					path = new window.URL( r.url ).pathname;
				} catch ( e ) {}
				return (
					<span className="hlx-f-speed__page">
						<span className="hlx-f-speed__page-path" title={ r.url }>
							{ path }
						</span>
						<span className="hlx-f-speed__muted">
							<RelativeTime date={ r.created_at } />
						</span>
					</span>
				);
			},
		},
		{
			key: 'weight',
			label: __( 'Page weight (estimated)', 'helix' ),
			render: ( r ) => <Delta before={ r.before.total_bytes } after={ r.after.total_bytes } />,
		},
		{
			key: 'requests',
			label: __( 'Requests', 'helix' ),
			render: ( r ) => <Delta before={ r.before.requests } after={ r.after.requests } unit="count" />,
		},
		{
			key: 'blocking',
			label: __( 'Blocking scripts', 'helix' ),
			render: ( r ) => <Delta before={ r.before.blocking } after={ r.after.blocking } unit="count" />,
		},
		{
			key: 'lazy',
			label: __( 'Lazy images', 'helix' ),
			render: ( r ) => (
				<Delta before={ r.before.lazy_images } after={ r.after.lazy_images } unit="count" lowerIsBetter={ false } />
			),
		},
		{
			key: 'html',
			label: __( 'HTML', 'helix' ),
			render: ( r ) => <Delta before={ r.before.html_bytes } after={ r.after.html_bytes } />,
		},
	];

	return (
		<Card className="hlx-f-speed__results">
			<CardHeader
				title={ __( 'Before and after', 'helix' ) }
				subtitle={ __( 'Loads a page twice from this server: once with every speed option off, once with your saved options. Weight counts the HTML plus local CSS, JavaScript and images loaded straight away; third-party files count as requests only.', 'helix' ) }
				actions={
					rows.length ? (
						<Button variant="ghost" size="sm" icon="trash" onClick={ clear }>
							{ __( 'Clear history', 'helix' ) }
						</Button>
					) : null
				}
			/>
			<div className="hlx-f-speed__measure">
				<Select
					label={ __( 'Page to measure', 'helix' ) }
					value={ url }
					onChange={ setUrl }
					options={ pages.map( ( p ) => ( { value: p.url, label: p.title } ) ) }
				/>
				<Button variant="primary" icon="gauge" loading={ busy } disabled={ busy || ! url } onClick={ measure }>
					{ busy ? __( 'Measuring…', 'helix' ) : __( 'Measure', 'helix' ) }
				</Button>
				{ url ? (
					<Button variant="ghost" icon="external" href={ previewUrl( url, summary.preview.arg ) } target="_blank" rel="noopener noreferrer">
						{ __( 'Open preview', 'helix' ) }
					</Button>
				) : null }
			</div>
			<DataTable
				caption={ __( 'Page weight before and after the speed options', 'helix' ) }
				columns={ columns }
				rows={ rows }
				rowKey={ ( r ) => r.batch }
				loading={ busy && ! rows.length }
				skeletonRows={ 2 }
				empty={
					<EmptyState
						compact
						illustration="search"
						title={ __( 'No measurements yet', 'helix' ) }
						description={ __( 'Switch on a few options, save, then measure a page to see what changed. Nothing reaches visitors while you test.', 'helix' ) }
						action={
							<Button onClick={ measure } disabled={ ! url || busy } icon="gauge">
								{ __( 'Measure the home page', 'helix' ) }
							</Button>
						}
					/>
				}
			/>
		</Card>
	);
}

export default function OverviewTab() {
	const { summary, draft, set, save, saving, dirty, shell } = useSpeed();
	const saved = summary.settings;
	const blocked = summary.blocked || {};
	const active = activeCount( saved, blocked );
	const imgs = summary.images.stats;
	const cache = summary.cache;

	const goLive = ( value ) => {
		if ( ! value ) {
			save( { live: false } ).catch( () => {} );
			return;
		}
		if ( dirty.length ) {
			shell.toast.info( __( 'Save or discard your other changes first, then apply to visitors.', 'helix' ) );
			return;
		}
		shell
			.confirm( {
				title: __( 'Apply to every visitor?', 'helix' ),
				message: __( 'The options you switched on will change the pages every visitor gets. Have you checked the preview on your main pages (home, a post, a form, the menu on a phone)? You can switch this off at any time and the site goes back to how it was.', 'helix' ),
				confirmLabel: __( 'Apply to visitors', 'helix' ),
			} )
			.then( ( ok ) => {
				if ( ok ) {
					set( 'live', true );
					save( { live: true } ).catch( () => {} );
				}
			} );
	};

	return (
		<div className="hlx-f-speed__tab">
			<Grid min="180px" gap={ 3 }>
				<StatCard
					label={ __( 'Options on', 'helix' ) }
					value={ active }
					icon="sliders"
					tone={ active ? 'info' : 'neutral' }
					hint={ saved.live ? __( 'Live for visitors', 'helix' ) : __( 'Preview only', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Cached pages', 'helix' ) }
					value={ cache.active ? cache.stats.files : null }
					icon="layers"
					tone={ cache.active ? 'success' : 'neutral' }
					hint={ cache.active ? formatBytes( cache.stats.bytes ) : __( 'Page cache off', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Image savings', 'helix' ) }
					value={ imgs.saved ? formatBytes( imgs.saved ) : '—' }
					icon="image"
					tone={ imgs.saved ? 'success' : 'neutral' }
					hint={ sprintf( /* translators: 1: done, 2: total */ __( '%1$d of %2$d images processed', 'helix' ), imgs.optimized + imgs.skipped, imgs.total ) }
				/>
				<StatCard
					label={ __( 'Minified files', 'helix' ) }
					value={ summary.assets.files }
					icon="code"
					tone="neutral"
					hint={ summary.assets.files ? formatBytes( summary.assets.bytes ) : __( 'Made on first visit', 'helix' ) }
				/>
			</Grid>

			<Card className="hlx-f-speed__steps">
				<CardHeader title={ __( 'How to switch options on safely', 'helix' ) } level={ 3 } />
				<ol className="hlx-f-speed__steplist">
					<li>
						<strong>{ __( 'Switch on and save.', 'helix' ) }</strong>{ ' ' }
						{ __( 'Pick options in the tabs above. While “Apply to visitors” is off, saved options run only in the preview.', 'helix' ) }
					</li>
					<li>
						<strong>{ __( 'Test this page.', 'helix' ) }</strong>{ ' ' }
						{ __( 'Opens a page with the options applied for you alone (a small banner confirms it). Click menus, sliders and forms; try a phone-sized window.', 'helix' ) }
					</li>
					<li>
						<strong>{ __( 'Measure.', 'helix' ) }</strong>{ ' ' }
						{ __( 'Compare page weight with and without the options below.', 'helix' ) }
					</li>
					<li>
						<strong>{ __( 'Apply to visitors.', 'helix' ) }</strong>{ ' ' }
						{ __( 'If something breaks later, switch the option off: it is undone on the next page load.', 'helix' ) }
					</li>
				</ol>
				<div className="hlx-f-speed__live">
					<Toggle
						label={ __( 'Apply to visitors', 'helix' ) }
						checked={ !! saved.live }
						onChange={ goLive }
						disabled={ saving || ( ! active && ! saved.live ) }
						help={
							active
								? __( 'Off: only the preview uses the options. On: every visitor gets them. The page cache has its own switch.', 'helix' )
								: __( 'Switch on at least one option first.', 'helix' )
						}
					/>
				</div>
				{ saved.live && active ? (
					<Callout tone="success" title={ __( 'Live', 'helix' ) }>
						{ sprintf( /* translators: %d: count */ __( '%d options are applied to every visitor.', 'helix' ), active ) }
					</Callout>
				) : null }
			</Card>

			<Card>
				<CardHeader
					title={ __( 'Pages to leave alone', 'helix' ) }
					subtitle={ __( 'Nothing is optimised or cached on these addresses. One per line; part of the address is enough, and * matches anything.', 'helix' ) }
					level={ 3 }
				/>
				<Textarea
					label={ __( 'Excluded addresses', 'helix' ) }
					hideLabel
					mono
					rows={ 4 }
					value={ draft.exclude_urls }
					onChange={ ( v ) => set( 'exclude_urls', v ) }
					placeholder={ '/checkout/\n/my-account/*\n/contact/' }
					help={ __( 'Cart, checkout and account pages of WooCommerce and Easy Digital Downloads are never cached, even if they are not listed.', 'helix' ) }
				/>
			</Card>

			<Results />

			<Stack direction="row" gap={ 2 } className="hlx-f-speed__footnote">
				<span className="hlx-f-speed__muted">
					{ __( 'Helix does not call any outside service for these tests: both requests go from this server to itself.', 'helix' ) }
				</span>
			</Stack>
		</div>
	);
}
