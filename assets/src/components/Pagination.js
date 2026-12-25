/**
 * Pagination with previous/next and numbered pages (with ellipses).
 */
import { __, sprintf } from '@wordpress/i18n';
import Icon from './Icon';
import { formatNumber } from '../app/formatters';

function range( page, pages ) {
	const out = [];
	const add = ( n ) => out.push( n );
	const win = 1;
	for ( let n = 1; n <= pages; n++ ) {
		if (
			n === 1 ||
			n === pages ||
			( n >= page - win && n <= page + win )
		) {
			add( n );
		} else if ( out[ out.length - 1 ] !== '…' ) {
			add( '…' );
		}
	}
	return out;
}

export default function Pagination( {
	page = 1,
	pages = 1,
	total,
	perPage,
	onChange,
	label,
	className = '',
} ) {
	if ( ! pages || pages <= 1 ) {
		return total !== undefined ? (
			<div className={ 'hlx-pagination ' + className }>
				<span className="hlx-pagination__summary">
					{ sprintf(
						/* translators: %s: number of items */
						__( '%s items', 'helix' ),
						formatNumber( total || 0 )
					) }
				</span>
			</div>
		) : null;
	}
	const from = perPage ? ( page - 1 ) * perPage + 1 : null;
	const to =
		perPage && total !== undefined
			? Math.min( total, page * perPage )
			: null;
	return (
		<nav
			className={ 'hlx-pagination ' + className }
			aria-label={ label || __( 'Pagination', 'helix' ) }
		>
			{ from && to ? (
				<span className="hlx-pagination__summary">
					{ sprintf(
						/* translators: 1: first item, 2: last item, 3: total */
						__( '%1$s–%2$s of %3$s', 'helix' ),
						formatNumber( from ),
						formatNumber( to ),
						formatNumber( total )
					) }
				</span>
			) : (
				<span />
			) }
			<ul className="hlx-pagination__list">
				<li>
					<button
						type="button"
						className="hlx-page-btn"
						disabled={ page <= 1 }
						onClick={ () => onChange( page - 1 ) }
						aria-label={ __( 'Previous page', 'helix' ) }
					>
						<Icon name="chevron-left" size={ 16 } />
					</button>
				</li>
				{ range( page, pages ).map( ( n, i ) => (
					<li key={ i }>
						{ n === '…' ? (
							<span className="hlx-page-gap" aria-hidden="true">
								…
							</span>
						) : (
							<button
								type="button"
								className={
									'hlx-page-btn' +
									( n === page ? ' is-current' : '' )
								}
								aria-current={ n === page ? 'page' : undefined }
								onClick={ () => onChange( n ) }
								aria-label={ sprintf(
									/* translators: %d: page number */
									__( 'Page %d', 'helix' ),
									n
								) }
							>
								{ n }
							</button>
						) }
					</li>
				) ) }
				<li>
					<button
						type="button"
						className="hlx-page-btn"
						disabled={ page >= pages }
						onClick={ () => onChange( page + 1 ) }
						aria-label={ __( 'Next page', 'helix' ) }
					>
						<Icon name="chevron-right" size={ 16 } />
					</button>
				</li>
			</ul>
		</nav>
	);
}
