/**
 * Search and redirects: one page with tabs. Each tab loads its own data; the
 * summary (settings, connection, conflicts, host) is shared.
 */
import { lazy, Suspense, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { PageHeader, Tabs, Callout, Skeleton, ErrorState, Badge, Button, EarlyAccessTag } from '../../components';
import { useApi, request } from '../../app';
import { useShell } from '../../app/shell';
import { setParams } from '../../app/router';

const SearchConsole = lazy( () => import( './SearchConsole' ) );
const Keywords = lazy( () => import( './Keywords' ) );
const Redirects = lazy( () => import( './Redirects' ) );
const NotFound = lazy( () => import( './NotFound' ) );
const SchemaEditor = lazy( () => import( './Schema' ) );
const MetaEditor = lazy( () => import( './Meta' ) );
const SettingsForm = lazy( () => import( './Settings' ) );

const TABS = [ 'search', 'keywords', 'redirects', 'notfound', 'schema', 'meta', 'settings' ];

export default function SeoSuitePage( { params = {} } ) {
	const shell = useShell();
	const summary = useApi( () => request( '/seo-suite/summary' ), [] );
	const tab = TABS.indexOf( params.tab ) !== -1 ? params.tab : 'search';

	useEffect( () => {
		shell.setPageTitle( __( 'Search and redirects', 'helix' ) );
		const flag = params.gsc;
		if ( flag ) {
			const msg = {
				connected: [ 'success', __( 'Search Console connected. Choose the property for this site next.', 'helix' ) ],
				denied: [ 'warning', __( 'Google access was not granted.', 'helix' ) ],
				state: [ 'error', __( 'The connection link expired or was opened by another user. Try again.', 'helix' ) ],
				failed: [ 'error', __( 'Google did not complete the connection. See the message on the Search Console tab.', 'helix' ) ],
			}[ flag ];
			if ( msg ) {
				shell.toast[ msg[ 0 ] ]( msg[ 1 ] );
			}
			setParams( { gsc: undefined } );
		}
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const data = summary.data;
	const props = { summary: data, refreshSummary: summary.refetch, setSummary: summary.setData };
	const wrap = ( C ) => (
		<Suspense fallback={ <Skeleton lines={ 8 } /> }>{ data ? <C { ...props } /> : <Skeleton lines={ 8 } /> }</Suspense>
	);
	const log = data && data.log404;
	const tabs = [
		{ id: 'search', label: __( 'Search Console', 'helix' ), icon: 'search', content: wrap( SearchConsole ) },
		{ id: 'keywords', label: __( 'Keywords', 'helix' ), icon: 'target', content: wrap( Keywords ) },
		{ id: 'redirects', label: __( 'Redirects', 'helix' ), icon: 'arrow-right', count: data ? data.redirects.total : undefined, content: wrap( Redirects ) },
		{ id: 'notfound', label: __( '404 log', 'helix' ), icon: 'link-broken', count: log ? log.open : undefined, content: wrap( NotFound ) },
		{ id: 'schema', label: __( 'Structured data', 'helix' ), icon: 'code', content: wrap( SchemaEditor ) },
		{ id: 'meta', label: __( 'Titles and descriptions', 'helix' ), icon: 'type', content: wrap( MetaEditor ) },
		{ id: 'settings', label: __( 'Settings', 'helix' ), icon: 'settings', content: wrap( SettingsForm ) },
	];

	const conflict = data && data.conflicts && data.conflicts.seo;
	const redirectPlugins = ( data && data.conflicts && data.conflicts.redirects ) || [];

	return (
		<div className="hlx-f-seo-suite">
			<PageHeader
				title={ __( 'Search and redirects', 'helix' ) }
				icon="search"
				badge={ <EarlyAccessTag /> }
				description={ __( 'Search Console data and keyword positions, redirects and a 404 log, structured data and meta tags. Anything that changes your pages stays off until you switch it on.', 'helix' ) }
			/>
			{ summary.error && ! data ? <ErrorState error={ summary.error } onRetry={ summary.refetch } /> : null }
			{ data && data.output.shield_off ? (
				<Callout tone="warning" title={ __( 'Front-end features are paused by a constant', 'helix' ) }>
					{ __( 'HELIX_DISABLE_SEO_SUITE_FRONTEND or HELIX_DISABLE_SHIELD is set in wp-config.php, so redirects and the 404 log do not run. Remove the constant to resume.', 'helix' ) }
				</Callout>
			) : null }
			{ conflict ? (
				<Callout tone="info" title={ sprintf( /* translators: %s: plugin */ __( '%s handles meta tags and structured data', 'helix' ), conflict.name ) }>
					{ __( 'Helix will not print titles, descriptions or schema while it is active, unless you override this in Settings. Search Console, keywords, redirects and the 404 log work as usual.', 'helix' ) }
				</Callout>
			) : null }
			{ redirectPlugins.length && ( tab === 'redirects' || tab === 'notfound' ) ? (
				<Callout tone="warning" title={ __( 'Another plugin also manages redirects', 'helix' ) }>
					{ sprintf( /* translators: %s: plugin names */ __( 'The redirect module of %s is on. Keep each redirect in one place only; two systems redirecting the same address can create loops.', 'helix' ), redirectPlugins.map( ( p ) => p.name ).join( ', ' ) ) }
				</Callout>
			) : null }
			<Tabs
				label={ __( 'Search and redirects sections', 'helix' ) }
				tabs={ tabs }
				selected={ tab }
				onSelect={ ( id ) => setParams( { tab: id === 'search' ? undefined : id, paged: undefined, q: undefined } ) }
			/>
		</div>
	);
}

export function OutputBadge( { on, label } ) {
	return (
		<Badge tone={ on ? 'success' : 'neutral' } icon={ on ? 'check-circle' : 'minus-circle' } size="sm">
			{ label } { on ? __( 'on', 'helix' ) : __( 'off', 'helix' ) }
		</Badge>
	);
}

export function EnableHint( { what, onOpen } ) {
	return (
		<Callout tone="neutral" icon="power" title={ sprintf( /* translators: %s: feature */ __( '%s is off', 'helix' ), what ) } action={ onOpen ? <Button size="sm" variant="secondary" onClick={ onOpen }>{ __( 'Open settings', 'helix' ) }</Button> : null }>
			{ __( 'You can prepare everything here first. Nothing reaches your visitors until you switch it on in Settings, and switching it off undoes it completely.', 'helix' ) }
		</Callout>
	);
}
