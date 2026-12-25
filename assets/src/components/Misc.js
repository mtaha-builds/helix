/**
 * Tooltip, Section, KeyValue, CodeBlock, RelativeTime, LiveRegion.
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Icon from './Icon';
import { useId } from './hooks';
import {
	formatDateTime,
	formatRelative,
	formatScalar,
	humanize,
	isScalar,
	toDate,
} from '../app/formatters';

export function Tooltip( {
	content,
	children,
	placement = 'top',
	className = '',
} ) {
	const [ open, setOpen ] = useState( false );
	const id = useId( 'hlx-tip' );
	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		const onKey = ( e ) => e.key === 'Escape' && setOpen( false );
		document.addEventListener( 'keydown', onKey );
		return () => document.removeEventListener( 'keydown', onKey );
	}, [ open ] );
	return (
		<span
			className={ 'hlx-tooltip ' + className }
			onMouseEnter={ () => setOpen( true ) }
			onMouseLeave={ () => setOpen( false ) }
			onFocus={ () => setOpen( true ) }
			onBlur={ () => setOpen( false ) }
			aria-describedby={ id }
		>
			{ children }
			<span
				role="tooltip"
				id={ id }
				className={
					`hlx-tooltip__bubble hlx-tooltip__bubble--${ placement }` +
					( open ? ' is-open' : '' )
				}
			>
				{ content }
			</span>
		</span>
	);
}

export function Section( {
	title,
	description,
	actions,
	icon,
	level = 2,
	className = '',
	children,
	id: givenId,
} ) {
	const auto = useId( 'hlx-section' );
	const id = givenId || auto;
	const H = 'h' + level;
	return (
		<section
			className={ 'hlx-section ' + className }
			aria-labelledby={ title ? id : undefined }
		>
			{ title || actions ? (
				<div className="hlx-section__header">
					<div className="hlx-section__heading">
						{ title ? (
							<H className="hlx-section__title" id={ id }>
								{ icon ? (
									<Icon name={ icon } size={ 18 } />
								) : null }
								{ title }
							</H>
						) : null }
						{ description ? (
							<p className="hlx-section__desc">{ description }</p>
						) : null }
					</div>
					{ actions ? (
						<div className="hlx-section__actions">{ actions }</div>
					) : null }
				</div>
			) : null }
			{ children }
		</section>
	);
}

/**
 * Definition list. items: object { key: value } or [ { key, label, value } ].
 * Non-scalar values are shown in a CodeBlock.
 */
export function KeyValue( {
	items,
	columns = 1,
	className = '',
	emptyMessage,
} ) {
	let list = [];
	if ( Array.isArray( items ) ) {
		list = items;
	} else if ( items && typeof items === 'object' ) {
		list = Object.keys( items ).map( ( k ) => ( {
			key: k,
			label: humanize( k ),
			value: items[ k ],
		} ) );
	}
	if ( ! list.length ) {
		return emptyMessage ? (
			<p className="hlx-muted">{ emptyMessage }</p>
		) : null;
	}
	return (
		<dl className={ `hlx-kv hlx-kv--cols-${ columns } ${ className }` }>
			{ list.map( ( item, i ) => {
				const v = item.value;
				let rendered;
				if ( item.render ) {
					rendered = item.render;
				} else if ( isScalar( v ) || v === undefined ) {
					const s = formatScalar( v );
					rendered = s.length > 160 ? <CodeBlock code={ s } /> : s;
				} else if (
					Array.isArray( v ) &&
					v.every( isScalar ) &&
					v.length <= 12
				) {
					rendered = v.length
						? v.map( formatScalar ).join( ', ' )
						: '—';
				} else {
					rendered = <CodeBlock code={ v } />;
				}
				return (
					<div className="hlx-kv__row" key={ item.key || i }>
						<dt>{ item.label || humanize( item.key ) }</dt>
						<dd>{ rendered }</dd>
					</div>
				);
			} ) }
		</dl>
	);
}

function copyText( text ) {
	if ( window.navigator.clipboard && window.isSecureContext ) {
		return window.navigator.clipboard.writeText( text );
	}
	return new Promise( ( resolve, reject ) => {
		const ta = document.createElement( 'textarea' );
		ta.value = text;
		ta.setAttribute( 'readonly', '' );
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild( ta );
		ta.select();
		try {
			const ok = document.execCommand( 'copy' );
			document.body.removeChild( ta );
			if ( ok ) {
				resolve();
			} else {
				reject( new Error( 'copy failed' ) );
			}
		} catch ( e ) {
			document.body.removeChild( ta );
			reject( e );
		}
	} );
}

export function CodeBlock( {
	code,
	language,
	maxHeight = 320,
	copy = true,
	label,
	className = '',
} ) {
	const [ copied, setCopied ] = useState( '' );
	const text =
		typeof code === 'string' ? code : JSON.stringify( code, null, 2 );
	useEffect( () => {
		if ( ! copied ) {
			return undefined;
		}
		const t = window.setTimeout( () => setCopied( '' ), 2000 );
		return () => window.clearTimeout( t );
	}, [ copied ] );
	return (
		<div className={ 'hlx-code ' + className }>
			{ language || copy ? (
				<div className="hlx-code__bar">
					<span className="hlx-code__lang">
						{ language || label || '' }
					</span>
					{ copy ? (
						<button
							type="button"
							className={
								'hlx-code__copy' +
								( copied === 'ok' ? ' is-copied' : '' ) +
								( copied === 'fail' ? ' is-failed' : '' )
							}
							onClick={ () =>
								copyText( text ).then(
									() => setCopied( 'ok' ),
									() => setCopied( 'fail' )
								)
							}
						>
							<Icon
								key={ copied === 'ok' ? 'check' : 'copy' }
								className="hlx-code__copy-icon"
								name={ copied === 'ok' ? 'check' : 'copy' }
								size={ 14 }
							/>
							<span
								key={ copied || 'idle' }
								className="hlx-code__copy-label"
							>
								{ copied === 'ok'
									? __( 'Copied', 'helix' )
									: copied === 'fail'
										? __( 'Copy failed', 'helix' )
										: __( 'Copy', 'helix' ) }
							</span>
						</button>
					) : null }
					<span className="screen-reader-text" aria-live="polite">
						{ copied === 'ok'
							? __( 'Copied to clipboard', 'helix' )
							: '' }
					</span>
				</div>
			) : null }
			<pre
				className="hlx-code__pre"
				style={ { maxHeight } }
				tabIndex={ 0 }
				aria-label={ label || __( 'Code', 'helix' ) }
			>
				<code>{ text }</code>
			</pre>
		</div>
	);
}

export function RelativeTime( { date, fallback, className = '' } ) {
	const [ , tick ] = useState( 0 );
	useEffect( () => {
		const t = window.setInterval( () => tick( ( n ) => n + 1 ), 60000 );
		return () => window.clearInterval( t );
	}, [] );
	const d = toDate( date );
	if ( ! d ) {
		return (
			<span className={ 'hlx-time ' + className }>
				{ fallback || __( 'never', 'helix' ) }
			</span>
		);
	}
	return (
		<time
			className={ 'hlx-time ' + className }
			dateTime={ d.toISOString() }
			title={ formatDateTime( d ) }
		>
			{ formatRelative( d ) }
		</time>
	);
}

/** Visually hidden polite live region. */
export function LiveRegion( { message, assertive = false } ) {
	return (
		<div
			className="screen-reader-text"
			role={ assertive ? 'alert' : 'status' }
			aria-live={ assertive ? 'assertive' : 'polite' }
			aria-atomic="true"
		>
			{ message }
		</div>
	);
}
