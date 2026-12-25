/**
 * Accessible progress bar with optional shimmer while active. The fill moves
 * with transform only (no width animation), so updates never cause layout.
 */
import { formatNumber } from '../app/formatters';

export default function ProgressBar( {
	value = 0,
	max = 100,
	label,
	showValue = false,
	active = false,
	tone = 'brand',
	size = 'md',
	valueText,
	className = '',
} ) {
	const pct =
		max > 0
			? Math.max( 0, Math.min( 100, ( Number( value ) / max ) * 100 ) )
			: 0;
	return (
		<div
			className={ `hlx-progress hlx-progress--${ tone } hlx-progress--${ size } ${ active ? 'is-active' : '' } ${ className }` }
		>
			{ label || showValue ? (
				<div className="hlx-progress__meta">
					{ label ? (
						<span className="hlx-progress__label">{ label }</span>
					) : (
						<span />
					) }
					{ showValue ? (
						<span className="hlx-progress__value">
							{ formatNumber( Math.round( pct ) ) }%
						</span>
					) : null }
				</div>
			) : null }
			<div
				className="hlx-progress__track"
				role="progressbar"
				aria-valuemin={ 0 }
				aria-valuemax={ 100 }
				aria-valuenow={ Math.round( pct ) }
				aria-valuetext={ valueText }
				aria-label={ label || undefined }
			>
				<div
					className="hlx-progress__fill"
					style={ { '--hlx-pct': pct } }
				/>
			</div>
		</div>
	);
}
