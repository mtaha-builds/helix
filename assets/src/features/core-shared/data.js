/**
 * Data helpers shared by the Security, Performance and Database pages.
 *
 * useLatestResults( modules ) finds, for every module, the newest complete
 * snapshot that ran it, loads those snapshots (once each) and returns the
 * module's check results keyed by check slug.
 */
import { useMemo } from '@wordpress/element';
import { api, useApi, isMissingRoute } from '../../app';

export function snapshotModules( s ) {
	let m = s && s.modules;
	if ( typeof m === 'string' ) {
		try {
			m = JSON.parse( m );
		} catch {
			m = m.split( ',' );
		}
	}
	return Array.isArray( m ) ? m : [];
}

export function asArray( v ) {
	return Array.isArray( v ) ? v : [];
}

export function asObject( v ) {
	return v && typeof v === 'object' && ! Array.isArray( v ) ? v : {};
}

export function num( v, fallback = 0 ) {
	const n = Number( v );
	return isFinite( n ) ? n : fallback;
}

/**
 * @param {string[]} modules Module slugs, e.g. [ 'security', 'files' ].
 * @param {number}   refresh Change to reload.
 */
export function useLatestResults( modules, refresh = 0 ) {
	const key = modules.join( ',' );
	const list = useApi(
		() => api.getSnapshots( { per_page: 50, status: 'complete' } ),
		[ key, refresh ]
	);

	// module → snapshot summary (newest first in the list).
	const picks = useMemo( () => {
		const items = ( list.data && list.data.items ) || [];
		const out = {};
		modules.forEach( ( m ) => {
			const found = items.find( ( s ) => {
				const mods = snapshotModules( s );
				return (
					( ! s.status || s.status === 'complete' ) &&
					( mods.includes( m ) || mods.includes( 'all' ) )
				);
			} );
			if ( found ) {
				out[ m ] = found;
			}
		} );
		return out;
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ list.data, key ] );

	const ids = useMemo(
		() =>
			Array.from(
				new Set( Object.values( picks ).map( ( s ) => s.id ) )
			).sort( ( a, b ) => b - a ),
		[ picks ]
	);
	const idKey = ids.join( ',' );

	const details = useApi(
		() =>
			ids.length
				? Promise.all( ids.map( ( id ) => api.getSnapshot( id ) ) )
				: Promise.resolve( [] ),
		[ idKey, refresh ]
	);

	const value = useMemo( () => {
		const byModule = {};
		const snapshotFor = {};
		const loaded = asArray( details.data );
		modules.forEach( ( m ) => {
			const pick = picks[ m ];
			if ( ! pick ) {
				return;
			}
			const snap = loaded.find( ( d ) => d && d.id === pick.id );
			if ( ! snap ) {
				return;
			}
			snapshotFor[ m ] = snap;
			const lims = asArray( snap.limitations );
			const checks = {};
			asArray( snap.results )
				.filter( ( r ) => r && r.module === m )
				.forEach( ( r ) => {
					let res = r;
					if ( ! r.limitation ) {
						const l = lims.find(
							( x ) =>
								x.module === r.module && x.check === r.check
						);
						if ( l && l.note ) {
							res = { ...r, limitation: l.note };
						}
					}
					checks[ r.check ] = res;
				} );
			byModule[ m ] = checks;
		} );
		return { byModule, snapshotFor };
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ details.data, picks, key ] );

	const error = list.error || details.error;
	const missingRoute = !! error && isMissingRoute( error );
	// Details belong to the current id set only when every picked snapshot is loaded; until
	// then (including the render before the details request starts) keep showing skeletons
	// instead of flashing the "not scanned yet" state.
	const loadedIds = asArray( details.data ).map( ( d ) => d && d.id );
	const detailsReady = ids.every( ( id ) => loadedIds.includes( id ) );
	const loading =
		list.loading ||
		( ids.length > 0 && ! detailsReady && ! details.error );

	/**
	 * Check result (or null) for module + check.
	 * @param module
	 * @param check
	 */
	const get = ( module, check ) =>
		( value.byModule[ module ] && value.byModule[ module ][ check ] ) ||
		null;
	/**
	 * Structured data object of a check ({} when absent).
	 * @param module
	 * @param check
	 */
	const data = ( module, check ) => {
		const r = get( module, check );
		return r ? asObject( r.data ) : {};
	};
	/**
	 * All results of a module as a list.
	 * @param module
	 */
	const results = ( module ) =>
		Object.values( value.byModule[ module ] || {} );

	const newest = Object.values( value.snapshotFor ).sort(
		( a, b ) => ( b.id || 0 ) - ( a.id || 0 )
	)[ 0 ];

	return {
		loading,
		error: missingRoute ? null : error,
		missingRoute,
		scanned: Object.keys( value.byModule ).length > 0,
		hasModule: ( m ) => !! value.byModule[ m ],
		snapshotFor: value.snapshotFor,
		newest: newest || null,
		get,
		data,
		results,
		refetch: () => {
			list.refetch();
		},
	};
}

/** Worst check status of a list (fail > error > warn > info > pass > skip > na). */
const STATUS_RANK = {
	fail: 0,
	error: 1,
	warn: 2,
	info: 3,
	pass: 4,
	skip: 5,
	na: 6,
};

export function worstStatus( results ) {
	let best = null;
	asArray( results ).forEach( ( r ) => {
		if ( ! r ) {
			return;
		}
		if (
			best === null ||
			( STATUS_RANK[ r.status ] ?? 9 ) < ( STATUS_RANK[ best ] ?? 9 )
		) {
			best = r.status;
		}
	} );
	return best;
}

export function isProblem( r ) {
	return !! r && [ 'fail', 'error', 'warn' ].includes( r.status );
}

/** Severity weights and confidence multipliers from the architecture contract. */
const WEIGHTS = { critical: 25, high: 12, medium: 5, low: 1, info: 0 };
const CONF = { confirmed: 1, likely: 0.8, possible: 0.5, informational: 0 };

export function postureFromIssues( issues ) {
	let sum = 0;
	let critical = false;
	let high = false;
	let medium = false;
	asArray( issues ).forEach( ( i ) => {
		const w = WEIGHTS[ i.severity ] || 0;
		const c = CONF[ i.confidence ] ?? 0.8;
		sum += w * c;
		if (
			i.severity === 'critical' &&
			( i.confidence === 'confirmed' || i.confidence === 'likely' )
		) {
			critical = true;
		}
		if ( i.severity === 'high' ) {
			high = true;
		}
		if ( i.severity === 'medium' ) {
			medium = true;
		}
	} );
	let status = 'healthy';
	if ( critical ) {
		status = 'critical';
	} else if ( high ) {
		status = 'at_risk';
	} else if ( medium ) {
		status = 'attention';
	}
	return { score: Math.max( 0, Math.round( 100 - sum ) ), status };
}

/**
 * Strip a query string for display (keeps the path readable).
 * @param url
 */
export function shortUrl( url ) {
	const s = String( url || '' );
	const q = s.indexOf( '?' );
	return q > -1 ? s.slice( 0, q ) : s;
}

/**
 * Last path segment of a URL.
 * @param url
 */
export function baseName( url ) {
	const s = shortUrl( url ).replace( /\/+$/, '' );
	const i = s.lastIndexOf( '/' );
	return i > -1 ? s.slice( i + 1 ) || s : s;
}
