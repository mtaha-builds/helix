/**
 * Summary statistic card with icon, count-up value, hint and optional sparkline.
 * Clickable when `to` (page key) or `onClick` is given.
 */
import { useRef } from '@wordpress/element';
import Icon from './Icon';
import Sparkline from './Sparkline';
import Skeleton from './Skeleton';
import { useCountUp, useInView } from './hooks';
import { formatNumber } from '../app/formatters';
import { linkHandler, pageUrl } from '../app/router';

export default function StatCard( {
	label,
	value,
	suffix,
	icon,
	tone = 'brand',
	hint,
	trend,
	to,
	params,
	onClick,
	loading = false,
	actionLabel,
	className = '',
	style,
} ) {
	const numeric = typeof value === 'number' && isFinite( value );
	const ref = useRef( null );
	const inView = useInView( ref );
	const shown = useCountUp( numeric ? value : 0, 800, { start: inView } );
	const display = numeric
		? formatNumber( Math.round( shown ) )
		: ( value ?? '—' );
	const body = (
		<>
			<div className="hlx-stat__top">
				{ icon ? (
					<span className={ `hlx-stat__icon hlx-tone--${ tone }` }>
						<Icon name={ icon } size={ 20 } />
					</span>
				) : null }
				<span className="hlx-stat__label">{ label }</span>
				{ to || onClick ? (
					<Icon
						name="arrow-right"
						size={ 16 }
						className="hlx-stat__go"
					/>
				) : null }
			</div>
			<div className="hlx-stat__value">
				{ loading ? (
					<Skeleton width="60%" height={ 32 } />
				) : (
					<>
						<span className="hlx-stat__number">
							<span aria-hidden={ numeric ? 'true' : undefined }>
								{ display }
							</span>
							{ numeric ? (
								<span className="screen-reader-text">
									{ formatNumber( Math.round( value ) ) }
								</span>
							) : null }
						</span>
						{ suffix ? (
							<span className="hlx-stat__suffix">{ suffix }</span>
						) : null }
					</>
				) }
			</div>
			<div className="hlx-stat__bottom">
				{ hint ? (
					<span className="hlx-stat__hint">{ hint }</span>
				) : (
					<span />
				) }
				{ trend && trend.length > 1 ? (
					<Sparkline
						data={ trend }
						tone={ tone }
						width={ 88 }
						height={ 28 }
					/>
				) : null }
			</div>
			{ actionLabel ? (
				<span className="screen-reader-text">
					{ ' ' + actionLabel }
				</span>
			) : null }
		</>
	);
	const cls = `hlx-card hlx-stat hlx-stat--${ tone } ${ to || onClick ? 'hlx-card--interactive' : '' } ${ className }`;
	if ( to ) {
		return (
			<a
				ref={ ref }
				className={ cls }
				style={ style }
				href={ pageUrl( to, params || {} ) }
				onClick={ linkHandler( to, params || {} ) }
			>
				{ body }
			</a>
		);
	}
	if ( onClick ) {
		return (
			<button
				ref={ ref }
				type="button"
				className={ cls }
				style={ style }
				onClick={ onClick }
			>
				{ body }
			</button>
		);
	}
	return (
		<div ref={ ref } className={ cls } style={ style }>
			{ body }
		</div>
	);
}
