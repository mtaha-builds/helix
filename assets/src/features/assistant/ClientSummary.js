/**
 * Client summary: a plain-language write-up generated from the site's Helix data.
 * Editable; the edited draft stays in this browser (localStorage) only.
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	PageHeader,
	Card,
	CardHeader,
	Button,
	Textarea,
	CopyButton,
	EmptyState,
	ErrorState,
	Skeleton,
	RelativeTime,
	Callout,
} from '../../components';
import { useApi, request } from '../../app';
import { useShell } from '../../app/shell';
import { DISCLAIMER } from './util';
import './style.scss';

const DRAFT = 'helix-client-summary-draft';

function readDraft() {
	try {
		const raw = window.localStorage.getItem( DRAFT );
		const d = raw ? JSON.parse( raw ) : null;
		return d && typeof d.text === 'string' ? d : null;
	} catch ( e ) {
		return null;
	}
}

function writeDraft( d ) {
	try {
		if ( d ) {
			window.localStorage.setItem( DRAFT, JSON.stringify( d ) );
		} else {
			window.localStorage.removeItem( DRAFT );
		}
	} catch ( e ) {}
}

/** Minimal Markdown preview: #, ##, "- " lists and paragraphs (text only, no HTML). */
function Preview( { text } ) {
	const out = [];
	let list = null;
	const flush = () => {
		if ( list ) {
			out.push(
				<ul key={ 'l' + out.length }>
					{ list.map( ( t, i ) => (
						<li key={ i }>{ t }</li>
					) ) }
				</ul>
			);
			list = null;
		}
	};
	String( text || '' )
		.split( '\n' )
		.forEach( ( line ) => {
			const l = line.trimEnd();
			if ( /^[-*] /.test( l ) ) {
				list = list || [];
				list.push( l.slice( 2 ) );
				return;
			}
			flush();
			if ( ! l.trim() ) {
				return;
			}
			if ( l.startsWith( '## ' ) ) {
				out.push( <h3 key={ out.length }>{ l.slice( 3 ) }</h3> );
			} else if ( l.startsWith( '# ' ) ) {
				out.push( <h2 key={ out.length }>{ l.slice( 2 ) }</h2> );
			} else {
				out.push( <p key={ out.length }>{ l }</p> );
			}
		} );
	flush();
	return <div className="hlx-f-assistant__preview">{ out }</div>;
}

function toPlain( md ) {
	return String( md || '' )
		.replace( /^#+ /gm, '' )
		.replace( /^- /gm, '• ' );
}

export default function ClientSummaryPage() {
	const shell = useShell();
	const { data, error, loading, refetch } = useApi(
		() => request( '/assistant/summary' ),
		[]
	);
	const [ text, setText ] = useState( null );
	const [ edited, setEdited ] = useState( false );

	useEffect( () => {
		shell.setPageTitle( __( 'Client summary', 'helix' ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	useEffect( () => {
		if ( data && data.has_scan && text === null ) {
			const d = readDraft();
			if ( d && d.text ) {
				setText( d.text );
				setEdited( true );
			} else {
				setText( data.markdown );
			}
		}
	}, [ data ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const onChange = ( v ) => {
		setText( v );
		setEdited( true );
		writeDraft( { text: v, at: new Date().toISOString() } );
	};

	const reset = async () => {
		const ok = await shell.confirm( {
			title: __( 'Discard your edits?', 'helix' ),
			message: __(
				'The summary goes back to the version generated from the latest Helix data.',
				'helix'
			),
			confirmLabel: __( 'Discard edits', 'helix' ),
			danger: true,
		} );
		if ( ok ) {
			const prev = text;
			writeDraft( null );
			setEdited( false );
			setText( data.markdown );
			shell.undoToast( __( 'Edits discarded', 'helix' ), () => {
				onChange( prev );
			} );
		}
	};

	const download = () => {
		const blob = new window.Blob( [ text || '' ], {
			type: 'text/markdown;charset=utf-8',
		} );
		const url = window.URL.createObjectURL( blob );
		const a = document.createElement( 'a' );
		a.href = url;
		a.download = 'site-health-summary.md';
		document.body.appendChild( a );
		a.click();
		a.remove();
		window.setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
	};

	let body;
	if ( loading && ! data ) {
		body = (
			<div className="hlx-f-assistant__split">
				<Card>
					<Skeleton lines={ 10 } />
				</Card>
				<Card>
					<Skeleton height={ 20 } width="60%" />
					<Skeleton lines={ 8 } />
				</Card>
			</div>
		);
	} else if ( error ) {
		body = (
			<Card>
				<ErrorState error={ error } onRetry={ refetch } />
			</Card>
		);
	} else if ( data && ! data.has_scan ) {
		body = (
			<Card>
				<EmptyState
					title={ __( 'No scan yet', 'helix' ) }
					description={ __(
						'The summary is written from a finished scan. Run one first; it only reads the site.',
						'helix'
					) }
					action={
						<Button variant="primary" to="scan">
							{ __( 'Run a scan', 'helix' ) }
						</Button>
					}
				/>
			</Card>
		);
	} else {
		body = (
			<div className="hlx-f-assistant__split">
				<Card>
					<CardHeader
						title={ __( 'Edit', 'helix' ) }
						subtitle={
							edited
								? __( 'Edited — saved in this browser only', 'helix' )
								: __( 'Generated from the latest Helix data', 'helix' )
						}
						actions={
							edited ? (
								<Button variant="ghost" size="sm" onClick={ reset }>
									{ __( 'Discard edits', 'helix' ) }
								</Button>
							) : null
						}
					/>
					<Textarea
						label={ __( 'Summary (Markdown)', 'helix' ) }
						hideLabel
						mono
						rows={ 22 }
						value={ text || '' }
						onChange={ onChange }
					/>
				</Card>
				<Card>
					<CardHeader
						title={ __( 'Preview', 'helix' ) }
						subtitle={
							data && data.generated_at ? (
								<>
									{ __( 'Data as of', 'helix' ) }{ ' ' }
									<RelativeTime date={ data.generated_at } />
								</>
							) : null
						}
					/>
					<Preview text={ text } />
				</Card>
			</div>
		);
	}

	const ready = data && data.has_scan && text !== null;
	return (
		<div className="hlx-f-assistant hlx-f-assistant__page">
			<PageHeader
				title={ __( 'Client summary', 'helix' ) }
				description={ __(
					'A short, plain-language summary of the site’s health for clients or managers. Edit it before sending.',
					'helix'
				) }
				actions={
					ready ? (
						<>
							<CopyButton
								text={ () => text }
								label={ __( 'Copy Markdown', 'helix' ) }
								showLabel
								size="md"
							/>
							<CopyButton
								text={ () => toPlain( text ) }
								label={ __( 'Copy as plain text', 'helix' ) }
								showLabel
								size="md"
							/>
							<Button variant="secondary" icon="download" onClick={ download }>
								{ __( 'Download .md', 'helix' ) }
							</Button>
						</>
					) : null
				}
			/>
			{ ready && edited ? (
				<Callout tone="info" className="hlx-f-assistant__callout">
					{ __(
						'You are seeing your edited draft. Newer scan data is not merged into it; discard edits to regenerate.',
						'helix'
					) }
				</Callout>
			) : null }
			{ body }
			<p className="hlx-f-assistant__foot">{ DISCLAIMER }</p>
		</div>
	);
}
