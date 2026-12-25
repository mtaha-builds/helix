/**
 * Card and CardHeader.
 */
import Icon from './Icon';

export function Card( {
	as: Tag = 'div',
	className = '',
	padding = 'md',
	interactive = false,
	tone,
	style,
	children,
	...rest
} ) {
	const cls = [
		'hlx-card',
		'hlx-card--pad-' + padding,
		interactive ? 'hlx-card--interactive' : '',
		tone ? 'hlx-card--' + tone : '',
		className,
	]
		.filter( Boolean )
		.join( ' ' );
	return (
		<Tag className={ cls } style={ style } { ...rest }>
			{ children }
		</Tag>
	);
}

export function CardHeader( {
	title,
	subtitle,
	icon,
	iconTone,
	actions,
	level = 2,
	id,
	className = '',
	children,
} ) {
	const H = 'h' + Math.min( 6, Math.max( 2, level ) );
	return (
		<div className={ 'hlx-card__header ' + className }>
			{ icon ? (
				<span
					className={
						'hlx-card__icon' +
						( iconTone ? ' hlx-tone--' + iconTone : '' )
					}
				>
					<Icon name={ icon } size={ 18 } />
				</span>
			) : null }
			<div className="hlx-card__heading">
				{ title ? (
					<H className="hlx-card__title" id={ id }>
						{ title }
					</H>
				) : null }
				{ subtitle ? (
					<p className="hlx-card__subtitle">{ subtitle }</p>
				) : null }
				{ children }
			</div>
			{ actions ? (
				<div className="hlx-card__actions">{ actions }</div>
			) : null }
		</div>
	);
}

export default Card;
