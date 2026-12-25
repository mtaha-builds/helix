/**
 * Redirect rule form, used for new rules, edits and "Create redirect" from the 404 log.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Input, Select, Toggle, Button, Stack, Callout } from '../../components';
import { request, errorMessage } from '../../app';
import { CODE_LABELS, QUERY_LABELS } from './util';

export default function RuleForm( { initial = {}, fromPath = '', fromId = 0, onSaved, onCancel } ) {
	const [ rule, setRule ] = useState( {
		source: fromPath || initial.source || '',
		target: initial.target || '',
		status_code: initial.status_code || 301,
		match_type: initial.match_type || 'exact',
		query_mode: initial.query_mode || 'ignore',
		enabled: initial.enabled !== undefined ? initial.enabled : true,
		note: initial.note || '',
	} );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const set = ( k ) => ( v ) => setRule( { ...rule, [ k ]: v } );
	const gone = rule.status_code === 410 || rule.status_code === 451;

	const save = ( e ) => {
		e.preventDefault();
		setBusy( true );
		setError( null );
		const path = fromId ? '/seo-suite/404/' + fromId + '/redirect' : initial.id ? '/seo-suite/redirects/' + initial.id : '/seo-suite/redirects';
		request( path, { method: 'POST', data: { ...rule, status_code: Number( rule.status_code ) } } )
			.then( onSaved )
			.catch( ( err ) => setError( errorMessage( err ) ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<form className="hlx-f-seo-suite__rule" onSubmit={ save } noValidate>
			{ error ? <Callout tone="danger" title={ __( 'Not saved', 'helix' ) }>{ error }</Callout> : null }
			<Select
				label={ __( 'Match', 'helix' ) }
				value={ rule.match_type }
				onChange={ set( 'match_type' ) }
				options={ [ { value: 'exact', label: __( 'Exact address', 'helix' ) }, { value: 'regex', label: __( 'Regular expression', 'helix' ) } ] }
			/>
			<Input
				label={ __( 'Old address', 'helix' ) }
				value={ rule.source }
				onChange={ set( 'source' ) }
				required
				help={ rule.match_type === 'regex' ? __( 'Matched against the path, case-insensitive. Anchor it, for example ^/blog/(\\d+)/(.*)$ — use $1, $2 in the target.', 'helix' ) : __( 'A path on this site such as /old-page/ (a full URL also works). Trailing slash and letter case do not matter.', 'helix' ) }
			/>
			<Select label={ __( 'Type', 'helix' ) } value={ String( rule.status_code ) } onChange={ ( v ) => set( 'status_code' )( Number( v ) ) } options={ Object.keys( CODE_LABELS ).map( ( k ) => ( { value: k, label: CODE_LABELS[ k ] } ) ) } help={ gone ? __( 'Visitors see a short "removed" page with this status. No target needed.', 'helix' ) : __( 'Use 301 for pages that moved for good; 302/307 for temporary moves.', 'helix' ) } />
			{ ! gone ? <Input label={ __( 'New address', 'helix' ) } value={ rule.target } onChange={ set( 'target' ) } required help={ __( 'A path on this site (/new-page/) or a full URL to another site.', 'helix' ) } /> : null }
			<Select label={ __( 'Query string', 'helix' ) } value={ rule.query_mode } onChange={ set( 'query_mode' ) } options={ Object.keys( QUERY_LABELS ).map( ( k ) => ( { value: k, label: QUERY_LABELS[ k ] } ) ) } />
			<Input label={ __( 'Note (optional)', 'helix' ) } value={ rule.note } onChange={ set( 'note' ) } />
			<Toggle label={ __( 'Rule enabled', 'helix' ) } checked={ !! rule.enabled } onChange={ set( 'enabled' ) } />
			<Stack direction="row" gap={ 2 } justify="flex-end">
				{ onCancel ? <Button variant="ghost" onClick={ onCancel }>{ __( 'Cancel', 'helix' ) }</Button> : null }
				<Button variant="primary" type="submit" loading={ busy } disabled={ busy || ! rule.source || ( ! gone && ! rule.target ) }>{ initial.id ? __( 'Save redirect', 'helix' ) : __( 'Add redirect', 'helix' ) }</Button>
			</Stack>
		</form>
	);
}
