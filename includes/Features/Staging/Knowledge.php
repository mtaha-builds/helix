<?php
/**
 * Knowledge entries for staging findings.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Fix guides keyed staging.<check>.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		return array(
			'staging.stale'     => array(
				'title'   => __( 'Refresh or delete old staging copies', 'helix' ),
				'summary' => __( 'A staging copy made by Helix has not been refreshed for a long time.', 'helix' ),
				'why'     => __( 'Live content, orders and settings keep changing after a copy is made. Pushing an old copy would bring old data back, and an unused copy takes disk space and runs outdated plugins.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix > Staging. Each copy shows when it was made.', 'helix' ),
					__( 'If you still have unfinished work on it, push only the folders you changed (for example Themes) rather than the database.', 'helix' ),
					__( 'Otherwise choose Delete, type the copy\'s name and confirm. Only the copy\'s own tables and folder are removed.', 'helix' ),
					__( 'Create a fresh copy the next time you need to test something.', 'helix' ),
				),
				'docs'    => array( array( __( 'WordPress: Test changes before going live', 'helix' ), 'https://developer.wordpress.org/advanced-administration/before-install/development/' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'maintenance',
			),
			'staging.indexable' => array(
				'title'   => __( 'Hide the staging copy from search engines', 'helix' ),
				'summary' => __( 'A staging copy no longer asks search engines to stay away, or no longer requires login.', 'helix' ),
				'why'     => __( 'An indexed staging copy is duplicate content that competes with the live site in search results, and visitors could see unfinished work.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix > Staging and choose "Repair protection" on the copy. Helix puts back its guard plugin (login required, noindex, no email) and turns "Discourage search engines" back on in the copy.', 'helix' ),
					__( 'If the copy was already indexed, ask Google to remove it with the Removals tool in Search Console for the staging address.', 'helix' ),
					__( 'If you do not need the copy any more, delete it instead.', 'helix' ),
				),
				'docs'    => array( array( __( 'Google: Block indexing with noindex', 'helix' ), 'https://developers.google.com/search/docs/crawling-indexing/block-indexing' ) ),
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => 'maintenance',
			),
		);
	}
}
