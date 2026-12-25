<?php
/**
 * Plain-English advice for the Lighthouse audits that show up most on WordPress sites.
 *
 * @package Helix
 */

namespace Helix\Features\SpeedTests;

defined( 'ABSPATH' ) || exit;

/**
 * Built-in rules only (no AI). Unknown audits fall back to a generic hint.
 */
final class Advice {

	/**
	 * Audit id aliases (Lighthouse 12 "insights" share advice with the older audits).
	 *
	 * @var array
	 */
	private static $alias = array(
		'render-blocking-insight'        => 'render-blocking-resources',
		'image-delivery-insight'         => 'uses-optimized-images',
		'modern-image-formats'           => 'uses-optimized-images',
		'uses-responsive-images'         => 'uses-optimized-images',
		'document-latency-insight'       => 'server-response-time',
		'font-display-insight'           => 'font-display',
		'lcp-discovery-insight'          => 'prioritize-lcp-image',
		'lcp-lazy-loaded'                => 'prioritize-lcp-image',
		'cache-insight'                  => 'uses-long-cache-ttl',
		'third-parties-insight'          => 'third-party-summary',
		'dom-size-insight'               => 'dom-size',
		'cls-culprits-insight'           => 'layout-shifts',
		'layout-shift-elements'          => 'layout-shifts',
		'unsized-images'                 => 'layout-shifts',
		'legacy-javascript-insight'      => 'legacy-javascript',
		'duplicated-javascript-insight'  => 'legacy-javascript',
		'duplicated-javascript'          => 'legacy-javascript',
		'unminified-javascript'          => 'unminified-css',
		'mainthread-work-breakdown'      => 'bootup-time',
		'long-tasks'                     => 'bootup-time',
		'network-dependency-tree-insight' => 'render-blocking-resources',
		'lcp-phases-insight'             => 'prioritize-lcp-image',
		'largest-contentful-paint-element' => 'prioritize-lcp-image',
		'efficient-animated-content'     => 'uses-optimized-images',
	);

	/**
	 * Whether we have specific advice.
	 *
	 * @param string $id Audit id.
	 * @return bool
	 */
	public static function known( $id ) {
		$id = isset( self::$alias[ $id ] ) ? self::$alias[ $id ] : $id;
		return isset( self::map()[ $id ] );
	}

	/**
	 * Advice text.
	 *
	 * @param string $id Audit id.
	 * @return string
	 */
	public static function get( $id ) {
		$id  = isset( self::$alias[ $id ] ) ? self::$alias[ $id ] : $id;
		$map = self::map();
		return isset( $map[ $id ] ) ? $map[ $id ] : __( 'Open the full report on PageSpeed Insights for the files involved, then fix the biggest item first and test again.', 'helix' );
	}

	/**
	 * Map.
	 *
	 * @return array
	 */
	private static function map() {
		return array(
			'render-blocking-resources' => __( 'CSS and script files in the page head stop the browser from drawing anything until they load. Load scripts with "defer", inline only the small CSS needed for the top of the page, and remove plugin styles from pages that do not use them.', 'helix' ),
			'unused-css-rules'          => __( 'The page downloads styles it never uses, often from page builders or plugins loaded on every page. Turn off plugin assets on pages that do not need them, or use your theme or builder setting that loads CSS per widget.', 'helix' ),
			'unused-javascript'         => __( 'Scripts are downloaded but most of their code is not used on this page. Remove plugins you no longer need, and load sliders, maps, chat or form scripts only on the pages that use them.', 'helix' ),
			'uses-optimized-images'     => __( 'Images are bigger than they need to be. Upload images close to the size they are shown at, serve WebP or AVIF, and let WordPress pick the right size with srcset (core does this for images inserted from the media library).', 'helix' ),
			'offscreen-images'          => __( 'Images below the fold load straight away. Give them loading="lazy" (WordPress adds it automatically to content images) and check that sliders and builder images do the same.', 'helix' ),
			'unminified-css'            => __( 'Some CSS or JavaScript files are not minified. Your host, a CDN or the build step of your theme can minify them; most WordPress.com sites get this through the edge cache.', 'helix' ),
			'uses-text-compression'     => __( 'Text files are sent without compression. Ask your host to turn on gzip or Brotli; on WordPress.com this is already on, so the file is probably served from another domain.', 'helix' ),
			'server-response-time'      => __( 'The server takes a long time to send the first byte of the page. Use page caching, check the slowest plugins in Helix Profiler, and look at slow database queries.', 'helix' ),
			'redirects'                 => __( 'The page goes through one or more redirects before it loads. Link straight to the final address (for example https and the right www setting).', 'helix' ),
			'font-display'              => __( 'Text stays invisible while web fonts load. Add font-display: swap to your @font-face rules, or self-host the fonts with that setting.', 'helix' ),
			'prioritize-lcp-image'      => __( 'The biggest element on the screen (often the hero image) is found late or lazy-loaded. Do not lazy-load the first image, add fetchpriority="high" to it, and avoid setting it as a CSS background.', 'helix' ),
			'uses-long-cache-ttl'       => __( 'Static files are cached for a short time, so repeat visitors download them again. Set long cache headers on versioned CSS, JS, fonts and images (your host or CDN controls this).', 'helix' ),
			'third-party-summary'       => __( 'Code from other companies (analytics, chat, video, ads, tag managers) slows the page. Remove tags you no longer use and load the rest after the page is interactive.', 'helix' ),
			'dom-size'                  => __( 'The page has a very large number of HTML elements, which makes every style and script change slower. Simplify nested page-builder sections and long menus, and paginate long lists.', 'helix' ),
			'bootup-time'               => __( 'JavaScript keeps the main thread busy, so taps and clicks feel slow. Find the heaviest scripts in the report, remove what is not needed and defer the rest.', 'helix' ),
			'layout-shifts'             => __( 'Content moves while the page loads. Give images, videos and embeds width and height attributes, reserve space for banners and ads, and avoid inserting content above what is already on screen.', 'helix' ),
			'legacy-javascript'         => __( 'Scripts ship old-browser code or the same library twice. Update the plugin or theme that loads them, or remove one of the duplicates.', 'helix' ),
			'total-byte-weight'         => __( 'The page is heavy to download. Compress images and video, remove unused fonts and scripts, and avoid autoplaying background video on phones.', 'helix' ),
			'uses-rel-preconnect'       => __( 'The page connects late to other domains it needs early (fonts, CDN). Add a preconnect hint for the one or two most important domains.', 'helix' ),
			'critical-request-chains'   => __( 'Files depend on each other in long chains, so they load one after another. Load key CSS and fonts early and avoid @import inside CSS.', 'helix' ),
		);
	}
}
