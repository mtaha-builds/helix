/**
 * Empty state with an icon tile, and an error state with retry.
 */
import { __ } from '@wordpress/i18n';
import Button from './Button';
import Icon from './Icon';
import { errorMessage } from '../app/api';

const ART_ICONS = {
	success: 'check-circle',
	search: 'search',
	scan: 'scan',
	error: 'alert-circle',
	history: 'history',
	empty: 'inbox',
};

/**
 * A quiet icon tile instead of an illustration: calm, consistent and the
 * same in light and dark.
 *
 * @param {Object} props
 * @param {string} props.name Illustration key or icon name.
 */
function Illustration( { name } ) {
	const icon = ART_ICONS[ name ] || name || 'inbox';
	return (
		<span
			className={
				'hlx-empty__art hlx-empty__tile' +
				( name === 'error' ? ' is-error' : '' ) +
				( name === 'success' ? ' is-success' : '' )
			}
			aria-hidden="true"
		>
			<Icon name={ icon } size={ 20 } />
		</span>
	);
}

export default function EmptyState( {
	title,
	headingLevel = 3,
	description,
	illustration = 'empty',
	action,
	secondary,
	compact = false,
	className = '',
	children,
} ) {
	return (
		<div
			className={
				'hlx-empty' +
				( compact ? ' hlx-empty--compact' : '' ) +
				' ' +
				className
			}
		>
			<Illustration name={ illustration } />
			{ title ? (
				<EmptyHeading level={ headingLevel }>{ title }</EmptyHeading>
			) : null }
			{ description ? (
				<p className="hlx-empty__desc">{ description }</p>
			) : null }
			{ children }
			{ action || secondary ? (
				<div className="hlx-empty__actions">
					{ action }
					{ secondary }
				</div>
			) : null }
		</div>
	);
}

export function ErrorState( {
	error,
	title = __( 'Something went wrong', 'helix' ),
	onRetry,
	compact = false,
} ) {
	return (
		<EmptyState
			illustration="error"
			compact={ compact }
			title={ title }
			description={ errorMessage(
				error,
				__( 'The request failed. Please try again.', 'helix' )
			) }
			action={
				onRetry ? (
					<Button
						variant="secondary"
						icon="refresh"
						onClick={ () => onRetry() }
					>
						{ __( 'Try again', 'helix' ) }
					</Button>
				) : null
			}
		/>
	);
}

function EmptyHeading( { level, children } ) {
	const H = 'h' + Math.min( 6, Math.max( 2, Number( level ) || 3 ) );
	return <H className="hlx-empty__title">{ children }</H>;
}
