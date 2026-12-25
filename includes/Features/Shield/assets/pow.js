/**
 * Helix Shield proof-of-work CAPTCHA (login, register, lost password).
 * Finds a nonce so that SHA-256( token + ':' + nonce ) starts with N zero bits, in small
 * chunks so the page stays responsive. Plain ES5, no dependencies, nothing sent anywhere
 * except with the form itself. Without JavaScript the math question is shown instead.
 */
( function () {
	'use strict';

	var K = [
		0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
		0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
		0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
		0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
		0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
		0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
		0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
		0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
	];
	var W = new Array( 64 );

	// SHA-256 of an ASCII string; returns the 8 state words.
	function sha256( msg ) {
		var len = msg.length;
		var words = [];
		var i;
		for ( i = 0; i < len; i++ ) {
			words[ i >> 2 ] |= ( msg.charCodeAt( i ) & 0xff ) << ( 24 - ( i % 4 ) * 8 );
		}
		words[ len >> 2 ] |= 0x80 << ( 24 - ( len % 4 ) * 8 );
		var total = ( ( ( len + 8 ) >> 6 ) + 1 ) * 16;
		for ( i = 0; i < total; i++ ) {
			words[ i ] = words[ i ] | 0;
		}
		words[ total - 1 ] = len * 8;
		var h0 = 0x6a09e667, h1 = 0xbb67ae85, h2 = 0x3c6ef372, h3 = 0xa54ff53a;
		var h4 = 0x510e527f, h5 = 0x9b05688c, h6 = 0x1f83d9ab, h7 = 0x5be0cd19;
		for ( var off = 0; off < total; off += 16 ) {
			var a = h0, b = h1, c = h2, d = h3, e = h4, f = h5, g = h6, h = h7;
			for ( var t = 0; t < 64; t++ ) {
				if ( t < 16 ) {
					W[ t ] = words[ off + t ];
				} else {
					var w15 = W[ t - 15 ], w2 = W[ t - 2 ];
					var s0 = ( ( w15 >>> 7 ) | ( w15 << 25 ) ) ^ ( ( w15 >>> 18 ) | ( w15 << 14 ) ) ^ ( w15 >>> 3 );
					var s1 = ( ( w2 >>> 17 ) | ( w2 << 15 ) ) ^ ( ( w2 >>> 19 ) | ( w2 << 13 ) ) ^ ( w2 >>> 10 );
					W[ t ] = ( W[ t - 16 ] + s0 + W[ t - 7 ] + s1 ) | 0;
				}
				var S1 = ( ( e >>> 6 ) | ( e << 26 ) ) ^ ( ( e >>> 11 ) | ( e << 21 ) ) ^ ( ( e >>> 25 ) | ( e << 7 ) );
				var ch = ( e & f ) ^ ( ~e & g );
				var t1 = ( h + S1 + ch + K[ t ] + W[ t ] ) | 0;
				var S0 = ( ( a >>> 2 ) | ( a << 30 ) ) ^ ( ( a >>> 13 ) | ( a << 19 ) ) ^ ( ( a >>> 22 ) | ( a << 10 ) );
				var maj = ( a & b ) ^ ( a & c ) ^ ( b & c );
				var t2 = ( S0 + maj ) | 0;
				h = g; g = f; f = e; e = ( d + t1 ) | 0; d = c; c = b; b = a; a = ( t1 + t2 ) | 0;
			}
			h0 = ( h0 + a ) | 0; h1 = ( h1 + b ) | 0; h2 = ( h2 + c ) | 0; h3 = ( h3 + d ) | 0;
			h4 = ( h4 + e ) | 0; h5 = ( h5 + f ) | 0; h6 = ( h6 + g ) | 0; h7 = ( h7 + h ) | 0;
		}
		return [ h0, h1, h2, h3, h4, h5, h6, h7 ];
	}

	function zeroBits( state ) {
		var n = 0;
		for ( var i = 0; i < 8; i++ ) {
			var w = state[ i ] >>> 0;
			if ( w === 0 ) {
				n += 32;
				continue;
			}
			return n + Math.clz32( w );
		}
		return n;
	}

	function hex( state ) {
		var out = '';
		for ( var i = 0; i < 8; i++ ) {
			out += ( '00000000' + ( state[ i ] >>> 0 ).toString( 16 ) ).slice( -8 );
		}
		return out;
	}

	function solve( box ) {
		var form = box.closest( 'form' );
		var tokenField = box.querySelector( 'input[name="helix_cap_token"]' );
		var nonceField = box.querySelector( 'input[name="helix_cap_nonce"]' );
		var status = box.querySelector( '.hlx-shield-cap__status' );
		var bits = parseInt( box.getAttribute( 'data-bits' ), 10 ) || 16;
		if ( ! form || ! tokenField || ! nonceField || ! Math.clz32 ) {
			return;
		}
		box.classList.add( 'is-js' );
		var token = tokenField.value + ':';
		var nonce = 0;
		var done = false;
		var waiting = false;

		form.addEventListener( 'submit', function ( ev ) {
			if ( done ) {
				return;
			}
			var answer = box.querySelector( 'input[name="helix_cap_answer"]' );
			if ( answer && answer.value.trim() !== '' ) {
				return; // The visitor answered the question; let it through.
			}
			ev.preventDefault();
			waiting = true;
			if ( status ) {
				status.textContent = status.getAttribute( 'data-wait' ) || 'Finishing the security check…';
			}
		} );

		function step() {
			var end = Date.now() + 30;
			while ( Date.now() < end ) {
				for ( var i = 0; i < 400; i++ ) {
					var st = sha256( token + nonce );
					if ( zeroBits( st ) >= bits ) {
						done = true;
						nonceField.value = String( nonce );
						box.setAttribute( 'data-hash', hex( st ) );
						box.classList.add( 'is-solved' );
						if ( status ) {
							status.textContent = status.getAttribute( 'data-done' ) || 'Security check passed.';
						}
						if ( waiting ) {
							if ( typeof form.requestSubmit === 'function' ) {
								form.requestSubmit();
							} else {
								form.submit();
							}
						}
						return;
					}
					nonce++;
				}
				if ( nonce > 1e8 ) {
					return; // Give up quietly; the math question stays visible.
				}
			}
			window.setTimeout( step, 0 );
		}
		window.setTimeout( step, 50 );
	}

	function init() {
		var boxes = document.querySelectorAll( '[data-helix-pow]' );
		for ( var i = 0; i < boxes.length; i++ ) {
			solve( boxes[ i ] );
		}
	}

	// Exposed for unit tests only.
	window.helixShieldPow = { sha256Hex: function ( s ) { return hex( sha256( s ) ); }, zeroBits: zeroBits, sha256: sha256 };

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
