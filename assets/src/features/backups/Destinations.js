/**
 * Off-site destinations: list with test / find backups / edit / remove, and a
 * drawer form for S3-compatible storage (with provider presets) or FTP/FTPS.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Card, Button, Badge, Drawer, Input, Select, Toggle, SegmentedControl, Callout, EmptyState, RelativeTime, Icon, Stack } from '../../components';
import { request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';

const BLANK_S3 = { provider: 'aws', endpoint: '', region: 'us-east-1', bucket: '', prefix: 'helix-backups', access_key: '', secret_key: '', path_style: false };
const BLANK_FTP = { host: '', port: 21, user: '', password: '', ssl: true, passive: true, path: '/helix-backups' };

function where( d ) {
	if ( d.type === 's3' ) {
		return ( d.config.endpoint || '' ) + ' · ' + d.config.bucket + ( d.config.prefix ? '/' + d.config.prefix : '' );
	}
	return ( d.config.ssl ? 'ftps://' : 'ftp://' ) + d.config.host + ':' + d.config.port + d.config.path;
}

function Form( { initial, presets, caps, onSaved, onCancel } ) {
	const shell = useShell();
	const editing = !! initial;
	const [ type, setType ] = useState( initial ? initial.type : 's3' );
	const [ label, setLabel ] = useState( initial ? initial.label : '' );
	const [ s3, setS3 ] = useState( initial && initial.type === 's3' ? { ...BLANK_S3, ...initial.config, secret_key: '' } : BLANK_S3 );
	const [ ftp, setFtp ] = useState( initial && initial.type === 'ftp' ? { ...BLANK_FTP, ...initial.config, password: '' } : BLANK_FTP );
	const [ busy, setBusy ] = useState( false );
	const [ err, setErr ] = useState( null );
	const [ account, setAccount ] = useState( '' );

	const setS = ( k ) => ( v ) => setS3( ( prev ) => ( { ...prev, [ k ]: v } ) );
	const setF = ( k ) => ( v ) => setFtp( ( prev ) => ( { ...prev, [ k ]: v } ) );

	// Fill the endpoint from the provider preset (the owner can still edit it).
	useEffect( () => {
		if ( type !== 's3' || ! presets[ s3.provider ] ) {
			return;
		}
		const pr = presets[ s3.provider ];
		let ep = pr.endpoint.replace( '{region}', s3.region || pr.region );
		if ( ep.indexOf( '{account}' ) !== -1 ) {
			ep = account ? ep.replace( '{account}', account.trim() ) : '';
		}
		if ( ep && ! editing ) {
			setS3( ( prev ) => ( { ...prev, endpoint: ep } ) );
		}
	}, [ s3.provider, s3.region, account ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const pickProvider = ( p ) => {
		const pr = presets[ p ] || {};
		setS3( ( prev ) => ( { ...prev, provider: p, region: pr.region || prev.region, path_style: !! pr.path_style, endpoint: editing ? prev.endpoint : '' } ) );
	};

	const save = () => {
		setBusy( true );
		setErr( null );
		const config = type === 's3' ? s3 : { ...ftp, port: parseInt( ftp.port, 10 ) || 21 };
		request( '/backups/destinations' + ( editing ? '/' + initial.id : '' ), { method: 'POST', data: { type, label, config } } )
			.then( ( saved ) =>
				request( '/backups/destinations/' + saved.id + '/test', { method: 'POST' } ).then( ( tested ) => {
					if ( tested.last_test && tested.last_test.ok ) {
						shell.toast.success( __( 'Destination saved and connected.', 'helix' ) );
					} else {
						shell.toast.warning( __( 'Destination saved, but the connection test failed. See the message on the destination.', 'helix' ) );
					}
					onSaved( tested );
				} )
			)
			.catch( ( e ) => setErr( e ) )
			.finally( () => setBusy( false ) );
	};

	const providerOptions = Object.keys( presets ).map( ( k ) => ( { value: k, label: presets[ k ].label } ) );
	return (
		<div className="hlx-f-backups__form">
			{ ! editing ? (
				<SegmentedControl
					label={ __( 'Destination type', 'helix' ) }
					value={ type }
					onChange={ setType }
					options={ [
						{ value: 's3', label: __( 'S3-compatible storage', 'helix' ), icon: 'cloud' },
						{ value: 'ftp', label: __( 'FTP or FTPS', 'helix' ), icon: 'server' },
					] }
				/>
			) : null }
			<Input label={ __( 'Name', 'helix' ) } value={ label } onChange={ setLabel } help={ __( 'Shown in lists. Leave empty to use the provider and bucket.', 'helix' ) } />
			{ type === 's3' ? (
				<>
					<Select label={ __( 'Provider', 'helix' ) } value={ s3.provider } onChange={ pickProvider } options={ providerOptions } />
					{ s3.provider === 'r2' && ! editing ? (
						<Input label={ __( 'Cloudflare account ID', 'helix' ) } value={ account } onChange={ setAccount } help={ __( 'Found in the Cloudflare dashboard under R2. Used only to build the endpoint address.', 'helix' ) } />
					) : null }
					<Input label={ __( 'Region', 'helix' ) } value={ s3.region } onChange={ setS( 'region' ) } help={ s3.provider === 'r2' ? __( 'Cloudflare R2 uses “auto”.', 'helix' ) : '' } />
					<Input label={ __( 'Endpoint', 'helix' ) } value={ s3.endpoint } onChange={ setS( 'endpoint' ) } required help={ __( 'Host name of the S3 API, for example s3.eu-west-1.amazonaws.com. Add https:// and a port for MinIO.', 'helix' ) } />
					<Input label={ __( 'Bucket', 'helix' ) } value={ s3.bucket } onChange={ setS( 'bucket' ) } required />
					<Input label={ __( 'Folder in the bucket', 'helix' ) } value={ s3.prefix } onChange={ setS( 'prefix' ) } help={ __( 'Each site gets its own sub-folder named after its address.', 'helix' ) } />
					<Input label={ __( 'Access key ID', 'helix' ) } value={ s3.access_key } onChange={ setS( 'access_key' ) } required autoComplete="off" />
					<Input
						label={ __( 'Secret access key', 'helix' ) }
						type="password"
						value={ s3.secret_key }
						onChange={ setS( 'secret_key' ) }
						autoComplete="new-password"
						help={ editing ? __( 'Saved and encrypted. Leave empty to keep it.', 'helix' ) : __( 'Encrypted on this site and never shown again.', 'helix' ) }
					/>
					<Toggle label={ __( 'Path-style addresses', 'helix' ) } checked={ !! s3.path_style } onChange={ setS( 'path_style' ) } help={ __( 'On for MinIO, Cloudflare R2 and most self-hosted storage. Off for AWS, Wasabi, B2 and Spaces.', 'helix' ) } />
				</>
			) : (
				<>
					{ ! caps.ftp ? (
						<Callout tone="warning" title={ __( 'FTP is not available on this server', 'helix' ) }>
							{ __( 'The PHP FTP extension is missing. Use S3-compatible storage instead, or ask your host to enable “ftp”.', 'helix' ) }
						</Callout>
					) : null }
					<Input label={ __( 'Host', 'helix' ) } value={ ftp.host } onChange={ setF( 'host' ) } required />
					<Input label={ __( 'Port', 'helix' ) } type="number" value={ String( ftp.port ) } onChange={ setF( 'port' ) } />
					<Input label={ __( 'User name', 'helix' ) } value={ ftp.user } onChange={ setF( 'user' ) } required autoComplete="off" />
					<Input
						label={ __( 'Password', 'helix' ) }
						type="password"
						value={ ftp.password }
						onChange={ setF( 'password' ) }
						autoComplete="new-password"
						help={ editing ? __( 'Saved and encrypted. Leave empty to keep it.', 'helix' ) : __( 'Encrypted on this site and never shown again.', 'helix' ) }
					/>
					<Input label={ __( 'Folder', 'helix' ) } value={ ftp.path } onChange={ setF( 'path' ) } />
					<Toggle label={ __( 'Use FTPS (TLS)', 'helix' ) } checked={ !! ftp.ssl } onChange={ setF( 'ssl' ) } help={ caps.ftps ? __( 'Encrypts the password and the files on the way. Keep this on unless the server does not support it.', 'helix' ) : __( 'This server cannot open FTPS connections.', 'helix' ) } disabled={ ! caps.ftps } />
					<Toggle label={ __( 'Passive mode', 'helix' ) } checked={ !! ftp.passive } onChange={ setF( 'passive' ) } help={ __( 'Needed behind most firewalls.', 'helix' ) } />
					{ ! ftp.ssl ? (
						<Callout tone="warning" title={ __( 'Plain FTP sends the password unencrypted', 'helix' ) }>
							{ __( 'Anyone on the network path can read the password and the backup. Prefer FTPS or S3-compatible storage.', 'helix' ) }
						</Callout>
					) : null }
				</>
			) }
			<Callout tone="neutral" icon="lock" title={ __( 'What leaves this site', 'helix' ) }>
				{ __( 'Backup files are sent only to the address above, using your own keys, and only when a backup or test runs. Saving runs a connection test that writes and deletes one small text file.', 'helix' ) }
			</Callout>
			{ err ? (
				<Callout tone="danger" title={ __( 'Not saved', 'helix' ) }>
					{ errorMessage( err ) }
				</Callout>
			) : null }
			<Stack direction="row" gap={ 2 } justify="flex-end">
				<Button variant="ghost" onClick={ onCancel }>
					{ __( 'Cancel', 'helix' ) }
				</Button>
				<Button variant="primary" loading={ busy } disabled={ busy } onClick={ save }>
					{ __( 'Save and test', 'helix' ) }
				</Button>
			</Stack>
		</div>
	);
}

export default function Destinations( { summary, onChange } ) {
	const shell = useShell();
	const [ editing, setEditing ] = useState( undefined ); // undefined closed, null new, object edit.
	const [ busy, setBusy ] = useState( '' );
	const items = summary.destinations || [];
	const caps = summary.capabilities || {};

	const test = ( d ) => {
		setBusy( 'test-' + d.id );
		request( '/backups/destinations/' + d.id + '/test', { method: 'POST' } )
			.then( ( r ) => {
				if ( r.last_test && r.last_test.ok ) {
					shell.toast.success( __( 'Connected.', 'helix' ) );
				} else {
					shell.toast.error( ( r.last_test && r.last_test.message ) || __( 'Connection failed.', 'helix' ) );
				}
				onChange();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};
	const discover = ( d ) => {
		setBusy( 'find-' + d.id );
		request( '/backups/destinations/' + d.id + '/discover', { method: 'POST' } )
			.then( ( r ) => {
				shell.toast.info(
					r.added
						? sprintf( /* translators: %d: count */ __( '%d backups added to the list. They can be restored here.', 'helix' ), r.added )
						: __( 'No new backups found on this destination.', 'helix' )
				);
				onChange();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};
	const remove = async ( d ) => {
		const ok = await shell.confirm( {
			title: sprintf( /* translators: %s: name */ __( 'Remove %s?', 'helix' ), d.label ),
			message: __( 'Helix forgets the address and keys. Backups already stored there are not deleted.', 'helix' ),
			confirmLabel: __( 'Remove destination', 'helix' ),
			danger: true,
		} );
		if ( ok ) {
			request( '/backups/destinations/' + d.id + '/delete', { method: 'POST' } )
				.then( () => {
					shell.toast.success( __( 'Destination removed.', 'helix' ) );
					onChange();
				} )
				.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		}
	};

	return (
		<div className="hlx-f-backups__dests">
			{ ! caps.crypto ? (
				<Callout tone="danger" title={ __( 'Credentials cannot be stored safely here', 'helix' ) }>
					{ __( 'This server has neither libsodium nor OpenSSL, so Helix will not save storage keys. Ask your host to enable one of them.', 'helix' ) }
				</Callout>
			) : null }
			{ items.length ? (
				<ul className="hlx-f-backups__dest-list">
					{ items.map( ( d ) => (
						<li key={ d.id }>
							<Card className="hlx-f-backups__dest">
								<div className="hlx-f-backups__dest-head">
									<Icon name={ d.type === 's3' ? 'cloud' : 'server' } size={ 20 } />
									<div className="hlx-f-backups__dest-text">
										<strong>{ d.label }</strong>
										<span className="hlx-f-backups__muted hlx-f-backups__mono">{ where( d ) }</span>
									</div>
									{ ! d.readable ? (
										<Badge tone="danger" icon="key" size="sm">
											{ __( 'Enter keys again', 'helix' ) }
										</Badge>
									) : d.last_test ? (
										<Badge tone={ d.last_test.ok ? 'success' : 'danger' } icon={ d.last_test.ok ? 'check-circle' : 'x-circle' } size="sm">
											{ d.last_test.ok ? __( 'Connected', 'helix' ) : __( 'Unreachable', 'helix' ) }
										</Badge>
									) : (
										<Badge tone="neutral" size="sm">
											{ __( 'Not tested', 'helix' ) }
										</Badge>
									) }
								</div>
								{ d.last_test ? (
									<p className="hlx-f-backups__fine">
										{ d.last_test.message } · <RelativeTime date={ d.last_test.at } />
									</p>
								) : null }
								<Stack direction="row" gap={ 2 } wrap>
									<Button size="sm" variant="secondary" icon="refresh" loading={ busy === 'test-' + d.id } disabled={ !! busy } onClick={ () => test( d ) }>
										{ __( 'Test connection', 'helix' ) }
									</Button>
									<Button size="sm" variant="ghost" icon="search" loading={ busy === 'find-' + d.id } disabled={ !! busy } onClick={ () => discover( d ) }>
										{ __( 'Find backups', 'helix' ) }
									</Button>
									<Button size="sm" variant="ghost" icon="pencil" onClick={ () => setEditing( d ) }>
										{ __( 'Edit', 'helix' ) }
									</Button>
									<Button size="sm" variant="ghost" icon="trash" onClick={ () => remove( d ) }>
										{ __( 'Remove', 'helix' ) }
									</Button>
								</Stack>
							</Card>
						</li>
					) ) }
				</ul>
			) : (
				<Card>
					<EmptyState
						compact
						title={ __( 'No off-site destination yet', 'helix' ) }
						description={ __( 'A backup on the same server disappears with the server. Add your own S3-compatible bucket (AWS S3, Backblaze B2, Wasabi, Cloudflare R2, DigitalOcean Spaces, MinIO) or an FTP server.', 'helix' ) }
						action={
							<Button variant="primary" icon="plus" onClick={ () => setEditing( null ) }>
								{ __( 'Add destination', 'helix' ) }
							</Button>
						}
					/>
				</Card>
			) }
			{ items.length ? (
				<div>
					<Button variant="secondary" icon="plus" onClick={ () => setEditing( null ) }>
						{ __( 'Add destination', 'helix' ) }
					</Button>
				</div>
			) : null }
			<p className="hlx-f-backups__fine">
				{ sprintf( /* translators: %s: folder */ __( 'Find backups lists backups that any Helix site stored in this destination, so a site moved to a new address can restore the old site’s backup. This site stores its backups in the folder “%s”.', 'helix' ), summary.site_folder ) }
			</p>
			<Drawer
				open={ editing !== undefined }
				onClose={ () => setEditing( undefined ) }
				width={ 520 }
				title={ editing ? __( 'Edit destination', 'helix' ) : __( 'Add destination', 'helix' ) }
				className="hlx-f-backups hlx-f-backups__drawer"
			>
				{ editing !== undefined ? (
					<Form
						initial={ editing }
						presets={ summary.presets || {} }
						caps={ caps }
						onCancel={ () => setEditing( undefined ) }
						onSaved={ () => {
							setEditing( undefined );
							onChange();
						} }
					/>
				) : null }
			</Drawer>
		</div>
	);
}
