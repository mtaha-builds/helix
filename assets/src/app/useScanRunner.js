/**
 * Drives a resumable scan: POST /scans, then POST /scans/{id}/step in a loop
 * until finished. Keeps a running list of recent check results and exposes
 * announcements for an ARIA live region.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import api, { errorMessage } from './api';

const MAX_RESULTS = 60;
const MAX_RETRIES = 3;

function resultKey( r ) {
	return ( r.module || '' ) + ':' + ( r.check || '' );
}

export default function useScanRunner( options = {} ) {
	const { onFinish } = options;
	const [ progress, setProgress ] = useState( null );
	const [ results, setResults ] = useState( [] );
	const [ error, setError ] = useState( null );
	const [ running, setRunning ] = useState( false );
	const [ starting, setStarting ] = useState( false );
	const [ announcement, setAnnouncement ] = useState( '' );

	const active = useRef( false );
	const scanRef = useRef( 0 );
	const lastBucket = useRef( -1 );
	const onFinishRef = useRef( onFinish );
	onFinishRef.current = onFinish;

	useEffect(
		() => () => {
			active.current = false;
		},
		[]
	);

	const absorb = useCallback( ( p ) => {
		if ( ! p ) {
			return;
		}
		setProgress( p );
		if ( Array.isArray( p.recent ) && p.recent.length ) {
			setResults( ( prev ) => {
				const seen = new Set( prev.map( resultKey ) );
				const add = [];
				// recent is newest-last or newest-first; keep server order and dedupe.
				p.recent.forEach( ( r ) => {
					if ( ! seen.has( resultKey( r ) ) ) {
						seen.add( resultKey( r ) );
						add.push( r );
					}
				} );
				const merged = prev.map( ( r ) => {
					const fresh = p.recent.find(
						( x ) => resultKey( x ) === resultKey( r )
					);
					return fresh || r;
				} );
				return merged.concat( add ).slice( -MAX_RESULTS );
			} );
		}
		const pct = Math.floor( ( Number( p.percent ) || 0 ) / 25 );
		if ( ! p.finished && pct !== lastBucket.current ) {
			lastBucket.current = pct;
			setAnnouncement(
				sprintf(
					/* translators: 1: percent, 2: checks done, 3: total checks */
					__(
						'Scan %1$s%% complete, %2$d of %3$d checks done.',
						'helix'
					),
					Math.round( Number( p.percent ) || 0 ),
					p.done || 0,
					p.total || 0
				)
			);
		}
	}, [] );

	const loop = useCallback(
		async ( scanId ) => {
			if ( active.current && scanRef.current === scanId ) {
				return;
			}
			active.current = true;
			scanRef.current = scanId;
			setRunning( true );
			setError( null );
			let retries = 0;
			while ( active.current && scanRef.current === scanId ) {
				let p;
				try {
					p = await api.stepScan( scanId );
					retries = 0;
				} catch ( e ) {
					if ( ! active.current ) {
						break;
					}
					retries++;
					if ( retries > MAX_RETRIES ) {
						setError(
							errorMessage(
								e,
								__( 'The scan step failed.', 'helix' )
							)
						);
						setAnnouncement(
							__(
								'The scan stopped because of an error.',
								'helix'
							)
						);
						active.current = false;
						break;
					}
					await new Promise( ( r ) =>
						setTimeout( r, 800 * retries )
					);
					continue;
				}
				if ( ! active.current || scanRef.current !== scanId ) {
					break;
				}
				absorb( p );
				const done =
					p.finished || ( p.status && p.status !== 'running' );
				if ( done ) {
					active.current = false;
					if ( p.status === 'complete' || p.finished ) {
						setAnnouncement(
							p.status === 'cancelled'
								? __( 'Scan cancelled.', 'helix' )
								: __( 'Scan finished.', 'helix' )
						);
					} else {
						setAnnouncement(
							sprintf(
								/* translators: %s: scan status */
								__(
									'Scan ended with status %s.',
									'helix'
								),
								p.status
							)
						);
					}
					if ( onFinishRef.current ) {
						onFinishRef.current( p );
					}
					break;
				}
			}
			setRunning( false );
		},
		[ absorb ]
	);

	const start = useCallback(
		async ( modules, type ) => {
			setStarting( true );
			setError( null );
			setResults( [] );
			setProgress( null );
			lastBucket.current = -1;
			try {
				const p = await api.startScan( { modules, type } );
				setStarting( false );
				absorb( p );
				setAnnouncement( __( 'Scan started.', 'helix' ) );
				if ( p && p.scan_id && ! p.finished ) {
					loop( p.scan_id );
				} else if ( p && p.finished && onFinishRef.current ) {
					onFinishRef.current( p );
				}
				return p;
			} catch ( e ) {
				setStarting( false );
				setError(
					errorMessage(
						e,
						__( 'The scan could not be started.', 'helix' )
					)
				);
				return null;
			}
		},
		[ absorb, loop ]
	);

	/** Continue a scan that is already running (e.g. after a reload). */
	const resume = useCallback(
		( p ) => {
			if ( ! p || ! p.scan_id ) {
				return;
			}
			absorb( p );
			if ( ! p.finished && ( ! p.status || p.status === 'running' ) ) {
				loop( p.scan_id );
			}
		},
		[ absorb, loop ]
	);

	const cancel = useCallback( async () => {
		const scanId = scanRef.current || ( progress && progress.scan_id );
		active.current = false;
		if ( ! scanId ) {
			return null;
		}
		try {
			const p = await api.cancelScan( scanId );
			absorb( p );
			setAnnouncement( __( 'Scan cancelled.', 'helix' ) );
			setRunning( false );
			return p;
		} catch ( e ) {
			setError(
				errorMessage(
					e,
					__( 'The scan could not be cancelled.', 'helix' )
				)
			);
			return null;
		}
	}, [ absorb, progress ] );

	const retry = useCallback( () => {
		const scanId = scanRef.current || ( progress && progress.scan_id );
		if ( scanId ) {
			scanRef.current = 0;
			loop( scanId );
		}
	}, [ loop, progress ] );

	const reset = useCallback( () => {
		active.current = false;
		scanRef.current = 0;
		setProgress( null );
		setResults( [] );
		setError( null );
		setRunning( false );
	}, [] );

	return {
		progress,
		results,
		error,
		running,
		starting,
		announcement,
		start,
		resume,
		cancel,
		retry,
		reset,
	};
}
