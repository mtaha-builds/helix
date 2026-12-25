/**
 * Skeleton placeholders (shimmer is disabled under prefers-reduced-motion).
 */
import { __ } from '@wordpress/i18n';

export default function Skeleton( {
	width = '100%',
	height = 14,
	radius,
	circle = false,
	lines = 0,
	className = '',
} ) {
	if ( lines > 0 ) {
		return (
			<span
				className={ 'hlx-skeleton-lines ' + className }
				aria-hidden="true"
			>
				{ Array.from( { length: lines } ).map( ( _, i ) => (
					<span
						key={ i }
						className="hlx-skeleton"
						style={ {
							width: i === lines - 1 ? '62%' : '100%',
							height,
						} }
					/>
				) ) }
			</span>
		);
	}
	return (
		<span
			className={
				'hlx-skeleton ' +
				( circle ? 'hlx-skeleton--circle ' : '' ) +
				className
			}
			style={ {
				width: circle ? height : width,
				height,
				borderRadius: radius,
			} }
			aria-hidden="true"
		/>
	);
}

export function SkeletonCard( { lines = 3, height = 'auto', className = '' } ) {
	return (
		<div
			className={
				'hlx-card hlx-card--pad-md hlx-skeleton-card ' + className
			}
			style={ { minHeight: height } }
		>
			<Skeleton width="40%" height={ 16 } />
			<div style={ { height: 16 } } />
			<Skeleton lines={ lines } height={ 12 } />
		</div>
	);
}

export function LoadingPage( {
	label = __( 'Loading page…', 'helix' ),
} ) {
	return (
		<div className="hlx-loading-page" role="status" aria-live="polite">
			<span className="screen-reader-text">{ label }</span>
			<div className="hlx-loading-page__header">
				<Skeleton width={ 48 } height={ 48 } radius={ 14 } />
				<div style={ { flex: 1 } }>
					<Skeleton width="30%" height={ 22 } />
					<div style={ { height: 10 } } />
					<Skeleton width="55%" height={ 14 } />
				</div>
			</div>
			<div className="hlx-grid hlx-grid--4">
				<SkeletonCard lines={ 2 } />
				<SkeletonCard lines={ 2 } />
				<SkeletonCard lines={ 2 } />
				<SkeletonCard lines={ 2 } />
			</div>
			<SkeletonCard lines={ 6 } />
		</div>
	);
}

/** Content-shaped placeholder shown while a lazy route chunk loads. */
export const RouteSkeleton = LoadingPage;
