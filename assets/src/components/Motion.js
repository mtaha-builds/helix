/**
 * Motion primitives (see docs/ARCHITECTURE.md, "Motion system").
 *
 * - Reveal:         fade + 8px rise when the element enters the viewport;
 *                   `stagger` animates the direct children one after another.
 * - CountUp:        animated number (tabular figures, final value for screen readers).
 * - PageTransition: fade + 6px rise whenever `routeKey` changes.
 * - Heartbeat:      decorative ECG line that reacts to health status and scans.
 *
 * Everything is CSS/SVG (transform, opacity, stroke-dashoffset) and is turned
 * off by the single prefers-reduced-motion block in styles/motion.scss, which
 * shows the final state instantly.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { useCountUp, useInView } from './hooks';
import { HEALTH_STATUSES } from '../app/labels';
import { formatNumber } from '../app/formatters';

/**
 * @param {Object}         props
 * @param {string}         props.as        HTML tag name (default 'div').
 * @param {boolean|number} props.stagger   true (50 ms) or ms between children.
 * @param {number}         props.delay     Extra delay in ms before the first item.
 * @param {string}         props.variant   'rise' (default) | 'fade' | 'scale'.
 */
export function Reveal( {
	as: Tag = 'div',
	stagger = false,
	delay = 0,
	variant = 'rise',
	className = '',
	style,
	children,
	...rest
} ) {
	const ref = useRef( null );
	const inView = useInView( ref );
	const step = stagger === true ? 50 : Math.max( 0, Number( stagger ) || 0 );
	const vars = { ...( style || {} ) };
	if ( step ) {
		vars[ '--hlx-reveal-step' ] = step + 'ms';
	}
	if ( delay ) {
		vars[ '--hlx-reveal-delay' ] = Number( delay ) + 'ms';
	}
	const cls = [
		'hlx-reveal',
		step ? 'hlx-reveal--stagger' : '',
		variant !== 'rise' ? 'hlx-reveal--' + variant : '',
		inView ? 'is-in' : '',
		className,
	]
		.filter( Boolean )
		.join( ' ' );
	return (
		<Tag ref={ ref } className={ cls } style={ vars } { ...rest }>
			{ children }
		</Tag>
	);
}

/**
 * Animated number. Starts when it scrolls into view; the visible digits are
 * aria-hidden and the final value is always available to screen readers.
 */
export function CountUp( {
	value,
	from,
	duration = 800,
	decimals = 0,
	format,
	className = '',
} ) {
	const ref = useRef( null );
	const inView = useInView( ref );
	const numeric =
		value !== null &&
		value !== undefined &&
		value !== '' &&
		isFinite( Number( value ) );
	const target = numeric ? Number( value ) : 0;
	const shown = useCountUp( target, duration, { start: inView, from } );
	const fmt =
		format ||
		( ( v ) =>
			formatNumber( v, {
				minimumFractionDigits: decimals,
				maximumFractionDigits: decimals,
			} ) );
	const round = ( v ) => {
		const f = Math.pow( 10, decimals );
		return Math.round( Number( v ) * f ) / f;
	};
	if ( ! numeric ) {
		return (
			<span ref={ ref } className={ 'hlx-countup ' + className }>
				{ value === null || value === undefined || value === ''
					? '—'
					: value }
			</span>
		);
	}
	const finalText = fmt( round( target ) );
	return (
		<span
			ref={ ref }
			className={ 'hlx-countup ' + className }
			style={ { minWidth: String( finalText ).length + 'ch' } }
		>
			<span aria-hidden="true">{ fmt( round( shown ) ) }</span>
			<span className="screen-reader-text">{ finalText }</span>
		</span>
	);
}

/** Re-plays a short entrance whenever `routeKey` changes (keyed remount). */
export function PageTransition( { routeKey, className = '', children } ) {
	return (
		<div
			key={ routeKey }
			className={ 'hlx-page-transition ' + className }
			data-route={ routeKey }
		>
			{ children }
		</div>
	);
}

const TONES = [
	'success',
	'warning',
	'orange',
	'danger',
	'info',
	'neutral',
	'brand',
	'violet',
];

function toneFor( status ) {
	if ( ! status ) {
		return 'brand';
	}
	if ( HEALTH_STATUSES[ status ] ) {
		return HEALTH_STATUSES[ status ].tone;
	}
	const map = {
		complete: 'success',
		pass: 'success',
		running: 'brand',
		failed: 'danger',
		fail: 'danger',
		error: 'danger',
		cancelled: 'neutral',
		warn: 'warning',
	};
	if ( map[ status ] ) {
		return map[ status ];
	}
	return TONES.includes( status ) ? status : 'brand';
}

/** ECG path across `width`, one beat every `spacing` px. */
function ecgPath( width, height, spacing, amp ) {
	const base = height * 0.62;
	const a = height * 0.52 * amp;
	const beats = Math.max( 1, Math.round( width / spacing ) );
	const bw = width / beats;
	const f = ( n ) => n.toFixed( 1 );
	let d = `M0 ${ f( base ) }`;
	for ( let i = 0; i < beats; i++ ) {
		const x = i * bw;
		d +=
			` L${ f( x + 0.2 * bw ) } ${ f( base ) }` +
			` Q${ f( x + 0.26 * bw ) } ${ f( base - 0.14 * a ) } ${ f( x + 0.32 * bw ) } ${ f( base ) }` +
			` L${ f( x + 0.4 * bw ) } ${ f( base ) }` +
			` L${ f( x + 0.44 * bw ) } ${ f( base + 0.12 * a ) }` +
			` L${ f( x + 0.485 * bw ) } ${ f( base - a ) }` +
			` L${ f( x + 0.53 * bw ) } ${ f( base + 0.3 * a ) }` +
			` L${ f( x + 0.57 * bw ) } ${ f( base ) }` +
			` Q${ f( x + 0.68 * bw ) } ${ f( base - 0.24 * a ) } ${ f( x + 0.79 * bw ) } ${ f( base ) }` +
			` L${ f( x + bw ) } ${ f( base ) }`;
	}
	return d;
}

/**
 * Decorative ECG line. Beats faster while `active` (scan running), softly at
 * rest, flat when `status` is 'unknown' (never scanned) or `flat` is set.
 * Colour follows the health status (or a tone name). Decorative by default;
 * pass `label` to expose it as an image with that text.
 */
export function Heartbeat( {
	status,
	active = false,
	flat = false,
	height = 48,
	className = '',
	label,
} ) {
	const wrap = useRef( null );
	const [ width, setWidth ] = useState( 600 );
	useEffect( () => {
		const node = wrap.current;
		if ( ! node ) {
			return undefined;
		}
		const measure = () => {
			const w = Math.round( node.clientWidth );
			if ( w > 0 ) {
				setWidth( ( prev ) => ( prev === w ? prev : w ) );
			}
		};
		measure();
		if ( window.ResizeObserver ) {
			const ro = new window.ResizeObserver( measure );
			ro.observe( node );
			return () => ro.disconnect();
		}
		window.addEventListener( 'resize', measure );
		return () => window.removeEventListener( 'resize', measure );
	}, [] );

	const isFlat = flat || ( status === 'unknown' && ! active );
	const tone = toneFor( status );
	let mode = active ? 'active' : 'idle';
	if ( isFlat ) {
		mode = 'flat';
	}
	const AMPLITUDE = { flat: 0.05, active: 1, idle: 0.62 };
	const spacing = active ? 120 : 190;
	const d = ecgPath( width, height, spacing, AMPLITUDE[ mode ] );
	const a11y = label
		? { role: 'img', 'aria-label': label }
		: { 'aria-hidden': 'true' };

	return (
		<div
			ref={ wrap }
			className={ `hlx-heartbeat hlx-heartbeat--${ tone } hlx-heartbeat--${ mode } ${ className }` }
			style={ { height } }
			{ ...a11y }
		>
			<svg
				width={ width }
				height={ height }
				viewBox={ `0 0 ${ width } ${ height }` }
				focusable="false"
				aria-hidden="true"
			>
				<path className="hlx-heartbeat__base" d={ d } />
				<path
					className="hlx-heartbeat__glow"
					d={ d }
					pathLength="1000"
				/>
				<path
					className="hlx-heartbeat__trace"
					d={ d }
					pathLength="1000"
				/>
			</svg>
		</div>
	);
}

export default Reveal;
