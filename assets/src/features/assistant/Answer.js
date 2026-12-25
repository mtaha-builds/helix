/**
 * Renders one Ask Helix answer (structured blocks from POST /assistant/ask).
 */
import { __ } from '@wordpress/i18n';
import {
	Icon,
	SeverityBadge,
	CodeBlock,
	Callout,
	Tag,
	CopyButton,
} from '../../components';
import { pillarLabel } from './util';

/**
 * Plain-text version of an answer (for copy).
 *
 * @param {Object} answer Answer.
 * @return {string} Text.
 */
export function answerToText( answer ) {
	const out = [];
	( answer.blocks || [] ).forEach( ( b ) => {
		if ( b.title ) {
			out.push( b.title );
		}
		if ( b.text ) {
			out.push( b.text );
		}
		if ( b.type === 'code' ) {
			out.push( b.code );
		}
		( b.items || [] ).forEach( ( it, i ) => {
			if ( typeof it === 'string' ) {
				out.push( ( b.type === 'steps' ? i + 1 + '. ' : '- ' ) + it );
			} else if ( Array.isArray( it ) ) {
				out.push( it[ 0 ] + ': ' + it[ 1 ] );
			} else if ( it && it.number ) {
				out.push( '- ' + it.number + ' ' + it.title );
			} else if ( it && it.title ) {
				out.push( '- ' + it.title );
			}
		} );
		out.push( '' );
	} );
	return out.join( '\n' ).trim();
}

function Block( { block, onNavigate } ) {
	switch ( block.type ) {
		case 'text':
			return <p className="hlx-f-assistant__p">{ block.text }</p>;
		case 'section':
			return (
				<div className="hlx-f-assistant__section">
					<h4>{ block.title }</h4>
					<p>{ block.text }</p>
				</div>
			);
		case 'list':
			return (
				<div className="hlx-f-assistant__section">
					{ block.title ? <h4>{ block.title }</h4> : null }
					<ul>
						{ block.items.map( ( it, i ) => (
							<li key={ i }>{ it }</li>
						) ) }
					</ul>
				</div>
			);
		case 'steps':
			return (
				<div className="hlx-f-assistant__section">
					{ block.title ? <h4>{ block.title }</h4> : null }
					<ol className="hlx-f-assistant__steps">
						{ block.items.map( ( it, i ) => (
							<li key={ i }>{ it }</li>
						) ) }
					</ol>
				</div>
			);
		case 'stats':
			return (
				<dl className="hlx-f-assistant__stats">
					{ block.items.map( ( it, i ) => (
						<div key={ i }>
							<dt>{ it[ 0 ] }</dt>
							<dd>{ it[ 1 ] }</dd>
						</div>
					) ) }
				</dl>
			);
		case 'issues':
			return (
				<div className="hlx-f-assistant__section">
					{ block.title ? <h4>{ block.title }</h4> : null }
					<ul className="hlx-f-assistant__rows">
						{ block.items.map( ( it ) => (
							<li key={ it.id }>
								<button
									type="button"
									className="hlx-f-assistant__row"
									onClick={ () =>
										onNavigate( 'issues', { issue: it.id } )
									}
								>
									<SeverityBadge
										severity={ it.severity }
										size="sm"
									/>
									<span className="hlx-f-assistant__num">
										{ it.number }
									</span>
									<span className="hlx-f-assistant__rowtitle">
										{ it.title }
									</span>
									<Icon name="chevron-right" size={ 16 } />
								</button>
							</li>
						) ) }
					</ul>
				</div>
			);
		case 'guides':
			return (
				<div className="hlx-f-assistant__section">
					{ block.title ? <h4>{ block.title }</h4> : null }
					<ul className="hlx-f-assistant__rows">
						{ block.items.map( ( it ) => (
							<li key={ it.code }>
								<button
									type="button"
									className="hlx-f-assistant__row"
									onClick={ () =>
										onNavigate( '/guides', {
											code: it.code,
										} )
									}
								>
									<Icon name="bookmark" size={ 16 } />
									<span className="hlx-f-assistant__rowtitle">
										{ it.title }
										<small>{ pillarLabel( it.pillar ) }</small>
									</span>
									<Icon name="chevron-right" size={ 16 } />
								</button>
							</li>
						) ) }
					</ul>
				</div>
			);
		case 'code':
			return (
				<CodeBlock
					code={ block.code }
					language={ block.language }
					maxHeight={ 200 }
				/>
			);
		case 'markdown':
			return (
				<CodeBlock
					code={ block.text }
					language="markdown"
					maxHeight={ 280 }
					label={ __( 'Client summary (Markdown)', 'helix' ) }
				/>
			);
		case 'note':
			return (
				<Callout tone="neutral" className="hlx-f-assistant__note">
					{ block.text }
				</Callout>
			);
		default:
			return null;
	}
}

export default function Answer( { answer, onNavigate, onAsk } ) {
	const links = answer.links || [];
	const sources = answer.sources || [];
	return (
		<div className="hlx-f-assistant__answer">
			{ answer.unsure ? (
				<Tag tone="warning" icon="help-circle">
					{ __( 'Not sure', 'helix' ) }
				</Tag>
			) : null }
			{ ( answer.blocks || [] ).map( ( b, i ) => (
				<Block key={ i } block={ b } onNavigate={ onNavigate } />
			) ) }
			{ links.length ? (
				<div className="hlx-f-assistant__links">
					{ links.map( ( l, i ) =>
						l.href ? (
							<a
								key={ i }
								href={ l.href }
								target="_blank"
								rel="noopener noreferrer"
								className="hlx-f-assistant__link"
							>
								{ l.label }
								<Icon name="external" size={ 16 } />
								<span className="screen-reader-text">
									{ __( '(opens in a new tab)', 'helix' ) }
								</span>
							</a>
						) : (
							<button
								key={ i }
								type="button"
								className="hlx-f-assistant__link"
								onClick={ () =>
									onNavigate( l.path, l.params || {} )
								}
							>
								{ l.label }
								<Icon name="arrow-right" size={ 16 } />
							</button>
						)
					) }
				</div>
			) : null }
			<div className="hlx-f-assistant__meta">
				{ sources.length ? (
					<span>
						{ __( 'Based on:', 'helix' ) }{ ' ' }
						{ sources.map( ( s ) => s.label ).join( ' · ' ) }
					</span>
				) : (
					<span />
				) }
				<CopyButton
					text={ () => answerToText( answer ) }
					label={ __( 'Copy answer', 'helix' ) }
				/>
			</div>
			{ onAsk && ( answer.followups || [] ).length ? (
				<div className="hlx-f-assistant__chips">
					{ answer.followups.map( ( q ) => (
						<button
							key={ q }
							type="button"
							className="hlx-f-assistant__chip"
							onClick={ () => onAsk( q ) }
						>
							{ q }
						</button>
					) ) }
				</div>
			) : null }
		</div>
	);
}
