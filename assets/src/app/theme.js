/**
 * Light / dark theme. Preference ('system' | 'light' | 'dark') is stored in
 * localStorage; 'system' follows prefers-color-scheme.
 */
import { useEffect, useState } from '@wordpress/element';

const KEY = 'helix-theme';
const listeners = new Set();

function readPreference() {
	try {
		const v = window.localStorage.getItem( KEY );
		return v === 'light' || v === 'dark' ? v : 'system';
	} catch ( e ) {
		return 'system';
	}
}

function systemTheme() {
	return window.matchMedia &&
		window.matchMedia( '(prefers-color-scheme: dark)' ).matches
		? 'dark'
		: 'light';
}

let preference = readPreference();

export function resolvedTheme() {
	return preference === 'system' ? systemTheme() : preference;
}

export function applyTheme() {
	const theme = resolvedTheme();
	document.querySelectorAll( '.hlx-root' ).forEach( ( el ) => {
		el.setAttribute( 'data-hlx-theme', theme );
	} );
	// The wp-admin canvas below the app follows the theme too.
	if ( document.body ) {
		document.body.classList.toggle( 'hlx-body-dark', theme === 'dark' );
	}
	return theme;
}

export function setThemePreference( next ) {
	preference = next === 'light' || next === 'dark' ? next : 'system';
	try {
		if ( preference === 'system' ) {
			window.localStorage.removeItem( KEY );
		} else {
			window.localStorage.setItem( KEY, preference );
		}
	} catch ( e ) {}
	applyTheme();
	listeners.forEach( ( fn ) => fn() );
}

if ( window.matchMedia ) {
	const mq = window.matchMedia( '(prefers-color-scheme: dark)' );
	const onChange = () => {
		if ( preference === 'system' ) {
			applyTheme();
			listeners.forEach( ( fn ) => fn() );
		}
	};
	if ( mq.addEventListener ) {
		mq.addEventListener( 'change', onChange );
	} else if ( mq.addListener ) {
		mq.addListener( onChange );
	}
}

export function useTheme() {
	const [ , force ] = useState( 0 );
	useEffect( () => {
		const fn = () => force( ( n ) => n + 1 );
		listeners.add( fn );
		return () => listeners.delete( fn );
	}, [] );
	const theme = resolvedTheme();
	return {
		theme,
		preference,
		setPreference: setThemePreference,
		toggle: () => setThemePreference( theme === 'dark' ? 'light' : 'dark' ),
	};
}
