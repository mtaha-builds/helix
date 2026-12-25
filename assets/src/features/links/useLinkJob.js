/**
 * Drives the links background job while the page is open (WP-Cron keeps it
 * going when the page is closed). Resumes a job that was already running.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { request } from '../../app';

export const ACTIVE = [ 'queued', 'running' ];

export const isActive = ( job ) => !! job && ACTIVE.indexOf( job.status ) !== -1;

export default function useLinkJob( initialJob, { onProgress, onDone } = {} ) {
	const [ job, setJob ] = useState( null );
	const [ error, setError ] = useState( null );
	const timer = useRef( null );
	const alive = useRef( true );
	const cbs = useRef( {} );
	cbs.current = { onProgress, onDone };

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
			request( '/jobs/' + encodeURIComponent( current.id ) + '/tick', { method: 'POST' } )
				.then( ( next ) => {
					if ( ! alive.current || ! next ) {
						return;
					}
					setJob( next );
					if ( isActive( next ) ) {
						if ( cbs.current.onProgress ) {
							cbs.current.onProgress( next );
						}
						loop( next );
					} else if ( cbs.current.onDone ) {
						cbs.current.onDone( next );
					}
				} )
				.catch( ( e ) => {
					if ( alive.current ) {
						setError( e );
					}
				} );
		}, 500 );
	}, [] );

	useEffect( () => {
		alive.current = true;
		return () => {
			alive.current = false;
			stop();
		};
	}, [] );

	useEffect( () => {
		if ( isActive( initialJob ) && ( ! job || job.id !== initialJob.id ) ) {
			setJob( initialJob );
			loop( initialJob );
		}
	}, [ initialJob && initialJob.id, initialJob && initialJob.status ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const track = useCallback(
		( next ) => {
			setError( null );
			if ( next ) {
				setJob( next );
				loop( next );
			}
			return next;
		},
		[ loop ]
	);

	const start = useCallback(
		( mode = 'full' ) =>
			request( '/links/scan', { method: 'POST', data: { mode } } ).then( track, ( e ) => {
				setError( e );
				throw e;
			} ),
		[ track ]
	);

	const cancel = useCallback( () => {
		if ( ! job ) {
			return Promise.resolve();
		}
		stop();
		return request( '/jobs/' + encodeURIComponent( job.id ) + '/cancel', { method: 'POST' } ).then(
			( next ) => {
				setJob( next );
				if ( cbs.current.onDone ) {
					cbs.current.onDone( next );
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

	return { job, error, start, cancel, track, retry, running: isActive( job ) };
}
