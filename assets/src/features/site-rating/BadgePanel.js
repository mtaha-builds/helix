/**
 * Shareable grade badge: private until a manager creates a link; the token is shown once.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Modal,
	Button,
	Callout,
	CodeBlock,
	Skeleton,
	ErrorState,
	RelativeTime,
} from '../../components';
import { request, useApi } from '../../app';
import { useShell } from '../../app/shell';

function Preview( { svg } ) {
	if ( ! svg ) {
		return null;
	}
	return (
		<div className="hlx-f-site-rating__badge-preview">
			<img
				src={ 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent( svg ) }
				alt={ __( 'Badge preview', 'helix' ) }
			/>
		</div>
	);
}

export default function BadgePanel( { open, onClose } ) {
	const shell = useShell();
	const { data, error, loading, refetch, setData } = useApi(
		() => ( open ? request( '/rating/badge' ) : Promise.resolve( null ) ),
		[ open ]
	);
	const [ created, setCreated ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const create = async () => {
		if (
			data &&
			data.enabled &&
			! ( await shell.confirm( {
				title: __( 'Replace the badge link?', 'helix' ),
				message: __( 'The current link stops working right away. Pages that embed it will show a broken image until you update them.', 'helix' ),
				confirmLabel: __( 'Replace link', 'helix' ),
				danger: true,
			} ) )
		) {
			return;
		}
		setBusy( true );
		try {
			const d = await request( '/rating/badge', { method: 'POST', data: {} } );
			setCreated( d );
			setData( d );
		} catch ( e ) {
			shell.toast.error( ( e && e.message ) || __( 'Could not create the link.', 'helix' ) );
		}
		setBusy( false );
	};

	const revoke = async () => {
		if (
			! ( await shell.confirm( {
				title: __( 'Turn off the badge link?', 'helix' ),
				message: __( 'The link stops working right away. You can create a new one later.', 'helix' ),
				confirmLabel: __( 'Turn off', 'helix' ),
				danger: true,
			} ) )
		) {
			return;
		}
		setBusy( true );
		try {
			const d = await request( '/rating/badge', { method: 'DELETE' } );
			setCreated( null );
			setData( d );
			shell.toast.success( __( 'Badge link turned off.', 'helix' ) );
		} catch ( e ) {
			shell.toast.error( ( e && e.message ) || __( 'Could not turn off the link.', 'helix' ) );
		}
		setBusy( false );
	};

	const close = () => {
		setCreated( null );
		onClose();
	};

	let body;
	if ( loading && ! data ) {
		body = <Skeleton lines={ 4 } />;
	} else if ( error ) {
		body = <ErrorState compact error={ error } onRetry={ refetch } />;
	} else if ( data ) {
		body = (
			<div className="hlx-f-site-rating__badge">
				<Preview svg={ data.preview } />
				<p className="hlx-muted">
					{ __( 'The badge shows the grade and score only. Anyone with the link can load it; nothing else about the site is exposed. It refreshes about every 15 minutes.', 'helix' ) }
				</p>
				{ created ? (
					<>
						<Callout tone="warning" title={ __( 'Copy the link now', 'helix' ) }>
							{ __( 'Helix keeps only a fingerprint of the token, so this link cannot be shown again. If you lose it, replace the link.', 'helix' ) }
						</Callout>
						<CodeBlock label={ __( 'Image URL', 'helix' ) } code={ created.url } maxHeight={ 80 } />
						<CodeBlock label={ __( 'HTML embed', 'helix' ) } language="html" code={ created.embed } maxHeight={ 80 } />
					</>
				) : data.enabled ? (
					<Callout tone="info" title={ __( 'A badge link is active', 'helix' ) }>
						{ sprintf(
							/* translators: %s: last four characters of the token */
							__( 'Token ending in …%s, created', 'helix' ),
							data.hint
						) }{ ' ' }
						<RelativeTime date={ data.created_at } />.
					</Callout>
				) : (
					<Callout tone="neutral" title={ __( 'Private', 'helix' ) }>
						{ __( 'No public link exists. The badge is only visible here until you create one.', 'helix' ) }
					</Callout>
				) }
			</div>
		);
	}

	return (
		<Modal
			open={ open }
			onClose={ close }
			title={ __( 'Share a grade badge', 'helix' ) }
			size="md"
			footer={
				<>
					{ data && data.enabled ? (
						<Button variant="danger" onClick={ revoke } disabled={ busy }>
							{ __( 'Turn off link', 'helix' ) }
						</Button>
					) : null }
					<Button variant="secondary" onClick={ close }>
						{ __( 'Close', 'helix' ) }
					</Button>
					<Button variant="primary" icon="link" onClick={ create } loading={ busy } disabled={ ! data }>
						{ data && data.enabled ? __( 'Replace link', 'helix' ) : __( 'Create link', 'helix' ) }
					</Button>
				</>
			}
		>
			{ body }
		</Modal>
	);
}
