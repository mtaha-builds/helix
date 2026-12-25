/**
 * Content settings: scope, thresholds and the optional weekly scan. Saved through the
 * platform route POST /features/content-intel.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Input,
	Checkbox,
	Switch,
	Skeleton,
	ErrorState,
	Stack,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';

const NUMBERS = [
	{
		key: 'thin_words_post',
		label: __( 'Thin content: posts under', 'helix' ),
		suffix: __( 'words', 'helix' ),
		min: 0,
		max: 5000,
	},
	{
		key: 'thin_words_page',
		label: __( 'Thin content: pages and other types under', 'helix' ),
		suffix: __( 'words', 'helix' ),
		min: 0,
		max: 5000,
	},
	{
		key: 'readability_min',
		label: __( 'Flag reading ease below', 'helix' ),
		suffix: __( 'of 100', 'helix' ),
		min: 0,
		max: 100,
	},
	{
		key: 'stale_months',
		label: __( 'Possibly out of date after', 'helix' ),
		suffix: __( 'months', 'helix' ),
		min: 1,
		max: 120,
	},
];

export default function ContentSettings( { onSaved } ) {
	const shell = useShell();
	const summary = useApi( () => request( '/content/summary' ), [] );
	const [ draft, setDraft ] = useState( null );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		if ( summary.data && ! draft ) {
			const s = summary.data.settings;
			setDraft( {
				thin_words_post: String( s.thin_words_post ),
				thin_words_page: String( s.thin_words_page ),
				readability_min: String( s.readability_min ),
				stale_months: String( s.stale_months ),
				auto_scan: s.auto_scan === 'weekly',
				post_types: s.post_types || [],
				featured_types: s.featured_types || [],
			} );
		}
	}, [ summary.data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( summary.error && ! summary.data ) {
		return (
			<ErrorState
				compact
				error={ summary.error }
				onRetry={ summary.refetch }
			/>
		);
	}
	if ( ! draft ) {
		return <Skeleton lines={ 6 } />;
	}
	const available = summary.data.available || [];
	// Empty list = the default scope (types with an editor).
	const scoped = draft.post_types.length
		? draft.post_types
		: available.filter( ( t ) => t.editor ).map( ( t ) => t.type );
	const toggle = ( key, list, type ) => ( on ) =>
		setDraft( {
			...draft,
			[ key ]: on
				? Array.from( new Set( [ ...list, type ] ) )
				: list.filter( ( x ) => x !== type ),
		} );

	const invalid = NUMBERS.some( ( n ) => {
		const v = parseInt( draft[ n.key ], 10 );
		return isNaN( v ) || v < n.min || v > n.max;
	} );

	const save = () => {
		setSaving( true );
		const settings = {
			thin_words_post: parseInt( draft.thin_words_post, 10 ),
			thin_words_page: parseInt( draft.thin_words_page, 10 ),
			readability_min: parseInt( draft.readability_min, 10 ),
			stale_months: parseInt( draft.stale_months, 10 ),
			auto_scan: draft.auto_scan ? 'weekly' : 'off',
			post_types: scoped,
			featured_types: draft.featured_types,
		};
		request( '/features/content-intel', {
			method: 'POST',
			data: { settings },
		} )
			.then( () => {
				shell.toast.success(
					__(
						'Content settings saved. They apply from the next scan.',
						'helix'
					)
				);
				if ( onSaved ) {
					onSaved();
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSaving( false ) );
	};

	return (
		<div className="hlx-f-content-intel__settings">
			<Stack gap={ 5 }>
				<fieldset className="hlx-f-content-intel__fieldset">
					<legend>{ __( 'Post types to scan', 'helix' ) }</legend>
					{ available.map( ( t ) => (
						<Checkbox
							key={ t.type }
							label={ t.label }
							checked={ scoped.indexOf( t.type ) !== -1 }
							onChange={ toggle( 'post_types', scoped, t.type ) }
						/>
					) ) }
					{ available.some( ( t ) => ! t.editor ) ? (
						<p className="hlx-f-content-intel__fine">
							{ sprintf(
								/* translators: %s: list of post types */
								__(
									'%s have no editor: their content usually lives in custom fields, so text checks may find little.',
									'helix'
								),
								available
									.filter( ( t ) => ! t.editor )
									.map( ( t ) => t.label )
									.join( ', ' )
							) }
						</p>
					) : null }
				</fieldset>
				<fieldset className="hlx-f-content-intel__fieldset">
					<legend>
						{ __( 'Expect a featured image on', 'helix' ) }
					</legend>
					{ available.map( ( t ) => (
						<Checkbox
							key={ t.type }
							label={ t.label }
							checked={
								draft.featured_types.indexOf( t.type ) !== -1
							}
							onChange={ toggle(
								'featured_types',
								draft.featured_types,
								t.type
							) }
						/>
					) ) }
				</fieldset>
				{ NUMBERS.map( ( n ) => {
					const v = parseInt( draft[ n.key ], 10 );
					const bad = isNaN( v ) || v < n.min || v > n.max;
					return (
						<Input
							key={ n.key }
							type="number"
							label={ n.label }
							value={ draft[ n.key ] }
							suffix={ n.suffix }
							error={
								bad
									? __( 'Enter a number in range.', 'helix' )
									: undefined
							}
							onChange={ ( val ) =>
								setDraft( { ...draft, [ n.key ]: val } )
							}
						/>
					);
				} ) }
				<Switch
					label={ __( 'Scan content weekly', 'helix' ) }
					help={ __(
						'Runs in small background batches through WP-Cron. Off by default.',
						'helix'
					) }
					checked={ draft.auto_scan }
					onChange={ ( on ) =>
						setDraft( { ...draft, auto_scan: on } )
					}
				/>
				<div>
					<Button
						variant="primary"
						onClick={ save }
						loading={ saving }
						disabled={ saving || invalid }
					>
						{ __( 'Save settings', 'helix' ) }
					</Button>
				</div>
			</Stack>
		</div>
	);
}
