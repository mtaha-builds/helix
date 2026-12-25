/**
 * Profiler page: plugin cost profile, lab test and history.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	DataTable,
	Tabs,
	SegmentedControl,
	Input,
	StatCard,
	StackedBar,
	Callout,
	EmptyState,
	ErrorState,
	SkeletonCard,
	Badge,
	Tag,
	RelativeTime,
	EarlyAccessTag,
	KeyValue,
	CodeBlock,
	Grid,
	Stack,
	IconButton,
	useUrlFilters,
} from '../../components';
import { useApi, request, errorMessage, formatNumber } from '../../app';
import { useShell } from '../../app/shell';
import { openKb } from './Kb';
import { TARGETS, TYPE_LABELS, formatMs, formatKb, targetLabel, shortUrl } from './labels';

function share( part, total ) {
	return total > 0 ? Math.round( ( part / total ) * 100 ) : 0;
}

function ComponentDetail( { row, run } ) {
	const total = ( run && run.data && run.data.total_ms ) || 0;
	const slow = ( ( run && run.data && run.data.slow_queries ) || [] ).filter( ( q ) => q.comp === row.id );
	return (
		<div className="hlx-f-performance-lab__detail">
			<KeyValue
				columns={ 2 }
				items={ [
					{ label: __( 'Type', 'helix' ), value: TYPE_LABELS[ row.type ] || row.type },
					{ label: __( 'Hook time', 'helix' ), value: formatMs( row.hook_ms ) + ' · ' + share( row.hook_ms, total ) + '%' },
					{ label: __( 'Callback runs', 'helix' ), value: formatNumber( row.calls ) },
					{ label: __( 'Registered callbacks', 'helix' ), value: sprintf( /* translators: 1: callbacks, 2: hooks */ __( '%1$s on %2$s hooks', 'helix' ), formatNumber( row.callbacks ), formatNumber( row.hooks ) ) },
					{ label: __( 'Database queries', 'helix' ), value: run.data.timed_queries ? sprintf( /* translators: 1: count, 2: time */ __( '%1$s (%2$s)', 'helix' ), formatNumber( row.queries ), formatMs( row.query_ms ) ) : formatNumber( row.queries ) },
					{ label: __( 'Net memory kept by callbacks', 'helix' ), value: formatKb( row.mem_kb ) },
					{ label: __( 'PHP files loaded', 'helix' ), value: sprintf( /* translators: 1: files, 2: size */ __( '%1$s (%2$s)', 'helix' ), formatNumber( row.files ), formatKb( row.file_kb ) ) },
					{ label: __( 'Front-end assets', 'helix' ), value: sprintf( /* translators: 1: scripts, 2: styles, 3: size */ __( '%1$s scripts, %2$s styles, %3$s', 'helix' ), row.scripts, row.styles, formatKb( row.asset_kb ) ) },
				] }
			/>
			{ row.assets && row.assets.length ? (
				<section className="hlx-f-performance-lab__detail-section">
					<h3>{ __( 'Assets on this page', 'helix' ) }</h3>
					<ul className="hlx-f-performance-lab__assets">
						{ row.assets.map( ( a, i ) => (
							<li key={ i }>
								<Badge size="sm" tone="neutral">{ a.kind === 'script' ? 'JS' : 'CSS' }</Badge>
								<span className="hlx-f-performance-lab__mono" title={ a.url }>{ shortUrl( a.url ) }</span>
								<span className="hlx-f-performance-lab__num">{ a.kb ? formatKb( a.kb ) : '–' }</span>
								{ a.blocking ? <Tag tone="warning">{ __( 'Blocks render', 'helix' ) }</Tag> : null }
							</li>
						) ) }
					</ul>
				</section>
			) : null }
			{ slow.length ? (
				<section className="hlx-f-performance-lab__detail-section">
					<h3>{ __( 'Slowest queries from this code', 'helix' ) }</h3>
					{ slow.map( ( q, i ) => (
						<div key={ i } className="hlx-f-performance-lab__query">
							<span className="hlx-f-performance-lab__num">{ formatMs( q.ms ) }</span>
							<CodeBlock code={ q.sql } language="sql" maxHeight={ 120 } />
						</div>
					) ) }
				</section>
			) : null }
			<p className="hlx-muted hlx-f-performance-lab__fine">
				{ __( 'Literal values in SQL are replaced with ? so no content or personal data is stored.', 'helix' ) }
			</p>
		</div>
	);
}

function ProfileResult( { run, onRun, running } ) {
	const shell = useShell();
	const d = run.data || {};
	const rows = d.components || [];
	const total = d.total_ms || 0;

	const segments = useMemo( () => {
		let plugins = 0;
		let core = 0;
		rows.forEach( ( r ) => {
			if ( r.type === 'core' ) {
				core += r.hook_ms;
			} else {
				plugins += r.hook_ms;
			}
		} );
		return [
			{ key: 'boot', label: __( 'Before plugins loaded', 'helix' ), value: Math.round( d.bootstrap_ms || 0 ), tone: 'neutral' },
			{ key: 'plugins', label: __( 'Plugins and theme (hooks)', 'helix' ), value: Math.round( plugins ), tone: 'brand' },
			{ key: 'core', label: __( 'WordPress core (hooks)', 'helix' ), value: Math.round( core ), tone: 'info' },
			{ key: 'outside', label: __( 'Outside hooks (templates, core)', 'helix' ), value: Math.round( d.unattributed_ms || 0 ), tone: 'warning' },
		];
	}, [ run.id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( run.status !== 'done' ) {
		return (
			<Callout
				tone="warning"
				title={ __( 'This profile could not run', 'helix' ) }
				action={ <Button variant="secondary" size="sm" icon="refresh" loading={ running } onClick={ onRun }>{ __( 'Try again', 'helix' ) }</Button> }
			>
				{ ( run.data && run.data.reason ) || __( 'No data came back from the page.', 'helix' ) }
			</Callout>
		);
	}

	const heaviest = rows.find( ( r ) => r.type !== 'core' && r.slug !== 'helix' );

	return (
		<>
			<Grid min={ 200 } gap={ 3 }>
				<StatCard
					label={ __( 'Server time', 'helix' ) }
					value={ formatMs( total ) }
					illustration="empty"
					hint={ sprintf( /* translators: %s: page */ __( 'for %s', 'helix' ), shortUrl( run.url ) ) }
				/>
				<StatCard
					label={ __( 'Heaviest plugin or theme', 'helix' ) }
					value={ heaviest ? formatMs( heaviest.hook_ms ) : '–' }
					icon="plug"
					hint={ heaviest ? heaviest.name : __( 'None measured', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Database queries', 'helix' ) }
					value={ formatNumber( d.queries || 0 ) }
					icon="database"
					hint={ d.timed_queries ? sprintf( /* translators: %s: time */ __( '%s in total', 'helix' ), formatMs( d.query_ms ) ) : __( 'Query times unavailable', 'helix' ) }
				/>
				<StatCard
					label={ __( 'Peak memory', 'helix' ) }
					value={ sprintf( /* translators: %s: MB */ __( '%s MB', 'helix' ), formatNumber( d.peak_mem_mb || 0 ) ) }
					icon="cpu"
					hint={ sprintf( /* translators: %s: files */ _n( '%s PHP file loaded', '%s PHP files loaded', d.files || 0, 'helix' ), formatNumber( d.files || 0 ) ) }
				/>
			</Grid>

			<Card>
				<CardHeader
					title={ __( 'Where the server time goes', 'helix' ) }
					subtitle={ sprintf(
						/* translators: 1: relative time label, 2: target */
						__( 'Milliseconds in one request to %1$s · %2$s', 'helix' ),
						shortUrl( run.url ),
						targetLabel( run.target )
					) }
					actions={ <span className="hlx-muted"><RelativeTime date={ run.created_at } /></span> }
				/>
				<StackedBar label={ __( 'Server time split', 'helix' ) } segments={ segments } height={ 10 } />
			</Card>

			<Card pad={ false }>
				<div className="hlx-f-performance-lab__table-head">
					<CardHeader
						title={ __( 'Cost by plugin, theme and core', 'helix' ) }
						subtitle={ __( 'Ranked by exclusive hook time: the time spent inside that code’s own callbacks, without the callbacks it triggers.', 'helix' ) }
					/>
				</div>
				<DataTable
					caption={ __( 'Cost per component in the last profile', 'helix' ) }
					rows={ rows }
					rowKey={ ( r ) => String( r.id ) }
					defaultSort={ { key: 'hook_ms', order: 'desc' } }
					perPage={ 25 }
					maxHeight={ 560 }
					rowLabel={ ( r ) => r.name }
					onRowClick={ ( r ) =>
						shell.openDrawer( {
							title: r.name,
							subtitle: TYPE_LABELS[ r.type ] || r.type,
							content: <ComponentDetail row={ r } run={ run } />,
							width: 560,
						} )
					}
					columns={ [
						{
							key: 'name',
							label: __( 'Code', 'helix' ),
							sortable: true,
							primary: true,
							render: ( r ) => (
								<span className="hlx-f-performance-lab__name">
									<span className="hlx-f-performance-lab__name-text">{ r.name }</span>
									<Badge size="sm" tone="neutral">{ TYPE_LABELS[ r.type ] || r.type }</Badge>
								</span>
							),
						},
						{
							key: 'hook_ms',
							label: __( 'Hook time', 'helix' ),
							sortable: true,
							numeric: true,
							render: ( r ) => (
								<span className="hlx-f-performance-lab__bar-cell">
									<span className="hlx-f-performance-lab__bar" aria-hidden="true">
										<span style={ { width: Math.min( 100, share( r.hook_ms, total ) ) + '%' } } />
									</span>
									<span className="hlx-f-performance-lab__num">{ formatMs( r.hook_ms ) }</span>
								</span>
							),
						},
						{ key: 'calls', label: __( 'Calls', 'helix' ), sortable: true, numeric: true, render: ( r ) => formatNumber( r.calls ) },
						{
							key: 'queries',
							label: __( 'Queries', 'helix' ),
							sortable: true,
							numeric: true,
							render: ( r ) => ( d.timed_queries && r.queries ? `${ formatNumber( r.queries ) } · ${ formatMs( r.query_ms ) }` : formatNumber( r.queries ) ),
						},
						{ key: 'mem_kb', label: __( 'Memory', 'helix' ), sortable: true, numeric: true, render: ( r ) => formatKb( r.mem_kb ) },
						{ key: 'callbacks', label: __( 'Callbacks', 'helix' ), sortable: true, numeric: true, render: ( r ) => formatNumber( r.callbacks ) },
						{ key: 'files', label: __( 'Files', 'helix' ), sortable: true, numeric: true, render: ( r ) => formatNumber( r.files ) },
						{
							key: 'asset_kb',
							label: __( 'Assets', 'helix' ),
							sortable: true,
							numeric: true,
							sortValue: ( r ) => r.scripts + r.styles + r.asset_kb / 1000,
							render: ( r ) =>
								r.scripts + r.styles ? (
									<span title={ sprintf( /* translators: 1: scripts, 2: styles */ __( '%1$d scripts, %2$d styles', 'helix' ), r.scripts, r.styles ) }>
										{ `${ r.scripts } JS · ${ r.styles } CSS` }
									</span>
								) : (
									'–'
								),
						},
						{
							key: 'blocking',
							label: __( 'Blocking', 'helix' ),
							sortable: true,
							numeric: true,
							render: ( r ) => ( r.blocking ? <Tag tone="warning">{ r.blocking }</Tag> : '–' ),
						},
					] }
					empty={ <EmptyState compact title={ __( 'No code was measured', 'helix' ) } description={ __( 'Run the profile again.', 'helix' ) } /> }
				/>
			</Card>

			<Callout tone="neutral" title={ __( 'How to read this profile', 'helix' ) }>
				<ul className="hlx-f-performance-lab__caveats">
					<li>{ __( 'It is one uncached request measured on the server (the page cache is bypassed). Run it two or three times before drawing conclusions.', 'helix' ) }</li>
					<li>{ __( 'Plugin files are loaded before Helix starts measuring, so that time is shown together as “Before plugins loaded” and cannot be split per plugin.', 'helix' ) }</li>
					<li>{ __( 'Query time is part of hook time. Timings include a small profiling overhead.', 'helix' ) }</li>
					{ d.timed_queries ? null : <li>{ __( 'This site defines SAVEQUERIES as false, so query times are not available.', 'helix' ) }</li> }
				</ul>
			</Callout>

			{ d.slow_queries && d.slow_queries.length ? (
				<Card pad={ false }>
					<div className="hlx-f-performance-lab__table-head">
						<CardHeader title={ __( 'Slowest queries', 'helix' ) } subtitle={ __( 'Queries of 2 ms or more in this request, literals removed.', 'helix' ) } />
					</div>
					<DataTable
						caption={ __( 'Slowest database queries', 'helix' ) }
						rows={ d.slow_queries.map( ( q, i ) => ( { ...q, i } ) ) }
						rowKey={ ( r ) => String( r.i ) }
						defaultSort={ { key: 'ms', order: 'desc' } }
						density="compact"
						columns={ [
							{ key: 'ms', label: __( 'Time', 'helix' ), sortable: true, numeric: true, width: 90, render: ( q ) => formatMs( q.ms ) },
							{ key: 'name', label: __( 'From', 'helix' ), sortable: true, width: 180 },
							{ key: 'sql', label: __( 'Query', 'helix' ), render: ( q ) => <code className="hlx-f-performance-lab__sql">{ q.sql }</code> },
						] }
					/>
				</Card>
			) : null }
		</>
	);
}

function LabResult( { run } ) {
	const shell = useShell();
	const d = run.data || {};
	if ( run.status !== 'done' ) {
		return (
			<Callout tone="warning" title={ __( 'The lab test could not finish', 'helix' ) }>
				{ d.reason || __( 'No response came back.', 'helix' ) }
			</Callout>
		);
	}
	const blocking = d.blocking || [];
	return (
		<>
			<Grid min={ 150 } gap={ 3 }>
				<StatCard label={ __( 'Time to first byte', 'helix' ) } value={ d.ttfb_ms !== null && d.ttfb_ms !== undefined ? formatMs( d.ttfb_ms ) : '–' } icon="timer" hint={ __( 'Uncached, from the server', 'helix' ) } />
				<StatCard label={ __( 'Full response', 'helix' ) } value={ formatMs( d.time_ms ) } icon="clock" hint={ sprintf( /* translators: %d: status */ __( 'HTTP %d', 'helix' ), d.code ) } />
				<StatCard label={ __( 'HTML size', 'helix' ) } value={ formatKb( ( d.bytes || 0 ) / 1024 ) } icon="file-text" hint={ sprintf( /* translators: %s: inline size */ __( '%s inline CSS/JS', 'helix' ), formatKb( d.inline_kb || 0 ) ) } />
				<StatCard label={ __( 'Scripts', 'helix' ) } value={ formatNumber( d.scripts || 0 ) } icon="code" />
				<StatCard label={ __( 'Stylesheets', 'helix' ) } value={ formatNumber( d.styles || 0 ) } icon="palette" />
				<StatCard label={ __( 'Render-blocking', 'helix' ) } value={ formatNumber( d.blocking_count || 0 ) } icon="alert-triangle" tone={ d.blocking_count ? 'warning' : 'success' } />
			</Grid>
			<Card pad={ false }>
				<div className="hlx-f-performance-lab__table-head">
					<CardHeader
						title={ __( 'Render-blocking files', 'helix' ) }
						subtitle={ __( 'Stylesheets and synchronous scripts in the head. The browser waits for these before drawing the page.', 'helix' ) }
						actions={ <Button variant="ghost" size="sm" icon="help-circle" onClick={ () => openKb( shell, 'performance-lab.render_blocking', __( 'Render-blocking files', 'helix' ) ) }>{ __( 'How to fix', 'helix' ) }</Button> }
					/>
				</div>
				<DataTable
					caption={ __( 'Render-blocking files', 'helix' ) }
					rows={ blocking.map( ( b, i ) => ( { ...b, i } ) ) }
					rowKey={ ( r ) => String( r.i ) }
					perPage={ 25 }
					density="compact"
					defaultSort={ { key: 'source', order: 'asc' } }
					columns={ [
						{ key: 'kind', label: __( 'Type', 'helix' ), sortable: true, width: 80, render: ( b ) => <Badge size="sm" tone="neutral">{ b.kind === 'script' ? 'JS' : 'CSS' }</Badge> },
						{ key: 'url', label: __( 'File', 'helix' ), sortable: true, primary: true, render: ( b ) => <span className="hlx-f-performance-lab__mono" title={ b.url }>{ shortUrl( b.url ) }</span> },
						{ key: 'source', label: __( 'From', 'helix' ), sortable: true, width: 200 },
					] }
					empty={ <EmptyState compact title={ __( 'Nothing blocks the first render', 'helix' ) } description={ __( 'All scripts are deferred or async and no stylesheet blocks the head.', 'helix' ) } /> }
				/>
			</Card>
			<p className="hlx-muted hlx-f-performance-lab__fine">
				{ __( 'Lab tests run from your server with the page cache bypassed. They show server cost and page weight, not what a visitor’s browser experiences; turn on real-user Web Vitals for that.', 'helix' ) }
			</p>
		</>
	);
}

function History( { kind, onOpen } ) {
	const shell = useShell();
	const [ page, setPage ] = useState( 1 );
	const list = useApi( () => request( kind === 'lab' ? '/performance-lab/labs' : '/performance-lab/profiles', { query: { page, per_page: 20 } } ), [ kind, page ] );
	if ( list.error && ! list.data ) {
		return <ErrorState error={ list.error } onRetry={ list.refetch } />;
	}
	const del = async ( row ) => {
		const ok = await shell.confirm( {
			title: __( 'Delete this run?', 'helix' ),
			message: __( 'The stored result is removed. This cannot be undone.', 'helix' ),
			confirmLabel: __( 'Delete', 'helix' ),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		request( '/performance-lab/runs/' + row.id, { method: 'DELETE' } )
			.then( () => {
				shell.toast.success( __( 'Run deleted.', 'helix' ) );
				list.refetch();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};
	const rows = ( list.data && list.data.items ) || [];
	return (
		<DataTable
			caption={ kind === 'lab' ? __( 'Previous lab tests', 'helix' ) : __( 'Previous profiles', 'helix' ) }
			loading={ list.loading && ! list.data }
			rows={ rows }
			rowKey={ ( r ) => String( r.id ) }
			page={ page }
			perPage={ 20 }
			total={ ( list.data && list.data.total ) || 0 }
			onPage={ setPage }
			onRowClick={ onOpen }
			rowLabel={ ( r ) => shortUrl( r.url ) }
			columns={ [
				{ key: 'created_at', label: __( 'When', 'helix' ), width: 140, render: ( r ) => <RelativeTime date={ r.created_at } /> },
				{
					key: 'url',
					label: __( 'Page', 'helix' ),
					primary: true,
					render: ( r ) => (
						<span className="hlx-f-performance-lab__name">
							<span className="hlx-f-performance-lab__mono">{ shortUrl( r.url ) }</span>
							{ kind !== 'lab' ? <Badge size="sm" tone="neutral">{ targetLabel( r.target ) }</Badge> : null }
						</span>
					),
				},
				{
					key: 'status',
					label: __( 'Result', 'helix' ),
					width: 110,
					render: ( r ) => ( r.status === 'done' ? <Badge tone="success" size="sm">{ __( 'Done', 'helix' ) }</Badge> : <Badge tone="warning" size="sm">{ __( 'Failed', 'helix' ) }</Badge> ),
				},
				{
					key: 'total_ms',
					label: kind === 'lab' ? __( 'Response', 'helix' ) : __( 'Server time', 'helix' ),
					numeric: true,
					width: 120,
					render: ( r ) => ( r.status === 'done' ? formatMs( r.total_ms ) : '–' ),
				},
				{
					key: 'top',
					label: kind === 'lab' ? __( 'Blocking files', 'helix' ) : __( 'Heaviest', 'helix' ),
					render: ( r ) => {
						const s = r.summary || {};
						if ( kind === 'lab' ) {
							return s.blocking_count !== undefined ? formatNumber( s.blocking_count ) : '–';
						}
						return s.top ? `${ s.top.name } · ${ formatMs( s.top.hook_ms ) }` : '–';
					},
				},
				{
					key: 'actions',
					label: __( 'Actions', 'helix' ),
					hideLabel: true,
					width: 56,
					render: ( r ) => (
						<IconButton
							icon="trash"
							size="sm"
							variant="ghost"
							label={ __( 'Delete run', 'helix' ) }
							onClick={ ( e ) => {
								e.stopPropagation();
								del( r );
							} }
						/>
					),
				},
			] }
			empty={
				<EmptyState
					compact
					title={ kind === 'lab' ? __( 'No lab tests yet', 'helix' ) : __( 'No profiles yet', 'helix' ) }
					description={ __( 'Runs are kept here (the latest 30 of each kind).', 'helix' ) }
				/>
			}
		/>
	);
}

export default function ProfilerPage() {
	const shell = useShell();
	const [ values, setValues ] = useUrlFilters( [ 'tab' ] );
	const tab = [ 'cost', 'lab', 'history' ].includes( values.tab ) ? values.tab : 'cost';
	const overview = useApi( () => request( '/performance-lab/overview' ), [] );
	const [ profile, setProfile ] = useState( null );
	const [ lab, setLab ] = useState( null );
	const [ target, setTarget ] = useState( 'home' );
	const [ url, setUrl ] = useState( '' );
	const [ labUrl, setLabUrl ] = useState( '/' );
	const [ running, setRunning ] = useState( false );
	const [ histKind, setHistKind ] = useState( 'profile' );

	useEffect( () => {
		shell.setPageTitle( __( 'Profiler', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if ( overview.data ) {
			if ( ! profile && overview.data.profile ) {
				setProfile( overview.data.profile );
			}
			if ( ! lab && overview.data.lab ) {
				setLab( overview.data.lab );
				setLabUrl( overview.data.lab.url || '/' );
			}
		}
	}, [ overview.data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const runProfile = () => {
		if ( target === 'url' && ! url.trim() ) {
			shell.toast.error( __( 'Enter the page address to profile.', 'helix' ) );
			return;
		}
		setRunning( true );
		request( '/performance-lab/profiles', { method: 'POST', data: { target, url } } )
			.then( ( run ) => {
				setProfile( run );
				if ( run.status === 'done' ) {
					shell.toast.success( sprintf( /* translators: %s: time */ __( 'Profile finished: %s of server time.', 'helix' ), formatMs( run.total_ms ) ) );
				} else {
					shell.toast.warning( __( 'The profile could not run. See the details on the page.', 'helix' ) );
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setRunning( false ) );
	};

	const runLab = () => {
		setRunning( true );
		request( '/performance-lab/labs', { method: 'POST', data: { url: labUrl } } )
			.then( ( run ) => {
				setLab( run );
				if ( run.status === 'done' ) {
					shell.toast.success( __( 'Lab test finished.', 'helix' ) );
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setRunning( false ) );
	};

	const openRun = ( row ) => {
		request( '/performance-lab/runs/' + row.id )
			.then( ( run ) => {
				if ( run.kind === 'lab' ) {
					setLab( run );
					setValues( { tab: 'lab' } );
				} else {
					setProfile( run );
					setValues( { tab: undefined } );
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};

	const host = overview.data && overview.data.host;

	const costTab = (
		<Stack direction="column" gap={ 4 }>
			<Card>
				<div className="hlx-f-performance-lab__runner">
					<SegmentedControl label={ __( 'Page to profile', 'helix' ) } options={ TARGETS } value={ target } onChange={ setTarget } size="sm" />
					{ target === 'url' ? (
						<Input
							label={ __( 'Page address on this site', 'helix' ) }
							hideLabel
							value={ url }
							onChange={ setUrl }
							placeholder="/about/"
							onKeyDown={ ( e ) => e.key === 'Enter' && runProfile() }
						/>
					) : null }
					<Button variant="primary" icon="play" loading={ running } disabled={ running } onClick={ runProfile }>
						{ running ? __( 'Profiling…', 'helix' ) : __( 'Run profile', 'helix' ) }
					</Button>
				</div>
				<p className="hlx-muted hlx-f-performance-lab__fine">
					{ __( 'Helix requests the page once from your server with a one-time token. Only that request is measured; visitors are not affected. It can take up to 30 seconds.', 'helix' ) }
				</p>
			</Card>
			{ overview.loading && ! overview.data ? <SkeletonCard lines={ 6 } /> : null }
			{ overview.error && ! overview.data ? <ErrorState error={ overview.error } onRetry={ overview.refetch } /> : null }
			{ overview.data && ! profile ? (
				<Card>
					<EmptyState
						illustration="empty"
						title={ __( 'No profile yet', 'helix' ) }
						description={ __( 'A profile shows how much server time, database work and front-end weight each plugin, the theme and core add to one page.', 'helix' ) }
						action={ <Button variant="primary" icon="play" loading={ running } onClick={ runProfile }>{ __( 'Profile the home page', 'helix' ) }</Button> }
					/>
				</Card>
			) : null }
			{ profile ? <ProfileResult run={ profile } onRun={ runProfile } running={ running } /> : null }
		</Stack>
	);

	const labTab = (
		<Stack direction="column" gap={ 4 }>
			<Card>
				<div className="hlx-f-performance-lab__runner">
					<Input
						label={ __( 'Page address on this site', 'helix' ) }
						value={ labUrl }
						onChange={ setLabUrl }
						placeholder="/"
						help={ __( 'A path such as /contact/ or a full address on this site.', 'helix' ) }
						onKeyDown={ ( e ) => e.key === 'Enter' && runLab() }
					/>
					<Button variant="primary" icon="play" loading={ running } disabled={ running || ! labUrl.trim() } onClick={ runLab }>
						{ __( 'Run lab test', 'helix' ) }
					</Button>
				</div>
			</Card>
			{ overview.loading && ! overview.data && ! lab ? <SkeletonCard lines={ 5 } /> : null }
			{ overview.error && ! overview.data && ! lab ? <ErrorState error={ overview.error } onRetry={ overview.refetch } /> : null }
			{ lab ? (
				<LabResult run={ lab } />
			) : (
				overview.data && (
					<Card>
						<EmptyState
							illustration="empty"
							title={ __( 'No lab test yet', 'helix' ) }
							description={ __( 'Measure server response time, page weight and render-blocking files for any page on this site.', 'helix' ) }
							action={ <Button variant="primary" icon="play" loading={ running } onClick={ runLab }>{ __( 'Test the home page', 'helix' ) }</Button> }
						/>
					</Card>
				)
			) }
		</Stack>
	);

	const historyTab = (
		<Card pad={ false }>
			<div className="hlx-f-performance-lab__toolbar">
				<SegmentedControl
					label={ __( 'Run type', 'helix' ) }
					size="sm"
					value={ histKind }
					onChange={ setHistKind }
					options={ [
						{ value: 'profile', label: __( 'Profiles', 'helix' ) },
						{ value: 'lab', label: __( 'Lab tests', 'helix' ) },
					] }
				/>
			</div>
			<History kind={ histKind } onOpen={ openRun } />
		</Card>
	);

	return (
		<div className="hlx-f-performance-lab">
			<PageHeader
				title={ __( 'Profiler', 'helix' ) }
				description={ __( 'What each plugin, the theme and WordPress core cost a page, measured on your server.', 'helix' ) }
				illustration="empty"
				badge={ <EarlyAccessTag /> }
				actions={ <Button variant="secondary" icon="activity" to="/vitals">{ __( 'Web Vitals', 'helix' ) }</Button> }
			/>
			{ host && host.wpcom ? (
				<Callout tone="info" title={ __( 'Hosted on WordPress.com', 'helix' ) }>
					{ __( 'The page cache is bypassed for these tests, so numbers show uncached server time. Visitors usually get cached pages from the WordPress.com edge, which are much faster.', 'helix' ) }
				</Callout>
			) : null }
			<Tabs
				label={ __( 'Profiler sections', 'helix' ) }
				selected={ tab }
				onSelect={ ( id ) => setValues( { tab: id === 'cost' ? undefined : id } ) }
				tabs={ [
					{ id: 'cost', label: __( 'Plugin cost', 'helix' ), icon: 'plug', content: costTab },
					{ id: 'lab', label: __( 'Lab test', 'helix' ), icon: 'gauge', content: labTab },
					{ id: 'history', label: __( 'History', 'helix' ), icon: 'history', content: historyTab },
				] }
			/>
		</div>
	);
}
