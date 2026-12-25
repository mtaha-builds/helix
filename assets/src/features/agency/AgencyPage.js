/**
 * /agency — white-label, client mode and an overview of the agency kit.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	Input,
	Switch,
	Checkbox,
	Callout,
	Grid,
	Stack,
	Badge,
	EarlyAccessTag,
	ErrorState,
	SkeletonCard,
	StatCard,
	Modal,
	EmptyState,
	CodeBlock,
	RelativeTime,
	Icon,
} from '../../components';
import { useApi, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { agency } from './api';
import { contrast } from './parts';

const DARK = '#141518';

function LogoPicker( { open, onClose, onPick } ) {
	const [ search, setSearch ] = useState( '' );
	const { data, loading, error, refetch } = useApi(
		() => ( open ? agency.logos( { search } ) : Promise.resolve( null ) ),
		[ open, search ]
	);
	const items = ( data && data.items ) || [];
	return (
		<Modal
			open={ open }
			onClose={ onClose }
			title={ __( 'Choose a logo', 'helix' ) }
			description={ __( 'Images from the media library. Upload new files in Media › Add New.', 'helix' ) }
			size="lg"
		>
			<div className="hlx-f-agency__logo-search">
				<Input
					label={ __( 'Search images', 'helix' ) }
					hideLabel
					placeholder={ __( 'Search images', 'helix' ) }
					value={ search }
					onChange={ setSearch }
				/>
			</div>
			{ error ? <ErrorState error={ error } onRetry={ refetch } /> : null }
			{ loading && ! items.length ? (
				<div className="hlx-f-agency__logos" aria-busy="true">
					{ [ 0, 1, 2, 3, 4, 5, 6, 7 ].map( ( i ) => (
						<span key={ i } className="hlx-f-agency__logo is-skeleton" />
					) ) }
				</div>
			) : null }
			{ ! loading && ! error && ! items.length ? (
				<EmptyState
					compact
					title={ __( 'No images found', 'helix' ) }
					description={ __( 'Upload your logo to the media library, then come back here.', 'helix' ) }
					action={
						<Button href={ ( window.helixData || {} ).adminUrl + 'media-new.php' } variant="secondary">
							{ __( 'Upload media', 'helix' ) }
						</Button>
					}
				/>
			) : null }
			{ items.length ? (
				<ul className="hlx-f-agency__logos">
					{ items.map( ( it ) => (
						<li key={ it.id }>
							<button
								type="button"
								className="hlx-f-agency__logo"
								onClick={ () => onPick( it ) }
								aria-label={ sprintf( /* translators: %s: image title */ __( 'Use %s', 'helix' ), it.title || it.id ) }
							>
								<img src={ it.thumb } alt="" loading="lazy" />
							</button>
						</li>
					) ) }
				</ul>
			) : null }
		</Modal>
	);
}

function ContrastMeter( { accent } ) {
	const light = contrast( accent, '#ffffff' );
	const dark = contrast( accent, DARK );
	if ( light === null ) {
		return (
			<p className="hlx-f-agency__hint">
				{ __( 'Leave empty to keep the default Helix teal.', 'helix' ) }
			</p>
		);
	}
	const ok = light >= 4.5;
	return (
		<div className="hlx-f-agency__contrast" aria-live="polite">
			<div className="hlx-f-agency__swatches">
				<span className="hlx-f-agency__swatch is-light">
					<span className="hlx-f-agency__chip" style={ { background: accent } }>
						{ __( 'Button', 'helix' ) }
					</span>
					<span style={ { color: accent } }>{ __( 'Link text', 'helix' ) }</span>
				</span>
				<span className="hlx-f-agency__swatch is-dark">
					<span className="hlx-f-agency__chip" style={ { background: accent } }>
						{ __( 'Button', 'helix' ) }
					</span>
					<span style={ { color: accent } }>{ __( 'Link text', 'helix' ) }</span>
				</span>
			</div>
			<Stack direction="row" gap={ 2 } wrap>
				<Badge tone={ ok ? 'success' : 'danger' } icon={ ok ? 'check' : 'alert-triangle' }>
					{ sprintf( /* translators: %s: ratio */ __( 'On white %s:1', 'helix' ), light.toFixed( 2 ) ) }
				</Badge>
				<Badge tone={ dark >= 3 ? 'neutral' : 'warning' } icon={ dark >= 3 ? 'moon' : 'alert-triangle' }>
					{ sprintf( /* translators: %s: ratio */ __( 'On dark %s:1', 'helix' ), dark.toFixed( 2 ) ) }
				</Badge>
			</Stack>
			{ ! ok ? (
				<p className="hlx-f-agency__error" role="alert">
					{ __( 'Needs 4.5:1 against white to pass WCAG AA. Pick a darker shade.', 'helix' ) }
				</p>
			) : null }
			{ ok && dark < 3 ? (
				<p className="hlx-f-agency__hint">
					{ __( 'Dark mode keeps its own lighter accent for text, so this only affects buttons there.', 'helix' ) }
				</p>
			) : null }
		</div>
	);
}

export default function AgencyPage() {
	const shell = useShell();
	const settings = useApi( () => agency.settings(), [] );
	const overview = useApi( () => agency.overview(), [] );
	const [ form, setForm ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ fieldError, setFieldError ] = useState( null );
	const [ picker, setPicker ] = useState( false );
	const [ logoUrl, setLogoUrl ] = useState( '' );

	useEffect( () => {
		shell.setPageTitle( __( 'White-label', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if ( settings.data && settings.data.settings ) {
			setForm( settings.data.settings );
			setLogoUrl( settings.data.derived.logo_url || '' );
		}
	}, [ settings.data ] );

	const dirty = useMemo( () => {
		if ( ! form || ! settings.data ) {
			return false;
		}
		return JSON.stringify( form ) !== JSON.stringify( settings.data.settings );
	}, [ form, settings.data ] );

	const set = ( patch ) => setForm( ( f ) => ( { ...f, ...patch } ) );
	const derived = ( settings.data && settings.data.derived ) || {};
	const accentOk =
		! form || ! form.brand_accent || ( contrast( form.brand_accent, '#ffffff' ) || 0 ) >= 4.5;

	const save = () => {
		setSaving( true );
		setFieldError( null );
		agency
			.saveSettings( form )
			.then( ( res ) => {
				settings.setData( res );
				shell.toast.success(
					__( 'White-label saved. Reload to see the new brand in the sidebar.', 'helix' )
				);
			} )
			.catch( ( e ) => {
				setFieldError( errorMessage( e ) );
				shell.toast.error( errorMessage( e, __( 'Could not save.', 'helix' ) ) );
			} )
			.finally( () => setSaving( false ) );
	};

	const ov = overview.data || {};

	return (
		<div className="hlx-f-agency">
			<PageHeader
				title={ __( 'White-label', 'helix' ) }
				description={ __( 'Your brand on reports and in this dashboard, plus a simple health view for clients.', 'helix' ) }
				badge={ <EarlyAccessTag /> }
				actions={
					<Button variant="secondary" icon="file-text" to="/reports-builder">
						{ __( 'Build a report', 'helix' ) }
					</Button>
				}
			/>

			<Grid min={ 220 } gap={ 3 }>
				<StatCard
					label={ __( 'Channels on', 'helix' ) }
					value={ ov.channels ? ov.channels.enabled : '–' }
					suffix={ ov.channels ? '/ ' + ov.channels.total : '' }
					icon="webhook"
					to="/integrations"
					loading={ overview.loading && ! overview.data }
				/>
				<StatCard
					label={ __( 'Schedules on', 'helix' ) }
					value={ ov.schedules ? ov.schedules.enabled : '–' }
					suffix={ ov.schedules ? '/ ' + ov.schedules.total : '' }
					icon="calendar"
					hint={
						ov.schedules && ov.schedules.next ? (
							<span>
								{ __( 'Next', 'helix' ) } <RelativeTime date={ ov.schedules.next.next_run_at } />
							</span>
						) : undefined
					}
					to="/schedules"
					loading={ overview.loading && ! overview.data }
				/>
				<StatCard
					label={ __( 'Saved templates', 'helix' ) }
					value={ ov.templates !== undefined ? ov.templates : '–' }
					icon="layers"
					to="/reports-builder"
					loading={ overview.loading && ! overview.data }
				/>
				<StatCard
					label={ __( 'Reports generated', 'helix' ) }
					value={ ov.reports ? ov.reports.total : '–' }
					icon="file-text"
					to="/reports-builder"
					loading={ overview.loading && ! overview.data }
				/>
			</Grid>
			{ overview.error ? <ErrorState error={ overview.error } onRetry={ overview.refetch } /> : null }

			{ settings.error ? <ErrorState error={ settings.error } onRetry={ settings.refetch } /> : null }
			{ ! form && ! settings.error ? <SkeletonCard lines={ 6 } /> : null }

			{ form ? (
				<div className="hlx-f-agency__cols">
					<Card>
						<CardHeader
							title={ __( 'Brand', 'helix' ) }
							subtitle={ __( 'Applied to client reports, and to this dashboard if you choose.', 'helix' ) }
							actions={
								<Switch
									label={ __( 'Use my brand', 'helix' ) }
									checked={ !! form.brand_enabled }
									onChange={ ( v ) => set( { brand_enabled: v } ) }
								/>
							}
						/>
						<fieldset className="hlx-f-agency__fields" disabled={ ! form.brand_enabled }>
							<legend className="screen-reader-text">{ __( 'Brand details', 'helix' ) }</legend>
							<Input
								label={ __( 'Brand name', 'helix' ) }
								value={ form.brand_name }
								maxLength={ 60 }
								placeholder={ __( 'e.g. Northwind Studio', 'helix' ) }
								onChange={ ( v ) => set( { brand_name: v } ) }
							/>
							<Input
								label={ __( 'Brand link', 'helix' ) }
								type="url"
								value={ form.brand_url }
								placeholder="https://"
								help={ __( 'Shown to clients as "Contact …".', 'helix' ) }
								onChange={ ( v ) => set( { brand_url: v } ) }
							/>
							<div className="hlx-field">
								<span className="hlx-field__label">{ __( 'Logo', 'helix' ) }</span>
								<Stack direction="row" gap={ 3 } align="center">
									<span className="hlx-f-agency__logo-preview">
										{ logoUrl ? (
											<img src={ logoUrl } alt={ __( 'Current logo', 'helix' ) } />
										) : (
											<Icon name="image" />
										) }
									</span>
									<Button size="sm" variant="secondary" onClick={ () => setPicker( true ) }>
										{ logoUrl ? __( 'Change', 'helix' ) : __( 'Choose image', 'helix' ) }
									</Button>
									{ logoUrl ? (
										<Button
											size="sm"
											variant="ghost"
											onClick={ () => {
												set( { brand_logo_id: 0 } );
												setLogoUrl( '' );
											} }
										>
											{ __( 'Remove', 'helix' ) }
										</Button>
									) : null }
								</Stack>
							</div>
							<Input
								label={ __( 'Accent colour', 'helix' ) }
								value={ form.brand_accent }
								placeholder="#0f5e5a"
								maxLength={ 7 }
								error={ ! accentOk ? __( 'Contrast too low', 'helix' ) : undefined }
								prefix={
									<input
										type="color"
										className="hlx-f-agency__color"
										aria-label={ __( 'Pick accent colour', 'helix' ) }
										value={ /^#[0-9a-f]{6}$/i.test( form.brand_accent ) ? form.brand_accent : '#0f5e5a' }
										onChange={ ( e ) => set( { brand_accent: e.target.value } ) }
									/>
								}
								onChange={ ( v ) => set( { brand_accent: v.trim() } ) }
							/>
							<ContrastMeter accent={ form.brand_accent } />
							<Input
								label={ __( 'Report footer', 'helix' ) }
								value={ form.report_footer }
								maxLength={ 200 }
								placeholder={ __( 'e.g. Questions? hello@northwind.studio', 'helix' ) }
								onChange={ ( v ) => set( { report_footer: v } ) }
							/>
							<Checkbox
								label={ __( 'Hide Helix branding in reports', 'helix' ) }
								help={ __( 'Removes "Generated with Helix" from PDF, HTML and Markdown exports.', 'helix' ) }
								checked={ !! form.hide_branding_reports }
								onChange={ ( v ) => set( { hide_branding_reports: v } ) }
							/>
							<Checkbox
								label={ __( 'Use my brand name in this dashboard', 'helix' ) }
								help={ __( 'Renames the menu and app title for everyone who can manage Helix.', 'helix' ) }
								checked={ !! form.hide_branding_ui }
								onChange={ ( v ) => set( { hide_branding_ui: v } ) }
							/>
						</fieldset>
					</Card>

					<Card>
						<CardHeader
							title={ __( 'Client mode', 'helix' ) }
							subtitle={ __( 'A read-only health summary for people who should not see issue details.', 'helix' ) }
							actions={
								<Switch
									label={ __( 'Turn on', 'helix' ) }
									checked={ !! form.client_mode }
									onChange={ ( v ) => set( { client_mode: v } ) }
								/>
							}
						/>
						<fieldset className="hlx-f-agency__fields" disabled={ ! form.client_mode }>
							<legend className="hlx-field__label">{ __( 'Roles that see it', 'helix' ) }</legend>
							{ ( derived.roles || [] ).map( ( r ) => (
								<Checkbox
									key={ r.value }
									label={ r.label }
									checked={ ( form.client_roles || [] ).indexOf( r.value ) !== -1 }
									onChange={ ( v ) =>
										set( {
											client_roles: v
												? [ ...( form.client_roles || [] ), r.value ]
												: ( form.client_roles || [] ).filter( ( x ) => x !== r.value ),
										} )
									}
								/>
							) ) }
						</fieldset>
						<Callout tone="neutral" icon="info">
							{ __( 'Chosen roles get a "Site health" dashboard widget and menu page with the score, open issue counts by severity and fixes in the last 30 days. No file paths, evidence or settings are shown. Administrators always see the full Helix app.', 'helix' ) }
						</Callout>
					</Card>
				</div>
			) : null }

			{ form ? (
				<div className="hlx-f-agency__savebar" role="region" aria-label={ __( 'Save changes', 'helix' ) }>
					<span className="hlx-f-agency__hint">
						{ dirty ? __( 'You have unsaved changes.', 'helix' ) : __( 'All changes saved.', 'helix' ) }
						{ fieldError ? <span className="hlx-f-agency__error"> { fieldError }</span> : null }
					</span>
					<Stack direction="row" gap={ 2 }>
						<Button
							variant="ghost"
							disabled={ ! dirty || saving }
							onClick={ () => {
								setForm( settings.data.settings );
								setLogoUrl( derived.logo_url || '' );
								setFieldError( null );
							} }
						>
							{ __( 'Discard', 'helix' ) }
						</Button>
						<Button variant="primary" loading={ saving } disabled={ ! dirty || ! accentOk } onClick={ save }>
							{ __( 'Save changes', 'helix' ) }
						</Button>
					</Stack>
				</div>
			) : null }

			<Card>
				<CardHeader
					title={ __( 'WP-CLI', 'helix' ) }
					subtitle={ __( 'Run Helix from the command line or a CI job. Available wherever WP-CLI is installed (WordPress.com Business plans include SSH and WP-CLI).', 'helix' ) }
					icon="terminal"
				/>
				{ ov.cli ? (
					<CodeBlock
						language="bash"
						label={ __( 'Commands', 'helix' ) }
						code={ ov.cli.commands.map( ( c ) => '# ' + c.description + '\n' + c.command ).join( '\n\n' ) }
					/>
				) : (
					<SkeletonCard lines={ 4 } />
				) }
			</Card>

			<LogoPicker
				open={ picker }
				onClose={ () => setPicker( false ) }
				onPick={ ( it ) => {
					set( { brand_logo_id: it.id } );
					setLogoUrl( it.url || it.thumb );
					setPicker( false );
				} }
			/>
		</div>
	);
}
