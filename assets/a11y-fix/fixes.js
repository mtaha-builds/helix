/*!
 * Helix accessibility fixes (front-end runtime). Plain ES5, no dependencies.
 * Only loaded when a site owner switched a fix on, or for a signed admin preview.
 * Each fix only adds what is missing and never removes visible content.
 */
( function () {
	'use strict';
	var cfg = window.helixA11yFixes || {};
	var on = {};
	( cfg.fixes || [] ).forEach( function ( id ) {
		on[ id ] = true;
	} );
	var t = cfg.i18n || {};
	var changed = 0;

	function mark( el, fix ) {
		changed++;
		if ( cfg.preview ) {
			el.setAttribute( 'data-hlx-a11yf', fix );
		}
	}

	function text( el ) {
		return ( el.textContent || '' ).replace( /\s+/g, ' ' ).trim();
	}

	function hidden( el ) {
		return el.closest && el.closest( '[aria-hidden="true"],[hidden]' );
	}

	// Accessible name exists? (Simplified accname: text, aria-label(ledby), title, img alt, svg title.)
	function hasName( el ) {
		if ( el.getAttribute( 'aria-label' ) && el.getAttribute( 'aria-label' ).trim() ) {
			return true;
		}
		var lb = el.getAttribute( 'aria-labelledby' );
		if ( lb && lb.split( /\s+/ ).some( function ( id ) {
			var n = document.getElementById( id );
			return n && text( n );
		} ) ) {
			return true;
		}
		var clone = el.cloneNode( true );
		[].forEach.call( clone.querySelectorAll( '[aria-hidden="true"],svg,style,script' ), function ( n ) {
			n.parentNode.removeChild( n );
		} );
		if ( text( clone ) ) {
			return true;
		}
		return [].some.call( el.querySelectorAll( 'img[alt]' ), function ( i ) {
			return i.getAttribute( 'alt' ).trim() !== '';
		} );
	}

	function nameSource( el ) {
		var title = el.getAttribute( 'title' );
		if ( title && title.trim() ) {
			return title.trim();
		}
		var st = el.querySelector( 'svg title' );
		if ( st && text( st ) ) {
			return text( st );
		}
		var sl = el.querySelector( 'svg[aria-label]' );
		if ( sl && sl.getAttribute( 'aria-label' ).trim() ) {
			return sl.getAttribute( 'aria-label' ).trim();
		}
		var img = el.querySelector( 'img[title]' );
		if ( img && img.getAttribute( 'title' ).trim() ) {
			return img.getAttribute( 'title' ).trim();
		}
		return '';
	}

	var fixes = {
		lang_dir: function () {
			var html = document.documentElement;
			if ( ! html.getAttribute( 'lang' ) && cfg.lang ) {
				html.setAttribute( 'lang', cfg.lang );
				changed++;
			}
			if ( ! html.getAttribute( 'dir' ) && cfg.dir === 'rtl' ) {
				html.setAttribute( 'dir', 'rtl' );
				changed++;
			}
		},
		skip_link: function () {
			var firsts = [].slice.call( document.querySelectorAll( 'a[href^="#"]' ), 0, 5 );
			var exists = document.querySelector( '.skip-link,.screen-reader-shortcut,.skip-to-content,.wp-skip-link,#skip-link,[class*="skip-link"]' ) ||
				firsts.some( function ( a ) {
					return /skip|aller au contenu|passer|saltar|zum inhalt/i.test( text( a ) );
				} );
			if ( exists ) {
				return;
			}
			var target = document.querySelector( 'main,[role="main"],#main,#content,#primary,.site-main,#main-content' );
			if ( ! target ) {
				return;
			}
			if ( ! target.id ) {
				target.id = 'hlx-main';
			}
			if ( ! target.hasAttribute( 'tabindex' ) ) {
				target.setAttribute( 'tabindex', '-1' );
			}
			var a = document.createElement( 'a' );
			a.className = 'hlx-a11yf-skip';
			a.href = '#' + target.id;
			a.textContent = t.skip || 'Skip to content';
			document.body.insertBefore( a, document.body.firstChild );
			mark( a, 'skip_link' );
		},
		positive_tabindex: function () {
			[].forEach.call( document.querySelectorAll( '[tabindex]' ), function ( el ) {
				if ( parseInt( el.getAttribute( 'tabindex' ), 10 ) > 0 ) {
					el.setAttribute( 'tabindex', '0' );
					mark( el, 'positive_tabindex' );
				}
			} );
		},
		new_window: function () {
			[].forEach.call( document.querySelectorAll( 'a[target="_blank"]' ), function ( a ) {
				if ( a.getAttribute( 'data-hlx-a11yf-nw' ) || /new (tab|window)|nouvel? (onglet|fenêtre)/i.test( text( a ) + ' ' + ( a.getAttribute( 'aria-label' ) || '' ) ) ) {
					return;
				}
				var rel = ( a.getAttribute( 'rel' ) || '' ).split( /\s+/ );
				if ( rel.indexOf( 'noopener' ) === -1 ) {
					rel.push( 'noopener' );
					a.setAttribute( 'rel', rel.join( ' ' ).trim() );
				}
				var s = document.createElement( 'span' );
				s.className = 'hlx-a11yf-sr';
				s.textContent = ' ' + ( t.newTab || '(opens in a new tab)' );
				if ( a.getAttribute( 'aria-label' ) ) {
					a.setAttribute( 'aria-label', a.getAttribute( 'aria-label' ) + ' ' + s.textContent.trim() );
				} else {
					a.appendChild( s );
				}
				a.setAttribute( 'data-hlx-a11yf-nw', '1' );
				mark( a, 'new_window' );
			} );
		},
		icon_names: function () {
			[].forEach.call( document.querySelectorAll( 'a[href],button,[role="button"],[role="link"]' ), function ( el ) {
				if ( hidden( el ) || hasName( el ) ) {
					return;
				}
				var name = nameSource( el );
				if ( name ) {
					el.setAttribute( 'aria-label', name );
					mark( el, 'icon_names' );
				}
			} );
		},
		placeholder_labels: function () {
			[].forEach.call( document.querySelectorAll( 'input[placeholder],textarea[placeholder]' ), function ( el ) {
				var type = ( el.getAttribute( 'type' ) || 'text' ).toLowerCase();
				if ( /^(hidden|submit|button|reset|image)$/.test( type ) || el.getAttribute( 'aria-label' ) || el.getAttribute( 'aria-labelledby' ) || el.getAttribute( 'title' ) || el.closest( 'label' ) ) {
					return;
				}
				if ( el.id && document.querySelector( 'label[for="' + ( window.CSS && CSS.escape ? CSS.escape( el.id ) : el.id ) + '"]' ) ) {
					return;
				}
				var ph = el.getAttribute( 'placeholder' ).trim();
				if ( ph ) {
					el.setAttribute( 'aria-label', ph );
					mark( el, 'placeholder_labels' );
				}
			} );
		},
		empty_headings: function () {
			[].forEach.call( document.querySelectorAll( 'h1,h2,h3,h4,h5,h6' ), function ( h ) {
				if ( text( h ) || h.getAttribute( 'aria-label' ) || h.querySelector( 'img[alt]:not([alt=""]),a,button,input,select,textarea,[tabindex],svg[aria-label],[role="img"]' ) ) {
					return;
				}
				h.setAttribute( 'aria-hidden', 'true' );
				mark( h, 'empty_headings' );
			} );
		},
		focus_visible: function () {
			var keyboard = false;
			document.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Tab' || e.key === 'Shift' || /^Arrow/.test( e.key ) ) {
					keyboard = true;
				}
			}, true );
			document.addEventListener( 'pointerdown', function () {
				keyboard = false;
			}, true );
			document.addEventListener( 'focusin', function ( e ) {
				var el = e.target;
				if ( ! el || el === document.body || ! el.matches ) {
					return;
				}
				var fv = false;
				try {
					fv = el.matches( ':focus-visible' );
				} catch ( err ) {
					fv = keyboard;
				}
				if ( ! fv ) {
					return;
				}
				var cs = window.getComputedStyle( el );
				var noOutline = cs.outlineStyle === 'none' || parseFloat( cs.outlineWidth ) === 0;
				if ( noOutline && ( ! cs.boxShadow || cs.boxShadow === 'none' ) ) {
					el.classList.add( 'hlx-a11yf-ring' );
				}
			}, true );
			document.addEventListener( 'focusout', function ( e ) {
				if ( e.target && e.target.classList ) {
					e.target.classList.remove( 'hlx-a11yf-ring' );
				}
			}, true );
		},
		reduced_motion: function () {
			// CSS only (printed inline by the plugin); nothing to do here.
		},
	};

	function run() {
		Object.keys( fixes ).forEach( function ( id ) {
			if ( on[ id ] ) {
				try {
					fixes[ id ]();
				} catch ( e ) {
					// A failing fix must never break the page.
				}
			}
		} );
		if ( cfg.preview ) {
			var b = document.createElement( 'div' );
			b.className = 'hlx-a11yf-banner';
			b.setAttribute( 'role', 'status' );
			b.textContent = ( t.preview || 'Helix preview: %d changes.' ).replace( '%d', String( changed ) );
			document.body.appendChild( b );
		}
	}

	// Content added later (menus, popups, sliders): re-run the cheap DOM fixes once, after load.
	function late() {
		[ 'new_window', 'icon_names', 'placeholder_labels', 'positive_tabindex' ].forEach( function ( id ) {
			if ( on[ id ] ) {
				try {
					fixes[ id ]();
				} catch ( e ) {}
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', run );
	} else {
		run();
	}
	window.addEventListener( 'load', function () {
		window.setTimeout( late, 1500 );
	} );
}() );
