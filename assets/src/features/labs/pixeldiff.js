/**
 * Pixel diff for visual check (no dependencies, pure functions so it can be unit-tested in node).
 *
 * Colour difference is measured in the YIQ colour space, which follows how people perceive
 * brightness and hue better than plain RGB distance. Pixels that only differ because of
 * anti-aliasing (font smoothing, edges of shapes) are detected and not counted as changes.
 */

// Largest possible YIQ delta between two colours (black vs white), used to scale the threshold.
const MAX_DELTA = 35215;

/**
 * Blend a channel with white by its alpha, so transparent pixels compare as the page background.
 *
 * @param {number} c Channel 0-255.
 * @param {number} a Alpha 0-1.
 * @return {number} Blended channel.
 */
function blend( c, a ) {
	return 255 + ( c - 255 ) * a;
}

function rgb( img, k ) {
	const a = img[ k + 3 ] / 255;
	return [ blend( img[ k ], a ), blend( img[ k + 1 ], a ), blend( img[ k + 2 ], a ) ];
}

function brightness( r, g, b ) {
	return r * 0.29889531 + g * 0.58662247 + b * 0.11448223;
}

/**
 * Squared YIQ distance between pixel k1 of img1 and pixel k2 of img2.
 * Signed by brightness when yOnly is true (used by the anti-alias test).
 *
 * @param {Uint8ClampedArray} img1  Image 1 RGBA.
 * @param {Uint8ClampedArray} img2  Image 2 RGBA.
 * @param {number}            k1    Byte offset in img1.
 * @param {number}            k2    Byte offset in img2.
 * @param {boolean}           yOnly Only the brightness difference.
 * @return {number} Delta.
 */
export function colorDelta( img1, img2, k1, k2, yOnly = false ) {
	if (
		img1[ k1 ] === img2[ k2 ] &&
		img1[ k1 + 1 ] === img2[ k2 + 1 ] &&
		img1[ k1 + 2 ] === img2[ k2 + 2 ] &&
		img1[ k1 + 3 ] === img2[ k2 + 3 ]
	) {
		return 0;
	}
	const [ r1, g1, b1 ] = rgb( img1, k1 );
	const [ r2, g2, b2 ] = rgb( img2, k2 );
	const y = brightness( r1, g1, b1 ) - brightness( r2, g2, b2 );
	if ( yOnly ) {
		return y;
	}
	const i =
		r1 * 0.59597799 - g1 * 0.2741761 - b1 * 0.32180189 - ( r2 * 0.59597799 - g2 * 0.2741761 - b2 * 0.32180189 );
	const q =
		r1 * 0.21147017 - g1 * 0.52261711 + b1 * 0.31114694 - ( r2 * 0.21147017 - g2 * 0.52261711 + b2 * 0.31114694 );
	const delta = 0.5053 * y * y + 0.299 * i * i + 0.1957 * q * q;
	return y > 0 ? -delta : delta;
}

/**
 * Number of neighbours (3x3) with exactly the same colour as pixel (x, y).
 *
 * @param {Uint8ClampedArray} img    Image.
 * @param {number}            x      X.
 * @param {number}            y      Y.
 * @param {number}            width  Width.
 * @param {number}            height Height.
 * @return {number} Count.
 */
function sameNeighbours( img, x, y, width, height ) {
	const k = ( y * width + x ) * 4;
	let n = 0;
	for ( let yy = Math.max( y - 1, 0 ); yy <= Math.min( y + 1, height - 1 ); yy++ ) {
		for ( let xx = Math.max( x - 1, 0 ); xx <= Math.min( x + 1, width - 1 ); xx++ ) {
			if ( xx === x && yy === y ) {
				continue;
			}
			const j = ( yy * width + xx ) * 4;
			if (
				img[ k ] === img[ j ] &&
				img[ k + 1 ] === img[ j + 1 ] &&
				img[ k + 2 ] === img[ j + 2 ] &&
				img[ k + 3 ] === img[ j + 3 ]
			) {
				n++;
			}
		}
	}
	return n;
}

/**
 * Whether pixel (x, y) of `img` looks like an anti-aliased edge pixel: it sits between a darker
 * and a brighter neighbour, and at least one of those neighbours is part of a flat area in both
 * images (so the edge itself did not move).
 *
 * @param {Uint8ClampedArray} img    Image tested.
 * @param {Uint8ClampedArray} other  The other image.
 * @param {number}            x      X.
 * @param {number}            y      Y.
 * @param {number}            width  Width.
 * @param {number}            height Height.
 * @return {boolean} Anti-aliased.
 */
export function isAntialiased( img, other, x, y, width, height ) {
	const k = ( y * width + x ) * 4;
	let zeroes = x === 0 || x === width - 1 || y === 0 || y === height - 1 ? 1 : 0;
	let min = 0;
	let max = 0;
	let minX = -1;
	let minY = -1;
	let maxX = -1;
	let maxY = -1;
	for ( let yy = Math.max( y - 1, 0 ); yy <= Math.min( y + 1, height - 1 ); yy++ ) {
		for ( let xx = Math.max( x - 1, 0 ); xx <= Math.min( x + 1, width - 1 ); xx++ ) {
			if ( xx === x && yy === y ) {
				continue;
			}
			const d = colorDelta( img, img, k, ( yy * width + xx ) * 4, true );
			if ( d === 0 ) {
				zeroes++;
				if ( zeroes > 2 ) {
					return false; // Part of a flat area, not an edge.
				}
			} else if ( d < min ) {
				min = d;
				minX = xx;
				minY = yy;
			} else if ( d > max ) {
				max = d;
				maxX = xx;
				maxY = yy;
			}
		}
	}
	if ( min === 0 || max === 0 ) {
		return false; // No darker or no brighter neighbour.
	}
	const flat = ( px, py ) =>
		sameNeighbours( img, px, py, width, height ) >= 3 && sameNeighbours( other, px, py, width, height ) >= 3;
	return flat( minX, minY ) || flat( maxX, maxY );
}

/**
 * Compare two RGBA buffers of the same size.
 *
 * @param {Uint8ClampedArray}      img1    Before.
 * @param {Uint8ClampedArray}      img2    After.
 * @param {Uint8ClampedArray|null} output  Diff image buffer (same size) or null.
 * @param {number}                 width   Width.
 * @param {number}                 height  Height.
 * @param {Object}                 options threshold (0-1, default 0.1), includeAA (false), alpha (0.15 fade of the base), cell (region grid px, 32).
 * @return {{diffPixels:number, aaPixels:number, total:number, regions:Array<Array<number>>}} Result; regions are [x, y, w, h].
 */
export function diffImages( img1, img2, output, width, height, options = {} ) {
	const threshold = options.threshold === undefined ? 0.1 : options.threshold;
	const includeAA = !! options.includeAA;
	const alpha = options.alpha === undefined ? 0.15 : options.alpha;
	const cell = options.cell || 32;
	const maxDelta = MAX_DELTA * threshold * threshold;
	const cols = Math.ceil( width / cell );
	const rows = Math.ceil( height / cell );
	const grid = new Uint8Array( cols * rows );
	let diffPixels = 0;
	let aaPixels = 0;

	for ( let y = 0; y < height; y++ ) {
		for ( let x = 0; x < width; x++ ) {
			const k = ( y * width + x ) * 4;
			const delta = colorDelta( img1, img2, k, k );
			if ( Math.abs( delta ) > maxDelta ) {
				if (
					! includeAA &&
					( isAntialiased( img1, img2, x, y, width, height ) || isAntialiased( img2, img1, x, y, width, height ) )
				) {
					aaPixels++;
					if ( output ) {
						paint( output, k, 250, 196, 0 );
					}
				} else {
					diffPixels++;
					grid[ Math.floor( y / cell ) * cols + Math.floor( x / cell ) ] = 1;
					if ( output ) {
						paint( output, k, 230, 30, 60 );
					}
				}
			} else if ( output ) {
				const [ r, g, b ] = rgb( img1, k );
				const v = 255 + ( brightness( r, g, b ) - 255 ) * alpha;
				paint( output, k, v, v, v );
			}
		}
	}
	return {
		diffPixels,
		aaPixels,
		total: width * height,
		regions: regionsFrom( grid, cols, rows, cell, width, height ),
	};
}

function paint( out, k, r, g, b ) {
	out[ k ] = r;
	out[ k + 1 ] = g;
	out[ k + 2 ] = b;
	out[ k + 3 ] = 255;
}

/**
 * Merge changed grid cells into rectangles (flood fill on the cell grid), largest first.
 *
 * @param {Uint8Array} grid   Cells (1 = changed).
 * @param {number}     cols   Columns.
 * @param {number}     rows   Rows.
 * @param {number}     cell   Cell size px.
 * @param {number}     width  Image width.
 * @param {number}     height Image height.
 * @param {number}     limit  Max regions.
 * @return {Array<Array<number>>} [x, y, w, h] in image px.
 */
export function regionsFrom( grid, cols, rows, cell, width, height, limit = 30 ) {
	const seen = new Uint8Array( grid.length );
	const out = [];
	for ( let i = 0; i < grid.length; i++ ) {
		if ( ! grid[ i ] || seen[ i ] ) {
			continue;
		}
		let x0 = cols;
		let y0 = rows;
		let x1 = -1;
		let y1 = -1;
		let cells = 0;
		const stack = [ i ];
		seen[ i ] = 1;
		while ( stack.length ) {
			const c = stack.pop();
			const cx = c % cols;
			const cy = ( c - cx ) / cols;
			cells++;
			x0 = Math.min( x0, cx );
			y0 = Math.min( y0, cy );
			x1 = Math.max( x1, cx );
			y1 = Math.max( y1, cy );
			// 8-connected, with a one-cell gap allowed so nearby changes form one region.
			for ( let dy = -2; dy <= 2; dy++ ) {
				for ( let dx = -2; dx <= 2; dx++ ) {
					const nx = cx + dx;
					const ny = cy + dy;
					if ( nx < 0 || ny < 0 || nx >= cols || ny >= rows ) {
						continue;
					}
					const n = ny * cols + nx;
					if ( grid[ n ] && ! seen[ n ] ) {
						seen[ n ] = 1;
						stack.push( n );
					}
				}
			}
		}
		const x = x0 * cell;
		const y = y0 * cell;
		out.push( {
			box: [ x, y, Math.min( width, ( x1 + 1 ) * cell ) - x, Math.min( height, ( y1 + 1 ) * cell ) - y ],
			cells,
		} );
	}
	out.sort( ( a, b ) => b.cells - a.cells );
	return out.slice( 0, limit ).map( ( r ) => r.box );
}

/**
 * Percentage with three decimals.
 *
 * @param {number} part  Part.
 * @param {number} total Total.
 * @return {number} Percent.
 */
export function percent( part, total ) {
	return total > 0 ? Math.round( ( part / total ) * 100000 ) / 1000 : 0;
}
