/**
 * Settings form state shared by the Settings and Monitoring pages:
 * load GET /settings, keep a draft, validate on the client with the same
 * rules as the server (Core\Settings::schema), save only changed keys and map
 * server validation errors (data.params) back to fields.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { api, errorMessage, useApi } from '../../app';

/** Mirrors Core\Settings::schema(): type, [min, max]. */
export const SCHEMA = {
	external_checks: { type: 'bool' },
	capture_php_errors: { type: 'bool' },
	capture_js_errors: { type: 'bool' },
	log_max_mb: { type: 'int', min: 1, max: 100 },
	retention_days: { type: 'int', min: 1, max: 3650 },
	max_snapshots: { type: 'int', min: 1, max: 1000 },
	share_links_enabled: { type: 'bool' },
	share_link_hours: { type: 'int', min: 1, max: 720 },
	redact_emails: { type: 'bool' },
	monitoring_enabled: { type: 'bool' },
	schedule_daily: { type: 'bool' },
	schedule_weekly: { type: 'bool' },
	alert_emails: { type: 'emails' },
	alert_min_severity: {
		type: 'enum',
		values: [ 'critical', 'high', 'medium', 'low', 'info' ],
	},
	alert_throttle_hours: { type: 'int', min: 1, max: 720 },
	disk_threshold_mb: { type: 'int', min: 0, max: 10485760 },
	db_growth_percent: { type: 'int', min: 1, max: 1000 },
	delete_data_on_uninstall: { type: 'bool' },
	appearance: { type: 'enum', values: [ 'auto', 'light', 'dark' ] },
};

const EMAIL_RE = /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]+$/;

export function splitEmails( value ) {
	return String( value || '' )
		.split( /[\s,;]+/ )
		.map( ( s ) => s.trim() )
		.filter( Boolean );
}

export function validateField( key, value ) {
	const def = SCHEMA[ key ];
	if ( ! def ) {
		return '';
	}
	if ( def.type === 'int' ) {
		const str = String(
			value === null || value === undefined ? '' : value
		).trim();
		if ( ! /^-?\d+$/.test( str ) ) {
			return __( 'Enter a whole number.', 'helix' );
		}
		const n = parseInt( str, 10 );
		if ( n < def.min || n > def.max ) {
			return sprintf(
				/* translators: 1: minimum, 2: maximum */
				__( 'Enter a number between %1$s and %2$s.', 'helix' ),
				def.min.toLocaleString(),
				def.max.toLocaleString()
			);
		}
	}
	if ( def.type === 'emails' ) {
		const parts = splitEmails( value );
		const bad = parts.filter( ( p ) => ! EMAIL_RE.test( p ) );
		if ( bad.length ) {
			return sprintf(
				/* translators: %s: invalid addresses */
				__( 'Not a valid email address: %s', 'helix' ),
				bad.slice( 0, 3 ).join( ', ' )
			);
		}
		if ( new Set( parts ).size > 20 ) {
			return __( 'At most 20 recipients are allowed.', 'helix' );
		}
	}
	if ( def.type === 'enum' && ! def.values.includes( value ) ) {
		return __( 'Choose one of the listed values.', 'helix' );
	}
	return '';
}

function normalise( key, value ) {
	const def = SCHEMA[ key ];
	if ( ! def ) {
		return value;
	}
	if ( def.type === 'bool' ) {
		return !! value;
	}
	if ( def.type === 'int' ) {
		return parseInt( String( value ).trim(), 10 );
	}
	if ( def.type === 'emails' ) {
		return splitEmails( value ).join( ', ' );
	}
	return value;
}

function same( key, a, b ) {
	const def = SCHEMA[ key ];
	if ( def && def.type === 'int' ) {
		return String( a ).trim() === String( b ).trim();
	}
	if ( def && def.type === 'emails' ) {
		return splitEmails( a ).join( ',' ) === splitEmails( b ).join( ',' );
	}
	return a === b;
}

/**
 * @param {string[]} keys Keys this form edits (others are never sent).
 */
export default function useSettingsForm( keys ) {
	const { data, error, loading, refetch, setData } = useApi(
		() => api.getSettings(),
		[]
	);
	const [ draft, setDraft ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ saveError, setSaveError ] = useState( '' );
	const [ savedAt, setSavedAt ] = useState( null );

	// Draft starts as the stored values.
	useEffect( () => {
		if ( data ) {
			const d = {};
			keys.forEach( ( k ) => {
				d[ k ] = data[ k ];
			} );
			setDraft( d );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ data ] );

	const changed = useMemo( () => {
		if ( ! data ) {
			return [];
		}
		return keys.filter( ( k ) => ! same( k, draft[ k ], data[ k ] ) );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ draft, data ] );

	const set = useCallback( ( key, value ) => {
		setDraft( ( d ) => ( { ...d, [ key ]: value } ) );
		setErrors( ( e ) => {
			if ( ! e[ key ] ) {
				return e;
			}
			const next = { ...e };
			delete next[ key ];
			return next;
		} );
		setSaveError( '' );
	}, [] );

	const blur = useCallback(
		( key ) => {
			const msg = validateField( key, draft[ key ] );
			setErrors( ( e ) => {
				const next = { ...e };
				if ( msg ) {
					next[ key ] = msg;
				} else {
					delete next[ key ];
				}
				return next;
			} );
		},
		[ draft ]
	);

	const reset = useCallback( () => {
		if ( data ) {
			const d = {};
			keys.forEach( ( k ) => {
				d[ k ] = data[ k ];
			} );
			setDraft( d );
		}
		setErrors( {} );
		setSaveError( '' );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ data ] );

	/**
	 * Save changed keys (or the given overrides immediately, e.g. a toggle).
	 *
	 * @param {Object} overrides Optional extra values to save with the draft.
	 * @return {Promise<boolean>} True when saved.
	 */
	const save = useCallback(
		async ( overrides = null ) => {
			const values = { ...draft, ...( overrides || {} ) };
			const toSend = keys.filter(
				( k ) =>
					( overrides && k in overrides ) ||
					! same( k, values[ k ], data ? data[ k ] : undefined )
			);
			const clientErrors = {};
			toSend.forEach( ( k ) => {
				const msg = validateField( k, values[ k ] );
				if ( msg ) {
					clientErrors[ k ] = msg;
				}
			} );
			if ( Object.keys( clientErrors ).length ) {
				setErrors( clientErrors );
				setSaveError(
					__(
						'Fix the highlighted fields and save again.',
						'helix'
					)
				);
				return false;
			}
			if ( ! toSend.length ) {
				return true;
			}
			const body = {};
			toSend.forEach( ( k ) => {
				body[ k ] = normalise( k, values[ k ] );
			} );
			setSaving( true );
			setSaveError( '' );
			try {
				const next = await api.saveSettings( body );
				setData( next );
				setErrors( {} );
				setSavedAt( Date.now() );
				setSaving( false );
				return true;
			} catch ( e ) {
				const params = ( e && e.data && e.data.params ) || {};
				const fieldErrors = {};
				Object.keys( params ).forEach( ( k ) => {
					if ( SCHEMA[ k ] ) {
						fieldErrors[ k ] = String( params[ k ] );
					}
				} );
				setErrors( fieldErrors );
				setSaveError(
					errorMessage(
						e,
						__( 'The settings could not be saved.', 'helix' )
					)
				);
				setSaving( false );
				return false;
			}
		},
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ draft, data ]
	);

	return {
		settings: data,
		error,
		loading,
		refetch,
		draft,
		set,
		blur,
		errors,
		changed,
		dirty: changed.length > 0,
		save,
		saving,
		saveError,
		savedAt,
		reset,
	};
}
