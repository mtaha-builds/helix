/**
 * Must be the first import of the entry: lazy route chunks load from the
 * plugin's build/ folder (helixData.buildUrl), whatever the admin URL is.
 */
/* global __webpack_public_path__: writable */
const helixBoot = typeof window !== 'undefined' ? window.helixData || {} : {};
if ( helixBoot.buildUrl ) {
	// eslint-disable-next-line no-undef, camelcase
	__webpack_public_path__ = String( helixBoot.buildUrl ).replace( /\/?$/, '/' );
}
