/**
 * Button, IconButton and Link. Pass `to` (page key) + `params` to render an
 * in-app link with a real href (modified clicks open a new tab normally).
 */
import { forwardRef } from '@wordpress/element';
import Icon from './Icon';
import { linkHandler, pageUrl } from '../app/router';

function classes( variant, size, extra, block ) {
	return [
		'hlx-btn',
		'hlx-btn--' + variant,
		'hlx-btn--' + size,
		block ? 'hlx-btn--block' : '',
		extra,
	]
		.filter( Boolean )
		.join( ' ' );
}

export const Button = forwardRef( function Button(
	{
		variant = 'secondary',
		size = 'md',
		icon,
		iconRight,
		loading = false,
		disabled = false,
		block = false,
		href,
		to,
		params,
		className = '',
		type = 'button',
		onClick,
		children,
		...rest
	},
	ref
) {
	const cls = classes( variant, size, className, block );
	const inner = (
		<>
			{ loading ? (
				<span className="hlx-spinner" aria-hidden="true" />
			) : icon ? (
				<Icon name={ icon } size={ size === 'sm' ? 16 : 18 } />
			) : null }
			{ children ? (
				<span className="hlx-btn__label">{ children }</span>
			) : null }
			{ iconRight ? (
				<Icon name={ iconRight } size={ size === 'sm' ? 16 : 18 } />
			) : null }
		</>
	);
	if ( ( to || href ) && ! disabled ) {
		const url = to ? pageUrl( to, params || {} ) : href;
		const handle = ( e ) => {
			if ( onClick ) {
				onClick( e );
			}
			if ( to ) {
				linkHandler( to, params || {} )( e );
			}
		};
		return (
			<a
				ref={ ref }
				className={ cls }
				href={ url }
				onClick={ handle }
				{ ...rest }
			>
				{ inner }
			</a>
		);
	}
	return (
		<button
			ref={ ref }
			type={ type }
			className={ cls }
			disabled={ disabled || loading }
			aria-busy={ loading ? 'true' : undefined }
			onClick={ onClick }
			{ ...rest }
		>
			{ inner }
		</button>
	);
} );

export const IconButton = forwardRef( function IconButton(
	{ icon, label, size = 'md', variant = 'ghost', className = '', ...rest },
	ref
) {
	return (
		<Button
			ref={ ref }
			variant={ variant }
			size={ size }
			className={ 'hlx-btn--icon ' + className }
			aria-label={ label }
			title={ label }
			icon={ icon }
			{ ...rest }
		/>
	);
} );

export function Link( {
	to,
	params,
	href,
	className = '',
	children,
	onClick,
	...rest
} ) {
	const url = to ? pageUrl( to, params || {} ) : href;
	return (
		<a
			className={ 'hlx-link ' + className }
			href={ url }
			onClick={ ( e ) => {
				if ( onClick ) {
					onClick( e );
				}
				if ( to ) {
					linkHandler( to, params || {} )( e );
				}
			} }
			{ ...rest }
		>
			{ children }
		</a>
	);
}

export default Button;
