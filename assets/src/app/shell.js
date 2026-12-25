/**
 * Shell API for features: useShell() returns
 * {
 *   navigate( pathOrKey, params?, options? ),
 *   toast: { show, success, error, info, warning, dismiss },   // opts: { title, action: { label, onClick }, timeout }
 *   undoToast( message, onUndo, opts? ),
 *   confirm( { title, message, confirmLabel, cancelLabel, danger } ) → Promise<boolean>,
 *   openDrawer( { title, subtitle, content, footer, width } ), closeDrawer(),
 *   openAssistant( context? ),    // dispatches 'helix:open-assistant'
 *   setPageTitle( title ),
 *   bus,                           // { on, off, emit }
 *   route,                         // { page, params, path, routeParams }
 * }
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
import { navigate as routerNavigate, setDocumentTitle } from './router';
import { bus } from './bus';
import { useToast } from '../components/Toast';
import Drawer from '../components/Drawer';
import { ConfirmDialog } from '../components/Overlay';

const ShellContext = createContext( null );

export function openAssistant( context ) {
	bus.emit( 'open-assistant', context || {} );
}

export function ShellProvider( { route, children } ) {
	const toast = useToast();
	const [ drawer, setDrawer ] = useState( null );
	const [ confirmState, setConfirmState ] = useState( null );
	const [ title, setTitle ] = useState( '' );
	const resolver = useRef( null );

	const confirm = useCallback(
		( opts = {} ) =>
			new Promise( ( resolve ) => {
				resolver.current = resolve;
				setConfirmState( { ...opts, open: true } );
			} ),
		[]
	);
	const settle = ( value ) => {
		setConfirmState( ( s ) => ( s ? { ...s, open: false } : s ) );
		if ( resolver.current ) {
			resolver.current( value );
			resolver.current = null;
		}
	};
	const openDrawer = useCallback(
		( opts ) => setDrawer( { ...opts, open: true } ),
		[]
	);
	const closeDrawer = useCallback(
		() => setDrawer( ( d ) => ( d ? { ...d, open: false } : d ) ),
		[]
	);
	const setPageTitle = useCallback( ( t ) => {
		setTitle( t || '' );
		setDocumentTitle( t );
	}, [] );
	const undoToast = useCallback(
		( message, onUndo, opts = {} ) =>
			toast.show( message, {
				type: 'success',
				timeout: 7000,
				...opts,
				action: { label: __( 'Undo', 'helix' ), onClick: onUndo },
			} ),
		[ toast ]
	);

	const value = useMemo(
		() => ( {
			navigate: routerNavigate,
			toast,
			undoToast,
			confirm,
			openDrawer,
			closeDrawer,
			openAssistant,
			setPageTitle,
			pageTitle: title,
			bus,
			route,
		} ),
		[ toast, undoToast, confirm, openDrawer, closeDrawer, setPageTitle, title, route ]
	);

	return (
		<ShellContext.Provider value={ value }>
			{ children }
			<Drawer
				open={ !! ( drawer && drawer.open ) }
				onClose={ closeDrawer }
				title={ drawer ? drawer.title : '' }
				subtitle={ drawer ? drawer.subtitle : undefined }
				footer={ drawer ? drawer.footer : undefined }
				width={ ( drawer && drawer.width ) || 560 }
			>
				{ drawer ? drawer.content : null }
			</Drawer>
			<ConfirmDialog
				open={ !! ( confirmState && confirmState.open ) }
				title={ confirmState ? confirmState.title || __( 'Are you sure?', 'helix' ) : '' }
				message={ confirmState ? confirmState.message : '' }
				confirmLabel={ confirmState && confirmState.confirmLabel }
				cancelLabel={ confirmState && confirmState.cancelLabel }
				danger={ !! ( confirmState && confirmState.danger ) }
				onConfirm={ () => settle( true ) }
				onCancel={ () => settle( false ) }
			/>
		</ShellContext.Provider>
	);
}

const FALLBACK = {
	navigate: routerNavigate,
	toast: { show() {}, success() {}, error() {}, info() {}, warning() {}, dismiss() {} },
	undoToast() {},
	confirm: () => Promise.resolve( window.confirm( '' ) ),
	openDrawer() {},
	closeDrawer() {},
	openAssistant,
	setPageTitle: setDocumentTitle,
	pageTitle: '',
	bus,
	route: null,
};

export function useShell() {
	return useContext( ShellContext ) || FALLBACK;
}
