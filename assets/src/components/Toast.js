/**
 * Toast system. Wrap the app in <ToastProvider>; call useToast().show( message, { type, timeout } ).
 * Messages are announced through aria-live regions (polite; errors assertive).
 * Toasts slide in, show a thin progress line for their timeout and slide out.
 */
import {
	createContext,
	useCallback,
	useContext,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Portal from './Portal';
import Icon from './Icon';
import { prefersReducedMotion } from './hooks';

const EXIT_MS = 200;

const ToastContext = createContext( {
	show: () => {},
	success: () => {},
	error: () => {},
	info: () => {},
	dismiss: () => {},
} );

const ICONS = {
	success: 'check-circle',
	error: 'alert-octagon',
	warning: 'alert-triangle',
	info: 'info',
};

export function ToastProvider( { children } ) {
	const [ toasts, setToasts ] = useState( [] );
	const seq = useRef( 0 );
	const remove = useCallback( ( id ) => {
		setToasts( ( list ) => list.filter( ( t ) => t.id !== id ) );
	}, [] );
	// Mark as leaving (exit animation), then remove.
	const dismiss = useCallback(
		( id ) => {
			if ( prefersReducedMotion() ) {
				remove( id );
				return;
			}
			setToasts( ( list ) =>
				list.map( ( t ) =>
					t.id === id ? { ...t, leaving: true } : t
				)
			);
			window.setTimeout( () => remove( id ), EXIT_MS );
		},
		[ remove ]
	);
	const show = useCallback(
		( message, opts = {} ) => {
			const id = ++seq.current;
			const type = opts.type || 'info';
			const timeout =
				opts.timeout === undefined
					? type === 'error'
						? 9000
						: 5000
					: opts.timeout;
			setToasts( ( list ) => [
				...list.slice( -3 ),
				{
					id,
					type,
					message,
					title: opts.title,
					action: opts.action,
					timeout,
				},
			] );
			if ( timeout ) {
				window.setTimeout( () => dismiss( id ), timeout );
			}
			return id;
		},
		[ dismiss ]
	);
	const value = useMemo(
		() => ( {
			show,
			dismiss,
			success: ( m, o = {} ) => show( m, { ...o, type: 'success' } ),
			error: ( m, o = {} ) => show( m, { ...o, type: 'error' } ),
			info: ( m, o = {} ) => show( m, { ...o, type: 'info' } ),
			warning: ( m, o = {} ) => show( m, { ...o, type: 'warning' } ),
		} ),
		[ show, dismiss ]
	);
	const polite = toasts.filter( ( t ) => t.type !== 'error' );
	const assertive = toasts.filter( ( t ) => t.type === 'error' );
	const render = ( t ) => (
		<div
			key={ t.id }
			className={
				`hlx-toast hlx-toast--${ t.type }` +
				( t.leaving ? ' is-leaving' : '' )
			}
		>
			<span className="hlx-toast__icon">
				<Icon name={ ICONS[ t.type ] || 'info' } size={ 18 } />
			</span>
			<div className="hlx-toast__body">
				{ t.title ? (
					<strong className="hlx-toast__title">{ t.title }</strong>
				) : null }
				<span className="hlx-toast__msg">{ t.message }</span>
			</div>
			{ t.action ? (
				<button
					type="button"
					className="hlx-toast__action"
					onClick={ () => {
						t.action.onClick();
						dismiss( t.id );
					} }
				>
					{ t.action.label }
				</button>
			) : null }
			<button
				type="button"
				className="hlx-toast__close"
				onClick={ () => dismiss( t.id ) }
				aria-label={ __( 'Dismiss notification', 'helix' ) }
			>
				<Icon name="x" size={ 16 } />
			</button>
			{ t.timeout ? (
				<span
					className="hlx-toast__timer"
					aria-hidden="true"
					style={ { animationDuration: t.timeout + 'ms' } }
				/>
			) : null }
		</div>
	);
	return (
		<ToastContext.Provider value={ value }>
			{ children }
			<Portal>
				<div className="hlx-toasts">
					<div
						role="status"
						aria-live="polite"
						aria-atomic="false"
						className="hlx-toasts__region"
					>
						{ polite.map( render ) }
					</div>
					<div
						role="alert"
						aria-live="assertive"
						aria-atomic="false"
						className="hlx-toasts__region"
					>
						{ assertive.map( render ) }
					</div>
				</div>
			</Portal>
		</ToastContext.Provider>
	);
}

export function useToast() {
	return useContext( ToastContext );
}

export default ToastProvider;
