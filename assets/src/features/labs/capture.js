/**
 * Browser-side screenshot capture and comparison for visual check.
 *
 * A page is loaded in a hidden same-origin iframe at the chosen width, then drawn to a canvas
 * with html2canvas (vendored, MIT, loaded only when a capture starts). html2canvas re-creates the
 * page from its DOM and CSS, so the image is an approximation of what a browser paints: some
 * effects (filters, cross-origin iframes such as videos and maps, some fonts) are missing.
 */
import { __, sprintf } from '@wordpress/i18n';
import { diffImages, percent } from './pixeldiff';

export const WIDTHS = { desktop: 1440, mobile: 390 };
const VIEW_HEIGHT = { 1440: 900, 390: 844 };
const MAX_DIFF_PIXELS = 6000000;

let loader = null;

/**
 * URL of the vendored html2canvas file, derived from helixData.buildUrl (".../build/").
 *
 * @return {string} URL.
 */
function vendorUrl() {
	const data = window.helixData || {};
	const build = String( data.buildUrl || '' );
	const base = build.replace( /build\/?$/, '' );
	return base + 'assets/vendor/html2canvas/html2canvas.min.js?ver=' + encodeURIComponent( data.version || '1.4.1' );
}

/**
 * Load html2canvas once.
 *
 * @return {Promise<Function>} html2canvas.
 */
export function loadHtml2canvas() {
	if ( window.html2canvas ) {
		return Promise.resolve( window.html2canvas );
	}
	if ( ! loader ) {
		loader = new Promise( ( resolve, reject ) => {
			const s = document.createElement( 'script' );
			s.src = vendorUrl();
			s.async = true;
			s.onload = () => ( window.html2canvas ? resolve( window.html2canvas ) : reject( new Error( 'html2canvas' ) ) );
			s.onerror = () => {
				loader = null;
				reject( new Error( __( 'The screenshot library could not be loaded.', 'helix' ) ) );
			};
			document.head.appendChild( s );
		} );
	}
	return loader;
}

const sleep = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) );

/**
 * Same-origin check (the iframe must be readable).
 *
 * @param {string} url URL.
 * @return {boolean} Same origin.
 */
export function sameOrigin( url ) {
	try {
		return new URL( url, window.location.href ).origin === window.location.origin;
	} catch ( e ) {
		return false;
	}
}

/**
 * Add a query arg that bypasses page caches and marks the request as a capture.
 *
 * @param {string} url URL.
 * @return {string} URL.
 */
function captureUrl( url ) {
	const u = new URL( url, window.location.href );
	u.searchParams.set( 'hlx_nc', Math.random().toString( 36 ).slice( 2, 10 ) );
	return u.toString();
}

/**
 * Load a page in a hidden iframe.
 *
 * @param {string} url     URL.
 * @param {number} width   Viewport width.
 * @param {number} timeout Load timeout ms.
 * @return {Promise<HTMLIFrameElement>} Loaded frame.
 */
function loadFrame( url, width, timeout = 30000 ) {
	return new Promise( ( resolve, reject ) => {
		const frame = document.createElement( 'iframe' );
		frame.setAttribute( 'aria-hidden', 'true' );
		frame.setAttribute( 'tabindex', '-1' );
		frame.setAttribute( 'title', __( 'Visual check capture (hidden)', 'helix' ) );
		frame.className = 'hlx-labs-capture-frame';
		Object.assign( frame.style, {
			position: 'fixed',
			left: '-30000px',
			top: '0',
			width: width + 'px',
			height: ( VIEW_HEIGHT[ width ] || 900 ) + 'px',
			border: '0',
			opacity: '0',
			pointerEvents: 'none',
		} );
		const timer = setTimeout( () => {
			frame.remove();
			reject( new Error( __( 'The page took longer than 30 seconds to load.', 'helix' ) ) );
		}, timeout );
		frame.onload = () => {
			clearTimeout( timer );
			resolve( frame );
		};
		frame.src = captureUrl( url );
		document.body.appendChild( frame );
	} );
}

/**
 * Prepare the framed page: hide the admin bar, stop animations, scroll through to trigger lazy
 * loading and reveal-on-scroll effects, wait for fonts and images.
 *
 * @param {Document} doc Framed document.
 * @param {Window}   win Framed window.
 * @return {Promise<void>} Ready.
 */
async function settle( doc, win ) {
	const style = doc.createElement( 'style' );
	style.setAttribute( 'data-helix-capture', '1' );
	style.textContent =
		'#wpadminbar{display:none!important}html{margin-top:0!important;scroll-behavior:auto!important}' +
		'*,*::before,*::after{animation-duration:0s!important;animation-delay:0s!important;transition-duration:0s!important;transition-delay:0s!important;caret-color:transparent!important}';
	( doc.head || doc.documentElement ).appendChild( style );
	doc.querySelectorAll( 'img[loading="lazy"]' ).forEach( ( img ) => img.setAttribute( 'loading', 'eager' ) );
	const step = Math.max( 400, win.innerHeight || 800 );
	const total = Math.min( doc.documentElement.scrollHeight, 20000 );
	for ( let y = 0; y < total; y += step ) {
		win.scrollTo( 0, y );
		await sleep( 120 );
	}
	win.scrollTo( 0, 0 );
	try {
		if ( doc.fonts && doc.fonts.ready ) {
			await Promise.race( [ doc.fonts.ready, sleep( 4000 ) ] );
		}
	} catch ( e ) {}
	const pending = Array.from( doc.images ).filter( ( img ) => ! img.complete );
	await Promise.race( [
		Promise.all( pending.map( ( img ) => new Promise( ( r ) => ( ( img.onload = r ), ( img.onerror = r ) ) ) ) ),
		sleep( 6000 ),
	] );
	await sleep( 600 );
}

/**
 * Best image format the browser can encode.
 *
 * @param {HTMLCanvasElement} canvas Canvas.
 * @return {string} data URL.
 */
export function encode( canvas ) {
	const webp = canvas.toDataURL( 'image/webp', 0.82 );
	if ( webp.indexOf( 'data:image/webp' ) === 0 ) {
		return webp;
	}
	return canvas.toDataURL( 'image/jpeg', 0.85 );
}

/**
 * Capture one page at one width.
 *
 * @param {string} url       URL (same origin).
 * @param {number} width     1440 or 390.
 * @param {Object} opts      maxHeight (CSS px).
 * @return {Promise<{image:string,pageHeight:number,note:string}>} Result.
 */
export async function capturePage( url, width, opts = {} ) {
	if ( ! sameOrigin( url ) ) {
		throw new Error( __( 'Only pages on this site can be captured.', 'helix' ) );
	}
	const html2canvas = await loadHtml2canvas();
	const frame = await loadFrame( url, width );
	try {
		const win = frame.contentWindow;
		const doc = frame.contentDocument;
		if ( ! doc || ! doc.documentElement ) {
			throw new Error( __( 'The page could not be read. It may block being shown in a frame.', 'helix' ) );
		}
		await settle( doc, win );
		const maxHeight = Math.max( 1000, Math.min( 15000, opts.maxHeight || 8000 ) );
		const pageHeight = Math.max( doc.documentElement.scrollHeight, doc.body ? doc.body.scrollHeight : 0 );
		const height = Math.min( pageHeight, maxHeight );
		const canvas = await html2canvas( doc.documentElement, {
			backgroundColor: '#ffffff',
			scale: 1,
			useCORS: true,
			allowTaint: false,
			logging: false,
			imageTimeout: 8000,
			width,
			height,
			windowWidth: width,
			windowHeight: VIEW_HEIGHT[ width ] || 900,
			x: 0,
			y: 0,
			scrollX: 0,
			scrollY: 0,
			ignoreElements: ( el ) => el.id === 'wpadminbar',
		} );
		const note =
			pageHeight > maxHeight
				? sprintf( /* translators: 1: captured height, 2: page height */ __( 'Cut at %1$d px of %2$d px', 'helix' ), maxHeight, pageHeight )
				: '';
		return { image: encode( canvas ), pageHeight, note };
	} finally {
		frame.remove();
	}
}

/**
 * Load an image URL into an RGBA buffer, scaled by `scale`.
 *
 * @param {string} src   Image URL.
 * @param {number} w     Target width.
 * @param {number} h     Target height.
 * @param {number} scale Scale (<= 1).
 * @return {Promise<{data:Uint8ClampedArray,width:number,height:number,img:HTMLImageElement}>} Pixels.
 */
function pixels( src, w, h, scale ) {
	return new Promise( ( resolve, reject ) => {
		const img = new window.Image();
		img.onload = () => {
			const cw = Math.max( 1, Math.round( w * scale ) );
			const ch = Math.max( 1, Math.round( h * scale ) );
			const c = document.createElement( 'canvas' );
			c.width = cw;
			c.height = ch;
			const ctx = c.getContext( '2d', { willReadFrequently: true } );
			ctx.fillStyle = '#ffffff';
			ctx.fillRect( 0, 0, cw, ch );
			// Draw at the image's own scale; the shorter image leaves white rows that count as changed.
			ctx.drawImage( img, 0, 0, Math.round( img.naturalWidth * scale ), Math.round( img.naturalHeight * scale ) );
			resolve( { data: ctx.getImageData( 0, 0, cw, ch ).data, width: cw, height: ch } );
		};
		img.onerror = () => reject( new Error( __( 'A screenshot could not be loaded.', 'helix' ) ) );
		img.src = src;
	} );
}

/**
 * Compare two stored shots.
 *
 * @param {Object} base      Shot (image, width, height).
 * @param {Object} next      Shot.
 * @param {Object} opts      threshold.
 * @return {Promise<Object>} { diff_percent, diff_pixels, total_pixels, height_change, threshold, regions, image }.
 */
export async function compareShots( base, next, opts = {} ) {
	const threshold = opts.threshold === undefined ? 0.1 : opts.threshold;
	const w = Math.max( base.width, next.width );
	const h = Math.max( base.height, next.height );
	const scale = w * h > MAX_DIFF_PIXELS ? Math.sqrt( MAX_DIFF_PIXELS / ( w * h ) ) : 1;
	const [ a, b ] = await Promise.all( [ pixels( base.image, w, h, scale ), pixels( next.image, w, h, scale ) ] );
	const out = document.createElement( 'canvas' );
	out.width = a.width;
	out.height = a.height;
	const ctx = out.getContext( '2d' );
	const outData = ctx.createImageData( a.width, a.height );
	// Yield once so the "Comparing" state paints before the CPU-heavy loop.
	await sleep( 30 );
	const res = diffImages( a.data, b.data, outData.data, a.width, a.height, { threshold } );
	ctx.putImageData( outData, 0, 0 );
	const unscale = ( v ) => Math.round( v / scale );
	return {
		diff_percent: percent( res.diffPixels, res.total ),
		diff_pixels: unscale( unscale( res.diffPixels ) ),
		total_pixels: w * h,
		height_change: ( next.page_height || next.height ) - ( base.page_height || base.height ),
		threshold,
		regions: res.regions.map( ( r ) => r.map( unscale ) ),
		image: encode( out ),
	};
}
