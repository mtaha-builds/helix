/**
 * Starts the background content scan and drives it with job ticks while the page is open
 * (cron keeps it going if the page is closed).
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { request } from '../../app';

const ACTIVE = [ 'queued', 'running' ];

export default function useContentScan( initialJob, onDone ) {
	const [ job, setJob ] = useState( null );
	const [ error, setError ] = useState( null );
	const timer = useRef( null );
	const alive = useRef( true );
	const doneRef = useRef( onDone );
	doneRef.current = onDone;

	const stop = () => {
		if ( timer.current ) {
			window.clearTimeout( timer.current );
			timer.current = null;
		}
	};

	const loop = useCallback( ( current ) => {
		stop();
		if (
			! alive.current ||
			! current ||
			ACTIVE.indexOf( current.status ) === -1
		) {
			return;
		}
		timer.current = window.setTimeout( () => {
			request( '/jobs/' + encodeURIComponent( current.id ) + '/tick', {
				method: 'POST',
			} )
				.then( ( next ) => {
					if ( ! alive.current ) {
						return;
					}
					setJob( next );
					if ( next && ACTIVE.indexOf( next.status ) !== -1 ) {
						loop( next );
					} else if ( doneRef.current ) {
						doneRef.current( next );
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

	// Resume a job that was already running when the page loaded.
	useEffect( () => {
		if (
			initialJob &&
			ACTIVE.indexOf( initialJob.status ) !== -1 &&
			( ! job || job.id !== initialJob.id )
		) {
			setJob( initialJob );
			loop( initialJob );
		}
	}, [ initialJob && initialJob.id, initialJob && initialJob.status ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const start = useCallback( () => {
		setError( null );
		return request( '/content/scan', { method: 'POST' } )
			.then( ( next ) => {
				setJob( next );
				loop( next );
				return next;
			} )
			.catch( ( e ) => {
				setError( e );
				throw e;
			} );
	}, [ loop ] );

	const cancel = useCallback( () => {
		if ( ! job ) {
			return Promise.resolve();
		}
		stop();
		return request( '/jobs/' + encodeURIComponent( job.id ) + '/cancel', {
			method: 'POST',
		} ).then( ( next ) => setJob( next ) );
	}, [ job ] );

	const running = !! job && ACTIVE.indexOf( job.status ) !== -1;
	return { job, running, start, cancel, error };
}
