/**
 * Built-in writing helper: extractive meta descriptions, title variants and readability hints.
 * Rules inside Helix only; no AI service. Apply buttons ask for confirmation and are undoable.
 */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Callout,
	Card,
	CardHeader,
	CopyButton,
	DataTable,
	EmptyState,
	ErrorState,
	Grid,
	SearchField,
	SegmentedControl,
	Skeleton,
	Stack,
	StatCard,
	Textarea,
	Input,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import { setParams } from '../../app/router';
import { BUILT_IN, FLESCH_BANDS, META_SOURCES, TITLE_SOURCES } from './labels';

function LengthMeter( { length, min, max } ) {
	const tone = length < min ? 'warning' : length > max ? 'danger' : 'success';
	const label =
		length < min
			? __( 'short', 'helix' )
			: length > max
			? __( 'too long, may be cut off', 'helix' )
			: __( 'good length', 'helix' );
	return (
		<Badge tone={ tone } size="sm">
			{ sprintf( /* translators: 1: characters, 2: verdict */ __( '%1$d characters, %2$s', 'helix' ), length, label ) }
		</Badge>
	);
}

function Suggestions( { items, sources, min, max, onApply, applyLabel, canApply } ) {
	if ( ! items.length ) {
		return <p className="hlx-f-a11y-fix__muted">{ __( 'Not enough complete sentences on the page to build a suggestion.', 'helix' ) }</p>;
	}
	return (
		<ul className="hlx-f-a11y-fix__suggestions">
			{ items.map( ( s, i ) => (
				<li key={ i }>
					<p className="hlx-f-a11y-fix__suggestion-text">{ s.text }</p>
					<Stack direction="row" gap={ 2 } wrap align="center">
						<LengthMeter length={ s.length } min={ min } max={ max } />
						<span className="hlx-f-a11y-fix__muted">{ sources[ s.source ] || s.source }</span>
						<span className="hlx-f-a11y-fix__spacer" />
						<CopyButton text={ s.text } label={ __( 'Copy', 'helix' ) } copiedLabel={ __( 'Copied', 'helix' ) } showLabel size="sm" />
						{ onApply && canApply ? (
							<Button size="sm" variant="secondary" onClick={ () => onApply( s.text ) }>
								{ applyLabel }
							</Button>
						) : null }
					</Stack>
				</li>
			) ) }
		</ul>
	);
}

function Readability( { r } ) {
	const band = r.flesch_band ? FLESCH_BANDS[ r.flesch_band ] : null;
	const hardCols = [
		{ key: 'word', label: __( 'Word or phrase', 'helix' ), primary: true },
		{ key: 'simpler', label: __( 'Simpler', 'helix' ) },
		{ key: 'count', label: __( 'Times', 'helix' ), numeric: true, width: '80px' },
	];
	return (
		<Card>
			<CardHeader
				title={ __( 'Readability', 'helix' ) }
				subtitle={ r.rules === 'full' ? __( 'Plain-English rules (estimated)', 'helix' ) : __( 'Basic rules for this language: sentence and paragraph length only', 'helix' ) }
				icon="type"
			/>
			<Grid min="140px" gap={ 3 }>
				<StatCard label={ __( 'Words', 'helix' ) } value={ r.words } icon="file-text" tone="neutral" hint={ r.reading_minutes ? sprintf( /* translators: %d: minutes */ _n( 'about %d min read', 'about %d min read', r.reading_minutes, 'helix' ), r.reading_minutes ) : undefined } />
				<StatCard label={ __( 'Average sentence', 'helix' ) } value={ r.avg_sentence } suffix={ __( 'words', 'helix' ) } icon="list" tone={ r.avg_sentence > 20 ? 'warning' : 'neutral' } hint={ __( 'Aim for 15 to 20', 'helix' ) } />
				<StatCard label={ __( 'Long sentences', 'helix' ) } value={ r.long_count } icon="alert-triangle" tone={ r.long_share > 25 ? 'warning' : 'neutral' } hint={ sprintf( /* translators: %d: word limit */ __( 'over %d words', 'helix' ), r.long_limit ) } />
				{ r.rules === 'full' ? (
					<StatCard label={ __( 'Passive voice (possible)', 'helix' ) } value={ r.passive_count } icon="rotate-ccw" tone={ r.passive_share > 10 ? 'warning' : 'neutral' } hint={ sprintf( /* translators: %d: percent */ __( '%d%% of sentences', 'helix' ), r.passive_share ) } />
				) : null }
				{ r.flesch !== null && r.flesch !== undefined ? (
					<StatCard label={ __( 'Reading ease (estimated)', 'helix' ) } value={ r.flesch } icon="gauge" tone={ band ? band.tone : 'neutral' } hint={ band ? band.label : undefined } />
				) : null }
			</Grid>
			{ r.long_sentences.length ? (
				<details className="hlx-f-a11y-fix__details">
					<summary>{ __( 'Long sentences: split each into two', 'helix' ) }</summary>
					<ul className="hlx-f-a11y-fix__quotes">
						{ r.long_sentences.map( ( s, i ) => (
							<li key={ i }>
								<span>{ s.text }</span> <Badge tone="warning" size="sm">{ sprintf( /* translators: %d: words */ __( '%d words', 'helix' ), s.words ) }</Badge>
							</li>
						) ) }
					</ul>
				</details>
			) : null }
			{ r.passive.length ? (
				<details className="hlx-f-a11y-fix__details">
					<summary>{ __( 'Possible passive voice: say who does what', 'helix' ) }</summary>
					<ul className="hlx-f-a11y-fix__quotes">
						{ r.passive.map( ( s, i ) => (
							<li key={ i }>
								<span>{ s.text }</span>{ ' ' }
								{ s.phrases.map( ( p ) => (
									<Badge key={ p } tone="info" size="sm">
										{ p }
									</Badge>
								) ) }
							</li>
						) ) }
					</ul>
				</details>
			) : null }
			{ r.hard_words.length ? (
				<details className="hlx-f-a11y-fix__details">
					<summary>{ __( 'Hard words with simpler alternatives', 'helix' ) }</summary>
					<DataTable caption={ __( 'Hard words and simpler alternatives', 'helix' ) } columns={ hardCols } rows={ r.hard_words } rowKey={ ( w ) => w.word } density="compact" />
				</details>
			) : null }
			{ r.long_paragraphs.length ? (
				<details className="hlx-f-a11y-fix__details">
					<summary>{ __( 'Long paragraphs: break them up', 'helix' ) }</summary>
					<ul className="hlx-f-a11y-fix__quotes">
						{ r.long_paragraphs.map( ( p, i ) => (
							<li key={ i }>
								<span>{ p.text }</span> <Badge tone="warning" size="sm">{ sprintf( /* translators: %d: words */ __( '%d words', 'helix' ), p.words ) }</Badge>
							</li>
						) ) }
					</ul>
				</details>
			) : null }
			{ ! r.long_sentences.length && ! r.passive.length && ! r.hard_words.length && ! r.long_paragraphs.length && r.words ? (
				<p className="hlx-f-a11y-fix__muted">{ __( 'No readability hints. Short sentences and plain words throughout.', 'helix' ) }</p>
			) : null }
		</Card>
	);
}

function Results( { data, onApplied } ) {
	const shell = useShell();
	const post = data.post;
	const target = data.meta_target;
	const limits = data.limits;

	const apply = async ( field, value ) => {
		const where = field === 'title' ? __( 'the page title', 'helix' ) : target.kind === 'excerpt' ? __( 'the excerpt', 'helix' ) : sprintf( /* translators: %s: plugin */ __( 'the %s meta description', 'helix' ), target.label );
		const ok = await shell.confirm( {
			title: field === 'title' ? __( 'Replace the title?', 'helix' ) : __( 'Save this description?', 'helix' ),
			message: (
				<>
					<p>
						<strong>“{ value }”</strong>
					</p>
					<p>{ sprintf( /* translators: %s: where */ __( 'Helix saves this text to %s. You can undo it from Changes.', 'helix' ), where ) }</p>
				</>
			),
			confirmLabel: __( 'Save', 'helix' ),
		} );
		if ( ! ok ) {
			return;
		}
		request( '/a11y-fix/writer/apply', { method: 'POST', data: { post_id: post.id, field, value, confirm: true } } )
			.then( ( res ) => {
				onApplied( res.analysis );
				shell.undoToast( __( 'Saved.', 'helix' ), () =>
					request( '/a11y-fix/undo/' + res.log_id, { method: 'POST' } )
						.then( () => request( '/a11y-fix/writer/analyze', { query: { post_id: post.id } } ).then( onApplied ) )
						.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
				);
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) );
	};

	return (
		<div className="hlx-f-a11y-fix__tab">
			{ data.post ? (
				<Stack direction="row" gap={ 2 } wrap align="center">
					<strong>{ post.title }</strong>
					<span className="hlx-f-a11y-fix__muted">{ post.type }</span>
					{ post.source === 'elementor' ? <Badge tone="info" size="sm">{ __( 'Text read from the page builder', 'helix' ) }</Badge> : null }
					<span className="hlx-f-a11y-fix__spacer" />
					{ post.view_url ? (
						<Button size="sm" variant="ghost" iconRight="external" href={ post.view_url } target="_blank" rel="noopener noreferrer">
							{ __( 'View', 'helix' ) }
						</Button>
					) : null }
					{ post.edit_url ? (
						<Button size="sm" variant="ghost" iconRight="external" href={ post.edit_url } target="_blank" rel="noopener noreferrer">
							{ __( 'Edit', 'helix' ) }
						</Button>
					) : null }
				</Stack>
			) : null }
			<div className="hlx-f-a11y-fix__writer-grid">
				<Card>
					<CardHeader title={ __( 'Meta description', 'helix' ) } subtitle={ sprintf( /* translators: 1: min, 2: max */ __( 'Sentences from the page, %1$d to %2$d characters', 'helix' ), limits.meta_min, limits.meta_max ) } icon="search" />
					{ target ? (
						<p className="hlx-f-a11y-fix__muted">
							{ target.kind === 'none'
								? target.label
									? sprintf( /* translators: %s: plugin */ __( '%s stores descriptions in its own table, so Helix does not save there. Copy a suggestion into it.', 'helix' ), target.label )
									: __( 'No place to save a description for this type. Copy a suggestion into your SEO tool.', 'helix' )
								: target.current
								? sprintf( /* translators: 1: where, 2: current text */ __( 'Now (%1$s): “%2$s”', 'helix' ), target.label, target.current )
								: sprintf( /* translators: %s: where */ __( 'Nothing set in %s yet.', 'helix' ), target.label ) }
						</p>
					) : null }
					<Suggestions items={ data.meta } sources={ META_SOURCES } min={ limits.meta_min } max={ limits.meta_max } canApply={ post && post.can_edit && target && target.kind !== 'none' } applyLabel={ __( 'Use this', 'helix' ) } onApply={ post ? ( v ) => apply( 'meta', v ) : null } />
				</Card>
				<Card>
					<CardHeader title={ __( 'Title', 'helix' ) } subtitle={ sprintf( /* translators: 1: min, 2: max */ __( 'Built from words already on the page, %1$d to %2$d characters', 'helix' ), limits.title_min, limits.title_max ) } icon="type" />
					{ post ? (
						<p className="hlx-f-a11y-fix__muted">
							{ __( 'Now:', 'helix' ) } “{ post.title }” <LengthMeter length={ post.title_len } min={ limits.title_min } max={ limits.title_max } />
						</p>
					) : null }
					<Suggestions items={ data.titles } sources={ TITLE_SOURCES } min={ limits.title_min } max={ limits.title_max } canApply={ post && post.can_edit } applyLabel={ __( 'Use as title', 'helix' ) } onApply={ post ? ( v ) => apply( 'title', v ) : null } />
				</Card>
			</div>
			<Readability r={ data.readability } />
		</div>
	);
}

function PostPicker( { onPick } ) {
	const [ q, setQ ] = useState( '' );
	const list = useApi( () => request( '/a11y-fix/writer/posts', { query: { q } } ), [ q ] );
	const items = ( list.data && list.data.items ) || [];
	return (
		<Card>
			<SearchField label={ __( 'Find a published page or post', 'helix' ) } value={ q } onChange={ setQ } placeholder={ __( 'Search by title', 'helix' ) } />
			{ list.error && ! list.data ? <ErrorState error={ list.error } onRetry={ list.refetch } compact /> : null }
			{ list.loading && ! list.data ? <Skeleton lines={ 5 } /> : null }
			{ list.data && ! items.length ? (
				<EmptyState compact illustration="search" title={ __( 'Nothing found', 'helix' ) } description={ __( 'Try another word from the title.', 'helix' ) } action={ <Button onClick={ () => setQ( '' ) }>{ __( 'Show recent', 'helix' ) }</Button> } />
			) : null }
			{ items.length ? (
				<ul className="hlx-f-a11y-fix__picker" aria-label={ q ? __( 'Search results', 'helix' ) : __( 'Recently updated', 'helix' ) }>
					{ items.map( ( p ) => (
						<li key={ p.id }>
							<button type="button" onClick={ () => onPick( p.id ) }>
								<span>{ p.title || __( '(no title)', 'helix' ) }</span>
								<span className="hlx-f-a11y-fix__muted">{ p.type }</span>
							</button>
						</li>
					) ) }
				</ul>
			) : null }
		</Card>
	);
}

function PasteMode() {
	const shell = useShell();
	const [ title, setTitle ] = useState( '' );
	const [ text, setText ] = useState( '' );
	const [ res, setRes ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const run = () => {
		setBusy( true );
		request( '/a11y-fix/writer/text', { method: 'POST', data: { title, text } } )
			.then( setRes )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};
	return (
		<div className="hlx-f-a11y-fix__tab">
			<Card>
				<Input label={ __( 'Title (optional)', 'helix' ) } value={ title } onChange={ setTitle } />
				<Textarea label={ __( 'Text to check', 'helix' ) } value={ text } onChange={ setText } rows={ 8 } help={ __( 'Checked on this server with Helix’s own rules and not stored.', 'helix' ) } />
				<Stack direction="row" justify="flex-end">
					<Button variant="primary" loading={ busy } disabled={ busy || text.trim().length < 20 } onClick={ run }>
						{ __( 'Check text', 'helix' ) }
					</Button>
				</Stack>
			</Card>
			{ res ? <Results data={ { ...res, post: null, meta_target: null } } onApplied={ () => {} } /> : null }
		</div>
	);
}

export default function WriterTab( { params } ) {
	const postId = parseInt( params.post, 10 ) || 0;
	const mode = params.mode === 'paste' ? 'paste' : 'post';
	const [ override, setOverride ] = useState( null );
	const analysis = useApi( () => ( postId ? request( '/a11y-fix/writer/analyze', { query: { post_id: postId } } ) : Promise.resolve( null ) ), [ postId ] );
	const data = override && override.post && override.post.id === postId ? override : analysis.data;

	return (
		<div className="hlx-f-a11y-fix__tab">
			<Callout tone="neutral" title={ BUILT_IN }>
				{ __( 'Suggestions are picked from the page’s own sentences and headings with fixed rules. Helix does not write new text and sends nothing to any service. Always read a suggestion before using it.', 'helix' ) }
			</Callout>
			<SegmentedControl
				label={ __( 'What to check', 'helix' ) }
				value={ mode }
				onChange={ ( v ) => setParams( { mode: v === 'paste' ? 'paste' : undefined, post: undefined } ) }
				options={ [
					{ value: 'post', label: __( 'A published page', 'helix' ) },
					{ value: 'paste', label: __( 'Paste text', 'helix' ) },
				] }
			/>
			{ mode === 'paste' ? <PasteMode /> : null }
			{ mode === 'post' && ! postId ? <PostPicker onPick={ ( id ) => setParams( { post: String( id ) } ) } /> : null }
			{ mode === 'post' && postId ? (
				<>
					<Stack direction="row">
						<Button size="sm" variant="ghost" icon="arrow-left" onClick={ () => setParams( { post: undefined } ) }>
							{ __( 'Choose another page', 'helix' ) }
						</Button>
					</Stack>
					{ analysis.error && ! data ? <ErrorState error={ analysis.error } onRetry={ analysis.refetch } /> : null }
					{ analysis.loading && ! data ? (
						<Card>
							<Skeleton lines={ 8 } />
						</Card>
					) : null }
					{ data ? <Results data={ data } onApplied={ setOverride } /> : null }
				</>
			) : null }
		</div>
	);
}
