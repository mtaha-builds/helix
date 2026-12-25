<?php
/**
 * SEO crawl: discovery (robots.txt, sitemaps), page fetches and site-level checks.
 *
 * @package Helix
 */

namespace Helix\Features\Audits;

defined( 'ABSPATH' ) || exit;

/**
 * Resumable crawl driven by step() calls (REST from the admin UI, or a background job).
 */
final class SeoCrawler {

	/**
	 * Hard cap on crawled URLs.
	 */
	const MAX_URLS = 200;

	/**
	 * Max child sitemaps read from an index.
	 */
	const MAX_SITEMAPS = 15;

	/**
	 * Max redirect hops followed by hand.
	 */
	const MAX_HOPS = 5;

	/**
	 * Start a crawl (or return the active one).
	 *
	 * @param int $limit URL cap (1..200).
	 * @return array Run.
	 */
	public static function start( $limit = self::MAX_URLS ) {
		$active = Repository::active_run( 'seo' );
		if ( $active ) {
			return $active;
		}
		$id = Repository::create_run( 'seo', array(), 'discovering' );
		Repository::update_run(
			$id,
			array(
				'summary' => array(
					'limit' => max( 1, min( self::MAX_URLS, (int) $limit ) ),
				),
			)
		);
		return Repository::run( $id );
	}

	/**
	 * Advance a crawl within a time budget.
	 *
	 * @param int   $run_id Run id.
	 * @param float $budget Seconds.
	 * @return array|null Run after the step.
	 */
	public static function step( $run_id, $budget = 12.0 ) {
		$run = Repository::run( $run_id );
		if ( ! $run || 'seo' !== $run['kind'] ) {
			return null;
		}
		if ( ! in_array( $run['status'], array( 'discovering', 'running' ), true ) ) {
			return $run;
		}
		$lock = 'helix_audits_seo_lock_' . $run_id;
		if ( get_transient( $lock ) ) {
			return $run;
		}
		set_transient( $lock, 1, 60 );
		$start = microtime( true );

		if ( 'discovering' === $run['status'] ) {
			$disc               = self::discover( isset( $run['summary']['limit'] ) ? (int) $run['summary']['limit'] : self::MAX_URLS );
			$summary            = $run['summary'];
			$summary['site']    = $disc['site'];
			$summary['source']  = $disc['source'];
			$summary['sitemap'] = $disc['sitemap_urls'];
			Repository::update_run(
				$run_id,
				array(
					'status'  => 'running',
					'queue'   => $disc['urls'],
					'total'   => count( $disc['urls'] ),
					'summary' => $summary,
				)
			);
			$run = Repository::run( $run_id );
		}

		$sitemap_set = array();
		foreach ( isset( $run['summary']['sitemap'] ) ? (array) $run['summary']['sitemap'] : array() as $u ) {
			$sitemap_set[ SeoAnalyzer::norm( $u ) ] = true;
		}

		$queue = $run['queue'];
		$done  = (int) $run['done'];
		while ( $done < count( $queue ) && ( microtime( true ) - $start ) < $budget ) {
			$url = (string) $queue[ $done ];
			if ( ! Repository::has_page( 'seo', $run_id, $url ) ) {
				self::crawl_one( $run_id, $url, isset( $sitemap_set[ SeoAnalyzer::norm( $url ) ] ) );
			}
			Repository::bump_done( $run_id );
			++$done;
			if ( Fetcher::is_wpcom() ) {
				// Be gentle with the managed host: at most ~4 uncached page builds per second.
				usleep( 250000 );
			}
		}

		if ( $done >= count( $queue ) ) {
			self::finalize( $run_id );
		}
		delete_transient( $lock );
		return Repository::run( $run_id );
	}

	/**
	 * Cancel.
	 *
	 * @param int $run_id Run id.
	 * @return void
	 */
	public static function cancel( $run_id ) {
		$run = Repository::run( $run_id );
		if ( $run && in_array( $run['status'], array( 'discovering', 'running' ), true ) ) {
			Repository::update_run(
				$run_id,
				array(
					'status'      => 'cancelled',
					'finished_at' => Repository::now(),
				)
			);
		}
	}

	/* ------------------------------------------------------------ discovery */

	/**
	 * Detect an SEO plugin.
	 *
	 * @return array { slug, name }
	 */
	public static function seo_plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return array(
				'slug' => 'yoast',
				'name' => 'Yoast SEO',
			);
		}
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( '\RankMath' ) ) {
			return array(
				'slug' => 'rankmath',
				'name' => 'Rank Math',
			);
		}
		if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
			return array(
				'slug' => 'aioseo',
				'name' => 'All in One SEO',
			);
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return array(
				'slug' => 'seopress',
				'name' => 'SEOPress',
			);
		}
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
			return array(
				'slug' => 'tsf',
				'name' => 'The SEO Framework',
			);
		}
		if ( class_exists( '\Jetpack' ) && method_exists( '\Jetpack', 'is_module_active' ) && \Jetpack::is_module_active( 'seo-tools' ) ) {
			return array(
				'slug' => 'jetpack',
				'name' => 'Jetpack SEO',
			);
		}
		return array(
			'slug' => 'none',
			'name' => '',
		);
	}

	/**
	 * Sitemap candidates in priority order.
	 *
	 * @param string[] $from_robots Sitemap URLs listed in robots.txt.
	 * @return string[]
	 */
	private static function sitemap_candidates( array $from_robots ) {
		$plugin = self::seo_plugin();
		$list   = $from_robots;
		switch ( $plugin['slug'] ) {
			case 'yoast':
			case 'rankmath':
				$list[] = home_url( '/sitemap_index.xml' );
				break;
			case 'seopress':
				$list[] = home_url( '/sitemaps.xml' );
				break;
			case 'aioseo':
			case 'tsf':
				$list[] = home_url( '/sitemap.xml' );
				break;
		}
		if ( class_exists( '\Jetpack' ) && method_exists( '\Jetpack', 'is_module_active' ) && \Jetpack::is_module_active( 'sitemaps' ) ) {
			$list[] = home_url( '/sitemap.xml' );
		}
		$list[] = home_url( '/wp-sitemap.xml' );
		$list[] = home_url( '/sitemap_index.xml' );
		$list[] = home_url( '/sitemap.xml' );
		$out    = array();
		foreach ( $list as $u ) {
			if ( self::same_host( $u ) ) {
				$out[ $u ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Discover URLs + run site-level checks.
	 *
	 * @param int $limit URL cap.
	 * @return array { urls, sitemap_urls, source, site }
	 */
	public static function discover( $limit ) {
		// Keep discovery inside one short request (managed hosts cut long PHP requests).
		$deadline = microtime( true ) + 15.0;
		$site = array(
			'plugin'      => self::seo_plugin(),
			'issues'      => array(),
			'robots'      => array(
				'status'       => 0,
				'disallow_all' => false,
				'sitemaps'     => array(),
			),
			'sitemap'     => array(
				'url'    => '',
				'status' => 0,
				'count'  => 0,
			),
			'blog_public' => (int) get_option( 'blog_public', 1 ),
			'wpcom'       => Fetcher::is_wpcom(),
			'subdir'      => false,
		);

		if ( 0 === $site['blog_public'] ) {
			$site['issues'][] = 'search_discouraged';
		}

		// robots.txt.
		$hp     = wp_parse_url( home_url( '/' ) );
		$origin = ( isset( $hp['scheme'] ) ? $hp['scheme'] : 'http' ) . '://' . $hp['host'] . ( isset( $hp['port'] ) ? ':' . $hp['port'] : '' );
		$subdir = isset( $hp['path'] ) && '/' !== rtrim( $hp['path'], '/' ) . '/';
		// robots.txt only counts at the host root.
		$site['subdir']           = $subdir;
		$robots                   = Fetcher::get( $origin . '/robots.txt' );
		$site['robots']['status'] = (int) $robots['code'];
		if ( 200 === (int) $robots['code'] ) {
			$parsed                         = self::parse_robots( (string) $robots['body'] );
			$site['robots']['disallow_all'] = $parsed['disallow_all'];
			$site['robots']['sitemaps']     = $parsed['sitemaps'];
			if ( $parsed['disallow_all'] ) {
				$site['issues'][] = 'robots_disallow_all';
			}
			if ( ! $parsed['sitemaps'] ) {
				$site['issues'][] = 'robots_no_sitemap';
			}
		} elseif ( 404 === (int) $robots['code'] && ! $subdir ) {
			$site['issues'][] = 'robots_missing';
		}

		// Sitemaps.
		$sitemap_urls = array();
		foreach ( self::sitemap_candidates( $site['robots']['sitemaps'] ) as $candidate ) {
			$res = Fetcher::get( $candidate, 5 );
			if ( 200 !== (int) $res['code'] || false === stripos( (string) $res['body'], '<loc' ) ) {
				continue;
			}
			$site['sitemap']['url']    = $candidate;
			$site['sitemap']['status'] = 200;
			$sitemap_urls              = self::read_sitemap( (string) $res['body'], $limit, $deadline );
			break;
		}
		$site['sitemap']['count'] = count( $sitemap_urls );
		if ( '' === $site['sitemap']['url'] ) {
			$site['issues'][] = 'sitemap_missing';
		} elseif ( ! $sitemap_urls ) {
			$site['issues'][] = 'sitemap_empty';
		}

		$urls   = array( home_url( '/' ) => true );
		$source = 'sitemap';
		foreach ( $sitemap_urls as $u ) {
			if ( count( $urls ) >= $limit ) {
				break;
			}
			$urls[ $u ] = true;
		}
		if ( ! $sitemap_urls ) {
			$source = 'content';
			foreach ( self::content_urls( $limit ) as $u ) {
				if ( count( $urls ) >= $limit ) {
					break;
				}
				$urls[ $u ] = true;
			}
		}

		return array(
			'urls'         => array_keys( $urls ),
			'sitemap_urls' => $sitemap_urls,
			'source'       => $source,
			'site'         => $site,
		);
	}

	/**
	 * Parse robots.txt for the "*" group.
	 *
	 * @param string $body Body.
	 * @return array
	 */
	public static function parse_robots( $body ) {
		$disallow_all = false;
		$sitemaps     = array();
		$in_star      = false;
		$prev_agent   = false;
		foreach ( preg_split( '/\r\n|\r|\n/', $body ) as $line ) {
			$line = trim( preg_replace( '/#.*$/', '', $line ) );
			if ( '' === $line || false === strpos( $line, ':' ) ) {
				continue;
			}
			list( $field, $value ) = array_map( 'trim', explode( ':', $line, 2 ) );
			$field                 = strtolower( $field );
			if ( 'user-agent' === $field ) {
				$in_star    = $prev_agent ? ( $in_star || '*' === $value ) : ( '*' === $value );
				$prev_agent = true;
				continue;
			}
			$prev_agent = false;
			if ( 'sitemap' === $field && preg_match( '#^https?://#i', $value ) ) {
				$sitemaps[] = esc_url_raw( $value );
			} elseif ( 'disallow' === $field && $in_star && '/' === $value ) {
				$disallow_all = true;
			}
		}
		return array(
			'disallow_all' => $disallow_all,
			'sitemaps'     => array_slice( array_values( array_unique( $sitemaps ) ), 0, 10 ),
		);
	}

	/**
	 * Read a sitemap or sitemap index (same-host URLs only).
	 *
	 * @param string $body  XML.
	 * @param int    $limit Cap.
	 * @return string[]
	 */
	public static function read_sitemap( $body, $limit, $deadline = 0.0 ) {
		$urls = array();
		if ( false !== stripos( $body, '<sitemapindex' ) ) {
			$children = array_slice( self::locs( $body ), 0, self::MAX_SITEMAPS );
			foreach ( $children as $child ) {
				if ( $deadline > 0 && microtime( true ) > $deadline ) {
					break;
				}
				if ( count( $urls ) >= $limit ) {
					break;
				}
				$res = Fetcher::get( $child, 5 );
				if ( 200 !== (int) $res['code'] ) {
					continue;
				}
				foreach ( self::locs( (string) $res['body'] ) as $u ) {
					$urls[ $u ] = true;
					if ( count( $urls ) >= $limit ) {
						break;
					}
				}
			}
		} else {
			foreach ( self::locs( $body ) as $u ) {
				$urls[ $u ] = true;
				if ( count( $urls ) >= $limit ) {
					break;
				}
			}
		}
		return array_keys( $urls );
	}

	/**
	 * <loc> values on this host.
	 *
	 * @param string $xml XML.
	 * @return string[]
	 */
	private static function locs( $xml ) {
		$out = array();
		if ( preg_match_all( '#<loc>\s*(?:<!\[CDATA\[)?\s*(.*?)\s*(?:\]\]>)?\s*</loc>#is', $xml, $m ) ) {
			foreach ( $m[1] as $u ) {
				$u = html_entity_decode( trim( $u ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
				if ( preg_match( '#^https?://#i', $u ) && self::same_host( $u ) ) {
					$out[] = esc_url_raw( $u );
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Fallback: recent public content permalinks.
	 *
	 * @param int $limit Cap.
	 * @return string[]
	 */
	private static function content_urls( $limit ) {
		$types   = get_post_types(
			array(
				'public'             => true,
				'publicly_queryable' => true,
			)
		);
		$types[] = 'page';
		unset( $types['attachment'] );
		$ids = get_posts(
			array(
				'post_type'        => array_values( array_unique( $types ) ),
				'post_status'      => 'publish',
				'posts_per_page'   => min( 200, $limit ),
				'orderby'          => 'modified',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'has_password'     => false,
				'suppress_filters' => true,
				'no_found_rows'    => true,
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$link = get_permalink( $id );
			if ( $link && self::same_host( $link ) ) {
				$out[] = $link;
			}
		}
		return $out;
	}

	/**
	 * Same host as home_url().
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function same_host( $url ) {
		$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$h    = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		$h    = preg_replace( '/^www\./', '', $h );
		$host = preg_replace( '/^www\./', '', $host );
		if ( '' === $h || $h !== $host ) {
			return false;
		}
		// Same host on another port is another service, never this site.
		$port      = (int) wp_parse_url( (string) $url, PHP_URL_PORT );
		$home_port = (int) wp_parse_url( home_url( '/' ), PHP_URL_PORT );
		return 0 === $port || $port === $home_port || ( 0 === $home_port && in_array( $port, array( 80, 443 ), true ) );
	}

	/* ------------------------------------------------------------ crawling */

	/**
	 * Fetch + analyse one URL.
	 *
	 * @param int    $run_id     Run id.
	 * @param string $url        URL.
	 * @param bool   $in_sitemap Listed in the sitemap.
	 * @return void
	 */
	private static function crawl_one( $run_id, $url, $in_sitemap ) {
		$current = $url;
		$seen    = array();
		$hops    = 0;
		$loop    = false;
		$res     = null;
		$chain   = array();
		while ( true ) {
			$seen[ SeoAnalyzer::norm( $current ) ] = true;
			$res                                   = Fetcher::get( $current, 6 );
			$code                                  = (int) $res['code'];
			if ( $code >= 300 && $code < 400 && ! empty( $res['headers']['location'] ) ) {
				$next    = SeoAnalyzer::absolute( (string) $res['headers']['location'], $current );
				$chain[] = array( $code, $next );
				++$hops;
				if ( isset( $seen[ SeoAnalyzer::norm( $next ) ] ) ) {
					$loop = true;
					break;
				}
				if ( $hops >= self::MAX_HOPS || ! self::same_host( $next ) ) {
					break;
				}
				$current = $next;
				continue;
			}
			break;
		}
		$res['hops'] = $hops;
		$res['loop'] = $loop;

		$record = SeoAnalyzer::analyze( $current, (string) $res['body'], $res );
		if ( Fetcher::is_wpcom() && in_array( 'http_blocked', $record['issues'], true ) ) {
			// Host protection answered the loopback, not the page: informational only.
			$record['data']['blocked_by_host'] = 1;
		}
		if ( $chain ) {
			$record['data']['chain'] = array_slice( $chain, 0, self::MAX_HOPS );
		}
		if ( $in_sitemap && $record['noindex'] ) {
			$record['issues'][] = 'noindex_in_sitemap';
		}
		if ( $in_sitemap && ! empty( $record['data']['canonical_other'] ) ) {
			$record['issues'][] = 'canonical_elsewhere';
		}
		if ( $in_sitemap && $hops > 0 ) {
			$record['issues'][] = 'sitemap_redirect';
		}
		$record['issues'] = array_values( array_unique( $record['issues'] ) );

		Repository::insert_page(
			'seo',
			array(
				'run_id'      => (int) $run_id,
				'url'         => esc_url_raw( $url ),
				'status_code' => (int) $record['status_code'],
				'ttfb_ms'     => (int) $record['ttfb_ms'],
				'title'       => self::cut( $record['title'], 255 ),
				'title_len'   => (int) $record['title_len'],
				'meta_desc'   => self::cut( $record['desc'], 500 ),
				'desc_len'    => (int) $record['desc_len'],
				'h1_count'    => (int) $record['h1_count'],
				'words'       => (int) $record['words'],
				'canonical'   => esc_url_raw( $record['canonical'] ),
				'noindex'     => (int) $record['noindex'],
				'in_sitemap'  => $in_sitemap ? 1 : 0,
				'img_total'   => (int) $record['img_total'],
				'img_no_alt'  => (int) $record['img_no_alt'],
				'redirects'   => min( 99, (int) $record['redirects'] ),
				'issue_count' => count( $record['issues'] ),
				'issues'      => $record['issues'],
				'data'        => $record['data'],
				'crawled_at'  => Repository::now(),
			)
		);
	}

	/**
	 * Cut a string.
	 *
	 * @param string $s   Text.
	 * @param int    $max Max chars.
	 * @return string
	 */
	private static function cut( $s, $max ) {
		$s = (string) $s;
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max, 'UTF-8' ) : substr( $s, 0, $max );
	}

	/* ------------------------------------------------------------ finalize */

	/**
	 * Cross-page checks + summary.
	 *
	 * @param int $run_id Run id.
	 * @return void
	 */
	public static function finalize( $run_id ) {
		$run   = Repository::run( $run_id );
		$pages = Repository::run_pages( 'seo', $run_id, 'id, url, status_code, title, meta_desc, noindex, issues, data' );

		$titles = array();
		$descs  = array();
		$langs  = array();
		foreach ( $pages as $p ) {
			if ( (int) $p['status_code'] < 200 || (int) $p['status_code'] >= 300 || (int) $p['noindex'] ) {
				continue;
			}
			if ( '' !== $p['title'] ) {
				$titles[ strtolower( $p['title'] ) ][] = (int) $p['id'];
			}
			if ( '' !== $p['meta_desc'] ) {
				$descs[ strtolower( $p['meta_desc'] ) ][] = (int) $p['id'];
			}
			$data = json_decode( (string) $p['data'], true );
			if ( ! empty( $data['hreflang'] ) && is_array( $data['hreflang'] ) ) {
				$langs[ SeoAnalyzer::norm( $p['url'] ) ] = array(
					'id'    => (int) $p['id'],
					'links' => $data['hreflang'],
				);
			}
		}

		$add = array();
		foreach ( $titles as $ids ) {
			if ( count( $ids ) > 1 ) {
				foreach ( $ids as $id ) {
					$add[ $id ][] = 'title_duplicate';
				}
			}
		}
		foreach ( $descs as $ids ) {
			if ( count( $ids ) > 1 ) {
				foreach ( $ids as $id ) {
					$add[ $id ][] = 'desc_duplicate';
				}
			}
		}
		// hreflang reciprocity: A -> B requires B -> A when B was crawled.
		foreach ( $langs as $norm => $entry ) {
			foreach ( $entry['links'] as $target ) {
				$tn = SeoAnalyzer::norm( $target );
				if ( $tn === $norm || ! isset( $langs[ $tn ] ) ) {
					continue;
				}
				$back = false;
				foreach ( $langs[ $tn ]['links'] as $b ) {
					if ( SeoAnalyzer::norm( $b ) === $norm ) {
						$back = true;
						break;
					}
				}
				if ( ! $back ) {
					$add[ $entry['id'] ][] = 'hreflang_not_reciprocal';
					break;
				}
			}
		}

		foreach ( $pages as $p ) {
			$id = (int) $p['id'];
			if ( empty( $add[ $id ] ) ) {
				continue;
			}
			$issues = json_decode( (string) $p['issues'], true );
			$issues = array_values( array_unique( array_merge( is_array( $issues ) ? $issues : array(), $add[ $id ] ) ) );
			Repository::update_page(
				'seo',
				$id,
				array(
					'issues'      => $issues,
					'issue_count' => count( $issues ),
				)
			);
		}

		// Summary.
		$pages    = Repository::run_pages( 'seo', $run_id, 'id, status_code, ttfb_ms, issues, img_total, img_no_alt' );
		$counts   = array();
		$totals   = array(
			'pages'       => count( $pages ),
			'with_issues' => 0,
			'issues'      => 0,
			'errors'      => 0,
			'avg_ttfb'    => 0,
			'img_total'   => 0,
			'img_no_alt'  => 0,
		);
		$ttfb_sum = 0;
		$ttfb_n   = 0;
		foreach ( $pages as $p ) {
			$issues = json_decode( (string) $p['issues'], true );
			$issues = is_array( $issues ) ? $issues : array();
			foreach ( $issues as $code ) {
				$counts[ $code ] = isset( $counts[ $code ] ) ? $counts[ $code ] + 1 : 1;
			}
			if ( $issues ) {
				++$totals['with_issues'];
			}
			$totals['issues'] += count( $issues );
			if ( (int) $p['status_code'] >= 400 || 0 === (int) $p['status_code'] ) {
				++$totals['errors'];
			}
			if ( (int) $p['status_code'] >= 200 && (int) $p['status_code'] < 300 ) {
				$ttfb_sum += (int) $p['ttfb_ms'];
				++$ttfb_n;
			}
			$totals['img_total']  += (int) $p['img_total'];
			$totals['img_no_alt'] += (int) $p['img_no_alt'];
		}
		$site_issues        = isset( $run['summary']['site']['issues'] ) ? (array) $run['summary']['site']['issues'] : array();
		$totals['issues']  += count( $site_issues );
		$totals['avg_ttfb'] = $ttfb_n ? (int) round( $ttfb_sum / $ttfb_n ) : 0;
		arsort( $counts );

		$summary           = $run['summary'];
		$summary['counts'] = $counts;
		$summary['totals'] = $totals;
		unset( $summary['sitemap'] );
		$summary['sitemap_listed'] = isset( $run['summary']['sitemap'] ) ? count( (array) $run['summary']['sitemap'] ) : 0;

		Repository::update_run(
			$run_id,
			array(
				'status'      => 'done',
				'finished_at' => Repository::now(),
				'queue'       => array(),
				'summary'     => $summary,
			)
		);
		Feature::emit( 'audits.seo.completed', $totals );
		Feature::notify( isset( $run['summary']['site'] ) ? (array) $run['summary']['site'] : array(), $counts );
	}
}
