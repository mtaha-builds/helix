/**
 * Live scan progress: overall bar with percent, per-module chips, current
 * check, scrolling recent results, failed/skipped counts, cancel, live region.
 * Feed it the state returned by app/useScanRunner.
 *
 * Motion: ECG heartbeat beats fast while running, module chips pulse while
 * their checks run and tick to a check/cross icon when done, the progress bar
 * shimmers, finished checks slide into the feed, the percentage counts.
 */
import { __, sprintf } from '@wordpress/i18n';
import Icon from './Icon';
import Button from './Button';
import ProgressBar from './ProgressBar';
import { CheckStatusIcon, StatusBadge } from './Badge';
import { LiveRegion } from './Misc';
import { Heartbeat } from './Motion';
import { useCountUp } from './hooks';
import { categoryIcon, categoryLabel } from '../app/labels';
import { formatNumber } from '../app/formatters';

function moduleState( m ) {
	if ( m.status ) {
		return m.status;
	}
	if ( m.total && m.done >= m.total ) {
		return 'done';
	}
	return m.done > 0 ? 'running' : 'pending';
}

export default function ScanProgress( {
	runner,
	compact = false,
	onCancel,
	title,
} ) {
	const { progress, results, error, running, announcement, retry } = runner;
	const p = progress || {};
	const pct = Math.max( 0, Math.min( 100, Number( p.percent ) || 0 ) );
	const shownPct = useCountUp( pct, 450, { from: pct } );
	if ( ! progress && ! error ) {
		return null;
	}
	const isRunning = running || p.status === 'running';
	let pulseStatus = p.status || 'running';
	if ( isRunning ) {
		pulseStatus = 'running';
	} else if ( error ) {
		pulseStatus = 'failed';
	}
	const modules = Array.isArray( p.modules ) ? p.modules : [];
	const recent = [ ...( results || [] ) ].reverse();
	const current = p.current;

	return (
		<div
			className={
				'hlx-scan' +
				( compact ? ' hlx-scan--compact' : '' ) +
				( isRunning ? ' is-running' : '' )
			}
		>
			<LiveRegion message={ announcement } />
			<div className="hlx-scan__head">
				<div className="hlx-scan__title">
					<span className="hlx-scan__pulse" aria-hidden="true">
						<Icon
							key={ isRunning ? 'run' : 'done' }
							className="hlx-scan__pulse-icon"
							name={ isRunning ? 'activity' : 'check-circle' }
							size={ 20 }
						/>
					</span>
					<div>
						<h2>
							{ title ||
								( isRunning
									? __( 'Scanning your site…', 'helix' )
									: __( 'Scan progress', 'helix' ) ) }
						</h2>
						{ p.status ? (
							<StatusBadge
								status={ p.status }
								type="scan"
								size="sm"
							/>
						) : null }
					</div>
				</div>
				<Heartbeat
					className="hlx-scan__ecg"
					status={ pulseStatus }
					active={ isRunning }
					height={ 40 }
				/>
				<div className="hlx-scan__percent" aria-hidden="true">
					{ formatNumber( Math.round( shownPct ) ) }
					<span>%</span>
				</div>
			</div>

			<ProgressBar
				value={ pct }
				active={ isRunning }
				tone={
					p.status === 'complete' && ! isRunning ? 'success' : 'brand'
				}
				size="lg"
				label={ __( 'Overall progress', 'helix' ) }
				valueText={ sprintf(
					/* translators: 1: checks done, 2: total checks */
					__( '%1$d of %2$d checks done', 'helix' ),
					p.done || 0,
					p.total || 0
				) }
			/>

			<div className="hlx-scan__counts">
				<span>
					<Icon name="check-circle" size={ 14 } />
					{ sprintf(
						/* translators: 1: checks done, 2: total checks */
						__( '%1$s of %2$s checks', 'helix' ),
						formatNumber( p.done || 0 ),
						formatNumber( p.total || 0 )
					) }
				</span>
				<span className={ p.failed ? 'hlx-tone--danger' : '' }>
					<Icon name="x-circle" size={ 14 } />
					{ sprintf(
						/* translators: %s: number of failed checks */
						__( '%s failed', 'helix' ),
						formatNumber( p.failed || 0 )
					) }
				</span>
				<span>
					<Icon name="skip" size={ 14 } />
					{ sprintf(
						/* translators: %s: number of skipped checks */
						__( '%s skipped', 'helix' ),
						formatNumber( p.skipped || 0 )
					) }
				</span>
			</div>

			{ current && isRunning ? (
				<div className="hlx-scan__current">
					<span className="hlx-spinner" aria-hidden="true" />
					<span>
						<strong>{ categoryLabel( current.module ) }</strong>
						{ ' · ' }
						{ current.title || current.check }
					</span>
				</div>
			) : null }

			{ modules.length > 1 ? (
				<ul
					className="hlx-scan__modules"
					aria-label={ __( 'Modules', 'helix' ) }
				>
					{ modules.map( ( m ) => {
						const st = moduleState( m );
						const done = st === 'done' || st === 'complete';
						const bad = st === 'failed' || st === 'error';
						let chipIcon = categoryIcon( m.slug );
						let chipStateLabel = __( 'waiting', 'helix' );
						if ( done ) {
							chipIcon = 'check-circle';
							chipStateLabel = __( 'done', 'helix' );
						} else if ( bad ) {
							chipIcon = 'x-circle';
							chipStateLabel = __( 'failed', 'helix' );
						} else if ( st === 'running' ) {
							chipStateLabel = __( 'running', 'helix' );
						}
						return (
							<li
								key={ m.slug }
								className={ 'hlx-chip hlx-chip--' + st }
							>
								<span
									key={ chipIcon }
									className={
										'hlx-chip__icon' +
										( done || bad ? ' is-ticked' : '' )
									}
									aria-hidden="true"
								>
									<Icon name={ chipIcon } size={ 14 } />
								</span>
								<span>
									{ m.label || categoryLabel( m.slug ) }
								</span>
								<span className="hlx-chip__count">
									{ m.done || 0 }/{ m.total || 0 }
								</span>
								<span className="screen-reader-text">
									{ chipStateLabel }
								</span>
							</li>
						);
					} ) }
				</ul>
			) : null }

			{ recent.length ? (
				<div className="hlx-scan__results">
					<h4 className="hlx-scan__results-title">
						{ __( 'Recent results', 'helix' ) }
					</h4>
					<ul
						className="hlx-scan__feed"
						tabIndex={ 0 }
						aria-label={ __(
							'Recent check results',
							'helix'
						) }
					>
						{ recent.map( ( r ) => (
							<li
								key={ r.module + ':' + r.check }
								className={
									'hlx-feed__item hlx-feed__item--' + r.status
								}
							>
								<CheckStatusIcon
									status={ r.status }
									size={ 16 }
								/>
								<div className="hlx-feed__text">
									<span className="hlx-feed__title">
										<span className="hlx-feed__module">
											{ categoryLabel( r.module ) }
										</span>
										{ r.title || r.check }
									</span>
									{ r.message ? (
										<span className="hlx-feed__msg">
											{ r.message }
										</span>
									) : null }
								</div>
							</li>
						) ) }
					</ul>
				</div>
			) : null }

			{ error ? (
				<div className="hlx-notice hlx-notice--error" role="alert">
					<Icon name="alert-octagon" size={ 18 } />
					<span>{ error }</span>
					{ p.scan_id ? (
						<Button
							size="sm"
							variant="secondary"
							icon="refresh"
							onClick={ retry }
						>
							{ __( 'Resume scan', 'helix' ) }
						</Button>
					) : null }
				</div>
			) : null }

			{ isRunning && onCancel ? (
				<div className="hlx-scan__actions">
					<Button variant="ghost" icon="stop" onClick={ onCancel }>
						{ __( 'Cancel scan', 'helix' ) }
					</Button>
				</div>
			) : null }
		</div>
	);
}
