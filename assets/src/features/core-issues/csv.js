/**
 * Client-side CSV export of the issues matching the current filter.
 * Fetches GET /issues page by page (100 per page, capped) and builds a CSV
 * file in the browser; nothing leaves the site. Cells that a spreadsheet
 * would treat as formulas are prefixed with an apostrophe.
 */
import { api } from '../../app';
import {
	categoryLabel,
	SEVERITY_MAP,
	ISSUE_STATUS_MAP,
} from '../../app/labels';

export const EXPORT_CAP = 5000;

function cell( v ) {
	let s = v === null || v === undefined ? '' : String( v );
	if ( /^[=+\-@\t\r]/.test( s ) ) {
		s = "'" + s;
	}
	if ( /[",\n\r]/.test( s ) ) {
		s = '"' + s.replace( /"/g, '""' ) + '"';
	}
	return s;
}

function recommendationText( rec ) {
	let r = rec;
	if ( typeof r === 'string' ) {
		try {
			r = JSON.parse( r );
		} catch {
			return r;
		}
	}
	if ( ! r || typeof r !== 'object' ) {
		return '';
	}
	return r.how || r.what || '';
}

export async function fetchAllIssues( query, onProgress ) {
	const all = [];
	let page = 1;
	let pages = 1;
	let total = 0;
	do {
		const res = await api.getIssues( { ...query, page, per_page: 100 } );
		const items = ( res && res.items ) || [];
		total = res && res.total ? res.total : items.length;
		pages = res && res.pages ? res.pages : 1;
		all.push( ...items );
		if ( onProgress ) {
			onProgress( all.length, total );
		}
		page++;
	} while ( page <= pages && all.length < EXPORT_CAP );
	return { items: all.slice( 0, EXPORT_CAP ), total };
}

export function buildCsv( items, headers ) {
	const rows = [ headers.map( cell ).join( ',' ) ];
	items.forEach( ( i ) => {
		rows.push(
			[
				i.number,
				( SEVERITY_MAP[ i.severity ] || {} ).label || i.severity,
				i.confidence,
				( ISSUE_STATUS_MAP[ i.status ] || {} ).label || i.status,
				i.category_label || categoryLabel( i.category ),
				i.type,
				i.title,
				i.first_detected,
				i.last_detected,
				i.occurrence_count,
				i.detection_count,
				recommendationText( i.recommendation ),
			]
				.map( cell )
				.join( ',' )
		);
	} );
	// BOM so spreadsheet apps read UTF-8 correctly.
	return '\uFEFF' + rows.join( '\r\n' ) + '\r\n';
}

export function downloadText( text, filename, type = 'text/csv' ) {
	const blob = new window.Blob( [ text ], { type: type + ';charset=utf-8' } );
	const url = window.URL.createObjectURL( blob );
	const a = document.createElement( 'a' );
	a.href = url;
	a.download = filename;
	a.rel = 'noopener';
	document.body.appendChild( a );
	a.click();
	document.body.removeChild( a );
	window.setTimeout( () => window.URL.revokeObjectURL( url ), 2000 );
}
