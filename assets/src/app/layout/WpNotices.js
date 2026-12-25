/**
 * Moves WordPress admin notices printed above the app into a drawer, so the
 * full-bleed app is not pushed around. Nothing is removed: the original
 * nodes are re-parented into the drawer body (their own dismiss buttons and
 * scripts keep working).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Icon from '../../components/Icon';
import Drawer from '../../components/Drawer';

const SELECTOR =
	'#wpbody-content > .notice, #wpbody-content > .updated, #wpbody-content > .error, #wpbody-content > .update-nag, #wpbody-content > div > .notice';

export default function WpNotices() {
	const [ nodes, setNodes ] = useState( [] );
	const [ open, setOpen ] = useState( false );
	const holder = useRef( null );
	useEffect( () => {
		const root = document.getElementById( 'helix-root' );
		const found = Array.from( document.querySelectorAll( SELECTOR ) ).filter(
			( el ) => ! ( root && root.contains( el ) ) && ! el.closest( '.hlx-root' )
		);
		if ( ! found.length ) {
			return;
		}
		const box = document.createElement( 'div' );
		box.className = 'hlx-wpnotices__store';
		found.forEach( ( el ) => box.appendChild( el ) );
		holder.current = box;
		setNodes( found );
	}, [] );
	const attach = ( el ) => {
		if ( el && holder.current && holder.current.parentNode !== el ) {
			el.appendChild( holder.current );
		}
	};
	if ( ! nodes.length ) {
		return null;
	}
	const label = sprintf(
		/* translators: %d: number of notices */
		__( 'WordPress notices (%d)', 'helix' ),
		nodes.length
	);
	return (
		<>
			<button
				type="button"
				className="hlx-topbar__icon hlx-topbar__wpnotices"
				onClick={ () => setOpen( true ) }
				aria-label={ label }
				title={ label }
			>
				<Icon name="inbox" size={ 16 } />
				<span className="hlx-topbar__count">{ nodes.length }</span>
			</button>
			<Drawer
				open={ open }
				onClose={ () => setOpen( false ) }
				title={ __( 'WordPress notices', 'helix' ) }
				subtitle={ __( 'Messages from WordPress and other plugins, moved here so they do not cover Helix.', 'helix' ) }
				width={ 520 }
			>
				<div className="hlx-wpnotices" ref={ attach } />
			</Drawer>
		</>
	);
}
