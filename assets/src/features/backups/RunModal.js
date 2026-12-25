/**
 * "Back up now" dialog: type, destination and an optional note.
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Modal, Button, Select, Input, Callout } from '../../components';
import { request, errorMessage } from '../../app';
import { KINDS } from './labels';

export default function RunModal( { open, summary, onClose, onStarted } ) {
	const kinds = ( summary && summary.kinds ) || [ 'db' ];
	const dests = ( summary && summary.destinations ) || [];
	const [ kind, setKind ] = useState( kinds[ 0 ] );
	const [ dest, setDest ] = useState( '' );
	const [ note, setNote ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ err, setErr ] = useState( null );

	useEffect( () => {
		if ( open ) {
			setKind( kinds.indexOf( 'full' ) !== -1 ? 'full' : kinds[ 0 ] );
			setDest( summary && summary.settings && summary.settings.schedule_dest ? summary.settings.schedule_dest : '' );
			setNote( '' );
			setErr( null );
		}
	}, [ open ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const start = () => {
		setBusy( true );
		setErr( null );
		request( '/backups/run', { method: 'POST', data: { kind, destination: dest, note } } )
			.then( onStarted )
			.catch( ( e ) => setErr( e ) )
			.finally( () => setBusy( false ) );
	};

	const chosen = dests.find( ( d ) => d.id === dest );
	return (
		<Modal
			open={ open }
			onClose={ onClose }
			title={ __( 'Back up now', 'helix' ) }
			description={ __( 'The backup runs in the background. You can keep working or leave this page.', 'helix' ) }
			className="hlx-f-backups"
			footer={
				<>
					<Button variant="ghost" onClick={ onClose }>
						{ __( 'Cancel', 'helix' ) }
					</Button>
					<Button variant="primary" icon="play" loading={ busy } disabled={ busy } onClick={ start }>
						{ __( 'Start backup', 'helix' ) }
					</Button>
				</>
			}
		>
			<div className="hlx-f-backups__form">
				<Select
					label={ __( 'What to back up', 'helix' ) }
					value={ kind }
					onChange={ setKind }
					options={ kinds.map( ( k ) => ( { value: k, label: KINDS[ k ].label } ) ) }
					help={ KINDS[ kind ] ? KINDS[ kind ].help : '' }
				/>
				<Select
					label={ __( 'Where to keep it', 'helix' ) }
					value={ dest }
					onChange={ setDest }
					options={ [ { value: '', label: __( 'This server only', 'helix' ) } ].concat( dests.map( ( d ) => ( { value: d.id, label: d.label } ) ) ) }
					help={
						chosen
							? __( 'A copy is kept on this server and uploaded to the destination, then checked.', 'helix' )
							: __( 'Stored in a protected folder in uploads. Add a destination to keep a copy off this server.', 'helix' )
					}
				/>
				<Input label={ __( 'Note (optional)', 'helix' ) } value={ note } onChange={ setNote } help={ __( 'For example “Before the theme update”.', 'helix' ) } />
				{ summary && summary.host && summary.host.wpcom ? (
					<Callout tone="info" title={ __( 'WordPress.com', 'helix' ) }>
						{ __( 'Only database and uploads backups are offered here. WordPress.com keeps full daily backups of plugins and themes for you.', 'helix' ) }
					</Callout>
				) : null }
				{ err ? (
					<Callout tone="danger" title={ __( 'The backup did not start', 'helix' ) }>
						{ errorMessage( err ) }
					</Callout>
				) : null }
			</div>
		</Modal>
	);
}
