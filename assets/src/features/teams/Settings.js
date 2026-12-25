/**
 * Settings section: business details, invoice numbering and defaults.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Card, CardHeader, Button, Input, Textarea, Select, Switch, Callout, SkeletonCard, ErrorState } from '../../components';
import { useApi, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { teams, CURRENCIES } from './api';

const KEYS = [ 'business_name', 'business_email', 'business_address', 'business_tax_id', 'invoice_prefix', 'number_padding', 'default_currency', 'default_tax_rate', 'default_due_days', 'invoice_notes', 'invoice_footer', 'overdue_notices', 'plan_drafts', 'portal_rate_limit', 'unassigned_admin_role' ];

export default function TeamsSettings() {
	const shell = useShell();
	const { data, error, refetch } = useApi( () => teams.settings(), [] );
	const [ f, setF ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		if ( data ) {
			const s = {};
			KEYS.forEach( ( k ) => ( s[ k ] = data.settings[ k ] ) );
			setF( s );
		}
	}, [ data ] );
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	if ( ! f ) {
		return <SkeletonCard lines={ 6 } />;
	}
	const up = ( k ) => ( v ) => setF( { ...f, [ k ]: v } );
	const sample = `${ String( f.invoice_prefix || '' ).replace( '{Y}', String( new Date().getFullYear() ) ).replace( '{m}', String( new Date().getMonth() + 1 ).padStart( 2, '0' ) ) }${ '1'.padStart( Math.max( 1, parseInt( f.number_padding, 10 ) || 1 ), '0' ) }`;
	const save = () => {
		setBusy( true );
		teams
			.saveSettings( f )
			.then( () => { shell.toast.success( __( 'Billing settings saved', 'helix' ) ); refetch(); } )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<div className="hlx-f-teams">
			<Card>
				<CardHeader title={ __( 'Your business', 'helix' ) } subtitle={ __( 'Printed at the top of every invoice and in the client portal.', 'helix' ) } level={ 3 } />
				<div className="hlx-f-teams__form">
					<div className="hlx-f-teams__row2">
						<Input label={ __( 'Business name', 'helix' ) } value={ f.business_name || '' } onChange={ up( 'business_name' ) } help={ __( 'Empty: your white-label name, else the site name.', 'helix' ) } />
						<Input type="email" label={ __( 'Reply-to email', 'helix' ) } value={ f.business_email || '' } onChange={ up( 'business_email' ) } />
					</div>
					<Textarea label={ __( 'Address', 'helix' ) } rows={ 3 } value={ f.business_address || '' } onChange={ up( 'business_address' ) } />
					<Input label={ __( 'Tax ID / VAT number', 'helix' ) } value={ f.business_tax_id || '' } onChange={ up( 'business_tax_id' ) } />
				</div>
			</Card>
			<Card>
				<CardHeader title={ __( 'Invoices', 'helix' ) } level={ 3 } />
				<div className="hlx-f-teams__form">
					<div className="hlx-f-teams__row3">
						<Input label={ __( 'Number prefix', 'helix' ) } value={ f.invoice_prefix || '' } onChange={ up( 'invoice_prefix' ) } help={ __( 'Use {Y} for the year and {m} for the month.', 'helix' ) } />
						<Input label={ __( 'Digits', 'helix' ) } type="number" value={ String( f.number_padding ) } onChange={ up( 'number_padding' ) } help={ sprintf( /* translators: %s: example */ __( 'Next looks like %s', 'helix' ), sample ) } />
						<Select label={ __( 'Default currency', 'helix' ) } value={ f.default_currency } onChange={ up( 'default_currency' ) } options={ Array.from( new Set( [ f.default_currency, ...CURRENCIES ] ) ).map( ( c ) => ( { value: c, label: c } ) ) } />
					</div>
					<div className="hlx-f-teams__row2">
						<Input label={ __( 'Default tax %', 'helix' ) } inputMode="decimal" value={ String( f.default_tax_rate ) } onChange={ up( 'default_tax_rate' ) } />
						<Input label={ __( 'Payment terms (days)', 'helix' ) } type="number" value={ String( f.default_due_days ) } onChange={ up( 'default_due_days' ) } />
					</div>
					<Textarea label={ __( 'Default notes', 'helix' ) } rows={ 3 } value={ f.invoice_notes || '' } onChange={ up( 'invoice_notes' ) } help={ __( 'For example your bank details. Added to new invoices.', 'helix' ) } />
					<Textarea label={ __( 'Footer', 'helix' ) } rows={ 2 } value={ f.invoice_footer || '' } onChange={ up( 'invoice_footer' ) } />
					<Switch label={ __( 'Bell notice when an invoice becomes overdue', 'helix' ) } checked={ !! f.overdue_notices } onChange={ up( 'overdue_notices' ) } help={ __( 'Checked once a day. Never emails anyone.', 'helix' ) } />
					<Switch label={ __( 'Prepare drafts for plans', 'helix' ) } checked={ !! f.plan_drafts } onChange={ up( 'plan_drafts' ) } help={ __( 'On each plan\'s billing date Helix creates a draft for you to review. Drafts are never sent automatically.', 'helix' ) } />
				</div>
			</Card>
			<Card>
				<CardHeader title={ __( 'Team and portal', 'helix' ) } level={ 3 } />
				<div className="hlx-f-teams__form">
					<Select label={ __( 'Role for administrators not on the team', 'helix' ) } value={ f.unassigned_admin_role } onChange={ up( 'unassigned_admin_role' ) } options={ [ { value: 'administrator', label: __( 'Administrator (full access)', 'helix' ) }, { value: 'developer', label: __( 'Developer', 'helix' ) }, { value: 'analyst', label: __( 'Analyst (read-only)', 'helix' ) } ] } help={ __( 'Applies only while team roles are on.', 'helix' ) } />
					<Input label={ __( 'Portal requests per visitor per 10 minutes', 'helix' ) } type="number" value={ String( f.portal_rate_limit ) } onChange={ up( 'portal_rate_limit' ) } />
				</div>
			</Card>
			{ data && data.mail_note ? <Callout tone="neutral">{ data.mail_note }</Callout> : null }
			<div><Button variant="primary" onClick={ save } loading={ busy }>{ __( 'Save billing settings', 'helix' ) }</Button></div>
		</div>
	);
}
