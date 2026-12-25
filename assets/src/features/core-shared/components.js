/**
 * UI pieces shared by the Security, Performance and Database pages:
 * Gauge, MetricTile, CheckList, AuditNotice, NotScanned and useAuditScan.
 */
import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CheckStatusIcon,
	CountUp,
	EmptyState,
	Icon,
	KeyValue,
	Reveal,
	ScanProgress,
	useInView,
	useToast,
} from '../../components';
import { useScanRunner, formatNumber, formatDuration } from '../../app';
import { CHECK_STATUSES } from '../../app/labels';
import { asObject } from './data';
import './style.scss';

/**
 * Half-circle gauge. `value` / `max` decide the fill; `tone` the colour.
 * The arc sweeps from 0 when it scrolls into view.
 * @param root0
 * @param root0.value
 * @param root0.max
 * @param root0.label
 * @param root0.valueText
 * @param root0.caption
 * @param root0.tone
 * @param root0.size
 * @param root0.stroke
 * @param root0.className
 */
export function Gauge( {
	value = 0,
	max = 100,
	label,
	valueText,
	caption,
	tone,
	size = 200,
	stroke = 16,
	className = '',
} ) {
	const ref = useRef( null );
	const inView = useInView( ref );
	const ratio = max > 0 ? Math.max( 0, Math.min( 1, value / max ) ) : 0;
	const autoTone =
		tone ||
		( ratio >= 1 ? 'danger' : ratio >= 0.75 ? 'warning' : 'success' );
	const r = ( size - stroke ) / 2;
	const cy = size / 2;
	const half = Math.PI * r;
	const path = `M ${ stroke / 2 } ${ cy } A ${ r } ${ r } 0 0 1 ${
		size - stroke / 2
	} ${ cy }`;
	const height = size / 2 + stroke / 2 + 2;
	return (
		<figure
			ref={ ref }
			className={ `hlx-gauge hlx-gauge--${ autoTone } ${
				inView ? 'is-in' : ''
			} ${ className }` }
		>
			<div className="hlx-gauge__graphic">
				<svg
					width={ size }
					height={ height }
					viewBox={ `0 0 ${ size } ${ height }` }
					role="img"
					aria-label={ sprintf(
						/* translators: 1: gauge name, 2: value text */
						__( '%1$s: %2$s', 'helix' ),
						label,
						valueText ||
							formatNumber( Math.round( ratio * 100 ) ) + '%'
					) }
				>
					<path
						d={ path }
						className="hlx-gauge__track"
						fill="none"
						strokeWidth={ stroke }
						strokeLinecap="round"
					/>
					<path
						d={ path }
						className={ 'hlx-gauge__arc hlx-fill--' + autoTone }
						fill="none"
						strokeWidth={ stroke }
						strokeLinecap="round"
						style={ {
							strokeDasharray: half,
							strokeDashoffset:
								half * ( 1 - ( inView ? ratio : 0 ) ),
						} }
					/>
				</svg>
				<div className="hlx-gauge__center" aria-hidden="true">
					<span className="hlx-gauge__value">
						{ valueText || (
							<CountUp
								value={ Math.round( ratio * 100 ) }
								format={ ( v ) => formatNumber( v ) + '%' }
							/>
						) }
					</span>
					{ label ? (
						<span className="hlx-gauge__label">{ label }</span>
					) : null }
				</div>
			</div>
			{ caption ? (
				<figcaption className="hlx-gauge__caption">
					{ caption }
				</figcaption>
			) : null }
		</figure>
	);
}

/**
 * Big metric with an animated number. value: number|null; decimals; unit.
 * @param root0
 * @param root0.label
 * @param root0.value
 * @param root0.decimals
 * @param root0.unit
 * @param root0.display
 * @param root0.icon
 * @param root0.tone
 * @param root0.hint
 * @param root0.className
 */
export function MetricTile( {
	label,
	value,
	decimals = 0,
	unit,
	display,
	icon,
	tone = 'brand',
	hint,
	className = '',
} ) {
	const has =
		value !== null && value !== undefined && isFinite( Number( value ) );
	return (
		<Card className={ 'hlx-metric hlx-metric--' + tone + ' ' + className }>
			<div className="hlx-metric__top">
				{ icon ? (
					<span className={ 'hlx-metric__icon hlx-tone--' + tone }>
						<Icon name={ icon } size={ 18 } />
					</span>
				) : null }
				<span className="hlx-metric__label">{ label }</span>
			</div>
			<div className="hlx-metric__value">
				{ display !== undefined ? (
					<span className="hlx-metric__num">{ display }</span>
				) : (
					<span className="hlx-metric__num">
						{ has ? (
							<CountUp
								value={ Number( value ) }
								decimals={ decimals }
							/>
						) : (
							'—'
						) }
					</span>
				) }
				{ unit && has && display === undefined ? (
					<span className="hlx-metric__unit">{ unit }</span>
				) : null }
			</div>
			{ hint ? <div className="hlx-metric__hint">{ hint }</div> : null }
		</Card>
	);
}

function hasData( d ) {
	return d && typeof d === 'object' && Object.keys( d ).length > 0;
}

function cleanData( d ) {
	const out = { ...asObject( d ) };
	delete out.notice;
	delete out.held_back_on_local;
	return out;
}

function CheckItem( { result, showDetails } ) {
	const [ open, setOpen ] = useState( false );
	const def = CHECK_STATUSES[ result.status ] || CHECK_STATUSES.info;
	const details = cleanData( result.data );
	const findings = Array.isArray( result.findings ) ? result.findings : [];
	return (
		<li className={ 'hlx-audit-check hlx-audit-check--' + result.status }>
			<CheckStatusIcon status={ result.status } size={ 18 } />
			<div className="hlx-audit-check__body">
				<div className="hlx-audit-check__head">
					<span className="hlx-audit-check__title">
						{ result.title || result.check }
					</span>
					<span
						className={
							'hlx-audit-check__status hlx-tone--' + def.tone
						}
					>
						{ def.label }
					</span>
					{ findings.length ? (
						<span className="hlx-audit-check__count">
							{ sprintf(
								/* translators: %d: number of findings */
								_n(
									'%d finding',
									'%d findings',
									findings.length,
									'helix'
								),
								findings.length
							) }
						</span>
					) : null }
					{ result.duration_ms ? (
						<span className="hlx-audit-check__time">
							{ formatDuration( result.duration_ms ) }
						</span>
					) : null }
				</div>
				{ result.message ? (
					<p className="hlx-audit-check__msg">{ result.message }</p>
				) : null }
				{ result.limitation ? (
					<p className="hlx-audit-check__limit">
						<Icon name="info" size={ 14 } />
						<span>
							<strong>
								{ __( 'Limitation:', 'helix' ) }
							</strong>{ ' ' }
							{ result.limitation }
						</span>
					</p>
				) : null }
				{ showDetails && hasData( details ) ? (
					<>
						<button
							type="button"
							className="hlx-linkbtn hlx-audit-check__toggle"
							aria-expanded={ open ? 'true' : 'false' }
							onClick={ () => setOpen( ( o ) => ! o ) }
						>
							<Icon
								name={ open ? 'chevron-up' : 'chevron-down' }
								size={ 14 }
							/>
							{ open
								? __( 'Hide raw data', 'helix' )
								: __( 'Show raw data', 'helix' ) }
						</button>
						{ open ? (
							<KeyValue
								items={ details }
								className="hlx-audit-check__data"
							/>
						) : null }
					</>
				) : null }
			</div>
		</li>
	);
}

/**
 * List of check results (status icon + text, never colour alone).
 * @param root0
 * @param root0.results
 * @param root0.showDetails
 * @param root0.emptyMessage
 */
export function CheckList( {
	results = [],
	showDetails = true,
	emptyMessage,
} ) {
	const list = results.filter( Boolean );
	if ( ! list.length ) {
		return (
			<p className="hlx-muted">
				{ emptyMessage ||
					__( 'No results for these checks yet.', 'helix' ) }
			</p>
		);
	}
	return (
		<Reveal as="ul" stagger={ 40 } className="hlx-audit-checks">
			{ list.map( ( r ) => (
				<CheckItem
					key={ r.module + ':' + r.check }
					result={ r }
					showDetails={ showDetails }
				/>
			) ) }
		</Reveal>
	);
}

/**
 * Prominent explanatory notice. tone: info | warning | success | brand.
 * @param root0
 * @param root0.icon
 * @param root0.tone
 * @param root0.title
 * @param root0.children
 */
export function AuditNotice( {
	icon = 'info',
	tone = 'info',
	title,
	children,
} ) {
	return (
		<div
			className={ 'hlx-audit-notice hlx-audit-notice--' + tone }
			role="note"
		>
			<span className="hlx-audit-notice__icon" aria-hidden="true">
				<Icon name={ icon } size={ 20 } />
			</span>
			<div className="hlx-audit-notice__text">
				{ title ? <strong>{ title }</strong> : null }
				<span>{ children }</span>
			</div>
		</div>
	);
}

/**
 * Small "no data" message inside a panel.
 * @param root0
 * @param root0.children
 */
export function NoData( { children } ) {
	return (
		<p className="hlx-audit-nodata">
			<Icon name="minus-circle" size={ 14 } />
			<span>
				{ children ||
					__( 'Not measured in the latest scan.', 'helix' ) }
			</span>
		</p>
	);
}

/**
 * Scan control for a page: returns { button, panel, running }.
 * @param root0
 * @param root0.modules
 * @param root0.type
 * @param root0.label
 * @param root0.onDone
 */
export function useAuditScan( { modules, type, label, onDone } ) {
	const toast = useToast();
	const runner = useScanRunner( {
		onFinish: ( p ) => {
			const s = p && p.sync;
			if ( p && p.status === 'cancelled' ) {
				toast.info( __( 'Scan cancelled.', 'helix' ) );
			} else {
				toast.success(
					s
						? sprintf(
								/* translators: 1: new issues, 2: reopened, 3: resolved */
								__(
									'Scan finished: %1$d new, %2$d reopened, %3$d resolved.',
									'helix'
								),
								s.new || 0,
								s.reopened || 0,
								s.resolved || 0
							)
						: __( 'Scan finished.', 'helix' ),
					{ title: label }
				);
			}
			if ( onDone ) {
				onDone( p );
			}
		},
	} );
	const button = ( variant = 'hero' ) => (
		<Button
			variant={ variant }
			icon="scan"
			onClick={ () => runner.start( modules, type ) }
			loading={ runner.starting }
			disabled={ runner.running }
		>
			{ runner.running
				? __( 'Scanning…', 'helix' )
				: sprintf(
						/* translators: %s: area name, e.g. "security" */
						__( 'Run %s scan', 'helix' ),
						label.toLowerCase()
					) }
		</Button>
	);
	const panel =
		runner.progress || runner.error ? (
			<Card className="hlx-fade-in">
				<ScanProgress
					runner={ runner }
					compact
					onCancel={ runner.cancel }
					title={ sprintf(
						/* translators: %s: area name */
						__( 'Scanning %s…', 'helix' ),
						label
					) }
				/>
			</Card>
		) : null;
	return { button, panel, running: runner.running };
}

/**
 * Page-level state when no snapshot has run the module(s) yet.
 * @param root0
 * @param root0.title
 * @param root0.description
 * @param root0.action
 * @param root0.missingRoute
 */
export function NotScanned( { title, description, action, missingRoute } ) {
	return (
		<Card padding="lg">
			<EmptyState
				illustration={ missingRoute ? 'error' : 'scan' }
				title={
					missingRoute
						? __( 'Snapshot data is not available', 'helix' )
						: title
				}
				description={
					missingRoute
						? __(
								'The snapshot history API is not installed, so the latest results cannot be loaded. Issues are still listed below.',
								'helix'
							)
						: description
				}
				action={ missingRoute ? null : action }
			/>
		</Card>
	);
}

/**
 * Pretty status pill for on/off style states.
 * @param root0
 * @param root0.on
 * @param root0.onLabel
 * @param root0.offLabel
 * @param root0.unknown
 * @param root0.warnOff
 */
export function StatePill( {
	on,
	onLabel,
	offLabel,
	unknown,
	warnOff = true,
} ) {
	if ( unknown ) {
		return (
			<span className="hlx-state hlx-state--unknown">
				<Icon name="help-circle" size={ 14 } />
				<span>{ __( 'Unknown', 'helix' ) }</span>
			</span>
		);
	}
	let toneKey = 'off';
	if ( on ) {
		toneKey = 'on';
	} else if ( ! warnOff ) {
		toneKey = 'neutral';
	}
	return (
		<span className={ 'hlx-state hlx-state--' + toneKey }>
			<Icon name={ on ? 'check-circle' : 'x-circle' } size={ 14 } />
			<span>
				{ on
					? onLabel || __( 'Active', 'helix' )
					: offLabel || __( 'Not detected', 'helix' ) }
			</span>
		</span>
	);
}
