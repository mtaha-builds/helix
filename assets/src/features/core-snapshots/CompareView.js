/**
 * Compare two snapshots: score change, new / resolved / reopened issues,
 * severity changes, software and environment changes.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Card,
	CardHeader,
	CountUp,
	EmptyState,
	Icon,
	IssueDrawer,
	Reveal,
	SeverityBadge,
	SkeletonCard,
	Table,
} from '../../components';
import { api, formatDateTime, formatNumber, useApi } from '../../app';
import {
	MiniRing,
	SeverityCounts,
	TypeBadge,
	UnavailableCard,
	snapshotName,
} from './parts';

const CHANGE = {
	added: {
		label: __( 'Added', 'helix' ),
		tone: 'success',
		icon: 'check-circle',
	},
	removed: {
		label: __( 'Removed', 'helix' ),
		tone: 'danger',
		icon: 'minus-circle',
	},
	updated: {
		label: __( 'Updated', 'helix' ),
		tone: 'info',
		icon: 'arrow-up',
	},
	changed: {
		label: __( 'Changed', 'helix' ),
		tone: 'warning',
		icon: 'refresh',
	},
};

const PLATFORM = [
	{
		key: 'core',
		label: __( 'WordPress core', 'helix' ),
		icon: 'wordpress',
		change: 'updated',
	},
	{
		key: 'php',
		label: __( 'PHP', 'helix' ),
		icon: 'server',
		change: 'changed',
	},
	{
		key: 'db',
		label: __( 'Database server', 'helix' ),
		icon: 'database',
		change: 'changed',
	},
	{
		key: 'server',
		label: __( 'Web server', 'helix' ),
		icon: 'globe',
		change: 'changed',
	},
	{
		key: 'theme',
		label: __( 'Active theme', 'helix' ),
		icon: 'palette',
		change: 'changed',
	},
];

function ChangeBadge( { change } ) {
	const c = CHANGE[ change ] || CHANGE.changed;
	return (
		<Badge tone={ c.tone } icon={ c.icon } size="sm">
			{ c.label }
		</Badge>
	);
}

function Version( { value } ) {
	return value === null || value === undefined || value === '' ? (
		<span className="hlx-muted">—</span>
	) : (
		<code className="hlx-snapc-ver">{ String( value ) }</code>
	);
}

function FromTo( { from, to } ) {
	return (
		<span className="hlx-snapc-fromto">
			<Version value={ from } />
			<Icon name="arrow-right" size={ 14 } />
			<Version value={ to } />
		</span>
	);
}

function SnapshotHead( { s, side } ) {
	return (
		<div className={ `hlx-snapc-head hlx-snapc-head--${ side }` }>
			<span className="hlx-snapc-head__side">
				{ side === 'a'
					? __( 'Before', 'helix' )
					: __( 'After', 'helix' ) }
			</span>
			<MiniRing
				score={ s.score }
				status={ s.overall_status }
				size={ 52 }
				stroke={ 5 }
			/>
			<div className="hlx-snapc-head__text">
				<strong>{ snapshotName( s ) }</strong>
				<span className="hlx-muted">
					{ formatDateTime( s.created_at ) }
				</span>
				<span className="hlx-snapc-head__badges">
					<TypeBadge type={ s.type } />
				</span>
				<SeverityCounts counts={ s.counts } size="sm" hideZero />
			</div>
		</div>
	);
}

function IssueColumn( { title, icon, tone, items, side, empty, onOpen } ) {
	return (
		<Card className={ `hlx-snapc-col hlx-snapc-col--${ side }` }>
			<CardHeader
				title={ title }
				icon={ icon }
				iconTone={ tone }
				actions={
					<span className={ `hlx-snapc-count hlx-tone--${ tone }` }>
						<CountUp value={ items.length } />
					</span>
				}
			/>
			{ items.length ? (
				<ul className="hlx-snapc-issues">
					{ items.map( ( i ) => (
						<li key={ i.id || i.number }>
							<button
								type="button"
								className="hlx-snapc-issue"
								onClick={ () => onOpen( i ) }
							>
								<SeverityBadge
									severity={ i.severity }
									size="sm"
								/>
								<span className="hlx-snapc-issue__text">
									<span className="hlx-snapc-issue__num">
										{ i.number }
									</span>
									<span className="hlx-snapc-issue__title">
										{ i.title }
									</span>
								</span>
								<Icon name="chevron-right" size={ 16 } />
							</button>
						</li>
					) ) }
				</ul>
			) : (
				<p className="hlx-muted hlx-snapc-empty">{ empty }</p>
			) }
		</Card>
	);
}

function SoftwareTable( { title, items, caption } ) {
	const list = Array.isArray( items ) ? items : [];
	return (
		<div className="hlx-snapc-soft">
			<h3 className="hlx-snapc-subtitle">
				{ title }{ ' ' }
				<span className="hlx-muted">
					{ sprintf(
						/* translators: %s: number of changes */
						_n(
							'(%s change)',
							'(%s changes)',
							list.length,
							'helix'
						),
						formatNumber( list.length )
					) }
				</span>
			</h3>
			{ list.length ? (
				<Table
					compact
					caption={ caption }
					columns={ [
						{
							key: 'name',
							label: __( 'Name', 'helix' ),
							render: ( r ) => (
								<span className="hlx-snapc-soft__name">
									<strong>{ r.name || r.slug }</strong>
									{ r.name && r.slug && r.name !== r.slug ? (
										<span className="hlx-muted">
											{ r.slug }
										</span>
									) : null }
								</span>
							),
						},
						{
							key: 'change',
							label: __( 'Change', 'helix' ),
							render: ( r ) => (
								<ChangeBadge change={ r.change } />
							),
						},
						{
							key: 'versions',
							label: __( 'Version', 'helix' ),
							render: ( r ) => (
								<FromTo from={ r.from } to={ r.to } />
							),
						},
					] }
					rows={ list }
					rowKey={ ( r, i ) => ( r.slug || r.name || '' ) + i }
				/>
			) : (
				<p className="hlx-muted">
					{ __( 'No changes.', 'helix' ) }
				</p>
			) }
		</div>
	);
}

export default function CompareView( { a, b } ) {
	const [ open, setOpen ] = useState( null );
	const { data, error, loading } = useApi(
		() => api.compareSnapshots( a, b ),
		[ a, b ],
		{ keepData: false }
	);

	if ( ! a || ! b ) {
		return (
			<Card>
				<EmptyState
					illustration="search"
					title={ __( 'Choose two snapshots', 'helix' ) }
					description={ __(
						'Select two completed snapshots in the history list, then press Compare.',
						'helix'
					) }
					action={
						<Button variant="primary" to="snapshots" icon="history">
							{ __( 'Open history', 'helix' ) }
						</Button>
					}
				/>
			</Card>
		);
	}
	if ( error ) {
		return <UnavailableCard error={ error } />;
	}
	if ( loading || ! data ) {
		return (
			<div className="hlx-grid hlx-grid--3">
				<SkeletonCard lines={ 3 } />
				<SkeletonCard lines={ 3 } />
				<SkeletonCard lines={ 3 } />
			</div>
		);
	}

	const A = data.a || {};
	const B = data.b || {};
	const scoreA =
		A.score === null || A.score === undefined ? null : Number( A.score );
	const scoreB =
		B.score === null || B.score === undefined ? null : Number( B.score );
	const change =
		data.score_change !== undefined && data.score_change !== null
			? Number( data.score_change )
			: scoreA !== null && scoreB !== null
				? scoreB - scoreA
				: null;
	const newIssues = data.new || [];
	const resolved = data.resolved || [];
	const reopened = data.reopened || [];
	const sevChanges = data.severity_changes || [];
	const soft = data.software || {};
	const envChanges = data.environment_changes || [];
	const platform = PLATFORM.filter( ( p ) => soft[ p.key ] ).map( ( p ) => {
		const v = soft[ p.key ] || {};
		return {
			...p,
			from: v.from,
			to: v.to,
			changed: v.changed !== undefined ? !! v.changed : v.from !== v.to,
		};
	} );

	return (
		<div className="hlx-stack hlx-stack--lg hlx-snapc">
			<Reveal>
				<Card padding="lg" className="hlx-snapc-hero">
					<SnapshotHead s={ A } side="a" />
					<div
						className={
							'hlx-snapc-delta ' +
							( change > 0
								? 'is-up'
								: change < 0
									? 'is-down'
									: 'is-flat' )
						}
					>
						<span className="hlx-snapc-delta__label">
							{ __( 'Health score', 'helix' ) }
						</span>
						<span className="hlx-snapc-delta__score">
							{ scoreB !== null ? (
								<CountUp
									value={ scoreB }
									from={ scoreA !== null ? scoreA : 0 }
									duration={ 900 }
								/>
							) : (
								'—'
							) }
						</span>
						{ change !== null ? (
							<span className="hlx-snapc-delta__change">
								<Icon
									name={
										change > 0
											? 'arrow-up'
											: change < 0
												? 'arrow-down'
												: 'minus-circle'
									}
									size={ 14 }
								/>
								{ change === 0
									? __( 'No change', 'helix' )
									: sprintf(
											/* translators: %s: signed number of points */
											__( '%s points', 'helix' ),
											( change > 0 ? '+' : '' ) +
												formatNumber( change )
										) }
							</span>
						) : null }
						<span className="hlx-snapc-delta__persist">
							{ sprintf(
								/* translators: %s: number of issues present in both snapshots */
								_n(
									'%s issue in both',
									'%s issues in both',
									Number( data.persisting || 0 ),
									'helix'
								),
								formatNumber( data.persisting || 0 )
							) }
						</span>
					</div>
					<SnapshotHead s={ B } side="b" />
				</Card>
			</Reveal>

			<div className="hlx-grid hlx-grid--3 hlx-snapc-cols">
				<IssueColumn
					side="left"
					title={ __( 'New issues', 'helix' ) }
					icon="alert-circle"
					tone="danger"
					items={ newIssues }
					empty={ __( 'No new issues.', 'helix' ) }
					onOpen={ setOpen }
				/>
				<IssueColumn
					side="center"
					title={ __( 'Reopened', 'helix' ) }
					icon="refresh"
					tone="orange"
					items={ reopened }
					empty={ __( 'No reopened issues.', 'helix' ) }
					onOpen={ setOpen }
				/>
				<IssueColumn
					side="right"
					title={ __( 'Resolved', 'helix' ) }
					icon="check-circle"
					tone="success"
					items={ resolved }
					empty={ __( 'No resolved issues.', 'helix' ) }
					onOpen={ setOpen }
				/>
			</div>

			<Reveal>
				<Card>
					<CardHeader
						title={ __( 'Severity changes', 'helix' ) }
						subtitle={ __(
							'Issues present in both snapshots whose severity changed.',
							'helix'
						) }
						icon="sliders"
					/>
					{ sevChanges.length ? (
						<Table
							compact
							caption={ __( 'Severity changes', 'helix' ) }
							columns={ [
								{
									key: 'issue',
									label: __( 'Issue', 'helix' ),
									render: ( r ) => {
										const i = r.issue || {};
										return (
											<button
												type="button"
												className="hlx-linkbtn hlx-snapc-sevissue"
												onClick={ () => setOpen( i ) }
											>
												<span className="hlx-snapc-issue__num">
													{ i.number }
												</span>{ ' ' }
												{ i.title }
											</button>
										);
									},
								},
								{
									key: 'from',
									label: __( 'Before', 'helix' ),
									render: ( r ) => (
										<SeverityBadge
											severity={ r.from }
											size="sm"
										/>
									),
								},
								{
									key: 'arrow',
									label: __( 'Direction', 'helix' ),
									srOnly: true,
									render: ( r ) => {
										const order = [
											'info',
											'low',
											'medium',
											'high',
											'critical',
										];
										const up =
											order.indexOf( r.to ) >
											order.indexOf( r.from );
										return (
											<span
												className={
													'hlx-snapc-sevdir ' +
													( up
														? 'is-worse'
														: 'is-better' )
												}
											>
												<Icon
													name={
														up
															? 'arrow-up'
															: 'arrow-down'
													}
													size={ 14 }
												/>
												{ up
													? __(
															'More severe',
															'helix'
														)
													: __(
															'Less severe',
															'helix'
														) }
											</span>
										);
									},
								},
								{
									key: 'to',
									label: __( 'After', 'helix' ),
									render: ( r ) => (
										<SeverityBadge
											severity={ r.to }
											size="sm"
										/>
									),
								},
							] }
							rows={ sevChanges }
							rowKey={ ( r, i ) =>
								( ( r.issue && r.issue.id ) || '' ) + ':' + i
							}
						/>
					) : (
						<p className="hlx-muted">
							{ __( 'No severity changes.', 'helix' ) }
						</p>
					) }
				</Card>
			</Reveal>

			<Reveal>
				<Card>
					<CardHeader
						title={ __( 'Software changes', 'helix' ) }
						subtitle={ __(
							'WordPress, PHP, plugin and theme versions between the two snapshots.',
							'helix'
						) }
						icon="puzzle"
					/>
					<div className="hlx-snapc-platform">
						{ platform.map( ( p ) => (
							<div
								key={ p.key }
								className={
									'hlx-snapc-platform__item' +
									( p.changed ? ' is-changed' : '' )
								}
							>
								<Icon name={ p.icon } size={ 18 } />
								<span>{ p.label }</span>
								<FromTo from={ p.from } to={ p.to } />
								{ p.changed ? (
									<ChangeBadge change={ p.change } />
								) : (
									<span className="hlx-muted">
										{ __( 'Unchanged', 'helix' ) }
									</span>
								) }
							</div>
						) ) }
					</div>
					<div className="hlx-grid hlx-grid--2">
						<SoftwareTable
							title={ __( 'Plugins', 'helix' ) }
							caption={ __( 'Plugin changes', 'helix' ) }
							items={ soft.plugins }
						/>
						<SoftwareTable
							title={ __( 'Themes', 'helix' ) }
							caption={ __( 'Theme changes', 'helix' ) }
							items={ soft.themes }
						/>
					</div>
				</Card>
			</Reveal>

			<Reveal>
				<Card>
					<CardHeader
						title={ __( 'Environment changes', 'helix' ) }
						subtitle={ __(
							'Server and configuration values that differ.',
							'helix'
						) }
						icon="server"
					/>
					{ envChanges.length ? (
						<Table
							compact
							caption={ __(
								'Environment changes',
								'helix'
							) }
							columns={ [
								{
									key: 'key',
									label: __( 'Setting', 'helix' ),
									render: ( r ) => <code>{ r.key }</code>,
								},
								{
									key: 'from',
									label: __( 'Before', 'helix' ),
									render: ( r ) => (
										<Version value={ fmt( r.from ) } />
									),
								},
								{
									key: 'to',
									label: __( 'After', 'helix' ),
									render: ( r ) => (
										<Version value={ fmt( r.to ) } />
									),
								},
							] }
							rows={ envChanges }
							rowKey={ ( r, i ) => r.key + i }
						/>
					) : (
						<p className="hlx-muted">
							{ __( 'No environment changes.', 'helix' ) }
						</p>
					) }
				</Card>
			</Reveal>

			<IssueDrawer
				open={ !! open }
				issueId={ open ? open.id : null }
				initial={ open }
				onClose={ () => setOpen( null ) }
			/>
		</div>
	);
}

function fmt( v ) {
	if ( v === null || v === undefined ) {
		return null;
	}
	if ( typeof v === 'boolean' ) {
		return v ? __( 'Yes', 'helix' ) : __( 'No', 'helix' );
	}
	if ( typeof v === 'object' ) {
		return JSON.stringify( v );
	}
	return String( v );
}
