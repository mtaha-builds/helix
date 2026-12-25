/**
 * CategoryView: header with status and counts, check results of the latest
 * snapshot that included the module (grouped fail/warn/pass/info/skip with
 * limitation notes), the category's issue table, and "Scan this category"
 * with live progress.
 *
 * Props: category (slug), title?, description?, icon?, showHeader?, back?,
 * headerActions?, children (extra panels rendered after the summary).
 */
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import Icon from './Icon';
import Button from './Button';
import { Card, CardHeader } from './Card';
import { StatusBadge, SeverityBadge, CheckStatusIcon } from './Badge';
import { PageHeader } from './PageHeader';
import { Section, RelativeTime, KeyValue } from './Misc';
import ProgressBar from './ProgressBar';
import ScanProgress from './ScanProgress';
import IssueTable from './IssueTable';
import Skeleton from './Skeleton';
import EmptyState, { ErrorState } from './EmptyState';
import { useToast } from './Toast';
import api, { isMissingRoute } from '../app/api';
import useApi from '../app/useApi';
import useScanRunner from '../app/useScanRunner';
import {
	CATEGORY_MAP,
	CHECK_STATUSES,
	SEVERITIES,
	categoryIcon,
	categoryLabel,
} from '../app/labels';
import { formatNumber, formatDuration } from '../app/formatters';
import { Reveal, CountUp } from './Motion';

const GROUPS = [
	{
		key: 'fail',
		statuses: [ 'fail', 'error' ],
		label: __( 'Failed', 'helix' ),
		open: true,
	},
	{
		key: 'warn',
		statuses: [ 'warn' ],
		label: __( 'Warnings', 'helix' ),
		open: true,
	},
	{
		key: 'pass',
		statuses: [ 'pass' ],
		label: __( 'Passed', 'helix' ),
		open: false,
	},
	{
		key: 'info',
		statuses: [ 'info' ],
		label: __( 'Information', 'helix' ),
		open: false,
	},
	{
		key: 'skip',
		statuses: [ 'skip', 'na' ],
		label: __( 'Skipped / not applicable', 'helix' ),
		open: true,
	},
];

function snapshotModules( s ) {
	let m = s && s.modules;
	if ( typeof m === 'string' ) {
		try {
			m = JSON.parse( m );
		} catch ( e ) {
			m = m.split( ',' );
		}
	}
	return Array.isArray( m ) ? m : [];
}

function hasData( d ) {
	return d && typeof d === 'object' && Object.keys( d ).length > 0;
}

function CheckRow( { result } ) {
	const [ open, setOpen ] = useState( false );
	const showData = hasData( result.data );
	const findings = Array.isArray( result.findings ) ? result.findings : [];
	return (
		<li className={ 'hlx-check hlx-check--' + result.status }>
			<CheckStatusIcon status={ result.status } size={ 18 } />
			<div className="hlx-check__body">
				<div className="hlx-check__head">
					<span className="hlx-check__title">
						{ result.title || result.check }
					</span>
					{ findings.length ? (
						<span className="hlx-check__findings">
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
						<span className="hlx-check__time">
							{ formatDuration( result.duration_ms ) }
						</span>
					) : null }
				</div>
				{ result.message ? (
					<p className="hlx-check__msg">{ result.message }</p>
				) : null }
				{ result.limitation ? (
					<p className="hlx-check__limit">
						<Icon name="info" size={ 14 } />
						<span>
							<strong>
								{ __( 'Limitation:', 'helix' ) }
							</strong>{ ' ' }
							{ result.limitation }
						</span>
					</p>
				) : null }
				{ showData ? (
					<>
						<button
							type="button"
							className="hlx-linkbtn hlx-check__toggle"
							aria-expanded={ open ? 'true' : 'false' }
							onClick={ () => setOpen( ( o ) => ! o ) }
						>
							<Icon
								name={ open ? 'chevron-up' : 'chevron-down' }
								size={ 14 }
							/>
							{ open
								? __( 'Hide details', 'helix' )
								: __( 'Show details', 'helix' ) }
						</button>
						{ open ? (
							<KeyValue
								items={ result.data }
								className="hlx-check__data"
							/>
						) : null }
					</>
				) : null }
			</div>
		</li>
	);
}

export function CheckResults( { results = [] } ) {
	const groups = GROUPS.map( ( g ) => ( {
		...g,
		items: results.filter( ( r ) => g.statuses.includes( r.status ) ),
	} ) ).filter( ( g ) => g.items.length );
	if ( ! groups.length ) {
		return (
			<p className="hlx-muted">
				{ __(
					'No check results recorded for this category.',
					'helix'
				) }
			</p>
		);
	}
	return (
		<div className="hlx-checks">
			{ groups.map( ( g ) => (
				<details
					key={ g.key }
					className={
						'hlx-checks__group hlx-checks__group--' + g.key
					}
					open={ g.open }
				>
					<summary>
						<CheckStatusIcon
							status={ g.statuses[ 0 ] }
							size={ 16 }
						/>
						<span className="hlx-checks__label">{ g.label }</span>
						<span className="hlx-checks__count">
							{ formatNumber( g.items.length ) }
						</span>
						<Icon
							name="chevron-down"
							size={ 16 }
							className="hlx-checks__chev"
						/>
					</summary>
					<Reveal as="ul" stagger={ 30 } className="hlx-checks__list">
						{ g.items.map( ( r ) => (
							<CheckRow
								key={ r.module + ':' + r.check }
								result={ r }
							/>
						) ) }
					</Reveal>
				</details>
			) ) }
		</div>
	);
}

export default function CategoryView( {
	category,
	title,
	description,
	icon,
	showHeader = true,
	back,
	headerActions,
	children,
} ) {
	const toast = useToast();
	const [ refreshKey, setRefreshKey ] = useState( 0 );
	const def = CATEGORY_MAP[ category ];

	const overview = useApi( () => api.getOverview(), [ refreshKey ] );
	const snapshots = useApi(
		() => api.getSnapshots( { per_page: 25, status: 'complete' } ),
		[ refreshKey ]
	);

	const latestId = useMemo( () => {
		const items = ( snapshots.data && snapshots.data.items ) || [];
		const found = items.find( ( s ) => {
			const mods = snapshotModules( s );
			return (
				( ! s.status || s.status === 'complete' ) &&
				( mods.includes( category ) || mods.includes( 'all' ) )
			);
		} );
		return found ? found.id : null;
	}, [ snapshots.data, category ] );

	const detail = useApi(
		() =>
			latestId ? api.getSnapshot( latestId ) : Promise.resolve( null ),
		[ latestId, refreshKey ]
	);

	const results = useMemo( () => {
		const d = detail.data;
		if ( ! d || ! Array.isArray( d.results ) ) {
			return [];
		}
		const lims = Array.isArray( d.limitations ) ? d.limitations : [];
		return d.results
			.filter( ( r ) => r.module === category )
			.map( ( r ) => {
				if ( r.limitation ) {
					return r;
				}
				const l = lims.find(
					( x ) => x.module === r.module && x.check === r.check
				);
				return l && l.note ? { ...r, limitation: l.note } : r;
			} );
	}, [ detail.data, category ] );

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
					{ title: categoryLabel( category ) }
				);
			}
			setRefreshKey( ( k ) => k + 1 );
		},
	} );

	const cat =
		overview.data && Array.isArray( overview.data.categories )
			? overview.data.categories.find( ( c ) => c.slug === category )
			: null;
	const otherScanRunning =
		overview.data &&
		overview.data.running_scan &&
		! runner.running &&
		! runner.progress;
	const label = title || ( cat && cat.label ) || categoryLabel( category );
	const desc = description || ( cat && cat.description ) || '';
	const status = cat ? cat.status : 'unknown';
	const counts = ( cat && cat.counts ) || {};
	const checksTotal = cat ? cat.checks_total || 0 : results.length;
	const checksPassed = cat
		? cat.checks_passed || 0
		: results.filter( ( r ) => r.status === 'pass' ).length;

	const startScan = () => {
		const type = [
			'security',
			'performance',
			'database',
			'errors',
		].includes( category )
			? category
			: 'custom';
		runner.start( [ category ], type );
	};

	const scanButton = (
		<Button
			variant={ showHeader ? 'hero' : 'primary' }
			icon="scan"
			onClick={ startScan }
			loading={ runner.starting }
			disabled={ runner.running || !! otherScanRunning }
		>
			{ runner.running
				? __( 'Scanning…', 'helix' )
				: __( 'Scan this category', 'helix' ) }
		</Button>
	);

	if ( ! def && ! cat && ! overview.loading ) {
		return (
			<Card>
				<EmptyState
					illustration="search"
					title={ __( 'Unknown category', 'helix' ) }
					description={ __(
						'This diagnostic category does not exist.',
						'helix'
					) }
					action={
						<Button
							to="dashboard"
							variant="primary"
							icon="arrow-left"
						>
							{ __( 'Back to dashboard', 'helix' ) }
						</Button>
					}
				/>
			</Card>
		);
	}

	return (
		<div className="hlx-category hlx-stack hlx-stack--lg">
			{ showHeader ? (
				<PageHeader
					icon={ icon || categoryIcon( category ) }
					eyebrow={ __( 'Diagnostic category', 'helix' ) }
					title={ label }
					description={ desc }
					back={ back }
					badge={ <StatusBadge status={ status } type="health" /> }
					actions={
						<>
							{ headerActions }
							{ scanButton }
						</>
					}
				/>
			) : (
				<div className="hlx-category__bar">
					<StatusBadge status={ status } type="health" />
					{ headerActions }
					{ scanButton }
				</div>
			) }

			{ otherScanRunning ? (
				<div className="hlx-notice hlx-notice--info">
					<Icon name="activity" size={ 18 } />
					<span>
						{ __(
							'Another scan is running. Category scans are available when it finishes.',
							'helix'
						) }
					</span>
					<Button size="sm" to="scan" variant="secondary">
						{ __( 'View progress', 'helix' ) }
					</Button>
				</div>
			) : null }

			{ runner.progress || runner.error ? (
				<Card className="hlx-fade-in">
					<ScanProgress
						runner={ runner }
						compact
						onCancel={ runner.cancel }
						title={ sprintf(
							/* translators: %s: category label */
							__( 'Scanning %s…', 'helix' ),
							label
						) }
					/>
				</Card>
			) : null }

			{ overview.error && ! overview.data ? (
				<ErrorState
					error={ overview.error }
					onRetry={ overview.refetch }
				/>
			) : null }

			<Reveal stagger className="hlx-grid hlx-grid--4">
				<Card className="hlx-mini-stat">
					<span className="hlx-mini-stat__label">
						{ __( 'Open issues', 'helix' ) }
					</span>
					<span className="hlx-mini-stat__value">
						{ overview.loading && ! cat ? (
							<Skeleton width={ 40 } height={ 28 } />
						) : (
							<CountUp value={ cat ? cat.open_issues || 0 : 0 } />
						) }
					</span>
					<div className="hlx-mini-stat__sev">
						{ SEVERITIES.filter( ( s ) => counts[ s.value ] ).map(
							( s ) => (
								<span key={ s.value } className="hlx-mini-sev">
									<SeverityBadge
										severity={ s.value }
										size="sm"
									/>
									<span>
										{ formatNumber( counts[ s.value ] ) }
									</span>
								</span>
							)
						) }
					</div>
				</Card>
				<Card className="hlx-mini-stat">
					<span className="hlx-mini-stat__label">
						{ __( 'Checks passed', 'helix' ) }
					</span>
					<span className="hlx-mini-stat__value">
						<CountUp value={ checksPassed } />
						<small>/{ formatNumber( checksTotal ) }</small>
					</span>
					<ProgressBar
						value={
							checksTotal
								? ( checksPassed / checksTotal ) * 100
								: 0
						}
						tone="success"
						size="sm"
						label={ __( 'Checks passed', 'helix' ) }
					/>
				</Card>
				<Card className="hlx-mini-stat">
					<span className="hlx-mini-stat__label">
						{ __( 'Last scan', 'helix' ) }
					</span>
					<span className="hlx-mini-stat__value hlx-mini-stat__value--text">
						<RelativeTime
							date={ cat && cat.last_scan }
							fallback={ __( 'Never scanned', 'helix' ) }
						/>
					</span>
					{ detail.data && detail.data.number ? (
						<span className="hlx-muted">
							{ detail.data.number }
						</span>
					) : null }
				</Card>
				<Card className="hlx-mini-stat">
					<span className="hlx-mini-stat__label">
						{ __( 'Check results', 'helix' ) }
					</span>
					<div className="hlx-mini-stat__checks">
						{ [ 'fail', 'warn', 'pass', 'skip' ].map( ( st ) => (
							<span
								key={ st }
								className={
									'hlx-tone--' + CHECK_STATUSES[ st ].tone
								}
							>
								<CheckStatusIcon status={ st } size={ 14 } />
								{ formatNumber(
									results.filter(
										( r ) =>
											r.status === st ||
											( st === 'fail' &&
												r.status === 'error' ) ||
											( st === 'skip' &&
												r.status === 'na' )
									).length
								) }
							</span>
						) ) }
					</div>
				</Card>
			</Reveal>

			{ children }

			<Reveal className="hlx-category__checks">
				<Card>
					<CardHeader
						title={ __( 'Check results', 'helix' ) }
						subtitle={
							latestId
								? __(
										'From the latest snapshot that included this category.',
										'helix'
									)
								: __(
										'Run a scan to see the results of each check.',
										'helix'
									)
						}
						icon="list"
					/>
					{ snapshots.loading || detail.loading ? (
						<Skeleton lines={ 5 } height={ 14 } />
					) : latestId ? (
						<CheckResults results={ results } />
					) : (
						<EmptyState
							compact
							title={ __( 'Not scanned yet', 'helix' ) }
							description={ __(
								'Scan this category to check it now. Scans run in small batches, so the admin stays responsive.',
								'helix'
							) }
							action={ scanButton }
						/>
					) }
					{ snapshots.error && ! isMissingRoute( snapshots.error ) ? (
						<ErrorState
							error={ snapshots.error }
							onRetry={ snapshots.refetch }
							compact
						/>
					) : null }
				</Card>
			</Reveal>

			<Section
				title={ __( 'Issues in this category', 'helix' ) }
				icon="bug"
			>
				<Card padding="none">
					<IssueTable
						query={ { category } }
						caption={ sprintf(
							/* translators: %s: category label */
							__( 'Issues in %s', 'helix' ),
							label
						) }
						hideColumns={ [ 'category' ] }
						refreshKey={ refreshKey }
						onChange={ () => overview.refetch() }
						emptyMessage={ __(
							'No issues recorded for this category.',
							'helix'
						) }
					/>
				</Card>
			</Section>
		</div>
	);
}
