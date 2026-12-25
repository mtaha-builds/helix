/**
 * Form definitions for the structured-data editor and the pure node <-> form
 * conversion. Field keys are dotted schema.org paths ("address.streetAddress").
 * Kinds: text, url, date, textarea, select, lines (array of strings), faq,
 * search (WebSite SearchAction), auto (BreadcrumbList built per page).
 */
import { __ } from '@wordpress/i18n';

const T = ( key, label, extra = {} ) => ( { key, label, kind: 'text', ...extra } );
const U = ( key, label, extra = {} ) => ( { key, label, kind: 'url', ...extra } );
const D = ( key, label, extra = {} ) => ( { key, label, kind: 'date', ...extra } );
const X = ( key, label, extra = {} ) => ( { key, label, kind: 'textarea', ...extra } );

const ADDRESS = [
	T( 'address.streetAddress', __( 'Street address', 'helix' ), { required: true } ),
	T( 'address.addressLocality', __( 'City', 'helix' ) ),
	T( 'address.addressRegion', __( 'Region / province', 'helix' ) ),
	T( 'address.postalCode', __( 'Postal code', 'helix' ) ),
	T( 'address.addressCountry', __( 'Country code', 'helix' ), { help: __( 'Two letters, for example CA or US.', 'helix' ) } ),
];

export const TYPES = {
	Organization: {
		label: __( 'Organization', 'helix' ),
		hint: __( 'Your company: name, logo and social profiles. Usually site-wide.', 'helix' ),
		fields: [ T( 'name', __( 'Name', 'helix' ), { required: true, def: '{{site_name}}' } ), U( 'url', __( 'Website', 'helix' ), { required: true, def: '{{site_url}}' } ), U( 'logo', __( 'Logo URL', 'helix' ), { def: '{{logo}}' } ), T( 'telephone', __( 'Phone', 'helix' ) ), T( 'email', __( 'Email', 'helix' ) ), { key: 'sameAs', label: __( 'Social profile URLs', 'helix' ), kind: 'lines', help: __( 'One per line.', 'helix' ) } ],
	},
	LocalBusiness: {
		label: __( 'Local business', 'helix' ),
		hint: __( 'A shop or office customers can visit.', 'helix' ),
		fields: [ T( 'name', __( 'Name', 'helix' ), { required: true, def: '{{site_name}}' } ), U( 'url', __( 'Website', 'helix' ), { def: '{{site_url}}' } ), U( 'image', __( 'Photo URL', 'helix' ), { def: '{{logo}}' } ), T( 'telephone', __( 'Phone', 'helix' ) ), ...ADDRESS, T( 'openingHours', __( 'Opening hours', 'helix' ), { help: __( 'For example Mo-Fr 09:00-17:00', 'helix' ) } ), T( 'priceRange', __( 'Price range', 'helix' ), { help: '$$' } ), T( 'geo.latitude', __( 'Latitude', 'helix' ) ), T( 'geo.longitude', __( 'Longitude', 'helix' ) ) ],
	},
	WebSite: {
		label: __( 'Website (with search box)', 'helix' ),
		hint: __( 'The site itself; can add a search box hint for Google.', 'helix' ),
		fields: [ T( 'name', __( 'Site name', 'helix' ), { required: true, def: '{{site_name}}' } ), U( 'url', __( 'Home page', 'helix' ), { required: true, def: '{{site_url}}' } ), { key: 'potentialAction', label: __( 'Add a SearchAction (site search)', 'helix' ), kind: 'search', def: true } ],
	},
	Article: {
		label: __( 'Article', 'helix' ),
		hint: __( 'News or long-form content. Use placeholders to fill it per post.', 'helix' ),
		fields: [ T( 'headline', __( 'Headline', 'helix' ), { required: true, def: '{{title}}' } ), X( 'description', __( 'Summary', 'helix' ), { def: '{{excerpt}}' } ), U( 'image', __( 'Image URL', 'helix' ), { def: '{{image}}' } ), D( 'datePublished', __( 'Published', 'helix' ), { def: '{{date_published}}' } ), D( 'dateModified', __( 'Updated', 'helix' ), { def: '{{date_modified}}' } ), T( 'author.name', __( 'Author', 'helix' ), { def: '{{author}}' } ), T( 'publisher.name', __( 'Publisher', 'helix' ), { def: '{{site_name}}' } ), U( 'mainEntityOfPage', __( 'Page URL', 'helix' ), { def: '{{page_url}}' } ) ],
	},
	BlogPosting: {
		label: __( 'Blog post', 'helix' ),
		hint: __( 'Like Article, for blog posts.', 'helix' ),
		fields: null,
	},
	FAQPage: {
		label: __( 'FAQ', 'helix' ),
		hint: __( 'Questions and answers that are visible on the page.', 'helix' ),
		fields: [ { key: 'mainEntity', label: __( 'Questions', 'helix' ), kind: 'faq', required: true } ],
	},
	Product: {
		label: __( 'Product', 'helix' ),
		hint: __( 'A product you sell. Google needs a price, review or rating to show it.', 'helix' ),
		fields: [ T( 'name', __( 'Name', 'helix' ), { required: true, def: '{{title}}' } ), X( 'description', __( 'Description', 'helix' ), { def: '{{excerpt}}' } ), U( 'image', __( 'Image URL', 'helix' ), { def: '{{image}}' } ), T( 'brand.name', __( 'Brand', 'helix' ) ), T( 'sku', __( 'SKU', 'helix' ) ), T( 'offers.price', __( 'Price', 'helix' ) ), T( 'offers.priceCurrency', __( 'Currency', 'helix' ), { help: __( 'Three letters, for example CAD.', 'helix' ) } ), { key: 'offers.availability', label: __( 'Availability', 'helix' ), kind: 'select', options: [ [ '', __( 'Not set', 'helix' ) ], [ 'https://schema.org/InStock', __( 'In stock', 'helix' ) ], [ 'https://schema.org/OutOfStock', __( 'Out of stock', 'helix' ) ], [ 'https://schema.org/PreOrder', __( 'Pre-order', 'helix' ) ] ] }, U( 'offers.url', __( 'Product URL', 'helix' ), { def: '{{page_url}}' } ) ],
	},
	BreadcrumbList: {
		label: __( 'Breadcrumbs', 'helix' ),
		hint: __( 'Built automatically for each page from its parents or category.', 'helix' ),
		fields: [ { key: 'itemListElement', label: __( 'Breadcrumb trail', 'helix' ), kind: 'auto' } ],
	},
	Person: {
		label: __( 'Person', 'helix' ),
		hint: __( 'A person, for example the author or the owner.', 'helix' ),
		fields: [ T( 'name', __( 'Name', 'helix' ), { required: true } ), T( 'jobTitle', __( 'Job title', 'helix' ) ), U( 'url', __( 'Profile page', 'helix' ) ), U( 'image', __( 'Photo URL', 'helix' ) ), T( 'worksFor.name', __( 'Works for', 'helix' ), { def: '{{site_name}}' } ), { key: 'sameAs', label: __( 'Profile URLs', 'helix' ), kind: 'lines' } ],
	},
	Event: {
		label: __( 'Event', 'helix' ),
		hint: __( 'An event with a date and a place (or online).', 'helix' ),
		fields: [ T( 'name', __( 'Name', 'helix' ), { required: true, def: '{{title}}' } ), X( 'description', __( 'Description', 'helix' ), { def: '{{excerpt}}' } ), D( 'startDate', __( 'Starts', 'helix' ), { required: true, help: '2026-05-31T19:00-04:00' } ), D( 'endDate', __( 'Ends', 'helix' ) ), { key: 'eventAttendanceMode', label: __( 'Attendance', 'helix' ), kind: 'select', options: [ [ 'https://schema.org/OfflineEventAttendanceMode', __( 'In person', 'helix' ) ], [ 'https://schema.org/OnlineEventAttendanceMode', __( 'Online', 'helix' ) ], [ 'https://schema.org/MixedEventAttendanceMode', __( 'Both', 'helix' ) ] ] }, { key: 'eventStatus', label: __( 'Status', 'helix' ), kind: 'select', options: [ [ 'https://schema.org/EventScheduled', __( 'Scheduled', 'helix' ) ], [ 'https://schema.org/EventPostponed', __( 'Postponed', 'helix' ) ], [ 'https://schema.org/EventCancelled', __( 'Cancelled', 'helix' ) ] ] }, T( 'location.name', __( 'Venue name', 'helix' ), { required: true } ), T( 'location.address.streetAddress', __( 'Venue address', 'helix' ) ), T( 'location.address.addressLocality', __( 'Venue city', 'helix' ) ), U( 'image', __( 'Image URL', 'helix' ), { def: '{{image}}' } ), T( 'offers.price', __( 'Ticket price', 'helix' ) ), T( 'offers.priceCurrency', __( 'Currency', 'helix' ) ), U( 'offers.url', __( 'Ticket URL', 'helix' ) ) ],
	},
	Service: {
		label: __( 'Service', 'helix' ),
		hint: __( 'A service you offer, such as installation or consulting.', 'helix' ),
		fields: [ T( 'name', __( 'Name', 'helix' ), { required: true, def: '{{title}}' } ), T( 'serviceType', __( 'Service type', 'helix' ) ), X( 'description', __( 'Description', 'helix' ), { def: '{{excerpt}}' } ), T( 'provider.name', __( 'Provided by', 'helix' ), { def: '{{site_name}}' } ), T( 'areaServed', __( 'Area served', 'helix' ) ), U( 'url', __( 'Page URL', 'helix' ), { def: '{{page_url}}' } ) ],
	},
};
TYPES.BlogPosting.fields = TYPES.Article.fields;

/** Nested @type for known sub-objects. */
const SUBTYPES = { address: 'PostalAddress', 'location.address': 'PostalAddress', geo: 'GeoCoordinates', author: 'Person', publisher: 'Organization', brand: 'Brand', offers: 'Offer', location: 'Place', worksFor: 'Organization', provider: 'Organization' };

export const PLACEHOLDERS = [ 'site_name', 'site_url', 'site_description', 'logo', 'page_url', 'title', 'excerpt', 'image', 'date_published', 'date_modified', 'author' ];

export function defaults( type ) {
	const v = {};
	( TYPES[ type ].fields || [] ).forEach( ( f ) => {
		if ( f.def !== undefined ) {
			v[ f.key ] = f.def;
		}
		if ( f.kind === 'faq' ) {
			v[ f.key ] = [ { q: '', a: '' } ];
		}
	} );
	return v;
}

function setPath( obj, path, value ) {
	const parts = path.split( '.' );
	let cur = obj;
	let prefix = '';
	parts.forEach( ( p, i ) => {
		prefix = prefix ? prefix + '.' + p : p;
		if ( i === parts.length - 1 ) {
			cur[ p ] = value;
			return;
		}
		if ( ! cur[ p ] || typeof cur[ p ] !== 'object' ) {
			cur[ p ] = SUBTYPES[ prefix ] ? { '@type': SUBTYPES[ prefix ] } : {};
		}
		cur = cur[ p ];
	} );
}

function getPath( obj, path ) {
	return path.split( '.' ).reduce( ( o, p ) => ( o && typeof o === 'object' ? o[ p ] : undefined ), obj );
}

/** Form values -> schema.org node. Empty values are left out. */
export function toNode( type, values ) {
	const node = { '@type': type };
	( TYPES[ type ].fields || [] ).forEach( ( f ) => {
		const v = values[ f.key ];
		if ( f.kind === 'faq' ) {
			const qs = ( v || [] ).filter( ( x ) => x.q || x.a ).map( ( x ) => ( { '@type': 'Question', name: x.q, acceptedAnswer: { '@type': 'Answer', text: x.a } } ) );
			if ( qs.length ) {
				node.mainEntity = qs;
			}
		} else if ( f.kind === 'search' ) {
			if ( v ) {
				node.potentialAction = { '@type': 'SearchAction', target: { '@type': 'EntryPoint', urlTemplate: '{{search_url}}' }, 'query-input': 'required name=search_term_string' };
			}
		} else if ( f.kind === 'auto' ) {
			node.itemListElement = 'auto';
		} else if ( f.kind === 'lines' ) {
			const list = String( v || '' ).split( /\n/ ).map( ( s ) => s.trim() ).filter( Boolean );
			if ( list.length ) {
				node[ f.key ] = list;
			}
		} else if ( v !== undefined && v !== null && String( v ).trim() !== '' ) {
			setPath( node, f.key, String( v ).trim() );
		}
	} );
	return node;
}

/** schema.org node -> form values (inverse of toNode for the fields we know). */
export function toValues( node ) {
	const type = node[ '@type' ];
	const v = {};
	( ( TYPES[ type ] && TYPES[ type ].fields ) || [] ).forEach( ( f ) => {
		if ( f.kind === 'faq' ) {
			v[ f.key ] = ( node.mainEntity || [] ).map( ( q ) => ( { q: q.name || '', a: ( q.acceptedAnswer && q.acceptedAnswer.text ) || '' } ) );
		} else if ( f.kind === 'search' ) {
			v[ f.key ] = !! node.potentialAction;
		} else if ( f.kind === 'lines' ) {
			v[ f.key ] = ( Array.isArray( node[ f.key ] ) ? node[ f.key ] : [] ).join( '\n' );
		} else if ( f.kind !== 'auto' ) {
			const x = getPath( node, f.key );
			if ( x !== undefined ) {
				v[ f.key ] = x;
			}
		}
	} );
	return v;
}

/** Client-side check mirroring the server rules (the server is the source of truth). */
export function quickErrors( type, values ) {
	const errs = {};
	( TYPES[ type ].fields || [] ).forEach( ( f ) => {
		const v = values[ f.key ];
		if ( f.required && f.kind !== 'faq' && ( v === undefined || String( v ).trim() === '' ) ) {
			errs[ f.key ] = __( 'Required', 'helix' );
		}
		if ( f.kind === 'url' && v && String( v ).indexOf( '{{' ) === -1 && ! /^https?:\/\/\S+$/i.test( String( v ) ) ) {
			errs[ f.key ] = __( 'Use a full URL starting with https://', 'helix' );
		}
		if ( f.kind === 'date' && v && String( v ).indexOf( '{{' ) === -1 && ! /^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?([+-]\d{2}:?\d{2}|Z)?)?$/.test( String( v ) ) ) {
			errs[ f.key ] = __( 'Use an ISO date such as 2026-05-31 or 2026-05-31T19:00-04:00', 'helix' );
		}
		if ( f.kind === 'faq' && ! ( v || [] ).some( ( x ) => x.q && x.a ) ) {
			errs[ f.key ] = __( 'Add at least one question with an answer', 'helix' );
		}
	} );
	return errs;
}
