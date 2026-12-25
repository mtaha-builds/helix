/**
 * /billing — clients, maintenance plans, invoices, manual payments and revenue.
 * Helix never takes payments: "Pay now" links point at the owner's own Stripe/PayPal page.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	IconButton,
	Badge,
	Input,
	Textarea,
	Select,
	Switch,
	Callout,
	DataTable,
	Tabs,
	Modal,
	Drawer,
	StatCard,
	Grid,
	Stack,
	EmptyState,
	ErrorState,
	SkeletonCard,
	TrendChart,
	BarList,
	SearchInput,
	KeyValue,
	RelativeTime,
	Menu,
} from '../../components';
import { useApi, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { useRoute, setParams } from '../../app/router';
import { teams, money, toInput, toMinor, STATUS, METHODS, CURRENCIES, today, fmtDate } from './api';

function StatusBadge( { status } ) {
	const s = STATUS[ status ] || STATUS.draft;
	return <Badge tone={ s.tone } icon={ s.icon } size="sm">{ s.label }</Badge>;
}

const currencyOptions = ( extra ) => Array.from( new Set( [ ...( extra ? [ extra ] : [] ), ...CURRENCIES ] ) ).map( ( c ) => ( { value: c, label: c } ) );

/* ---------------- Clients ---------------- */

function ClientModal( { open, client, onClose, onSaved, defaultCurrency } ) {
	const shell = useShell();
	const [ f, setF ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ err, setErr ] = useState( '' );
	useEffect( () => {
		if ( open ) {
			setF( client ? { ...client } : { name: '', company: '', email: '', address: '', tax_id: '', currency: defaultCurrency, notes: '' } );
			setErr( '' );
		}
	}, [ open, client ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const up = ( k ) => ( v ) => setF( { ...f, [ k ]: v } );
	const save = () => {
		setBusy( true );
		teams
			.saveClient( client && client.id, f )
			.then( ( res ) => {
				shell.toast.success( client ? __( 'Client saved', 'helix' ) : __( 'Client added', 'helix' ) );
				onSaved( res );
				onClose();
			} )
			.catch( ( e ) => setErr( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Modal
			open={ open }
			onClose={ onClose }
			title={ client ? __( 'Edit client', 'helix' ) : __( 'Add a client', 'helix' ) }
			size="md"
			footer={
				<>
					<Button variant="secondary" onClick={ onClose }>{ __( 'Cancel', 'helix' ) }</Button>
					<Button variant="primary" onClick={ save } loading={ busy } disabled={ ! ( f.name || '' ).trim() }>{ __( 'Save client', 'helix' ) }</Button>
				</>
			}
		>
			<div className="hlx-f-teams__form">
				{ err ? <Callout tone="danger">{ err }</Callout> : null }
				<Input label={ __( 'Contact name', 'helix' ) } value={ f.name || '' } onChange={ up( 'name' ) } required />
				<Input label={ __( 'Company', 'helix' ) } value={ f.company || '' } onChange={ up( 'company' ) } />
				<Input label={ __( 'Billing email', 'helix' ) } type="email" value={ f.email || '' } onChange={ up( 'email' ) } help={ __( 'Invoices are emailed here when you click Send.', 'helix' ) } />
				<Textarea label={ __( 'Billing address', 'helix' ) } rows={ 3 } value={ f.address || '' } onChange={ up( 'address' ) } />
				<div className="hlx-f-teams__row2">
					<Input label={ __( 'Tax ID / VAT number', 'helix' ) } value={ f.tax_id || '' } onChange={ up( 'tax_id' ) } />
					<Select label={ __( 'Currency', 'helix' ) } value={ f.currency || defaultCurrency } onChange={ up( 'currency' ) } options={ currencyOptions( f.currency ) } />
				</div>
				<Textarea label={ __( 'Private notes', 'helix' ) } rows={ 2 } value={ f.notes || '' } onChange={ up( 'notes' ) } help={ __( 'Only your team sees these.', 'helix' ) } />
			</div>
		</Modal>
	);
}

function Clients( { defaultCurrency, onNewInvoice } ) {
	const shell = useShell();
	const [ q, setQ ] = useState( '' );
	const [ archived, setArchived ] = useState( false );
	const [ edit, setEdit ] = useState( null );
	const { data, loading, error, refetch } = useApi( () => teams.clients( { q, archived, per_page: 100 } ), [ q, archived ] );
	const archive = async ( c ) => {
		if ( ! c.archived && ! ( await shell.confirm( { title: __( 'Archive client?', 'helix' ), message: __( 'Their invoices stay. Their portal links stop working.', 'helix' ), confirmLabel: __( 'Archive', 'helix' ) } ) ) ) {
			return;
		}
		teams.archiveClient( c.id, ! c.archived ).then( refetch ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};
	const remove = async ( c ) => {
		if ( await shell.confirm( { title: __( 'Delete client?', 'helix' ), message: __( 'This removes the client and their plans and portal links. Clients with invoices can only be archived.', 'helix' ), confirmLabel: __( 'Delete', 'helix' ), danger: true } ) ) {
			teams.deleteClient( c.id ).then( refetch ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	return (
		<Card pad={ false }>
			<CardHeader
				title={ __( 'Clients', 'helix' ) }
				actions={
					<Stack direction="row" gap={ 2 } wrap>
						<SearchInput label={ __( 'Search clients', 'helix' ) } value={ q } onChange={ setQ } placeholder={ __( 'Search clients', 'helix' ) } />
						<Switch label={ __( 'Archived', 'helix' ) } checked={ archived } onChange={ setArchived } />
						<Button variant="primary" icon="plus" onClick={ () => setEdit( {} ) }>{ __( 'Add client', 'helix' ) }</Button>
					</Stack>
				}
			/>
			<DataTable
				caption={ __( 'Billing clients', 'helix' ) }
				rows={ ( data && data.items ) || [] }
				rowKey={ ( r ) => r.id }
				loading={ loading }
				onRowClick={ ( r ) => setEdit( r ) }
				rowLabel={ ( r ) => sprintf( /* translators: %s: client */ __( 'Edit %s', 'helix' ), r.name ) }
				columns={ [
					{ key: 'name', label: __( 'Client', 'helix' ), primary: true, sortable: true, render: ( r ) => <span><strong>{ r.company || r.name }</strong>{ r.company ? <span className="hlx-f-teams__muted hlx-f-teams__block">{ r.name }</span> : null }</span> },
					{ key: 'email', label: __( 'Email', 'helix' ), render: ( r ) => r.email || <span className="hlx-f-teams__muted">{ __( 'No email', 'helix' ) }</span> },
					{ key: 'invoices', label: __( 'Invoices', 'helix' ), numeric: true },
					{ key: 'outstanding', label: __( 'Outstanding', 'helix' ), numeric: true, render: ( r ) => ( r.outstanding ? money( r.outstanding, r.currency ) : '—' ) },
					{ key: 'overdue', label: __( 'Overdue', 'helix' ), numeric: true, render: ( r ) => ( r.overdue ? <Badge tone="danger" size="sm">{ money( r.overdue, r.currency ) }</Badge> : '—' ) },
					{
						key: 'menu',
						label: __( 'Actions', 'helix' ),
						hideLabel: true,
						align: 'end',
						render: ( r ) => (
							<Menu
								label={ sprintf( /* translators: %s: client */ __( 'Actions for %s', 'helix' ), r.name ) }
								trigger={ <IconButton icon="more" label={ __( 'More actions', 'helix' ) } size="sm" variant="ghost" /> }
								items={ [
									{ id: 'inv', label: __( 'New invoice', 'helix' ), icon: 'plus', onSelect: () => onNewInvoice( r.id ) },
									{ id: 'edit', label: __( 'Edit', 'helix' ), icon: 'pencil', onSelect: () => setEdit( r ) },
									{ id: 'arch', label: r.archived ? __( 'Restore', 'helix' ) : __( 'Archive', 'helix' ), icon: 'archive', onSelect: () => archive( r ) },
									{ separator: true },
									{ id: 'del', label: __( 'Delete', 'helix' ), icon: 'trash', danger: true, disabled: r.invoices > 0, onSelect: () => remove( r ) },
								] }
							/>
						),
					},
				] }
				empty={
					<EmptyState
						title={ archived ? __( 'No archived clients', 'helix' ) : __( 'Add your first client', 'helix' ) }
						description={ __( 'Clients hold the billing details that appear on invoices and in their portal.', 'helix' ) }
						action={ archived ? null : <Button variant="primary" icon="plus" onClick={ () => setEdit( {} ) }>{ __( 'Add client', 'helix' ) }</Button> }
					/>
				}
			/>
			<ClientModal open={ !! edit } client={ edit && edit.id ? edit : null } defaultCurrency={ defaultCurrency } onClose={ () => setEdit( null ) } onSaved={ refetch } />
		</Card>
	);
}

/* ---------------- Plans ---------------- */

function PlanModal( { open, plan, clients, onClose, onSaved } ) {
	const shell = useShell();
	const [ f, setF ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ err, setErr ] = useState( '' );
	useEffect( () => {
		if ( open ) {
			setErr( '' );
			setF(
				plan
					? { ...plan, amount: toInput( plan.amount, plan.currency ) }
					: { client_id: clients[ 0 ] ? clients[ 0 ].id : 0, name: __( 'Website care plan', 'helix' ), description: '', amount: '', interval: 'month', tax_rate: 0, next_invoice_date: today(), active: true, currency: clients[ 0 ] ? clients[ 0 ].currency : 'USD' }
			);
		}
	}, [ open, plan ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const up = ( k ) => ( v ) => setF( { ...f, [ k ]: v } );
	const save = () => {
		setBusy( true );
		teams
			.savePlan( plan && plan.id, f )
			.then( () => {
				shell.toast.success( __( 'Plan saved', 'helix' ) );
				onSaved();
				onClose();
			} )
			.catch( ( e ) => setErr( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Modal
			open={ open }
			onClose={ onClose }
			title={ plan ? __( 'Edit plan', 'helix' ) : __( 'New maintenance plan', 'helix' ) }
			footer={
				<>
					<Button variant="secondary" onClick={ onClose }>{ __( 'Cancel', 'helix' ) }</Button>
					<Button variant="primary" onClick={ save } loading={ busy }>{ __( 'Save plan', 'helix' ) }</Button>
				</>
			}
		>
			<div className="hlx-f-teams__form">
				{ err ? <Callout tone="danger">{ err }</Callout> : null }
				<Select label={ __( 'Client', 'helix' ) } value={ String( f.client_id || '' ) } onChange={ ( v ) => { const c = clients.find( ( x ) => String( x.id ) === v ); setF( { ...f, client_id: parseInt( v, 10 ), currency: c ? c.currency : f.currency } ); } } options={ clients.map( ( c ) => ( { value: String( c.id ), label: c.company || c.name } ) ) } />
				<Input label={ __( 'Plan name', 'helix' ) } value={ f.name || '' } onChange={ up( 'name' ) } help={ __( 'Shown as the line item on each invoice.', 'helix' ) } />
				<div className="hlx-f-teams__row2">
					<Input label={ __( 'Price', 'helix' ) } inputMode="decimal" value={ f.amount || '' } onChange={ up( 'amount' ) } prefix={ f.currency } />
					<Select label={ __( 'Billed every', 'helix' ) } value={ f.interval || 'month' } onChange={ up( 'interval' ) } options={ [ { value: 'month', label: __( 'Month', 'helix' ) }, { value: 'year', label: __( 'Year', 'helix' ) } ] } />
				</div>
				<div className="hlx-f-teams__row2">
					<Input label={ __( 'Tax %', 'helix' ) } inputMode="decimal" value={ String( f.tax_rate ?? 0 ) } onChange={ up( 'tax_rate' ) } />
					<Input label={ __( 'Next invoice date', 'helix' ) } type="date" value={ f.next_invoice_date || '' } onChange={ up( 'next_invoice_date' ) } help={ __( 'A draft is prepared on this date. Nothing is sent automatically.', 'helix' ) } />
				</div>
				<Switch label={ __( 'Active', 'helix' ) } checked={ !! f.active } onChange={ up( 'active' ) } help={ __( 'Paused plans do not prepare drafts.', 'helix' ) } />
			</div>
		</Modal>
	);
}

function Plans( { onOpenInvoice } ) {
	const shell = useShell();
	const { data, loading, error, refetch } = useApi( () => teams.plans( 0 ), [] );
	const clients = useApi( () => teams.clients( { per_page: 100 } ), [] );
	const [ edit, setEdit ] = useState( null );
	const list = ( clients.data && clients.data.items ) || [];
	const draft = ( p ) =>
		teams
			.draftPlan( p.id )
			.then( ( inv ) => {
				shell.toast.success( sprintf( /* translators: %s: invoice number */ __( 'Draft %s created', 'helix' ), inv.number ) );
				refetch();
				onOpenInvoice( inv.id );
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	const remove = async ( p ) => {
		if ( await shell.confirm( { title: __( 'Delete plan?', 'helix' ), message: __( 'Invoices already made from this plan stay.', 'helix' ), confirmLabel: __( 'Delete', 'helix' ), danger: true } ) ) {
			teams.deletePlan( p.id ).then( refetch ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	return (
		<Card pad={ false }>
			<CardHeader
				title={ __( 'Maintenance plans', 'helix' ) }
				subtitle={ __( 'Recurring prices. On each billing date Helix prepares a draft invoice for you to check and send.', 'helix' ) }
				actions={ <Button variant="primary" icon="plus" onClick={ () => setEdit( {} ) } disabled={ ! list.length }>{ __( 'New plan', 'helix' ) }</Button> }
			/>
			<DataTable
				caption={ __( 'Maintenance plans', 'helix' ) }
				rows={ ( data && data.items ) || [] }
				rowKey={ ( r ) => r.id }
				loading={ loading }
				onRowClick={ ( r ) => setEdit( r ) }
				rowLabel={ ( r ) => sprintf( /* translators: %s: plan */ __( 'Edit %s', 'helix' ), r.name ) }
				columns={ [
					{ key: 'name', label: __( 'Plan', 'helix' ), primary: true, render: ( r ) => <span><strong>{ r.name }</strong><span className="hlx-f-teams__muted hlx-f-teams__block">{ r.client_name }</span></span> },
					{ key: 'amount', label: __( 'Price', 'helix' ), numeric: true, render: ( r ) => `${ money( r.amount, r.currency ) } / ${ r.interval === 'year' ? __( 'year', 'helix' ) : __( 'month', 'helix' ) }` },
					{ key: 'next', label: __( 'Next draft', 'helix' ), render: ( r ) => ( r.active ? fmtDate( r.next_invoice_date ) : <Badge tone="neutral" size="sm">{ __( 'Paused', 'helix' ) }</Badge> ) },
					{
						key: 'menu',
						label: __( 'Actions', 'helix' ),
						hideLabel: true,
						align: 'end',
						render: ( r ) => (
							<Menu
								label={ __( 'Plan actions', 'helix' ) }
								trigger={ <IconButton icon="more" label={ __( 'More actions', 'helix' ) } size="sm" variant="ghost" /> }
								items={ [
									{ id: 'draft', label: __( 'Draft next invoice now', 'helix' ), icon: 'file-text', onSelect: () => draft( r ) },
									{ id: 'edit', label: __( 'Edit', 'helix' ), icon: 'pencil', onSelect: () => setEdit( r ) },
									{ separator: true },
									{ id: 'del', label: __( 'Delete', 'helix' ), icon: 'trash', danger: true, onSelect: () => remove( r ) },
								] }
							/>
						),
					},
				] }
				empty={ <EmptyState title={ __( 'No plans yet', 'helix' ) } description={ list.length ? __( 'Add a monthly or yearly care plan to stop retyping the same invoice.', 'helix' ) : __( 'Add a client first, then create their plan.', 'helix' ) } action={ list.length ? <Button variant="primary" icon="plus" onClick={ () => setEdit( {} ) }>{ __( 'New plan', 'helix' ) }</Button> : null } /> }
			/>
			<PlanModal open={ !! edit } plan={ edit && edit.id ? edit : null } clients={ list } onClose={ () => setEdit( null ) } onSaved={ refetch } />
		</Card>
	);
}

/* ---------------- Invoice editor ---------------- */

function blankItem() {
	return { description: '', quantity: '1', unit_amount: '' };
}

function InvoiceEditor( { open, invoice, clientId, onClose, onSaved, settings } ) {
	const shell = useShell();
	const clients = useApi( () => ( open ? teams.clients( { per_page: 100 } ) : Promise.resolve( null ) ), [ open ] );
	const list = ( clients.data && clients.data.items ) || [];
	const [ f, setF ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ err, setErr ] = useState( '' );
	const locked = !! invoice && invoice.status !== 'draft';
	useEffect( () => {
		if ( ! open ) {
			return;
		}
		setErr( '' );
		if ( invoice ) {
			setF( {
				client_id: invoice.client_id,
				currency: invoice.currency,
				issue_date: invoice.issue_date,
				due_date: invoice.due_date,
				tax_rate: String( invoice.tax_rate ),
				discount_type: invoice.discount_type,
				discount_value: invoice.discount_type === 'percent' ? String( invoice.discount_value / 100 ) : toInput( invoice.discount_value, invoice.currency ),
				pay_url: invoice.pay_url,
				notes: invoice.notes,
				items: ( invoice.items || [] ).map( ( i ) => ( { description: i.description, quantity: String( i.quantity ), unit_amount: toInput( i.unit_amount, invoice.currency ) } ) ),
			} );
		} else {
			setF( { client_id: clientId || 0, currency: '', issue_date: today(), due_date: '', tax_rate: String( settings.default_tax_rate || 0 ), discount_type: 'none', discount_value: '', pay_url: '', notes: settings.invoice_notes || '', items: [ blankItem() ] } );
		}
	}, [ open, invoice, clientId ] ); // eslint-disable-line react-hooks/exhaustive-deps
	useEffect( () => {
		if ( f && ! f.client_id && list.length ) {
			setF( { ...f, client_id: list[ 0 ].id, currency: f.currency || list[ 0 ].currency } );
		}
	}, [ list.length ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const cur = ( f && f.currency ) || ( list.find( ( c ) => c.id === ( f && f.client_id ) ) || {} ).currency || settings.default_currency || 'USD';
	const preview = useMemo( () => {
		if ( ! f ) {
			return null;
		}
		const sub = f.items.reduce( ( s, i ) => s + Math.round( ( parseFloat( i.quantity ) || 0 ) * toMinor( i.unit_amount, cur ) ), 0 );
		let disc = 0;
		if ( f.discount_type === 'percent' ) {
			disc = Math.round( ( sub * Math.min( 100, parseFloat( f.discount_value ) || 0 ) ) / 100 );
		} else if ( f.discount_type === 'amount' ) {
			disc = Math.min( sub, toMinor( f.discount_value, cur ) );
		}
		const tax = Math.round( ( ( sub - disc ) * ( parseFloat( f.tax_rate ) || 0 ) ) / 100 );
		return { sub, disc, tax, total: sub - disc + tax };
	}, [ f, cur ] );
	if ( ! open ) {
		return null;
	}
	const up = ( k ) => ( v ) => setF( { ...f, [ k ]: v } );
	const upItem = ( idx, k ) => ( v ) => setF( { ...f, items: f.items.map( ( it, i ) => ( i === idx ? { ...it, [ k ]: v } : it ) ) } );
	const save = () => {
		setBusy( true );
		setErr( '' );
		const payload = locked ? { due_date: f.due_date, pay_url: f.pay_url, notes: f.notes } : { ...f, currency: cur };
		teams
			.saveInvoice( invoice && invoice.id, payload )
			.then( ( res ) => {
				shell.toast.success( invoice ? __( 'Invoice saved', 'helix' ) : sprintf( /* translators: %s: number */ __( 'Draft %s created', 'helix' ), res.number ) );
				onSaved( res );
			} )
			.catch( ( e ) => setErr( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<Drawer
			open={ open }
			onClose={ onClose }
			width={ 760 }
			title={ invoice ? sprintf( /* translators: %s: number */ __( 'Edit %s', 'helix' ), invoice.number ) : __( 'New invoice', 'helix' ) }
			subtitle={ locked ? __( 'This invoice was sent, so only the due date, pay link and notes can change.', 'helix' ) : __( 'Saved as a draft. Nothing is sent until you click Send.', 'helix' ) }
			footer={
				<Stack direction="row" gap={ 2 } justify="end">
					<Button variant="secondary" onClick={ onClose }>{ __( 'Cancel', 'helix' ) }</Button>
					<Button variant="primary" onClick={ save } loading={ busy }>{ invoice ? __( 'Save invoice', 'helix' ) : __( 'Save draft', 'helix' ) }</Button>
				</Stack>
			}
		>
			{ ! f ? <SkeletonCard lines={ 6 } /> : (
				<div className="hlx-f-teams__form">
					{ err ? <Callout tone="danger">{ err }</Callout> : null }
					{ ! list.length && ! clients.loading ? <Callout tone="warning">{ __( 'Add a client first. Invoices need someone to bill.', 'helix' ) }</Callout> : null }
					<div className="hlx-f-teams__row2">
						<Select label={ __( 'Bill to', 'helix' ) } disabled={ locked } value={ String( f.client_id || '' ) } onChange={ ( v ) => { const c = list.find( ( x ) => String( x.id ) === v ); setF( { ...f, client_id: parseInt( v, 10 ), currency: c ? c.currency : f.currency } ); } } options={ list.map( ( c ) => ( { value: String( c.id ), label: c.company || c.name } ) ) } />
						<Select label={ __( 'Currency', 'helix' ) } disabled={ locked } value={ cur } onChange={ up( 'currency' ) } options={ currencyOptions( cur ) } />
					</div>
					<div className="hlx-f-teams__row2">
						<Input type="date" label={ __( 'Issue date', 'helix' ) } disabled={ locked } value={ f.issue_date || '' } onChange={ up( 'issue_date' ) } />
						<Input type="date" label={ __( 'Due date', 'helix' ) } value={ f.due_date || '' } onChange={ up( 'due_date' ) } help={ f.due_date ? null : sprintf( /* translators: %d: days */ __( 'Leave empty for %d days after the issue date.', 'helix' ), settings.default_due_days || 14 ) } />
					</div>
					<fieldset className="hlx-f-teams__items" disabled={ locked }>
						<legend>{ __( 'Line items', 'helix' ) }</legend>
						{ f.items.map( ( it, idx ) => (
							<div className="hlx-f-teams__item" key={ idx }>
								<Input label={ __( 'Description', 'helix' ) } hideLabel={ idx > 0 } value={ it.description } onChange={ upItem( idx, 'description' ) } placeholder={ __( 'e.g. Monthly care plan', 'helix' ) } />
								<Input label={ __( 'Qty', 'helix' ) } hideLabel={ idx > 0 } inputMode="decimal" value={ it.quantity } onChange={ upItem( idx, 'quantity' ) } />
								<Input label={ __( 'Unit price', 'helix' ) } hideLabel={ idx > 0 } inputMode="decimal" value={ it.unit_amount } onChange={ upItem( idx, 'unit_amount' ) } />
								<span className="hlx-f-teams__line-total" aria-label={ __( 'Line total', 'helix' ) }>{ money( Math.round( ( parseFloat( it.quantity ) || 0 ) * toMinor( it.unit_amount, cur ) ), cur ) }</span>
								<IconButton icon="trash" variant="ghost" size="sm" label={ sprintf( /* translators: %d: line */ __( 'Remove line %d', 'helix' ), idx + 1 ) } onClick={ () => setF( { ...f, items: f.items.filter( ( _, i ) => i !== idx ) } ) } disabled={ locked || f.items.length < 2 } />
							</div>
						) ) }
						{ ! locked ? <Button variant="ghost" icon="plus" size="sm" onClick={ () => setF( { ...f, items: [ ...f.items, blankItem() ] } ) }>{ __( 'Add line', 'helix' ) }</Button> : null }
					</fieldset>
					<div className="hlx-f-teams__row3">
						<Select label={ __( 'Discount', 'helix' ) } disabled={ locked } value={ f.discount_type } onChange={ up( 'discount_type' ) } options={ [ { value: 'none', label: __( 'None', 'helix' ) }, { value: 'percent', label: __( 'Percent', 'helix' ) }, { value: 'amount', label: __( 'Fixed amount', 'helix' ) } ] } />
						<Input label={ f.discount_type === 'percent' ? __( 'Discount %', 'helix' ) : __( 'Discount amount', 'helix' ) } disabled={ locked || f.discount_type === 'none' } inputMode="decimal" value={ f.discount_value || '' } onChange={ up( 'discount_value' ) } />
						<Input label={ __( 'Tax %', 'helix' ) } disabled={ locked } inputMode="decimal" value={ f.tax_rate } onChange={ up( 'tax_rate' ) } />
					</div>
					{ preview ? (
						<dl className="hlx-f-teams__totals" aria-live="polite">
							<dt>{ __( 'Subtotal', 'helix' ) }</dt><dd>{ money( preview.sub, cur ) }</dd>
							{ preview.disc ? <><dt>{ __( 'Discount', 'helix' ) }</dt><dd>-{ money( preview.disc, cur ) }</dd></> : null }
							{ preview.tax ? <><dt>{ __( 'Tax', 'helix' ) }</dt><dd>{ money( preview.tax, cur ) }</dd></> : null }
							<dt className="is-total">{ __( 'Total', 'helix' ) }</dt><dd className="is-total">{ money( preview.total, cur ) }</dd>
						</dl>
					) : null }
					<Input type="url" label={ __( 'Pay now link (optional)', 'helix' ) } value={ f.pay_url || '' } onChange={ up( 'pay_url' ) } placeholder="https://buy.stripe.com/…" help={ __( 'Paste a payment link you created in your own Stripe or PayPal account. Helix only shows the button; it never handles card details or money.', 'helix' ) } />
					<Textarea label={ __( 'Notes on the invoice', 'helix' ) } rows={ 3 } value={ f.notes || '' } onChange={ up( 'notes' ) } help={ __( 'For example bank details or payment terms. The client sees this.', 'helix' ) } />
				</div>
			) }
		</Drawer>
	);
}

/* ---------------- Invoice detail ---------------- */

function PaymentModal( { open, invoice, onClose, onSaved } ) {
	const [ f, setF ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ err, setErr ] = useState( '' );
	useEffect( () => {
		if ( open && invoice ) {
			setF( { amount: toInput( Math.max( 0, invoice.balance ), invoice.currency ), method: 'bank', reference: '', note: '', paid_on: today() } );
			setErr( '' );
		}
	}, [ open, invoice ] );
	const up = ( k ) => ( v ) => setF( { ...f, [ k ]: v } );
	const save = () => {
		setBusy( true );
		teams.addPayment( invoice.id, f ).then( ( res ) => { onSaved( res ); onClose(); } ).catch( ( e ) => setErr( errorMessage( e ) ) ).finally( () => setBusy( false ) );
	};
	return (
		<Modal
			open={ open }
			onClose={ onClose }
			title={ __( 'Record a payment', 'helix' ) }
			description={ __( 'Enter money you already received, for example by bank transfer or through your payment link.', 'helix' ) }
			footer={ <><Button variant="secondary" onClick={ onClose }>{ __( 'Cancel', 'helix' ) }</Button><Button variant="primary" onClick={ save } loading={ busy }>{ __( 'Record payment', 'helix' ) }</Button></> }
		>
			<div className="hlx-f-teams__form">
				{ err ? <Callout tone="danger">{ err }</Callout> : null }
				<div className="hlx-f-teams__row2">
					<Input label={ __( 'Amount', 'helix' ) } inputMode="decimal" prefix={ invoice && invoice.currency } value={ f.amount || '' } onChange={ up( 'amount' ) } />
					<Input type="date" label={ __( 'Received on', 'helix' ) } value={ f.paid_on || '' } onChange={ up( 'paid_on' ) } />
				</div>
				<div className="hlx-f-teams__row2">
					<Select label={ __( 'Method', 'helix' ) } value={ f.method || 'bank' } onChange={ up( 'method' ) } options={ METHODS } />
					<Input label={ __( 'Reference', 'helix' ) } value={ f.reference || '' } onChange={ up( 'reference' ) } help={ __( 'Transaction or cheque number.', 'helix' ) } />
				</div>
				<Input label={ __( 'Note', 'helix' ) } value={ f.note || '' } onChange={ up( 'note' ) } />
			</div>
		</Modal>
	);
}

function SendModal( { open, invoice, onClose, onSent } ) {
	const [ to, setTo ] = useState( '' );
	const [ message, setMessage ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ err, setErr ] = useState( '' );
	useEffect( () => {
		if ( open && invoice ) {
			setTo( invoice.client_email || '' );
			setMessage( '' );
			setErr( '' );
		}
	}, [ open, invoice ] );
	const send = () => {
		setBusy( true );
		teams.send( invoice.id, { to, message } ).then( ( res ) => { onSent( res ); onClose(); } ).catch( ( e ) => setErr( errorMessage( e ) ) ).finally( () => setBusy( false ) );
	};
	return (
		<Modal
			open={ open }
			onClose={ onClose }
			title={ invoice ? sprintf( /* translators: %s: number */ __( 'Email invoice %s', 'helix' ), invoice.number ) : '' }
			description={ __( 'Sent once, now, with your site\'s WordPress email. A draft becomes "Unpaid".', 'helix' ) }
			footer={ <><Button variant="secondary" onClick={ onClose }>{ __( 'Cancel', 'helix' ) }</Button><Button variant="primary" icon="send" onClick={ send } loading={ busy } disabled={ ! to }>{ __( 'Send email', 'helix' ) }</Button></> }
		>
			<div className="hlx-f-teams__form">
				{ err ? <Callout tone="danger">{ err }</Callout> : null }
				<Input type="email" label={ __( 'To', 'helix' ) } value={ to } onChange={ setTo } />
				<Textarea label={ __( 'Message (optional)', 'helix' ) } rows={ 4 } value={ message } onChange={ setMessage } help={ __( 'Leave empty for a short, polite default message.', 'helix' ) } />
			</div>
		</Modal>
	);
}

function InvoiceDetail( { id, onClose, onChanged, onEdit, canManage } ) {
	const shell = useShell();
	const { data, error, refetch } = useApi( () => ( id ? teams.invoice( id ) : Promise.resolve( null ) ), [ id ] );
	const [ inv, setInv ] = useState( null );
	const [ paying, setPaying ] = useState( false );
	const [ sending, setSending ] = useState( false );
	useEffect( () => setInv( data ), [ data ] );
	const changed = ( res ) => {
		setInv( res );
		onChanged();
	};
	const status = ( to, msg ) =>
		teams.setStatus( inv.id, to ).then( ( res ) => { changed( res ); shell.toast.success( msg ); } ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	const voidIt = async () => {
		if ( await shell.confirm( { title: __( 'Void this invoice?', 'helix' ), message: __( 'It stays in your records with its number, marked Void. This can not be undone; duplicate it to start again.', 'helix' ), confirmLabel: __( 'Void invoice', 'helix' ), danger: true } ) ) {
			status( 'void', __( 'Invoice voided', 'helix' ) );
		}
	};
	const del = async () => {
		if ( await shell.confirm( { title: __( 'Delete draft?', 'helix' ), message: __( 'The draft is removed for good.', 'helix' ), confirmLabel: __( 'Delete', 'helix' ), danger: true } ) ) {
			teams.deleteInvoice( inv.id ).then( () => { onChanged(); onClose(); } ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};
	const dup = () => teams.duplicate( inv.id ).then( ( res ) => { onChanged(); shell.toast.success( sprintf( /* translators: %s: number */ __( 'Draft %s created', 'helix' ), res.number ) ); onEdit( res ); } ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	const delPay = async ( p ) => {
		if ( await shell.confirm( { title: __( 'Delete payment?', 'helix' ), message: __( 'Use this only if the payment was entered by mistake.', 'helix' ), confirmLabel: __( 'Delete', 'helix' ), danger: true } ) ) {
			teams.deletePayment( p.id ).then( changed ).catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};
	const open = !! id;
	const i = inv;
	return (
		<Drawer
			open={ open }
			onClose={ onClose }
			width={ 640 }
			title={ i ? i.number : __( 'Invoice', 'helix' ) }
			subtitle={ i ? i.client_company || i.client_name : '' }
			footer={
				i && canManage ? (
					<Stack direction="row" gap={ 2 } wrap justify="end">
						<Button variant="secondary" icon="external" href={ i.print_url } target="_blank" rel="noopener">{ __( 'Print / PDF', 'helix' ) }</Button>
						{ i.status !== 'void' ? <Button variant="secondary" icon="pencil" onClick={ () => onEdit( i ) }>{ __( 'Edit', 'helix' ) }</Button> : null }
						{ [ 'sent', 'overdue' ].includes( i.status ) ? <Button variant="secondary" icon="check" onClick={ () => setPaying( true ) }>{ __( 'Record payment', 'helix' ) }</Button> : null }
						{ i.status !== 'void' && i.status !== 'paid' ? <Button variant="primary" icon="send" onClick={ () => setSending( true ) }>{ i.status === 'draft' ? __( 'Send', 'helix' ) : __( 'Send reminder', 'helix' ) }</Button> : null }
						<Menu
							label={ __( 'More invoice actions', 'helix' ) }
							placement="bottom-end"
							trigger={ <IconButton icon="more" label={ __( 'More actions', 'helix' ) } /> }
							items={ [
								i.status === 'draft' ? { id: 'mark', label: __( 'Mark as sent (no email)', 'helix' ), icon: 'check-circle', onSelect: () => status( 'sent', __( 'Marked as sent', 'helix' ) ) } : null,
								[ 'sent', 'overdue' ].includes( i.status ) ? { id: 'paid', label: __( 'Mark as paid in full', 'helix' ), icon: 'check-circle', onSelect: () => status( 'paid', __( 'Marked as paid', 'helix' ) ) } : null,
								i.status === 'sent' && ! i.paid_total ? { id: 'draft', label: __( 'Back to draft', 'helix' ), icon: 'rotate-ccw', onSelect: () => status( 'draft', __( 'Back to draft', 'helix' ) ) } : null,
								{ id: 'dup', label: __( 'Duplicate', 'helix' ), icon: 'copy', onSelect: dup },
								{ separator: true },
								i.status === 'draft' ? { id: 'del', label: __( 'Delete draft', 'helix' ), icon: 'trash', danger: true, onSelect: del } : null,
								i.status !== 'void' && i.status !== 'draft' ? { id: 'void', label: __( 'Void invoice', 'helix' ), icon: 'x-circle', danger: true, onSelect: voidIt } : null,
							].filter( Boolean ) }
						/>
					</Stack>
				) : null
			}
		>
			{ error ? <ErrorState error={ error } onRetry={ refetch } /> : null }
			{ ! i && ! error ? <SkeletonCard lines={ 8 } /> : null }
			{ i ? (
				<Stack gap={ 4 }>
					<Stack direction="row" gap={ 3 } align="center" wrap>
						<StatusBadge status={ i.status } />
						<strong className="hlx-f-teams__big">{ money( i.total, i.currency ) }</strong>
						{ i.status === 'overdue' && i.days_overdue ? <span className="hlx-f-teams__danger">{ sprintf( /* translators: %d: days */ __( '%d days overdue', 'helix' ), i.days_overdue ) }</span> : null }
					</Stack>
					<KeyValue
						items={ [
							{ label: __( 'Issued', 'helix' ), value: fmtDate( i.issue_date ) },
							{ label: __( 'Due', 'helix' ), value: fmtDate( i.due_date ) },
							{ label: __( 'Balance', 'helix' ), value: money( Math.max( 0, i.balance ), i.currency ) },
							{ label: __( 'Emailed', 'helix' ), value: i.sent_at ? <RelativeTime date={ i.sent_at } /> : __( 'Not emailed', 'helix' ) },
							{ label: __( 'Pay now link', 'helix' ), value: i.pay_url ? <a href={ i.pay_url } target="_blank" rel="noopener noreferrer">{ __( 'Open link', 'helix' ) }</a> : __( 'None', 'helix' ) },
						] }
					/>
					<DataTable
						caption={ __( 'Line items', 'helix' ) }
						density="compact"
						rows={ i.items }
						rowKey={ ( r ) => r.id }
						columns={ [
							{ key: 'description', label: __( 'Description', 'helix' ), primary: true },
							{ key: 'quantity', label: __( 'Qty', 'helix' ), numeric: true },
							{ key: 'line_total', label: __( 'Amount', 'helix' ), numeric: true, render: ( r ) => money( r.line_total, i.currency ) },
						] }
						empty={ <EmptyState compact title={ __( 'No line items', 'helix' ) } description={ __( 'Edit the draft to add what you are billing for.', 'helix' ) } /> }
					/>
					<dl className="hlx-f-teams__totals">
						<dt>{ __( 'Subtotal', 'helix' ) }</dt><dd>{ money( i.subtotal, i.currency ) }</dd>
						{ i.discount_total ? <><dt>{ __( 'Discount', 'helix' ) }</dt><dd>-{ money( i.discount_total, i.currency ) }</dd></> : null }
						{ i.tax_total ? <><dt>{ sprintf( /* translators: %s: rate */ __( 'Tax (%s%%)', 'helix' ), i.tax_rate ) }</dt><dd>{ money( i.tax_total, i.currency ) }</dd></> : null }
						<dt className="is-total">{ __( 'Total', 'helix' ) }</dt><dd className="is-total">{ money( i.total, i.currency ) }</dd>
					</dl>
					<Card>
						<CardHeader title={ __( 'Payments', 'helix' ) } level={ 3 } />
						{ i.payments.length ? (
							<ul className="hlx-f-teams__payments">
								{ i.payments.map( ( p ) => (
									<li key={ p.id }>
										<span><strong>{ money( p.amount, i.currency ) }</strong> · { ( METHODS.find( ( m ) => m.value === p.method ) || {} ).label || p.method } · { fmtDate( p.paid_on ) }{ p.reference ? ` · ${ p.reference }` : '' }</span>
										{ canManage ? <IconButton icon="trash" size="sm" variant="ghost" label={ __( 'Delete payment', 'helix' ) } onClick={ () => delPay( p ) } /> : null }
									</li>
								) ) }
							</ul>
						) : (
							<p className="hlx-f-teams__muted">{ i.status === 'draft' ? __( 'Send or mark the invoice as sent before recording payments.', 'helix' ) : __( 'No payments recorded yet.', 'helix' ) }</p>
						) }
					</Card>
				</Stack>
			) : null }
			<PaymentModal open={ paying } invoice={ i } onClose={ () => setPaying( false ) } onSaved={ ( res ) => { changed( res ); shell.toast.success( __( 'Payment recorded', 'helix' ) ); } } />
			<SendModal open={ sending } invoice={ i } onClose={ () => setSending( false ) } onSent={ ( res ) => { changed( res ); shell.toast.success( __( 'Invoice emailed', 'helix' ) ); } } />
		</Drawer>
	);
}

/* ---------------- Invoices list ---------------- */

const STATUS_TABS = [ '', 'draft', 'sent', 'overdue', 'paid', 'void' ];

function Invoices( { params, settings, canManage, refreshKey, onChanged } ) {
	const [ page, setPage ] = useState( 1 );
	const [ q, setQ ] = useState( '' );
	const [ sort, setSort ] = useState( { key: 'number', order: 'desc' } );
	const status = params.status || '';
	const [ editing, setEditing ] = useState( null );
	const [ newFor, setNewFor ] = useState( null );
	useEffect( () => {
		if ( params.new === 'invoice' ) {
			setNewFor( { client: parseInt( params.client, 10 ) || 0 } );
		}
	}, [ params.new, params.client ] );
	const viewId = parseInt( params.invoice, 10 ) || 0;
	const { data, loading, error, refetch } = useApi( () => teams.invoices( { page, per_page: 25, status, q, sort: sort.key, order: sort.order } ), [ page, status, q, sort.key, sort.order, refreshKey ] );
	const counts = ( data && data.counts ) || {};
	const all = Object.values( counts ).reduce( ( a, b ) => a + b, 0 );
	const changed = () => {
		refetch();
		onChanged();
	};
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	return (
		<Card pad={ false }>
			<CardHeader
				title={ __( 'Invoices', 'helix' ) }
				actions={
					<Stack direction="row" gap={ 2 } wrap>
						<SearchInput label={ __( 'Search invoices', 'helix' ) } value={ q } onChange={ ( v ) => { setQ( v ); setPage( 1 ); } } placeholder={ __( 'Number or client', 'helix' ) } />
						{ canManage ? <Button variant="primary" icon="plus" onClick={ () => setNewFor( { client: 0 } ) }>{ __( 'New invoice', 'helix' ) }</Button> : null }
					</Stack>
				}
			/>
			<div className="hlx-f-teams__chips" role="group" aria-label={ __( 'Filter by status', 'helix' ) }>
				{ STATUS_TABS.map( ( s ) => (
					<button key={ s || 'all' } type="button" className={ 'hlx-f-teams__chip' + ( status === s ? ' is-active' : '' ) } aria-pressed={ status === s } onClick={ () => { setParams( { status: s || undefined } ); setPage( 1 ); } }>
						{ s ? STATUS[ s ].label : __( 'All', 'helix' ) }
						<span className="hlx-f-teams__chip-count">{ s ? counts[ s ] || 0 : all }</span>
					</button>
				) ) }
			</div>
			<DataTable
				caption={ __( 'Invoices', 'helix' ) }
				rows={ ( data && data.items ) || [] }
				rowKey={ ( r ) => r.id }
				loading={ loading }
				sort={ sort }
				onSort={ ( s ) => setSort( s ) }
				onRowClick={ ( r ) => setParams( { invoice: r.id } ) }
				rowLabel={ ( r ) => sprintf( /* translators: %s: number */ __( 'Open invoice %s', 'helix' ), r.number ) }
				page={ page }
				perPage={ 25 }
				total={ ( data && data.total ) || 0 }
				onPage={ setPage }
				columns={ [
					{ key: 'number', label: __( 'Number', 'helix' ), sortable: true, primary: true, render: ( r ) => <strong className="hlx-f-teams__mono">{ r.number }</strong> },
					{ key: 'client', label: __( 'Client', 'helix' ), sortable: true, render: ( r ) => r.client_company || r.client_name },
					{ key: 'issue_date', label: __( 'Issued', 'helix' ), sortable: true, render: ( r ) => fmtDate( r.issue_date ) },
					{ key: 'due_date', label: __( 'Due', 'helix' ), sortable: true, render: ( r ) => <span>{ fmtDate( r.due_date ) }{ r.days_overdue ? <span className="hlx-f-teams__danger hlx-f-teams__block">{ sprintf( /* translators: %d: days */ __( '%d days late', 'helix' ), r.days_overdue ) }</span> : null }</span> },
					{ key: 'status', label: __( 'Status', 'helix' ), sortable: true, render: ( r ) => <StatusBadge status={ r.status } /> },
					{ key: 'total', label: __( 'Total', 'helix' ), numeric: true, sortable: true, render: ( r ) => money( r.total, r.currency ) },
				] }
				empty={
					<EmptyState
						title={ status ? __( 'No invoices with this status', 'helix' ) : __( 'No invoices yet', 'helix' ) }
						description={ status ? __( 'Try another status filter.', 'helix' ) : __( 'Create your first invoice, or add a maintenance plan and Helix will prepare drafts for you.', 'helix' ) }
						action={ canManage && ! status ? <Button variant="primary" icon="plus" onClick={ () => setNewFor( { client: 0 } ) }>{ __( 'New invoice', 'helix' ) }</Button> : null }
					/>
				}
			/>
			<InvoiceDetail id={ viewId } canManage={ canManage } onClose={ () => setParams( { invoice: undefined } ) } onChanged={ changed } onEdit={ ( inv ) => { setParams( { invoice: undefined } ); setEditing( inv ); } } />
			<InvoiceEditor
				open={ !! editing || !! newFor }
				invoice={ editing }
				clientId={ newFor ? newFor.client : 0 }
				settings={ settings }
				onClose={ () => { setEditing( null ); setNewFor( null ); setParams( { new: undefined, client: undefined } ); } }
				onSaved={ ( res ) => { setEditing( null ); setNewFor( null ); setParams( { new: undefined, client: undefined, invoice: res.id } ); changed(); } }
			/>
		</Card>
	);
}

/* ---------------- Revenue ---------------- */

function Revenue( { currency } ) {
	const { data, loading, error, refetch } = useApi( () => teams.revenue( currency, 12 ), [ currency ] );
	if ( error ) {
		return <ErrorState error={ error } onRetry={ refetch } />;
	}
	if ( loading || ! data ) {
		return <SkeletonCard lines={ 6 } />;
	}
	const months = data.months || [];
	const label = ( m ) => new Date( `${ m }-15T12:00:00` ).toLocaleDateString( undefined, { month: 'short', year: '2-digit' } );
	const top = Math.max( 1, ...months.map( ( m ) => Math.max( m.invoiced, m.collected ) ) );
	const step = Math.ceil( top / 4 );
	const any = months.some( ( m ) => m.invoiced || m.collected );
	if ( ! any ) {
		return <Card><EmptyState title={ __( 'No revenue to chart yet', 'helix' ) } description={ sprintf( /* translators: %s: currency */ __( 'Sent invoices and recorded payments in %s will show up here month by month.', 'helix' ), currency ) } /></Card>;
	}
	return (
		<Grid columns={ 2 } min={ 320 } gap={ 4 }>
			<Card>
				<CardHeader title={ __( 'Collected per month', 'helix' ) } subtitle={ sprintf( /* translators: %s: currency */ __( 'Payments recorded, in %s', 'helix' ), currency ) } level={ 3 } />
				<TrendChart
					data={ months.map( ( m ) => ( { label: label( m.month ), value: m.collected } ) ) }
					min={ 0 }
					max={ step * 4 }
					yTicks={ [ 0, step, step * 2, step * 3, step * 4 ] }
					height={ 200 }
					valueLabel={ __( 'Collected', 'helix' ) }
					xLabel={ __( 'Month', 'helix' ) }
					formatValue={ ( v ) => money( v, currency ) }
					tone="success"
				/>
			</Card>
			<Card>
				<CardHeader title={ __( 'Invoiced per month', 'helix' ) } subtitle={ __( 'By issue date, excluding drafts and void invoices', 'helix' ) } level={ 3 } />
				<BarList label={ __( 'Invoiced per month', 'helix' ) } items={ months.slice().reverse().map( ( m ) => ( { key: m.month, label: label( m.month ), value: m.invoiced, display: money( m.invoiced, currency ) } ) ) } formatValue={ ( v ) => money( v, currency ) } />
			</Card>
		</Grid>
	);
}

/* ---------------- Page ---------------- */

export default function BillingPage() {
	const shell = useShell();
	const route = useRoute();
	const params = ( route && route.params ) || {};
	const { data: s, error: sErr, refetch: sRefetch } = useApi( () => teams.settings(), [] );
	const me = useApi( () => teams.me(), [] );
	const settings = ( s && s.settings ) || {};
	const [ currency, setCurrency ] = useState( '' );
	const cur = currency || settings.default_currency || 'USD';
	const [ refreshKey, setRefreshKey ] = useState( 0 );
	const { data: sum, loading: sumLoading } = useApi( () => teams.summary( cur ), [ cur, refreshKey ] );
	const [ tab, setTab ] = useState( params.tab || 'invoices' );
	useEffect( () => {
		shell.setPageTitle( __( 'Billing', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps
	const grants = ( me.data && me.data.grants && me.data.grants.billing ) || {};
	const canManage = me.data ? !! grants.billing : true;
	const bump = () => setRefreshKey( ( k ) => k + 1 );
	if ( sErr ) {
		return <div className="hlx-f-teams"><ErrorState error={ sErr } onRetry={ sRefetch } /></div>;
	}
	return (
		<div className="hlx-f-teams">
			<PageHeader
				title={ __( 'Billing', 'helix' ) }
				description={ __( 'Invoice clients for site care. Helix keeps the records; payments happen in your own Stripe, PayPal or bank account.', 'helix' ) }
				icon="file-text"
				actions={ sum && sum.currencies && sum.currencies.length > 1 ? <Select hideLabel label={ __( 'Currency', 'helix' ) } value={ cur } onChange={ setCurrency } options={ sum.currencies.map( ( c ) => ( { value: c, label: c } ) ) } /> : null }
			/>
			{ ! settings.business_name && s ? (
				<Callout tone="info" title={ __( 'Add your business details', 'helix' ) } action={ <Button size="sm" variant="secondary" onClick={ () => shell.navigate( 'settings', { section: 'teams' } ) }>{ __( 'Open settings', 'helix' ) }</Button> }>
					{ __( 'Your business name, address and tax ID appear at the top of every invoice.', 'helix' ) }
				</Callout>
			) : null }
			<Grid columns={ 4 } min={ 180 } gap={ 4 }>
				<StatCard label={ __( 'Outstanding', 'helix' ) } value={ sum ? money( sum.outstanding, cur ) : '' } hint={ sum ? sprintf( /* translators: %d: count */ __( '%d unpaid invoices', 'helix' ), sum.outstanding_count ) : '' } icon="inbox" loading={ sumLoading && ! sum } />
				<StatCard label={ __( 'Overdue', 'helix' ) } value={ sum ? money( sum.overdue, cur ) : '' } tone={ sum && sum.overdue_count ? 'danger' : undefined } hint={ sum ? sprintf( /* translators: %d: count */ __( '%d past the due date', 'helix' ), sum.overdue_count ) : '' } icon="alert-triangle" loading={ sumLoading && ! sum } onClick={ () => { setTab( 'invoices' ); setParams( { status: 'overdue' } ); } } />
				<StatCard label={ __( 'Collected this month', 'helix' ) } value={ sum ? money( sum.paid_this_month, cur ) : '' } icon="check-circle" tone="success" loading={ sumLoading && ! sum } />
				<StatCard label={ __( 'Monthly recurring', 'helix' ) } value={ sum ? money( sum.monthly_recurring, cur ) : '' } hint={ sum ? sprintf( /* translators: %d: count */ __( '%d active plans (yearly plans counted per month)', 'helix' ), sum.active_plans ) : '' } icon="refresh" loading={ sumLoading && ! sum } />
			</Grid>
			{ s ? (
				<Tabs
					label={ __( 'Billing sections', 'helix' ) }
					selected={ tab }
					onSelect={ ( t ) => { setTab( t ); setParams( { tab: t === 'invoices' ? undefined : t } ); } }
					tabs={ [
						{ id: 'invoices', label: __( 'Invoices', 'helix' ), icon: 'file-text', count: sum ? sum.drafts || undefined : undefined, content: <Invoices params={ params } settings={ settings } canManage={ canManage } refreshKey={ refreshKey } onChanged={ bump } /> },
						{ id: 'clients', label: __( 'Clients', 'helix' ), icon: 'building', content: <Clients defaultCurrency={ settings.default_currency || 'USD' } onNewInvoice={ ( cid ) => { setTab( 'invoices' ); setParams( { tab: undefined, new: 'invoice', client: cid } ); } } /> },
						{ id: 'plans', label: __( 'Plans', 'helix' ), icon: 'calendar', content: <Plans onOpenInvoice={ ( iid ) => { setTab( 'invoices' ); setParams( { tab: undefined, invoice: iid } ); bump(); } } /> },
						{ id: 'revenue', label: __( 'Revenue', 'helix' ), icon: 'bar-chart', content: <Revenue currency={ cur } /> },
					] }
				/>
			) : <SkeletonCard lines={ 6 } /> }
		</div>
	);
}
