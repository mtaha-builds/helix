/**
 * Data table with caption, scoped headers, sortable columns (aria-sort),
 * skeleton loading rows and optional row activation.
 *
 * columns: [ { key, label, sortable?, render?( row ), align?, width?, primary?, className? } ]
 * The `primary` column renders a button when onRowClick is set, so keyboard
 * and screen-reader users get a real control; the whole row is clickable for mouse users.
 */
import { __ } from '@wordpress/i18n';
import Icon from './Icon';
import Skeleton from './Skeleton';

export default function Table( {
	columns = [],
	rows = [],
	rowKey = ( r, i ) => ( r && r.id !== undefined ? r.id : i ),
	caption,
	captionHidden = true,
	sort,
	onSort,
	onRowClick,
	rowLabel,
	loading = false,
	skeletonRows = 5,
	emptyMessage = __( 'Nothing to show.', 'helix' ),
	rowClassName,
	compact = false,
	className = '',
} ) {
	const sortFor = ( col ) => {
		if ( ! sort || sort.key !== col.key ) {
			return 'none';
		}
		return sort.order === 'asc' ? 'ascending' : 'descending';
	};
	const toggleSort = ( col ) => {
		if ( ! onSort ) {
			return;
		}
		const same = sort && sort.key === col.key;
		onSort( {
			key: col.key,
			order: same && sort.order === 'desc' ? 'asc' : 'desc',
		} );
	};

	return (
		<div className={ 'hlx-table-wrap ' + className }>
			<table
				className={
					'hlx-table' +
					( compact ? ' hlx-table--compact' : '' ) +
					( onRowClick ? ' hlx-table--clickable' : '' )
				}
			>
				{ caption ? (
					<caption
						className={
							captionHidden
								? 'screen-reader-text'
								: 'hlx-table__caption'
						}
					>
						{ caption }
					</caption>
				) : null }
				<thead>
					<tr>
						{ columns.map( ( col ) => (
							<th
								key={ col.key }
								scope="col"
								style={
									col.width ? { width: col.width } : undefined
								}
								className={ [
									col.align ? 'is-' + col.align : '',
									col.className || '',
									col.hideSmall ? 'hlx-hide-sm' : '',
								].join( ' ' ) }
								aria-sort={
									col.sortable && onSort
										? sortFor( col )
										: undefined
								}
							>
								{ col.sortable && onSort ? (
									<button
										type="button"
										className="hlx-table__sort"
										onClick={ () => toggleSort( col ) }
									>
										<span>{ col.label }</span>
										<Icon
											name={
												sortFor( col ) === 'none'
													? 'sort'
													: sortFor( col ) ===
														  'ascending'
														? 'arrow-up'
														: 'arrow-down'
											}
											size={ 14 }
										/>
									</button>
								) : col.srOnly ? (
									<span className="screen-reader-text">
										{ col.label }
									</span>
								) : (
									col.label
								) }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ loading && ! rows.length
						? Array.from( { length: skeletonRows } ).map(
								( _, i ) => (
									<tr
										key={ 'sk' + i }
										className="hlx-table__skeleton"
									>
										{ columns.map( ( col ) => (
											<td
												key={ col.key }
												className={
													col.hideSmall
														? 'hlx-hide-sm'
														: ''
												}
											>
												<Skeleton
													height={ 14 }
													width={
														col.primary
															? '80%'
															: '60%'
													}
												/>
											</td>
										) ) }
									</tr>
								)
							)
						: null }
					{ ! loading && ! rows.length ? (
						<tr className="hlx-table__empty">
							<td colSpan={ columns.length }>{ emptyMessage }</td>
						</tr>
					) : null }
					{ rows.map( ( row, i ) => (
						<tr
							key={ rowKey( row, i ) }
							className={
								( rowClassName ? rowClassName( row ) : '' ) +
								( loading ? ' is-stale' : '' )
							}
							onClick={
								onRowClick
									? ( e ) => {
											// Interactive children (incl. the primary button) handle their own clicks.
											if (
												e.target.closest(
													'a, button, input, select, textarea, label'
												)
											) {
												return;
											}
											onRowClick( row, e );
										}
									: undefined
							}
						>
							{ columns.map( ( col ) => {
								const content = col.render
									? col.render( row, i )
									: row[ col.key ];
								const cls = [
									col.align ? 'is-' + col.align : '',
									col.className || '',
									col.hideSmall ? 'hlx-hide-sm' : '',
								].join( ' ' );
								if ( col.primary && onRowClick ) {
									return (
										<td key={ col.key } className={ cls }>
											<button
												type="button"
												className="hlx-table__primary"
												onClick={ ( e ) =>
													onRowClick( row, e )
												}
												title={ rowLabel ? rowLabel( row ) : undefined }
											>
												{ content }
											</button>
										</td>
									);
								}
								return (
									<td key={ col.key } className={ cls }>
										{ content }
									</td>
								);
							} ) }
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
}
