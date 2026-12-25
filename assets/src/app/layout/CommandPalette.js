/**
 * Command palette (Ctrl/⌘ K): fuzzy search over pages, feature commands,
 * shell actions and issues (server search). ARIA combobox + listbox,
 * arrow keys / Enter / Esc, focus returns to the opener.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Icon from '../../components/Icon';
import { Kbd } from '../../components/Kit';
import Portal from '../../components/Portal';
import { useFocusTrap } from '../../components/hooks';
import { getFeatures } from '../features';
import { navigate } from '../router';
import { bus } from '../bus';
import { request } from '../api';
import { setThemePreference, resolvedTheme } from '../theme';
import { useShell, openAssistant } from '../shell';
import { useNavGroups } from './AppShell';

/** Subsequence fuzzy score: higher is better, -1 = no match. */
export function fuzzyScore( query, text ) {
	const q = String( query || '' ).toLowerCase().trim();
	const t = String( text || '' ).toLowerCase();
	if ( ! q ) {
		return 0;
	}
	const idx = t.indexOf( q );
	if ( idx === 0 ) {
		return 1000 - t.length;
	}
	if ( idx > 0 ) {
		return 800 - idx - t.length / 10 + ( /\s/.test( t.charAt( idx - 1 ) ) ? 100 : 0 );
	}
	let ti = 0;
	let score = 0;
	let streak = 0;
	for ( let qi = 0; qi < q.length; qi++ ) {
		const ch = q.charAt( qi );
		if ( ch === ' ' ) {
			continue;
		}
		const found = t.indexOf( ch, ti );
		if ( found === -1 ) {
			return -1;
		}
		streak = found === ti ? streak + 1 : 0;
		score += 10 + streak * 5 - Math.min( found - ti, 10 );
		ti = found + 1;
	}
	return score;
}

function useItems( shell ) {
	const groups = useNavGroups();
	return useMemo( () => {
		const { commands, routes } = getFeatures();
		const items = [];
		const seen = new Set();
		groups.forEach( ( g ) =>
			g.items.forEach( ( n ) => {
				seen.add( n.path );
				items.push( {
					id: 'nav:' + n.path,
					section: __( 'Pages', 'helix' ),
					label: n.label,
					hint: g.label,
					icon: n.icon || 'arrow-right',
					keywords: n.keywords || '',
					run: () => navigate( n.path ),
				} );
			} )
		);
		routes.forEach( ( r ) => {
			if ( seen.has( r.path ) || r.path.indexOf( ':' ) !== -1 || ! r.title ) {
				return;
			}
			items.push( {
				id: 'route:' + r.path,
				section: __( 'Pages', 'helix' ),
				label: r.title,
				icon: 'arrow-right',
				run: () => navigate( r.path ),
			} );
		} );
		commands.forEach( ( c ) =>
			items.push( {
				id: 'cmd:' + c.feature + ':' + c.id,
				section: __( 'Commands', 'helix' ),
				label: c.label,
				icon: c.icon || 'command',
				keywords: Array.isArray( c.keywords ) ? c.keywords.join( ' ' ) : c.keywords || '',
				run: () => {
					if ( c.run ) {
						c.run( shell );
					} else if ( c.path ) {
						navigate( c.path );
					}
				},
			} )
		);
		const dark = resolvedTheme() === 'dark';
		items.push(
			{
				id: 'act:scan',
				section: __( 'Actions', 'helix' ),
				label: __( 'Run a full scan', 'helix' ),
				icon: 'play',
				keywords: 'diagnostics check start',
				run: () => navigate( 'scan' ),
			},
			{
				id: 'act:theme',
				section: __( 'Actions', 'helix' ),
				label: dark ? __( 'Switch to light theme', 'helix' ) : __( 'Switch to dark theme', 'helix' ),
				icon: dark ? 'sun' : 'moon',
				keywords: 'appearance dark light mode',
				run: () => setThemePreference( dark ? 'light' : 'dark' ),
			},
			{
				id: 'act:system-theme',
				section: __( 'Actions', 'helix' ),
				label: __( 'Use system theme', 'helix' ),
				icon: 'monitor',
				keywords: 'appearance auto',
				run: () => setThemePreference( 'system' ),
			},
			{
				id: 'act:assistant',
				section: __( 'Actions', 'helix' ),
				label: __( 'Ask Helix', 'helix' ),
				icon: 'help-chat',
				keywords: 'help assistant question',
				run: () => openAssistant( {} ),
			},
			{
				id: 'act:shortcuts',
				section: __( 'Actions', 'helix' ),
				label: __( 'Keyboard shortcuts', 'helix' ),
				icon: 'keyboard',
				keywords: 'keys help',
				run: () => bus.emit( 'shortcuts:open' ),
			},
			{
				id: 'act:tour',
				section: __( 'Actions', 'helix' ),
				label: __( 'Take the tour again', 'helix' ),
				icon: 'flag',
				keywords: 'onboarding intro',
				run: () => bus.emit( 'tour:start' ),
			}
		);
		return items;
	}, [ groups, shell ] );
}

export default function CommandPalette( { openOnMount = false } ) {
	const shell = useShell();
	const [ open, setOpen ] = useState( openOnMount );
	const [ q, setQ ] = useState( '' );
	const [ active, setActive ] = useState( 0 );
	const [ issues, setIssues ] = useState( [] );
	const ref = useRef( null );
	const listRef = useRef( null );
	const items = useItems( shell );
	useFocusTrap( ref, open, () => setOpen( false ) );

	useEffect( () => {
		const off = bus.on( 'palette:open', () => {
			setQ( '' );
			setActive( 0 );
			setOpen( true );
		} );
		return off;
	}, [] );

	// Issue search (debounced; silently skipped if the route is missing).
	useEffect( () => {
		if ( ! open || q.trim().length < 2 ) {
			setIssues( [] );
			return undefined;
		}
		let alive = true;
		const t = window.setTimeout( () => {
			request( '/issues', { query: { search: q.trim(), per_page: 5 } } )
				.then( ( res ) => {
					if ( ! alive ) {
						return;
					}
					const list = Array.isArray( res ) ? res : ( res && res.items ) || [];
					setIssues( list.slice( 0, 5 ) );
				} )
				.catch( () => alive && setIssues( [] ) );
		}, 200 );
		return () => {
			alive = false;
			window.clearTimeout( t );
		};
	}, [ q, open ] );

	const results = useMemo( () => {
		const query = q.trim();
		let list = items;
		if ( query ) {
			list = items
				.map( ( it ) => ( {
					it,
					s: Math.max(
						fuzzyScore( query, it.label ),
						fuzzyScore( query, it.keywords ) - 50,
						fuzzyScore( query, it.hint ) - 80
					),
				} ) )
				.filter( ( x ) => x.s >= 0 )
				.sort( ( a, b ) => b.s - a.s )
				.map( ( x ) => x.it )
				.slice( 0, 30 );
		}
		const issueItems = issues.map( ( i ) => ( {
			id: 'issue:' + i.id,
			section: __( 'Issues', 'helix' ),
			label: i.title || i.message || String( i.id ),
			hint: i.public_id || i.code || '',
			icon: 'bug',
			run: () => navigate( 'issues', { issue: i.id } ),
		} ) );
		return [ ...list, ...issueItems ];
	}, [ q, items, issues ] );

	useEffect( () => {
		setActive( 0 );
	}, [ q ] );
	useEffect( () => {
		const el = listRef.current && listRef.current.querySelector( '[aria-selected="true"]' );
		if ( el && el.scrollIntoView ) {
			el.scrollIntoView( { block: 'nearest' } );
		}
	}, [ active ] );

	if ( ! open ) {
		return null;
	}
	const run = ( item ) => {
		setOpen( false );
		window.setTimeout( () => item.run(), 0 );
	};
	const onKey = ( e ) => {
		if ( e.key === 'ArrowDown' ) {
			e.preventDefault();
			setActive( ( a ) => Math.min( results.length - 1, a + 1 ) );
		} else if ( e.key === 'ArrowUp' ) {
			e.preventDefault();
			setActive( ( a ) => Math.max( 0, a - 1 ) );
		} else if ( e.key === 'Enter' ) {
			e.preventDefault();
			if ( results[ active ] ) {
				run( results[ active ] );
			}
		}
	};
	let lastSection = null;
	const activeId = results[ active ] ? 'hlx-pal-' + active : undefined;
	return (
		<Portal>
			<div className="hlx-palette__backdrop" onMouseDown={ () => setOpen( false ) } />
			<div
				ref={ ref }
				className="hlx-palette"
				role="dialog"
				aria-modal="true"
				aria-label={ __( 'Command palette', 'helix' ) }
			>
				<div className="hlx-palette__input">
					<Icon name="search" size={ 16 } />
					<input
						data-autofocus
						type="text"
						role="combobox"
						aria-expanded="true"
						aria-controls="hlx-palette-list"
						aria-activedescendant={ activeId }
						aria-autocomplete="list"
						aria-label={ __( 'Search pages, commands and issues', 'helix' ) }
						placeholder={ __( 'Search pages, commands and issues…', 'helix' ) }
						value={ q }
						onChange={ ( e ) => setQ( e.target.value ) }
						onKeyDown={ onKey }
					/>
					<Kbd keys="esc" />
				</div>
				<ul className="hlx-palette__list" id="hlx-palette-list" role="listbox" ref={ listRef } aria-label={ __( 'Results', 'helix' ) }>
					{ results.length ? (
						results.map( ( item, i ) => {
							const header = item.section !== lastSection ? item.section : null;
							lastSection = item.section;
							return [
								header ? (
									<li key={ 'h:' + header } role="presentation" className="hlx-palette__section">
										{ header }
									</li>
								) : null,
								<li
									key={ item.id }
									id={ 'hlx-pal-' + i }
									role="option"
									aria-selected={ i === active ? 'true' : 'false' }
									className={ 'hlx-palette__item' + ( i === active ? ' is-active' : '' ) }
									onMouseMove={ () => i !== active && setActive( i ) }
									onMouseDown={ ( e ) => {
										e.preventDefault();
										run( item );
									} }
								>
									<Icon name={ item.icon } size={ 16 } />
									<span className="hlx-palette__label">{ item.label }</span>
									{ item.hint ? <span className="hlx-palette__hint">{ item.hint }</span> : null }
								</li>,
							];
						} )
					) : (
						<li className="hlx-palette__empty" role="presentation">
							{ __( 'No matches. Try a page name, a command or an issue ID.', 'helix' ) }
						</li>
					) }
				</ul>
				<div className="hlx-palette__foot" aria-hidden="true">
					<span><Kbd keys={ [ '↑', '↓' ] } /> { __( 'to move', 'helix' ) }</span>
					<span><Kbd keys="enter" /> { __( 'to open', 'helix' ) }</span>
					<span><Kbd keys="esc" /> { __( 'to close', 'helix' ) }</span>
				</div>
			</div>
		</Portal>
	);
}
