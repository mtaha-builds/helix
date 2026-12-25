/**
 * Renders overlays (drawer, modal, toasts) into a themed container attached to
 * <body>, so transforms/animations on cards never affect fixed positioning.
 */
import { createPortal } from '@wordpress/element';
import { resolvedTheme } from '../app/theme';
import { applyWhiteLabel } from '../app/whiteLabel';

let node = null;

export function portalNode() {
	if ( node && document.body.contains( node ) ) {
		return node;
	}
	node = document.getElementById( 'helix-portal' );
	if ( ! node ) {
		node = document.createElement( 'div' );
		node.id = 'helix-portal';
		node.className = 'hlx-root hlx-portal';
		applyWhiteLabel( node );
		document.body.appendChild( node );
	}
	node.setAttribute( 'data-hlx-theme', resolvedTheme() );
	return node;
}

export default function Portal( { children } ) {
	return createPortal( children, portalNode() );
}
