/**
 * useApi( fn, deps, options ) → { data, error, loading, refetch, setData }.
 *
 * `fn` returns a promise (usually an `api.*` call). It runs on mount and
 * whenever `deps` change, unless options.immediate === false. Stale responses
 * from earlier calls are ignored.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';

export default function useApi( fn, deps = [], options = {} ) {
	const { immediate = true, initialData = null, keepData = true } = options;
	const [ state, setState ] = useState( {
		data: initialData,
		error: null,
		loading: immediate,
	} );
	const callId = useRef( 0 );
	const mounted = useRef( true );
	const fnRef = useRef( fn );
	fnRef.current = fn;

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	const refetch = useCallback( ( ...args ) => {
		const call = ++callId.current;
		setState( ( s ) => ( {
			data: keepData ? s.data : initialData,
			error: null,
			loading: true,
		} ) );
		let promise;
		try {
			promise = Promise.resolve( fnRef.current( ...args ) );
		} catch ( e ) {
			promise = Promise.reject( e );
		}
		return promise.then(
			( data ) => {
				if ( mounted.current && call === callId.current ) {
					setState( { data, error: null, loading: false } );
				}
				return data;
			},
			( error ) => {
				if ( mounted.current && call === callId.current ) {
					setState( ( s ) => ( {
						data: s.data,
						error,
						loading: false,
					} ) );
				}
				return undefined;
			}
		);
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	useEffect( () => {
		if ( immediate ) {
			refetch();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, deps );

	const setData = useCallback( ( updater ) => {
		setState( ( s ) => ( {
			...s,
			data: typeof updater === 'function' ? updater( s.data ) : updater,
		} ) );
	}, [] );

	return { ...state, refetch, setData };
}
