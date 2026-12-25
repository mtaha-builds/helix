/**
 * Drives a backup or restore job while the page is open (WP-Cron keeps it
 * going when the page is closed). Resumes a job that was already running.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { request } from '../../app';

export const isActive = ( job ) => !! job && ( job.status === 'queued' || job.status === 'running' );

export default function useBackupJob( initialJob, { onDone } = {} ) {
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

	const loop = useCallback( ( current, delay = 400 ) => {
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
					setError( null );
					setJob( next );
					if ( isActive( next ) ) {
						loop( next );
					} else if ( done.current ) {
						done.current( next );
					}
				} )
				.catch( ( e ) => {
					if ( ! alive.current ) {
						return;
					}
					// A restore can sign the user out at the very end (sessions table swapped).
					setError( e );
					loop( current, 4000 );
				} );
		}, delay );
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
	}, [ initialJob && initialJob.id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const track = useCallback(
		( next ) => {
			setError( null );
			if ( next ) {
				setJob( next );
				loop( next, 200 );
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
			if ( done.current ) {
				done.current( next );
			}
		} );
	}, [ job ] );

	return { job, error, track, cancel, running: isActive( job ) };
}
