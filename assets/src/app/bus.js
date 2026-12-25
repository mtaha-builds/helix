/**
 * Tiny app-wide event bus (also mirrored to window CustomEvents named
 * 'helix:<type>' so code outside React, e.g. another feature bundle, can listen).
 *
 * import { bus } from '../app/bus';
 * const off = bus.on( 'scan:finished', ( detail ) => {} );
 * bus.emit( 'scan:finished', { id } );
 */
const target =
	typeof window !== 'undefined' && window.EventTarget
		? new window.EventTarget()
		: null;
const map = new Map();

export const bus = {
	on( type, fn ) {
		if ( ! target ) {
			return () => {};
		}
		const wrapped = ( e ) => fn( e.detail );
		map.set( fn, wrapped );
		target.addEventListener( type, wrapped );
		return () => bus.off( type, fn );
	},
	off( type, fn ) {
		const wrapped = map.get( fn );
		if ( target && wrapped ) {
			target.removeEventListener( type, wrapped );
			map.delete( fn );
		}
	},
	emit( type, detail ) {
		if ( ! target ) {
			return;
		}
		target.dispatchEvent( new window.CustomEvent( type, { detail } ) );
		try {
			window.dispatchEvent(
				new window.CustomEvent( 'helix:' + type, { detail } )
			);
		} catch ( e ) {}
	},
};

export default bus;
