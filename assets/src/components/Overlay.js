/**
 * Popover, Menu (ARIA menu button) and ConfirmDialog.
 */
import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
	cloneElement,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Portal from './Portal';
import Icon from './Icon';
import Modal from './Modal';
import { Button } from './Button';
import { useId } from './hooks';

const cx = ( ...parts ) => parts.filter( Boolean ).join( ' ' );

function usePosition( anchorRef, popRef, open, placement ) {
	const [ pos, setPos ] = useState( { top: -9999, left: -9999 } );
	useLayoutEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		const place = () => {
			const a = anchorRef.current;
			const p = popRef.current;
			if ( ! a || ! p ) {
				return;
			}
			const r = a.getBoundingClientRect();
			const w = p.offsetWidth;
			const h = p.offsetHeight;
			let top = r.bottom + 6;
			let left =
				placement === 'bottom-end' ? r.right - w : r.left;
			if ( top + h > window.innerHeight - 8 && r.top - h - 6 > 8 ) {
				top = r.top - h - 6;
			}
			left = Math.max( 8, Math.min( left, window.innerWidth - w - 8 ) );
			setPos( { top, left } );
		};
		place();
		window.addEventListener( 'resize', place );
		window.addEventListener( 'scroll', place, true );
		return () => {
			window.removeEventListener( 'resize', place );
			window.removeEventListener( 'scroll', place, true );
		};
	}, [ open, placement, anchorRef, popRef ] );
	return pos;
}

/**
 * Anchored popover. Controlled: open/onClose; anchorRef points at the trigger.
 * Closes on outside click and Escape, returning focus to the trigger.
 */
export function Popover( {
	open,
	onClose,
	anchorRef,
	placement = 'bottom-start',
	label,
	role = 'dialog',
	width,
	className = '',
	children,
} ) {
	const ref = useRef( null );
	const pos = usePosition( anchorRef, ref, open, placement );
	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		const onDown = ( e ) => {
			if (
				ref.current &&
				! ref.current.contains( e.target ) &&
				! ( anchorRef.current && anchorRef.current.contains( e.target ) )
			) {
				onClose();
			}
		};
		const onKey = ( e ) => {
			if ( e.key === 'Escape' ) {
				e.stopPropagation();
				onClose();
				if ( anchorRef.current ) {
					anchorRef.current.focus();
				}
			}
		};
		document.addEventListener( 'mousedown', onDown );
		document.addEventListener( 'keydown', onKey, true );
		return () => {
			document.removeEventListener( 'mousedown', onDown );
			document.removeEventListener( 'keydown', onKey, true );
		};
	}, [ open, onClose, anchorRef ] );
	if ( ! open ) {
		return null;
	}
	return (
		<Portal>
			<div
				ref={ ref }
				className={ cx( 'hlx-popover', className ) }
				role={ role }
				aria-label={ label }
				style={ { top: pos.top, left: pos.left, width } }
			>
				{ children }
			</div>
		</Portal>
	);
}

/**
 * Menu button. trigger: a React element (gets ref/aria props); items:
 * [ { id, label, icon?, onSelect, danger?, disabled?, shortcut? } | { separator: true } ].
 */
export function Menu( {
	trigger,
	items = [],
	label,
	placement = 'bottom-end',
	className = '',
} ) {
	const [ open, setOpen ] = useState( false );
	const anchor = useRef( null );
	const list = useRef( null );
	const id = useId( 'hlx-menu' );
	const actionable = items.filter( ( i ) => ! i.separator && ! i.disabled );
	useEffect( () => {
		if ( open && list.current ) {
			const first = list.current.querySelector( '[role="menuitem"]:not([disabled])' );
			if ( first ) {
				first.focus();
			}
		}
	}, [ open ] );
	const onKey = ( e ) => {
		const nodes = Array.from(
			list.current.querySelectorAll( '[role="menuitem"]:not([disabled])' )
		);
		const i = nodes.indexOf( document.activeElement );
		let next = null;
		if ( e.key === 'ArrowDown' ) {
			next = ( i + 1 ) % nodes.length;
		} else if ( e.key === 'ArrowUp' ) {
			next = ( i - 1 + nodes.length ) % nodes.length;
		} else if ( e.key === 'Home' ) {
			next = 0;
		} else if ( e.key === 'End' ) {
			next = nodes.length - 1;
		} else if ( e.key === 'Tab' ) {
			setOpen( false );
		}
		if ( next !== null && nodes[ next ] ) {
			e.preventDefault();
			nodes[ next ].focus();
		}
	};
	const close = () => setOpen( false );
	const triggerEl = cloneElement( trigger, {
		ref: anchor,
		'aria-haspopup': 'menu',
		'aria-expanded': open ? 'true' : 'false',
		'aria-controls': open ? id : undefined,
		onClick: () => setOpen( ( o ) => ! o ),
		onKeyDown: ( e ) => {
			if ( e.key === 'ArrowDown' ) {
				e.preventDefault();
				setOpen( true );
			}
		},
	} );
	return (
		<>
			{ triggerEl }
			<Popover
				open={ open && actionable.length > 0 }
				onClose={ close }
				anchorRef={ anchor }
				placement={ placement }
				role="presentation"
				className={ cx( 'hlx-menu', className ) }
			>
				<div
					ref={ list }
					id={ id }
					role="menu"
					aria-label={ label }
					tabIndex={ -1 }
					onKeyDown={ onKey }
				>
					{ items.map( ( item, i ) =>
						item.separator ? (
							<div key={ 'sep' + i } role="separator" className="hlx-menu__sep" />
						) : (
							<button
								key={ item.id || i }
								type="button"
								role="menuitem"
								tabIndex={ -1 }
								disabled={ item.disabled }
								className={ cx( 'hlx-menu__item', item.danger && 'is-danger' ) }
								onClick={ () => {
									close();
									if ( anchor.current ) {
										anchor.current.focus();
									}
									if ( item.onSelect ) {
										item.onSelect();
									}
								} }
							>
								{ item.icon ? <Icon name={ item.icon } size={ 16 } /> : <span className="hlx-menu__noicon" /> }
								<span className="hlx-menu__label">{ item.label }</span>
								{ item.shortcut ? (
									<span className="hlx-menu__shortcut">{ item.shortcut }</span>
								) : null }
							</button>
						)
					) }
				</div>
			</Popover>
		</>
	);
}

/**
 * Confirmation dialog (role="alertdialog"). Focus starts on Cancel for
 * destructive actions.
 */
export function ConfirmDialog( {
	open,
	title,
	message,
	confirmLabel = __( 'Confirm', 'helix' ),
	cancelLabel = __( 'Cancel', 'helix' ),
	danger = false,
	busy = false,
	onConfirm,
	onCancel,
} ) {
	return (
		<Modal
			open={ open }
			onClose={ onCancel }
			title={ title }
			role="alertdialog"
			size="sm"
			className="hlx-confirm"
			footer={
				<>
					<Button
						variant="secondary"
						onClick={ onCancel }
						data-autofocus={ danger ? '' : undefined }
					>
						{ cancelLabel }
					</Button>
					<Button
						variant={ danger ? 'danger' : 'primary' }
						onClick={ onConfirm }
						loading={ busy }
						data-autofocus={ danger ? undefined : '' }
					>
						{ confirmLabel }
					</Button>
				</>
			}
		>
			{ message ? <div className="hlx-confirm__message">{ message }</div> : null }
		</Modal>
	);
}

export { Icon };
