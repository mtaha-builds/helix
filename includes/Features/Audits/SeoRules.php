<?php
/**
 * SEO issue catalogue: titles, severities and advice.
 *
 * @package Helix
 */

namespace Helix\Features\Audits;

defined( 'ABSPATH' ) || exit;

/**
 * Codes are short snake_case; the knowledge code is "audits.seo.<code>".
 */
final class SeoRules {

	/**
	 * Cache.
	 *
	 * @var array|null
	 */
	private static $rules = null;

	/**
	 * Catalogue: code => [ title, severity, scope page|site, summary, steps[], effort, impact ].
	 *
	 * @return array
	 */
	public static function all() {
		if ( null !== self::$rules ) {
			return self::$rules;
		}
		$p    = __( 'In the page editor, open the SEO panel of your SEO plugin and edit it there.', 'helix' );
		$none = __( 'Without an SEO plugin, WordPress uses the page title and theme templates; an SEO plugin lets you edit this per page.', 'helix' );

		self::$rules = array(
			// Site-level.
			'search_discouraged'      => array( __( 'Search engines are asked not to index the site', 'helix' ), 'critical', 'site', __( 'Settings > Reading > "Discourage search engines" is on. Fine on staging, harmful on a live site.', 'helix' ), array( __( 'Go to Settings > Reading.', 'helix' ), __( 'Untick "Discourage search engines from indexing this site" once the site is live.', 'helix' ) ), 'minutes', 'high' ),
			'robots_disallow_all'     => array( __( 'robots.txt blocks the whole site', 'helix' ), 'critical', 'site', __( 'robots.txt contains "Disallow: /" for all crawlers. This is typical of a staging copy and stops search engines crawling every page.', 'helix' ), array( __( 'Open /robots.txt in a browser and find the "User-agent: *" group.', 'helix' ), __( 'Remove "Disallow: /" (or the physical robots.txt file left over from staging).', 'helix' ) ), 'minutes', 'high' ),
			'robots_missing'          => array( __( 'robots.txt returns 404', 'helix' ), 'low', 'site', __( 'No robots.txt was served. WordPress normally generates one; a server rule or plugin may be blocking it.', 'helix' ), array( __( 'Visit /robots.txt and check the server or security plugin rules.', 'helix' ) ), 'minutes', 'low' ),
			'robots_no_sitemap'       => array( __( 'robots.txt does not point to a sitemap', 'helix' ), 'low', 'site', __( 'Adding a Sitemap: line helps crawlers find all your pages.', 'helix' ), array( __( 'Most SEO plugins add the line automatically when their sitemap is enabled.', 'helix' ) ), 'minutes', 'low' ),
			'sitemap_missing'         => array( __( 'No XML sitemap found', 'helix' ), 'medium', 'site', __( 'None of the usual sitemap addresses answered. Search engines discover pages more slowly without one.', 'helix' ), array( __( 'Enable the sitemap in your SEO plugin, or keep the WordPress core sitemap (wp-sitemap.xml) enabled.', 'helix' ) ), 'minutes', 'medium' ),
			'sitemap_empty'           => array( __( 'Sitemap lists no pages on this site', 'helix' ), 'medium', 'site', __( 'A sitemap answered but contained no URLs on this domain.', 'helix' ), array( __( 'Check the sitemap settings and which post types it includes.', 'helix' ) ), 'minutes', 'medium' ),
			// Response.
			'http_4xx'                => array( __( 'Page returns a client error (4xx)', 'helix' ), 'high', 'page', __( 'A URL from your sitemap or content does not load. Visitors and crawlers hit a dead end.', 'helix' ), array( __( 'Restore the page, or redirect the URL to its replacement with a 301.', 'helix' ), __( 'Remove it from the sitemap if it is gone for good.', 'helix' ) ), 'minutes', 'high' ),
			'http_5xx'                => array( __( 'Page returns a server error (5xx)', 'helix' ), 'critical', 'page', __( 'The server failed while building this page. Crawlers will retry and then drop it.', 'helix' ), array( __( 'Open the page while logged out and check the PHP error log in Helix.', 'helix' ) ), 'hour', 'high' ),
			'http_blocked'            => array( __( 'Page refused the check (401/403)', 'helix' ), 'medium', 'page', __( 'The page answered 401 or 403 to the loopback request. On managed hosts this is often bot protection rather than a real problem; confirm in a private browser window.', 'helix' ), array( __( 'Open the URL in a private window. If it loads, the host protection blocked the check and nothing is wrong.', 'helix' ) ), 'minutes', 'low' ),
			'fetch_failed'            => array( __( 'Page could not be fetched', 'helix' ), 'medium', 'page', __( 'The request timed out or the connection failed.', 'helix' ), array( __( 'Open the page in a browser; if it is slow, see Performance.', 'helix' ) ), 'minutes', 'medium' ),
			'redirect_chain'          => array( __( 'Redirect chain', 'helix' ), 'low', 'page', __( 'The URL goes through more than one redirect before the final page. Each hop costs time and some ranking signal.', 'helix' ), array( __( 'Point the first redirect straight at the final URL.', 'helix' ), __( 'Update internal links to the final URL.', 'helix' ) ), 'minutes', 'low' ),
			'redirect_loop'           => array( __( 'Redirect loop', 'helix' ), 'high', 'page', __( 'The URL redirects back to itself. Browsers show an error.', 'helix' ), array( __( 'Check redirect plugin rules and the Site Address settings.', 'helix' ) ), 'minutes', 'high' ),
			'sitemap_redirect'        => array( __( 'Sitemap lists a redirecting URL', 'helix' ), 'low', 'page', __( 'Sitemaps should list final URLs only.', 'helix' ), array( __( 'Usually fixed by regenerating the sitemap or updating the permalink.', 'helix' ) ), 'minutes', 'low' ),
			'slow_ttfb'               => array( __( 'Slow server response', 'helix' ), 'medium', 'page', __( 'Time to first byte was over 800 ms on the loopback request (estimated; real visitors may see cached responses).', 'helix' ), array( __( 'Enable page caching, and see Performance for slow plugins and queries.', 'helix' ) ), 'hour', 'medium' ),
			// Title / description.
			'title_missing'           => array( __( 'Missing page title', 'helix' ), 'high', 'page', __( 'The page has no <title>. Search results will show something generic.', 'helix' ), array( $p, __( 'Make sure the theme declares title-tag support.', 'helix' ) ), 'minutes', 'high' ),
			'title_short'             => array( __( 'Page title is very short', 'helix' ), 'low', 'page', __( 'Titles under 20 characters rarely describe the page well.', 'helix' ), array( $p ), 'minutes', 'low' ),
			'title_long'              => array( __( 'Page title is long', 'helix' ), 'low', 'page', __( 'Titles over about 60 characters are usually cut off in results.', 'helix' ), array( $p ), 'minutes', 'low' ),
			'title_duplicate'         => array( __( 'Duplicate page title', 'helix' ), 'medium', 'page', __( 'Several indexable pages share the same title, so search engines struggle to tell them apart.', 'helix' ), array( $p, __( 'Give each page a title that names what is unique about it.', 'helix' ) ), 'minutes', 'medium' ),
			'desc_missing'            => array( __( 'Missing meta description', 'helix' ), 'low', 'page', __( 'Without one, search engines pick a snippet from the page text.', 'helix' ), array( $p, $none ), 'minutes', 'low' ),
			'desc_short'              => array( __( 'Meta description is short', 'helix' ), 'low', 'page', __( 'Under 70 characters leaves room unused in the result snippet.', 'helix' ), array( $p ), 'minutes', 'low' ),
			'desc_long'               => array( __( 'Meta description is long', 'helix' ), 'low', 'page', __( 'Over about 160 characters is usually truncated.', 'helix' ), array( $p ), 'minutes', 'low' ),
			'desc_duplicate'          => array( __( 'Duplicate meta description', 'helix' ), 'low', 'page', __( 'Several pages share the same description, often a site-wide default.', 'helix' ), array( $p ), 'minutes', 'low' ),
			// Structure.
			'h1_missing'              => array( __( 'No H1 heading', 'helix' ), 'medium', 'page', __( 'The page has no top-level heading describing its topic.', 'helix' ), array( __( 'Make the page title an H1 in the template or the first heading block.', 'helix' ) ), 'minutes', 'medium' ),
			'h1_multiple'             => array( __( 'Several H1 headings', 'helix' ), 'low', 'page', __( 'More than one H1 blurs the page topic. Page builders often add extra H1s for styling.', 'helix' ), array( __( 'Keep one H1 and change the others to H2 with the same style.', 'helix' ) ), 'minutes', 'low' ),
			'canonical_missing'       => array( __( 'No canonical link', 'helix' ), 'low', 'page', __( 'A canonical tells search engines which URL is the main version of the page.', 'helix' ), array( __( 'WordPress adds one on single posts and pages; SEO plugins add it everywhere.', 'helix' ) ), 'minutes', 'low' ),
			'canonical_elsewhere'     => array( __( 'Sitemap URL is canonicalised to another URL', 'helix' ), 'medium', 'page', __( 'The sitemap lists this URL, but the page says another URL is the main version. Sitemaps should list canonical URLs only.', 'helix' ), array( __( 'Fix the canonical, or remove the URL from the sitemap.', 'helix' ) ), 'minutes', 'medium' ),
			'noindex_in_sitemap'      => array( __( 'Noindex page listed in the sitemap', 'helix' ), 'high', 'page', __( 'The page asks not to be indexed, yet the sitemap asks crawlers to index it. One of the two is wrong.', 'helix' ), array( __( 'If the page should rank, remove noindex. If not, exclude it from the sitemap.', 'helix' ) ), 'minutes', 'high' ),
			'thin_content'            => array( __( 'Possibly thin content', 'helix' ), 'low', 'page', __( 'Fewer than 150 words in the main content area. Some pages (contact, galleries) are fine short; this is a prompt to check, not a rule.', 'helix' ), array( __( 'Add useful text, or set short utility pages to noindex.', 'helix' ) ), 'hour', 'low' ),
			'img_alt_missing'         => array( __( 'Images without alt attribute', 'helix' ), 'low', 'page', __( 'Images with no alt attribute give search engines and screen readers nothing to go on.', 'helix' ), array( __( 'Add alt text in the Media Library; use an empty alt for purely decorative images.', 'helix' ) ), 'minutes', 'medium' ),
			// Social / structured data / i18n.
			'og_missing'              => array( __( 'Open Graph tags missing', 'helix' ), 'low', 'page', __( 'No og:title or og:image, so shared links on social networks show a poor preview.', 'helix' ), array( __( 'Enable social tags in your SEO plugin (Jetpack adds them when Publicize or sharing is on).', 'helix' ) ), 'minutes', 'low' ),
			'twitter_missing'         => array( __( 'Twitter/X card tag missing', 'helix' ), 'info', 'page', __( 'No twitter:card tag. X falls back to Open Graph tags, so this matters little when those exist.', 'helix' ), array( __( 'Enable the X/Twitter card option in your SEO plugin.', 'helix' ) ), 'minutes', 'low' ),
			'jsonld_invalid'          => array( __( 'Invalid structured data (JSON-LD)', 'helix' ), 'medium', 'page', __( 'A JSON-LD block does not parse or has no @context, so search engines ignore it.', 'helix' ), array( __( 'Check the block in the Rich Results Test and fix the plugin or custom code that prints it.', 'helix' ) ), 'hour', 'medium' ),
			'mixed_content'           => array( __( 'Mixed content on an HTTPS page', 'helix' ), 'medium', 'page', __( 'The page loads images, scripts or styles over http://. Browsers block or warn about them.', 'helix' ), array( __( 'Update the URLs to https:// in the content or theme settings.', 'helix' ) ), 'hour', 'medium' ),
			'hreflang_invalid'        => array( __( 'Invalid hreflang code', 'helix' ), 'medium', 'page', __( 'An hreflang value is not a valid language or language-region code.', 'helix' ), array( __( 'Use codes like "en", "fr" or "fr-ca", plus "x-default".', 'helix' ) ), 'minutes', 'medium' ),
			'hreflang_no_self'        => array( __( 'hreflang set has no self-reference', 'helix' ), 'low', 'page', __( 'A page with hreflang alternates should also list itself.', 'helix' ), array( __( 'Check your translation plugin settings.', 'helix' ) ), 'minutes', 'low' ),
			'hreflang_not_reciprocal' => array( __( 'hreflang alternates do not link back', 'helix' ), 'medium', 'page', __( 'This page points to a translation that does not point back. Search engines ignore one-way hreflang links.', 'helix' ), array( __( 'Make sure each translation lists all the others.', 'helix' ) ), 'minutes', 'medium' ),
			'parse_failed'            => array( __( 'Page HTML could not be parsed', 'helix' ), 'low', 'page', __( 'The response could not be read as HTML.', 'helix' ), array( __( 'Open the page source and check it starts with valid HTML.', 'helix' ) ), 'minutes', 'low' ),
		);
		return self::$rules;
	}

	/**
	 * One rule (array) or null.
	 *
	 * @param string $code Code.
	 * @return array|null
	 */
	public static function get( $code ) {
		$all = self::all();
		if ( ! isset( $all[ $code ] ) ) {
			return null;
		}
		$r = $all[ $code ];
		return array(
			'code'     => $code,
			'title'    => $r[0],
			'severity' => $r[1],
			'scope'    => $r[2],
			'summary'  => $r[3],
			'steps'    => $r[4],
			'effort'   => $r[5],
			'impact'   => $r[6],
			'kb'       => self::kb( $code ),
		);
	}

	/**
	 * Knowledge code.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function kb( $code ) {
		return 'audits.seo.' . $code;
	}

	/**
	 * Plugin-specific hint for editing titles/descriptions.
	 *
	 * @param string $plugin Plugin slug.
	 * @return string
	 */
	public static function plugin_hint( $plugin ) {
		switch ( $plugin ) {
			case 'yoast':
				return __( 'Yoast SEO: edit the SEO title and meta description in the Yoast panel below the editor; site-wide templates are in Yoast SEO > Settings > Content types.', 'helix' );
			case 'rankmath':
				return __( 'Rank Math: open the Rank Math sidebar in the editor > Edit snippet; defaults are in Rank Math > Titles & Meta.', 'helix' );
			case 'aioseo':
				return __( 'All in One SEO: use the AIOSEO Settings box below the editor; defaults are in All in One SEO > Search Appearance.', 'helix' );
			case 'seopress':
				return __( 'SEOPress: use the SEO metabox in the editor; defaults are in SEO > Titles & Metas.', 'helix' );
			case 'tsf':
				return __( 'The SEO Framework: use the SEO Settings box in the editor.', 'helix' );
			case 'jetpack':
				return __( 'Jetpack SEO: set a custom meta description in the editor sidebar (Jetpack > SEO); title formats are in Jetpack > Traffic.', 'helix' );
		}
		return __( 'WordPress prints a basic title from the page name. To edit titles and descriptions per page, an SEO plugin (or Jetpack SEO on WordPress.com) is the usual route.', 'helix' );
	}
}
