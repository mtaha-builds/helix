/**
 * Small shared hooks: reduced motion, count-up, focus trap, unique ids.
 */
import { useEffect, useRef, useState } from '@wordpress/element';

export function prefersReducedMotion() {
	return !! (
		window.matchMedia &&
		window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches
	);
}

export function useReducedMotion() {
	const [ reduced, setReduced ] = useState( prefersReducedMotion );
	useEffect( () => {
		if ( ! window.matchMedia ) {
			return undefined;
		}
		const mq = window.matchMedia( '(prefers-reduced-motion: reduce)' );
		const fn = () => setReduced( mq.matches );
		if ( mq.addEventListener ) {
			mq.addEventListener( 'change', fn );
			return () => mq.removeEventListener( 'change', fn );
		}
		return undefined;
	}, [] );
	return reduced;
}

/**
 * Animates a number from its previous value to `target` (ease-out cubic).
 *
 * @param {number} target   Final value.
 * @param {number} duration Milliseconds (default 900).
 * @param {Object} options  { start: bool (default true) — hold the starting
 *                          value until true, e.g. until the number is in view;
 *                          from: number — first starting value (default 0) }.
 */
export function useCountUp( target, duration = 900, options = {} ) {
	const reduced = useReducedMotion();
	const start = options.start === undefined ? true : !! options.start;
	const initial = isFinite( Number( options.from ) )
		? Number( options.from )
		: 0;
	const to = Number( target );
	const valid = isFinite( to );
	const [ value, setValue ] = useState( reduced || ! valid ? to : initial );
	// The value currently on screen, so a new target continues smoothly from
	// wherever the previous animation was.
	const currentRef = useRef( reduced || ! valid ? to : initial );
	useEffect( () => {
		if ( ! valid ) {
			return undefined;
		}
		if ( reduced ) {
			currentRef.current = to;
			setValue( to );
			return undefined;
		}
		if ( ! start ) {
			return undefined;
		}
		const from = currentRef.current;
		if ( from === to ) {
			setValue( to );
			return undefined;
		}
		const t0 = window.performance ? window.performance.now() : Date.now();
		let raf;
		const tick = ( now ) => {
			const t = Math.min( 1, ( now - t0 ) / Math.max( 1, duration ) );
			const eased = 1 - Math.pow( 1 - t, 3 );
			const v = from + ( to - from ) * eased;
			currentRef.current = v;
			setValue( v );
			if ( t < 1 ) {
				raf = window.requestAnimationFrame( tick );
			} else {
				currentRef.current = to;
			}
		};
		raf = window.requestAnimationFrame( tick );
		return () => window.cancelAnimationFrame( raf );
	}, [ to, valid, reduced, duration, start ] );
	return valid ? value : target;
}

/**
 * `true` once the element behind `ref` has entered the viewport (stays true).
 * True immediately without IntersectionObserver, under reduced motion or when
 * `options.disabled`, so content is never left hidden.
 *
 * @param {Object} ref     React ref to a DOM node.
 * @param {Object} options { rootMargin, threshold, disabled }.
 */
export function useInView( ref, options = {} ) {
	const reduced = useReducedMotion();
	const unsupported =
		typeof window === 'undefined' || ! window.IntersectionObserver;
	const disabled = !! options.disabled;
	const [ inView, setInView ] = useState(
		reduced || unsupported || disabled
	);
	const rootMargin = options.rootMargin || '0px 0px -6% 0px';
	const threshold =
		options.threshold === undefined ? 0.01 : options.threshold;
	useEffect( () => {
		if ( inView ) {
			return undefined;
		}
		if ( reduced || unsupported || disabled ) {
			setInView( true );
			return undefined;
		}
		const node = ref.current;
		if ( ! node ) {
			setInView( true );
			return undefined;
		}
		const io = new window.IntersectionObserver(
			( entries ) => {
				if ( entries.some( ( e ) => e.isIntersecting ) ) {
					setInView( true );
					io.disconnect();
				}
			},
			{ rootMargin, threshold }
		);
		io.observe( node );
		return () => io.disconnect();
	}, [ inView, reduced, unsupported, disabled, rootMargin, threshold, ref ] );
	return inView;
}

let uid = 0;
export function useId( prefix = 'hlx' ) {
	const ref = useRef( null );
	if ( ref.current === null ) {
		uid += 1;
		ref.current = prefix + '-' + uid;
	}
	return ref.current;
}

const FOCUSABLE =
	'a[href], area[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), iframe, [tabindex]:not([tabindex="-1"]), [contenteditable="true"]';

export function focusableIn( node ) {
	if ( ! node ) {
		return [];
	}
	return Array.from( node.querySelectorAll( FOCUSABLE ) ).filter(
		( el ) => el.offsetParent !== null || el === document.activeElement
	);
}

/**
 * Traps focus inside `ref` while `active`, closes on Escape, restores focus
 * to the previously focused element when deactivated.
 */
export function useFocusTrap( ref, active, onEscape ) {
	const escRef = useRef( onEscape );
	escRef.current = onEscape;
	useEffect( () => {
		if ( ! active || ! ref.current ) {
			return undefined;
		}
		const node = ref.current;
		const previous = document.activeElement;
		const timer = window.setTimeout( () => {
			const auto = node.querySelector( '[data-autofocus]' );
			const first = auto || focusableIn( node )[ 0 ] || node;
			if ( first && first.focus ) {
				first.focus( { preventScroll: true } );
			}
		}, 20 );
		const onKey = ( e ) => {
			if ( e.key === 'Escape' ) {
				if ( escRef.current ) {
					e.stopPropagation();
					escRef.current( e );
				}
				return;
			}
			if ( e.key !== 'Tab' ) {
				return;
			}
			const items = focusableIn( node );
			if ( ! items.length ) {
				e.preventDefault();
				node.focus();
				return;
			}
			const first = items[ 0 ];
			const last = items[ items.length - 1 ];
			if (
				e.shiftKey &&
				( document.activeElement === first ||
					document.activeElement === node )
			) {
				e.preventDefault();
				last.focus();
			} else if ( ! e.shiftKey && document.activeElement === last ) {
				e.preventDefault();
				first.focus();
			}
		};
		node.addEventListener( 'keydown', onKey );
		document.body.classList.add( 'hlx-modal-open' );
		return () => {
			window.clearTimeout( timer );
			node.removeEventListener( 'keydown', onKey );
			document.body.classList.remove( 'hlx-modal-open' );
			if ( previous && previous.focus && document.contains( previous ) ) {
				previous.focus( { preventScroll: true } );
			}
		};
	}, [ active, ref ] );
}

/**
 * Returns `true` shortly after mount: two animation frames, so the browser has
 * painted the initial state and CSS transitions start from it.
 */
export function useMounted() {
	const [ mounted, setMounted ] = useState( false );
	useEffect( () => {
		let inner = 0;
		const outer = window.requestAnimationFrame( () => {
			inner = window.requestAnimationFrame( () => setMounted( true ) );
		} );
		return () => {
			window.cancelAnimationFrame( outer );
			if ( inner ) {
				window.cancelAnimationFrame( inner );
			}
		};
	}, [] );
	return mounted;
}

/**
 * Keeps an overlay rendered for `duration` ms after `open` turns false, so it
 * can play its exit animation. Returns { render, closing }.
 */
export function usePresence( open, duration = 200 ) {
	const reduced = useReducedMotion();
	const [ render, setRender ] = useState( !! open );
	const [ closing, setClosing ] = useState( false );
	useEffect( () => {
		if ( open ) {
			setRender( true );
			setClosing( false );
			return undefined;
		}
		if ( ! render ) {
			return undefined;
		}
		if ( reduced ) {
			setRender( false );
			setClosing( false );
			return undefined;
		}
		setClosing( true );
		const t = window.setTimeout( () => {
			setRender( false );
			setClosing( false );
		}, duration );
		return () => window.clearTimeout( t );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open, reduced, duration ] );
	return { render: !! open || render, closing: ! open && closing };
}
