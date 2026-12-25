/**
 * Speed toolkit page. One settings draft shared by every tab; a save bar
 * appears when something changed. Nothing reaches visitors until the owner
 * tests with the preview link and switches on "Apply to visitors".
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	Button,
	Tabs,
	Callout,
	ErrorState,
	Skeleton,
	SkeletonCard,
	Stack,
	Menu,
	CodeBlock,
	Badge,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { setParams, useRoute } from '../../app/router';
import { SpeedContext, ModeBadge, activeCount, previewUrl } from './parts';
import OverviewTab from './OverviewTab';
import CacheTab from './CacheTab';
import FilesTab from './FilesTab';
import ImagesTab from './ImagesTab';
import CdnTab from './CdnTab';
import HintsTab from './HintsTab';
import HeadersTab from './HeadersTab';

const TABS = [ 'overview', 'cache', 'files', 'images', 'cdn', 'hints', 'headers' ];

/**
 * Keys whose value differs between two settings objects.
 *
 * @param {Object} a A.
 * @param {Object} b B.
 * @return {string[]} Keys.
 */
function changedKeys( a, b ) {
	if ( ! a || ! b ) {
		return [];
	}
	return Object.keys( b ).filter( ( k ) => JSON.stringify( a[ k ] ) !== JSON.stringify( b[ k ] ) );
}

export default function SpeedPage() {
	const shell = useShell();
	const route = useRoute();
	const params = ( route && route.params ) || {};
	const tab = TABS.indexOf( params.tab ) !== -1 ? params.tab : 'overview';
	const summary = useApi( () => request( '/speed/summary' ), [] );
	const [ draft, setDraft ] = useState( null );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		shell.setPageTitle( __( 'Speed toolkit', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if ( summary.data && ! draft ) {
			setDraft( { ...summary.data.settings } );
		}
	}, [ summary.data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const data = summary.data;
	const saved = data ? data.settings : null;
	const dirty = useMemo( () => changedKeys( saved, draft ), [ saved, draft ] );

	const set = ( key, value ) => setDraft( ( d ) => ( { ...d, [ key ]: value } ) );

	const save = ( extra = {} ) => {
		const body = {};
		changedKeys( saved, draft ).forEach( ( k ) => {
			body[ k ] = draft[ k ];
		} );
		Object.assign( body, extra );
		if ( ! Object.keys( body ).length ) {
			return Promise.resolve();
		}
		setSaving( true );
		return request( '/speed/settings', { method: 'POST', data: { settings: body } } )
			.then( ( next ) => {
				summary.setData( next );
				setDraft( { ...next.settings } );
				( next.notes || [] ).forEach( ( n ) => shell.toast.warning( n ) );
				shell.toast.success( __( 'Speed settings saved.', 'helix' ) );
				return next;
			} )
			.catch( ( e ) => {
				shell.toast.error( errorMessage( e ) );
				throw e;
			} )
			.finally( () => setSaving( false ) );
	};

	const discard = () => setDraft( { ...saved } );

	const refresh = () =>
		request( '/speed/summary' ).then( ( next ) => {
			summary.setData( next );
			return next;
		} );

	const purge = () =>
		request( '/speed/cache/purge', { method: 'POST' } )
			.then( ( res ) => {
				shell.toast.success(
					res.removed
						? sprintf( /* translators: %d: files */ _n( 'Purged %d cached page.', 'Purged %d cached pages.', res.removed, 'helix' ), res.removed )
						: __( 'The page cache was already empty.', 'helix' )
				);
				refresh();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );

	if ( summary.error && ! data ) {
		return (
			<div className="hlx-f-speed">
				<PageHeader title={ __( 'Speed toolkit', 'helix' ) } icon="zap" />
				<Card>
					<ErrorState error={ summary.error } onRetry={ summary.refetch } />
				</Card>
			</div>
		);
	}

	if ( ! data || ! draft ) {
		return (
			<div className="hlx-f-speed" aria-busy="true">
				<PageHeader title={ __( 'Speed toolkit', 'helix' ) } icon="zap" description={ __( 'Loading speed settings…', 'helix' ) } />
				<Skeleton height={ 44 } />
				<div className="hlx-f-speed__skeleton-grid">
					<SkeletonCard lines={ 3 } />
					<SkeletonCard lines={ 3 } />
					<SkeletonCard lines={ 3 } />
				</div>
				<SkeletonCard lines={ 8 } />
			</div>
		);
	}

	const blocked = data.blocked || {};
	const active = activeCount( saved, blocked );
	const pages = data.pages || [];
	const ctx = { summary: data, draft, set, save, saving, dirty, refresh, purge, shell };

	const previewItems = pages.slice( 0, 10 ).map( ( p ) => ( {
		id: p.url,
		label: p.title,
		icon: 'external',
		onSelect: () => window.open( previewUrl( p.url, data.preview.arg ), '_blank', 'noopener' ),
	} ) );

	const tabs = [
		{ id: 'overview', label: __( 'Overview', 'helix' ), icon: 'gauge', content: <OverviewTab /> },
		{ id: 'cache', label: __( 'Page cache', 'helix' ), icon: 'layers', content: <CacheTab /> },
		{ id: 'files', label: __( 'CSS and JavaScript', 'helix' ), icon: 'code', content: <FilesTab /> },
		{ id: 'images', label: __( 'Images', 'helix' ), icon: 'image', content: <ImagesTab /> },
		{ id: 'cdn', label: __( 'CDN', 'helix' ), icon: 'globe', content: <CdnTab /> },
		{ id: 'hints', label: __( 'Resource hints', 'helix' ), icon: 'link', content: <HintsTab /> },
		{ id: 'headers', label: __( 'Browser caching', 'helix' ), icon: 'clock', content: <HeadersTab /> },
	];

	return (
		<SpeedContext.Provider value={ ctx }>
			<div className="hlx-f-speed">
				<PageHeader
					title={ __( 'Speed toolkit', 'helix' ) }
					icon="zap"
					badge={ <ModeBadge live={ !! saved.live } active={ active } /> }
					description={ __( 'Page cache, smaller files, lazy images, WebP and a CDN. Every option starts off; test it on one page, then apply it to visitors. Switching an option off undoes it.', 'helix' ) }
					actions={
						<Stack direction="row" gap={ 2 } align="center" wrap>
							{ data.cache.active ? (
								<Button variant="secondary" icon="trash" onClick={ purge }>
									{ __( 'Purge cache', 'helix' ) }
								</Button>
							) : null }
							<Menu
								label={ __( 'Choose a page to test', 'helix' ) }
								placement="bottom-end"
								trigger={
									<Button variant="primary" icon="eye" iconRight="chevron-down" disabled={ ! pages.length }>
										{ __( 'Test this page', 'helix' ) }
									</Button>
								}
								items={ previewItems }
							/>
						</Stack>
					}
				/>

				{ data.killed ? (
					<Callout tone="warning" title={ __( 'Switched off in wp-config.php', 'helix' ) }>
						{ __( 'HELIX_DISABLE_SPEED is defined, so no speed option runs on this site, including the page cache. Remove the line from wp-config.php to use the toolkit again.', 'helix' ) }
					</Callout>
				) : null }

				{ data.host.wpcom ? (
					<Callout tone="info" title={ __( 'Running on WordPress.com', 'helix' ) }>
						{ __( 'WordPress.com already gives this site an edge page cache, a global CDN and the Photon image CDN (which serves WebP automatically), so those three options are switched off here. Minify, defer, delay and lazy-loading still work and can be tested safely with the preview.', 'helix' ) }
					</Callout>
				) : null }

				{ data.conflicts && data.conflicts.length ? (
					<Callout tone="warning" title={ __( 'Other speed plugins are active', 'helix' ) }>
						<p className="hlx-f-speed__callout-text">
							{ __( 'Running two tools for the same job (for example two page caches or two minifiers) causes stale or broken pages. Keep each option on in one tool only.', 'helix' ) }
						</p>
						<Stack direction="row" gap={ 2 } wrap>
							{ data.conflicts.map( ( c ) => (
								<Badge key={ c.name } tone="warning">
									{ c.name }
								</Badge>
							) ) }
						</Stack>
					</Callout>
				) : null }

				<Tabs
					label={ __( 'Speed toolkit sections', 'helix' ) }
					tabs={ tabs }
					selected={ tab }
					onSelect={ ( id ) => setParams( { tab: id === 'overview' ? undefined : id } ) }
				/>

				{ dirty.length ? (
					<div className="hlx-f-speed__savebar" role="region" aria-label={ __( 'Unsaved changes', 'helix' ) }>
						<span className="hlx-f-speed__savebar-text">
							{ sprintf( /* translators: %d: count */ _n( '%d unsaved change', '%d unsaved changes', dirty.length, 'helix' ), dirty.length ) }
							{ saved.live ? (
								<span className="hlx-f-speed__muted"> · { __( 'Visitors get the change as soon as you save.', 'helix' ) }</span>
							) : (
								<span className="hlx-f-speed__muted"> · { __( 'Only the preview changes until you apply to visitors.', 'helix' ) }</span>
							) }
						</span>
						<Stack direction="row" gap={ 2 }>
							<Button variant="ghost" onClick={ discard } disabled={ saving }>
								{ __( 'Discard', 'helix' ) }
							</Button>
							<Button variant="primary" onClick={ () => save().catch( () => {} ) } loading={ saving } disabled={ saving }>
								{ __( 'Save changes', 'helix' ) }
							</Button>
						</Stack>
					</div>
				) : null }

				<details className="hlx-f-speed__emergency">
					<summary>{ __( 'Emergency switch', 'helix' ) }</summary>
					<p>
						{ __( 'If a change ever breaks the site and you cannot reach this screen, add this line to wp-config.php. It turns every speed option off, including the page cache, without touching the database.', 'helix' ) }
					</p>
					<CodeBlock code={ "define( 'HELIX_DISABLE_SPEED', true );" } language="php" label={ __( 'wp-config.php', 'helix' ) } />
				</details>
			</div>
		</SpeedContext.Provider>
	);
}
