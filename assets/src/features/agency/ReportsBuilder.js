/**
 * /reports-builder — compose a client report, preview it, export PDF / HTML / Markdown,
 * save it as a template, and browse the report history.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	Input,
	Textarea,
	Select,
	Checkbox,
	SegmentedControl,
	DataTable,
	EmptyState,
	ErrorState,
	Skeleton,
	SkeletonCard,
	EarlyAccessTag,
	RelativeTime,
	Badge,
	Menu,
	Stack,
	IconButton,
	Modal,
	Kbd,
} from '../../components';
import { useApi, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { agency, downloadExport, formatBytes } from './api';

const DEFAULT = {
	title: '',
	period: '30d',
	start: '',
	end: '',
	summary: '',
	issue_limit: 8,
	sections: [ 'summary', 'rating', 'top_issues', 'fixed', 'security', 'speed', 'updates', 'content', 'recommendations' ],
	template_id: 0,
};

const FORMAT_LABELS = { pdf: 'PDF', html: 'HTML', md: 'Markdown', digest: __( 'Digest', 'helix' ) };

function History( { refreshKey } ) {
	const [ page, setPage ] = useState( 1 );
	const { data, loading, error, refetch } = useApi(
		() => agency.reports( { page, per_page: 10 } ),
		[ page, refreshKey ]
	);
	return (
		<Card>
			<CardHeader
				title={ __( 'Report history', 'helix' ) }
				subtitle={ __( 'Every export and scheduled report. "Since the last report" starts from the newest entry of the same template.', 'helix' ) }
			/>
			{ error ? (
				<ErrorState error={ error } onRetry={ refetch } />
			) : (
				<DataTable
					caption={ __( 'Generated reports', 'helix' ) }
					loading={ loading }
					skeletonRows={ 4 }
					rows={ ( data && data.items ) || [] }
					page={ page }
					perPage={ 10 }
					total={ ( data && data.total ) || 0 }
					onPage={ setPage }
					columns={ [
						{ key: 'title', label: __( 'Report', 'helix' ), primary: true },
						{
							key: 'format',
							label: __( 'Format', 'helix' ),
							render: ( r ) => <Badge size="sm">{ FORMAT_LABELS[ r.format ] || r.format }</Badge>,
						},
						{
							key: 'period',
							label: __( 'Period', 'helix' ),
							render: ( r ) =>
								r.period_start
									? new Date( r.period_start ).toLocaleDateString() + ' – ' + new Date( r.period_end ).toLocaleDateString()
									: '–',
						},
						{
							key: 'score',
							label: __( 'Score', 'helix' ),
							numeric: true,
							render: ( r ) => ( r.score === null || r.score === undefined ? '–' : r.score ),
						},
						{ key: 'created_by', label: __( 'By', 'helix' ) },
						{
							key: 'created_at',
							label: __( 'Created', 'helix' ),
							render: ( r ) => <RelativeTime date={ r.created_at } />,
						},
					] }
					empty={
						<EmptyState
							compact
							title={ __( 'No reports yet', 'helix' ) }
							description={ __( 'Export your first report above. It will be listed here.', 'helix' ) }
						/>
					}
				/>
			) }
		</Card>
	);
}

export default function ReportsBuilder() {
	const shell = useShell();
	const sections = useApi( () => agency.sections(), [] );
	const templates = useApi( () => agency.templates(), [] );
	const [ cfg, setCfg ] = useState( DEFAULT );
	const [ preview, setPreview ] = useState( null );
	const [ previewing, setPreviewing ] = useState( false );
	const [ previewError, setPreviewError ] = useState( null );
	const [ exporting, setExporting ] = useState( '' );
	const [ historyKey, setHistoryKey ] = useState( 0 );
	const [ saveOpen, setSaveOpen ] = useState( false );
	const [ tplName, setTplName ] = useState( '' );
	const [ savingTpl, setSavingTpl ] = useState( false );
	const timer = useRef( null );

	useEffect( () => {
		shell.setPageTitle( __( 'Client reports', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const runPreview = ( c ) => {
		if ( ! c.sections.length ) {
			setPreview( null );
			setPreviewError( null );
			return;
		}
		setPreviewing( true );
		setPreviewError( null );
		agency
			.preview( c )
			.then( ( res ) => setPreview( res ) )
			.catch( ( e ) => setPreviewError( e ) )
			.finally( () => setPreviewing( false ) );
	};

	// Debounced live preview.
	useEffect( () => {
		window.clearTimeout( timer.current );
		timer.current = window.setTimeout( () => runPreview( cfg ), 450 );
		return () => window.clearTimeout( timer.current );
	}, [ JSON.stringify( cfg ) ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const set = ( patch ) => setCfg( ( c ) => ( { ...c, ...patch } ) );
	const all = ( sections.data && sections.data.items ) || [];
	const periods = ( sections.data && sections.data.periods ) || [];
	const tplList = ( templates.data && templates.data.items ) || [];

	const toggle = ( id, on ) => {
		const order = all.map( ( s ) => s.id );
		const next = on ? [ ...cfg.sections, id ] : cfg.sections.filter( ( x ) => x !== id );
		next.sort( ( a, b ) => order.indexOf( a ) - order.indexOf( b ) );
		set( { sections: next } );
	};

	const doExport = ( format ) => {
		setExporting( format );
		agency
			.exportReport( cfg, format )
			.then( ( res ) => {
				downloadExport( res );
				shell.toast.success(
					sprintf( /* translators: 1: file name, 2: size */ __( 'Downloaded %1$s (%2$s).', 'helix' ), res.filename, formatBytes( res.bytes ) )
				);
				setHistoryKey( ( k ) => k + 1 );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e, __( 'Export failed.', 'helix' ) ) ) )
			.finally( () => setExporting( '' ) );
	};

	const loadTemplate = ( id ) => {
		const t = tplList.find( ( x ) => String( x.id ) === String( id ) );
		if ( ! t ) {
			set( { template_id: 0 } );
			return;
		}
		setCfg( { ...DEFAULT, ...t.config, template_id: t.id } );
		shell.toast.info( sprintf( /* translators: %s: template */ __( 'Loaded "%s".', 'helix' ), t.name ) );
	};

	const current = tplList.find( ( x ) => x.id === cfg.template_id );

	const saveTemplate = ( asNew ) => {
		setSavingTpl( true );
		const { template_id: tid, ...config } = cfg;
		agency
			.saveTemplate( asNew ? 0 : tid, { name: tplName, config } )
			.then( ( t ) => {
				templates.refetch();
				set( { template_id: t.id } );
				setSaveOpen( false );
				shell.toast.success( __( 'Template saved.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSavingTpl( false ) );
	};

	const removeTemplate = async () => {
		if ( ! current ) {
			return;
		}
		const ok = await shell.confirm( {
			title: __( 'Delete template?', 'helix' ),
			message: sprintf( /* translators: %s: name */ __( '"%s" will be removed. Schedules that use it fall back to the default sections.', 'helix' ), current.name ),
			confirmLabel: __( 'Delete', 'helix' ),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		agency
			.deleteTemplate( current.id )
			.then( () => {
				templates.refetch();
				set( { template_id: 0 } );
				shell.toast.success( __( 'Template deleted.', 'helix' ) );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};

	const sectionsReady = !! sections.data;

	return (
		<div className="hlx-f-agency">
			<PageHeader
				title={ __( 'Client reports', 'helix' ) }
				description={ __( 'Pick what the client should see, check the preview, then export or save it as a template for schedules.', 'helix' ) }
				badge={ <EarlyAccessTag /> }
				actions={
					<Stack direction="row" gap={ 2 }>
						<Button
							variant="secondary"
							icon="download"
							loading={ exporting === 'md' }
							disabled={ !! exporting || ! cfg.sections.length }
							onClick={ () => doExport( 'md' ) }
						>
							Markdown
						</Button>
						<Button
							variant="secondary"
							icon="download"
							loading={ exporting === 'html' }
							disabled={ !! exporting || ! cfg.sections.length }
							onClick={ () => doExport( 'html' ) }
						>
							HTML
						</Button>
						<Button
							variant="primary"
							icon="download"
							loading={ exporting === 'pdf' }
							disabled={ !! exporting || ! cfg.sections.length }
							onClick={ () => doExport( 'pdf' ) }
						>
							{ __( 'Export PDF', 'helix' ) }
						</Button>
					</Stack>
				}
			/>

			<div className="hlx-f-agency__builder">
				<Card className="hlx-f-agency__config">
					<CardHeader title={ __( 'Report setup', 'helix' ) } level={ 2 } />
					{ sections.error ? <ErrorState error={ sections.error } onRetry={ sections.refetch } /> : null }
					<div className="hlx-f-agency__fields">
						<Stack direction="row" gap={ 2 } align="end">
							<Select
								label={ __( 'Template', 'helix' ) }
								value={ String( cfg.template_id || '' ) }
								options={ [
									{ value: '', label: tplList.length ? __( 'Unsaved report', 'helix' ) : __( 'No saved templates', 'helix' ) },
									...tplList.map( ( t ) => ( { value: String( t.id ), label: t.name } ) ),
								] }
								onChange={ loadTemplate }
							/>
							<Menu
								label={ __( 'Template actions', 'helix' ) }
								trigger={ <IconButton icon="more" label={ __( 'Template actions', 'helix' ) } variant="ghost" /> }
								items={ [
									{
										id: 'save',
										label: current ? __( 'Update template', 'helix' ) : __( 'Save as template…', 'helix' ),
										icon: 'bookmark',
										onSelect: () => {
											setTplName( current ? current.name : cfg.title || __( 'Monthly client report', 'helix' ) );
											setSaveOpen( true );
										},
									},
									{
										id: 'reset',
										label: __( 'Reset to defaults', 'helix' ),
										icon: 'rotate-ccw',
										onSelect: () => setCfg( DEFAULT ),
									},
									{ separator: true },
									{
										id: 'delete',
										label: __( 'Delete template', 'helix' ),
										icon: 'trash',
										danger: true,
										disabled: ! current,
										onSelect: removeTemplate,
									},
								] }
							/>
						</Stack>
						<Input
							label={ __( 'Title', 'helix' ) }
							value={ cfg.title }
							maxLength={ 150 }
							placeholder={ __( 'Website care report', 'helix' ) }
							onChange={ ( v ) => set( { title: v } ) }
						/>
						<div className="hlx-field">
							<span className="hlx-field__label" id="hlx-agency-period">{ __( 'Period', 'helix' ) }</span>
							{ sectionsReady ? (
								<Select
									label={ __( 'Period', 'helix' ) }
									hideLabel
									value={ cfg.period }
									options={ periods }
									onChange={ ( v ) => set( { period: v } ) }
								/>
							) : (
								<Skeleton height={ 32 } />
							) }
						</div>
						{ cfg.period === 'custom' ? (
							<Stack direction="row" gap={ 2 }>
								<Input label={ __( 'From', 'helix' ) } type="date" value={ cfg.start } onChange={ ( v ) => set( { start: v } ) } />
								<Input label={ __( 'To', 'helix' ) } type="date" value={ cfg.end } onChange={ ( v ) => set( { end: v } ) } />
							</Stack>
						) : null }
						<fieldset className="hlx-f-agency__sections">
							<legend className="hlx-field__label">
								{ __( 'Sections', 'helix' ) }{ ' ' }
								<span className="hlx-f-agency__count">
									{ sprintf( /* translators: 1: selected, 2: total */ __( '%1$d of %2$d', 'helix' ), cfg.sections.length, all.length ) }
								</span>
							</legend>
							{ ! sectionsReady && ! sections.error ? <Skeleton lines={ 6 } /> : null }
							{ all.map( ( s ) => (
								<Checkbox
									key={ s.id }
									label={ s.title }
									help={ s.description }
									checked={ cfg.sections.indexOf( s.id ) !== -1 }
									onChange={ ( v ) => toggle( s.id, v ) }
								/>
							) ) }
						</fieldset>
						{ cfg.sections.indexOf( 'summary' ) !== -1 ? (
							<Textarea
								label={ __( 'Client summary', 'helix' ) }
								rows={ 4 }
								value={ cfg.summary }
								maxLength={ 3000 }
								help={ __( 'Optional. Leave empty and Helix writes a factual summary from the numbers. Blank lines start new paragraphs.', 'helix' ) }
								onChange={ ( v ) => set( { summary: v } ) }
							/>
						) : null }
						<SegmentedControl
							label={ __( 'Issues per list', 'helix' ) }
							value={ String( cfg.issue_limit ) }
							onChange={ ( v ) => set( { issue_limit: parseInt( v, 10 ) } ) }
							options={ [
								{ value: '5', label: '5' },
								{ value: '8', label: '8' },
								{ value: '15', label: '15' },
								{ value: '25', label: '25' },
							] }
						/>
					</div>
				</Card>

				<Card className="hlx-f-agency__preview" pad={ false }>
					<div className="hlx-f-agency__preview-bar">
						<span className="hlx-f-agency__preview-title">
							{ __( 'Preview', 'helix' ) }
							{ preview && preview.report ? (
								<span className="hlx-f-agency__hint"> · { preview.report.meta.period_label }</span>
							) : null }
						</span>
						<Stack direction="row" gap={ 2 } align="center">
							{ previewing ? <span className="hlx-f-agency__hint" aria-live="polite">{ __( 'Updating…', 'helix' ) }</span> : null }
							<IconButton icon="refresh" label={ __( 'Refresh preview', 'helix' ) } size="sm" variant="ghost" onClick={ () => runPreview( cfg ) } />
						</Stack>
					</div>
					{ previewError ? (
						<ErrorState error={ previewError } onRetry={ () => runPreview( cfg ) } />
					) : null }
					{ ! cfg.sections.length ? (
						<EmptyState
							compact
							title={ __( 'No sections selected', 'helix' ) }
							description={ __( 'Turn on at least one section to see the report.', 'helix' ) }
							action={ <Button variant="secondary" onClick={ () => set( { sections: DEFAULT.sections } ) }>{ __( 'Use all sections', 'helix' ) }</Button> }
						/>
					) : null }
					{ cfg.sections.length && ! preview && ! previewError ? (
						<div className="hlx-f-agency__preview-skeleton" aria-busy="true">
							<Skeleton width="40%" height={ 22 } />
							<Skeleton width="60%" />
							<SkeletonCard lines={ 3 } />
							<SkeletonCard lines={ 5 } />
						</div>
					) : null }
					{ cfg.sections.length && preview && ! previewError ? (
						<iframe
							className={ 'hlx-f-agency__frame' + ( previewing ? ' is-stale' : '' ) }
							title={ __( 'Report preview', 'helix' ) }
							sandbox=""
							srcDoc={ preview.html }
						/>
					) : null }
				</Card>
			</div>

			<History refreshKey={ historyKey } />

			<Modal
				open={ saveOpen }
				onClose={ () => setSaveOpen( false ) }
				title={ current ? __( 'Update template', 'helix' ) : __( 'Save as template', 'helix' ) }
				description={ __( 'Templates keep the title, period, sections, summary and list length. Schedules use them.', 'helix' ) }
				size="sm"
				footer={
					<Stack direction="row" gap={ 2 } justify="end">
						{ current ? (
							<Button variant="ghost" disabled={ savingTpl || ! tplName.trim() } onClick={ () => saveTemplate( true ) }>
								{ __( 'Save as new', 'helix' ) }
							</Button>
						) : null }
						<Button variant="primary" loading={ savingTpl } disabled={ ! tplName.trim() } onClick={ () => saveTemplate( false ) }>
							{ __( 'Save', 'helix' ) }
						</Button>
					</Stack>
				}
			>
				<form
					onSubmit={ ( e ) => {
						e.preventDefault();
						if ( tplName.trim() ) {
							saveTemplate( false );
						}
					} }
				>
					<Input label={ __( 'Template name', 'helix' ) } value={ tplName } maxLength={ 120 } onChange={ setTplName } autoFocus />
					<p className="hlx-f-agency__hint">
						{ __( 'Press', 'helix' ) } <Kbd keys="enter" /> { __( 'to save.', 'helix' ) }
					</p>
				</form>
			</Modal>
		</div>
	);
}
