/**
 * Entry: mounts <App/> into #helix-root (data-page selects the page).
 */
import './app/publicPath';
import { createRoot, render } from '@wordpress/element';
import App from './app/App';
import { initRouter } from './app/router';
import { applyTheme } from './app/theme';
import { applyWhiteLabel } from './app/whiteLabel';
import { installJsErrorCapture } from './app/jsErrors';
import './styles/main.scss';

function mount() {
	const root = document.getElementById( 'helix-root' );
	if ( ! root ) {
		return;
	}
	if ( ! root.classList.contains( 'hlx-root' ) ) {
		root.classList.add( 'hlx-root' );
	}
	const data = window.helixData || {};
	document.body.classList.add( 'hlx-admin-body' );
	initRouter( root.getAttribute( 'data-page' ) || data.page );
	applyTheme();
	applyWhiteLabel( root );
	installJsErrorCapture();
	if ( createRoot ) {
		createRoot( root ).render( <App /> );
	} else {
		render( <App />, root );
	}
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount );
} else {
	mount();
}
