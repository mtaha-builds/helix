/**
 * One post: scorecard, writing-style signals, readability, structure, images and the text
 * with highlighted matches.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	Tag,
	ScoreRing,
	Callout,
	ErrorState,
	SkeletonCard,
	Skeleton,
	RelativeTime,
	CopyButton,
	Icon,
	Tooltip,
} from '../../components';
import { useApi, request, errorMessage } from '../../app';
import { useShell } from '../../app/shell';
import {
	FLAGS,
	FLAG_ORDER,
	BANDS,
	GRADES,
	LANGS,
	SIGNALS,
	HEADING_ISSUES,
	problemFlags,
} from './labels';

const SOURCES = {
	elementor: __( 'Elementor', 'helix' ),
	template: __( 'Theme template', 'helix' ),
	content: __( 'Editor', 'helix' ),
};

const MARKS = {
	phrase: { label: __( 'Stock phrase', 'helix' ), cls: 'phrase' },
	transition: {
		label: __( 'Opening transition', 'helix' ),
		cls: 'transition',
	},
	dash: { label: __( 'Em-dash', 'helix' ), cls: 'dash' },
	placeholder: { label: __( 'Placeholder', 'helix' ), cls: 'placeholder' },
	long: { label: __( 'Long sentence', 'helix' ), cls: 'long' },
};

function Row( { label, children, hint } ) {
	return (
		<div className="hlx-f-content-intel__kv">
			<dt>
				{ label }
				{ hint ? (
					<Tooltip content={ hint }>
						<span
							className="hlx-f-content-intel__hint"
							tabIndex={ 0 }
							aria-label={ hint }
						>
							<Icon name="help-circle" size={ 12 } />
						</span>
					</Tooltip>
				) : null }
			</dt>
			<dd>{ children }</dd>
		</div>
	);
}

function Checklist( { d } ) {
	const flags = d.flags || [];
	const items = FLAG_ORDER.filter(
		( f ) => f !== 'ai_possible' && f !== 'ai_likely'
	).map( ( f ) => ( {
		f,
		on: flags.indexOf( f ) !== -1,
	} ) );
	const bad = items.filter( ( i ) => i.on );
	return (
		<ul className="hlx-f-content-intel__checks">
			{ bad.map( ( i ) => (
				<li key={ i.f } className="is-bad">
					<Icon name="alert-circle" size={ 14 } />
					<span>{ FLAGS[ i.f ].long }</span>
				</li>
			) ) }
			{ bad.length === 0 ? (
				<li className="is-ok">
					<Icon name="check-circle" size={ 14 } />
					<span>{ __( 'No content problems found', 'helix' ) }</span>
				</li>
			) : null }
		</ul>
	);
}

function Signals( { ai, minWords } ) {
	if ( ! ai || ai.score === null ) {
		return (
			<p className="hlx-f-content-intel__muted">
				{ sprintf(
					/* translators: 1: words in the post, 2: minimum words */
					__(
						'Not estimated: %1$d words of body text (needs %2$d in English or French).',
						'helix'
					),
					ai ? ai.words : 0,
					minWords
				) }
			</p>
		);
	}
	const band = BANDS[ ai.band ] || BANDS.unlikely;
	return (
		<>
			<div className="hlx-f-content-intel__ai-head">
				<span className="hlx-f-content-intel__big">{ ai.score }</span>
				<span className="hlx-f-content-intel__muted">/ 100</span>
				<Tag tone={ band.tone }>{ band.label }</Tag>
			</div>
			<table className="hlx-f-content-intel__signals">
				<caption className="screen-reader-text">
					{ __( 'Writing-style signals', 'helix' ) }
				</caption>
				<thead>
					<tr>
						<th scope="col">{ __( 'Signal', 'helix' ) }</th>
						<th scope="col" className="is-num">
							{ __( 'Value', 'helix' ) }
						</th>
						<th scope="col">{ __( 'Strength', 'helix' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ Object.keys( SIGNALS ).map( ( k ) => {
						const s = ai.signals[ k ];
						if ( ! s ) {
							return null;
						}
						const pct = Math.round( ( s.strength || 0 ) * 100 );
						return (
							<tr
								key={ k }
								className={ pct >= 50 ? 'is-fired' : '' }
							>
								<th scope="row">
									<Tooltip content={ SIGNALS[ k ].help }>
										<span tabIndex={ 0 }>
											{ SIGNALS[ k ].label }
										</span>
									</Tooltip>
								</th>
								<td className="is-num">{ s.value }</td>
								<td>
									<span
										className="hlx-f-content-intel__meter"
										role="img"
										aria-label={ sprintf(
											/* translators: %d: percent */ __(
												'%d%% strength',
												'helix'
											),
											pct
										) }
									>
										<span style={ { width: pct + '%' } } />
									</span>
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
			{ ai.signals.phrases &&
			ai.signals.phrases.detail &&
			ai.signals.phrases.detail.length ? (
				<p className="hlx-f-content-intel__phrases">
					<span className="hlx-f-content-intel__muted">
						{ __( 'Phrases found:', 'helix' ) }{ ' ' }
					</span>
					{ ai.signals.phrases.detail.map( ( p ) => (
						<Tag key={ p } tone="neutral">
							{ p }
						</Tag>
					) ) }
				</p>
			) : null }
			<p className="hlx-f-content-intel__fine">
				{ __(
					'A writing-style estimate made on this site, not a verdict. People trigger these signals too, and edited machine text may trigger none. Use it to decide what to reread.',
					'helix'
				) }
			</p>
		</>
	);
}

function Highlighted( { segments } ) {
	const [ show, setShow ] = useState( {
		phrase: true,
		transition: true,
		dash: true,
		placeholder: true,
		long: true,
	} );
	const counts = {};
	( segments || [] ).forEach( ( s ) =>
		( s.runs || [] ).forEach( ( r ) => {
			if ( r.k ) {
				counts[ r.k ] = ( counts[ r.k ] || 0 ) + 1;
			}
		} )
	);
	if ( ! segments || ! segments.length ) {
		return (
			<p className="hlx-f-content-intel__muted">
				{ __( 'This post has no text to show.', 'helix' ) }
			</p>
		);
	}
	return (
		<>
			<div
				className="hlx-f-content-intel__legend"
				role="group"
				aria-label={ __( 'Highlight types', 'helix' ) }
			>
				{ Object.keys( MARKS ).map( ( k ) => (
					<button
						key={ k }
						type="button"
						aria-pressed={ show[ k ] }
						className={
							'hlx-f-content-intel__chip hlx-f-content-intel__mk--' +
							MARKS[ k ].cls +
							( show[ k ] ? ' is-on' : '' )
						}
						onClick={ () =>
							setShow( { ...show, [ k ]: ! show[ k ] } )
						}
						disabled={ ! counts[ k ] }
					>
						<span
							className="hlx-f-content-intel__swatch"
							aria-hidden="true"
						/>
						{ MARKS[ k ].label }
						<span className="hlx-f-content-intel__num">
							{ counts[ k ] || 0 }
						</span>
					</button>
				) ) }
			</div>
			<div className="hlx-f-content-intel__text">
				{ segments.map( ( s, i ) => {
					if ( s.type === 'truncated' ) {
						return (
							<p key={ i } className="hlx-f-content-intel__muted">
								{ __(
									'The rest of this long post is not shown.',
									'helix'
								) }
							</p>
						);
					}
					const runs = s.runs.map( ( r, j ) =>
						r.k && show[ r.k ] ? (
							<mark
								key={ j }
								className={
									'hlx-f-content-intel__mk hlx-f-content-intel__mk--' +
									MARKS[ r.k ].cls
								}
								title={ MARKS[ r.k ].label }
							>
								{ r.t }
							</mark>
						) : (
							<span key={ j }>{ r.t }</span>
						)
					);
					if ( s.type === 'h' ) {
						return (
							<div
								key={ i }
								className="hlx-f-content-intel__h"
								data-level={ 'H' + s.level }
							>
								<span
									className="hlx-f-content-intel__hl"
									aria-hidden="true"
								>
									{ 'H' + s.level }
								</span>
								<span>{ runs }</span>
							</div>
						);
					}
					return <p key={ i }>{ runs }</p>;
				} ) }
			</div>
		</>
	);
}

function DetailSkeleton() {
	return (
		<div className="hlx-f-content-intel__detail" aria-hidden="true">
			<Card>
				<Skeleton width="30%" height={ 14 } />
				<div style={ { height: 16 } } />
				{ [ 92, 100, 84, 96, 70, 88 ].map( ( w, i ) => (
					<div key={ i } style={ { marginBottom: 10 } }>
						<Skeleton width={ w + '%' } height={ 12 } />
					</div>
				) ) }
			</Card>
			<div className="hlx-f-content-intel__side">
				<SkeletonCard lines={ 4 } />
				<SkeletonCard lines={ 6 } />
			</div>
		</div>
	);
}

export default function ContentDetail( { routeParams = {} } ) {
	const shell = useShell();
	const id = parseInt( routeParams.id, 10 ) || 0;
	const {
		data: d,
		error,
		loading,
		refetch,
	} = useApi( () => request( '/content/posts/' + id ), [ id ] );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		shell.setPageTitle( d && d.title ? d.title : __( 'Content', 'helix' ) );
	}, [ d && d.title ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const back = { page: '/content', label: __( 'Content', 'helix' ) };

	if ( error ) {
		return (
			<div className="hlx-f-content-intel">
				<PageHeader title={ __( 'Content', 'helix' ) } back={ back } />
				<Card>
					<ErrorState error={ error } onRetry={ refetch } />
				</Card>
			</div>
		);
	}
	if ( loading && ! d ) {
		return (
			<div className="hlx-f-content-intel">
				<PageHeader title={ __( 'Loading…', 'helix' ) } back={ back } />
				<DetailSkeleton />
			</div>
		);
	}
	if ( ! d ) {
		return null;
	}

	const reanalyse = () => {
		setBusy( true );
		request( '/content/posts/' + id + '/reanalyse', { method: 'POST' } )
			.then( () => {
				shell.toast.success( __( 'Re-analysed and saved.', 'helix' ) );
				refetch();
			} )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};

	const det = d.details || {};
	const read = det.readability || {};
	const head = read.headings || {};
	const imgs = det.images || {};
	const fresh = det.freshness || {};
	const ph = det.placeholders || [];
	const problems = problemFlags( d.flags );

	return (
		<div className="hlx-f-content-intel">
			<PageHeader
				back={ back }
				title={ d.title || __( '(no title)', 'helix' ) }
				description={ [
					d.type_label,
					LANGS[ d.lang ] || d.lang,
					sprintf(
						/* translators: %s: number of words */ _n(
							'%s word',
							'%s words',
							d.words,
							'helix'
						),
						d.words.toLocaleString()
					),
					SOURCES[ d.source ] || SOURCES.content,
				].join( ' · ' ) }
				actions={
					<div className="hlx-f-content-intel__actions">
						<CopyButton
							text={ String( d.id ) }
							label={ __( 'Copy post ID', 'helix' ) }
						/>
						<Button
							icon="refresh"
							onClick={ reanalyse }
							loading={ busy }
							disabled={ busy }
						>
							{ __( 'Re-analyse', 'helix' ) }
						</Button>
						{ d.view_url ? (
							<Button
								href={ d.view_url }
								icon="external"
								target="_blank"
								rel="noopener noreferrer"
							>
								{ __( 'View', 'helix' ) }
							</Button>
						) : null }
						{ d.edit_url ? (
							<Button
								variant="primary"
								href={ d.edit_url }
								icon="pencil"
							>
								{ __( 'Edit post', 'helix' ) }
							</Button>
						) : null }
					</div>
				}
			/>
			<div className="hlx-f-content-intel__detail">
				<div className="hlx-f-content-intel__main">
					{ ph.length ? (
						<Callout
							tone="danger"
							title={ __( 'Placeholder content found', 'helix' ) }
						>
							<ul className="hlx-f-content-intel__ph">
								{ ph.map( ( h, i ) => (
									<li key={ i }>
										{ h.label }
										{ h.match ? (
											<code>{ h.match }</code>
										) : null }
										{ h.confidence === 'possible' ? (
											<Tag tone="neutral">
												{ __( 'possible', 'helix' ) }
											</Tag>
										) : null }
									</li>
								) ) }
							</ul>
						</Callout>
					) : null }
					{ d.duplicate ? (
						<Callout
							tone="warning"
							title={ sprintf(
								/* translators: %d: similarity percent */
								__(
									'About %d%% the same as another post',
									'helix'
								),
								d.duplicate.similarity
							) }
							action={
								<Button
									size="sm"
									onClick={ () =>
										shell.navigate(
											'/content/' + d.duplicate.id
										)
									}
								>
									{ __( 'Open it', 'helix' ) }
								</Button>
							}
						>
							{ sprintf(
								/* translators: 1: post title, 2: post ID */
								__( '%1$s (#%2$d)', 'helix' ),
								d.duplicate.title ||
									__( '(no title)', 'helix' ),
								d.duplicate.id
							) }
						</Callout>
					) : null }
					<Card>
						<CardHeader
							title={ __( 'Text', 'helix' ) }
							subtitle={ __(
								'As Helix reads it: editor or Elementor text, without shortcodes or scripts.',
								'helix'
							) }
						/>
						<Highlighted segments={ d.segments } />
					</Card>
				</div>
				<div className="hlx-f-content-intel__side">
					<Card>
						<CardHeader title={ __( 'Scorecard', 'helix' ) } />
						<div className="hlx-f-content-intel__sum-row">
							<ScoreRing score={ d.score } size={ 64 } />
							<div className="hlx-f-content-intel__sum-text">
								<div className="hlx-f-content-intel__muted">
									{ problems.length
										? sprintf(
												/* translators: %d: number of problems */ _n(
													'%d problem',
													'%d problems',
													problems.length,
													'helix'
												),
												problems.length
											)
										: __( 'No problems', 'helix' ) }
								</div>
								{ d.scanned ? (
									<div className="hlx-f-content-intel__fine">
										{ __(
											'Duplicate check from the scan',
											'helix'
										) }{ ' ' }
										<RelativeTime date={ d.scanned } />
									</div>
								) : null }
							</div>
						</div>
						<Checklist d={ d } />
					</Card>
					<Card>
						<CardHeader
							title={ __( 'Writing-style estimate', 'helix' ) }
							actions={
								<Tag tone="neutral">
									{ __( 'Estimate', 'helix' ) }
								</Tag>
							}
						/>
						<Signals
							ai={ det.ai }
							minWords={
								d.thresholds ? d.thresholds.min_words_ai : 150
							}
						/>
					</Card>
					<Card>
						<CardHeader title={ __( 'Readability', 'helix' ) } />
						<dl className="hlx-f-content-intel__dl">
							<Row
								label={
									read.formula === 'kandel-moles'
										? __( 'Kandel–Moles', 'helix' )
										: __( 'Flesch reading ease', 'helix' )
								}
								hint={ __(
									'0–100, higher is easier. Syllables are estimated.',
									'helix'
								) }
							>
								{ read.score === null ||
								read.score === undefined
									? '–'
									: read.score }{ ' ' }
								<span className="hlx-f-content-intel__muted">
									{ GRADES[ read.grade ] || '' }
								</span>
							</Row>
							<Row label={ __( 'Sentences', 'helix' ) }>
								{ read.sentences || 0 }
							</Row>
							<Row label={ __( 'Average sentence', 'helix' ) }>
								{ sprintf(
									/* translators: %s: words */ __(
										'%s words',
										'helix'
									),
									read.avg_sentence || 0
								) }
							</Row>
							<Row
								label={ sprintf(
									/* translators: %d: words */ __(
										'Over %d words',
										'helix'
									),
									read.long_at || 25
								) }
							>
								{ ( read.long_sentences || 0 ) +
									' (' +
									Math.round(
										( read.long_ratio || 0 ) * 100
									) +
									'%)' }
							</Row>
							{ read.passive_ratio !== null &&
							read.passive_ratio !== undefined ? (
								<Row
									label={ __( 'Passive voice', 'helix' ) }
									hint={ __(
										'Pattern-based (English only); some matches are adjectives.',
										'helix'
									) }
								>
									{ Math.round( read.passive_ratio * 100 ) +
										'%' }
								</Row>
							) : null }
						</dl>
					</Card>
					<Card>
						<CardHeader
							title={ __( 'Structure and media', 'helix' ) }
						/>
						<dl className="hlx-f-content-intel__dl">
							<Row label={ __( 'Headings', 'helix' ) }>
								{ head.count || 0 }
							</Row>
							{ ( head.issues || [] ).map( ( i ) => (
								<Row
									key={ i }
									label={
										<span className="is-bad">
											{ HEADING_ISSUES[ i ] || i }
										</span>
									}
								>
									{ i === 'skipped_level' && head.skips
										? head.skips.join( ', ' )
										: '' }
								</Row>
							) ) }
							<Row label={ __( 'Images', 'helix' ) }>
								{ imgs.total || 0 }
							</Row>
							<Row label={ __( 'Without alt text', 'helix' ) }>
								<span
									className={
										imgs.missing_alt ? 'is-bad' : ''
									}
								>
									{ imgs.missing_alt || 0 }
								</span>
							</Row>
							{ det.featured !== null &&
							det.featured !== undefined ? (
								<Row label={ __( 'Featured image', 'helix' ) }>
									{ det.featured ? (
										__( 'Set', 'helix' )
									) : (
										<span className="is-bad">
											{ __( 'Missing', 'helix' ) }
										</span>
									) }
								</Row>
							) : null }
							<Row label={ __( 'Last updated', 'helix' ) }>
								{ d.modified ? (
									<RelativeTime date={ d.modified } />
								) : (
									'–'
								) }
							</Row>
							{ fresh.years && fresh.years.length ? (
								<Row
									label={ __( 'Old year mentions', 'helix' ) }
								>
									<span className="is-bad">
										{ fresh.years.join( ', ' ) }
									</span>
								</Row>
							) : null }
						</dl>
						{ imgs.samples && imgs.samples.length ? (
							<p className="hlx-f-content-intel__fine">
								{ __( 'Missing alt:', 'helix' ) }{ ' ' }
								{ imgs.samples.join( ', ' ) }
							</p>
						) : null }
						{ head.outline && head.outline.length ? (
							<ol
								className="hlx-f-content-intel__outline"
								aria-label={ __( 'Heading outline', 'helix' ) }
							>
								{ head.outline.map( ( h, i ) => (
									<li
										key={ i }
										style={ {
											paddingInlineStart:
												( Math.max( 1, h.level ) - 1 ) *
												12,
										} }
									>
										<span className="hlx-f-content-intel__hl">
											{ 'H' + h.level }
										</span>{ ' ' }
										{ h.text }
									</li>
								) ) }
							</ol>
						) : null }
					</Card>
				</div>
			</div>
		</div>
	);
}
