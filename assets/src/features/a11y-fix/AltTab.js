/**
 * Alt text editor: images without alt text in the media library and in published content.
 * Suggestions only fill the field; a person edits, then saves with a confirmation. Never auto-saved.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Callout,
	Card,
	EmptyState,
	ErrorState,
	Grid,
	Input,
	Pagination,
	ProgressBar,
	RelativeTime,
	SearchField,
	SegmentedControl,
	Skeleton,
	Stack,
	StatCard,
	Link,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import useJob from './useJob';
import { IMAGE_STATUS, SUGGESTION_SOURCES, BUILT_IN } from './labels';

const PER_PAGE = 20;
const MAX_ALT = 125;

function ImageRow( { row, onSaved, onChanged } ) {
	const shell = useShell();
	const [ value, setValue ] = useState( row.alt_value || '' );
	const [ busy, setBusy ] = useState( '' );
	const status = IMAGE_STATUS[ row.status ] || IMAGE_STATUS.missing;
	const open = row.status === 'missing' || row.status === 'empty';
	const len = value.trim().length;

	const save = async ( decorative ) => {
		const ok = await shell.confirm( {
			title: decorative ? __( 'Mark this image as decorative?', 'helix' ) : __( 'Save this alt text?', 'helix' ),
			message: decorative
				? __( 'Screen readers will skip this image. Only do this when it adds nothing a visitor needs to know.', 'helix' )
				: (
						<>
							<p>
								<strong>“{ value.trim() }”</strong>
							</p>
							<p>
								{ row.source === 'media'
									? __( 'Saved to the media library. Pages that already contain this image keep their own alt text; new uses pick this one up.', 'helix' )
									: __( 'Written into this image in the post content. WordPress keeps a revision, and you can undo it from Changes.', 'helix' ) }
							</p>
						</>
				  ),
			confirmLabel: decorative ? __( 'Mark decorative', 'helix' ) : __( 'Save alt text', 'helix' ),
		} );
		if ( ! ok ) {
			return;
		}
		setBusy( decorative ? 'decorative' : 'save' );
		request( '/a11y-fix/images/' + row.id + '/apply', {
			method: 'POST',
			data: { alt: decorative ? '' : value.trim(), decorative: !! decorative, confirm: true },
		} )
			.then( ( res ) => {
				onSaved( res.image );
				shell.undoToast( decorative ? __( 'Marked as decorative.', 'helix' ) : __( 'Alt text saved.', 'helix' ), () =>
					request( '/a11y-fix/undo/' + res.log_id, { method: 'POST' } )
						.then( ( u ) => u.image && onSaved( u.image ) )
						.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
				);
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	const setStatus = ( to ) => {
		setBusy( to );
		request( '/a11y-fix/images/' + row.id + '/status', { method: 'POST', data: { status: to } } )
			.then( ( next ) => {
				onSaved( next );
				if ( to === 'ignored' ) {
					shell.undoToast( __( 'Image ignored.', 'helix' ), () =>
						request( '/a11y-fix/images/' + row.id + '/status', { method: 'POST', data: { status: 'restore' } } ).then( onSaved )
					);
				}
				onChanged();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	const where =
		row.source === 'media' ? (
			__( 'Media library', 'helix' )
		) : (
			<>
				{ row.post_type ? row.post_type + ': ' : '' }
				{ row.view_url ? (
					<a href={ row.view_url } target="_blank" rel="noopener noreferrer">
						{ row.post_title || __( '(no title)', 'helix' ) }
						<span className="screen-reader-text"> { __( '(opens in a new tab)', 'helix' ) }</span>
					</a>
				) : (
					row.post_title
				) }
			</>
		);

	return (
		<li className={ 'hlx-f-a11y-fix__img' + ( open ? '' : ' is-done' ) }>
			<div className="hlx-f-a11y-fix__thumb">
				{ row.thumb ? (
					<img src={ row.thumb } alt={ sprintf( /* translators: %s: file name */ __( 'Preview of %s', 'helix' ), row.file || __( 'the image', 'helix' ) ) } loading="lazy" />
				) : null }
			</div>
			<div className="hlx-f-a11y-fix__img-body">
				<div className="hlx-f-a11y-fix__img-head">
					<span className="hlx-f-a11y-fix__file" title={ row.src }>
						{ row.file || row.src }
					</span>
					<Badge tone={ status.tone } icon={ status.icon } size="sm">
						{ status.label }
					</Badge>
				</div>
				<div className="hlx-f-a11y-fix__muted hlx-f-a11y-fix__where">
					{ where }
					{ row.builder ? ' · ' + __( 'Page builder', 'helix' ) : '' }
				</div>
				{ open ? (
					<>
						{ row.suggestions.length ? (
							<div className="hlx-f-a11y-fix__suggest" role="group" aria-label={ __( 'Suggestions to start from', 'helix' ) }>
								<span className="hlx-f-a11y-fix__muted">{ __( 'Start from:', 'helix' ) }</span>
								{ row.suggestions.map( ( s ) => (
									<button
										type="button"
										key={ s.source + s.text }
										className="hlx-f-a11y-fix__chip"
										onClick={ () => setValue( s.text ) }
										title={ SUGGESTION_SOURCES[ s.source ] || s.source }
									>
										<span className="hlx-f-a11y-fix__chip-src">{ SUGGESTION_SOURCES[ s.source ] || s.source }</span>
										{ s.text }
									</button>
								) ) }
							</div>
						) : (
							<p className="hlx-f-a11y-fix__muted">{ __( 'No usable hint in the file name or captions. Look at the image and describe it.', 'helix' ) }</p>
						) }
						<Input
							label={ sprintf( /* translators: %s: file name */ __( 'Alt text for %s', 'helix' ), row.file || __( 'this image', 'helix' ) ) }
							hideLabel
							value={ value }
							onChange={ setValue }
							placeholder={ __( 'What does the image show or do here?', 'helix' ) }
							help={
								len > MAX_ALT
									? sprintf( /* translators: %d: characters */ __( '%d characters. Shorter is easier to listen to; put details in a caption.', 'helix' ), len )
									: len
									? sprintf( /* translators: %d: characters */ __( '%d characters', 'helix' ), len )
									: __( 'Suggestions are guesses from the file name and nearby text. Check them against the image.', 'helix' )
							}
						/>
						<Stack direction="row" gap={ 2 } wrap>
							<Button size="sm" variant="primary" loading={ busy === 'save' } disabled={ ! len || !! busy || ! row.can_apply } onClick={ () => save( false ) }>
								{ __( 'Save', 'helix' ) }
							</Button>
							<Button size="sm" variant="secondary" loading={ busy === 'decorative' } disabled={ !! busy || ! row.can_apply } onClick={ () => save( true ) }>
								{ __( 'Decorative', 'helix' ) }
							</Button>
							<Button size="sm" variant="ghost" loading={ busy === 'ignored' } disabled={ !! busy } onClick={ () => setStatus( 'ignored' ) }>
								{ __( 'Ignore', 'helix' ) }
							</Button>
							{ row.edit_url ? (
								<Button size="sm" variant="ghost" iconRight="external" href={ row.edit_url } target="_blank" rel="noopener noreferrer">
									{ row.builder ? __( 'Edit in builder', 'helix' ) : __( 'Edit', 'helix' ) }
								</Button>
							) : null }
						</Stack>
						{ ! row.can_apply && row.builder ? (
							<p className="hlx-f-a11y-fix__muted">{ __( 'This page is built with a page builder: set the alt text in the builder or on the media item, so visitors see it.', 'helix' ) }</p>
						) : null }
					</>
				) : (
					<div className="hlx-f-a11y-fix__saved">
						{ row.alt_value ? <span>“{ row.alt_value }”</span> : null }
						{ row.updated_at ? (
							<span className="hlx-f-a11y-fix__muted">
								<RelativeTime date={ row.updated_at } />
							</span>
						) : null }
						{ row.status === 'ignored' ? (
							<Button size="sm" variant="ghost" disabled={ !! busy } onClick={ () => setStatus( 'restore' ) }>
								{ __( 'Restore', 'helix' ) }
							</Button>
						) : null }
					</div>
				) }
			</div>
		</li>
	);
}

export default function AltTab( { overview } ) {
	const shell = useShell();
	const [ view, setView ] = useState( 'open' );
	const [ source, setSource ] = useState( '' );
	const [ q, setQ ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const data = overview.data;
	const counts = data.images;
	const scan = data.scan;
	const query = { status: view, source, q, page, per_page: PER_PAGE };
	const list = useApi( () => request( '/a11y-fix/images', { query } ), [ JSON.stringify( query ) ] );
	const [ rows, setRows ] = useState( [] );

	useEffect( () => {
		if ( list.data ) {
			setRows( list.data.items );
		}
	}, [ list.data ] );

	const runner = useJob( scan.job, ( job ) => {
		overview.refetch();
		list.refetch();
		shell.bus.emit( 'refresh:/rating' );
		if ( job && job.status === 'done' ) {
			shell.toast.success( job.message || __( 'Alt text check finished.', 'helix' ) );
		} else if ( job && job.status === 'failed' ) {
			shell.toast.error( job.message || __( 'Alt text check failed.', 'helix' ) );
		}
	} );

	const start = () =>
		runner.start().catch( ( e ) => shell.toast.error( errorMessage( e ) ) );

	const onSaved = ( next ) => {
		setRows( ( prev ) => prev.map( ( r ) => ( r.id === next.id ? next : r ) ) );
		overview.refetch();
	};

	const neverRun = ! scan.last_run_finished && ! runner.running;
	const job = runner.job;

	return (
		<div className="hlx-f-a11y-fix__tab">
			<Grid min="160px" gap={ 3 }>
				<StatCard label={ __( 'Need alt text', 'helix' ) } value={ counts.open } icon="image" tone={ counts.missing ? 'warning' : 'neutral' } hint={ counts.empty ? sprintf( /* translators: %d: count */ __( '%d with an empty alt', 'helix' ), counts.empty ) : undefined } />
				<StatCard label={ __( 'Media library', 'helix' ) } value={ counts.media } icon="folder" tone="neutral" onClick={ () => { setSource( 'media' ); setView( 'open' ); setPage( 1 ); } } actionLabel={ __( 'Show media library images', 'helix' ) } />
				<StatCard label={ __( 'In content', 'helix' ) } value={ counts.content } icon="file-text" tone="neutral" onClick={ () => { setSource( 'content' ); setView( 'open' ); setPage( 1 ); } } actionLabel={ __( 'Show images in content', 'helix' ) } />
				<StatCard label={ __( 'Saved through Helix', 'helix' ) } value={ counts.fixed + counts.decorative } icon="check-circle" tone="success" />
			</Grid>

			<div className="hlx-f-a11y-fix__meta">
				<span>
					{ scan.last_run_finished ? (
						<>
							{ __( 'Last check', 'helix' ) } <RelativeTime date={ scan.last_run_finished } />
							{ ' · ' }
							{ sprintf(
								/* translators: 1: media images, 2: content items */
								__( '%1$d media images and %2$d published items read', 'helix' ),
								scan.media_checked,
								scan.content_checked
							) }
						</>
					) : (
						__( 'Not checked yet', 'helix' )
					) }
				</span>
				<span className="hlx-f-a11y-fix__muted">{ BUILT_IN }</span>
				<Button size="sm" variant="primary" icon={ runner.running ? undefined : 'play' } loading={ runner.running } disabled={ runner.running } onClick={ start }>
					{ runner.running ? __( 'Checking…', 'helix' ) : __( 'Check images', 'helix' ) }
				</Button>
			</div>

			{ runner.running && job ? (
				<Card aria-live="polite">
					<Stack direction="row" justify="space-between" align="center" gap={ 3 }>
						<strong>{ job.message || __( 'Starting…', 'helix' ) }</strong>
						<Button size="sm" variant="ghost" icon="stop" onClick={ () => runner.cancel() }>
							{ __( 'Stop', 'helix' ) }
						</Button>
					</Stack>
					<ProgressBar value={ job.percent || 0 } max={ 100 } label={ __( 'Alt text check progress', 'helix' ) } />
				</Card>
			) : null }
			{ runner.error ? (
				<Callout tone="danger" title={ __( 'Lost contact with the background check', 'helix' ) } action={ <Button size="sm" onClick={ runner.retry }>{ __( 'Retry', 'helix' ) }</Button> }>
					{ errorMessage( runner.error ) }
				</Callout>
			) : null }
			{ scan.capped ? (
				<Callout tone="warning" title={ __( 'Only the first 5,000 images in content are listed', 'helix' ) }>
					{ __( 'Fix these first, then check again to see the rest.', 'helix' ) }
				</Callout>
			) : null }

			<Card pad={ false }>
				<div className="hlx-f-a11y-fix__toolbar">
					<SegmentedControl
						label={ __( 'Which images', 'helix' ) }
						size="sm"
						value={ view }
						onChange={ ( v ) => { setView( v ); setPage( 1 ); } }
						options={ [
							{ value: 'open', label: __( 'To review', 'helix' ) },
							{ value: 'done', label: __( 'Done', 'helix' ) },
						] }
					/>
					<SegmentedControl
						label={ __( 'Where', 'helix' ) }
						size="sm"
						value={ source }
						onChange={ ( v ) => { setSource( v ); setPage( 1 ); } }
						options={ [
							{ value: '', label: __( 'All', 'helix' ) },
							{ value: 'media', label: __( 'Media library', 'helix' ) },
							{ value: 'content', label: __( 'Content', 'helix' ) },
						] }
					/>
					<SearchField label={ __( 'Search images', 'helix' ) } value={ q } onChange={ ( v ) => { setQ( v ); setPage( 1 ); } } placeholder={ __( 'File name or page', 'helix' ) } />
				</div>
				{ list.error && ! list.data ? <ErrorState error={ list.error } onRetry={ list.refetch } compact /> : null }
				{ list.loading && ! list.data ? (
					<div className="hlx-f-a11y-fix__pad">
						<Skeleton lines={ 6 } />
					</div>
				) : null }
				{ list.data && ! rows.length ? (
					neverRun ? (
						<EmptyState
							compact
							title={ __( 'No images checked yet', 'helix' ) }
							description={ __( 'The check reads the media library and published content in the background. It only reads; nothing is changed.', 'helix' ) }
							action={ <Button variant="primary" icon="play" onClick={ start }>{ __( 'Check images', 'helix' ) }</Button> }
						/>
					) : (
						<EmptyState
							compact
							illustration="success"
							title={ view === 'open' ? __( 'Every image has alt text', 'helix' ) : __( 'Nothing saved yet', 'helix' ) }
							description={ view === 'open' ? __( 'No image in this view needs alt text. New uploads are picked up on the next check.', 'helix' ) : __( 'Images you save, mark decorative or ignore are listed here.', 'helix' ) }
							action={ view === 'open' ? <Button onClick={ start }>{ __( 'Check again', 'helix' ) }</Button> : <Button onClick={ () => setView( 'open' ) }>{ __( 'Show images to review', 'helix' ) }</Button> }
						/>
					)
				) : null }
				{ rows.length ? (
					<ul className="hlx-f-a11y-fix__imgs" aria-label={ __( 'Images', 'helix' ) }>
						{ rows.map( ( r ) => (
							<ImageRow key={ r.id + ':' + r.status } row={ r } onSaved={ onSaved } onChanged={ () => list.refetch() } />
						) ) }
					</ul>
				) : null }
				{ list.data && list.data.pages > 1 ? (
					<div className="hlx-f-a11y-fix__pad">
						<Pagination page={ page } pages={ list.data.pages } total={ list.data.total } perPage={ PER_PAGE } onChange={ setPage } label={ __( 'Image pages', 'helix' ) } />
					</div>
				) : null }
			</Card>
			<p className="hlx-f-a11y-fix__muted">
				{ __( 'Tip: good alt text says what the image means on this page, not what it looks like in general. Logos: the company name. Links: where the link goes.', 'helix' ) }{ ' ' }
				<Link href="https://www.w3.org/WAI/tutorials/images/decision-tree/">{ __( 'W3C alt decision tree', 'helix' ) }</Link>
			</p>
		</div>
	);
}
