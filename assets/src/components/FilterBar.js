/**
 * FilterBar: search + filter chips (single or multi select) synced to the
 * URL query string, with a "Clear" action.
 *
 * filters: [ { key, label, multiple?, options: [ { value, label, count? } ] } ]
 * values:  { [key]: string | string[] , q?: string }
 *
 * Use useUrlFilters( keys ) to read/write the values from the current route.
 */
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Icon from './Icon';
import { SearchInput } from './Form';
import { Popover } from './Overlay';
import { useRoute, setParams } from '../app/router';

const cx = ( ...parts ) => parts.filter( Boolean ).join( ' ' );

const asList = ( v ) =>
	Array.isArray( v ) ? v : v ? String( v ).split( ',' ).filter( Boolean ) : [];

/** Read filter values from the URL; returns [ values, setValues, clear ]. */
export function useUrlFilters( keys = [], { search = 'q' } = {} ) {
	const route = useRoute();
	const params = route.params || {};
	const values = {};
	keys.forEach( ( k ) => {
		values[ k ] = params[ k ] || '';
	} );
	if ( search ) {
		values[ search ] = params[ search ] || '';
	}
	const set = ( next ) => {
		const out = {};
		Object.keys( next ).forEach( ( k ) => {
			const v = next[ k ];
			out[ k ] = Array.isArray( v ) ? v.join( ',' ) : v;
		} );
		// Changing a filter resets pagination.
		setParams( { ...out, paged: undefined } );
	};
	const clear = () => {
		const out = { paged: undefined };
		keys.forEach( ( k ) => ( out[ k ] = undefined ) );
		if ( search ) {
			out[ search ] = undefined;
		}
		setParams( out );
	};
	return [ values, set, clear ];
}

function FilterChip( { filter, value, onChange } ) {
	const [ open, setOpen ] = useState( false );
	const ref = useRef( null );
	const selected = asList( value );
	const labelFor = ( v ) => {
		const o = filter.options.find( ( x ) => String( x.value ) === v );
		return o ? o.label : v;
	};
	const active = selected.length > 0;
	const summary = ! active
		? null
		: selected.length === 1
		? labelFor( selected[ 0 ] )
		: sprintf(
				/* translators: %d: number of selected values */
				__( '%d selected', 'helix' ),
				selected.length
		  );
	const pick = ( v ) => {
		const s = String( v );
		if ( filter.multiple ) {
			const next = selected.includes( s )
				? selected.filter( ( x ) => x !== s )
				: [ ...selected, s ];
			onChange( next );
		} else {
			onChange( selected[ 0 ] === s ? '' : s );
			setOpen( false );
		}
	};
	return (
		<span className={ cx( 'hlx-chip', active && 'is-active' ) }>
			<button
				ref={ ref }
				type="button"
				className="hlx-chip__btn"
				aria-haspopup="true"
				aria-expanded={ open ? 'true' : 'false' }
				onClick={ () => setOpen( ( o ) => ! o ) }
			>
				<span className="hlx-chip__label">{ filter.label }</span>
				{ summary ? (
					<span className="hlx-chip__value">{ summary }</span>
				) : (
					<Icon name="chevron-down" size={ 12 } />
				) }
			</button>
			{ active ? (
				<button
					type="button"
					className="hlx-chip__clear"
					onClick={ () => onChange( filter.multiple ? [] : '' ) }
					aria-label={ sprintf(
						/* translators: %s: filter name */
						__( 'Clear %s filter', 'helix' ),
						filter.label
					) }
				>
					<Icon name="x" size={ 12 } />
				</button>
			) : null }
			<Popover
				open={ open }
				onClose={ () => setOpen( false ) }
				anchorRef={ ref }
				label={ filter.label }
				className="hlx-chip__pop"
			>
				<ul className="hlx-chip__options" role="listbox" aria-multiselectable={ filter.multiple ? 'true' : undefined } aria-label={ filter.label }>
					{ filter.options.map( ( o ) => {
						const on = selected.includes( String( o.value ) );
						return (
							<li key={ String( o.value ) }>
								<button
									type="button"
									role="option"
									aria-selected={ on ? 'true' : 'false' }
									className={ cx( 'hlx-chip__option', on && 'is-on' ) }
									onClick={ () => pick( o.value ) }
								>
									<span className="hlx-chip__check" aria-hidden="true">
										{ on ? <Icon name="check" size={ 14 } /> : null }
									</span>
									<span className="hlx-chip__optlabel">{ o.label }</span>
									{ o.count !== undefined ? (
										<span className="hlx-chip__count">{ o.count }</span>
									) : null }
								</button>
							</li>
						);
					} ) }
				</ul>
			</Popover>
		</span>
	);
}

export default function FilterBar( {
	filters = [],
	values = {},
	onChange,
	onClear,
	search = true,
	searchKey = 'q',
	searchPlaceholder = __( 'Filter…', 'helix' ),
	actions,
	resultCount,
	className = '',
} ) {
	const anyActive =
		filters.some( ( f ) => asList( values[ f.key ] ).length ) ||
		( search && values[ searchKey ] );
	return (
		<div className={ cx( 'hlx-filterbar', className ) }>
			{ search ? (
				<SearchInput
					value={ values[ searchKey ] || '' }
					onChange={ ( v ) => onChange( { [ searchKey ]: v } ) }
					placeholder={ searchPlaceholder }
					className="hlx-filterbar__search"
				/>
			) : null }
			<div className="hlx-filterbar__chips">
				{ filters.map( ( f ) => (
					<FilterChip
						key={ f.key }
						filter={ f }
						value={ values[ f.key ] }
						onChange={ ( v ) => onChange( { [ f.key ]: v } ) }
					/>
				) ) }
				{ anyActive && onClear ? (
					<button type="button" className="hlx-filterbar__clear" onClick={ onClear }>
						{ __( 'Clear filters', 'helix' ) }
					</button>
				) : null }
			</div>
			<div className="hlx-filterbar__end">
				{ resultCount !== undefined ? (
					<span className="hlx-filterbar__count" role="status">
						{ sprintf(
							/* translators: %s: number of results */
							__( '%s results', 'helix' ),
							resultCount
						) }
					</span>
				) : null }
				{ actions }
			</div>
		</div>
	);
}
