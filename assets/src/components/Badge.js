/**
 * Badges. Severity, status and confidence are always icon + text + colour.
 */
import { __ } from '@wordpress/i18n';
import Icon from './Icon';
import {
	SEVERITY_MAP,
	ISSUE_STATUS_MAP,
	HEALTH_STATUSES,
	CHECK_STATUSES,
	SCAN_STATUSES,
	CONFIDENCE_MAP,
	ENVIRONMENTS,
} from '../app/labels';
import { humanize } from '../app/formatters';

export function Badge( {
	tone = 'neutral',
	icon,
	size = 'md',
	className = '',
	title,
	children,
} ) {
	return (
		<span
			className={ `hlx-badge hlx-badge--${ tone } hlx-badge--${ size } ${ className }` }
			title={ title }
		>
			{ icon ? (
				<Icon name={ icon } size={ size === 'sm' ? 12 : 14 } />
			) : null }
			<span className="hlx-badge__text">{ children }</span>
		</span>
	);
}

const OPEN_STATUSES = [ 'new', 'open', 'investigating', 'reopened' ];

/**
 * @param {Object}  props
 * @param {string}  props.severity
 * @param {string}  props.status   Optional issue status: a critical badge of a
 *                                 new/open issue gets a slow, subtle pulse ring.
 * @param {boolean} props.pulse    Optional explicit override of that pulse.
 */
export function SeverityBadge( {
	severity,
	size = 'md',
	className = '',
	status,
	pulse,
} ) {
	const s = SEVERITY_MAP[ severity ] || {
		label: humanize( severity || __( 'Unknown', 'helix' ) ),
		shape: 'sev-info',
	};
	const pulsing =
		pulse !== undefined
			? !! pulse && severity === 'critical'
			: severity === 'critical' && OPEN_STATUSES.includes( status );
	return (
		<span
			className={ `hlx-badge hlx-sev hlx-sev--${ severity || 'info' } hlx-badge--${ size }${ pulsing ? ' is-pulsing' : '' } ${ className }` }
		>
			<Icon
				name={ s.shape }
				size={ size === 'sm' ? 11 : 13 }
				strokeWidth={ 0 }
			/>
			<span className="hlx-badge__text">{ s.label }</span>
		</span>
	);
}

const STATUS_SOURCES = {
	issue: ISSUE_STATUS_MAP,
	health: HEALTH_STATUSES,
	check: CHECK_STATUSES,
	scan: SCAN_STATUSES,
};

/**
 * @param {Object} props
 * @param {string} props.status
 * @param {string} props.type 'issue' | 'health' | 'check' | 'scan' (auto when omitted)
 */
export function StatusBadge( { status, type, size = 'md', className = '' } ) {
	let def = null;
	if ( type && STATUS_SOURCES[ type ] ) {
		def = STATUS_SOURCES[ type ][ status ];
	} else {
		for ( const key of [ 'issue', 'health', 'check', 'scan' ] ) {
			if ( STATUS_SOURCES[ key ][ status ] ) {
				def = STATUS_SOURCES[ key ][ status ];
				break;
			}
		}
	}
	if ( ! def ) {
		def = {
			label: humanize( status || __( 'Unknown', 'helix' ) ),
			icon: 'help-circle',
			tone: 'neutral',
		};
	}
	return (
		<Badge
			tone={ def.tone }
			icon={ def.icon }
			size={ size }
			className={ 'hlx-status ' + className }
		>
			{ def.label }
		</Badge>
	);
}

export function ConfidenceBadge( { confidence, size = 'md', className = '' } ) {
	const c = CONFIDENCE_MAP[ confidence ] || {
		label: humanize( confidence || __( 'Unknown', 'helix' ) ),
		bars: 0,
		description: '',
	};
	return (
		<span
			className={ `hlx-badge hlx-conf hlx-conf--${ confidence } hlx-badge--${ size } ${ className }` }
			title={ c.description }
		>
			<span className="hlx-conf__bars" aria-hidden="true">
				{ [ 1, 2, 3, 4 ].map( ( i ) => (
					<span key={ i } className={ i <= c.bars ? 'is-on' : '' } />
				) ) }
			</span>
			<span className="hlx-badge__text">{ c.label }</span>
			{ c.description ? (
				<span className="screen-reader-text">
					{ ' ' + c.description }
				</span>
			) : null }
		</span>
	);
}

export function CheckStatusIcon( { status, size = 18, withLabel = false } ) {
	const def = CHECK_STATUSES[ status ] || CHECK_STATUSES.info;
	return (
		<span className={ `hlx-check-icon hlx-tone--${ def.tone }` }>
			<Icon
				name={ def.icon }
				size={ size }
				title={ withLabel ? undefined : def.label }
			/>
			{ withLabel ? (
				<span className="hlx-check-icon__label">{ def.label }</span>
			) : null }
		</span>
	);
}

export function EnvironmentPill( { environment, className = '' } ) {
	const env = ENVIRONMENTS[ environment ] || {
		label: humanize( environment || __( 'Unknown', 'helix' ) ),
		tone: 'neutral',
	};
	return (
		<span
			className={ `hlx-env-pill hlx-env-pill--${ env.tone } ${ className }` }
		>
			<span className="hlx-env-pill__dot" aria-hidden="true" />
			<span className="screen-reader-text">
				{ __( 'Environment:', 'helix' ) + ' ' }
			</span>
			{ env.label }
		</span>
	);
}

export default Badge;
