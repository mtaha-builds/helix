/**
 * Images: lazy-loading, dimensions, local compression + WebP with restore.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	Button,
	Select,
	Textarea,
	StatCard,
	Grid,
	Callout,
	DataTable,
	EmptyState,
	Badge,
	Stack,
	SegmentedControl,
	RelativeTime,
} from '../../components';
import { useApi, request, errorMessage, formatBytes, formatNumber } from '../../app';
import { useSpeed, Option, useJob, JobCard, savedText } from './parts';

const STATUS = {
	optimized: { tone: 'success', icon: 'check-circle', label: __( 'Compressed', 'helix' ) },
	skipped: { tone: 'neutral', icon: 'minus-circle', label: __( 'No gain', 'helix' ) },
	failed: { tone: 'danger', icon: 'alert-triangle', label: __( 'Failed', 'helix' ) },
};

function Quality() {
	const { draft, set } = useSpeed();
	const q = parseInt( draft.image_quality, 10 ) || 82;
	let hint = __( 'Balanced: hard to tell apart from the original.', 'helix' );
	if ( q < 65 ) {
		hint = __( 'Strong compression: check photos with fine detail or gradients.', 'helix' );
	} else if ( q > 88 ) {
		hint = __( 'Light compression: smaller savings.', 'helix' );
	}
	return (
		<div className="hlx-f-speed__quality">
			<label htmlFor="hlx-f-speed-quality" className="hlx-f-speed__quality-label">
				{ __( 'Quality', 'helix' ) }
				<span className="hlx-f-speed__quality-value">{ q }</span>
			</label>
			<input
				id="hlx-f-speed-quality"
				type="range"
				min={ 40 }
				max={ 95 }
				step={ 1 }
				value={ q }
				aria-describedby="hlx-f-speed-quality-help"
				onChange={ ( e ) => set( 'image_quality', parseInt( e.target.value, 10 ) ) }
			/>
			<p id="hlx-f-speed-quality-help" className="hlx-f-speed__muted">
				{ hint } { __( 'Changing the quality and compressing again starts from the untouched originals.', 'helix' ) }
			</p>
		</div>
	);
}

function Library() {
	const { summary, refresh, shell, dirty } = useSpeed();
	const [ status, setStatus ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ busyId, setBusyId ] = useState( 0 );
	const list = useApi( () => request( '/speed/images', { query: { page, per_page: 20, status } } ), [ page, status ] );
	const stats = summary.images.stats;
	const support = summary.images.support;

	const runner = useJob( summary.jobs.images, ( job ) => {
		refresh();
		list.refetch();
		if ( job && job.status === 'done' ) {
			shell.toast.success( job.message || __( 'Images processed.', 'helix' ) );
		} else if ( job && job.status === 'failed' ) {
			shell.toast.error( job.message || __( 'Image job failed.', 'helix' ) );
		}
	} );

	const run = ( mode ) => {
		if ( dirty.length ) {
			shell.toast.info( __( 'Save your changes first so the new quality is used.', 'helix' ) );
			return;
		}
		const go = () =>
			request( '/speed/images/run', { method: 'POST', data: { mode } } )
				.then( runner.track )
				.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
		if ( mode === 'restore' ) {
			shell
				.confirm( {
					title: __( 'Restore every original?', 'helix' ),
					message: __( 'Each compressed image is replaced by its untouched original and the WebP copies are deleted. You can compress again later.', 'helix' ),
					confirmLabel: __( 'Restore all', 'helix' ),
					danger: true,
				} )
				.then( ( ok ) => ok && go() );
			return;
		}
		go();
	};

	const one = ( row, action ) => {
		setBusyId( row.id );
		request( '/speed/images/' + row.id, { method: 'POST', data: { action } } )
			.then( () => {
				shell.toast.success( action === 'restore' ? __( 'Original restored.', 'helix' ) : __( 'Image processed.', 'helix' ) );
				list.refetch();
				refresh();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusyId( 0 ) );
	};

	const rows = ( list.data && list.data.items ) || [];
	const total = ( list.data && list.data.total ) || 0;
	const left = typeof stats.pending === 'number' ? stats.pending : Math.max( 0, stats.total - stats.optimized - stats.skipped );

	const columns = [
		{
			key: 'title',
			label: __( 'Image', 'helix' ),
			primary: true,
			render: ( r ) => (
				<span className="hlx-f-speed__img">
					{ r.thumb ? <img src={ r.thumb } alt="" width={ 40 } height={ 40 } loading="lazy" /> : <span className="hlx-f-speed__img-ph" aria-hidden="true" /> }
					<span className="hlx-f-speed__img-text">
						{ r.edit ? <a href={ r.edit }>{ r.title || '#' + r.id }</a> : r.title || '#' + r.id }
						<span className="hlx-f-speed__muted">
							{ sprintf( /* translators: 1: files, 2: engine */ __( '%1$d files · %2$s', 'helix' ), r.files, r.engine || '—' ) }
						</span>
					</span>
				</span>
			),
		},
		{
			key: 'status',
			label: __( 'Status', 'helix' ),
			width: '130px',
			render: ( r ) => {
				const s = STATUS[ r.status ] || STATUS.skipped;
				return (
					<Badge tone={ s.tone } icon={ s.icon } size="sm" title={ r.message || undefined }>
						{ s.label }
					</Badge>
				);
			},
		},
		{
			key: 'saving',
			label: __( 'Saving', 'helix' ),
			render: ( r ) => (
				<span className="hlx-f-speed__saving">
					<span>{ savedText( r.orig_bytes, r.opt_bytes, formatBytes ) }</span>
					{ r.webp_files ? (
						<span className="hlx-f-speed__muted">
							{ sprintf( /* translators: %s: size */ __( 'WebP copies: %s', 'helix' ), formatBytes( r.webp_bytes ) ) }
						</span>
					) : null }
					{ r.message ? <span className="hlx-f-speed__muted">{ r.message }</span> : null }
				</span>
			),
		},
		{
			key: 'when',
			label: __( 'Done', 'helix' ),
			width: '110px',
			render: ( r ) => <RelativeTime date={ r.updated_at } />,
		},
		{
			key: 'actions',
			label: __( 'Actions', 'helix' ),
			hideLabel: true,
			width: '180px',
			align: 'end',
			render: ( r ) => (
				<Stack direction="row" gap={ 1 } justify="flex-end">
					<Button size="sm" variant="ghost" icon="rotate-ccw" loading={ busyId === r.id } disabled={ !! busyId || runner.running } onClick={ () => one( r, 'restore' ) }>
						{ __( 'Restore', 'helix' ) }
					</Button>
					<Button size="sm" variant="ghost" icon="refresh" disabled={ !! busyId || runner.running } onClick={ () => one( r, 'optimize' ) }>
						{ __( 'Redo', 'helix' ) }
					</Button>
				</Stack>
			),
		},
	];

	return (
		<>
			<Grid min="170px" gap={ 3 }>
				<StatCard label={ __( 'JPEG and PNG images', 'helix' ) } value={ stats.total } icon="image" tone="neutral" />
				<StatCard label={ __( 'Compressed', 'helix' ) } value={ stats.optimized } icon="check-circle" tone={ stats.optimized ? 'success' : 'neutral' } hint={ left ? sprintf( /* translators: %s: count */ __( '%s not processed yet', 'helix' ), formatNumber( left ) ) : undefined } />
				<StatCard label={ __( 'Space saved', 'helix' ) } value={ formatBytes( stats.saved ) } icon="trend-down" tone={ stats.saved ? 'success' : 'neutral' } />
				<StatCard label={ __( 'WebP copies', 'helix' ) } value={ stats.webp } icon="layers" tone="neutral" hint={ stats.webp ? formatBytes( stats.webp_bytes ) : undefined } />
			</Grid>

			<JobCard runner={ runner } title={ __( 'Processing images', 'helix' ) } note={ __( 'A few images per pass, in the background. You can leave this page.', 'helix' ) } />

			<Card>
				<CardHeader
					title={ __( 'Media library', 'helix' ) }
					subtitle={
						support.engine
							? sprintf( /* translators: %s: engine */ __( 'Compression runs on this server with %s. Nothing is uploaded anywhere.', 'helix' ), support.engine )
							: __( 'This server has neither Imagick nor GD, so images cannot be compressed here.', 'helix' )
					}
					level={ 3 }
					actions={
						<Stack direction="row" gap={ 2 } wrap>
							<Button variant="primary" icon="play" disabled={ ! support.engine || runner.running || ! left } onClick={ () => run( 'optimize' ) }>
								{ left ? __( 'Compress library', 'helix' ) : __( 'All images processed', 'helix' ) }
							</Button>
							<Button variant="secondary" icon="rotate-ccw" disabled={ runner.running || ! ( stats.optimized + stats.skipped + stats.failed ) } onClick={ () => run( 'restore' ) }>
								{ __( 'Restore all', 'helix' ) }
							</Button>
						</Stack>
					}
				/>
				<SegmentedControl
					label={ __( 'Show', 'helix' ) }
					size="sm"
					value={ status }
					onChange={ ( v ) => {
						setStatus( v );
						setPage( 1 );
					} }
					options={ [
						{ value: '', label: __( 'All', 'helix' ) },
						{ value: 'optimized', label: STATUS.optimized.label },
						{ value: 'skipped', label: STATUS.skipped.label },
						{ value: 'failed', label: STATUS.failed.label },
					] }
				/>
				<DataTable
					caption={ __( 'Images processed by Helix', 'helix' ) }
					columns={ columns }
					rows={ rows }
					loading={ list.loading && ! list.data }
					page={ page }
					perPage={ 20 }
					total={ total }
					onPage={ setPage }
					density="compact"
					empty={
						<EmptyState
							compact
							illustration="search"
							title={ status ? __( 'No images with this status', 'helix' ) : __( 'No images processed yet', 'helix' ) }
							description={ __( 'Compression keeps a copy of every original in uploads/helix-speed/originals, so each image can be restored.', 'helix' ) }
							action={
								status ? (
									<Button onClick={ () => setStatus( '' ) }>{ __( 'Show all', 'helix' ) }</Button>
								) : (
									<Button icon="play" disabled={ ! support.engine || runner.running } onClick={ () => run( 'optimize' ) }>
										{ __( 'Compress library', 'helix' ) }
									</Button>
								)
							}
						/>
					}
				/>
			</Card>
		</>
	);
}

export default function ImagesTab() {
	const { summary, draft, set } = useSpeed();
	const support = summary.images.support;
	const blocked = summary.blocked || {};
	return (
		<div className="hlx-f-speed__tab">
			<Card>
				<CardHeader
					title={ __( 'Lazy-loading and layout', 'helix' ) }
					subtitle={ __( 'Images further down the page load only when the visitor scrolls near them.', 'helix' ) }
					level={ 3 }
				/>
				<Option
					k="lazy_images"
					label={ __( 'Lazy-load images', 'helix' ) }
					help={ __( 'Adds loading="lazy" to images that do not have a loading attribute yet. Images with fetchpriority="high" or the class skip-lazy are left alone.', 'helix' ) }
				/>
				<Option k="lazy_iframes" label={ __( 'Lazy-load iframes and video embeds', 'helix' ) } help={ __( 'YouTube, Vimeo and map embeds below the fold load only when needed.', 'helix' ) } />
				{ draft.lazy_images ? (
					<Select
						label={ __( 'Always load the first images straight away', 'helix' ) }
						value={ String( draft.lazy_skip ) }
						onChange={ ( v ) => set( 'lazy_skip', parseInt( v, 10 ) ) }
						options={ [ 0, 1, 2, 3, 4, 6, 8 ].map( ( n ) => ( { value: String( n ), label: String( n ) } ) ) }
						help={ __( 'The logo and hero image are usually the first two. Lazy-loading them would slow down Largest Contentful Paint.', 'helix' ) }
					/>
				) : null }
				<Option
					k="add_dimensions"
					label={ __( 'Add missing width and height', 'helix' ) }
					help={ __( 'Reads the real size of images from the media library and adds width and height, so the page does not jump while images load (layout shift). Only for images in uploads.', 'helix' ) }
				/>
				<Textarea
					label={ __( 'Leave these images alone', 'helix' ) }
					mono
					rows={ 3 }
					value={ draft.image_exclude }
					onChange={ ( v ) => set( 'image_exclude', v ) }
					placeholder={ 'logo\nhero-' }
					help={ __( 'Part of the file name or a class name, one per line.', 'helix' ) }
				/>
			</Card>

			<Card>
				<CardHeader
					title={ __( 'Compression and WebP', 'helix' ) }
					subtitle={ __( 'Originals are kept. A compressed file only replaces the original when it is at least 2% smaller.', 'helix' ) }
					level={ 3 }
				/>
				{ summary.host.wpcom ? (
					<Callout tone="info" title={ __( 'WordPress.com already does this', 'helix' ) }>
						{ __( 'Photon, the WordPress.com image CDN, compresses and resizes images and serves WebP automatically. Compressing originals here is optional: it saves storage but visitors will not see much difference.', 'helix' ) }
					</Callout>
				) : null }
				<Quality />
				<Option
					k="webp_generate"
					label={ __( 'Also make WebP copies', 'helix' ) }
					help={
						support.webp
							? __( 'Saved in uploads/helix-speed/webp/ and only kept when smaller than the JPEG or PNG.', 'helix' )
							: __( 'This server\'s image library cannot write WebP.', 'helix' )
					}
					disabled={ ! support.webp }
				/>
				<Option
					k="webp_serve"
					label={ __( 'Serve WebP to browsers that support it', 'helix' ) }
					help={ __( 'Wraps images in a <picture> element with the WebP copy first. Browsers without WebP support keep using the original.', 'helix' ) }
					disabled={ ! support.webp && ! blocked.webp_serve }
				/>
			</Card>

			<Library />
		</div>
	);
}
