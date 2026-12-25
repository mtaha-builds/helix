/**
 * DataTable: sticky header, sortable columns (aria-sort), optional row
 * selection, numeric alignment, skeleton loading, empty state, client or
 * server pagination.
 *
 * columns: [ { key, label, sortable?, numeric?, align?, width?, render?( row ),
 *              sortValue?( row ), primary?, hideLabel? } ]
 * sort:    { key, order: 'asc'|'desc' } (controlled) or omit for client sort.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Icon from './Icon';
import Skeleton from './Skeleton';
import Pagination from './Pagination';

const cx = ( ...parts ) => parts.filter( Boolean ).join( ' ' );

function cmp( a, b ) {
	if ( a === b ) {
		return 0;
	}
	if ( a === null || a === undefined || a === '' ) {
		return 1;
	}
	if ( b === null || b === undefined || b === '' ) {
		return -1;
	}
	if ( typeof a === 'number' && typeof b === 'number' ) {
		return a - b;
	}
	return String( a ).localeCompare( String( b ), undefined, {
		numeric: true,
		sensitivity: 'base',
	} );
}

export default function DataTable( {
	columns = [],
	rows = [],
	rowKey = ( r, i ) => ( r && r.id !== undefined ? r.id : i ),
	caption,
	sort: controlledSort,
	onSort,
	defaultSort,
	selectable = false,
	selected = [],
	onSelect,
	onRowClick,
	rowLabel,
	loading = false,
	skeletonRows = 6,
	empty,
	page,
	perPage,
	total,
	onPage,
	maxHeight,
	density = 'default',
	rowClassName,
	className = '',
} ) {
	const [ innerSort, setInnerSort ] = useState( defaultSort || null );
	const [ innerPage, setInnerPage ] = useState( 1 );
	const sort = controlledSort !== undefined ? controlledSort : innerSort;
	const serverSort = !! onSort && controlledSort !== undefined;

	const sorted = useMemo( () => {
		if ( serverSort || ! sort || ! sort.key ) {
			return rows;
		}
		const col = columns.find( ( c ) => c.key === sort.key );
		const get = ( r ) =>
			col && col.sortValue ? col.sortValue( r ) : r[ sort.key ];
		const out = rows.slice().sort( ( a, b ) => cmp( get( a ), get( b ) ) );
		return sort.order === 'desc' ? out.reverse() : out;
	}, [ rows, sort, columns, serverSort ] );

	// Client pagination when perPage is set but no total/onPage.
	const clientPaged = perPage && ! onPage;
	const curPage = clientPaged ? innerPage : page || 1;
	const visible = clientPaged
		? sorted.slice( ( curPage - 1 ) * perPage, curPage * perPage )
		: sorted;
	const totalCount = clientPaged ? sorted.length : total;

	const toggleSort = ( col ) => {
		const same = sort && sort.key === col.key;
		const next = {
			key: col.key,
			order: same && sort.order === 'desc' ? 'asc' : same ? 'desc' : col.numeric ? 'desc' : 'asc',
		};
		if ( onSort ) {
			onSort( next );
		}
		if ( controlledSort === undefined ) {
			setInnerSort( next );
		}
	};
	const keys = visible.map( ( r, i ) => rowKey( r, i ) );
	const selSet = new Set( selected );
	const allOn = keys.length > 0 && keys.every( ( k ) => selSet.has( k ) );
	const someOn = keys.some( ( k ) => selSet.has( k ) );
	const toggleAll = () => {
		if ( ! onSelect ) {
			return;
		}
		if ( allOn ) {
			onSelect( selected.filter( ( k ) => ! keys.includes( k ) ) );
		} else {
			onSelect( Array.from( new Set( [ ...selected, ...keys ] ) ) );
		}
	};
	const toggleOne = ( k ) => {
		if ( ! onSelect ) {
			return;
		}
		onSelect( selSet.has( k ) ? selected.filter( ( x ) => x !== k ) : [ ...selected, k ] );
	};
	const ariaSort = ( col ) =>
		! sort || sort.key !== col.key
			? 'none'
			: sort.order === 'asc'
			? 'ascending'
			: 'descending';
	const colCount = columns.length + ( selectable ? 1 : 0 );

	let body;
	if ( loading ) {
		body = Array.from( { length: skeletonRows } ).map( ( _, i ) => (
			<tr key={ 'sk' + i } className="hlx-dt__row is-skeleton">
				{ selectable ? <td className="hlx-dt__sel" /> : null }
				{ columns.map( ( c, j ) => (
					<td key={ c.key } className={ cx( c.numeric && 'is-num' ) }>
						<Skeleton width={ c.numeric ? 40 : j === 0 ? '70%' : '50%' } height={ 12 } />
					</td>
				) ) }
			</tr>
		) );
	} else if ( ! visible.length ) {
		body = (
			<tr>
				<td colSpan={ colCount } className="hlx-dt__empty">
					{ empty || __( 'Nothing to show.', 'helix' ) }
				</td>
			</tr>
		);
	} else {
		body = visible.map( ( row, i ) => {
			const k = keys[ i ];
			const on = selSet.has( k );
			return (
				<tr
					key={ k }
					className={ cx(
						'hlx-dt__row',
						on && 'is-selected',
						onRowClick && 'is-clickable',
						rowClassName && rowClassName( row )
					) }
					onClick={
						onRowClick
							? ( e ) => {
									if ( e.target.closest( 'button, a, input, label' ) ) {
										return;
									}
									onRowClick( row );
							  }
							: undefined
					}
				>
					{ selectable ? (
						<td className="hlx-dt__sel">
							<input
								type="checkbox"
								className="hlx-checkbox__input"
								checked={ on }
								onChange={ () => toggleOne( k ) }
								aria-label={ sprintf(
									/* translators: %s: row label */
									__( 'Select %s', 'helix' ),
									rowLabel ? rowLabel( row ) : String( k )
								) }
							/>
						</td>
					) : null }
					{ columns.map( ( c ) => {
						const content = c.render ? c.render( row ) : row[ c.key ];
						return (
							<td
								key={ c.key }
								className={ cx(
									c.numeric && 'is-num',
									c.align && 'is-' + c.align,
									c.primary && 'is-primary',
									c.className
								) }
							>
								{ c.primary && onRowClick ? (
									<button
										type="button"
										className="hlx-dt__link"
										onClick={ () => onRowClick( row ) }
									>
										{ content }
									</button>
								) : (
									content
								) }
							</td>
						);
					} ) }
				</tr>
			);
		} );
	}

	return (
		<div className={ cx( 'hlx-dt', 'hlx-dt--' + density, className ) }>
			<div className="hlx-dt__scroll" style={ maxHeight ? { maxHeight } : undefined }>
				<table className="hlx-dt__table" aria-busy={ loading ? 'true' : undefined }>
					{ caption ? <caption className="screen-reader-text">{ caption }</caption> : null }
					<thead>
						<tr>
							{ selectable ? (
								<th className="hlx-dt__sel" scope="col">
									<input
										type="checkbox"
										className="hlx-checkbox__input"
										checked={ allOn }
										ref={ ( el ) => {
											if ( el ) {
												el.indeterminate = someOn && ! allOn;
											}
										} }
										onChange={ toggleAll }
										aria-label={ __( 'Select all rows', 'helix' ) }
									/>
								</th>
							) : null }
							{ columns.map( ( c ) => (
								<th
									key={ c.key }
									scope="col"
									style={ c.width ? { width: c.width } : undefined }
									className={ cx( c.numeric && 'is-num', c.align && 'is-' + c.align ) }
									aria-sort={ c.sortable ? ariaSort( c ) : undefined }
								>
									{ c.sortable ? (
										<button
											type="button"
											className={ cx(
												'hlx-dt__sort',
												sort && sort.key === c.key && 'is-active'
											) }
											onClick={ () => toggleSort( c ) }
										>
											<span className={ c.hideLabel ? 'screen-reader-text' : undefined }>
												{ c.label }
											</span>
											<Icon
												name={
													sort && sort.key === c.key
														? sort.order === 'asc'
															? 'arrow-up'
															: 'arrow-down'
														: 'sort'
												}
												size={ 12 }
											/>
										</button>
									) : (
										<span className={ c.hideLabel ? 'screen-reader-text' : undefined }>
											{ c.label }
										</span>
									) }
								</th>
							) ) }
						</tr>
					</thead>
					<tbody>{ body }</tbody>
				</table>
			</div>
			{ perPage && totalCount > perPage ? (
				<div className="hlx-dt__footer">
					<Pagination
						page={ curPage }
						perPage={ perPage }
						pages={ Math.ceil( totalCount / perPage ) }
						total={ totalCount }
						onChange={ clientPaged ? setInnerPage : onPage }
					/>
				</div>
			) : null }
		</div>
	);
}
