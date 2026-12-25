/**
 * ARIA tabs (roving tabindex, arrow/Home/End keys).
 *
 * tabs: [ { id, label, icon?, count?, content? } ]
 * Controlled with `selected` + `onSelect`, or uncontrolled with `initial`.
 * A single indicator slides under the selected tab (decorative; selection is
 * still carried by aria-selected and the tab's own styles).
 */
import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import Icon from './Icon';
import { useId } from './hooks';
import { formatNumber } from '../app/formatters';

export default function Tabs( {
	tabs = [],
	selected,
	onSelect,
	initial,
	label,
	className = '',
	children,
} ) {
	const [ inner, setInner ] = useState(
		initial || ( tabs[ 0 ] && tabs[ 0 ].id )
	);
	const current = selected !== undefined ? selected : inner;
	const base = useId( 'hlx-tabs' );
	const refs = useRef( {} );
	const select = ( id ) => {
		if ( selected === undefined ) {
			setInner( id );
		}
		if ( onSelect ) {
			onSelect( id );
		}
	};
	const onKey = ( e, index ) => {
		let next = null;
		if ( e.key === 'ArrowRight' ) {
			next = ( index + 1 ) % tabs.length;
		} else if ( e.key === 'ArrowLeft' ) {
			next = ( index - 1 + tabs.length ) % tabs.length;
		} else if ( e.key === 'Home' ) {
			next = 0;
		} else if ( e.key === 'End' ) {
			next = tabs.length - 1;
		}
		if ( next !== null ) {
			e.preventDefault();
			const id = tabs[ next ].id;
			select( id );
			if ( refs.current[ id ] ) {
				refs.current[ id ].focus();
			}
		}
	};
	const active = tabs.find( ( t ) => t.id === current ) || tabs[ 0 ];
	const activeId = active ? active.id : null;
	const listRef = useRef( null );
	const [ indicator, setIndicator ] = useState( null );
	const [ ready, setReady ] = useState( false );
	const tabKey = tabs.map( ( t ) => t.id + ':' + t.label ).join( '|' );

	useLayoutEffect( () => {
		const el = activeId !== null ? refs.current[ activeId ] : null;
		if ( ! el || ! el.offsetWidth ) {
			setIndicator( null );
			return;
		}
		setIndicator( {
			x: el.offsetLeft,
			y: el.offsetTop,
			w: el.offsetWidth,
			h: el.offsetHeight,
		} );
	}, [ activeId, tabKey ] );

	// Re-measure on resize; enable the slide only after the first placement.
	useEffect( () => {
		const list = listRef.current;
		if ( ! list ) {
			return undefined;
		}
		const measure = () => {
			const el = activeId !== null ? refs.current[ activeId ] : null;
			if ( el && el.offsetWidth ) {
				setIndicator( ( prev ) => {
					const next = {
						x: el.offsetLeft,
						y: el.offsetTop,
						w: el.offsetWidth,
						h: el.offsetHeight,
					};
					return prev &&
						prev.x === next.x &&
						prev.y === next.y &&
						prev.w === next.w &&
						prev.h === next.h
						? prev
						: next;
				} );
			}
		};
		let ro = null;
		if ( window.ResizeObserver ) {
			ro = new window.ResizeObserver( measure );
			ro.observe( list );
		} else {
			window.addEventListener( 'resize', measure );
		}
		return () => {
			if ( ro ) {
				ro.disconnect();
			} else {
				window.removeEventListener( 'resize', measure );
			}
		};
	}, [ activeId, tabKey ] );

	useEffect( () => {
		if ( ! indicator || ready ) {
			return undefined;
		}
		const raf = window.requestAnimationFrame( () => setReady( true ) );
		return () => window.cancelAnimationFrame( raf );
	}, [ indicator, ready ] );

	return (
		<div className={ 'hlx-tabs ' + className }>
			<div
				ref={ listRef }
				className={
					'hlx-tabs__list' +
					( indicator ? ' has-indicator' : '' ) +
					( ready ? ' is-ready' : '' )
				}
				role="tablist"
				aria-label={ label }
			>
				{ indicator ? (
					<span
						className="hlx-tabs__indicator"
						aria-hidden="true"
						style={ {
							left: 0,
							top: 0,
							width: indicator.w,
							height: indicator.h,
							transform: `translate(${ indicator.x }px, ${ indicator.y }px)`,
						} }
					/>
				) : null }
				{ tabs.map( ( t, i ) => {
					const isSel = active && t.id === active.id;
					return (
						<button
							key={ t.id }
							ref={ ( el ) => ( refs.current[ t.id ] = el ) }
							type="button"
							role="tab"
							id={ `${ base }-tab-${ t.id }` }
							aria-selected={ isSel ? 'true' : 'false' }
							aria-controls={ `${ base }-panel-${ t.id }` }
							tabIndex={ isSel ? 0 : -1 }
							className={
								'hlx-tabs__tab' +
								( isSel ? ' is-selected' : '' )
							}
							onClick={ () => select( t.id ) }
							onKeyDown={ ( e ) => onKey( e, i ) }
						>
							{ t.icon ? (
								<Icon name={ t.icon } size={ 16 } />
							) : null }
							<span>{ t.label }</span>
							{ t.count !== undefined && t.count !== null ? (
								<span className="hlx-tabs__count">
									{ formatNumber( t.count ) }
								</span>
							) : null }
						</button>
					);
				} ) }
			</div>
			{ active ? (
				<div
					className="hlx-tabs__panel"
					role="tabpanel"
					id={ `${ base }-panel-${ active.id }` }
					aria-labelledby={ `${ base }-tab-${ active.id }` }
					tabIndex={ 0 }
				>
					{ typeof children === 'function'
						? children( active.id )
						: ( active.content ?? children ) }
				</div>
			) : null }
		</div>
	);
}
