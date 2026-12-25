<?php
/**
 * Knowledge entries for performance lab codes.
 *
 * @package Helix
 */

namespace Helix\Features\PerformanceLab;

defined( 'ABSPATH' ) || exit;

/**
 * Knowledge.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		$vitals_doc = array( 'web.dev: Web Vitals', 'https://web.dev/articles/vitals' );
		return array(
			'performance-lab.plugin_cost'     => array(
				'title'        => __( 'A plugin adds a lot of server time', 'helix' ),
				'summary'      => __( 'One plugin or theme spends a large share of each request in its hook callbacks.', 'helix' ),
				'why'          => __( 'Server time is paid on every uncached page view and every admin screen. It shows up as a slower Time to First Byte and a slower admin.', 'helix' ),
				'steps'        => array(
					__( 'Run the profile two or three times; one run is a single sample.', 'helix' ),
					__( 'Open the plugin row to see its query count and assets.', 'helix' ),
					__( 'Look for settings that limit where the plugin loads (only on the pages that need it).', 'helix' ),
					__( 'If it is still heavy, ask the plugin author or compare a lighter alternative on a staging copy.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => array( array( 'WordPress developer docs: Plugin performance', 'https://developer.wordpress.org/advanced-administration/performance/optimization/' ) ),
				'effort'       => 'hour',
				'impact'       => 'medium',
				'pillar'       => 'performance',
			),
			'performance-lab.field_lcp'       => array(
				'title'        => __( 'Largest Contentful Paint is slow for visitors', 'helix' ),
				'summary'      => __( 'The main content (often the hero image or heading) appears late on real devices.', 'helix' ),
				'why'          => __( 'LCP is a Core Web Vital that Google uses as a ranking signal, and visitors leave pages that look empty.', 'helix' ),
				'steps'        => array(
					__( 'Find the slowest pages in Performance lab › Web Vitals.', 'helix' ),
					__( 'Make sure the hero image is not lazy-loaded and has fetchpriority="high".', 'helix' ),
					__( 'Serve images at the displayed size in WebP or AVIF.', 'helix' ),
					__( 'Reduce render-blocking CSS and JavaScript in the head.', 'helix' ),
				),
				'snippet'      => '<img src="hero.webp" fetchpriority="high" width="1600" height="900" alt="…">',
				'snippet_lang' => 'html',
				'docs'         => array( array( 'web.dev: Optimize LCP', 'https://web.dev/articles/optimize-lcp' ), $vitals_doc ),
				'effort'       => 'hour',
				'impact'       => 'high',
				'pillar'       => 'performance',
			),
			'performance-lab.field_inp'       => array(
				'title'        => __( 'Interactions feel slow for visitors', 'helix' ),
				'summary'      => __( 'Clicks and taps take long to show a response (Interaction to Next Paint).', 'helix' ),
				'why'          => __( 'INP is a Core Web Vital. Slow responses usually come from heavy JavaScript running on the main thread.', 'helix' ),
				'steps'        => array(
					__( 'Check which plugins add the most scripts in the Profiler assets columns.', 'helix' ),
					__( 'Defer or remove scripts that are not needed on the page.', 'helix' ),
					__( 'Test menus, sliders and forms on a mid-range phone.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => array( array( 'web.dev: Optimize INP', 'https://web.dev/articles/optimize-inp' ), $vitals_doc ),
				'effort'       => 'day',
				'impact'       => 'high',
				'pillar'       => 'performance',
			),
			'performance-lab.field_cls'       => array(
				'title'        => __( 'The layout shifts while visitors read', 'helix' ),
				'summary'      => __( 'Content moves after it first appears (Cumulative Layout Shift).', 'helix' ),
				'why'          => __( 'CLS is a Core Web Vital. Shifting layouts cause mis-clicks and feel broken.', 'helix' ),
				'steps'        => array(
					__( 'Give images, videos and embeds width and height attributes.', 'helix' ),
					__( 'Reserve space for banners, cookie notices and ads.', 'helix' ),
					__( 'Use font-display: swap with fallback fonts of similar size.', 'helix' ),
				),
				'snippet'      => '<img src="photo.webp" width="1200" height="800" alt="…">',
				'snippet_lang' => 'html',
				'docs'         => array( array( 'web.dev: Optimize CLS', 'https://web.dev/articles/optimize-cls' ), $vitals_doc ),
				'effort'       => 'hour',
				'impact'       => 'medium',
				'pillar'       => 'performance',
			),
			'performance-lab.render_blocking' => array(
				'title'        => __( 'Render-blocking files in the page head', 'helix' ),
				'summary'      => __( 'Stylesheets and synchronous scripts in the head must download before anything is drawn.', 'helix' ),
				'why'          => __( 'Each blocking file delays First Contentful Paint and LCP, most on slow mobile connections.', 'helix' ),
				'steps'        => array(
					__( 'Add defer to scripts that do not need to run before the page is drawn.', 'helix' ),
					__( 'Load page-specific CSS only on the pages that use it.', 'helix' ),
					__( 'Combine or remove small stylesheets from plugins you do not use on that page.', 'helix' ),
				),
				'snippet'      => "wp_enqueue_script( 'my-script', \$src, array(), \$ver, array( 'strategy' => 'defer', 'in_footer' => true ) );",
				'snippet_lang' => 'php',
				'docs'         => array( array( 'web.dev: Eliminate render-blocking resources', 'https://developer.chrome.com/docs/lighthouse/performance/render-blocking-resources' ) ),
				'effort'       => 'hour',
				'impact'       => 'medium',
				'pillar'       => 'performance',
			),
			'performance-lab.slow_ttfb'       => array(
				'title'        => __( 'The server answers slowly', 'helix' ),
				'summary'      => __( 'Time to First Byte is high for uncached requests.', 'helix' ),
				'why'          => __( 'Nothing can be drawn until the first byte arrives. A page cache hides this for visitors, but not for logged-in users, carts or the admin.', 'helix' ),
				'steps'        => array(
					__( 'Run the Profiler to see which plugin or theme uses the server time.', 'helix' ),
					__( 'Check that a persistent object cache is available (your host may provide one).', 'helix' ),
					__( 'Look at slow database queries in the profile.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => array( array( 'web.dev: Optimize TTFB', 'https://web.dev/articles/optimize-ttfb' ) ),
				'effort'       => 'hour',
				'impact'       => 'medium',
				'pillar'       => 'performance',
			),
		);
	}
}
