/**
 * App shell: sidebar (brand, nav groups from the registry), top bar (page
 * title, search / command palette trigger, grade, run scan, notifications,
 * assistant, theme) and the content column.
 */
import { useEffect, useState, Suspense, lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Icon from '../../components/Icon';
import { Kbd } from '../../components/Kit';
import { PAGES, pageUrl, linkHandler, pathForKey } from '../router';
import { navGroups, NAV_GROUPS } from '../features';
import { brandName } from '../whiteLabel';
import { bus } from '../bus';
import TopBar from './TopBar';
import Shortcuts from './Shortcuts';
import Tour from './Tour';

const CommandPalette = lazy( () => import( './CommandPalette' ) );

const LEGACY_GROUP = {
	dashboard: 'overview',
	scan: 'overview',
	issues: 'monitor',
	monitoring: 'monitor',
	performance: 'improve',
	database: 'improve',
	security: 'protect',
	reports: 'agency',
	snapshots: 'system',
	settings: 'system',
};

const COLLAPSE_KEY = 'helix-sidebar-collapsed';

/** Nav groups: registry items plus core pages not yet provided by a feature. */
export function useNavGroups() {
	const groups = navGroups();
	const taken = new Set();
	groups.forEach( ( g ) => g.items.forEach( ( i ) => taken.add( i.path ) ) );
	const merged = NAV_GROUPS.map( ( g ) => {
		const fromRegistry = ( groups.find( ( x ) => x.id === g.id ) || { items: [] } ).items;
		const legacy = PAGES.filter(
			( p ) => LEGACY_GROUP[ p.key ] === g.id && ! taken.has( pathForKey( p.key ) )
		).map( ( p, i ) => ( {
			path: pathForKey( p.key ),
			label: p.label,
			icon: p.icon,
			group: g.id,
			order: i,
			legacy: true,
		} ) );
		return { ...g, items: [ ...legacy, ...fromRegistry ] };
	} );
	return merged.filter( ( g ) => g.items.length );
}

export function HelixMark( { size = 20 } ) {
	return (
		<svg
			className="hlx-mark"
			width={ size }
			height={ size }
			viewBox="0 0 24 24"
			fill="none"
			stroke="currentColor"
			strokeWidth="1.75"
			strokeLinecap="round"
			aria-hidden="true"
			focusable="false"
		>
			<path d="M7 2.5c0 4.75 10 4.75 10 9.5s-10 4.75-10 9.5" />
			<path d="M17 2.5c0 4.75-10 4.75-10 9.5s10 4.75 10 9.5" />
			<path d="M9.2 5.5h5.6M8.6 9h6.8M8.6 15h6.8M9.2 18.5h5.6" opacity=".55" />
		</svg>
	);
}

function isActive( itemPath, path ) {
	if ( itemPath === '/' ) {
		return path === '/';
	}
	return path === itemPath || path.indexOf( itemPath + '/' ) === 0;
}

function Sidebar( { path, collapsed, onToggle } ) {
	const groups = useNavGroups();
	const name = brandName();
	return (
		<nav
			className={ 'hlx-sidebar' + ( collapsed ? ' is-collapsed' : '' ) }
			aria-label={ __( 'Helix', 'helix' ) }
		>
			<div className="hlx-sidebar__head">
				<a
					className="hlx-sidebar__brand"
					href={ pageUrl( 'dashboard' ) }
					onClick={ linkHandler( 'dashboard', {} ) }
				>
					<span className="hlx-sidebar__mark">
						<HelixMark size={ 20 } />
					</span>
					<span className="hlx-sidebar__name">{ name }</span>
				</a>
				<button
					type="button"
					className="hlx-sidebar__collapse"
					onClick={ onToggle }
					aria-pressed={ collapsed ? 'true' : 'false' }
					aria-label={
						collapsed
							? __( 'Expand sidebar', 'helix' )
							: __( 'Collapse sidebar', 'helix' )
					}
					title={
						collapsed
							? __( 'Expand sidebar', 'helix' )
							: __( 'Collapse sidebar', 'helix' )
					}
				>
					<Icon name="sidebar" size={ 16 } />
				</button>
			</div>
			<div className="hlx-sidebar__scroll">
				{ groups.map( ( g ) => (
					<div className="hlx-sidebar__group" key={ g.id }>
						<div className="hlx-sidebar__label" id={ 'hlx-nav-' + g.id }>
							{ g.label }
						</div>
						<ul aria-labelledby={ 'hlx-nav-' + g.id }>
							{ g.items.map( ( item ) => {
								const on = isActive( item.path, path );
								return (
									<li key={ item.path }>
										<a
											href={ pageUrl( item.path ) }
											onClick={ linkHandler( item.path, {} ) }
											className={ 'hlx-sidebar__link' + ( on ? ' is-active' : '' ) }
											aria-current={ on ? 'page' : undefined }
											title={ collapsed ? item.label : undefined }
										>
											<Icon name={ item.icon || 'circle-dot' } size={ 16 } />
											<span className="hlx-sidebar__text">{ item.label }</span>
											{ item.tier === 'early-access' && ! collapsed ? (
												<span className="hlx-sidebar__early" title={ __( 'Early access', 'helix' ) }>
													<span aria-hidden="true">{ __( 'Early', 'helix' ) }</span>
													<span className="screen-reader-text">{ __( '(early access)', 'helix' ) }</span>
												</span>
											) : null }
										</a>
									</li>
								);
							} ) }
						</ul>
					</div>
				) ) }
			</div>
			<div className="hlx-sidebar__foot">
				<button
					type="button"
					className="hlx-sidebar__link hlx-sidebar__shortcuts"
					onClick={ () => bus.emit( 'shortcuts:open' ) }
				>
					<Icon name="keyboard" size={ 16 } />
					<span className="hlx-sidebar__text">{ __( 'Shortcuts', 'helix' ) }</span>
					{ ! collapsed ? <Kbd keys={ [ '?' ] } /> : null }
				</button>
			</div>
		</nav>
	);
}

export default function AppShell( { route, path, title, children } ) {
	const [ collapsed, setCollapsed ] = useState( () => {
		try {
			return window.localStorage.getItem( COLLAPSE_KEY ) === '1';
		} catch ( e ) {
			return false;
		}
	} );
	const [ paletteLoaded, setPaletteLoaded ] = useState( false );
	const toggle = () => {
		setCollapsed( ( c ) => {
			try {
				window.localStorage.setItem( COLLAPSE_KEY, c ? '0' : '1' );
			} catch ( e ) {}
			return ! c;
		} );
	};
	useEffect( () => {
		// Load the palette chunk on first use (or idle).
		const off = bus.on( 'palette:open', () => setPaletteLoaded( true ) );
		const onKey = ( e ) => {
			if ( ( e.ctrlKey || e.metaKey ) && ! e.altKey && String( e.key ).toLowerCase() === 'k' ) {
				// On Helix screens Ctrl/⌘ K opens the Helix palette instead of
				// the WordPress command palette (capture phase, stopped here).
				e.preventDefault();
				e.stopPropagation();
				setPaletteLoaded( true );
				bus.emit( 'palette:open' );
			}
		};
		window.addEventListener( 'keydown', onKey, true );
		return () => {
			off();
			window.removeEventListener( 'keydown', onKey, true );
		};
	}, [] );
	return (
		<div className={ 'hlx-app' + ( collapsed ? ' is-collapsed' : '' ) }>
			<a className="hlx-skip screen-reader-text" href="#hlx-main">
				{ __( 'Skip to Helix content', 'helix' ) }
			</a>
			<Sidebar path={ path } collapsed={ collapsed } onToggle={ toggle } />
			<div className="hlx-app__main">
				<TopBar title={ title } route={ route } path={ path } />
				<main className="hlx-app__content" id="hlx-main" tabIndex={ -1 }>
					{ children }
				</main>
			</div>
			<Shortcuts />
			<Tour />
			{ paletteLoaded ? (
				<Suspense fallback={ null }>
					<CommandPalette openOnMount />
				</Suspense>
			) : null }
		</div>
	);
}
