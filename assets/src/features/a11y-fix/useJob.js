/**
 * Drives the alt text / markup background job while the page is open
 * (WP-Cron keeps it moving when the page is closed).
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { request } from '../../app';

const ACTIVE = [ 'queued', 'running' ];
export const isActive = ( job ) => !! job && ACTIVE.indexOf( job.status ) !== -1;

export default function useJob( initialJob, onDone ) {
	const [ job, setJob ] = useState( null );
	const [ error, setError ] = useState( null );
	const timer = useRef( null );
	const alive = useRef( true );
	const done = useRef( onDone );
	done.current = onDone;

	const loop = useCallback( ( current ) => {
		window.clearTimeout( timer.current );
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
						loop( next );
					} else if ( done.current ) {
						done.current( next );
					}
				} )
				.catch( ( e ) => alive.current && setError( e ) );
		}, 400 );
	}, [] );

	useEffect( () => {
		alive.current = true;
		return () => {
			alive.current = false;
			window.clearTimeout( timer.current );
		};
	}, [] );

	useEffect( () => {
		if ( isActive( initialJob ) && ( ! job || job.id !== initialJob.id ) ) {
			setJob( initialJob );
			loop( initialJob );
		}
	}, [ initialJob && initialJob.id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const start = useCallback(
		() =>
			request( '/a11y-fix/scan', { method: 'POST' } ).then( ( next ) => {
				setError( null );
				setJob( next );
				loop( next );
				return next;
			} ),
		[ loop ]
	);

	const cancel = useCallback( () => {
		if ( ! job ) {
			return Promise.resolve();
		}
		window.clearTimeout( timer.current );
		return request( '/jobs/' + encodeURIComponent( job.id ) + '/cancel', { method: 'POST' } ).then( ( next ) => {
			setJob( next );
			if ( done.current ) {
				done.current( next );
			}
		} );
	}, [ job ] );

	const retry = useCallback( () => {
		setError( null );
		if ( job ) {
			loop( job );
		}
	}, [ job, loop ] );

	return { job, error, start, cancel, retry, running: isActive( job ) };
}
