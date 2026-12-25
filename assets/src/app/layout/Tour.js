/**
 * First-run tour: 5 short steps pointing at the shell. Shown once per user
 * (helix/v1/me/preferences { onboarding_done }), with localStorage as a fallback
 * when that route is missing. Skippable at any step; restart from the palette.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Portal from '../../components/Portal';
import { Button } from '../../components/Button';
import { request, routeAvailable } from '../api';
import { setThemePreference } from '../theme';
import { bus } from '../bus';
import { brandName } from '../whiteLabel';

const LOCAL_KEY = 'helix-tour-done';

function steps() {
	return [
		{
			target: '.hlx-sidebar',
			title: sprintf(
				/* translators: %s: product name */
				__( 'Welcome to %s', 'helix' ),
				brandName()
			),
			text: __( 'Site care in one place: health, security, performance, SEO, accessibility and maintenance. Sections are grouped in the sidebar.', 'helix' ),
		},
		{
			target: '.hlx-topbar__actions .hlx-btn--primary',
			title: __( 'Run a scan', 'helix' ),
			text: __( 'A scan is read-only. It checks the site and lists what needs attention, ranked by severity.', 'helix' ),
		},
		{
			target: '.hlx-topbar__search',
			title: __( 'Jump anywhere', 'helix' ),
			text: __( 'Press Ctrl K (⌘ K on Mac) to search pages, commands and issues. Press ? for all shortcuts.', 'helix' ),
		},
		{
			target: '.hlx-topbar__ask',
			title: __( 'Ask Helix', 'helix' ),
			text: __( 'Get plain-language explanations and fix steps for any finding. Answers come from on-site checks, not an external service.', 'helix' ),
		},
		{
			target: '.hlx-topbar__actions',
			title: __( 'Stay informed', 'helix' ),
			text: __( 'Notifications collect new findings and alerts. WordPress notices from other plugins are moved here too, so they do not cover the app.', 'helix' ),
		},
	];
}

function markLocal() {
	try {
		window.localStorage.setItem( LOCAL_KEY, '1' );
	} catch ( e ) {}
}

function markDone() {
	try {
		window.localStorage.setItem( LOCAL_KEY, '1' );
	} catch ( e ) {}
	routeAvailable( '/me/preferences' ).then( ( ok ) => ok && request( '/me/preferences', { method: 'POST', data: { onboarding_done: true } } ).catch( () => {} ) );
}

export default function Tour() {
	const [ step, setStep ] = useState( -1 );
	const card = useRef( null );
	const list = steps();

	useEffect( () => {
		let alive = true;
		let local = false;
		try {
			local = window.localStorage.getItem( LOCAL_KEY ) === '1';
		} catch ( e ) {}
		let localTheme = null;
		try {
			localTheme = window.localStorage.getItem( 'helix-theme' );
		} catch ( e ) {}
		routeAvailable( '/me/preferences' ).then( ( ok ) => {
			if ( ! ok ) {
				if ( alive && ! local && ! navigator.webdriver ) {
					setStep( 0 );
				}
				return;
			}
			request( '/me/preferences' )
				.then( ( p ) => {
					if ( ! alive || ! p ) {
						return;
					}
					// Server-side theme preference applies when this browser has none.
					if ( ! localTheme && ( p.theme === 'light' || p.theme === 'dark' ) ) {
						setThemePreference( p.theme );
					}
					if ( p.onboarding_done ) {
						markLocal();
					} else if ( ! local && ! navigator.webdriver ) {
						setStep( 0 );
					}
				} )
				.catch( () => {} );
		} );
		const off = bus.on( 'tour:start', () => setStep( 0 ) );
		return () => {
			alive = false;
			off();
		};
	}, [] );

	useEffect( () => {
		document.querySelectorAll( '.hlx-tour-target' ).forEach( ( el ) => el.classList.remove( 'hlx-tour-target' ) );
		if ( step < 0 || ! list[ step ] ) {
			return undefined;
		}
		const el = document.querySelector( list[ step ].target );
		if ( el ) {
			el.classList.add( 'hlx-tour-target' );
		}
		const t = window.setTimeout( () => {
			const btn = card.current && card.current.querySelector( '[data-tour-next]' );
			if ( btn ) {
				btn.focus();
			}
		}, 30 );
		return () => window.clearTimeout( t );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ step ] );

	if ( step < 0 || ! list[ step ] ) {
		return null;
	}
	const finish = () => {
		document.querySelectorAll( '.hlx-tour-target' ).forEach( ( el ) => el.classList.remove( 'hlx-tour-target' ) );
		setStep( -1 );
		markDone();
	};
	const s = list[ step ];
	const last = step === list.length - 1;
	return (
		<Portal>
			<div
				ref={ card }
				className="hlx-tour"
				role="dialog"
				aria-modal="false"
				aria-labelledby="hlx-tour-title"
				onKeyDown={ ( e ) => {
					if ( e.key === 'Escape' ) {
						e.stopPropagation();
						finish();
					}
				} }
			>
				<div className="hlx-tour__step">
					{ sprintf(
						/* translators: 1: step number, 2: total steps */
						__( 'Step %1$d of %2$d', 'helix' ),
						step + 1,
						list.length
					) }
				</div>
				<h2 className="hlx-tour__title" id="hlx-tour-title">
					{ s.title }
				</h2>
				<p className="hlx-tour__text">{ s.text }</p>
				<div className="hlx-tour__foot">
					<div className="hlx-tour__dots" aria-hidden="true">
						{ list.map( ( _, i ) => (
							<span key={ i } className={ i === step ? 'is-on' : '' } />
						) ) }
					</div>
					<div style={ { display: 'flex', gap: 8 } }>
						<Button variant="ghost" size="sm" onClick={ finish }>
							{ last ? __( 'Close', 'helix' ) : __( 'Skip tour', 'helix' ) }
						</Button>
						{ step > 0 ? (
							<Button variant="secondary" size="sm" onClick={ () => setStep( step - 1 ) }>
								{ __( 'Back', 'helix' ) }
							</Button>
						) : null }
						<Button
							variant="primary"
							size="sm"
							data-tour-next=""
							onClick={ () => ( last ? finish() : setStep( step + 1 ) ) }
						>
							{ last ? __( 'Done', 'helix' ) : __( 'Next', 'helix' ) }
						</Button>
					</div>
				</div>
			</div>
		</Portal>
	);
}
