/**
 * Donut chart with a legend that carries labels and values (identity is never
 * colour alone). segments: [ { key, label, value, tone, icon? } ]
 * When it scrolls into view the segments sweep in one after another.
 */
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Icon from './Icon';
import { useInView } from './hooks';
import { formatNumber } from '../app/formatters';

export default function Donut( {
	segments = [],
	size = 160,
	stroke = 22,
	centerValue,
	centerLabel,
	label,
	onSelect,
	className = '',
} ) {
	const rootRef = useRef( null );
	const mounted = useInView( rootRef );
	const [ hover, setHover ] = useState( null );
	const total = segments.reduce(
		( s, x ) => s + ( Number( x.value ) || 0 ),
		0
	);
	const r = ( size - stroke ) / 2;
	const circ = 2 * Math.PI * r;
	const gap =
		total > 0 && segments.filter( ( s ) => s.value > 0 ).length > 1 ? 3 : 0;
	let acc = 0;
	const arcs = segments.map( ( s ) => {
		const v = Number( s.value ) || 0;
		const len = total > 0 ? ( v / total ) * circ : 0;
		const arc = { ...s, len: Math.max( 0, len - gap ), offset: acc };
		acc += len;
		return arc;
	} );
	const summary = sprintf(
		/* translators: 1: chart name, 2: list of "label value" pairs */
		__( '%1$s: %2$s', 'helix' ),
		label || __( 'Distribution', 'helix' ),
		segments
			.map( ( s ) => `${ s.label } ${ formatNumber( s.value || 0 ) }` )
			.join( ', ' )
	);
	const hovered = hover !== null ? segments[ hover ] : null;

	return (
		<div
			ref={ rootRef }
			className={
				'hlx-donut' + ( mounted ? ' is-in' : '' ) + ' ' + className
			}
		>
			<div
				className="hlx-donut__graphic"
				style={ { width: size, height: size } }
			>
				<svg
					width={ size }
					height={ size }
					viewBox={ `0 0 ${ size } ${ size }` }
					role="img"
					aria-label={ summary }
				>
					<circle
						className="hlx-donut__track"
						cx={ size / 2 }
						cy={ size / 2 }
						r={ r }
						strokeWidth={ stroke }
						fill="none"
					/>
					<g className="hlx-donut__arcs">
						{ arcs.map( ( a, i ) =>
							a.len > 0 ? (
								<circle
									key={ a.key || i }
									className={
										`hlx-donut__arc hlx-fill--${ a.tone || a.key }` +
										( hover === i ? ' is-active' : '' )
									}
									cx={ size / 2 }
									cy={ size / 2 }
									r={ r }
									fill="none"
									strokeWidth={
										hover === i ? stroke + 4 : stroke
									}
									style={ {
										strokeDasharray: `${ mounted ? a.len : 0 } ${ circ }`,
										strokeDashoffset: -a.offset,
										'--hlx-i': i,
									} }
									transform={ `rotate(-90 ${ size / 2 } ${ size / 2 })` }
									onMouseEnter={ () => setHover( i ) }
									onMouseLeave={ () => setHover( null ) }
								/>
							) : null
						) }
					</g>
				</svg>
				<div className="hlx-donut__center" aria-hidden="true">
					<span className="hlx-donut__value">
						{ hovered
							? formatNumber( hovered.value || 0 )
							: ( centerValue ?? formatNumber( total ) ) }
					</span>
					<span className="hlx-donut__label">
						{ hovered ? hovered.label : centerLabel }
					</span>
				</div>
			</div>
			<ul className="hlx-donut__legend">
				{ segments.map( ( s, i ) => {
					const content = (
						<>
							<span
								className={ `hlx-donut__swatch hlx-fill--${ s.tone || s.key }` }
								aria-hidden="true"
							>
								{ s.icon ? (
									<Icon
										name={ s.icon }
										size={ 10 }
										strokeWidth={ 0 }
									/>
								) : null }
							</span>
							<span className="hlx-donut__name">{ s.label }</span>
							<span className="hlx-donut__count">
								{ formatNumber( s.value || 0 ) }
							</span>
						</>
					);
					return (
						<li
							key={ s.key || i }
							onMouseEnter={ () => setHover( i ) }
							onMouseLeave={ () => setHover( null ) }
						>
							{ onSelect ? (
								<button
									type="button"
									className="hlx-donut__item"
									onClick={ () => onSelect( s ) }
									onFocus={ () => setHover( i ) }
									onBlur={ () => setHover( null ) }
								>
									{ content }
								</button>
							) : (
								<span className="hlx-donut__item">
									{ content }
								</span>
							) }
						</li>
					);
				} ) }
			</ul>
		</div>
	);
}
