/**
 * Safe updates: available updates with an estimated risk, one-at-a-time
 * "Update safely" (backup, checks before/after, impact report) and rollback.
 */
import { useEffect, useRef, useState, useCallback } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	DataTable,
	RelativeTime,
	EmptyState,
	ErrorState,
	Icon,
	Badge,
	Callout,
	Tooltip,
	SkeletonCard,
	ProgressBar,
	LiveRegion,
} from '../../components';
import { useApi, errorMessage, formatBytes } from '../../app';
import { useShell } from '../../app/shell';
import { su, RISK, VERDICT } from './shared';

const STEPS = [
	{ id: 'backup', label: __( 'Zip backup', 'helix' ) },
	{ id: 'precheck', label: __( 'Checks before', 'helix' ) },
	{ id: 'update', label: __( 'Update', 'helix' ) },
	{ id: 'postcheck', label: __( 'Checks after', 'helix' ) },
];

const JUMP = {
	major: __( 'Major', 'helix' ),
	minor: __( 'Minor', 'helix' ),
	patch: __( 'Patch', 'helix' ),
	unknown: __( 'Version', 'helix' ),
};

const STATUS = {
	running: { tone: 'info', label: __( 'In progress', 'helix' ) },
	done: { tone: 'neutral', label: __( 'Updated', 'helix' ) },
	failed: { tone: 'danger', label: __( 'Stopped', 'helix' ) },
	rolled_back: { tone: 'warning', label: __( 'Rolled back', 'helix' ) },
};

function stepIndex( step ) {
	const i = STEPS.findIndex( ( s ) => s.id === step );
	return i < 0 ? STEPS.length : i;
}

function CheckState( { c } ) {
	if ( ! c ) {
		return <span className="hlx-f-safe-updates__muted">—</span>;
	}
	const map = {
		ok: { icon: 'check-circle', tone: 'success', label: __( 'OK', 'helix' ) },
		warn: { icon: 'alert-triangle', tone: 'warning', label: __( 'Warning', 'helix' ) },
		fail: { icon: 'x-circle', tone: 'danger', label: __( 'Failed', 'helix' ) },
		untested: { icon: 'minus-circle', tone: 'neutral', label: __( 'Not tested', 'helix' ) },
	};
	const m = map[ c.state ] || map.untested;
	return (
		<span className={ `hlx-f-safe-updates__check is-${ m.tone }` }>
			<Icon name={ m.icon } size={ 16 } />
			<span>
				{ m.label }
				<span className="hlx-f-safe-updates__muted">
					{ ' · ' + ( c.code ? 'HTTP ' + c.code : __( 'no answer', 'helix' ) ) + ( c.time_ms ? ' · ' + c.time_ms + ' ms' : '' ) }
					{ c.fatal ? ' · ' + __( 'critical error page', 'helix' ) : '' }
				</span>
			</span>
		</span>
	);
}

function RunPanel( { run, onRollback, onClose, rollingBack } ) {
	const st = run.state || {};
	const idx = run.status === 'running' ? stepIndex( run.step ) : STEPS.length;
	const failedAt = st.error ? stepIndex( st.error.step ) : -1;
	const report = st.report;
	const verdict = report ? VERDICT[ report.verdict ] : null;
	const done = run.status !== 'running';
	return (
		<Card className="hlx-f-safe-updates__run">
			<CardHeader
				title={ sprintf(
					/* translators: 1: name, 2: from, 3: to */
					__( '%1$s: %2$s → %3$s', 'helix' ),
					run.name,
					run.from,
					run.to
				) }
				subtitle={
					run.status === 'running'
						? __( 'Keep this page open until the checks finish.', 'helix' )
						: STATUS[ run.status ] && STATUS[ run.status ].label
				}
				actions={
					done ? (
						<Button variant="ghost" size="sm" onClick={ onClose }>
							{ __( 'Close', 'helix' ) }
						</Button>
					) : null
				}
			/>
			<LiveRegion
				message={ run.status === 'running'
					? sprintf(
							/* translators: %s: step */
							__( 'Step: %s', 'helix' ),
							( STEPS[ idx ] || {} ).label || ''
					  )
					: ( STATUS[ run.status ] || {} ).label }
			/>
			<ol className="hlx-f-safe-updates__steps">
				{ STEPS.map( ( s, i ) => {
					let state = 'todo';
					if ( failedAt === i ) {
						state = 'failed';
					} else if ( i < idx && ( failedAt < 0 || i < failedAt ) ) {
						state = 'done';
					} else if ( i === idx && run.status === 'running' ) {
						state = 'active';
					}
					const icons = { done: 'check-circle', failed: 'x-circle', active: 'refresh', todo: 'circle-dot' };
					return (
						<li key={ s.id } className={ `hlx-f-safe-updates__step is-${ state }` } aria-current={ state === 'active' ? 'step' : undefined }>
							<Icon name={ icons[ state ] } size={ 16 } />
							<span>{ s.label }</span>
						</li>
					);
				} ) }
			</ol>
			{ run.status === 'running' ? (
				<ProgressBar value={ idx } max={ STEPS.length } label={ __( 'Update progress', 'helix' ) } />
			) : null }
			{ st.error ? (
				<Callout tone="danger" title={ __( 'The update was stopped', 'helix' ) }>
					{ st.error.message }{ ' ' }
					{ st.error.step === 'backup' || st.error.step === 'precheck'
						? __( 'Nothing on the site was changed.', 'helix' )
						: __( 'If the site looks wrong, roll back below.', 'helix' ) }
				</Callout>
			) : null }
			{ st.backup ? (
				<p className="hlx-f-safe-updates__note">
					{ sprintf(
						/* translators: 1: files, 2: size */
						__( 'Backup: %1$d files, %2$s zip, stored in a protected folder in uploads.', 'helix' ),
						st.backup.files,
						formatBytes( st.backup.zip_bytes )
					) }
				</p>
			) : null }
			{ report && verdict ? (
				<div className="hlx-f-safe-updates__report">
					<Callout
						tone={ verdict.tone }
						icon={ verdict.icon }
						title={ verdict.label }
						action={
							run.can_rollback ? (
								<Button
									variant={ report.verdict === 'broken' ? 'danger' : 'secondary' }
									icon="history"
									loading={ rollingBack }
									onClick={ () => onRollback( run ) }
								>
									{ sprintf(
										/* translators: %s: version */
										__( 'Roll back to %s', 'helix' ),
										run.from
									) }
								</Button>
							) : null
						}
					>
						{ report.notes && report.notes.length
							? report.notes.join( ' ' )
							: __( 'Every page that answered before the update still answers the same way, and no new fatal errors were logged.', 'helix' ) }
					</Callout>
					<DataTable
						caption={ __( 'Checks before and after the update', 'helix' ) }
						rows={ report.rows || [] }
						rowKey={ ( r ) => r.key }
						density="compact"
						columns={ [
							{
								key: 'label',
								label: __( 'Page', 'helix' ),
								primary: true,
								render: ( r ) => (
									<a href={ r.url } target="_blank" rel="noreferrer noopener" className="hlx-f-safe-updates__link">
										{ r.label || r.url }
									</a>
								),
							},
							{ key: 'before', label: __( 'Before', 'helix' ), render: ( r ) => <CheckState c={ r.before } /> },
							{ key: 'after', label: __( 'After', 'helix' ), render: ( r ) => <CheckState c={ r.after } /> },
						] }
					/>
					{ report.new_fatals === null ? (
						<p className="hlx-f-safe-updates__note">
							{ __( 'PHP error capture is not available, so new fatal errors could not be counted.', 'helix' ) }
						</p>
					) : null }
				</div>
			) : null }
		</Card>
	);
}

export default function UpdatesPage() {
	const shell = useShell();
	const { data, error, loading, refetch } = useApi( () => su.updates(), [] );
	const runs = useApi( () => su.runs( { per_page: 10 } ), [] );
	const [ run, setRun ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ refreshing, setRefreshing ] = useState( false );
	const [ rollingBack, setRollingBack ] = useState( false );
	const alive = useRef( true );

	useEffect( () => {
		shell.setPageTitle( __( 'Updates', 'helix' ) );
		return () => {
			alive.current = false;
		};
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const drive = useCallback(
		async ( start ) => {
			let current = start;
			setRun( current );
			while ( alive.current && current && current.status === 'running' ) {
				try {
					current = await su.step( current.id );
				} catch ( e ) {
					shell.toast.error( errorMessage( e ) );
					break;
				}
				if ( alive.current ) {
					setRun( current );
				}
			}
			if ( alive.current ) {
				refetch();
				runs.refetch();
				if ( current && current.status === 'done' ) {
					const v = current.verdict;
					if ( v === 'broken' ) {
						shell.toast.error( __( 'Checks failed after the update. Review the report and roll back if needed.', 'helix' ) );
					} else if ( v === 'degraded' ) {
						shell.toast.warning( __( 'Updated. Some checks changed; please review.', 'helix' ) );
					} else {
						shell.toast.success( __( 'Updated and checked.', 'helix' ) );
					}
				}
			}
		},
		[] // eslint-disable-line react-hooks/exhaustive-deps
	);

	// Resume a run that is still in progress (e.g. after a reload).
	useEffect( () => {
		if ( data && data.active_run && ! run ) {
			su.step( data.active_run ).then( ( r ) => drive( r ), () => {} );
		}
	}, [ data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const env = ( data && data.environment ) || {};
	const items = ( data && data.items ) || [];
	const core = data && data.core;
	const locked = !! ( run && run.status === 'running' );

	const startUpdate = async ( item ) => {
		const ok = await shell.confirm( {
			title: sprintf(
				/* translators: 1: name, 2: version */
				__( 'Update %1$s to %2$s?', 'helix' ),
				item.name,
				item.to
			),
			message: __( 'Helix will zip the current files, check the home page, dashboard, REST API and three recent posts, run the update, then check them again. The site is in maintenance mode for a few seconds during the update. You can roll back from the report.', 'helix' ),
			confirmLabel: __( 'Update safely', 'helix' ),
		} );
		if ( ! ok ) {
			return;
		}
		setBusy( item.target );
		try {
			const r = await su.start( item.kind, item.target );
			await drive( r );
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		}
		setBusy( '' );
	};

	const rollback = async ( r ) => {
		const ok = await shell.confirm( {
			title: sprintf(
				/* translators: 1: name, 2: version */
				__( 'Roll %1$s back to %2$s?', 'helix' ),
				r.name,
				r.from
			),
			message: __( 'The files from the backup taken before the update replace the current version. Settings and database changes made by the new version are not undone.', 'helix' ),
			confirmLabel: __( 'Roll back', 'helix' ),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		setRollingBack( true );
		try {
			const res = await su.rollback( r.id );
			if ( run && run.id === r.id ) {
				setRun( res );
			}
			shell.toast.success(
				sprintf(
					/* translators: 1: name, 2: version */
					__( '%1$s is back on %2$s.', 'helix' ),
					r.name,
					r.from
				)
			);
			refetch();
			runs.refetch();
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		}
		setRollingBack( false );
	};

	const doRefresh = async () => {
		setRefreshing( true );
		try {
			await su.refresh();
			refetch();
			shell.toast.success( __( 'Update information refreshed from WordPress.org.', 'helix' ) );
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		}
		setRefreshing( false );
	};

	const blockedReason = () => {
		if ( env.file_mods === false ) {
			return __( 'File changes are disabled on this site (DISALLOW_FILE_MODS).', 'helix' );
		}
		if ( env.fs_direct === false ) {
			return __( 'WordPress needs FTP credentials here; use the Plugins screen.', 'helix' );
		}
		if ( env.zip === false ) {
			return __( 'The ZipArchive PHP extension is missing, so no backup can be made.', 'helix' );
		}
		return '';
	};
	const blocked = data ? blockedReason() : '';

	const columns = [
		{
			key: 'name',
			label: __( 'Component', 'helix' ),
			primary: true,
			sortable: true,
			render: ( r ) => (
				<span className="hlx-f-safe-updates__comp">
					<Icon name={ r.kind === 'theme' ? 'palette' : 'plug' } size={ 16 } />
					<span>
						<span className="hlx-f-safe-updates__comp-name">{ r.name }</span>
						<span className="hlx-f-safe-updates__muted">
							{ r.active ? __( 'Active', 'helix' ) : __( 'Inactive', 'helix' ) }
						</span>
					</span>
				</span>
			),
		},
		{
			key: 'version',
			label: __( 'Version', 'helix' ),
			render: ( r ) => (
				<span className="hlx-f-safe-updates__version">
					<span className="hlx-f-safe-updates__mono">{ r.from }</span>
					<Icon name="arrow-right" size={ 16 } />
					<span className="hlx-f-safe-updates__mono">{ r.to }</span>
					<Badge tone={ r.jump === 'major' ? 'warning' : 'neutral' } size="sm">
						{ JUMP[ r.jump ] }
					</Badge>
				</span>
			),
		},
		{
			key: 'risk',
			label: __( 'Estimated risk', 'helix' ),
			sortable: true,
			sortValue: ( r ) => r.risk.score,
			render: ( r ) => {
				const k = RISK[ r.risk.level ] || RISK.medium;
				const notes = r.risk.reasons.filter( ( x ) => x.tone === 'warning' || x.tone === 'danger' );
				return (
					<span className="hlx-f-safe-updates__risk">
						<Tooltip content={ r.risk.reasons.map( ( x ) => x.text ).join( ' ' ) }>
							<span>
								<Badge tone={ k.tone } size="sm">
									{ k.label }
								</Badge>
							</span>
						</Tooltip>
						{ r.vulns && r.vulns.length ? (
							<Badge tone="danger" size="sm" icon="shield">
								{ __( 'Fixes a vulnerability', 'helix' ) }
							</Badge>
						) : null }
						{ notes.length ? (
							<span className="hlx-f-safe-updates__risk-note">{ notes[ 0 ].text }</span>
						) : null }
					</span>
				);
			},
		},
		{
			key: 'actions',
			label: __( 'Actions', 'helix' ),
			hideLabel: true,
			align: 'end',
			render: ( r ) => (
				<span className="hlx-f-safe-updates__actions">
					{ r.changelog_url ? (
						<Button variant="ghost" size="sm" href={ r.changelog_url } iconRight="external" target="_blank" rel="noreferrer noopener">
							{ __( 'Changelog', 'helix' ) }
						</Button>
					) : null }
					<Button
						variant={ r.vulns && r.vulns.length ? 'primary' : 'secondary' }
						size="sm"
						icon="package"
						loading={ busy === r.target }
						disabled={ locked || !! blocked || r.risk.level === 'blocked' || ! r.has_package || ( !! busy && busy !== r.target ) }
						onClick={ () => startUpdate( r ) }
					>
						{ __( 'Update safely', 'helix' ) }
					</Button>
				</span>
			),
		},
	];

	const runRows = ( runs.data && runs.data.items ) || [];

	return (
		<div className="hlx-f-safe-updates">
			<PageHeader
				title={ __( 'Updates', 'helix' ) }
				description={ __( 'One update at a time, with a zip backup, a quick health check before and after, and a rollback. Helix never updates anything on its own.', 'helix' ) }
				actions={
					env.external_checks ? (
						<Button variant="secondary" icon="refresh" loading={ refreshing } disabled={ locked } onClick={ doRefresh }>
							{ __( 'Check WordPress.org now', 'helix' ) }
						</Button>
					) : (
						<Tooltip content={ __( 'Turn on external checks in Helix settings to let Helix ask WordPress.org. WordPress still checks on its own about twice a day.', 'helix' ) }>
							<span>
								<Button variant="secondary" icon="refresh" disabled>
									{ __( 'Check WordPress.org now', 'helix' ) }
								</Button>
							</span>
						</Tooltip>
					)
				}
			/>

			{ run ? (
				<RunPanel run={ run } onRollback={ rollback } rollingBack={ rollingBack } onClose={ () => setRun( null ) } />
			) : null }

			{ env.wpcom ? (
				<Callout tone="info" title={ __( 'Hosted on WordPress.com', 'helix' ) }>
					{ __( 'WordPress.com updates WordPress itself and keeps its own backups. Plugin auto-updates may also be on in your WordPress.com dashboard; Helix shows what is still waiting here.', 'helix' ) }
				</Callout>
			) : null }
			{ blocked ? (
				<Callout tone="warning" title={ __( 'Helix cannot update on this server', 'helix' ) }>
					{ blocked }
				</Callout>
			) : null }

			{ error ? <ErrorState error={ error } onRetry={ refetch } /> : null }
			{ loading && ! data ? <SkeletonCard lines={ 5 } /> : null }

			{ data ? (
				<Card>
					<CardHeader
						title={ __( 'Available updates', 'helix' ) }
						subtitle={
							data.checked_at ? (
								<span>
									{ __( 'Update data from WordPress, last checked', 'helix' ) }{ ' ' }
									<RelativeTime date={ data.checked_at } />
								</span>
							) : (
								__( 'WordPress has not checked for updates yet.', 'helix' )
							)
						}
					/>
					<DataTable
						caption={ __( 'Plugin and theme updates', 'helix' ) }
						rows={ items }
						rowKey={ ( r ) => r.kind + ':' + r.target }
						columns={ columns }
						defaultSort={ { key: 'risk', order: 'desc' } }
						empty={
							<EmptyState
								compact
								title={ __( 'Everything is up to date', 'helix' ) }
								description={ __( 'No plugin or theme has a newer version in WordPress\'s update data.', 'helix' ) }
								action={ <Button to="/activity">{ __( 'See recent changes', 'helix' ) }</Button> }
							/>
						}
					/>
					{ core ? (
						<div className="hlx-f-safe-updates__core">
							<Icon name="wordpress" size={ 16 } />
							<span>
								{ core.available
									? sprintf(
											/* translators: 1: current, 2: available */
											__( 'WordPress %1$s is installed; %2$s is available.', 'helix' ),
											core.current,
											core.available
									  )
									: sprintf(
											/* translators: %s: version */
											__( 'WordPress %s is installed and current.', 'helix' ),
											core.current
									  ) }{ ' ' }
								{ core.host_managed
									? __( 'Core updates are managed by WordPress.com.', 'helix' )
									: __( 'Helix does not update WordPress core; use Dashboard › Updates.', 'helix' ) }
							</span>
						</div>
					) : null }
				</Card>
			) : null }

			<Card>
				<CardHeader title={ __( 'Recent safe updates', 'helix' ) } subtitle={ __( 'Backups are kept for the last five runs.', 'helix' ) } />
				{ runs.error ? (
					<ErrorState error={ runs.error } onRetry={ runs.refetch } />
				) : (
					<DataTable
						caption={ __( 'Recent safe updates', 'helix' ) }
						loading={ runs.loading && ! runs.data }
						rows={ runRows }
						density="compact"
						columns={ [
							{
								key: 'name',
								label: __( 'Component', 'helix' ),
								primary: true,
								render: ( r ) => (
									<span>
										<span className="hlx-f-safe-updates__comp-name">{ r.name }</span>{ ' ' }
										<span className="hlx-f-safe-updates__mono hlx-f-safe-updates__muted">
											{ r.from + ' → ' + r.to }
										</span>
									</span>
								),
							},
							{
								key: 'result',
								label: __( 'Result', 'helix' ),
								render: ( r ) => {
									const s = STATUS[ r.status ] || STATUS.done;
									const v = r.status === 'done' && VERDICT[ r.verdict ];
									return (
										<Badge tone={ v ? v.tone : s.tone } size="sm">
											{ v ? v.label : s.label }
										</Badge>
									);
								},
							},
							{ key: 'user', label: __( 'By', 'helix' ), render: ( r ) => r.user || '—' },
							{ key: 'created_at', label: __( 'When', 'helix' ), render: ( r ) => <RelativeTime date={ r.created_at } /> },
							{
								key: 'actions',
								label: __( 'Actions', 'helix' ),
								hideLabel: true,
								align: 'end',
								render: ( r ) => (
									<span className="hlx-f-safe-updates__actions">
										<Button variant="ghost" size="sm" onClick={ () => setRun( r ) }>
											{ __( 'Report', 'helix' ) }
										</Button>
										{ r.can_rollback ? (
											<Button variant="ghost" size="sm" icon="history" disabled={ locked || rollingBack } onClick={ () => rollback( r ) }>
												{ __( 'Roll back', 'helix' ) }
											</Button>
										) : null }
									</span>
								),
							},
						] }
						empty={
							<EmptyState
								compact
								title={ __( 'No safe updates yet', 'helix' ) }
								description={ __( 'When you use "Update safely", the backup, checks and result are listed here.', 'helix' ) }
							/>
						}
					/>
				) }
			</Card>
		</div>
	);
}
