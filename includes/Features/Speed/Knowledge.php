<?php
/**
 * Knowledge entries for speed findings.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

defined( 'ABSPATH' ) || exit;

/**
 * Fix guides keyed speed.<check>.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		return array(
			'speed.no_page_cache'       => array(
				'title'   => __( 'Turn on a page cache', 'helix' ),
				'summary' => __( 'Pages are built from scratch by PHP and the database on every visit.', 'helix' ),
				'why'     => __( 'A page cache saves the finished HTML of each page and hands it to the next visitor directly. Time to first byte usually drops from hundreds of milliseconds to a few, and the server can handle many more visitors.', 'helix' ),
				'steps'   => array(
					__( 'Ask your host first: many hosts offer a server-level cache (Varnish, nginx FastCGI cache, LiteSpeed). If they do, use theirs and leave Helix\'s cache off.', 'helix' ),
					__( 'Otherwise open Speed toolkit › Page cache and switch "Page cache" on. Logged-in users, carts, searches and pages with a query string are never cached.', 'helix' ),
					__( 'Add any page that must always be fresh (for example a page that shows live stock) to the exclusion list.', 'helix' ),
					__( 'Optional: click "Install drop-in" and add define( \'WP_CACHE\', true ); to wp-config.php yourself, so cached pages are served before WordPress loads. Helix never edits wp-config.php.', 'helix' ),
					__( 'Visit the site in a private window and check the response header X-Helix-Cache: HIT on the second visit.', 'helix' ),
				),
				'snippet'      => "define( 'WP_CACHE', true );",
				'snippet_lang' => 'php',
				'docs'    => array(
					array( __( 'WordPress: Optimization and caching', 'helix' ), 'https://developer.wordpress.org/advanced-administration/performance/cache/' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => 'performance',
			),
			'speed.images_uncompressed' => array(
				'title'   => __( 'Compress large images', 'helix' ),
				'summary' => __( 'Photos uploaded straight from a camera or phone are often several times larger than they need to be.', 'helix' ),
				'why'     => __( 'Images are usually the heaviest part of a page. Smaller files load faster on mobile connections and improve Largest Contentful Paint.', 'helix' ),
				'steps'   => array(
					__( 'Open Speed toolkit › Images.', 'helix' ),
					__( 'Leave quality at 82 (a good balance for photos) or lower it for more saving. Test a single image first and compare it with the original.', 'helix' ),
					__( 'Click "Compress library". Helix keeps a copy of every original in uploads/helix-speed/originals and only replaces a file when the new one is at least 2% smaller.', 'helix' ),
					__( 'Use "Restore" on any image (or "Restore all") to put the originals back.', 'helix' ),
					__( 'For new uploads, resize photos to the largest size your theme shows (often 2000 px wide) before uploading.', 'helix' ),
				),
				'docs'    => array(
					array( __( 'web.dev: Optimize images', 'helix' ), 'https://web.dev/learn/images/' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'performance',
			),
			'speed.render_blocking'     => array(
				'title'   => __( 'Defer render-blocking JavaScript', 'helix' ),
				'summary' => __( 'Scripts in the page head without defer or async stop the browser from showing anything until they have loaded.', 'helix' ),
				'why'     => __( 'Every blocking script adds its download and run time to First Contentful Paint. Most scripts (sliders, analytics, chat widgets) do not need to run before the page appears.', 'helix' ),
				'steps'   => array(
					__( 'Open Speed toolkit › CSS and JavaScript and switch on "Defer JavaScript". jQuery stays blocking by default because many themes use it in inline code.', 'helix' ),
					__( 'Click "Test this page" to open the page with the change applied only for you. Click around: menus, sliders, forms and cookie banners should work.', 'helix' ),
					__( 'If something breaks, add part of its file name (for example "slider") to the JavaScript exclusion list and test again.', 'helix' ),
					__( 'When everything works, switch on "Apply to visitors".', 'helix' ),
					__( 'For third-party widgets that are not needed straight away (chat, social embeds), "Delay JavaScript until interaction" saves even more.', 'helix' ),
				),
				'snippet'      => "<script src=\"slider.js\" defer></script>",
				'snippet_lang' => 'html',
				'docs'    => array(
					array( __( 'web.dev: Eliminate render-blocking resources', 'helix' ), 'https://developer.chrome.com/docs/lighthouse/performance/render-blocking-resources' ),
				),
				'effort'  => 'hour',
				'impact'  => 'medium',
				'pillar'  => 'performance',
			),
		);
	}
}
