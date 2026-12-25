<?php
/**
 * Knowledge entries for link findings.
 *
 * @package Helix
 */

namespace Helix\Features\Links;

defined( 'ABSPATH' ) || exit;

/**
 * Fix guides keyed links.<check>.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		$docs = array( __( 'WordPress: Links and the block editor', 'helix' ), 'https://wordpress.org/documentation/article/link/' );
		return array(
			'links.broken'    => array(
				'title'   => __( 'Fix broken links', 'helix' ),
				'summary' => __( 'A link on the site leads to a page that does not exist or cannot be reached.', 'helix' ),
				'why'     => __( 'Visitors hit a dead end, trust drops and search engines waste crawl time on pages that are gone.', 'helix' ),
				'steps'   => array(
					__( 'Open Links and filter by "Broken".', 'helix' ),
					__( 'Select a link to see every place it is used (post, menu or widget, with the link text).', 'helix' ),
					__( 'Use "Edit" next to each place to open the editor, then update the address or remove the link.', 'helix' ),
					__( 'For pages you moved on purpose, add a redirect from the old address instead of editing every link.', 'helix' ),
					__( 'Use "Recheck" to confirm the fix.', 'helix' ),
				),
				'docs'    => array( $docs ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'content',
			),
			'links.redirects' => array(
				'title'   => __( 'Point links at their final address', 'helix' ),
				'summary' => __( 'Links that work but go through one or more redirects first.', 'helix' ),
				'why'     => __( 'Each redirect adds a round trip for visitors and crawlers; chains can break when one hop changes.', 'helix' ),
				'steps'   => array(
					__( 'Open Links and filter by "Redirect"; the final address is shown under each link.', 'helix' ),
					__( 'Edit the source and replace the old address with the final one.', 'helix' ),
					__( 'Links to http:// addresses that redirect to https:// are the most common case: update them to https://.', 'helix' ),
				),
				'docs'    => array( array( __( 'Google: Redirects and Google Search', 'helix' ), 'https://developers.google.com/search/docs/crawling-indexing/301-redirects' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'seo',
			),
			'links.warnings'  => array(
				'title'   => __( 'Review links that could not be verified', 'helix' ),
				'summary' => __( 'The link checker got an answer it cannot treat as working or broken.', 'helix' ),
				'why'     => __( 'Some sites block automated checks (401/403/429), time out once, or show a "not found" page with a 200 status (soft 404). These need a human look.', 'helix' ),
				'steps'   => array(
					__( 'Open Links and filter by "Warning". The reason is shown on each row.', 'helix' ),
					__( 'Open the link in a browser. If it works, choose "Ignore" so it stops being reported.', 'helix' ),
					__( 'If it is really gone, edit the source like a broken link.', 'helix' ),
					__( 'Server errors and timeouts are checked again on the next run before they are marked broken.', 'helix' ),
				),
				'docs'    => array( array( __( 'Google: Soft 404 errors', 'helix' ), 'https://developers.google.com/search/docs/crawling-indexing/http-network-errors#soft-404-errors' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'content',
			),
		);
	}
}
