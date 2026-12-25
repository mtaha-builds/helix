/*! Helix consent banner. No external requests. */
( function () {
	'use strict';
	var C = window.helixConsentConfig;
	if ( ! C || ! document.querySelector ) {
		return;
	}
	var CATS = [ 'preferences', 'statistics', 'marketing' ];
	var LETTER = { preferences: 'p', statistics: 's', marketing: 'm' };
	var T = C.text;
	var root, dialog, lastFocus;

	function read() {
		var m = document.cookie.match( /(?:^|; )helix_consent=([^;]*)/ );
		if ( ! m ) {
			return null;
		}
		var p = decodeURIComponent( m[ 1 ] ).split( '.' );
		if ( p.length < 3 || parseInt( p[ 0 ], 10 ) !== C.version ) {
			return null;
		}
		var allowed = {};
		CATS.forEach( function ( c ) {
			allowed[ c ] = p[ 1 ].indexOf( LETTER[ c ] ) > -1;
		} );
		return { allowed: allowed, id: p[ 2 ], choice: p[ 3 ] || 'custom' };
	}

	function newId() {
		var a = new Uint8Array( 16 );
		( window.crypto || window.msCrypto ).getRandomValues( a );
		return Array.prototype.map.call( a, function ( b ) {
			return ( '0' + b.toString( 16 ) ).slice( -2 );
		} ).join( '' );
	}

	function write( allowed, choice ) {
		var prev = read();
		var id = prev ? prev.id : newId();
		var letters = CATS.filter( function ( c ) {
			return allowed[ c ];
		} ).map( function ( c ) {
			return LETTER[ c ];
		} ).join( '' ) || 'n';
		var v = C.version + '.' + letters + '.' + id + '.' + choice;
		var secure = location.protocol === 'https:' ? '; Secure' : '';
		document.cookie = 'helix_consent=' + encodeURIComponent( v ) + '; Max-Age=' + C.expiryDays * 86400 + '; Path=/; SameSite=Lax' + secure;
		return id;
	}

	function gtagUpdate( a ) {
		if ( ! C.consentMode || typeof window.gtag !== 'function' ) {
			return;
		}
		var g = function ( k ) {
			return a[ k ] ? 'granted' : 'denied';
		};
		window.gtag( 'consent', 'update', {
			analytics_storage: g( 'statistics' ),
			ad_storage: g( 'marketing' ),
			ad_user_data: g( 'marketing' ),
			ad_personalization: g( 'marketing' ),
			personalization_storage: g( 'preferences' ),
		} );
	}

	function unblock( a ) {
		var nodes = document.querySelectorAll( 'script[type="text/plain"][data-helix-category]' );
		Array.prototype.forEach.call( nodes, function ( old ) {
			var cat = old.getAttribute( 'data-helix-category' );
			if ( ! a[ cat ] ) {
				return;
			}
			var s = document.createElement( 'script' );
			Array.prototype.forEach.call( old.attributes, function ( at ) {
				if ( at.name !== 'type' && at.name !== 'data-helix-category' && at.name !== 'data-helix-type' ) {
					s.setAttribute( at.name, at.value );
				}
			} );
			var t = old.getAttribute( 'data-helix-type' );
			if ( t ) {
				s.type = t;
			}
			if ( ! old.src ) {
				s.text = old.text;
			}
			old.parentNode.replaceChild( s, old );
		} );
		Array.prototype.forEach.call( document.querySelectorAll( 'iframe[data-helix-src]' ), function ( f ) {
			if ( a[ f.getAttribute( 'data-helix-category' ) ] ) {
				f.src = f.getAttribute( 'data-helix-src' );
				f.removeAttribute( 'data-helix-src' );
			}
		} );
	}

	function log( id, choice, a ) {
		if ( ! C.log || ! C.endpoint || ! window.fetch ) {
			return;
		}
		try {
			window.fetch( C.endpoint, {
				method: 'POST',
				credentials: 'omit',
				keepalive: true,
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( {
					consent_id: id,
					choice: choice,
					categories: CATS.filter( function ( c ) {
						return a[ c ];
					} ),
					version: C.version,
					gpc: !! navigator.globalPrivacyControl,
				} ),
			} ).catch( function () {} );
		} catch ( e ) {}
	}

	function apply( a, choice ) {
		var id = write( a, choice );
		gtagUpdate( a );
		unblock( a );
		log( id, choice, a );
		hide();
		try {
			document.dispatchEvent( new CustomEvent( 'helix:consent', { detail: { categories: a, choice: choice } } ) );
		} catch ( e ) {}
	}

	function all( v ) {
		var a = {};
		CATS.forEach( function ( c ) {
			a[ c ] = v;
		} );
		return a;
	}

	function el( tag, attrs, text ) {
		var n = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			n.setAttribute( k, attrs[ k ] );
		} );
		if ( text ) {
			n.textContent = text;
		}
		return n;
	}

	function button( label, cls, fn ) {
		var b = el( 'button', { type: 'button', class: 'hlxc-btn ' + ( cls || '' ) }, label );
		b.addEventListener( 'click', fn );
		return b;
	}

	function style( n ) {
		n.style.setProperty( '--hlxc-bg', C.colors.bg );
		n.style.setProperty( '--hlxc-text', C.colors.text );
		n.style.setProperty( '--hlxc-accent', C.colors.accent );
	}

	function hide() {
		if ( root ) {
			root.parentNode && root.parentNode.removeChild( root );
			root = null;
		}
		closeDialog();
	}

	function showBanner() {
		if ( root ) {
			return;
		}
		root = el( 'section', { class: 'hlxc hlxc--' + C.position, role: 'region', 'aria-labelledby': 'hlxc-title', 'aria-describedby': 'hlxc-msg' } );
		style( root );
		root.appendChild( el( 'h2', { id: 'hlxc-title', class: 'hlxc-title' }, T.title ) );
		var p = el( 'p', { id: 'hlxc-msg', class: 'hlxc-msg' }, T.message + ' ' );
		if ( C.policyUrl ) {
			p.appendChild( el( 'a', { href: C.policyUrl }, T.policy ) );
		}
		root.appendChild( p );
		var row = el( 'div', { class: 'hlxc-actions' } );
		if ( C.mode === 'ccpa' ) {
			row.appendChild( button( T.optout, 'hlxc-btn--secondary', function () {
				apply( all( false ), 'optout' );
			} ) );
			row.appendChild( button( T.ok, 'hlxc-btn--primary', function () {
				apply( all( true ), 'optin' );
			} ) );
		} else {
			// Accept and reject have the same weight, as regulators expect.
			row.appendChild( button( T.reject, 'hlxc-btn--primary', function () {
				apply( all( false ), 'necessary' );
			} ) );
			row.appendChild( button( T.accept, 'hlxc-btn--primary', function () {
				apply( all( true ), 'all' );
			} ) );
			row.appendChild( button( T.customize, 'hlxc-btn--link', openDialog ) );
		}
		root.appendChild( row );
		document.body.appendChild( root );
	}

	function closeDialog() {
		if ( dialog ) {
			dialog.parentNode && dialog.parentNode.removeChild( dialog );
			dialog = null;
			document.removeEventListener( 'keydown', onKey, true );
			if ( lastFocus && lastFocus.focus ) {
				lastFocus.focus();
			}
		}
	}

	function onKey( e ) {
		if ( ! dialog ) {
			return;
		}
		if ( e.key === 'Escape' ) {
			e.preventDefault();
			closeDialog();
			if ( ! read() ) {
				showBanner();
			}
			return;
		}
		if ( e.key === 'Tab' ) {
			var f = dialog.querySelectorAll( 'button, input, a[href]' );
			var first = f[ 0 ];
			var last = f[ f.length - 1 ];
			if ( e.shiftKey && document.activeElement === first ) {
				e.preventDefault();
				last.focus();
			} else if ( ! e.shiftKey && document.activeElement === last ) {
				e.preventDefault();
				first.focus();
			}
		}
	}

	function openDialog() {
		if ( dialog ) {
			return;
		}
		lastFocus = document.activeElement;
		var cur = read();
		var now = cur ? cur.allowed : all( false );
		dialog = el( 'div', { class: 'hlxc-overlay' } );
		var box = el( 'div', { class: 'hlxc-dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'hlxc-d-title' } );
		style( box );
		box.appendChild( el( 'h2', { id: 'hlxc-d-title', class: 'hlxc-title' }, T.dialogTitle ) );
		var list = el( 'div', { class: 'hlxc-cats' } );
		[ 'necessary' ].concat( CATS ).forEach( function ( c ) {
			var id = 'hlxc-c-' + c;
			var item = el( 'div', { class: 'hlxc-cat' } );
			var label = el( 'label', { for: id, class: 'hlxc-cat-label' } );
			var input = el( 'input', { type: 'checkbox', id: id, 'aria-describedby': id + '-d' } );
			if ( c === 'necessary' ) {
				input.checked = true;
				input.disabled = true;
			} else {
				input.checked = !! now[ c ];
				input.setAttribute( 'data-cat', c );
			}
			label.appendChild( input );
			label.appendChild( el( 'span', {}, T.cats[ c ][ 0 ] + ( c === 'necessary' ? ' (' + T.alwaysOn + ')' : '' ) ) );
			item.appendChild( label );
			item.appendChild( el( 'p', { id: id + '-d', class: 'hlxc-cat-desc' }, T.cats[ c ][ 1 ] ) );
			list.appendChild( item );
		} );
		box.appendChild( list );
		var row = el( 'div', { class: 'hlxc-actions' } );
		row.appendChild( button( T.reject, 'hlxc-btn--secondary', function () {
			apply( all( false ), 'necessary' );
		} ) );
		row.appendChild( button( T.save, 'hlxc-btn--primary', function () {
			var a = {};
			Array.prototype.forEach.call( box.querySelectorAll( 'input[data-cat]' ), function ( i ) {
				a[ i.getAttribute( 'data-cat' ) ] = i.checked;
			} );
			apply( a, 'custom' );
		} ) );
		row.appendChild( button( T.accept, 'hlxc-btn--primary', function () {
			apply( all( true ), 'all' );
		} ) );
		box.appendChild( row );
		var x = button( '\u00d7', 'hlxc-close', function () {
			closeDialog();
			if ( ! read() ) {
				showBanner();
			}
		} );
		x.setAttribute( 'aria-label', T.close );
		box.appendChild( x );
		dialog.appendChild( box );
		document.body.appendChild( dialog );
		document.addEventListener( 'keydown', onKey, true );
		var firstInput = box.querySelector( 'input[data-cat]' );
		( firstInput || x ).focus();
	}

	function reopen( e ) {
		if ( e ) {
			e.preventDefault();
		}
		if ( C.mode === 'ccpa' ) {
			if ( root ) {
				root.parentNode.removeChild( root );
				root = null;
			}
			showBanner();
		} else {
			openDialog();
		}
	}

	window.helixConsent = {
		open: reopen,
		get: function () {
			var c = read();
			return c ? c.allowed : null;
		},
	};

	function init() {
		document.addEventListener( 'click', function ( e ) {
			var t = e.target && e.target.closest ? e.target.closest( '[data-helix-consent-open], a[href="#helix-consent"]' ) : null;
			if ( t ) {
				reopen( e );
			}
		} );
		var cur = read();
		if ( cur ) {
			unblock( cur.allowed );
			return;
		}
		if ( C.mode === 'ccpa' ) {
			if ( C.gpc && navigator.globalPrivacyControl ) {
				// Global Privacy Control counts as an opt-out of sale/sharing.
				apply( all( false ), 'optout' );
				return;
			}
			// Opt-out model: allowed until the visitor opts out.
			unblock( all( true ) );
		}
		showBanner();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
