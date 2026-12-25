/**
 * Minimal SVG sparkline (decorative unless a label is given). The line draws
 * in and the end dot pops when it scrolls into view.
 */
import { useRef } from '@wordpress/element';
import { useId, useInView } from './hooks';

export default function Sparkline( {
	data = [],
	width = 120,
	height = 32,
	tone = 'brand',
	area = true,
	label,
	min,
	max,
	className = '',
} ) {
	const gid = useId( 'hlx-spark' );
	const ref = useRef( null );
	const inView = useInView( ref );
	const values = ( data || [] )
		.map( ( d ) =>
			Number( typeof d === 'object' && d !== null ? d.value : d )
		)
		.filter( ( v ) => isFinite( v ) );
	if ( values.length < 2 ) {
		return null;
	}
	const lo = min !== undefined ? min : Math.min( ...values );
	const hi = max !== undefined ? max : Math.max( ...values );
	const span = hi - lo || 1;
	const pad = 3;
	const step = ( width - pad * 2 ) / ( values.length - 1 );
	const pts = values.map( ( v, i ) => [
		pad + i * step,
		pad + ( height - pad * 2 ) * ( 1 - ( v - lo ) / span ),
	] );
	const line = pts
		.map(
			( p, i ) =>
				( i ? 'L' : 'M' ) +
				p[ 0 ].toFixed( 1 ) +
				' ' +
				p[ 1 ].toFixed( 1 )
		)
		.join( ' ' );
	const fill =
		line +
		` L ${ pts[ pts.length - 1 ][ 0 ].toFixed( 1 ) } ${ height } L ${ pts[ 0 ][ 0 ].toFixed( 1 ) } ${ height } Z`;
	const last = pts[ pts.length - 1 ];
	const a11y = label
		? { role: 'img', 'aria-label': label }
		: { 'aria-hidden': 'true', focusable: 'false' };
	return (
		<svg
			ref={ ref }
			className={ `hlx-spark hlx-tone--${ tone } hlx-draw${ inView ? ' is-in' : '' } ${ className }` }
			width={ width }
			height={ height }
			viewBox={ `0 0 ${ width } ${ height }` }
			{ ...a11y }
		>
			<defs>
				<linearGradient id={ gid } x1="0" y1="0" x2="0" y2="1">
					<stop
						offset="0%"
						stopColor="currentColor"
						stopOpacity="0.28"
					/>
					<stop
						offset="100%"
						stopColor="currentColor"
						stopOpacity="0"
					/>
				</linearGradient>
			</defs>
			{ area ? (
				<path
					className="hlx-draw__area"
					d={ fill }
					fill={ `url(#${ gid })` }
					stroke="none"
				/>
			) : null }
			<path
				className="hlx-draw__line"
				pathLength="1"
				d={ line }
				fill="none"
				stroke="currentColor"
				strokeWidth="2"
				strokeLinecap="round"
				strokeLinejoin="round"
			/>
			<circle
				className="hlx-draw__dot"
				style={ { '--hlx-t': 1 } }
				cx={ last[ 0 ] }
				cy={ last[ 1 ] }
				r="3"
				fill="currentColor"
			/>
		</svg>
	);
}
