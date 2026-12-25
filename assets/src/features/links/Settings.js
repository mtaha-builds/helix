/**
 * Link checker settings. Rendered inside the Links page (drawer) and on the
 * Helix settings page (inline).
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Drawer, Button, Toggle, Select, Callout, Skeleton, ErrorState, Stack, RelativeTime } from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';

function Form( { onSaved, onCancel } ) {
	const shell = useShell();
	const summary = useApi( () => request( '/links/summary' ), [] );
	const [ draft, setDraft ] = useState( null );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		if ( summary.data && ! draft ) {
			const s = summary.data.settings;
			setDraft( {
				check_external: !! s.check_external,
				weekly_recheck: !! s.weekly_recheck,
				max_per_run: s.max_per_run,
				timeout: s.timeout,
			} );
		}
	}, [ summary.data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( summary.error && ! summary.data ) {
		return <ErrorState error={ summary.error } onRetry={ summary.refetch } compact />;
	}
	if ( ! draft ) {
		return <Skeleton lines={ 6 } />;
	}
	const s = summary.data.settings;
	const set = ( k ) => ( v ) => setDraft( { ...draft, [ k ]: v } );

	const save = () => {
		setSaving( true );
		request( '/links/settings', {
			method: 'POST',
			data: {
				...draft,
				max_per_run: parseInt( draft.max_per_run, 10 ),
				timeout: parseInt( draft.timeout, 10 ),
			},
		} )
			.then( ( next ) => {
				summary.setData( next );
				shell.toast.success( __( 'Link checker settings saved.', 'helix' ) );
				if ( onSaved ) {
					onSaved( next );
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setSaving( false ) );
	};

	return (
		<div className="hlx-f-links__settings">
			<Toggle
				label={ __( 'Check external links', 'helix' ) }
				checked={ draft.check_external }
				onChange={ set( 'check_external' ) }
				help={ __( 'Requests each external address from this server (HEAD first, then GET if needed), at most one request per second per site, with the timeout below. Only the address is sent; no site data.', 'helix' ) }
			/>
			{ ! s.external_global ? (
				<Callout tone="warning" title={ __( 'External checks are off for all of Helix', 'helix' ) }>
					{ __( 'The global “External reference checks” setting is off, so only internal links are tested until it is switched on in Helix settings.', 'helix' ) }
				</Callout>
			) : null }
			<Toggle
				label={ __( 'Recheck every week', 'helix' ) }
				checked={ draft.weekly_recheck }
				onChange={ set( 'weekly_recheck' ) }
				help={
					s.next_weekly ? (
						<>
							{ __( 'Runs in the background with WP-Cron. Next run', 'helix' ) } <RelativeTime date={ s.next_weekly } />.
						</>
					) : (
						__( 'Off by default. Runs in the background with WP-Cron, throttled like a manual check.', 'helix' )
					)
				}
			/>
			<Select
				label={ __( 'Links tested per run', 'helix' ) }
				value={ String( draft.max_per_run ) }
				onChange={ set( 'max_per_run' ) }
				options={ [ 100, 250, 500, 1000, 2000 ].map( ( n ) => ( { value: String( n ), label: n.toLocaleString() } ) ) }
				help={ __( 'Links over the limit wait for the next run. Lower is gentler on shared hosting.', 'helix' ) }
			/>
			<Select
				label={ __( 'Timeout per request', 'helix' ) }
				value={ String( draft.timeout ) }
				onChange={ set( 'timeout' ) }
				options={ [ 5, 10, 15, 20 ].map( ( n ) => ( { value: String( n ), label: n + ' s' } ) ) }
			/>
			{ summary.data.host && summary.data.host.wpcom ? (
				<Callout tone="info" title={ __( 'WordPress.com hosting detected', 'helix' ) }>
					{ __( 'Internal checks bypass the edge cache. If host protection answers 401 or 403, the link is shown as a warning, not as broken.', 'helix' ) }
				</Callout>
			) : null }
			<Stack direction="row" gap={ 2 } justify="flex-end">
				{ onCancel ? (
					<Button variant="ghost" onClick={ onCancel }>
						{ __( 'Cancel', 'helix' ) }
					</Button>
				) : null }
				<Button variant="primary" loading={ saving } disabled={ saving } onClick={ save }>
					{ __( 'Save settings', 'helix' ) }
				</Button>
			</Stack>
		</div>
	);
}

export default function LinksSettings( { asDrawer = false, open = false, onClose, onSaved } ) {
	if ( ! asDrawer ) {
		return <Form onSaved={ onSaved } />;
	}
	return (
		<Drawer open={ open } onClose={ onClose } width={ 480 } title={ __( 'Link checker settings', 'helix' ) } className="hlx-f-links hlx-f-links__drawer">
			{ open ? (
				<Form
					onCancel={ onClose }
					onSaved={ ( next ) => {
						if ( onSaved ) {
							onSaved( next );
						}
						if ( onClose ) {
							onClose();
						}
					} }
				/>
			) : null }
		</Drawer>
	);
}
