/**
 * Animated health ring: SVG arc that sweeps from 0, count-up score, a subtle
 * burst when the sweep settles, and a status label with icon.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Icon from './Icon';
import { useCountUp, useId, useInView, useReducedMotion } from './hooks';

const SWEEP_MS = 900;
import { HEALTH_STATUSES } from '../app/labels';

function toneForScore( score ) {
	if ( score === null || score === undefined ) {
		return 'neutral';
	}
	if ( score >= 90 ) {
		return 'success';
	}
	if ( score >= 70 ) {
		return 'warning';
	}
	if ( score >= 50 ) {
		return 'orange';
	}
	return 'danger';
}

export default function HealthRing( {
	score,
	status,
	label,
	size = 168,
	stroke = 14,
	showLabel = true,
	className = '',
} ) {
	const hasScore =
		score !== null && score !== undefined && isFinite( Number( score ) );
	const value = hasScore
		? Math.max( 0, Math.min( 100, Number( score ) ) )
		: 0;
	const rootRef = useRef( null );
	const inView = useInView( rootRef );
	const reduced = useReducedMotion();
	const shown = useCountUp( value, SWEEP_MS, { start: inView } );
	const gradientId = useId( 'hlx-ring' );
	const r = ( size - stroke ) / 2;
	const circ = 2 * Math.PI * r;
	// Until the ring is in view the arc stays empty; then the CSS transition
	// sweeps it to the score (and on later score changes, from the old one).
	const offset = circ * ( 1 - ( inView ? value : 0 ) / 100 );
	const [ burst, setBurst ] = useState( 0 );
	useEffect( () => {
		if ( ! hasScore || ! inView || reduced ) {
			return undefined;
		}
		const t = window.setTimeout(
			() => setBurst( ( b ) => b + 1 ),
			SWEEP_MS - 120
		);
		return () => window.clearTimeout( t );
	}, [ value, hasScore, inView, reduced ] );
	const def = HEALTH_STATUSES[ status ] || HEALTH_STATUSES.unknown;
	const tone =
		status && HEALTH_STATUSES[ status ]
			? def.tone
			: toneForScore( hasScore ? value : null );
	const statusLabel = label || def.label;
	const aria = hasScore
		? sprintf(
				/* translators: 1: score out of 100, 2: status label */
				__( 'Health score: %1$d/100, %2$s', 'helix' ),
				Math.round( value ),
				statusLabel
			)
		: __( 'Health score not available yet', 'helix' );

	return (
		<div
			ref={ rootRef }
			className={ `hlx-ring hlx-ring--${ tone } ${ className }` }
			role="img"
			aria-label={ aria }
		>
			<div
				className="hlx-ring__graphic"
				style={ { width: size, height: size } }
			>
				<svg
					width={ size }
					height={ size }
					viewBox={ `0 0 ${ size } ${ size }` }
					aria-hidden="true"
				>
					<defs>
						<linearGradient
							id={ gradientId }
							x1="0%"
							y1="0%"
							x2="100%"
							y2="100%"
						>
							<stop offset="0%" className="hlx-ring__stop-a" />
							<stop offset="100%" className="hlx-ring__stop-b" />
						</linearGradient>
					</defs>
					<circle
						className="hlx-ring__track"
						cx={ size / 2 }
						cy={ size / 2 }
						r={ r }
						strokeWidth={ stroke }
						fill="none"
					/>
					<circle
						className="hlx-ring__arc"
						cx={ size / 2 }
						cy={ size / 2 }
						r={ r }
						strokeWidth={ stroke }
						fill="none"
						stroke={ `url(#${ gradientId })` }
						strokeLinecap="round"
						strokeDasharray={ circ }
						style={ {
							strokeDashoffset: hasScore ? offset : circ,
						} }
						transform={ `rotate(-90 ${ size / 2 } ${ size / 2 })` }
					/>
				</svg>
				{ burst ? (
					<span
						key={ burst }
						className="hlx-ring__burst"
						aria-hidden="true"
						style={ { '--hlx-ring-stroke': stroke + 'px' } }
					/>
				) : null }
				<div className="hlx-ring__center" aria-hidden="true">
					<span className="hlx-ring__score">
						{ hasScore ? Math.round( shown ) : '–' }
					</span>
					<span className="hlx-ring__max">/100</span>
				</div>
			</div>
			{ showLabel ? (
				<div className="hlx-ring__label" aria-hidden="true">
					<Icon name={ def.icon } size={ 16 } />
					<span>{ statusLabel }</span>
				</div>
			) : null }
		</div>
	);
}
