/**
 * Ask Helix: a drawer opened by the 'open-assistant' bus event (Ctrl/⌘K command,
 * top bar button, "Explain this issue"). Answers are built on this site, no external AI.
 */
import { useEffect, useRef, useState, useCallback } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Drawer,
	Button,
	IconButton,
	Icon,
	Skeleton,
	Kbd,
} from '../../components';
import { request, errorMessage } from '../../app';
import { bus } from '../../app/bus';
import { useShell } from '../../app/shell';
import Answer from './Answer';
import { DISCLAIMER } from './util';
import './style.scss';

const MAX = 500;
const STORE = 'helix-assistant-thread';

function loadThread() {
	try {
		const raw = window.sessionStorage.getItem( STORE );
		const list = raw ? JSON.parse( raw ) : [];
		return Array.isArray( list )
			? list
					.slice( -30 )
					.filter( ( m ) => m && m.id && m.status !== 'loading' )
			: [];
	} catch ( e ) {
		return [];
	}
}

function saveThread( list ) {
	try {
		window.sessionStorage.setItem(
			STORE,
			JSON.stringify( list.slice( -30 ) )
		);
	} catch ( e ) {}
}

let seq = 0;
const nextId = () => {
	seq += 1;
	return Date.now() + '-' + seq;
};

export default function AssistantPanel() {
	const shell = useShell();
	const [ open, setOpen ] = useState( false );
	const [ thread, setThread ] = useState( loadThread );
	const [ input, setInput ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ suggestions, setSuggestions ] = useState( null );
	const listRef = useRef( null );
	const inputRef = useRef( null );

	useEffect( () => saveThread( thread ), [ thread ] );

	const scrollDown = () =>
		window.requestAnimationFrame( () => {
			if ( listRef.current ) {
				listRef.current.scrollTop = listRef.current.scrollHeight;
			}
		} );

	const ask = useCallback(
		( question, ctx = {} ) => {
			const q = String( question || '' ).trim().slice( 0, MAX );
			if ( ! q && ! ctx.issueId ) {
				return;
			}
			const id = nextId();
			const label =
				q ||
				( ctx.number
					? sprintf(
							/* translators: %s: issue number */
							__( 'Explain %s', 'helix' ),
							ctx.number
					  )
					: __( 'Explain this issue', 'helix' ) );
			setThread( ( t ) => [
				...t,
				{ id, question: label, ctx, status: 'loading' },
			] );
			setInput( '' );
			setBusy( true );
			scrollDown();
			request( '/assistant/ask', {
				method: 'POST',
				data: { question: q, issue_id: ctx.issueId || 0 },
			} )
				.then( ( answer ) =>
					setThread( ( t ) =>
						t.map( ( m ) =>
							m.id === id ? { ...m, status: 'done', answer } : m
						)
					)
				)
				.catch( ( err ) =>
					setThread( ( t ) =>
						t.map( ( m ) =>
							m.id === id
								? {
										...m,
										status: 'error',
										error: errorMessage(
											err,
											__(
												'Helix could not answer.',
												'helix'
											)
										),
								  }
								: m
						)
					)
				)
				.finally( () => {
					setBusy( false );
					scrollDown();
				} );
		},
		[]
	);

	useEffect( () => {
		const onOpen = ( detail ) => {
			setOpen( true );
			const d = detail || {};
			if ( d.issueId ) {
				ask( '', { issueId: d.issueId, number: d.number } );
			} else if ( d.question ) {
				ask( d.question );
			}
			window.setTimeout( () => {
				if ( inputRef.current ) {
					inputRef.current.focus();
				}
			}, 60 );
		};
		return bus.on( 'open-assistant', onOpen );
	}, [ ask ] );

	useEffect( () => {
		if ( open && suggestions === null ) {
			request( '/assistant/suggestions' )
				.then( ( r ) => setSuggestions( r.items || [] ) )
				.catch( () => setSuggestions( [] ) );
		}
		if ( open ) {
			scrollDown();
		}
	}, [ open ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const navigateTo = ( path, params ) => {
		setOpen( false );
		shell.navigate( path, params || {} );
	};

	const retry = ( m ) => {
		setThread( ( t ) => t.filter( ( x ) => x.id !== m.id ) );
		ask( m.ctx && m.ctx.issueId ? '' : m.question, m.ctx || {} );
	};

	const onKeyDown = ( e ) => {
		if ( e.key === 'Enter' && ! e.shiftKey && ! e.isComposing ) {
			e.preventDefault();
			if ( ! busy ) {
				ask( input );
			}
		}
	};

	const clear = () => {
		const prev = thread;
		setThread( [] );
		if ( shell.undoToast && prev.length ) {
			shell.undoToast( __( 'Conversation cleared', 'helix' ), () =>
				setThread( prev )
			);
		}
	};

	const empty = thread.length === 0;

	return (
		<Drawer
			open={ open }
			onClose={ () => setOpen( false ) }
			title={ __( 'Ask Helix', 'helix' ) }
			subtitle={ DISCLAIMER }
			width={ 480 }
			className="hlx-f-assistant hlx-f-assistant__drawer"
			footer={
				<form
					className="hlx-f-assistant__composer"
					onSubmit={ ( e ) => {
						e.preventDefault();
						if ( ! busy ) {
							ask( input );
						}
					} }
				>
					<label
						htmlFor="hlx-assistant-input"
						className="screen-reader-text"
					>
						{ __( 'Your question', 'helix' ) }
					</label>
					<textarea
						id="hlx-assistant-input"
						ref={ inputRef }
						rows={ 2 }
						maxLength={ MAX }
						value={ input }
						placeholder={ __(
							'Ask about this site, an issue number, or how to fix something…',
							'helix'
						) }
						onChange={ ( e ) => setInput( e.target.value ) }
						onKeyDown={ onKeyDown }
						aria-describedby="hlx-assistant-hint"
					/>
					<div className="hlx-f-assistant__composer-row">
						<span
							id="hlx-assistant-hint"
							className="hlx-f-assistant__hint"
						>
							<Kbd keys="enter" /> { __( 'to send', 'helix' ) }
							{ input.length > MAX - 80 ? (
								<span className="hlx-f-assistant__count">
									{ input.length } / { MAX }
								</span>
							) : null }
						</span>
						<span className="hlx-f-assistant__actions">
							{ ! empty ? (
								<IconButton
									icon="trash"
									label={ __( 'Clear conversation', 'helix' ) }
									onClick={ clear }
									size="sm"
									variant="ghost"
								/>
							) : null }
							<Button
								type="submit"
								variant="primary"
								size="sm"
								loading={ busy }
								disabled={ busy || ! input.trim() }
							>
								{ __( 'Ask', 'helix' ) }
							</Button>
						</span>
					</div>
				</form>
			}
		>
			<div
				className="hlx-f-assistant__log"
				ref={ listRef }
				role="log"
				aria-live="polite"
				aria-busy={ busy }
			>
				{ empty ? (
					<div className="hlx-f-assistant__intro">
						<p>
							{ __(
								'Ask a question about this site. Helix answers from its latest scan, open issues, rating and built-in fix guides, and says so when it is not sure.',
								'helix'
							) }
						</p>
						<p className="hlx-f-assistant__intro-label">
							{ __( 'Try', 'helix' ) }
						</p>
						{ suggestions === null ? (
							<div className="hlx-f-assistant__chips">
								<Skeleton width={ 160 } height={ 28 } />
								<Skeleton width={ 120 } height={ 28 } />
								<Skeleton width={ 140 } height={ 28 } />
							</div>
						) : (
							<div className="hlx-f-assistant__chips">
								{ ( suggestions.length
									? suggestions
									: [ __( 'What can you do?', 'helix' ) ]
								).map( ( q ) => (
									<button
										key={ q }
										type="button"
										className="hlx-f-assistant__chip"
										onClick={ () => ask( q ) }
									>
										{ q }
									</button>
								) ) }
							</div>
						) }
					</div>
				) : null }
				{ thread.map( ( m ) => (
					<div key={ m.id } className="hlx-f-assistant__turn">
						<div className="hlx-f-assistant__q">
							<span className="screen-reader-text">
								{ __( 'You asked:', 'helix' ) }
							</span>
							{ m.question }
						</div>
						{ m.status === 'loading' ? (
							<div
								className="hlx-f-assistant__answer"
								aria-label={ __( 'Looking it up', 'helix' ) }
							>
								<Skeleton lines={ 3 } />
							</div>
						) : null }
						{ m.status === 'error' ? (
							<div className="hlx-f-assistant__answer hlx-f-assistant__error">
								<Icon name="alert-circle" size={ 16 } />
								<span>{ m.error }</span>
								<Button
									size="sm"
									variant="secondary"
									onClick={ () => retry( m ) }
								>
									{ __( 'Retry', 'helix' ) }
								</Button>
							</div>
						) : null }
						{ m.status === 'done' && m.answer ? (
							<Answer
								answer={ m.answer }
								onNavigate={ navigateTo }
								onAsk={ busy ? null : ask }
							/>
						) : null }
					</div>
				) ) }
			</div>
		</Drawer>
	);
}
