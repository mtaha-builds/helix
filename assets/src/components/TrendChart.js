/**
 * Responsive SVG line/area chart with points, hover/focus tooltip and an
 * accessible data-table fallback. The line draws in, the area fades in and
 * the points pop in sequence when the chart scrolls into view.
 *
 * data: [ { label, value, date?, tone? } ]
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useId, useInView } from './hooks';
import { formatNumber } from '../app/formatters';

export default function TrendChart( {
	data = [],
	height = 220,
	min = 0,
	max = 100,
	yTicks = [ 0, 25, 50, 75, 100 ],
	valueLabel = __( 'Value', 'helix' ),
	xLabel = __( 'Snapshot', 'helix' ),
	caption,
	formatValue = ( v ) => formatNumber( v ),
	tone = 'brand',
	className = '',
} ) {
	const wrap = useRef( null );
	const [ width, setWidth ] = useState( 560 );
	const [ active, setActive ] = useState( null );
	const [ showTable, setShowTable ] = useState( false );
	const gid = useId( 'hlx-trend' );
	const tableId = useId( 'hlx-trend-table' );
	const inView = useInView( wrap );

	useEffect( () => {
		if ( ! wrap.current ) {
			return undefined;
		}
		const measure = () => {
			if ( wrap.current ) {
				setWidth( Math.max( 240, wrap.current.clientWidth ) );
			}
		};
		measure();
		if ( window.ResizeObserver ) {
			const ro = new window.ResizeObserver( measure );
			ro.observe( wrap.current );
			return () => ro.disconnect();
		}
		window.addEventListener( 'resize', measure );
		return () => window.removeEventListener( 'resize', measure );
	}, [] );

	const points = ( data || [] ).filter(
		( d ) => d && isFinite( Number( d.value ) )
	);
	const padL = 36;
	const padR = 16;
	const padT = 16;
	const padB = 28;
	const innerW = Math.max( 10, width - padL - padR );
	const innerH = height - padT - padB;
	const span = max - min || 1;
	const x = ( i ) =>
		padL +
		( points.length > 1
			? ( innerW * i ) / ( points.length - 1 )
			: innerW / 2 );
	const y = ( v ) =>
		padT +
		innerH *
			( 1 -
				( Math.max( min, Math.min( max, Number( v ) ) ) - min ) /
					span );

	const line = points
		.map(
			( p, i ) =>
				( i ? 'L' : 'M' ) +
				x( i ).toFixed( 1 ) +
				' ' +
				y( p.value ).toFixed( 1 )
		)
		.join( ' ' );
	const area = points.length
		? line +
			` L ${ x( points.length - 1 ).toFixed( 1 ) } ${ padT + innerH } L ${ x( 0 ).toFixed( 1 ) } ${ padT + innerH } Z`
		: '';
	const labelEvery = Math.max(
		1,
		Math.ceil( points.length / Math.max( 2, Math.floor( innerW / 70 ) ) )
	);
	const activePoint = active !== null ? points[ active ] : null;

	const summary = points.length
		? sprintf(
				/* translators: %s: list of "label value" pairs */
				__( 'Trend chart: %s', 'helix' ),
				points
					.map( ( p ) => `${ p.label } ${ formatValue( p.value ) }` )
					.join( ', ' )
			)
		: __( 'No data yet', 'helix' );

	return (
		<div className={ `hlx-trend hlx-tone--${ tone } ${ className }` }>
			<div
				className={
					'hlx-trend__plot hlx-draw' + ( inView ? ' is-in' : '' )
				}
				ref={ wrap }
				onMouseLeave={ () => setActive( null ) }
			>
				<svg
					width={ width }
					height={ height }
					viewBox={ `0 0 ${ width } ${ height }` }
					role="img"
					aria-label={ summary }
				>
					<defs>
						<linearGradient id={ gid } x1="0" y1="0" x2="0" y2="1">
							<stop
								offset="0%"
								stopColor="currentColor"
								stopOpacity="0.30"
							/>
							<stop
								offset="100%"
								stopColor="currentColor"
								stopOpacity="0"
							/>
						</linearGradient>
					</defs>
					{ yTicks.map( ( t ) => (
						<g key={ t } className="hlx-trend__grid">
							<line
								x1={ padL }
								x2={ width - padR }
								y1={ y( t ) }
								y2={ y( t ) }
							/>
							<text
								x={ padL - 8 }
								y={ y( t ) + 4 }
								textAnchor="end"
							>
								{ formatValue( t ) }
							</text>
						</g>
					) ) }
					{ points.length > 1 ? (
						<>
							<path
								className="hlx-trend__area hlx-draw__area"
								d={ area }
								fill={ `url(#${ gid })` }
							/>
							<path
								className="hlx-trend__line hlx-draw__line"
								pathLength="1"
								d={ line }
								fill="none"
								stroke="currentColor"
								strokeWidth="2.5"
								strokeLinejoin="round"
								strokeLinecap="round"
							/>
						</>
					) : null }
					{ activePoint ? (
						<line
							className="hlx-trend__cross"
							x1={ x( active ) }
							x2={ x( active ) }
							y1={ padT }
							y2={ padT + innerH }
						/>
					) : null }
					{ points.map( ( p, i ) => (
						<g key={ i }>
							<circle
								className={
									'hlx-trend__point hlx-draw__dot' +
									( active === i ? ' is-active' : '' )
								}
								style={ {
									'--hlx-t':
										points.length > 1
											? i / ( points.length - 1 )
											: 1,
								} }
								cx={ x( i ) }
								cy={ y( p.value ) }
								r={ active === i ? 6 : 4.5 }
							/>
							<rect
								className="hlx-trend__hit"
								x={
									x( i ) -
									Math.max(
										8,
										innerW /
											Math.max( 1, points.length ) /
											2
									)
								}
								y={ padT }
								width={ Math.max(
									16,
									innerW / Math.max( 1, points.length )
								) }
								height={ innerH }
								onMouseEnter={ () => setActive( i ) }
								onFocus={ () => setActive( i ) }
								onBlur={ () => setActive( null ) }
								tabIndex={ -1 }
							/>
							{ i % labelEvery === 0 ||
							i === points.length - 1 ? (
								<text
									className="hlx-trend__xlabel"
									x={ x( i ) }
									y={ height - 8 }
									textAnchor="middle"
								>
									{ p.short || p.label }
								</text>
							) : null }
						</g>
					) ) }
				</svg>
				{ activePoint ? (
					<div
						className="hlx-trend__tip"
						style={ {
							left: Math.min(
								width - 150,
								Math.max( 0, x( active ) - 70 )
							),
							top: Math.max( 0, y( activePoint.value ) - 64 ),
						} }
						aria-hidden="true"
					>
						<strong>{ formatValue( activePoint.value ) }</strong>
						<span>{ activePoint.label }</span>
					</div>
				) : null }
			</div>
			<div className="hlx-trend__footer">
				<button
					type="button"
					className="hlx-linkbtn"
					aria-expanded={ showTable ? 'true' : 'false' }
					aria-controls={ tableId }
					onClick={ () => setShowTable( ( s ) => ! s ) }
				>
					{ showTable
						? __( 'Hide data table', 'helix' )
						: __( 'View as table', 'helix' ) }
				</button>
			</div>
			<div
				id={ tableId }
				className={
					showTable ? 'hlx-trend__table' : 'screen-reader-text'
				}
			>
				<table className="hlx-table hlx-table--compact">
					<caption>
						{ caption || __( 'Trend data', 'helix' ) }
					</caption>
					<thead>
						<tr>
							<th scope="col">{ xLabel }</th>
							<th scope="col">{ valueLabel }</th>
						</tr>
					</thead>
					<tbody>
						{ points.map( ( p, i ) => (
							<tr key={ i }>
								<th scope="row">{ p.label }</th>
								<td>{ formatValue( p.value ) }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
		</div>
	);
}
