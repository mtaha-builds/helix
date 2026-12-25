/**
 * Drives the running staging job while the page is open (WP-Cron keeps it going
 * when the page is closed) and resumes a job that is already running.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { request } from '../../app';

const ACTIVE = [ 'queued', 'running' ];

export const isActive = ( job ) => !! job && ACTIVE.indexOf( job.status ) !== -1;

export default function useStagingJob( initialJob, { onProgress, onDone } = {} ) {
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
				if ( isActive( next ) ) {
					loop( next );
				} else if ( cbs.current.onDone ) {
					cbs.current.onDone( next );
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
		return request( '/jobs/' + encodeURIComponent( job.id ) + '/cancel', { method: 'POST' } ).then( ( next ) => {
			setJob( next );
			if ( cbs.current.onDone ) {
				cbs.current.onDone( next );
			}
		} );
	}, [ job ] );

	const retry = useCallback( () => {
		setError( null );
		if ( job ) {
			loop( job );
		}
	}, [ job, loop ] );

	return { job, error, track, cancel, retry, running: isActive( job ) };
}
