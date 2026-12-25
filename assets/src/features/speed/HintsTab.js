/**
 * Resource hints manager: preconnect, dns-prefetch, prefetch and preload.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Card, CardHeader, Button, IconButton, Input, Select, Checkbox, EmptyState, Callout, Stack } from '../../components';
import { request, errorMessage } from '../../app';
import { useSpeed } from './parts';

const TYPES = [
	{ value: 'preconnect', label: __( 'Preconnect', 'helix' ) },
	{ value: 'dns-prefetch', label: __( 'DNS prefetch', 'helix' ) },
	{ value: 'preload', label: __( 'Preload', 'helix' ) },
	{ value: 'prefetch', label: __( 'Prefetch', 'helix' ) },
];

const AS = [
	{ value: '', label: __( '(none)', 'helix' ) },
	{ value: 'font', label: __( 'Font', 'helix' ) },
	{ value: 'style', label: __( 'Stylesheet', 'helix' ) },
	{ value: 'script', label: __( 'Script', 'helix' ) },
	{ value: 'image', label: __( 'Image', 'helix' ) },
	{ value: 'fetch', label: __( 'Fetch', 'helix' ) },
	{ value: 'document', label: __( 'Document', 'helix' ) },
];

const MAX = 20;

export default function HintsTab() {
	const { draft, set, shell } = useSpeed();
	const hints = Array.isArray( draft.hints ) ? draft.hints : [];
	const [ suggestions, setSuggestions ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const update = ( i, patch ) => set( 'hints', hints.map( ( h, j ) => ( j === i ? { ...h, ...patch } : h ) ) );
	const remove = ( i ) => set( 'hints', hints.filter( ( h, j ) => j !== i ) );
	const add = ( h = { type: 'preconnect', href: '', as: '', crossorigin: false } ) => {
		if ( hints.length >= MAX ) {
			shell.toast.info( __( 'Keep hints to a handful: 20 is the limit.', 'helix' ) );
			return;
		}
		set( 'hints', [ ...hints, h ] );
	};

	const suggest = () => {
		setBusy( true );
		request( '/speed/hints/suggest' )
			.then( ( res ) => setSuggestions( res.items || [] ) )
			.catch( ( e ) => shell.toast.error( errorMessage( e ) ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<div className="hlx-f-speed__tab">
			<Card>
				<CardHeader
					title={ __( 'Resource hints', 'helix' ) }
					subtitle={ __( 'Tell the browser early about files and servers it will need. Use a few, well chosen: too many hints compete with the page itself.', 'helix' ) }
					level={ 3 }
					actions={
						<Stack direction="row" gap={ 2 }>
							<Button variant="secondary" size="sm" icon="search" loading={ busy } disabled={ busy } onClick={ suggest }>
								{ __( 'Suggest from home page', 'helix' ) }
							</Button>
							<Button variant="secondary" size="sm" icon="plus" onClick={ () => add() }>
								{ __( 'Add hint', 'helix' ) }
							</Button>
						</Stack>
					}
				/>
				<dl className="hlx-f-speed__glossary">
					<dt>{ __( 'Preconnect', 'helix' ) }</dt>
					<dd>{ __( 'Opens the connection to another server early, for example fonts.gstatic.com. Best for 1–3 servers used on every page.', 'helix' ) }</dd>
					<dt>{ __( 'DNS prefetch', 'helix' ) }</dt>
					<dd>{ __( 'A lighter version of preconnect for servers used later on the page.', 'helix' ) }</dd>
					<dt>{ __( 'Preload', 'helix' ) }</dt>
					<dd>{ __( 'Downloads a file needed right away (a font, the hero image) with high priority. Needs a type.', 'helix' ) }</dd>
					<dt>{ __( 'Prefetch', 'helix' ) }</dt>
					<dd>{ __( 'Downloads a file likely needed on the next page, when the browser is idle.', 'helix' ) }</dd>
				</dl>

				{ suggestions ? (
					<Callout tone="info" title={ __( 'Suggestions', 'helix' ) }>
						{ suggestions.length ? (
							<ul className="hlx-f-speed__suggest">
								{ suggestions.map( ( s ) => (
									<li key={ s.href }>
										<code>{ s.href }</code>
										<Button
											size="sm"
											variant="ghost"
											icon="plus"
											onClick={ () => {
												add( { type: s.type, href: s.href, as: '', crossorigin: !! s.crossorigin } );
												setSuggestions( suggestions.filter( ( x ) => x.href !== s.href ) );
											} }
										>
											{ __( 'Add preconnect', 'helix' ) }
										</Button>
									</li>
								) ) }
							</ul>
						) : (
							__( 'No third-party servers found on the home page, or they already have a hint.', 'helix' )
						) }
					</Callout>
				) : null }

				{ hints.length ? (
					<ul className="hlx-f-speed__hints" aria-label={ __( 'Resource hints', 'helix' ) }>
						{ hints.map( ( h, i ) => (
							<li key={ i } className="hlx-f-speed__hint">
								<Select label={ __( 'Type', 'helix' ) } value={ h.type } onChange={ ( v ) => update( i, { type: v } ) } options={ TYPES } />
								<Input
									label={ __( 'Address', 'helix' ) }
									value={ h.href }
									onChange={ ( v ) => update( i, { href: v } ) }
									placeholder={ h.type === 'preload' ? 'https://example.com/fonts/inter.woff2' : 'https://fonts.gstatic.com' }
								/>
								{ h.type === 'preload' || h.type === 'prefetch' ? (
									<Select
										label={ __( 'File type', 'helix' ) }
										value={ h.as || '' }
										onChange={ ( v ) => update( i, { as: v } ) }
										options={ AS }
										error={ h.type === 'preload' && ! h.as ? __( 'Required for preload', 'helix' ) : undefined }
									/>
								) : (
									<span />
								) }
								<Checkbox label={ __( 'Cross-origin', 'helix' ) } checked={ !! h.crossorigin } onChange={ ( v ) => update( i, { crossorigin: v } ) } />
								<IconButton icon="trash" label={ __( 'Remove hint', 'helix' ) } variant="ghost" onClick={ () => remove( i ) } />
							</li>
						) ) }
					</ul>
				) : (
					<EmptyState
						compact
						title={ __( 'No hints yet', 'helix' ) }
						description={ __( 'Start with “Suggest from home page”: it lists the outside servers your pages already load files from.', 'helix' ) }
						action={
							<Button icon="search" onClick={ suggest } loading={ busy }>
								{ __( 'Suggest from home page', 'helix' ) }
							</Button>
						}
					/>
				) }
				<p className="hlx-f-speed__muted">
					{ __( 'Hints follow “Apply to visitors” like the other options: they appear in the preview first. Fonts are always preloaded with crossorigin, as browsers require.', 'helix' ) }
				</p>
			</Card>
		</div>
	);
}
