<?php
/**
 * Fix guides for seo-suite findings.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

defined( 'ABSPATH' ) || exit;

/**
 * Keyed seo-suite.<check>.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		return array(
			'seo-suite.gsc_not_connected' => array(
				'title'   => __( 'Connect Google Search Console', 'helix' ),
				'summary' => __( 'Search Console is Google\'s free report of how your site appears in search. Helix reads it with read-only access.', 'helix' ),
				'why'     => __( 'It is the only reliable source for the searches people use to find you, your pages\' clicks and positions, and indexing problems.', 'helix' ),
				'steps'   => array(
					__( 'In Google Cloud Console, create a project (or pick one) and enable the "Google Search Console API".', 'helix' ),
					__( 'Under APIs & Services › OAuth consent screen, choose External (or Internal for Workspace), add your email as a test user and the scope webmasters.readonly.', 'helix' ),
					__( 'Under Credentials, create an OAuth client ID of type "Web application" and paste the redirect URI shown in Helix under "Authorised redirect URIs".', 'helix' ),
					__( 'Copy the client ID and secret into Helix › Search and redirects › Search Console and press Connect.', 'helix' ),
					__( 'Pick the Search Console property for this site and run the first sync.', 'helix' ),
				),
				'docs'    => array(
					array( __( 'Google: Search Console API', 'helix' ), 'https://developers.google.com/webmaster-tools' ),
					array( __( 'Google: Set up OAuth 2.0', 'helix' ), 'https://support.google.com/cloud/answer/6158849' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'seo',
			),
			'seo-suite.losing_clicks'     => array(
				'title'   => __( 'Recover a page that is losing search clicks', 'helix' ),
				'summary' => __( 'The page got far fewer clicks from Google in the last 28 days than in the 28 days before.', 'helix' ),
				'why'     => __( 'Lost clicks are lost visitors and enquiries. Catching a drop early makes it easier to find the cause.', 'helix' ),
				'steps'   => array(
					__( 'Open Search Console in Helix, choose "Losers" and select the page to compare position and impressions.', 'helix' ),
					__( 'If the position fell: check whether the content is still current and complete compared with the pages now above it.', 'helix' ),
					__( 'If impressions fell but the position held: demand may be seasonal; compare with the same period last year in Search Console.', 'helix' ),
					__( 'Inspect the URL in Helix to confirm it is still indexed and that Google picked your canonical.', 'helix' ),
					__( 'Check recent changes: a new title, a changed URL without a redirect, or a noindex tag are common causes.', 'helix' ),
				),
				'docs'    => array( array( __( 'Google: Debugging drops in Search traffic', 'helix' ), 'https://developers.google.com/search/docs/monitor-debug/debugging-search-traffic-drops' ) ),
				'effort'  => 'hour',
				'impact'  => 'high',
				'pillar'  => 'seo',
			),
			'seo-suite.traffic_404'       => array(
				'title'   => __( 'Redirect missing addresses that still get visits', 'helix' ),
				'summary' => __( 'People (not bots) keep requesting an address on your site that returns "page not found".', 'helix' ),
				'why'     => __( 'Each visit is a dead end. Usually the page moved or an old link elsewhere still points at it.', 'helix' ),
				'steps'   => array(
					__( 'Open Search and redirects › 404 log. The last referrer shows where visitors came from.', 'helix' ),
					__( 'Choose "Create redirect", pick the closest live page and keep the 301 (permanent) code.', 'helix' ),
					__( 'If the content is gone for good with no replacement, use 410 (gone) instead.', 'helix' ),
					__( 'If the referrer is your own site, also fix the link at its source (see Links).', 'helix' ),
					__( 'Use "Ignore" for junk requests such as old scripts or probing by scanners.', 'helix' ),
				),
				'docs'    => array( array( __( 'Google: Redirects and Google Search', 'helix' ), 'https://developers.google.com/search/docs/crawling-indexing/301-redirects' ) ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'seo',
			),
			'seo-suite.redirect_loops'    => array(
				'title'   => __( 'Break a redirect loop', 'helix' ),
				'summary' => __( 'A chain of redirects leads back to an address it already visited.', 'helix' ),
				'why'     => __( 'Browsers give up with "too many redirects", so the page cannot be opened at all.', 'helix' ),
				'steps'   => array(
					__( 'Open Search and redirects › Redirects. Rules in a loop carry a "Loop" badge with the full chain.', 'helix' ),
					__( 'Decide which address is the real, final page.', 'helix' ),
					__( 'Edit the rule that points away from the final page, or switch it off.', 'helix' ),
					__( 'If another plugin or the server also redirects these addresses, keep the rule in one place only.', 'helix' ),
				),
				'docs'    => array( array( __( 'MDN: Redirections in HTTP', 'helix' ), 'https://developer.mozilla.org/en-US/docs/Web/HTTP/Redirections' ) ),
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => 'seo',
			),
			'seo-suite.schema_errors'     => array(
				'title'   => __( 'Fix structured data errors', 'helix' ),
				'summary' => __( 'Structured data edited in Helix is missing required fields or has invalid values.', 'helix' ),
				'why'     => __( 'Search engines ignore invalid structured data, so the page cannot get rich results. Helix does not print items with errors.', 'helix' ),
				'steps'   => array(
					__( 'Open Search and redirects › Structured data and pick the page or template.', 'helix' ),
					__( 'The editor lists each error next to its field. Fill in required fields and use full https:// URLs and ISO dates.', 'helix' ),
					__( 'Check the live JSON preview, save, then test the page in Google\'s Rich Results Test.', 'helix' ),
				),
				'docs'    => array(
					array( __( 'Google: Rich Results Test', 'helix' ), 'https://search.google.com/test/rich-results' ),
					array( __( 'Google: Structured data guidelines', 'helix' ), 'https://developers.google.com/search/docs/appearance/structured-data/sd-policies' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'seo',
			),
		);
	}
}
