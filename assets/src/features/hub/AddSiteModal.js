/**
 * Add a site from a pairing code.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Modal, Button, Textarea, Input, Callout } from '../../components';
import { errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import hubApi from './api';

/**
 * Decode the visible part of a code locally to show which site it is for.
 *
 * @param {string} code Pairing code.
 * @return {Object|null} Preview.
 */
function preview( code ) {
	const c = String( code || '' ).replace( /\s+/g, '' );
	if ( ! c ) {
		return null;
	}
	if ( c.indexOf( 'HLX1.' ) !== 0 ) {
		return { error: __( 'Pairing codes start with HLX1.', 'helix' ) };
	}
	try {
		const b64 = c.slice( 5 ).replace( /-/g, '+' ).replace( /_/g, '/' );
		const data = JSON.parse(
			window.atob( b64 + '==='.slice( ( b64.length + 3 ) % 4 ) )
		);
		if ( ! data || ! data.u || ! data.e ) {
			throw new Error( 'bad' );
		}
		const expires = new Date( data.e * 1000 );
		return {
			url: data.u,
			expires,
			expired: expires.getTime() < Date.now(),
		};
	} catch {
		return {
			error: __(
				'The code looks incomplete. Copy it again from the site.',
				'helix'
			),
		};
	}
}

export default function AddSiteModal( { open, onClose, onAdded } ) {
	const shell = useShell();
	const [ code, setCode ] = useState( '' );
	const [ label, setLabel ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		if ( ! open ) {
			setCode( '' );
			setLabel( '' );
			setError( null );
			setBusy( false );
		}
	}, [ open ] );

	const info = preview( code );
	const canSubmit =
		!! code.trim() &&
		! busy &&
		! ( info && ( info.error || info.expired ) );

	const submit = async ( e ) => {
		if ( e ) {
			e.preventDefault();
		}
		if ( ! canSubmit ) {
			return;
		}
		setBusy( true );
		setError( null );
		try {
			const site = await hubApi.add( code.trim(), label.trim() );
			if ( site.warning ) {
				shell.toast.warning( site.warning, {
					title: __(
						'Connected, but the first refresh failed',
						'helix'
					),
				} );
			} else {
				shell.toast.success(
					sprintf(
						/* translators: %s: site name */ __(
							'%s is connected.',
							'helix'
						),
						site.name
					)
				);
			}
			onAdded( site );
		} catch ( err ) {
			setError( errorMessage( err ) );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Modal
			open={ open }
			onClose={ busy ? () => {} : onClose }
			title={ __( 'Add site', 'helix' ) }
			description={ __(
				'On the site you want to add, open Helix > Hub > This site and generate a pairing code. Codes work once and expire after 30 minutes.',
				'helix'
			) }
			footer={
				<>
					<Button
						variant="ghost"
						onClick={ onClose }
						disabled={ busy }
					>
						{ __( 'Cancel', 'helix' ) }
					</Button>
					<Button
						variant="primary"
						onClick={ submit }
						loading={ busy }
						disabled={ ! canSubmit }
					>
						{ busy
							? __( 'Connecting…', 'helix' )
							: __( 'Connect site', 'helix' ) }
					</Button>
				</>
			}
		>
			<form className="hlx-f-hub hlx-f-hub__add" onSubmit={ submit }>
				<Textarea
					label={ __( 'Pairing code', 'helix' ) }
					value={ code }
					onChange={ setCode }
					rows={ 4 }
					mono
					spellCheck="false"
					autoComplete="off"
					placeholder="HLX1.…"
					error={ info && info.error ? info.error : undefined }
					help={
						info && info.url && ! info.error
							? info.expired
								? __(
										'This code has expired. Generate a new one on the site.',
										'helix'
									)
								: sprintf(
										/* translators: 1: site address, 2: expiry time */
										__(
											'For %1$s, valid until %2$s.',
											'helix'
										),
										info.url,
										info.expires.toLocaleTimeString( [], {
											hour: '2-digit',
											minute: '2-digit',
										} )
									)
							: __(
									'The code contains the site address and a one-time secret. Treat it like a password.',
									'helix'
								)
					}
				/>
				<Input
					label={ __( 'Display name (optional)', 'helix' ) }
					value={ label }
					onChange={ setLabel }
					maxLength={ 190 }
					help={ __( 'Defaults to the site title.', 'helix' ) }
				/>
				{ error ? (
					<Callout
						tone="danger"
						title={ __( 'Could not connect', 'helix' ) }
					>
						{ error }
					</Callout>
				) : null }
				<button
					type="submit"
					hidden
					aria-hidden="true"
					tabIndex={ -1 }
				/>
			</form>
		</Modal>
	);
}
