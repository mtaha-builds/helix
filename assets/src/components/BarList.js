/**
 * Horizontal bar list. items: [ { key, label, value, display?, hint?, tone?, to?, params?, onClick? } ]
 * Bars grow from zero (scaleX, staggered) when the list scrolls into view.
 */
import { useRef } from '@wordpress/element';
import { useInView } from './hooks';
import { formatNumber } from '../app/formatters';
import { linkHandler, pageUrl } from '../app/router';

export default function BarList( {
	items = [],
	max,
	label,
	formatValue = formatNumber,
	className = '',
} ) {
	const ref = useRef( null );
	const inView = useInView( ref );
	const top =
		max || Math.max( 1, ...items.map( ( i ) => Number( i.value ) || 0 ) );
	return (
		<ul
			ref={ ref }
			className={
				'hlx-barlist' + ( inView ? ' is-in' : '' ) + ' ' + className
			}
			aria-label={ label }
		>
			{ items.map( ( item, idx ) => {
				const pct = Math.max(
					0,
					Math.min(
						100,
						( ( Number( item.value ) || 0 ) / top ) * 100
					)
				);
				const inner = (
					<>
						<span className="hlx-barlist__bar" aria-hidden="true">
							<span
								className={ `hlx-barlist__fill hlx-fill--${ item.tone || 'brand' }` }
								style={ {
									width: pct + '%',
									'--hlx-i': Math.min( idx, 12 ),
								} }
							/>
						</span>
						<span className="hlx-barlist__label">
							{ item.label }
							{ item.hint ? (
								<span className="hlx-barlist__hint">
									{ item.hint }
								</span>
							) : null }
						</span>
						<span className="hlx-barlist__value">
							{ item.display ?? formatValue( item.value ) }
						</span>
					</>
				);
				let body;
				if ( item.to ) {
					body = (
						<a
							className="hlx-barlist__row"
							href={ pageUrl( item.to, item.params || {} ) }
							onClick={ linkHandler(
								item.to,
								item.params || {}
							) }
						>
							{ inner }
						</a>
					);
				} else if ( item.onClick ) {
					body = (
						<button
							type="button"
							className="hlx-barlist__row"
							onClick={ item.onClick }
						>
							{ inner }
						</button>
					);
				} else {
					body = <div className="hlx-barlist__row">{ inner }</div>;
				}
				return <li key={ item.key || idx }>{ body }</li>;
			} ) }
		</ul>
	);
}
