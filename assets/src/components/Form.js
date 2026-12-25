/**
 * Form controls: SearchInput, Select, Toggle, TextField. All labelled.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Icon from './Icon';
import { useId } from './hooks';

export function SearchInput( {
	value = '',
	onChange,
	onSubmit,
	label = __( 'Search', 'helix' ),
	placeholder,
	debounce = 300,
	className = '',
} ) {
	const id = useId( 'hlx-search' );
	const [ text, setText ] = useState( value );
	const timer = useRef( null );
	useEffect( () => {
		setText( value );
	}, [ value ] );
	useEffect( () => () => window.clearTimeout( timer.current ), [] );
	const emit = ( v ) => {
		window.clearTimeout( timer.current );
		if ( ! onChange ) {
			return;
		}
		if ( debounce ) {
			timer.current = window.setTimeout( () => onChange( v ), debounce );
		} else {
			onChange( v );
		}
	};
	return (
		<form
			role="search"
			className={ 'hlx-search ' + className }
			onSubmit={ ( e ) => {
				e.preventDefault();
				window.clearTimeout( timer.current );
				if ( onChange ) {
					onChange( text );
				}
				if ( onSubmit ) {
					onSubmit( text );
				}
			} }
		>
			<label htmlFor={ id } className="screen-reader-text">
				{ label }
			</label>
			<Icon name="search" size={ 16 } className="hlx-search__icon" />
			<input
				id={ id }
				type="search"
				className="hlx-input hlx-search__input"
				value={ text }
				placeholder={ placeholder || label }
				onChange={ ( e ) => {
					setText( e.target.value );
					emit( e.target.value );
				} }
			/>
			{ text ? (
				<button
					type="button"
					className="hlx-search__clear"
					aria-label={ __( 'Clear search', 'helix' ) }
					onClick={ () => {
						setText( '' );
						window.clearTimeout( timer.current );
						if ( onChange ) {
							onChange( '' );
						}
					} }
				>
					<Icon name="x" size={ 14 } />
				</button>
			) : null }
		</form>
	);
}

export function Select( {
	label,
	value,
	options = [],
	onChange,
	hideLabel = false,
	help,
	disabled = false,
	className = '',
	id: givenId,
	...rest
} ) {
	const auto = useId( 'hlx-select' );
	const id = givenId || auto;
	const helpId = help ? id + '-help' : undefined;
	return (
		<div className={ 'hlx-field hlx-select ' + className }>
			{ label ? (
				<label
					htmlFor={ id }
					className={
						hideLabel ? 'screen-reader-text' : 'hlx-field__label'
					}
				>
					{ label }
				</label>
			) : null }
			<div className="hlx-select__control">
				<select
					id={ id }
					value={ value === null || value === undefined ? '' : value }
					disabled={ disabled }
					aria-describedby={ helpId }
					onChange={ ( e ) => onChange && onChange( e.target.value ) }
					{ ...rest }
				>
					{ options.map( ( o ) => (
						<option
							key={ String( o.value ) }
							value={ o.value }
							disabled={ o.disabled }
						>
							{ o.label }
						</option>
					) ) }
				</select>
				<Icon
					name="chevron-down"
					size={ 16 }
					className="hlx-select__chevron"
				/>
			</div>
			{ help ? (
				<p id={ helpId } className="hlx-field__help">
					{ help }
				</p>
			) : null }
		</div>
	);
}

export function Toggle( {
	label,
	checked = false,
	onChange,
	help,
	disabled = false,
	hideLabel = false,
	className = '',
} ) {
	const id = useId( 'hlx-toggle' );
	const helpId = help ? id + '-help' : undefined;
	return (
		<div
			className={
				'hlx-toggle ' + ( disabled ? 'is-disabled ' : '' ) + className
			}
		>
			<button
				type="button"
				role="switch"
				id={ id }
				aria-checked={ checked ? 'true' : 'false' }
				aria-describedby={ helpId }
				aria-label={ hideLabel ? label : undefined }
				disabled={ disabled }
				className={ 'hlx-toggle__switch' + ( checked ? ' is-on' : '' ) }
				onClick={ () => onChange && onChange( ! checked ) }
			>
				<span className="hlx-toggle__knob" aria-hidden="true" />
			</button>
			{ ! hideLabel ? (
				<div className="hlx-toggle__text">
					<label htmlFor={ id } className="hlx-toggle__label">
						{ label }
					</label>
					{ help ? (
						<p id={ helpId } className="hlx-field__help">
							{ help }
						</p>
					) : null }
				</div>
			) : null }
		</div>
	);
}

export function TextField( {
	label,
	value,
	onChange,
	type = 'text',
	multiline = false,
	rows = 4,
	help,
	error,
	hideLabel = false,
	className = '',
	id: givenId,
	...rest
} ) {
	const auto = useId( 'hlx-field' );
	const id = givenId || auto;
	const helpId = help || error ? id + '-help' : undefined;
	const props = {
		id,
		className: 'hlx-input' + ( error ? ' has-error' : '' ),
		value: value === null || value === undefined ? '' : value,
		onChange: ( e ) => onChange && onChange( e.target.value ),
		'aria-describedby': helpId,
		'aria-invalid': error ? 'true' : undefined,
		...rest,
	};
	return (
		<div className={ 'hlx-field ' + className }>
			{ label ? (
				<label
					htmlFor={ id }
					className={
						hideLabel ? 'screen-reader-text' : 'hlx-field__label'
					}
				>
					{ label }
				</label>
			) : null }
			{ multiline ? (
				<textarea rows={ rows } { ...props } />
			) : (
				<input type={ type } { ...props } />
			) }
			{ error || help ? (
				<p
					id={ helpId }
					className={
						'hlx-field__help' + ( error ? ' is-error' : '' )
					}
				>
					{ error || help }
				</p>
			) : null }
		</div>
	);
}
