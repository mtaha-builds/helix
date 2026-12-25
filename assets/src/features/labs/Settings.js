/**
 * Settings forms for speed tests and visual check (rendered in a drawer).
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Callout, Input, Select, Stack, Switch, Textarea } from '../../components';
import { errorMessage } from '../../app';
import { api } from './visualApi';
import { parseUrlList } from './labels';

export function PsiSettings( { summary, onSaved, toast } ) {
	const p = summary.psi;
	const [ enabled, setEnabled ] = useState( p.enabled );
	const [ urls, setUrls ] = useState( ( p.urls || [] ).join( '\n' ) );
	const [ strategy, setStrategy ] = useState( p.strategy );
	const [ weekly, setWeekly ] = useState( p.weekly );
	const [ key, setKey ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );

	const save = ( extra = {} ) => {
		setSaving( true );
		setError( '' );
		const data = { psi_enabled: enabled, psi_urls: parseUrlList( urls ), psi_strategy: strategy, psi_weekly: weekly, ...extra };
		if ( key.trim() ) {
			data.psi_api_key = key.trim();
		}
		return api
			.saveSettings( data )
			.then( ( next ) => {
				setKey( '' );
				toast.success( __( 'Speed test settings saved', 'helix' ) );
				onSaved( next );
			} )
			.catch( ( e ) => setError( errorMessage( e ) ) )
			.finally( () => setSaving( false ) );
	};

	return (
		<Stack gap={ 5 } className="hlx-f-labs__form">
			<Switch
				label={ __( 'Run speed tests with Google PageSpeed Insights', 'helix' ) }
				checked={ enabled }
				onChange={ setEnabled }
				help={ __( 'When on, Helix sends the address of each page you test to Google, and Google loads the page from its own servers. No other site data is sent. Off by default.', 'helix' ) }
			/>
			{ ! p.external_global ? (
				<Callout tone="warning" title={ __( 'External checks are off', 'helix' ) }>
					{ __( 'Helix will not contact Google until "External checks" is turned on in Helix settings.', 'helix' ) }
				</Callout>
			) : null }
			<Textarea
				label={ __( 'Pages to test', 'helix' ) }
				value={ urls }
				onChange={ setUrls }
				rows={ 5 }
				mono
				help={ __( 'One address or path per line, up to 10, on this site only. Leave empty to test the home page.', 'helix' ) }
			/>
			<Select
				label={ __( 'Devices', 'helix' ) }
				value={ strategy }
				onChange={ setStrategy }
				options={ [
					{ value: 'both', label: __( 'Mobile and desktop', 'helix' ) },
					{ value: 'mobile', label: __( 'Mobile only', 'helix' ) },
					{ value: 'desktop', label: __( 'Desktop only', 'helix' ) },
				] }
			/>
			<Switch
				label={ __( 'Test these pages every week', 'helix' ) }
				checked={ weekly }
				onChange={ setWeekly }
				disabled={ ! enabled }
				help={ __( 'Runs in the background with WP-Cron. Each page takes about 20 to 40 seconds on Google’s side.', 'helix' ) }
			/>
			<Input
				label={ __( 'Your Google API key (optional)', 'helix' ) }
				type="password"
				value={ key }
				onChange={ setKey }
				help={
					p.has_key
						? __( 'A key is saved (encrypted). Type a new one to replace it.', 'helix' ) + ' ' + ( p.key_hint || '' )
						: __( 'Without a key Google allows a small number of tests. A free key from Google Cloud raises the limit. It is stored encrypted and never shown again.', 'helix' )
				}
			/>
			{ error ? <Callout tone="danger">{ error }</Callout> : null }
			<Stack direction="row" gap={ 2 } wrap>
				<Button variant="primary" loading={ saving } onClick={ () => save() }>
					{ __( 'Save', 'helix' ) }
				</Button>
				{ p.has_key ? (
					<Button variant="ghost" disabled={ saving } onClick={ () => save( { psi_clear_key: true } ) }>
						{ __( 'Remove saved key', 'helix' ) }
					</Button>
				) : null }
			</Stack>
		</Stack>
	);
}

export function VisualSettings( { summary, onSaved, toast } ) {
	const v = summary.visual;
	const [ urls, setUrls ] = useState( ( v.urls || [] ).join( '\n' ) );
	const [ widths, setWidths ] = useState( v.widths );
	const [ threshold, setThreshold ] = useState( String( v.threshold ) );
	const [ alert, setAlert ] = useState( String( v.alert_percent ) );
	const [ maxHeight, setMaxHeight ] = useState( String( v.max_height ) );
	const [ keep, setKeep ] = useState( String( v.keep ) );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );

	const save = () => {
		setSaving( true );
		setError( '' );
		api.saveSettings( {
			visual_urls: parseUrlList( urls ),
			visual_widths: widths,
			visual_threshold: Math.min( 0.5, Math.max( 0.02, parseFloat( threshold ) || 0.1 ) ),
			visual_alert_percent: Math.min( 50, Math.max( 0.1, parseFloat( alert ) || 1 ) ),
			visual_max_height: Math.min( 15000, Math.max( 1000, parseInt( maxHeight, 10 ) || 8000 ) ),
			visual_keep: Math.min( 200, Math.max( 4, parseInt( keep, 10 ) || 30 ) ),
		} )
			.then( ( next ) => {
				toast.success( __( 'Visual check settings saved', 'helix' ) );
				onSaved( next );
			} )
			.catch( ( e ) => setError( errorMessage( e ) ) )
			.finally( () => setSaving( false ) );
	};

	return (
		<Stack gap={ 5 } className="hlx-f-labs__form">
			<Textarea
				label={ __( 'Pages captured around updates', 'helix' ) }
				value={ urls }
				onChange={ setUrls }
				rows={ 5 }
				mono
				help={ __( 'One address or path per line, up to 10. Leave empty to use the home page. Fewer pages make updates faster.', 'helix' ) }
			/>
			<Select
				label={ __( 'Screen widths', 'helix' ) }
				value={ widths }
				onChange={ setWidths }
				options={ [
					{ value: 'both', label: __( 'Desktop (1440 px) and phone (390 px)', 'helix' ) },
					{ value: 'desktop', label: __( 'Desktop only (1440 px)', 'helix' ) },
					{ value: 'mobile', label: __( 'Phone only (390 px)', 'helix' ) },
				] }
			/>
			<Input
				label={ __( 'Colour tolerance', 'helix' ) }
				type="number"
				value={ threshold }
				onChange={ setThreshold }
				help={ __( 'From 0.02 (strict) to 0.5 (loose). 0.1 ignores compression noise but catches real colour changes.', 'helix' ) }
			/>
			<Input
				label={ __( 'Flag a page when this much of it changed', 'helix' ) }
				type="number"
				value={ alert }
				onChange={ setAlert }
				suffix="%"
				help={ __( 'Raise it if carousels or rotating banners keep being flagged.', 'helix' ) }
			/>
			<Input
				label={ __( 'Maximum page height captured', 'helix' ) }
				type="number"
				value={ maxHeight }
				onChange={ setMaxHeight }
				suffix="px"
			/>
			<Input
				label={ __( 'Captures to keep', 'helix' ) }
				type="number"
				value={ keep }
				onChange={ setKeep }
				help={ __( 'Older captures and their images are deleted automatically.', 'helix' ) }
			/>
			{ error ? <Callout tone="danger">{ error }</Callout> : null }
			<div>
				<Button variant="primary" loading={ saving } onClick={ save }>
					{ __( 'Save', 'helix' ) }
				</Button>
			</div>
		</Stack>
	);
}
