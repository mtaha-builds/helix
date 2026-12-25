/**
 * Design system v2 primitives: Kbd, Tag, GradeChip, EarlyAccessTag, Callout,
 * Stack, Grid, Avatar, CopyButton, SegmentedControl, Checkbox, Switch, Input,
 * Textarea, SearchField, ScoreRing, StackedBar.
 */
import { useRef, useState, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Icon from './Icon';
import { useId } from './hooks';
import { Toggle, SearchInput } from './Form';

const cx = ( ...parts ) => parts.filter( Boolean ).join( ' ' );

/** Keyboard key hint. keys: 'mod+k' | [ 'g', 'i' ] | 'Esc'. */
export function Kbd( { keys, children, className = '' } ) {
	const isMac =
		typeof navigator !== 'undefined' &&
		/Mac|iPhone|iPad/.test( navigator.platform || '' );
	const list = children
		? [ children ]
		: ( Array.isArray( keys ) ? keys : String( keys || '' ).split( '+' ) )
				.filter( Boolean )
				.map( ( k ) => {
					const low = String( k ).toLowerCase();
					if ( low === 'mod' ) {
						return isMac ? '⌘' : 'Ctrl';
					}
					if ( low === 'shift' ) {
						return isMac ? '⇧' : 'Shift';
					}
					if ( low === 'alt' ) {
						return isMac ? '⌥' : 'Alt';
					}
					if ( low === 'enter' ) {
						return '↵';
					}
					if ( low === 'esc' ) {
						return 'Esc';
					}
					return k.length === 1 ? k.toUpperCase() : k;
				} );
	return (
		<span className={ cx( 'hlx-kbd-group', className ) }>
			{ list.map( ( k, i ) => (
				<kbd key={ i } className="hlx-kbd">
					{ k }
				</kbd>
			) ) }
		</span>
	);
}

/** Neutral or toned tag. tone: neutral|brand|success|warning|orange|danger|info. */
export function Tag( {
	tone = 'neutral',
	icon,
	dot = false,
	onRemove,
	removeLabel,
	className = '',
	children,
} ) {
	return (
		<span className={ cx( 'hlx-tag', 'hlx-tag--' + tone, className ) }>
			{ dot ? <span className="hlx-tag__dot" aria-hidden="true" /> : null }
			{ icon ? <Icon name={ icon } size={ 12 } /> : null }
			<span className="hlx-tag__text">{ children }</span>
			{ onRemove ? (
				<button
					type="button"
					className="hlx-tag__remove"
					onClick={ onRemove }
					aria-label={
						removeLabel ||
						sprintf(
							/* translators: %s: tag label */
							__( 'Remove %s', 'helix' ),
							typeof children === 'string' ? children : ''
						)
					}
				>
					<Icon name="x" size={ 12 } />
				</button>
			) : null }
		</span>
	);
}

/** Small neutral "Early access" tag for early-access features. */
export function EarlyAccessTag( { className = '' } ) {
	return (
		<Tag tone="neutral" className={ cx( 'hlx-tag--early', className ) }>
			{ __( 'Early access', 'helix' ) }
		</Tag>
	);
}

const GRADE_TONES = {
	'A+': 'success',
	A: 'success',
	B: 'brand',
	C: 'warning',
	D: 'orange',
	E: 'danger',
	F: 'danger',
};

/** Letter grade chip (A+ … F). size: sm|md|lg. */
export function GradeChip( {
	grade,
	score,
	size = 'md',
	label,
	className = '',
} ) {
	const g = grade ? String( grade ).toUpperCase() : '–';
	const tone = GRADE_TONES[ g ] || 'neutral';
	const text =
		label ||
		( score !== undefined && score !== null
			? sprintf(
					/* translators: 1: grade, 2: score */
					__( 'Grade %1$s, score %2$s of 100', 'helix' ),
					g,
					score
			  )
			: sprintf(
					/* translators: %s: grade */
					__( 'Grade %s', 'helix' ),
					g
			  ) );
	return (
		<span
			className={ cx(
				'hlx-grade',
				'hlx-grade--' + tone,
				'hlx-grade--' + size,
				className
			) }
			role="img"
			aria-label={ text }
			title={ text }
		>
			{ g }
		</span>
	);
}

/** Inline message. tone: info|success|warning|danger|neutral. */
export function Callout( {
	tone = 'info',
	title,
	icon,
	action,
	className = '',
	children,
} ) {
	const icons = {
		info: 'info',
		success: 'check-circle',
		warning: 'alert-triangle',
		danger: 'alert-octagon',
		neutral: 'info',
	};
	return (
		<div
			className={ cx( 'hlx-callout', 'hlx-callout--' + tone, className ) }
			role={ tone === 'danger' ? 'alert' : undefined }
		>
			<Icon
				name={ icon || icons[ tone ] || 'info' }
				size={ 16 }
				className="hlx-callout__icon"
			/>
			<div className="hlx-callout__body">
				{ title ? (
					<div className="hlx-callout__title">{ title }</div>
				) : null }
				{ children ? (
					<div className="hlx-callout__text">{ children }</div>
				) : null }
			</div>
			{ action ? (
				<div className="hlx-callout__action">{ action }</div>
			) : null }
		</div>
	);
}

/** Flex stack. direction: column|row; gap: 1..12 (× 4px). */
export function Stack( {
	direction = 'column',
	gap = 3,
	align,
	justify,
	wrap = false,
	as: Tag_ = 'div',
	className = '',
	style,
	children,
	...rest
} ) {
	return (
		<Tag_
			className={ cx( 'hlx-stack', className ) }
			style={ {
				display: 'flex',
				flexDirection: direction,
				gap: gap * 4 + 'px',
				alignItems: align,
				justifyContent: justify,
				flexWrap: wrap ? 'wrap' : undefined,
				...( style || {} ),
			} }
			{ ...rest }
		>
			{ children }
		</Tag_>
	);
}

/** CSS grid. columns: number (equal) or template string; min: auto-fill min width. */
export function Grid( {
	columns = 3,
	min,
	gap = 4,
	className = '',
	style,
	children,
	...rest
} ) {
	let template;
	if ( min ) {
		template = `repeat(auto-fill, minmax(${
			typeof min === 'number' ? min + 'px' : min
		}, 1fr))`;
	} else if ( typeof columns === 'number' ) {
		template = `repeat(${ columns }, minmax(0, 1fr))`;
	} else {
		template = columns;
	}
	return (
		<div
			className={ cx( 'hlx-grid', className ) }
			style={ {
				display: 'grid',
				gridTemplateColumns: template,
				gap: gap * 4 + 'px',
				...( style || {} ),
			} }
			{ ...rest }
		>
			{ children }
		</div>
	);
}

/** Initials avatar (no external images unless src given). */
export function Avatar( { name = '', src, size = 24, className = '' } ) {
	const initials =
		String( name )
			.trim()
			.split( /\s+/ )
			.slice( 0, 2 )
			.map( ( w ) => w.charAt( 0 ).toUpperCase() )
			.join( '' ) || '?';
	const style = { width: size, height: size, fontSize: size * 0.42 };
	if ( src ) {
		return (
			<img
				className={ cx( 'hlx-avatar', className ) }
				src={ src }
				alt={ name }
				style={ style }
			/>
		);
	}
	return (
		<span
			className={ cx( 'hlx-avatar', className ) }
			style={ style }
			role="img"
			aria-label={ name }
		>
			{ initials }
		</span>
	);
}

/** Copies `text` to the clipboard and confirms inline for 1.5s. */
export function CopyButton( {
	text,
	label = __( 'Copy', 'helix' ),
	copiedLabel = __( 'Copied', 'helix' ),
	showLabel = false,
	size = 'sm',
	className = '',
} ) {
	const [ done, setDone ] = useState( false );
	const timer = useRef( null );
	useEffect( () => () => window.clearTimeout( timer.current ), [] );
	const copy = () => {
		const value = typeof text === 'function' ? text() : String( text );
		const ok = () => {
			setDone( true );
			window.clearTimeout( timer.current );
			timer.current = window.setTimeout( () => setDone( false ), 1500 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( value ).then( ok, () => {} );
			return;
		}
		const ta = document.createElement( 'textarea' );
		ta.value = value;
		ta.setAttribute( 'readonly', '' );
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild( ta );
		ta.select();
		try {
			document.execCommand( 'copy' );
			ok();
		} catch ( e ) {}
		document.body.removeChild( ta );
	};
	return (
		<button
			type="button"
			className={ cx(
				'hlx-copy',
				'hlx-copy--' + size,
				done && 'is-done',
				className
			) }
			onClick={ copy }
			aria-label={ showLabel ? undefined : done ? copiedLabel : label }
			title={ done ? copiedLabel : label }
		>
			<Icon name={ done ? 'check' : 'copy' } size={ 14 } />
			{ showLabel ? <span>{ done ? copiedLabel : label }</span> : null }
			<span className="screen-reader-text" role="status">
				{ done ? copiedLabel : '' }
			</span>
		</button>
	);
}

/**
 * Segmented control (radio group).
 * options: [ { value, label, icon? } ]
 */
export function SegmentedControl( {
	options = [],
	value,
	onChange,
	label,
	size = 'md',
	className = '',
} ) {
	const refs = useRef( [] );
	const index = Math.max(
		0,
		options.findIndex( ( o ) => o.value === value )
	);
	const onKey = ( e ) => {
		let next = null;
		if ( e.key === 'ArrowRight' || e.key === 'ArrowDown' ) {
			next = ( index + 1 ) % options.length;
		} else if ( e.key === 'ArrowLeft' || e.key === 'ArrowUp' ) {
			next = ( index - 1 + options.length ) % options.length;
		}
		if ( next !== null ) {
			e.preventDefault();
			onChange( options[ next ].value );
			if ( refs.current[ next ] ) {
				refs.current[ next ].focus();
			}
		}
	};
	return (
		<div
			role="radiogroup"
			aria-label={ label }
			className={ cx( 'hlx-segmented', 'hlx-segmented--' + size, className ) }
			onKeyDown={ onKey }
		>
			{ options.map( ( o, i ) => {
				const on = o.value === value;
				return (
					<button
						key={ String( o.value ) }
						ref={ ( el ) => ( refs.current[ i ] = el ) }
						type="button"
						role="radio"
						aria-checked={ on ? 'true' : 'false' }
						tabIndex={ i === index ? 0 : -1 }
						className={ cx( 'hlx-segmented__item', on && 'is-on' ) }
						onClick={ () => onChange( o.value ) }
					>
						{ o.icon ? <Icon name={ o.icon } size={ 14 } /> : null }
						<span>{ o.label }</span>
					</button>
				);
			} ) }
		</div>
	);
}

export function Checkbox( {
	label,
	checked = false,
	indeterminate = false,
	onChange,
	disabled = false,
	hideLabel = false,
	help,
	className = '',
} ) {
	const id = useId( 'hlx-check' );
	const ref = useRef( null );
	useEffect( () => {
		if ( ref.current ) {
			ref.current.indeterminate = !! indeterminate;
		}
	}, [ indeterminate ] );
	return (
		<div className={ cx( 'hlx-checkbox', disabled && 'is-disabled', className ) }>
			<input
				ref={ ref }
				id={ id }
				type="checkbox"
				className="hlx-checkbox__input"
				checked={ !! checked }
				disabled={ disabled }
				aria-label={ hideLabel ? label : undefined }
				onChange={ ( e ) => onChange && onChange( e.target.checked ) }
			/>
			{ ! hideLabel ? (
				<label htmlFor={ id } className="hlx-checkbox__label">
					{ label }
					{ help ? (
						<span className="hlx-field__help">{ help }</span>
					) : null }
				</label>
			) : null }
		</div>
	);
}

/** Switch: alias of Toggle (role="switch"). */
export const Switch = Toggle;

/** SearchField: alias of SearchInput (debounced, role="search"). */
export const SearchField = SearchInput;

function Field( { id, label, hideLabel, help, error, required, children, className } ) {
	return (
		<div className={ cx( 'hlx-field', error && 'has-error', className ) }>
			{ label ? (
				<label
					htmlFor={ id }
					className={ hideLabel ? 'screen-reader-text' : 'hlx-field__label' }
				>
					{ label }
					{ required ? (
						<span className="hlx-field__req" aria-hidden="true">
							{ ' *' }
						</span>
					) : null }
				</label>
			) : null }
			{ children }
			{ error ? (
				<p id={ id + '-error' } className="hlx-field__error">
					{ error }
				</p>
			) : help ? (
				<p id={ id + '-help' } className="hlx-field__help">
					{ help }
				</p>
			) : null }
		</div>
	);
}

export function Input( {
	label,
	value = '',
	onChange,
	type = 'text',
	help,
	error,
	hideLabel = false,
	prefix,
	suffix,
	className = '',
	required,
	...rest
} ) {
	const id = useId( 'hlx-input' );
	return (
		<Field
			id={ id }
			label={ label }
			hideLabel={ hideLabel }
			help={ help }
			error={ error }
			required={ required }
			className={ className }
		>
			<div className="hlx-input">
				{ prefix ? <span className="hlx-input__affix">{ prefix }</span> : null }
				<input
					id={ id }
					type={ type }
					className="hlx-input__control"
					value={ value === null || value === undefined ? '' : value }
					onChange={ ( e ) => onChange && onChange( e.target.value ) }
					aria-invalid={ error ? 'true' : undefined }
					aria-describedby={
						error ? id + '-error' : help ? id + '-help' : undefined
					}
					required={ required }
					{ ...rest }
				/>
				{ suffix ? <span className="hlx-input__affix">{ suffix }</span> : null }
			</div>
		</Field>
	);
}

export function Textarea( {
	label,
	value = '',
	onChange,
	rows = 4,
	help,
	error,
	hideLabel = false,
	mono = false,
	className = '',
	...rest
} ) {
	const id = useId( 'hlx-textarea' );
	return (
		<Field
			id={ id }
			label={ label }
			hideLabel={ hideLabel }
			help={ help }
			error={ error }
			className={ className }
		>
			<textarea
				id={ id }
				rows={ rows }
				className={ cx( 'hlx-textarea', mono && 'is-mono' ) }
				value={ value === null || value === undefined ? '' : value }
				onChange={ ( e ) => onChange && onChange( e.target.value ) }
				aria-invalid={ error ? 'true' : undefined }
				aria-describedby={
					error ? id + '-error' : help ? id + '-help' : undefined
				}
				{ ...rest }
			/>
		</Field>
	);
}

function toneForScore( score ) {
	if ( score === null || score === undefined ) {
		return 'neutral';
	}
	if ( score >= 90 ) {
		return 'success';
	}
	if ( score >= 75 ) {
		return 'brand';
	}
	if ( score >= 60 ) {
		return 'warning';
	}
	if ( score >= 40 ) {
		return 'orange';
	}
	return 'danger';
}

/** Static score ring 0–100 with centre label (no animation needed). */
export function ScoreRing( {
	score,
	size = 64,
	stroke = 6,
	label,
	sublabel,
	tone,
	className = '',
} ) {
	const r = ( size - stroke ) / 2;
	const c = 2 * Math.PI * r;
	const has = score !== null && score !== undefined && ! isNaN( score );
	const v = has ? Math.max( 0, Math.min( 100, Number( score ) ) ) : 0;
	const t = tone || toneForScore( has ? v : null );
	return (
		<div
			className={ cx( 'hlx-scorering', 'hlx-scorering--' + t, className ) }
			style={ { width: size, height: size } }
			role="img"
			aria-label={
				label ||
				( has
					? sprintf(
							/* translators: %d: score */
							__( 'Score %d of 100', 'helix' ),
							Math.round( v )
					  )
					: __( 'No score yet', 'helix' ) )
			}
		>
			<svg width={ size } height={ size } viewBox={ `0 0 ${ size } ${ size }` } aria-hidden="true">
				<circle
					className="hlx-scorering__track"
					cx={ size / 2 }
					cy={ size / 2 }
					r={ r }
					fill="none"
					strokeWidth={ stroke }
				/>
				<circle
					className="hlx-scorering__value"
					cx={ size / 2 }
					cy={ size / 2 }
					r={ r }
					fill="none"
					strokeWidth={ stroke }
					strokeLinecap="round"
					strokeDasharray={ c }
					strokeDashoffset={ c * ( 1 - v / 100 ) }
					transform={ `rotate(-90 ${ size / 2 } ${ size / 2 })` }
				/>
			</svg>
			<span className="hlx-scorering__label" aria-hidden="true">
				<span className="hlx-scorering__num">
					{ has ? Math.round( v ) : '–' }
				</span>
				{ sublabel ? (
					<span className="hlx-scorering__sub">{ sublabel }</span>
				) : null }
			</span>
		</div>
	);
}

/**
 * One horizontal bar split into segments + legend.
 * segments: [ { key, label, value, tone } ]
 */
export function StackedBar( {
	segments = [],
	label,
	showLegend = true,
	height = 8,
	className = '',
} ) {
	const total = segments.reduce( ( s, x ) => s + ( Number( x.value ) || 0 ), 0 );
	return (
		<div className={ cx( 'hlx-stacked', className ) }>
			<div
				className="hlx-stacked__bar"
				style={ { height } }
				role="img"
				aria-label={
					( label ? label + ': ' : '' ) +
					segments.map( ( s ) => `${ s.label } ${ s.value }` ).join( ', ' )
				}
			>
				{ total > 0
					? segments.map( ( s ) =>
							s.value > 0 ? (
								<span
									key={ s.key || s.label }
									className={ 'hlx-stacked__seg hlx-fill--' + ( s.tone || 'neutral' ) }
									style={ { width: ( s.value / total ) * 100 + '%' } }
								/>
							) : null
					  )
					: null }
			</div>
			{ showLegend ? (
				<ul className="hlx-stacked__legend">
					{ segments.map( ( s ) => (
						<li key={ s.key || s.label }>
							<span
								className={ 'hlx-stacked__dot hlx-fill--' + ( s.tone || 'neutral' ) }
								aria-hidden="true"
							/>
							<span className="hlx-stacked__name">{ s.label }</span>
							<span className="hlx-stacked__val">{ s.value }</span>
						</li>
					) ) }
				</ul>
			) : null }
		</div>
	);
}
