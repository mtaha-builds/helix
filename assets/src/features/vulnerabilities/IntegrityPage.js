/**
 * File integrity: core vs official checksums, plugin files vs wordpress.org, changes since the
 * local baseline and executable files in uploads. Helix never modifies or deletes files.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	DataTable,
	FilterBar,
	useUrlFilters,
	Badge,
	RelativeTime,
	EmptyState,
	ErrorState,
	Callout,
	StatCard,
	Grid,
	ProgressBar,
	SegmentedControl,
	CopyButton,
	Menu,
	IconButton,
	Skeleton,
} from '../../components';
import { useApi, errorMessage, setParams, useRoute, formatBytes } from '../../app';
import { useShell } from '../../app/shell';
import Facts from './Facts';
import { vulnApi, useJob, isActive } from './api';

const PER_PAGE = 50;

const VIEWS = [
	{ value: 'changed', label: __( 'Needs review', 'helix' ) },
	{ value: 'suspicious', label: __( 'Uploads', 'helix' ) },
	{ value: 'official', label: __( 'Differs from wordpress.org', 'helix' ) },
	{ value: 'all', label: __( 'All tracked', 'helix' ) },
];

const STATE_LABEL = {
	ok: __( 'Unchanged', 'helix' ),
	added: __( 'Added', 'helix' ),
	modified: __( 'Modified', 'helix' ),
	removed: __( 'Removed', 'helix' ),
};

const STATE_TONE = {
	ok: 'neutral',
	added: 'info',
	modified: 'warning',
	removed: 'neutral',
};

function FileFlags( { f } ) {
	return (
		<span className="hlx-f-vulnerabilities__status">
			<Badge tone={ STATE_TONE[ f.state ] || 'neutral' } size="sm">
				{ STATE_LABEL[ f.state ] || f.state }
			</Badge>
			{ f.suspicious === 1 ? <Badge tone="danger" size="sm">{ __( 'Executable in uploads', 'helix' ) }</Badge> : null }
			{ f.suspicious === 2 ? <Badge tone="neutral" size="sm">{ __( 'Empty placeholder', 'helix' ) }</Badge> : null }
			{ f.official === 0 ? <Badge tone="danger" size="sm">{ __( 'Differs from wordpress.org', 'helix' ) }</Badge> : null }
			{ f.official === 1 ? <Badge tone="success" size="sm">{ __( 'Matches wordpress.org', 'helix' ) }</Badge> : null }
		</span>
	);
}

function FileDetail( { f } ) {
	return (
		<div className="hlx-f-vulnerabilities__detail">
			<div className="hlx-f-vulnerabilities__path">
				<code>{ f.path }</code>
				<CopyButton text={ f.path } label={ __( 'Copy path', 'helix' ) } size="sm" />
			</div>
			<FileFlags f={ f } />
			{ f.suspicious === 1 ? (
				<Callout tone="danger" title={ __( 'Executable file in uploads', 'helix' ) }>
					{ __( 'Uploads should only hold media. Open this file through your host file manager or SFTP; if you do not recognise it, remove it and change your passwords. Helix never deletes files.', 'helix' ) }
				</Callout>
			) : null }
			{ f.official === 0 ? (
				<Callout tone="warning" title={ __( 'Not the official file', 'helix' ) }>
					{ __( 'This file does not match the wordpress.org release of the installed version. If nobody edited it on purpose, reinstall the same plugin version from wordpress.org.', 'helix' ) }
				</Callout>
			) : null }
			<Facts
				items={ [
					{ key: 'component', label: __( 'Component', 'helix' ), value: f.component ? f.component + ( f.comp_version ? ' ' + f.comp_version : '' ) : '—' },
					{ key: 'area', label: __( 'Area', 'helix' ), value: f.area },
					{ key: 'size', label: __( 'Size', 'helix' ), value: formatBytes( f.size ) + ( f.base_size && f.base_size !== f.size ? ' (' + __( 'baseline', 'helix' ) + ' ' + formatBytes( f.base_size ) + ')' : '' ) },
					{ key: 'md5', label: __( 'Current MD5', 'helix' ), value: <code className="hlx-f-vulnerabilities__hash">{ f.md5 || '—' }</code> },
					{ key: 'base', label: __( 'Baseline MD5', 'helix' ), value: <code className="hlx-f-vulnerabilities__hash">{ f.base_md5 || __( 'not in baseline', 'helix' ) }</code> },
					{ key: 'mtime', label: __( 'File modified', 'helix' ), value: f.modified_at ? <RelativeTime date={ f.modified_at } /> : '—' },
					{ key: 'changed', label: __( 'Change noticed', 'helix' ), value: f.changed_at ? <RelativeTime date={ f.changed_at } /> : '—' },
				] }
			/>
		</div>
	);
}

function CorePanel( { summary } ) {
	const core = summary.core || null;
	let body;
	if ( summary.wpcom ) {
		body = (
			<Callout tone="info" title={ __( 'Managed by WordPress.com', 'helix' ) }>
				{ __( 'WordPress.com installs, patches and protects core files for you, and they are read-only for the site. Helix does not compare them, to avoid false alarms. Plugins, themes and uploads are still checked.', 'helix' ) }
			</Callout>
		);
	} else if ( ! core ) {
		body = <p className="hlx-muted">{ __( 'Core files are compared with the official checksums during the next file check.', 'helix' ) }</p>;
	} else if ( core.skipped === 'external_disabled' ) {
		body = <p className="hlx-muted">{ __( 'External checks are off, so core files were not compared with the official checksums from api.wordpress.org.', 'helix' ) }</p>;
	} else if ( core.error ) {
		body = (
			<p className="hlx-muted">
				{ /* translators: %s: error */ sprintf( __( 'Official checksums could not be loaded (%s). Core was not compared.', 'helix' ), core.error ) }
			</p>
		);
	} else {
		const modified = core.modified || [];
		const missing = core.missing || [];
		const unknown = core.unknown || [];
		const bad = modified.length + unknown.length;
		body = (
			<>
				{ bad === 0 && missing.length === 0 ? (
					<Callout tone="success" title={ __( 'Core matches the official release', 'helix' ) }>
						{ /* translators: 1: files, 2: version */ sprintf( __( '%1$d files of WordPress %2$s checked against api.wordpress.org.', 'helix' ), core.checked || 0, core.version || '' ) }
					</Callout>
				) : null }
				{ [ [ modified, __( 'Modified core files', 'helix' ), 'danger' ], [ unknown, __( 'Unknown PHP files in wp-admin / wp-includes', 'helix' ), 'danger' ], [ missing, __( 'Missing core files', 'helix' ), 'warning' ] ].map( ( [ list, title, tone ] ) =>
					list.length ? (
						<div key={ title } className="hlx-f-vulnerabilities__corelist">
							<div className="hlx-f-vulnerabilities__corelist-head">
								<Badge tone={ tone } size="sm">{ list.length }</Badge>
								<span>{ title }</span>
							</div>
							<ul>
								{ list.slice( 0, 50 ).map( ( p ) => (
									<li key={ p }>
										<code>{ p }</code>
									</li>
								) ) }
							</ul>
							{ list.length > 50 ? <p className="hlx-muted">{ /* translators: %d: count */ sprintf( __( 'and %d more', 'helix' ), list.length - 50 ) }</p> : null }
						</div>
					) : null
				) }
				{ bad > 0 ? (
					<p className="hlx-muted">
						{ __( 'Reinstall WordPress from Dashboard › Updates › "Re-install version" after taking a backup. Helix never replaces files itself.', 'helix' ) }
					</p>
				) : null }
			</>
		);
	}
	return (
		<Card>
			<CardHeader
				title={ __( 'WordPress core', 'helix' ) }
				subtitle={ core && core.checked_at ? <>{ __( 'Compared', 'helix' ) } <RelativeTime date={ core.checked_at } /></> : null }
				icon="wordpress"
			/>
			{ body }
		</Card>
	);
}

function FilesTable( { summary, version, onChanged } ) {
	const shell = useShell();
	const route = useRoute();
	const page = Math.max( 1, parseInt( ( route.params && route.params.paged ) || '1', 10 ) || 1 );
	const [ values, setValues, clear ] = useUrlFilters( [ 'view', 'area' ] );
	const [ selected, setSelected ] = useState( [] );
	const [ busy, setBusy ] = useState( false );
	const view = values.view || 'changed';
	const query = { view, area: values.area, q: values.q, page, per_page: PER_PAGE };
	const { data, error, loading, refetch } = useApi( () => vulnApi.files( query ), [ JSON.stringify( query ), version ] );
	const rows = ( data && data.items ) || [];
	const counts = summary.counts || {};

	useEffect( () => setSelected( [] ), [ JSON.stringify( query ), version ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const accept = ( ids ) => {
		setBusy( true );
		return vulnApi
			.accept( ids ? { ids } : { all: true } )
			.then(
				( r ) => {
					shell.toast.success(
						/* translators: %d: files */
						sprintf( _n( '%d change accepted into the baseline', '%d changes accepted into the baseline', r.accepted, 'helix' ), r.accepted )
					);
					setSelected( [] );
					refetch();
					onChanged();
				},
				( e ) => shell.toast.error( errorMessage( e ) )
			)
			.then( () => setBusy( false ) );
	};

	const acceptAll = () =>
		shell
			.confirm( {
				title: __( 'Accept every change?', 'helix' ),
				message: __( 'The current files become the new baseline. Only do this once you have reviewed the changes. No file is modified.', 'helix' ),
				confirmLabel: __( 'Accept all changes', 'helix' ),
			} )
			.then( ( ok ) => ( ok ? accept( null ) : null ) );

	const reviewable = counts.added + counts.modified + counts.removed;

	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	return (
		<>
			<div className="hlx-f-vulnerabilities__toolbar">
				<SegmentedControl
					label={ __( 'Files to show', 'helix' ) }
					options={ VIEWS }
					value={ view }
					onChange={ ( v ) => setValues( { view: v === 'changed' ? undefined : v } ) }
					size="sm"
				/>
				<div className="hlx-f-vulnerabilities__toolbar-end">
					{ selected.length ? (
						<Button variant="primary" size="sm" icon="check" loading={ busy } onClick={ () => accept( selected ) }>
							{ /* translators: %d: files */ sprintf( __( 'Accept %d selected', 'helix' ), selected.length ) }
						</Button>
					) : null }
					<Button variant="secondary" size="sm" disabled={ ! reviewable || busy } onClick={ acceptAll }>
						{ __( 'Accept all changes', 'helix' ) }
					</Button>
				</div>
			</div>
			<FilterBar
				filters={ [
					{
						key: 'area',
						label: __( 'Area', 'helix' ),
						options: [
							{ value: 'plugins', label: __( 'Plugins', 'helix' ) },
							{ value: 'themes', label: __( 'Themes', 'helix' ) },
							{ value: 'mu-plugins', label: __( 'Must-use plugins', 'helix' ) },
							{ value: 'uploads', label: __( 'Uploads', 'helix' ) },
						],
					},
				] }
				values={ values }
				onChange={ setValues }
				onClear={ clear }
				search
				searchKey="q"
				searchPlaceholder={ __( 'Search file path', 'helix' ) }
				resultCount={ data ? data.total : undefined }
			/>
			<DataTable
				caption={ __( 'Tracked files', 'helix' ) }
				loading={ loading && ! data }
				rows={ rows }
				selectable
				selected={ selected }
				onSelect={ setSelected }
				page={ page }
				perPage={ PER_PAGE }
				total={ data ? data.total : 0 }
				onPage={ ( p ) => setParams( { paged: p > 1 ? p : undefined } ) }
				onRowClick={ ( f ) => shell.openDrawer( { title: f.path.split( '/' ).pop(), subtitle: f.path, width: 560, content: <FileDetail f={ f } /> } ) }
				rowLabel={ ( f ) => f.path }
				maxHeight={ 640 }
				density="compact"
				empty={
					view === 'changed' && ! values.area && ! values.q ? (
						<EmptyState
							compact
							title={ __( 'Nothing needs review', 'helix' ) }
							description={ __( 'Every tracked file matches the baseline, nothing differs from wordpress.org and no executable file sits in uploads.', 'helix' ) }
						/>
					) : (
						<EmptyState
							compact
							title={ __( 'No files in this view', 'helix' ) }
							description={ __( 'Try another view or clear the filters.', 'helix' ) }
							action={ <Button variant="secondary" onClick={ clear }>{ __( 'Clear filters', 'helix' ) }</Button> }
						/>
					)
				}
				columns={ [
					{
						key: 'path',
						label: __( 'File', 'helix' ),
						primary: true,
						render: ( f ) => <code className="hlx-f-vulnerabilities__file">{ f.path }</code>,
					},
					{ key: 'state', label: __( 'Status', 'helix' ), render: ( f ) => <FileFlags f={ f } /> },
					{ key: 'size', label: __( 'Size', 'helix' ), numeric: true, width: 96, render: ( f ) => <span className="hlx-num">{ formatBytes( f.size ) }</span> },
					{
						key: 'modified_at',
						label: __( 'Modified', 'helix' ),
						width: 140,
						render: ( f ) => ( f.modified_at ? <RelativeTime date={ f.modified_at } /> : '—' ),
					},
				] }
			/>
		</>
	);
}

export default function IntegrityPage() {
	const shell = useShell();
	const [ version, setVersion ] = useState( 0 );
	const { data: summary, error, loading, refetch } = useApi( () => vulnApi.integrity(), [ version ] );
	const bump = () => setVersion( ( v ) => v + 1 );
	const { job, track, cancel, running } = useJob( summary && summary.job, ( done ) => {
		bump();
		shell.bus.emit( 'refresh:/rating' );
		if ( done.status === 'done' ) {
			shell.toast.success( done.message || __( 'File check finished', 'helix' ) );
		} else if ( done.status === 'failed' ) {
			shell.toast.error( done.message || __( 'The file check failed.', 'helix' ) );
		}
	} );

	useEffect( () => {
		shell.setPageTitle( __( 'File integrity', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const start = ( mode ) => vulnApi.scanFiles( mode ).then( track, ( e ) => shell.toast.error( errorMessage( e ) ) );
	const rebuild = () =>
		shell
			.confirm( {
				title: __( 'Rebuild the baseline?', 'helix' ),
				message: __( 'Every current file becomes the reference, and pending changes are forgotten. Review changes first. No file is modified.', 'helix' ),
				confirmLabel: __( 'Rebuild baseline', 'helix' ),
				danger: true,
			} )
			.then( ( ok ) => ( ok ? start( 'baseline' ) : null ) );

	const active = running || isActive( job );
	const counts = ( summary && summary.counts ) || {};
	const hasBaseline = !! ( summary && summary.baseline_at );

	if ( error && ! summary ) {
		return (
			<div className="hlx-f-vulnerabilities">
				<PageHeader title={ __( 'File integrity', 'helix' ) } />
				<ErrorState error={ error } onRetry={ refetch } />
			</div>
		);
	}

	return (
		<div className="hlx-f-vulnerabilities">
			<PageHeader
				title={ __( 'File integrity', 'helix' ) }
				description={ __( 'Detects changed plugin, theme and core files and executable files in uploads. Read-only: Helix hashes files and never changes them.', 'helix' ) }
				actions={
					<>
						<Button variant="secondary" icon="shield" to="/vulnerabilities">
							{ __( 'Vulnerabilities', 'helix' ) }
						</Button>
						{ hasBaseline ? (
							<>
								<Button variant="primary" icon="scan" onClick={ () => start( 'compare' ) } loading={ active } disabled={ active }>
									{ active ? __( 'Checking…', 'helix' ) : __( 'Check files', 'helix' ) }
								</Button>
								<Menu
									label={ __( 'More file actions', 'helix' ) }
									trigger={ <IconButton icon="more" label={ __( 'More file actions', 'helix' ) } variant="ghost" /> }
									items={ [ { id: 'rebuild', label: __( 'Rebuild baseline…', 'helix' ), icon: 'rotate-ccw', onSelect: rebuild, disabled: active } ] }
								/>
							</>
						) : null }
					</>
				}
			/>

			{ active && job ? (
				<Card className="hlx-f-vulnerabilities__job">
					<div className="hlx-f-vulnerabilities__job-row">
						<ProgressBar
							value={ job.status === 'running' ? job.progress : 0 }
							max={ Math.max( job.progress, summary && summary.files ? summary.files : 1 ) }
							label={ job.message || __( 'Starting…', 'helix' ) }
						/>
						<Button variant="ghost" size="sm" onClick={ cancel }>{ __( 'Cancel', 'helix' ) }</Button>
					</div>
				</Card>
			) : null }

			{ ! summary ? (
				<Grid columns={ 4 } gap={ 4 }>
					{ [ 1, 2, 3, 4 ].map( ( i ) => (
						<Card key={ i }>
							<Skeleton lines={ 2 } />
						</Card>
					) ) }
				</Grid>
			) : null }

			{ summary && ! hasBaseline ? (
				<Card>
					<EmptyState
						title={ __( 'No baseline yet', 'helix' ) }
						description={ __( 'Helix records a fingerprint of every code file in plugins, themes and must-use plugins, and lists executable files in uploads. Later checks compare against it. Plugin files are also compared with wordpress.org when external checks are on.', 'helix' ) }
						action={
							<Button variant="primary" icon="fingerprint" onClick={ () => start( 'baseline' ) } loading={ active } disabled={ active || ! summary }>
								{ __( 'Create baseline', 'helix' ) }
							</Button>
						}
					/>
				</Card>
			) : null }

			{ summary && hasBaseline ? (
				<>
					<Grid columns={ 4 } gap={ 4 } className="hlx-f-vulnerabilities__stats">
						<StatCard
							label={ __( 'Needs review', 'helix' ) }
							value={ ( counts.added || 0 ) + ( counts.modified || 0 ) + ( counts.removed || 0 ) }
							icon="file-search"
							tone={ counts.added + counts.modified + counts.removed ? 'warning' : 'success' }
							hint={ /* translators: 1: added, 2: modified, 3: removed */ sprintf( __( '%1$d added, %2$d modified, %3$d removed', 'helix' ), counts.added || 0, counts.modified || 0, counts.removed || 0 ) }
						/>
						<StatCard
							label={ __( 'Executable files in uploads', 'helix' ) }
							value={ counts.suspicious || 0 }
							icon="alert-octagon"
							tone={ counts.suspicious ? 'danger' : 'success' }
							hint={ counts.placeholders ? /* translators: %d: count */ sprintf( __( 'plus %d empty placeholders', 'helix' ), counts.placeholders ) : __( 'uploads should only hold media', 'helix' ) }
						/>
						<StatCard
							label={ __( 'Differ from wordpress.org', 'helix' ) }
							value={ summary.external ? counts.official_mismatch || 0 : '—' }
							icon="package"
							tone={ counts.official_mismatch ? 'danger' : 'neutral' }
							hint={
								summary.external
									? /* translators: %d: files */ sprintf( __( '%d files verified', 'helix' ), counts.official_match || 0 )
									: __( 'needs external checks', 'helix' )
							}
						/>
						<StatCard
							label={ __( 'Files tracked', 'helix' ) }
							value={ summary.files }
							icon="file"
							tone="neutral"
							hint={
								summary.checked_at ? (
									<>
										{ __( 'Checked', 'helix' ) } <RelativeTime date={ summary.checked_at } />
									</>
								) : null
							}
						/>
					</Grid>

					{ summary.limit_hit ? (
						<Callout tone="warning" title={ __( 'File limit reached', 'helix' ) }>
							{ /* translators: %d: limit */ sprintf( __( 'Only the first %d files were tracked. Raise the limit in the feature settings for very large sites.', 'helix' ), summary.max_files ) }
						</Callout>
					) : null }
					{ summary.rebaselined ? (
						<p className="hlx-muted hlx-f-vulnerabilities__small">
							{ /* translators: %d: files */ sprintf( _n( '%d file changed because its plugin or theme was updated; it was accepted automatically.', '%d files changed because their plugin or theme was updated; they were accepted automatically.', summary.rebaselined, 'helix' ), summary.rebaselined ) }
						</p>
					) : null }

					<div className="hlx-f-vulnerabilities__split">
						<Card pad={ false } className="hlx-f-vulnerabilities__files">
							<FilesTable summary={ summary } version={ version } onChanged={ bump } />
						</Card>
						<CorePanel summary={ summary } />
					</div>
					<p className="hlx-muted hlx-f-vulnerabilities__small">
						{ /* translators: %s: date */ sprintf( __( 'Baseline created %s.', 'helix' ), new Date( summary.baseline_at ).toLocaleString() ) }{ ' ' }
						{ summary.external
							? __( 'Official checksums come from api.wordpress.org and downloads.wordpress.org; only slugs and version numbers are sent.', 'helix' )
							: __( 'External checks are off: files are only compared with this site’s own baseline.', 'helix' ) }
					</p>
				</>
			) : null }
			{ loading && ! summary ? <span className="screen-reader-text">{ __( 'Loading', 'helix' ) }</span> : null }
		</div>
	);
}
