/**
 * Shared helpers for the seo-suite screens.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { request } from '../../app';

export const isActive = ( job ) => !! job && ( job.status === 'queued' || job.status === 'running' );

/** Drive a background job from the page (POST jobs/<id>/tick) until it ends. */
export function useJob( initial, onDone ) {
	const [ job, setJob ] = useState( null );
	const timer = useRef( null );
	const alive = useRef( true );
	const done = useRef( onDone );
	done.current = onDone;

	const failures = useRef( 0 );

	const loop = useCallback( ( current ) => {
		window.clearTimeout( timer.current );
		if ( ! alive.current || ! isActive( current ) ) {
			return;
		}
		// Back off after a failed tick; after 5 failures in a row leave the job to WP-Cron.
		const wait = 600 * Math.pow( 2, failures.current );
		timer.current = window.setTimeout( () => {
			request( '/jobs/' + encodeURIComponent( current.id ) + '/tick', { method: 'POST' } )
				.then( ( next ) => {
					failures.current = 0;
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
				.catch( () => {
					failures.current += 1;
					if ( failures.current < 5 ) {
						loop( current );
					}
				} );
		}, wait );
	}, [] );

	useEffect( () => () => {
		alive.current = false;
		window.clearTimeout( timer.current );
	}, [] );

	useEffect( () => {
		if ( isActive( initial ) && ( ! job || job.id !== initial.id ) ) {
			setJob( initial );
			loop( initial );
		}
	}, [ initial && initial.id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const track = useCallback( ( next ) => {
		setJob( next );
		loop( next );
	}, [ loop ] );

	return { job, running: isActive( job ), track };
}

export const fmtInt = ( n ) => ( Number( n ) || 0 ).toLocaleString();
export const fmtPct = ( n ) => ( ( Number( n ) || 0 ) * 100 ).toFixed( 1 ) + '%';
export const fmtPos = ( n ) => ( Number( n ) ? Number( n ).toFixed( 1 ) : '—' );

/** Signed delta text: "+12" / "−4" with a tone. Lower is better for positions. */
export function delta( cur, prev, lowerIsBetter = false ) {
	const d = ( Number( cur ) || 0 ) - ( Number( prev ) || 0 );
	if ( ! prev || ! d ) {
		return { text: '', tone: 'neutral' };
	}
	const good = lowerIsBetter ? d < 0 : d > 0;
	const abs = Math.abs( d );
	const text = ( d > 0 ? '+' : '−' ) + ( abs % 1 ? abs.toFixed( 1 ) : abs.toLocaleString() );
	return { text, tone: good ? 'success' : 'danger' };
}

export function displayUrl( url ) {
	try {
		const u = new URL( url );
		return decodeURIComponent( u.pathname + u.search ) || '/';
	} catch ( e ) {
		return url;
	}
}

export function downloadText( filename, text, type = 'text/csv' ) {
	const blob = new window.Blob( [ text ], { type: type + ';charset=utf-8' } );
	const a = document.createElement( 'a' );
	a.href = window.URL.createObjectURL( blob );
	a.download = filename;
	document.body.appendChild( a );
	a.click();
	window.setTimeout( () => {
		window.URL.revokeObjectURL( a.href );
		a.remove();
	}, 0 );
}

export const CODE_LABELS = {
	301: __( '301 Moved permanently', 'helix' ),
	302: __( '302 Found (temporary)', 'helix' ),
	307: __( '307 Temporary redirect', 'helix' ),
	410: __( '410 Gone', 'helix' ),
	451: __( '451 Unavailable for legal reasons', 'helix' ),
};

export const QUERY_LABELS = {
	ignore: __( 'Ignore the query string', 'helix' ),
	exact: __( 'Query string must match exactly', 'helix' ),
	pass: __( 'Pass the query string to the target', 'helix' ),
};

export function conflictText( conflict ) {
	return conflict
		? sprintf( /* translators: %s: plugin name */ __( '%s is active and already prints these tags, so Helix keeps its own output off to avoid duplicates.', 'helix' ), conflict.name )
		: '';
}
