/**
 * Restore dialog: preview of what will be replaced, choice of parts, address
 * change, and a typed confirmation.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Modal, Button, Checkbox, Toggle, Input, Callout, Skeleton, ErrorState, Icon } from '../../components';
import { useApi, request, errorMessage, formatNumber } from '../../app';
import { ROOTS, kindOf } from './labels';

function Body( { archive, onStarted, onClose } ) {
	const preview = useApi( () => request( '/backups/archives/' + archive.id + '/preview' ), [ archive.id ] );
	const [ db, setDb ] = useState( true );
	const [ roots, setRoots ] = useState( [] );
	const [ replace, setReplace ] = useState( true );
	const [ confirm, setConfirm ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ err, setErr ] = useState( null );

	useEffect( () => {
		if ( preview.data ) {
			setDb( !! preview.data.has_db );
			// Uploads pre-selected; code folders are opt-in.
			setRoots( preview.data.roots.filter( ( r ) => r.allowed && r.root === 'uploads' ).map( ( r ) => r.root ) );
		}
	}, [ preview.data ] );

	if ( preview.error && ! preview.data ) {
		return <ErrorState error={ preview.error } onRetry={ preview.refetch } compact />;
	}
	if ( ! preview.data ) {
		return <Skeleton lines={ 8 } />;
	}
	const p = preview.data;
	const rowsTotal = p.tables.reduce( ( n, t ) => n + ( t.rows || 0 ), 0 );
	const toggleRoot = ( root ) => ( on ) => setRoots( on ? roots.concat( root ) : roots.filter( ( r ) => r !== root ) );
	const nothing = ! db && ! roots.length;
	const ready = p.restorable && ! nothing && confirm.trim() === 'RESTORE';

	const start = () => {
		setBusy( true );
		setErr( null );
		request( '/backups/archives/' + archive.id + '/restore', { method: 'POST', data: { db, roots, replace, confirm: confirm.trim() } } )
			.then( ( res ) => onStarted( res.job ) )
			.catch( ( e ) => setErr( e ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<div className="hlx-f-backups__restore">
			{ ! p.restorable ? (
				<Callout tone="danger" title={ __( 'This backup cannot be restored here', 'helix' ) }>
					{ p.blocked_reason }
				</Callout>
			) : null }
			<fieldset className="hlx-f-backups__fieldset">
				<legend>{ __( 'What to restore', 'helix' ) }</legend>
				{ p.has_db ? (
					<Checkbox
						label={ __( 'Database', 'helix' ) }
						checked={ db }
						onChange={ setDb }
						help={ sprintf( /* translators: 1: tables, 2: rows */ __( '%1$s tables, %2$s rows. Replaces posts, pages, settings, users and plugin data with the backup’s version.', 'helix' ), formatNumber( p.tables.length ), formatNumber( rowsTotal ) ) }
					/>
				) : null }
				{ p.roots.map( ( r ) => (
					<Checkbox
						key={ r.root }
						label={ ROOTS[ r.root ] || r.root }
						checked={ roots.indexOf( r.root ) !== -1 }
						disabled={ ! r.allowed }
						onChange={ toggleRoot( r.root ) }
						help={ r.allowed ? sprintf( /* translators: %s: folder */ __( 'Overwrites matching files in %s.', 'helix' ), r.target || r.root ) : r.reason }
					/>
				) ) }
			</fieldset>

			{ p.replace.needed && db ? (
				<Toggle
					label={ __( 'Change the site address in the restored data', 'helix' ) }
					checked={ replace }
					onChange={ setReplace }
					help={ sprintf( /* translators: 1: old address, 2: new address */ __( 'This backup was made on %1$s. Helix will update it to %2$s everywhere, including inside saved widget and builder settings, without breaking them.', 'helix' ), p.replace.from, p.replace.to ) }
				/>
			) : null }

			{ p.fetch_from ? (
				<Callout tone="info" icon="cloud" title={ __( 'Files will be downloaded first', 'helix' ) }>
					{ sprintf( /* translators: %s: destination */ __( 'Some files of this backup are not on this server. Helix downloads them from %s and checks every checksum before anything is restored.', 'helix' ), p.fetch_label ) }
				</Callout>
			) : null }
			{ p.wp_version && p.current_wp && p.wp_version !== p.current_wp && db ? (
				<Callout tone="warning" title={ __( 'Different WordPress version', 'helix' ) }>
					{ sprintf( /* translators: 1: backup version, 2: current version */ __( 'The backup was made with WordPress %1$s and this site runs %2$s. WordPress upgrades the database on the next admin visit if needed.', 'helix' ), p.wp_version, p.current_wp ) }
				</Callout>
			) : null }

			<div className="hlx-f-backups__safety">
				<Icon name="shield-check" size={ 20 } />
				<div>
					<strong>{ __( 'How Helix keeps this safe', 'helix' ) }</strong>
					<ul>
						<li>{ __( 'Every backup file is checked against its SHA-256 checksum first.', 'helix' ) }</li>
						{ db ? <li>{ __( 'A safety backup of the current database is taken before anything changes. It appears in the list, ready to restore.', 'helix' ) }</li> : null }
						{ db ? <li>{ __( 'Tables are imported next to the live ones and switched in one step at the end, so the site never runs on half a database.', 'helix' ) }</li> : null }
						{ p.not_restored.map( ( t ) => (
							<li key={ t }>{ t }</li>
						) ) }
					</ul>
				</div>
			</div>

			<Input
				label={ __( 'Type RESTORE to confirm', 'helix' ) }
				value={ confirm }
				onChange={ setConfirm }
				autoComplete="off"
				help={ sprintf( /* translators: 1: number, 2: kind */ __( 'You are restoring %1$s (%2$s).', 'helix' ), archive.number, kindOf( archive.kind ).label ) }
			/>
			{ err ? (
				<Callout tone="danger" title={ __( 'The restore did not start', 'helix' ) }>
					{ errorMessage( err ) }
				</Callout>
			) : null }
			<div className="hlx-f-backups__modal-actions">
				<Button variant="ghost" onClick={ onClose }>
					{ __( 'Cancel', 'helix' ) }
				</Button>
				<Button variant="danger" icon="rotate-ccw" loading={ busy } disabled={ ! ready || busy } onClick={ start }>
					{ __( 'Start restore', 'helix' ) }
				</Button>
			</div>
		</div>
	);
}

export default function RestoreModal( { archive, onClose, onStarted } ) {
	return (
		<Modal
			open={ !! archive }
			onClose={ onClose }
			size="lg"
			title={ archive ? sprintf( /* translators: %s: backup number */ __( 'Restore %s', 'helix' ), archive.number ) : '' }
			description={ __( 'Choose what to bring back. Nothing changes until you confirm.', 'helix' ) }
			className="hlx-f-backups"
		>
			{ archive ? <Body archive={ archive } onStarted={ onStarted } onClose={ onClose } /> : null }
		</Modal>
	);
}
