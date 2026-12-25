/**
 * Shared helpers for the site rating screens.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect } from '@wordpress/element';
import { request, useApi } from '../../app';
import { bus } from '../../app/bus';
import { Icon } from '../../components';

export const PILLAR_ICONS = {
	security: 'shield',
	performance: 'gauge',
	reliability: 'activity',
	seo: 'search',
	accessibility: 'accessibility',
	content: 'file-text',
	maintenance: 'wrench',
};

export const EFFORT_LABELS = {
	minutes: __( 'Minutes', 'helix' ),
	hour: __( 'About an hour', 'helix' ),
	day: __( 'A day or more', 'helix' ),
};

export const fetchRating = () => request( '/rating' );

export function gradeTone( grade ) {
	switch ( grade ) {
		case 'A+':
		case 'A':
			return 'success';
		case 'B':
			return 'brand';
		case 'C':
			return 'warning';
		case 'D':
			return 'orange';
		case 'F':
			return 'danger';
		default:
			return 'neutral';
	}
}

/** Signed change, e.g. "+3". */
export function signed( n ) {
	if ( n === null || n === undefined || isNaN( n ) ) {
		return '–';
	}
	const v = Number( n );
	if ( v > 0 ) {
		return '+' + v;
	}
	if ( v < 0 ) {
		return '−' + Math.abs( v );
	}
	return '0';
}

/**
 * Delta chip: arrow + signed number; colour is never the only signal.
 *
 * @param {Object} props
 * @param {number} props.value Change.
 * @param {string} props.label Accessible description (e.g. "since last scan").
 */
export function Delta( { value, label } ) {
	if ( value === null || value === undefined ) {
		return (
			<span className="hlx-f-site-rating__delta is-none">
				{ __( 'No earlier data', 'helix' ) }
			</span>
		);
	}
	const dir = value > 0 ? 'up' : value < 0 ? 'down' : 'flat';
	const icon = dir === 'up' ? 'arrow-up' : dir === 'down' ? 'arrow-down' : 'minus';
	const text =
		dir === 'flat'
			? sprintf(
					/* translators: %s: period, e.g. "since last scan" */
					__( 'No change %s', 'helix' ),
					label
			  )
			: sprintf(
					/* translators: 1: signed points, 2: period */
					__( '%1$s points %2$s', 'helix' ),
					signed( value ),
					label
			  );
	return (
		<span
			className={ 'hlx-f-site-rating__delta is-' + dir }
			title={ text }
		>
			<Icon name={ icon } size={ 16 } />
			<span className="hlx-num" aria-hidden="true">{ signed( value ) }</span>
			<span className="screen-reader-text">{ text }</span>
		</span>
	);
}

/** Points with one decimal max. */
export function pts( n ) {
	const v = Math.round( Number( n || 0 ) * 10 ) / 10;
	return String( v );
}

/**
 * Rating data that refreshes after scans and issue changes.
 *
 * @param {Function} fn   Request factory.
 * @param {Array}    deps Dependencies.
 */
export function useLive( fn, deps = [] ) {
	const state = useApi( fn, deps );
	const { refetch } = state;
	useEffect( () => {
		const offs = [
			bus.on( 'refresh:/rating', () => refetch() ),
			bus.on( 'scan:finished', () => refetch() ),
		];
		return () => offs.forEach( ( off ) => off() );
	}, [ refetch ] );
	return state;
}
