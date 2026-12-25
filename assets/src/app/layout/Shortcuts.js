/**
 * Global keyboard shortcuts (never while typing in a field):
 *   g o  overview     g i  issues     g s  scan      g t  settings
 *   /    focus the page search (or open the palette)
 *   ?    this list     Esc  closes overlays (handled by each overlay)
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Modal from '../../components/Modal';
import { Kbd } from '../../components/Kit';
import { navigate } from '../router';
import { bus } from '../bus';

const GO = {
	o: 'dashboard',
	i: 'issues',
	s: 'scan',
	m: 'monitoring',
	r: 'reports',
	t: 'settings',
};

export function isTyping( e ) {
	const t = e.target;
	if ( ! t || ! t.tagName ) {
		return false;
	}
	const tag = t.tagName.toLowerCase();
	return (
		tag === 'input' ||
		tag === 'textarea' ||
		tag === 'select' ||
		t.isContentEditable ||
		!! ( t.closest && t.closest( '[role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"]' ) )
	);
}

export const SHORTCUTS = [
	{ keys: 'mod+k', label: __( 'Search or jump to…', 'helix' ) },
	{ keys: [ 'g', 'o' ], label: __( 'Go to overview', 'helix' ) },
	{ keys: [ 'g', 'i' ], label: __( 'Go to issues', 'helix' ) },
	{ keys: [ 'g', 's' ], label: __( 'Go to scan', 'helix' ) },
	{ keys: [ 'g', 'm' ], label: __( 'Go to monitoring', 'helix' ) },
	{ keys: [ 'g', 'r' ], label: __( 'Go to reports', 'helix' ) },
	{ keys: [ 'g', 't' ], label: __( 'Go to settings', 'helix' ) },
	{ keys: [ '/' ], label: __( 'Search on this page', 'helix' ) },
	{ keys: [ '?' ], label: __( 'Show keyboard shortcuts', 'helix' ) },
	{ keys: 'esc', label: __( 'Close dialog, drawer or menu', 'helix' ) },
];

export default function Shortcuts() {
	const [ open, setOpen ] = useState( false );
	useEffect( () => {
		let pendingG = 0;
		const onKey = ( e ) => {
			if ( e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || isTyping( e ) ) {
				return;
			}
			const k = e.key;
			if ( pendingG && Date.now() - pendingG < 1200 ) {
				pendingG = 0;
				const dest = GO[ String( k ).toLowerCase() ];
				if ( dest ) {
					e.preventDefault();
					navigate( dest );
				}
				return;
			}
			if ( k === 'g' ) {
				pendingG = Date.now();
				return;
			}
			if ( k === '?' ) {
				e.preventDefault();
				setOpen( true );
				return;
			}
			if ( k === '/' ) {
				const root = document.getElementById( 'hlx-main' );
				const field = root && root.querySelector( '[role="search"] input, input[type="search"]' );
				e.preventDefault();
				if ( field ) {
					field.focus();
				} else {
					bus.emit( 'palette:open' );
				}
			}
		};
		document.addEventListener( 'keydown', onKey );
		const off = bus.on( 'shortcuts:open', () => setOpen( true ) );
		return () => {
			document.removeEventListener( 'keydown', onKey );
			off();
		};
	}, [] );
	return (
		<Modal
			open={ open }
			onClose={ () => setOpen( false ) }
			title={ __( 'Keyboard shortcuts', 'helix' ) }
			size="sm"
		>
			<dl className="hlx-shortcuts">
				{ SHORTCUTS.map( ( s ) => [
					<dt key={ s.label + 'dt' }>{ s.label }</dt>,
					<dd key={ s.label + 'dd' }>
						<Kbd keys={ s.keys } />
					</dd>,
				] ) }
			</dl>
		</Modal>
	);
}
