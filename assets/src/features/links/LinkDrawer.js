/**
 * Link detail drawer: result, reason, final address and every place the link
 * is used, each with Edit / View. Actions: recheck now, ignore / stop ignoring.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Drawer,
	Button,
	Badge,
	KeyValue,
	RelativeTime,
	CopyButton,
	Callout,
	Skeleton,
	ErrorState,
	Icon,
	Stack,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { statusOf, reasonOf, displayUrl, cleanAnchor, FIELDS } from './labels';

function Sources( { sources } ) {
	if ( ! sources.length ) {
		return <p className="hlx-f-links__muted">{ __( 'No longer found in content. It is removed on the next full check.', 'helix' ) }</p>;
	}
	return (
		<ul className="hlx-f-links__sources">
			{ sources.map( ( s, i ) => (
				<li key={ s.type + s.id + s.field + i } className="hlx-f-links__source">
					<div className="hlx-f-links__source-main">
						<span className="hlx-f-links__source-title">{ s.title || s.subtype || __( '(untitled)', 'helix' ) }</span>
						<span className="hlx-f-links__source-meta">
							<Badge size="sm" tone="neutral">
								{ FIELDS[ s.field ] || s.field }
							</Badge>
							{ s.subtype && s.subtype !== s.title ? <span className="hlx-f-links__muted">{ s.subtype }</span> : null }
						</span>
						{ cleanAnchor( s.anchor ) ? <span className="hlx-f-links__anchor">“{ cleanAnchor( s.anchor ) }”</span> : null }
					</div>
					<Stack direction="row" gap={ 1 } align="center" className="hlx-f-links__source-actions">
						{ s.edit ? (
							<Button size="sm" variant="secondary" icon="pencil" href={ s.edit }>
								{ __( 'Edit', 'helix' ) }
								<span className="screen-reader-text"> { s.title }</span>
							</Button>
						) : null }
						{ s.view ? (
							<Button size="sm" variant="ghost" icon="external" href={ s.view } target="_blank" rel="noopener noreferrer">
								{ __( 'View', 'helix' ) }
								<span className="screen-reader-text"> { s.title } { __( '(opens in a new tab)', 'helix' ) }</span>
							</Button>
						) : null }
					</Stack>
				</li>
			) ) }
		</ul>
	);
}

export default function LinkDrawer( { id, onClose, onChanged } ) {
	const shell = useShell();
	const [ busy, setBusy ] = useState( '' );
	const detail = useApi( () => ( id ? request( '/links/' + id ) : Promise.resolve( null ) ), [ id ], { keepData: false } );
	const link = detail.data;

	useEffect( () => {
		setBusy( '' );
	}, [ id ] );

	const recheck = () => {
		setBusy( 'recheck' );
		request( '/links/' + id + '/recheck', { method: 'POST' } )
			.then( ( next ) => {
				detail.setData( next );
				const s = statusOf( next.status );
				shell.toast.info( sprintf( /* translators: %s: status label */ __( 'Rechecked: %s', 'helix' ), s.label ) );
				if ( onChanged ) {
					onChanged();
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	const toggleIgnore = () => {
		const action = link.ignored ? 'unignore' : 'ignore';
		setBusy( action );
		request( '/links/bulk', { method: 'POST', data: { action, ids: [ id ] } } )
			.then( () => {
				detail.setData( { ...link, ignored: ! link.ignored } );
				shell.toast.success( action === 'ignore' ? __( 'Link ignored. It is left out of findings.', 'helix' ) : __( 'Link is reported again.', 'helix' ) );
				if ( onChanged ) {
					onChanged();
				}
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	const s = link ? statusOf( link.status ) : null;
	const tone = link && link.status === 'broken' ? 'danger' : link && link.status === 'warning' ? 'warning' : 'info';

	return (
		<Drawer
			open={ !! id }
			onClose={ onClose }
			width={ 600 }
			title={ __( 'Link details', 'helix' ) }
			subtitle={ link ? displayUrl( link.url ) : undefined }
			className="hlx-f-links hlx-f-links__drawer"
			footer={
				link ? (
					<Stack direction="row" gap={ 2 } justify="space-between" align="center">
						<Button variant="ghost" icon={ link.ignored ? 'eye' : 'eye-off' } loading={ busy === 'ignore' || busy === 'unignore' } disabled={ !! busy } onClick={ toggleIgnore }>
							{ link.ignored ? __( 'Stop ignoring', 'helix' ) : __( 'Ignore', 'helix' ) }
						</Button>
						<Button variant="primary" icon="refresh" loading={ busy === 'recheck' } disabled={ !! busy } onClick={ recheck }>
							{ __( 'Recheck now', 'helix' ) }
						</Button>
					</Stack>
				) : null
			}
		>
			{ detail.loading && ! link ? (
				<div className="hlx-f-links__drawer-skeleton">
					<Skeleton width="40%" height={ 20 } />
					<Skeleton lines={ 4 } />
					<Skeleton height={ 64 } />
					<Skeleton height={ 64 } />
				</div>
			) : null }
			{ detail.error ? <ErrorState error={ detail.error } onRetry={ detail.refetch } compact /> : null }
			{ link ? (
				<div className="hlx-f-links__detail">
					<div className="hlx-f-links__detail-url">
						<code title={ link.url }>{ link.url }</code>
						<Stack direction="row" gap={ 1 } align="center">
							<CopyButton text={ link.url } label={ __( 'Copy URL', 'helix' ) } size="sm" />
							<Button size="sm" variant="ghost" icon="external" href={ link.url } target="_blank" rel="noopener noreferrer">
								{ __( 'Open', 'helix' ) }
								<span className="screen-reader-text"> { __( '(opens in a new tab)', 'helix' ) }</span>
							</Button>
						</Stack>
					</div>

					<Stack direction="row" gap={ 2 } align="center" wrap>
						<Badge tone={ s.tone } icon={ s.icon }>
							{ s.label }
						</Badge>
						<Badge tone="neutral" icon={ link.kind === 'external' ? 'globe' : 'home' }>
							{ link.kind === 'external' ? __( 'External', 'helix' ) : __( 'Internal', 'helix' ) }
						</Badge>
						{ link.ignored ? (
							<Badge tone="neutral" icon="eye-off">
								{ __( 'Ignored', 'helix' ) }
							</Badge>
						) : null }
					</Stack>

					{ link.error_message && link.status !== 'ok' ? (
						<Callout tone={ tone } title={ reasonOf( link ) || s.label }>
							{ link.error_message }
						</Callout>
					) : null }

					<KeyValue
						items={ [
							{ key: 'code', label: __( 'HTTP status', 'helix' ), value: link.code ? String( link.code ) : __( 'No response', 'helix' ) },
							{
								key: 'final',
								label: __( 'Final address', 'helix' ),
								render: link.final_url ? (
									<span className="hlx-f-links__final-detail">
										<code>{ link.final_url }</code>
										<CopyButton text={ link.final_url } label={ __( 'Copy final address', 'helix' ) } size="sm" />
									</span>
								) : (
									__( 'No redirect', 'helix' )
								),
							},
							{
								key: 'redirects',
								label: __( 'Redirect hops', 'helix' ),
								value: String( link.redirects ),
							},
							{
								key: 'time',
								label: __( 'Response time', 'helix' ),
								value: link.time_ms ? sprintf( /* translators: %s: milliseconds */ __( '%s ms', 'helix' ), link.time_ms.toLocaleString() ) : '—',
							},
							{
								key: 'checked',
								label: __( 'Last checked', 'helix' ),
								render: link.checked_at ? <RelativeTime date={ link.checked_at } /> : __( 'Not yet', 'helix' ),
							},
							{
								key: 'first',
								label: __( 'First seen', 'helix' ),
								render: <RelativeTime date={ link.first_seen } />,
							},
							link.fail_count > 1
								? {
										key: 'fails',
										label: __( 'Consecutive failures', 'helix' ),
										value: String( link.fail_count ),
								  }
								: null,
						].filter( Boolean ) }
					/>

					<section className="hlx-f-links__section" aria-labelledby="hlx-links-used-in">
						<h3 id="hlx-links-used-in" className="hlx-f-links__section-title">
							<Icon name="file-text" size={ 16 } />
							{ sprintf( /* translators: %d: count */ _n( 'Used in %d place', 'Used in %d places', link.sources.length, 'helix' ), link.sources.length ) }
						</h3>
						<p className="hlx-f-links__muted">
							{ __( 'Helix never changes content. Edit opens the editor where the link lives.', 'helix' ) }
						</p>
						<Sources sources={ link.sources } />
					</section>
				</div>
			) : null }
		</Drawer>
	);
}
