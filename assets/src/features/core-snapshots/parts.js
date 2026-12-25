/**
 * Small building blocks shared by the Snapshot History and Reports pages.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Badge, Card, EmptyState, Icon, StatusBadge } from '../../components';
import { isMissingRoute } from '../../app';
import { formatNumber, humanize } from '../../app/formatters';
import { SEVERITIES, SNAPSHOT_TYPES, HEALTH_STATUSES } from '../../app/labels';

export const SEVERITY_KEYS = [ 'critical', 'high', 'medium', 'low', 'info' ];

export function toneForScore( score ) {
	if ( score === null || score === undefined || score === '' ) {
		return 'neutral';
	}
	const n = Number( score );
	if ( n >= 90 ) {
		return 'success';
	}
	if ( n >= 70 ) {
		return 'warning';
	}
	if ( n >= 50 ) {
		return 'orange';
	}
	return 'danger';
}

export function hasScore( score ) {
	return (
		score !== null &&
		score !== undefined &&
		score !== '' &&
		isFinite( Number( score ) )
	);
}

/** Compact score ring for tables and cards. */
export function MiniRing( { score, size = 40, stroke = 4, status } ) {
	const ok = hasScore( score );
	const value = ok ? Math.max( 0, Math.min( 100, Number( score ) ) ) : 0;
	const r = ( size - stroke ) / 2;
	const circ = 2 * Math.PI * r;
	const tone =
		status && HEALTH_STATUSES[ status ] && status !== 'unknown'
			? HEALTH_STATUSES[ status ].tone
			: toneForScore( ok ? value : null );
	const label = ok
		? sprintf(
				/* translators: %d: health score out of 100 */
				__( 'Health score %d out of 100', 'helix' ),
				Math.round( value )
			)
		: __( 'No score', 'helix' );
	return (
		<span
			className={ `hlx-miniring hlx-miniring--${ tone }` }
			role="img"
			aria-label={ label }
			style={ { width: size, height: size } }
		>
			<svg
				width={ size }
				height={ size }
				viewBox={ `0 0 ${ size } ${ size }` }
				aria-hidden="true"
				focusable="false"
			>
				<circle
					className="hlx-miniring__track"
					cx={ size / 2 }
					cy={ size / 2 }
					r={ r }
					strokeWidth={ stroke }
					fill="none"
				/>
				<circle
					className="hlx-miniring__arc"
					cx={ size / 2 }
					cy={ size / 2 }
					r={ r }
					strokeWidth={ stroke }
					fill="none"
					strokeLinecap="round"
					strokeDasharray={ circ }
					style={ {
						'--hlx-mr-circ': circ,
						strokeDashoffset: circ * ( 1 - value / 100 ),
					} }
					transform={ `rotate(-90 ${ size / 2 } ${ size / 2 })` }
				/>
			</svg>
			<span className="hlx-miniring__value" aria-hidden="true">
				{ ok ? Math.round( value ) : '–' }
			</span>
		</span>
	);
}

/** Counts per severity: shape icon + number, labelled for screen readers. */
export function SeverityCounts( { counts, hideZero = false, size = 'md' } ) {
	const c = counts || {};
	const items = SEVERITIES.filter(
		( s ) => ! hideZero || Number( c[ s.value ] || 0 ) > 0
	);
	if ( ! items.length ) {
		return (
			<span className="hlx-muted">{ __( 'None', 'helix' ) }</span>
		);
	}
	return (
		<ul className={ `hlx-sevcounts hlx-sevcounts--${ size }` }>
			{ items.map( ( s ) => {
				const n = Number( c[ s.value ] || 0 );
				return (
					<li
						key={ s.value }
						className={
							`hlx-sevcounts__item hlx-sev--${ s.value }` +
							( n ? '' : ' is-zero' )
						}
						title={ s.label }
					>
						<Icon
							name={ s.shape }
							size={ size === 'sm' ? 10 : 12 }
							strokeWidth={ 0 }
						/>
						<span aria-hidden="true">{ formatNumber( n ) }</span>
						<span className="screen-reader-text">
							{ sprintf(
								/* translators: 1: severity label, 2: count */
								__( '%1$s: %2$s', 'helix' ),
								s.label,
								formatNumber( n )
							) }
						</span>
					</li>
				);
			} ) }
		</ul>
	);
}

export function snapshotTypeLabel( type ) {
	const t = SNAPSHOT_TYPES.find( ( x ) => x.value === type );
	if ( ! t ) {
		return humanize( type || __( 'Unknown', 'helix' ) );
	}
	// Short label for tables ("Full scan (all categories)" → "Full scan").
	return t.label.replace( / \(.*\)$/, '' );
}

export function TypeBadge( { type } ) {
	return (
		<Badge tone="neutral" size="sm" icon="layers">
			{ snapshotTypeLabel( type ) }
		</Badge>
	);
}

export function SnapshotStatus( { status } ) {
	return (
		<StatusBadge status={ status || 'complete' } type="scan" size="sm" />
	);
}

/** Display name of a snapshot: its permanent number, or a fallback. */
export function snapshotName( s ) {
	if ( ! s ) {
		return '—';
	}
	if ( s.number ) {
		return s.number;
	}
	return sprintf(
		/* translators: %d: internal snapshot id */
		__( 'Snapshot #%d (unnumbered)', 'helix' ),
		Number( s.id ) || 0
	);
}

export function checksSummary( checks ) {
	const c = checks || {};
	const total = Number( c.total || 0 );
	const pass = Number( c.pass || 0 );
	return {
		total,
		pass,
		failed: Number( c.fail || 0 ) + Number( c.error || 0 ),
	};
}

/**
 * Shown when a REST route of a component that is not installed yet answers
 * 404 (the plugin skips controllers whose class does not exist).
 */
export function UnavailableCard( { error, title, description } ) {
	const missing = isMissingRoute( error );
	return (
		<Card>
			<EmptyState
				illustration="error"
				title={
					title ||
					( missing
						? __(
								'This feature is not available yet',
								'helix'
							)
						: __( 'Could not load data', 'helix' ) )
				}
				description={
					description ||
					( missing
						? __(
								'The server part of this page is not installed in this build. Other Helix pages keep working.',
								'helix'
							)
						: ( error && error.message ) ||
							__( 'The request failed.', 'helix' ) )
				}
			/>
		</Card>
	);
}

/** Normalise a REST list response ({items,…} or a plain array). */
export function asList( data, page = 1, perPage = 20 ) {
	if ( ! data ) {
		return { items: [], total: 0, page: 1, pages: 1, perPage };
	}
	if ( Array.isArray( data ) ) {
		const total = data.length;
		const pages = Math.max( 1, Math.ceil( total / perPage ) );
		const p = Math.min( Math.max( 1, page ), pages );
		return {
			items: data.slice( ( p - 1 ) * perPage, p * perPage ),
			total,
			page: p,
			pages,
			perPage,
			client: true,
		};
	}
	const items = Array.isArray( data.items ) ? data.items : [];
	return {
		items,
		total: Number( data.total ?? items.length ),
		page: Number( data.page || page ),
		pages: Number( data.pages || 1 ),
		perPage: Number( data.per_page || perPage ),
	};
}
