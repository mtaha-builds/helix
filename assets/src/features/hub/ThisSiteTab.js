/**
 * "This site" tab: generate a pairing code and manage hubs that can read this site.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	Input,
	Callout,
	CopyButton,
	DataTable,
	Tag,
	RelativeTime,
	EmptyState,
	ErrorState,
	Skeleton,
} from '../../components';
import { useApi, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import hubApi from './api';
import { shortUrl } from './parts';

function useCountdown( expires ) {
	const [ now, setNow ] = useState( Date.now() );
	useEffect( () => {
		if ( ! expires ) {
			return undefined;
		}
		const t = window.setInterval( () => setNow( Date.now() ), 1000 );
		return () => window.clearInterval( t );
	}, [ expires ] );
	if ( ! expires ) {
		return null;
	}
	return Math.max( 0, Math.floor( expires * 1000 - now ) / 1000 );
}

function fmtLeft( sec ) {
	const m = Math.floor( sec / 60 );
	const s = Math.floor( sec % 60 );
	return m + ':' + String( s ).padStart( 2, '0' );
}

function CodePanel( { code, onDone } ) {
	const left = useCountdown( code.expires );
	const expired = left !== null && left <= 0;
	return (
		<div className="hlx-f-hub__code" aria-live="polite">
			<div className="hlx-f-hub__code-head">
				<span className="hlx-f-hub__code-label" id="hlx-hub-code-label">
					{ __( 'Pairing code', 'helix' ) }
				</span>
				<span
					className={
						'hlx-f-hub__code-timer' +
						( expired ? ' is-expired' : '' )
					}
				>
					{ expired
						? __( 'Expired', 'helix' )
						: sprintf(
								/* translators: %s: time left mm:ss */ __(
									'Expires in %s',
									'helix'
								),
								fmtLeft( left )
							) }
				</span>
			</div>
			<div className="hlx-f-hub__code-box">
				<code
					aria-labelledby="hlx-hub-code-label"
					className={ expired ? 'is-expired' : '' }
				>
					{ code.code }
				</code>
				<CopyButton
					text={ code.code }
					label={ __( 'Copy code', 'helix' ) }
					showLabel
					size="md"
				/>
			</div>
			<p className="hlx-f-hub__note">
				{ __(
					'Paste this into Hub > Add site on the hub. It is shown only once, works once, and contains a secret: share it only with the person who runs the hub.',
					'helix'
				) }
			</p>
			<Button size="sm" variant="ghost" onClick={ onDone }>
				{ __( 'Hide code', 'helix' ) }
			</Button>
		</div>
	);
}

export default function ThisSiteTab() {
	const shell = useShell();
	const keys = useApi( () => hubApi.keys(), [] );
	const [ label, setLabel ] = useState( '' );
	const [ code, setCode ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const generate = async () => {
		setBusy( true );
		try {
			const res = await hubApi.newCode( label.trim() );
			setCode( res );
			setLabel( '' );
			keys.refetch();
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		} finally {
			setBusy( false );
		}
	};

	const revoke = async ( k ) => {
		const active = k.status === 'active';
		const ok = await shell.confirm( {
			title: active
				? __( 'Revoke this hub?', 'helix' )
				: __( 'Cancel this pairing code?', 'helix' ),
			message: active
				? sprintf(
						/* translators: %s: hub address */
						__(
							"%s will immediately lose access to this site's summary. To reconnect, generate a new code.",
							'helix'
						),
						k.hub_url
							? shortUrl( k.hub_url )
							: __( 'The hub', 'helix' )
					)
				: __( 'The code stops working right away.', 'helix' ),
			confirmLabel: active
				? __( 'Revoke access', 'helix' )
				: __( 'Cancel code', 'helix' ),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		try {
			await hubApi.revoke( k.id );
			if ( code && code.key_id === k.id ) {
				setCode( null );
			}
			shell.toast.success(
				active
					? __( 'Hub access revoked.', 'helix' )
					: __( 'Pairing code cancelled.', 'helix' )
			);
			keys.refetch();
		} catch ( e ) {
			shell.toast.error( errorMessage( e ) );
		}
	};

	const d = keys.data || {};
	const items = d.items || [];

	return (
		<div className="hlx-f-hub__this">
			<Card>
				<CardHeader
					title={ __( 'Connect this site to a hub', 'helix' ) }
					subtitle={ __(
						"A hub can read this site's summary (score, issue counts, updates, versions) and start a scan. It cannot change settings, content, users or files.",
						'helix'
					) }
					icon="key"
				/>
				{ keys.loading && ! keys.data ? (
					<Skeleton lines={ 2 } />
				) : d.crypto === false ? (
					<Callout
						tone="danger"
						title={ __(
							'Pairing is not available on this server',
							'helix'
						) }
					>
						{ __(
							'PHP has neither libsodium nor OpenSSL AES-GCM, so Helix cannot store the shared secret safely. Ask the host to enable one of them.',
							'helix'
						) }
					</Callout>
				) : code ? (
					<CodePanel code={ code } onDone={ () => setCode( null ) } />
				) : (
					<div className="hlx-f-hub__gen">
						<Input
							label={ __( 'Label (optional)', 'helix' ) }
							value={ label }
							onChange={ setLabel }
							maxLength={ 80 }
							placeholder={ __(
								'For example: Agency hub',
								'helix'
							) }
							help={ __(
								'Shown in the list below so you can tell hubs apart.',
								'helix'
							) }
						/>
						<Button
							variant="primary"
							icon="key"
							loading={ busy }
							onClick={ generate }
						>
							{ __( 'Generate pairing code', 'helix' ) }
						</Button>
					</div>
				) }
				{ d.wpcom ? (
					<Callout
						tone="info"
						title={ __( 'WordPress.com', 'helix' ) }
					>
						{ __(
							'Signed hub requests use the normal REST API and bypass the edge cache. Nothing needs to change in your hosting settings.',
							'helix'
						) }
					</Callout>
				) : null }
			</Card>

			<Card padding="none">
				<CardHeader
					title={ __( 'Hubs with access', 'helix' ) }
					subtitle={ __(
						'Pending codes expire after 30 minutes if nobody uses them.',
						'helix'
					) }
				/>
				{ keys.error && ! keys.data ? (
					<ErrorState
						error={ keys.error }
						onRetry={ keys.refetch }
						compact
					/>
				) : (
					<DataTable
						caption={ __(
							'Hubs with access to this site',
							'helix'
						) }
						loading={ keys.loading && ! keys.data }
						skeletonRows={ 2 }
						rows={ items }
						defaultSort={ { key: 'created', order: 'desc' } }
						columns={ [
							{
								key: 'hub',
								label: __( 'Hub', 'helix' ),
								primary: true,
								sortValue: ( k ) =>
									k.hub_name || k.label || k.id,
								sortable: true,
								render: ( k ) => (
									<span className="hlx-f-hub__site">
										<span className="hlx-f-hub__site-name">
											{ k.hub_name ||
												k.label ||
												( k.status === 'pending'
													? __(
															'Waiting for a hub',
															'helix'
														)
													: __(
															'Unnamed hub',
															'helix'
														) ) }
										</span>
										<span className="hlx-f-hub__site-url">
											{ k.hub_url
												? shortUrl( k.hub_url )
												: k.id }
										</span>
									</span>
								),
							},
							{
								key: 'status',
								label: __( 'Status', 'helix' ),
								sortable: true,
								render: ( k ) =>
									k.status === 'active' ? (
										<Tag tone="success" icon="check-circle">
											{ __( 'Active', 'helix' ) }
										</Tag>
									) : (
										<Tag tone="neutral" icon="clock">
											{ __(
												'Code not used yet',
												'helix'
											) }
										</Tag>
									),
							},
							{
								key: 'created',
								label: __( 'Created', 'helix' ),
								sortable: true,
								render: ( k ) => (
									<RelativeTime
										date={
											k.created
												? new Date( k.created * 1000 )
												: null
										}
									/>
								),
							},
							{
								key: 'last_used',
								label: __( 'Last request', 'helix' ),
								sortable: true,
								render: ( k ) =>
									k.status === 'pending' ? (
										<span className="hlx-muted">
											{ __( 'expires', 'helix' ) }{ ' ' }
											<RelativeTime
												date={
													new Date( k.expires * 1000 )
												}
											/>
										</span>
									) : (
										<RelativeTime
											date={
												k.last_used
													? new Date(
															k.last_used * 1000
														)
													: null
											}
											fallback={ __( 'never', 'helix' ) }
										/>
									),
							},
							{
								key: 'actions',
								label: __( 'Actions', 'helix' ),
								hideLabel: true,
								render: ( k ) => (
									<Button
										size="sm"
										variant="ghost"
										onClick={ () => revoke( k ) }
									>
										{ k.status === 'active'
											? __( 'Revoke', 'helix' )
											: __( 'Cancel code', 'helix' ) }
									</Button>
								),
							},
						] }
						empty={
							<EmptyState
								compact
								illustration="scan"
								title={ __(
									'No hub can read this site',
									'helix'
								) }
								description={ __(
									'Generate a pairing code above and paste it into the hub that should watch this site.',
									'helix'
								) }
								action={
									<Button
										icon="key"
										loading={ busy }
										disabled={
											!! code || d.crypto === false
										}
										onClick={ generate }
									>
										{ __(
											'Generate pairing code',
											'helix'
										) }
									</Button>
								}
							/>
						}
					/>
				) }
			</Card>
		</div>
	);
}
