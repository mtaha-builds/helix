/**
 * REST helpers and the background-job driver for the vulnerabilities feature.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { request } from '../../app';

const enc = encodeURIComponent;

export const vulnApi = {
	summary: () => request( '/vulnerabilities/summary' ),
	list: ( query ) => request( '/vulnerabilities', { query } ),
	components: ( query ) => request( '/vulnerabilities/components', { query } ),
	refresh: ( force = false ) =>
		request( '/vulnerabilities/refresh', { method: 'POST', data: { force } } ),
	ignore: ( id, ignored ) =>
		request( '/vulnerabilities/' + enc( id ) + '/ignore', {
			method: 'POST',
			data: { ignored },
		} ),
	integrity: () => request( '/integrity' ),
	files: ( query ) => request( '/integrity/files', { query } ),
	scanFiles: ( mode ) => request( '/integrity/scan', { method: 'POST', data: { mode } } ),
	accept: ( data ) => request( '/integrity/accept', { method: 'POST', data } ),
	knowledge: ( code ) => request( '/knowledge', { query: { code } } ),
};

export const isActive = ( job ) =>
	!! job && ( job.status === 'queued' || job.status === 'running' );

/**
 * Drives a Helix job while the page is open (WP-Cron continues it when closed).
 *
 * @param {Object}   initial Job from the summary endpoint (resumed when active).
 * @param {Function} onDone  Called once the job stops.
 */
export function useJob( initial, onDone ) {
	const [ job, setJob ] = useState( null );
	const [ error, setError ] = useState( null );
	const timer = useRef( null );
	const alive = useRef( true );
	const done = useRef( onDone );
	done.current = onDone;

	const stop = () => {
		if ( timer.current ) {
			window.clearTimeout( timer.current );
			timer.current = null;
		}
	};

	const loop = useCallback( ( current ) => {
		stop();
		if ( ! alive.current || ! isActive( current ) ) {
			return;
		}
		timer.current = window.setTimeout( () => {
			request( '/jobs/' + enc( current.id ) + '/tick', { method: 'POST' } )
				.then( ( next ) => {
					if ( ! alive.current || ! next ) {
						return;
					}
					setJob( next );
					if ( isActive( next ) ) {
						loop( next );
					} else if ( done.current ) {
						done.current( next );
					}
				} )
				.catch( ( e ) => {
					if ( alive.current ) {
						setError( e );
					}
				} );
		}, 400 );
	}, [] );

	useEffect( () => {
		alive.current = true;
		return () => {
			alive.current = false;
			stop();
		};
	}, [] );

	useEffect( () => {
		if ( isActive( initial ) && ( ! job || job.id !== initial.id ) ) {
			setJob( initial );
			loop( initial );
		}
	}, [ initial && initial.id, initial && initial.status ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const track = useCallback(
		( next ) => {
			setError( null );
			if ( next ) {
				setJob( next );
				if ( isActive( next ) ) {
					loop( next );
				} else if ( done.current ) {
					done.current( next );
				}
			}
			return next;
		},
		[ loop ]
	);

	const cancel = useCallback( () => {
		if ( ! job ) {
			return Promise.resolve();
		}
		stop();
		return request( '/jobs/' + enc( job.id ) + '/cancel', { method: 'POST' } ).then(
			( next ) => {
				setJob( next );
				if ( done.current ) {
					done.current( next );
				}
			}
		);
	}, [ job ] );

	const retry = useCallback( () => {
		setError( null );
		if ( job ) {
			loop( job );
		}
	}, [ job, loop ] );

	return { job, error, track, cancel, retry, running: isActive( job ) };
}

/** Admin URL helper for the WordPress screen that updates a component. */
export function updateUrl( type ) {
	const base = ( window.helixData && window.helixData.adminUrl ) || '/wp-admin/';
	if ( type === 'core' ) {
		return base + 'update-core.php';
	}
	return base + ( type === 'theme' ? 'themes.php' : 'plugins.php' );
}

/** Route of the Safe Updates screen when that feature is enabled, else null. */
export function safeUpdatesPath() {
	const list = ( window.helixData && window.helixData.features ) || [];
	const f = list.find( ( x ) => x && x.id === 'safe-updates' );
	return f && f.enabled !== false ? '/updates' : null;
}

export function typeLabel( type ) {
	if ( type === 'core' ) {
		return __( 'Core', 'helix' );
	}
	return type === 'theme' ? __( 'Theme', 'helix' ) : __( 'Plugin', 'helix' );
}
