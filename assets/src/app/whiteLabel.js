/**
 * Applies helixData.whiteLabel ({ enabled, name, logo, accent }) to the app
 * root and the overlay portal. A custom accent gets a lighter variant for the
 * dark theme and a readable text colour for each theme (AA on solid fills).
 */
export function whiteLabel() {
	const data = window.helixData || {};
	const wl =
		data.whiteLabel && typeof data.whiteLabel === 'object'
			? data.whiteLabel
			: {};
	// Ignored unless enabled (when the flag exists).
	return wl.enabled === false ? {} : wl;
}

function parseHex( hex ) {
	let h = String( hex ).replace( '#', '' );
	if ( h.length === 3 ) {
		h = h.replace( /./g, ( c ) => c + c );
	}
	if ( ! /^[0-9a-f]{6}/i.test( h ) ) {
		return null;
	}
	return [ 0, 2, 4 ].map( ( i ) => parseInt( h.substr( i, 2 ), 16 ) );
}

function luminance( rgb ) {
	const c = rgb.map( ( v ) => {
		const s = v / 255;
		return s <= 0.03928 ? s / 12.92 : Math.pow( ( s + 0.055 ) / 1.055, 2.4 );
	} );
	return 0.2126 * c[ 0 ] + 0.7152 * c[ 1 ] + 0.0722 * c[ 2 ];
}

function mix( rgb, target, t ) {
	return rgb.map( ( v, i ) => Math.round( v + ( target[ i ] - v ) * t ) );
}

const toHex = ( rgb ) =>
	'#' + rgb.map( ( v ) => v.toString( 16 ).padStart( 2, '0' ) ).join( '' );

// Pick whichever of white / near-black has the higher contrast ratio.
const contrastText = ( rgb ) => {
	const l = luminance( rgb );
	return 1.05 / ( l + 0.05 ) >= ( l + 0.05 ) / 0.054 ? '#ffffff' : '#0b0d10';
};

export function applyWhiteLabel( node ) {
	const wl = whiteLabel();
	const rgb = wl.accent ? parseHex( wl.accent ) : null;
	if ( ! node || ! rgb ) {
		return;
	}
	// Light: darken until it reads on white (luminance <= 0.18).
	let light = rgb;
	for ( let i = 0; i < 10 && luminance( light ) > 0.18; i++ ) {
		light = mix( light, [ 0, 0, 0 ], 0.15 );
	}
	// Dark: lighten until it reads on the dark surface (luminance >= 0.3).
	let dark = rgb;
	for ( let i = 0; i < 10 && luminance( dark ) < 0.3; i++ ) {
		dark = mix( dark, [ 255, 255, 255 ], 0.15 );
	}
	node.style.setProperty( '--hlx-accent-light', toHex( light ) );
	node.style.setProperty( '--hlx-accent-dark', toHex( dark ) );
	node.style.setProperty( '--hlx-accent-contrast-light', contrastText( light ) );
	node.style.setProperty( '--hlx-accent-contrast-dark', contrastText( dark ) );
}

export function brandName() {
	return whiteLabel().name || 'Helix';
}

export function brandLogo() {
	return whiteLabel().logo || '';
}
