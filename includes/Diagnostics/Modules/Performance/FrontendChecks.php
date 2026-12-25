<?php
/**
 * Front-end (loopback) checks of the Performance module.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Performance;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * The home page is fetched once per scan (unauthenticated loopback), analysed by
 * PageAnalyzer and the compact analysis kept in the scan state, so every front-end check
 * works from the same measurement without fetching the page again.
 */
trait FrontendChecks {

	/**
	 * Time to first byte thresholds (ms) on a real server: low, medium, high.
	 *
	 * @var int[]
	 */
	private static $ttfb_levels = array( 800, 1800, 4000 );

	/**
	 * Static assets sampled for cache headers.
	 *
	 * @var int
	 */
	private static $cache_sample_max = 15;

	/**
	 * Cache lifetime (s) below which a static asset is reported.
	 *
	 * @var int
	 */
	private static $min_asset_lifetime = 604800;

	/**
	 * Large asset thresholds (bytes): kind => [ low, medium ].
	 *
	 * @var array
	 */
	private static $large_limits = array(
		'script' => array( 307200, 1048576 ),
		'style'  => array( 204800, 716800 ),
		'image'  => array( 512000, 1048576 ),
		'font'   => array( 307200, 1048576 ),
	);

	/**
	 * Icon font families (render-blocking display is acceptable for these).
	 *
	 * @var string
	 */
	private static $icon_font_regex = '/icon|awesome|eicons|dashicons|glyph|genericons|fontello|material\s*symbols|elementskit|themify|ionicons|linearicons|simple-line|feather|swiper-icons|star|socicon|lineawesome|la-|fa-|bootstrap-icons/i';

	/**
	 * Known page cache plugins by folder.
	 *
	 * @return array folder => label.
	 */
	protected function cache_plugins() {
		return array(
			'wp-rocket'                => 'WP Rocket',
			'w3-total-cache'           => 'W3 Total Cache',
			'wp-super-cache'           => 'WP Super Cache',
			'litespeed-cache'          => 'LiteSpeed Cache',
			'wp-fastest-cache'         => 'WP Fastest Cache',
			'cache-enabler'            => 'Cache Enabler',
			'comet-cache'              => 'Comet Cache',
			'hummingbird-performance'  => 'Hummingbird',
			'sg-cachepress'            => 'SiteGround Speed Optimizer',
			'breeze'                   => 'Breeze',
			'nitropack'                => 'NitroPack',
			'swift-performance-lite'   => 'Swift Performance Lite',
			'swift-performance'        => 'Swift Performance',
			'wp-optimize'              => 'WP-Optimize',
			'powered-cache'            => 'Powered Cache',
			'borlabs-cache'            => 'Borlabs Cache',
			'flying-press'             => 'FlyingPress',
			'wp-cloudflare-page-cache' => 'Super Page Cache',
			'surge'                    => 'Surge',
			'jetpack-boost'            => 'Jetpack Boost',
			'varnish-http-purge'       => 'Proxy Cache Purge (Varnish)',
			'cloudflare'               => 'Cloudflare (APO)',
		);
	}

	/**
	 * The home page measurement of this scan (fetched once, then read from scan state).
	 *
	 * @param ScanContext $ctx Context.
	 * @return array
	 */
	protected function page( ScanContext $ctx ) {
		$page = $ctx->state( 'perf_home' );
		if ( is_array( $page ) && isset( $page['ok'] ) ) {
			return $page;
		}
		$page = $this->fetch_page( $ctx, home_url( '/' ), false );
		$ctx->set_state( 'perf_home', $page );
		return $page;
	}

	/**
	 * Accept-Encoding value this server's HTTP client can decode.
	 *
	 * @return string
	 */
	protected function accept_encoding() {
		$brotli = false;
		if ( function_exists( 'curl_version' ) && defined( 'CURL_VERSION_BROTLI' ) ) {
			$v      = curl_version();
			$brotli = is_array( $v ) && isset( $v['features'] ) && ( $v['features'] & CURL_VERSION_BROTLI );
		}
		return $brotli ? 'br, gzip, deflate' : 'gzip, deflate';
	}

	/**
	 * Fetch and analyse a page of this site.
	 *
	 * @param ScanContext $ctx      Context.
	 * @param string      $url      Full URL on this site.
	 * @param bool        $no_cache Bypass the per-scan HTTP cache.
	 * @return array
	 */
	protected function fetch_page( ScanContext $ctx, $url, $no_cache ) {
		$accept  = $this->accept_encoding();
		$res     = $ctx->http()->loopback_request(
			$url,
			array(
				'headers'  => array( 'Accept-Encoding' => $accept ),
				'timeout'  => 20,
				'no_cache' => (bool) $no_cache,
			)
		);
		$body    = isset( $res['body'] ) ? (string) $res['body'] : '';
		$code    = isset( $res['code'] ) ? (int) $res['code'] : 0;
		$headers = isset( $res['headers'] ) && is_array( $res['headers'] ) ? $res['headers'] : array();
		$is_html = false !== stripos( isset( $headers['content-type'] ) ? $headers['content-type'] : 'text/html', 'html' );
		$ok      = $code >= 200 && $code < 300 && '' !== $body && $is_html;

		$page = array(
			'ok'              => $ok,
			'code'            => $code,
			'error'           => isset( $res['error'] ) ? (string) $res['error'] : '',
			'url'             => $this->short_url( $url ),
			'ttfb_ms'         => isset( $res['ttfb_ms'] ) && null !== $res['ttfb_ms'] ? (float) $res['ttfb_ms'] : null,
			'time_ms'         => isset( $res['time_ms'] ) ? (float) $res['time_ms'] : 0.0,
			'html_bytes'      => strlen( $body ),
			'transfer_bytes'  => isset( $headers['content-length'] ) ? (int) $headers['content-length'] : null,
			'headers'         => $this->header_subset( $headers ),
			'accept_encoding' => $accept,
			'signatures'      => $ok ? $this->html_cache_signatures( $body ) : array(),
			'analysis'        => $ok ? PageAnalyzer::analyze( $body, $url ) : array(),
			'measured_at'     => gmdate( 'Y-m-d H:i:s' ),
		);
		unset( $body );
		return $page;
	}

	/**
	 * Response headers relevant to performance (never cookies).
	 *
	 * @param array $headers Lowercase headers.
	 * @return array
	 */
	protected function header_subset( array $headers ) {
		$keep = array( 'content-type', 'content-encoding', 'content-length', 'cache-control', 'expires', 'age', 'etag', 'last-modified', 'vary', 'server', 'date', 'pragma', 'x-powered-by', 'via', 'alt-svc', 'server-timing' );
		$out  = array();
		foreach ( $headers as $name => $value ) {
			$name = strtolower( (string) $name );
			if ( in_array( $name, array( 'set-cookie', 'cookie', 'authorization' ), true ) ) {
				continue;
			}
			if ( in_array( $name, $keep, true ) || preg_match( '/cache|varnish|cdn|litespeed|srcache|served|proxy|kinsta|wpe|sucuri|hcdn|nginx|fastcgi|cf-ray|x-ac$|x-qc|akamai|fastly/', $name ) ) {
				$out[ $name ] = substr( (string) $value, 0, 300 );
			}
		}
		return $out;
	}

	/**
	 * Page cache plugin footprints in the HTML.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	protected function html_cache_signatures( $html ) {
		$tail = substr( (string) $html, -4096 ) . substr( (string) $html, 0, 2048 );
		$map  = array(
			'WP Super Cache'    => '/<!--\s*(?:Dynamic page generated|Cached page generated|Super Cache enabled) by WP-Super-Cache/i',
			'W3 Total Cache'    => '/Performance optimized by W3 Total Cache/i',
			'WP Rocket'         => '/This website is like a Rocket/i',
			'LiteSpeed Cache'   => '/<!--\s*Page (?:generated|optimized|cached) by LiteSpeed Cache/i',
			'WP Fastest Cache'  => '/<!--\s*WP Fastest Cache file was created/i',
			'Cache Enabler'     => '/<!--\s*Cache Enabler by KeyCDN/i',
			'Comet Cache'       => '/Comet Cache is Fully Functional/i',
			'Hummingbird'       => '/<!--\s*Hummingbird cache file/i',
			'Breeze'            => '/<!--\s*Cache served by breeze CACHE/i',
			'Swift Performance' => '/Cached with Swift Performance/i',
			'WP-Optimize'       => '/<!--\s*Cached by WP-Optimize/i',
		);
		$out  = array();
		foreach ( $map as $label => $regex ) {
			if ( preg_match( $regex, $tail ) ) {
				$out[] = $label;
			}
		}
		return $out;
	}

	/**
	 * Result for a front-end check when the home page could not be analysed.
	 *
	 * @param CheckResult $r    Result.
	 * @param array       $page Page measurement.
	 * @return CheckResult
	 */
	protected function frontend_unavailable( CheckResult $r, array $page ) {
		$why = '' !== $page['error'] ? $page['error'] : sprintf( /* translators: %d: HTTP status */ __( 'HTTP %d', 'helix' ), (int) $page['code'] );
		return $r->status( 'skip' )
			->data(
				array(
					'url'  => $page['url'],
					'code' => (int) $page['code'],
				)
			)
			/* translators: %s: reason */
			->message( sprintf( __( 'The home page could not be fetched and analysed (%s).', 'helix' ), $why ) )
			->limitation( __( 'This check needs a loopback request from the server to its own home page, which failed or did not return HTML. Loopback problems are reported by the REST API & integrations category.', 'helix' ) );
	}

	/**
	 * Home page response time and size.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_frontend_response( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$page = $this->page( $ctx );
		$code = (int) $page['code'];

		if ( ! $page['ok'] && $code >= 500 ) {
			// 503 is also what maintenance mode sends, so it is reported one level lower.
			$esev = 503 === $code ? 'medium' : 'high';
			return $r->status( 'high' === $esev ? 'fail' : 'warn' )
				->data( array( 'page' => $this->page_summary( $page ) ) )
				->finding(
					$this->finding( $check, $esev, __( 'The home page returns a server error', 'helix' ) )
						->type( 'BUG' )
						->confidence( 'likely' )
						/* translators: %d: HTTP status */
						->description( sprintf( __( 'A loopback request for the home page returned HTTP %d. Visitors may see an error page; check the Errors & logs category for the cause.', 'helix' ), $code ) . ( 503 === $code ? ' ' . __( 'HTTP 503 is also sent while maintenance mode is active.', 'helix' ) : '' ) )
						->evidence(
							array(
								'url'  => $page['url'],
								'code' => $code,
							)
						)
						->source( 'other' )
						->fingerprint_parts( $this->fp( array( 'frontend', 'server_error' ) ) )
						->recommendation(
							array(
								'what'               => __( 'The home page responds with a 5xx status.', 'helix' ),
								'why'                => __( 'Server errors hide the site from visitors and search engines.', 'helix' ),
								'impact'             => __( 'All visitors of the home page.', 'helix' ),
								'how'                => __( 'Open the home page logged out, read the PHP error log (Errors & logs) and fix or disable the failing component.', 'helix' ),
								/* translators: %d: HTTP status */
								'current'            => sprintf( __( 'HTTP %d', 'helix' ), $code ),
								'suggested'          => 'HTTP 200',
								'where'              => __( 'PHP error log, active theme and plugins', 'helix' ),
								'hosting_access'     => false,
								'developer_required' => true,
								'priority'           => $esev,
							)
						)
				)
				/* translators: %d: HTTP status */
				->message( sprintf( __( 'The home page returned HTTP %d.', 'helix' ), $code ) );
		}
		if ( ! $page['ok'] ) {
			return $this->frontend_unavailable( $r, $page );
		}

		$ttfb    = null !== $page['ttfb_ms'] ? (float) $page['ttfb_ms'] : (float) $page['time_ms'];
		$total   = (float) $page['time_ms'];
		$html    = (int) $page['html_bytes'];
		$samples = array( $ttfb );
		// A slow first response may be a cold cache or a load spike: confirm with one more sample.
		if ( $ttfb >= self::$ttfb_levels[0] && $total < 3000 && $ctx->time_left() > 1.5 ) {
			$again = $ctx->http()->loopback_request(
				'/',
				array(
					'no_cache' => true,
					'timeout'  => 10,
				)
			);
			if ( ! empty( $again['ok'] ) ) {
				$second    = null !== $again['ttfb_ms'] ? (float) $again['ttfb_ms'] : (float) $again['time_ms'];
				$samples[] = $second;
				if ( $second < $ttfb ) {
					$ttfb  = $second;
					$total = (float) $again['time_ms'];
				}
			}
		}
		$r->data(
			array(
				'page'         => $this->page_summary( $page ),
				'ttfb_samples' => $samples,
				'ttfb_used_ms' => $ttfb,
			)
		);
		if ( count( $samples ) > 1 ) {
			$r->limitation( __( 'The faster of two responses is used for the time to first byte.', 'helix' ) );
		}
		if ( null === $page['ttfb_ms'] ) {
			$r->limitation( __( 'Time to first byte is not available from this HTTP transport, so the total response time is used.', 'helix' ) );
		}
		$r->limitation( __( 'One unauthenticated request from the server to itself: no network latency, no browser rendering, no CDN in between.', 'helix' ) );

		$sev = '';
		foreach ( array( 'high', 'medium', 'low' ) as $i => $level ) {
			if ( $ttfb >= self::$ttfb_levels[ 2 - $i ] ) {
				$sev = $level;
				break;
			}
		}
		if ( '' !== $sev ) {
			$r->finding(
				$this->finding( $check, $this->host_sev( $sev ), __( 'Slow server response time for the home page', 'helix' ) )
					->type( 'PRF' )
					->confidence( $this->host_conf( 'likely' ) )
					/* translators: 1: TTFB, 2: total time */
					->description( sprintf( __( 'The server needed %1$s before sending the first byte of the home page (complete response %2$s). Pages that start in under about 0.8 s feel responsive; everything the browser does waits for this.', 'helix' ), $this->ms( $ttfb ), $this->ms( $total ) ) . $this->local_note() )
					->evidence(
						array(
							'url'      => $page['url'],
							'ttfb_ms'  => $ttfb,
							'total_ms' => $total,
						)
					)
					->source( 'server' )
					->fingerprint_parts( $this->fp( array( 'frontend', 'ttfb' ) ) )
					->recommendation(
						array(
							'what'               => __( 'High time to first byte (TTFB).', 'helix' ),
							'why'                => __( 'Slow page generation delays every visitor and search engine crawler, and limits how many visitors the server can handle at once.', 'helix' ),
							'impact'             => __( 'All uncached page views.', 'helix' ),
							'how'                => __( 'Enable a page cache, add a persistent object cache, and look for slow plugins or theme code (a profiler such as Query Monitor helps); check PHP version and hosting resources.', 'helix' ),
							'current'            => $this->ms( $ttfb ),
							'suggested'          => $this->ms( self::$ttfb_levels[0] ),
							'where'              => __( 'Hosting, caching plugins, theme and plugins', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => $sev,
						)
					)
			);
		}
		if ( $html >= 512000 ) {
			$hsev = $html >= 1048576 ? 'medium' : 'low';
			$r->finding(
				$this->finding( $check, $hsev, __( 'The home page HTML is very large', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'confirmed' )
					/* translators: %s: size */
					->description( sprintf( __( 'The HTML document alone is %s before compression. Large documents take longer to download and parse, and often contain inline data, repeated markup or hidden content.', 'helix' ), $this->size( $html ) ) )
					->evidence(
						array(
							'url'                 => $page['url'],
							'html_bytes'          => $html,
							'inline_script_bytes' => isset( $page['analysis']['inline_script_bytes'] ) ? (int) $page['analysis']['inline_script_bytes'] : 0,
							'inline_style_bytes'  => isset( $page['analysis']['inline_style_bytes'] ) ? (int) $page['analysis']['inline_style_bytes'] : 0,
						)
					)
					->source( 'theme', get_stylesheet() )
					->fingerprint_parts( $this->fp( array( 'frontend', 'html_size' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Heavy HTML document.', 'helix' ),
							'why'                => __( 'The browser cannot render anything until it has received and parsed the HTML.', 'helix' ),
							'impact'             => __( 'Mobile visitors and slow connections most.', 'helix' ),
							'how'                => __( 'Reduce inline scripts/styles and embedded data, paginate long lists and remove hidden duplicate content (for example separate mobile and desktop copies).', 'helix' ),
							'current'            => $this->size( $html ),
							'suggested'          => __( 'under 500 KB', 'helix' ),
							'where'              => __( 'Theme templates, page builder content, plugins adding inline data', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => $hsev,
						)
					)
			);
		}

		$this->status_from_findings( $r );
		/* translators: 1: TTFB, 2: total, 3: HTML size */
		return $r->message( sprintf( __( 'Time to first byte %1$s, complete response %2$s, HTML %3$s.', 'helix' ), $this->ms( $ttfb ), $this->ms( $total ), $this->size( $html ) ) );
	}

	/**
	 * Compact page summary for data.
	 *
	 * @param array $page Page measurement.
	 * @return array
	 */
	protected function page_summary( array $page ) {
		$a = isset( $page['analysis'] ) && is_array( $page['analysis'] ) ? $page['analysis'] : array();
		return array(
			'url'              => $page['url'],
			'code'             => (int) $page['code'],
			'ttfb_ms'          => $page['ttfb_ms'],
			'total_ms'         => $page['time_ms'],
			'html_bytes'       => (int) $page['html_bytes'],
			'transfer_bytes'   => $page['transfer_bytes'],
			'content_encoding' => isset( $page['headers']['content-encoding'] ) ? $page['headers']['content-encoding'] : '',
			'headers'          => $page['headers'],
			'scripts'          => isset( $a['scripts'] ) ? count( $a['scripts'] ) : 0,
			'styles'           => isset( $a['styles'] ) ? count( $a['styles'] ) : 0,
			'images'           => isset( $a['images'] ) ? count( $a['images'] ) : 0,
			'iframes'          => isset( $a['iframes'] ) ? count( $a['iframes'] ) : 0,
			'measured_at'      => $page['measured_at'],
		);
	}

	/**
	 * Page cache detection.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_page_cache( $check, ScanContext $ctx ) {
		$r        = $this->result( $check );
		$page     = $this->page( $ctx );
		$wp_cache = defined( 'WP_CACHE' ) && WP_CACHE;
		$dropin   = file_exists( WP_CONTENT_DIR . '/advanced-cache.php' );
		$dname    = '';
		if ( $dropin ) {
			if ( ! function_exists( 'get_dropins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$dropins = get_dropins();
			$dname   = isset( $dropins['advanced-cache.php']['Name'] ) ? wp_strip_all_tags( (string) $dropins['advanced-cache.php']['Name'] ) : '';
		}

		// Active cache plugins and host cache mu-plugins.
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$plugins = array();
		$known   = $this->cache_plugins();
		foreach ( $active as $file ) {
			$folder = strtok( (string) $file, '/' );
			if ( isset( $known[ $folder ] ) ) {
				$plugins[] = $known[ $folder ];
			}
		}
		$hosts = array();
		if ( function_exists( 'get_mu_plugins' ) ) {
			foreach ( array_keys( (array) get_mu_plugins() ) as $mu ) {
				if ( preg_match( '/kinsta|wpengine|endurance-page-cache|pantheon|sg-cachepress|pressable|flywheel|gd-system-plugin|wpcomsh|bluehost|cloudways|breeze/i', (string) $mu, $m ) ) {
					$hosts[] = (string) $mu;
				}
			}
		}

		$samples = array();
		if ( $page['ok'] ) {
			$samples[] = $page['headers'];
			if ( (float) $page['time_ms'] < 2000 && $ctx->time_left() > 2.0 ) {
				$again     = $ctx->http()->loopback_request(
					'/',
					array(
						'no_cache' => true,
						'timeout'  => 10,
					)
				);
				$samples[] = $this->header_subset( isset( $again['headers'] ) && is_array( $again['headers'] ) ? $again['headers'] : array() );
			} else {
				$r->limitation( __( 'Only one response was inspected because the home page is slow to generate; a cache that warms up on the first request may not show a hit.', 'helix' ) );
			}
		}

		$hit_headers = array();
		$cache_hdrs  = array();
		$cache_layer = array();
		foreach ( $samples as $headers ) {
			foreach ( $headers as $name => $value ) {
				$v = strtolower( (string) $value );
				if ( 'age' === $name && (int) $value > 0 ) {
					$hit_headers[ $name ] = $value;
				} elseif ( in_array( $name, array( 'x-cache', 'x-cache-status', 'cf-cache-status', 'x-litespeed-cache', 'x-wp-cache', 'x-proxy-cache', 'x-fastcgi-cache', 'x-nginx-cache', 'x-srcache-fetch-status', 'x-sucuri-cache', 'x-kinsta-cache', 'x-hcdn-cache-status', 'x-qc-cache', 'cdn-cache', 'x-cdn-cache-status', 'akamai-cache-status', 'x-vercel-cache', 'x-cache-hits', 'x-ac', 'x-rocket-nginx-serving-static' ), true ) ) {
					$cache_hdrs[ $name ] = $value;
					// MISS/EXPIRED/STALE show a cache that can store HTML; DYNAMIC/BYPASS do not.
					if ( preg_match( '/miss|expired|stale|updating|revalidated/', $v ) ) {
						$cache_layer[ $name ] = $value;
					}
					if ( false !== strpos( $v, 'hit' ) || ( 'x-cache-hits' === $name && (int) $value > 0 ) || ( 'x-ac' === $name && false !== strpos( $v, 'hit' ) ) || ( 'x-rocket-nginx-serving-static' === $name && 'yes' === $v ) ) {
						$hit_headers[ $name ] = $value;
					}
				} elseif ( 'x-varnish' === $name ) {
					$cache_hdrs[ $name ] = $value;
					if ( preg_match( '/^\s*\d+\s+\d+\s*$/', (string) $value ) ) {
						$hit_headers[ $name ] = $value;
					}
				} elseif ( 'x-cache-enabled' === $name ) {
					$cache_hdrs[ $name ] = $value;
					if ( 'true' === $v ) {
						$hit_headers[ $name ] = $value;
					}
				}
			}
		}
		$signatures = isset( $page['signatures'] ) ? (array) $page['signatures'] : array();
		$cc         = isset( $page['headers']['cache-control'] ) ? (string) $page['headers']['cache-control'] : '';
		$shared_max = (bool) preg_match( '/s-maxage\s*=\s*[1-9]/i', $cc );

		$verified   = ! empty( $hit_headers ) || ! empty( $signatures );
		$configured = ( $wp_cache && $dropin ) || ! empty( $plugins ) || ! empty( $hosts ) || $shared_max || ! empty( $cache_layer ) || isset( $cache_hdrs['x-varnish'] );

		$r->data(
			array(
				'wp_cache'            => $wp_cache,
				'advanced_cache'      => $dropin,
				'advanced_cache_name' => $dname,
				'cache_plugins'       => $plugins,
				'host_cache'          => $hosts,
				'cache_headers'       => $cache_hdrs,
				'hit_headers'         => $hit_headers,
				'html_signatures'     => $signatures,
				'html_cache_control'  => $cc,
				'responses_checked'   => count( $samples ),
				'detected'            => $verified ? 'verified' : ( $configured ? 'configured' : 'none' ),
			)
		);
		if ( ! $page['ok'] ) {
			$r->limitation( __( 'The home page could not be fetched, so cache response headers were not inspected; only the configuration was checked.', 'helix' ) );
		}
		$r->limitation( __( 'Helix requests the page with "Cache-Control: no-cache"; some caches bypass such requests, and server-level caches can be invisible to these checks.', 'helix' ) );

		if ( $verified ) {
			$how = array_merge( array_keys( $hit_headers ), $signatures );
			/* translators: %s: evidence list */
			return $r->status( 'pass' )->message( sprintf( __( 'A page cache served the home page (%s).', 'helix' ), implode( ', ', $how ) ) );
		}
		if ( $configured ) {
			$what = array_merge( $plugins, $hosts, $dropin ? array( 'advanced-cache.php' . ( '' !== $dname ? ' (' . $dname . ')' : '' ) ) : array(), array_keys( $cache_layer ), isset( $cache_hdrs['x-varnish'] ) ? array( 'x-varnish' ) : array(), $shared_max ? array( 'Cache-Control: s-maxage' ) : array() );
			/* translators: %s: list of signals */
			return $r->status( 'info' )->message( sprintf( __( 'A page cache appears to be configured (%s), but the inspected response did not show a cache hit.', 'helix' ), implode( ', ', array_unique( $what ) ) ) );
		}

		$ttfb = null !== $page['ttfb_ms'] ? (float) $page['ttfb_ms'] : (float) $page['time_ms'];
		$sev  = $page['ok'] && $ttfb >= 600 ? 'medium' : 'low';
		$r->finding(
			$this->finding( $check, $this->host_sev( $sev ), __( 'No page cache detected', 'helix' ) )
				->type( 'PRF' )
				->confidence( $this->host_conf( 'possible' ) )
				->description( __( 'No page cache plugin, advanced-cache.php drop-in, host cache or cache response header was found, so every visitor request appears to run WordPress and the database in full.', 'helix' ) . ( $page['ok'] ? ' ' . sprintf( /* translators: %s: time */ __( 'The home page took %s to start responding.', 'helix' ), $this->ms( $ttfb ) ) : '' ) . $this->local_note() )
				->evidence(
					array(
						'wp_cache'       => $wp_cache,
						'advanced_cache' => $dropin,
						'cache_plugins'  => array(),
						'ttfb_ms'        => $page['ok'] ? $ttfb : null,
					)
				)
				->source( 'config' )
				->fingerprint_parts( $this->fp( array( 'page_cache', 'none' ) ) )
				->recommendation(
					array(
						'what'               => __( 'Pages are generated on every request.', 'helix' ),
						'why'                => __( 'A page cache serves ready-made HTML to logged-out visitors in milliseconds and protects the server during traffic peaks.', 'helix' ),
						'impact'             => __( 'Response time and capacity for all logged-out visitors.', 'helix' ),
						'how'                => __( 'Use the host\'s built-in page cache if available, or install a cache plugin (for example WP Super Cache, LiteSpeed Cache on LiteSpeed servers, or WP Rocket), then exclude dynamic pages such as forms or carts if needed.', 'helix' ),
						'current'            => __( 'No page cache', 'helix' ),
						'suggested'          => __( 'Page cache for logged-out visitors', 'helix' ),
						'where'              => __( 'Hosting control panel or a cache plugin', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => $sev,
					)
				)
		);
		$this->status_from_findings( $r );
		return $r->message( __( 'No page cache was detected.', 'helix' ) );
	}

	/**
	 * Compression of HTML and a sample of local CSS/JS.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_compression( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$page = $this->page( $ctx );
		if ( ! $page['ok'] ) {
			return $this->frontend_unavailable( $r, $page );
		}
		$accept   = (string) $page['accept_encoding'];
		$html_enc = isset( $page['headers']['content-encoding'] ) ? strtolower( trim( (string) $page['headers']['content-encoding'] ) ) : '';

		// Sample up to 2 local stylesheets and 2 local scripts.
		$sample = array();
		$picked = array(
			'style'  => 0,
			'script' => 0,
		);
		foreach ( array(
			'styles'  => 'style',
			'scripts' => 'script',
		) as $list => $kind ) {
			foreach ( (array) $page['analysis'][ $list ] as $item ) {
				if ( $picked[ $kind ] >= 2 || ! PageAnalyzer::is_own_host( $item['host'] ) ) {
					continue;
				}
				$file = PageAnalyzer::local_file( $item['url'] );
				if ( '' === $file || filesize( $file ) < 2048 ) {
					continue;
				}
				$sample[] = array(
					'kind' => $kind,
					'url'  => $item['url'],
				);
				++$picked[ $kind ];
			}
		}
		$assets = array();
		foreach ( $sample as $item ) {
			if ( $ctx->time_left() < 0.5 && ! empty( $assets ) ) {
				$r->limitation( __( 'Not every sampled asset was requested within the time budget.', 'helix' ) );
				break;
			}
			$res      = $ctx->http()->loopback_request(
				$item['url'],
				array(
					'headers'  => array( 'Accept-Encoding' => $accept ),
					'timeout'  => 10,
					'no_cache' => true,
				)
			);
			$assets[] = array(
				'url'      => $this->short_url( $item['url'] ),
				'kind'     => $item['kind'],
				'code'     => isset( $res['code'] ) ? (int) $res['code'] : 0,
				'encoding' => isset( $res['headers']['content-encoding'] ) ? strtolower( (string) $res['headers']['content-encoding'] ) : '',
			);
		}
		$plain = array();
		foreach ( $assets as $a ) {
			if ( $a['code'] >= 200 && $a['code'] < 300 && ( '' === $a['encoding'] || 'identity' === $a['encoding'] ) ) {
				$plain[] = $a['url'];
			}
		}
		$html_plain = '' === $html_enc || 'identity' === $html_enc;

		$r->data(
			array(
				'accept_encoding' => $accept,
				'html_encoding'   => $html_enc,
				'html_bytes'      => (int) $page['html_bytes'],
				'transfer_bytes'  => $page['transfer_bytes'],
				'assets'          => $assets,
				'brotli_tested'   => false !== strpos( $accept, 'br' ),
			)
		);
		if ( false === strpos( $accept, 'br' ) ) {
			$r->limitation( __( 'This server\'s HTTP client cannot decode Brotli, so only gzip/deflate support was tested.', 'helix' ) );
		}

		if ( $html_plain || ! empty( $plain ) ) {
			$sev  = $html_plain ? 'medium' : 'low';
			$what = $html_plain ? __( 'The HTML of the home page', 'helix' ) : '';
			$r->finding(
				$this->finding( $check, $this->host_sev( $sev ), __( 'Text responses are sent without compression', 'helix' ) )
					->type( 'PRF' )
					->confidence( $this->host_conf( 'likely' ) )
					->description(
						sprintf(
							/* translators: 1: Accept-Encoding value, 2: list */
							__( 'The request announced "Accept-Encoding: %1$s", but these responses came back uncompressed: %2$s. gzip or Brotli usually shrinks HTML, CSS and JavaScript by 70–80%%.', 'helix' ),
							$accept,
							implode( ', ', array_filter( array_merge( array( $what ), $plain ) ) )
						) . $this->local_note()
					)
					->evidence(
						array(
							'html_encoding'       => '' === $html_enc ? 'none' : $html_enc,
							'html_bytes'          => (int) $page['html_bytes'],
							'uncompressed_assets' => $plain,
						)
					)
					->source( 'server' )
					->fingerprint_parts( $this->fp( array( 'compression', $html_plain ? 'html' : 'assets' ) ) )
					->recommendation(
						array(
							'what'               => __( 'No gzip/Brotli compression for text content.', 'helix' ),
							'why'                => __( 'Uncompressed HTML, CSS and JavaScript take several times longer to download, especially on mobile networks.', 'helix' ),
							'impact'             => __( 'Download time of every page and asset.', 'helix' ),
							'how'                => __( 'Enable mod_deflate/mod_brotli (Apache), gzip/brotli (Nginx) or compression at the CDN; many hosts have a switch in the control panel. Cache plugins can also add the server rules.', 'helix' ),
							'current'            => __( 'uncompressed', 'helix' ),
							'suggested'          => __( 'Content-Encoding: br or gzip', 'helix' ),
							'where'              => __( 'Web server configuration (.htaccess / nginx.conf) or CDN', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => $sev,
						)
					)
			);
		}
		$this->status_from_findings( $r );
		if ( $html_plain ) {
			return $r->message( __( 'The home page HTML is not compressed.', 'helix' ) );
		}
		/* translators: 1: encoding, 2: uncompressed asset count */
		return $r->message( sprintf( __( 'HTML is compressed with %1$s; %2$d sampled assets uncompressed.', 'helix' ), $html_enc, count( $plain ) ) );
	}

	/**
	 * Browser cache headers of HTML and a sample of local static assets (batched).
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_browser_cache( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$page = $this->page( $ctx );
		if ( ! $page['ok'] ) {
			return $this->frontend_unavailable( $r, $page );
		}

		$sample = $ctx->state( 'perf_bc_sample' );
		if ( ! is_array( $sample ) ) {
			$sample = $this->cache_sample( $page['analysis'] );
			$ctx->set_state( 'perf_bc_sample', $sample );
		}
		$done  = $ctx->state( 'perf_bc_done', array() );
		$done  = is_array( $done ) ? $done : array();
		$start = microtime( true );
		$pos   = $ctx->cursor( $check );
		$sample_count = count( $sample );
		while ( $pos < $sample_count ) {
			if ( $pos > 0 && ( microtime( true ) - $start > 2.0 || $ctx->time_left() < 0.4 ) ) {
				break;
			}
			$item = $sample[ $pos ];
			$res  = $ctx->http()->loopback_request(
				$item['url'],
				array(
					'method'   => 'HEAD',
					'timeout'  => 8,
					'no_cache' => true,
				)
			);
			if ( in_array( (int) $res['code'], array( 405, 501 ), true ) ) {
				$res = $ctx->http()->loopback_request(
					$item['url'],
					array(
						'timeout'  => 8,
						'no_cache' => true,
					)
				);
			}
			$headers  = isset( $res['headers'] ) && is_array( $res['headers'] ) ? $res['headers'] : array();
			$lifetime = $this->cache_lifetime( $headers );
			$done[]   = array(
				'url'           => $this->short_url( $item['url'] ),
				'kind'          => $item['kind'],
				'code'          => (int) $res['code'],
				'cache_control' => isset( $headers['cache-control'] ) ? substr( (string) $headers['cache-control'], 0, 200 ) : '',
				'expires'       => isset( $headers['expires'] ) ? (string) $headers['expires'] : '',
				'lifetime'      => $lifetime,
				'etag'          => isset( $headers['etag'] ) || isset( $headers['last-modified'] ),
			);
			++$pos;
		}
		if ( $pos < count( $sample ) ) {
			$ctx->set_cursor( $check, $pos );
			$ctx->set_state( 'perf_bc_done', $done );
			$ctx->again( $check );
			/* translators: 1: done, 2: total */
			return $r->status( 'info' )->message( sprintf( __( 'Checked %1$d of %2$d assets…', 'helix' ), $pos, count( $sample ) ) );
		}
		$ctx->set_state( 'perf_bc_done', null );
		$ctx->set_state( 'perf_bc_sample', null );

		$short = array();
		$ok    = 0;
		foreach ( $done as $d ) {
			if ( $d['code'] < 200 || $d['code'] >= 300 ) {
				continue;
			}
			++$ok;
			if ( null === $d['lifetime'] || $d['lifetime'] < self::$min_asset_lifetime ) {
				$short[] = $d['url'] . ' (' . ( null === $d['lifetime'] ? __( 'no cache header', 'helix' ) : $this->duration( (int) $d['lifetime'] ) ) . ')';
			}
		}
		$html_life = $this->cache_lifetime( $page['headers'] );
		$r->data(
			array(
				'html_cache_control' => isset( $page['headers']['cache-control'] ) ? $page['headers']['cache-control'] : '',
				'html_expires'       => isset( $page['headers']['expires'] ) ? $page['headers']['expires'] : '',
				'html_lifetime'      => $html_life,
				'assets'             => $done,
				'sampled'            => count( $done ),
				'short_lifetime'     => count( $short ),
				'min_lifetime'       => self::$min_asset_lifetime,
			)
		);
		/* translators: %d: number of assets */
		$r->limitation( sprintf( __( 'A sample of up to %d local static files was checked; files from other domains are controlled by their providers.', 'helix' ), self::$cache_sample_max ) );
		if ( 0 === $ok ) {
			return $r->status( 'skip' )->message( __( 'No local static asset could be requested to read its cache headers.', 'helix' ) );
		}

		if ( ! empty( $short ) ) {
			$share = count( $short ) / $ok;
			$sev   = $share >= 0.5 ? 'medium' : 'low';
			$r->finding(
				$this->finding( $check, $this->host_sev( $sev ), __( 'Static files have short or no browser cache lifetime', 'helix' ) )
					->type( 'PRF' )
					->confidence( $this->host_conf( 'likely' ) )
					/* translators: 1: count, 2: sampled, 3: minimum */
					->description( sprintf( __( '%1$d of %2$d sampled CSS, JavaScript, image or font files are not cacheable by browsers for at least %3$s, so returning visitors download them again.', 'helix' ), count( $short ), $ok, $this->duration( self::$min_asset_lifetime ) ) . $this->local_note() )
					->evidence( array( 'assets' => array_slice( $short, 0, 15 ) ) )
					->source( 'server' )
					->fingerprint_parts( $this->fp( array( 'browser_cache', 'static_short' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Missing or short Cache-Control/Expires headers on static files.', 'helix' ),
							'why'                => __( 'Long cache lifetimes let browsers reuse files across page views and visits; WordPress adds ?ver= to asset URLs, so long lifetimes are safe.', 'helix' ),
							'impact'             => __( 'Repeat visits and navigation between pages.', 'helix' ),
							'how'                => __( 'Add expiry rules for static file types (mod_expires on Apache, "expires" in Nginx, or the cache/CDN settings). Many cache plugins can write these rules.', 'helix' ),
							'current'            => $short[0],
							'suggested'          => 'Cache-Control: public, max-age=31536000',
							'where'              => __( 'Web server configuration (.htaccess / nginx.conf) or CDN', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => $sev,
						)
					)
			);
		}
		$this->status_from_findings( $r );
		/* translators: 1: good, 2: total */
		return $r->message( sprintf( __( '%1$d of %2$d sampled static files have a browser cache lifetime of 7 days or more.', 'helix' ), $ok - count( $short ), $ok ) );
	}

	/**
	 * Pick up to N local static assets for the cache header sample.
	 *
	 * @param array $a Analysis.
	 * @return array
	 */
	protected function cache_sample( array $a ) {
		$quota = array(
			'style'  => 5,
			'script' => 5,
			'image'  => 4,
			'font'   => 1,
		);
		$lists = array(
			'style'  => isset( $a['styles'] ) ? $a['styles'] : array(),
			'script' => isset( $a['scripts'] ) ? $a['scripts'] : array(),
			'image'  => isset( $a['images'] ) ? $a['images'] : array(),
			'font'   => array(),
		);
		foreach ( isset( $a['font_preloads'] ) ? (array) $a['font_preloads'] : array() as $url ) {
			$lists['font'][] = array(
				'url'  => $url,
				'host' => PageAnalyzer::host( $url ),
			);
		}
		$out  = array();
		$seen = array();
		foreach ( $lists as $kind => $items ) {
			$n = 0;
			foreach ( (array) $items as $item ) {
				if ( $n >= $quota[ $kind ] || count( $out ) >= self::$cache_sample_max ) {
					break;
				}
				$url = (string) $item['url'];
				if ( isset( $seen[ $url ] ) || ! PageAnalyzer::is_own_host( PageAnalyzer::host( $url ) ) || '' === PageAnalyzer::local_file( $url ) ) {
					continue;
				}
				$seen[ $url ] = true;
				$out[]        = array(
					'kind' => $kind,
					'url'  => $url,
				);
				++$n;
			}
		}
		return $out;
	}

	/**
	 * Counts of scripts, styles, images and embeds.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_page_assets( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$page = $this->page( $ctx );
		if ( ! $page['ok'] ) {
			return $this->frontend_unavailable( $r, $page );
		}
		$a = $page['analysis'];

		$count        = static function ( array $items, $key, $value = true ) {
			$n = 0;
			foreach ( $items as $item ) {
				if ( isset( $item[ $key ] ) && $value === $item[ $key ] ) {
					++$n;
				}
			}
			return $n;
		};
		$scripts      = (array) $a['scripts'];
		$styles       = (array) $a['styles'];
		$images       = (array) $a['images'];
		$iframes      = (array) $a['iframes'];
		$third_script = 0;
		foreach ( $scripts as $s ) {
			if ( ! PageAnalyzer::is_own_host( $s['host'] ) ) {
				++$third_script;
			}
		}
		$eager_iframes = array();
		foreach ( $iframes as $f ) {
			if ( empty( $f['lazy'] ) ) {
				$eager_iframes[] = $this->short_url( $f['url'] );
			}
		}
		$lazy_images = $count( $images, 'lazy' );

		$data = array(
			'scripts'             => count( $scripts ),
			'scripts_in_head'     => $count( $scripts, 'in_head' ),
			'scripts_async'       => $count( $scripts, 'async' ),
			'scripts_defer'       => $count( $scripts, 'defer' ),
			'scripts_module'      => $count( $scripts, 'module' ),
			'scripts_third_party' => $third_script,
			'inline_scripts'      => (int) $a['inline_scripts'],
			'inline_script_bytes' => (int) $a['inline_script_bytes'],
			'styles'              => count( $styles ),
			'inline_styles'       => (int) $a['inline_styles'],
			'inline_style_bytes'  => (int) $a['inline_style_bytes'],
			'images'              => count( $images ),
			'images_lazy'         => $lazy_images,
			'images_srcset'       => $count( $images, 'srcset' ),
			'iframes'             => count( $iframes ),
			'iframes_eager'       => count( $eager_iframes ),
			'media'               => (int) $a['media'],
			'requests_estimate'   => count( $scripts ) + count( $styles ) + count( $images ) + count( $iframes ) + count( (array) $a['font_preloads'] ),
			'truncated'           => ! empty( $a['truncated'] ),
			'script_list'         => array_map( array( $this, 'asset_row' ), array_slice( $scripts, 0, 60 ) ),
			'style_list'          => array_map( array( $this, 'asset_row' ), array_slice( $styles, 0, 60 ) ),
		);
		$r->data( $data );
		$r->limitation( __( 'Counts come from the HTML of the home page only; resources added later by JavaScript, CSS background images and fonts referenced from stylesheets are not counted.', 'helix' ) );

		if ( count( $scripts ) > 40 || count( $styles ) > 40 || count( $scripts ) + count( $styles ) > 70 ) {
			$r->finding(
				$this->finding( $check, 'low', __( 'The home page loads many separate script and style files', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'possible' )
					/* translators: 1: scripts, 2: styles */
					->description( sprintf( __( 'The page references %1$d external scripts and %2$d stylesheets. Each file is a request with its own overhead and may delay rendering; many of them are usually loaded on every page whether needed or not.', 'helix' ), count( $scripts ), count( $styles ) ) )
					->evidence(
						array(
							'scripts' => count( $scripts ),
							'styles'  => count( $styles ),
						)
					)
					->source( 'other' )
					->fingerprint_parts( $this->fp( array( 'page_assets', 'request_count' ) ) )
					->recommendation(
						array(
							'what'               => __( 'High number of CSS and JavaScript files.', 'helix' ),
							'why'                => __( 'More files mean more requests and more work before the page becomes usable, especially on mobile.', 'helix' ),
							'impact'             => __( 'Load time of the home page and likely other pages.', 'helix' ),
							'how'                => __( 'Load plugin assets only on the pages that use them (asset manager plugins or conditional enqueueing in the theme), and remove unused plugins.', 'helix' ),
							/* translators: %d: number of files */
							'current'            => sprintf( __( '%d files', 'helix' ), count( $scripts ) + count( $styles ) ),
							'suggested'          => __( 'Only the files each page needs', 'helix' ),
							'where'              => __( 'Theme and plugin enqueue code', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => 'low',
						)
					)
			);
		}
		if ( count( $eager_iframes ) >= 2 ) {
			$r->finding(
				$this->finding( $check, 'low', __( 'Embedded frames load immediately', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'likely' )
					/* translators: %d: number of iframes */
					->description( sprintf( __( '%d iframes (for example videos or maps) are loaded with the page instead of when they scroll into view. Each embed pulls in its own scripts and styles.', 'helix' ), count( $eager_iframes ) ) )
					->evidence( array( 'iframes' => array_slice( $eager_iframes, 0, 10 ) ) )
					->source( 'other' )
					->fingerprint_parts( $this->fp( array( 'page_assets', 'eager_iframes' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Iframes without loading="lazy".', 'helix' ),
							'why'                => __( 'Video and map embeds are heavy; loading them before they are visible competes with the main content.', 'helix' ),
							'impact'             => __( 'Load time and data usage.', 'helix' ),
							'how'                => __( 'Add loading="lazy" to iframes below the fold, or use a click-to-load facade for video embeds.', 'helix' ),
							'current'            => (string) count( $eager_iframes ),
							'suggested'          => '0 (below the fold)',
							'where'              => __( 'Page content, theme templates or the embed plugin', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'low',
						)
					)
			);
		}
		if ( count( $images ) >= 10 && 0 === $lazy_images ) {
			$r->finding(
				$this->finding( $check, 'low', __( 'No images are lazy-loaded', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'possible' )
					/* translators: %d: number of images */
					->description( sprintf( __( 'None of the %d images on the home page uses loading="lazy", so all of them are downloaded at once, including those far below the fold.', 'helix' ), count( $images ) ) )
					->evidence( array( 'images' => count( $images ) ) )
					->source( 'theme', get_stylesheet() )
					->fingerprint_parts( $this->fp( array( 'page_assets', 'no_lazy_images' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Images are loaded eagerly.', 'helix' ),
							'why'                => __( 'Downloading off-screen images competes with the images visitors actually see first.', 'helix' ),
							'impact'             => __( 'Initial load time and mobile data usage.', 'helix' ),
							'how'                => __( 'Output images with wp_get_attachment_image() or the_post_thumbnail() (WordPress adds loading="lazy" automatically), or add the attribute in custom templates. Keep the first visible image eager.', 'helix' ),
							'current'            => '0 lazy',
							'suggested'          => __( 'loading="lazy" below the fold', 'helix' ),
							'where'              => __( 'Theme templates / page builder settings', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => 'low',
						)
					)
			);
		}
		$this->status_from_findings( $r );
		/* translators: 1: scripts, 2: styles, 3: images, 4: iframes */
		return $r->message( sprintf( __( '%1$d scripts, %2$d stylesheets, %3$d images and %4$d iframes.', 'helix' ), count( $scripts ), count( $styles ), count( $images ), count( $iframes ) ) );
	}

	/**
	 * Row for an asset list in data.
	 *
	 * @param array $item Script or style item.
	 * @return array
	 */
	public function asset_row( $item ) {
		$row = array(
			'url'     => $this->short_url( isset( $item['url'] ) ? $item['url'] : '' ),
			'id'      => isset( $item['id'] ) ? $item['id'] : '',
			'in_head' => ! empty( $item['in_head'] ),
		);
		if ( isset( $item['blocking'] ) ) {
			$row['async']    = ! empty( $item['async'] );
			$row['defer']    = ! empty( $item['defer'] );
			$row['module']   = ! empty( $item['module'] );
			$row['blocking'] = ! empty( $item['blocking'] );
		}
		if ( isset( $item['media'] ) ) {
			$row['media'] = $item['media'];
		}
		return $row;
	}

	/**
	 * Render-blocking scripts in <head>, one finding per component.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_render_blocking( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$page = $this->page( $ctx );
		if ( ! $page['ok'] ) {
			return $this->frontend_unavailable( $r, $page );
		}
		if ( empty( $page['analysis']['head_found'] ) ) {
			return $r->status( 'skip' )
				->message( __( 'The HTML has no recognisable <head> section.', 'helix' ) )
				->limitation( __( 'Without a </head> or <body> tag, scripts cannot be attributed to the head.', 'helix' ) );
		}
		$groups  = array();
		$total   = 0;
		$in_head = 0;
		foreach ( (array) $page['analysis']['scripts'] as $s ) {
			$in_head += empty( $s['in_head'] ) ? 0 : 1;
			if ( empty( $s['blocking'] ) ) {
				continue;
			}
			++$total;
			$file = PageAnalyzer::is_own_host( $s['host'] ) ? PageAnalyzer::local_file( $s['url'] ) : '';
			$comp = $this->component_for_url( $s['url'], $file );
			$key  = $comp['type'] . ':' . $comp['slug'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'type'    => $comp['type'],
					'slug'    => $comp['slug'],
					'label'   => $comp['label'],
					'scripts' => array(),
					'bytes'   => 0,
					'file'    => $file,
				);
			}
			$groups[ $key ]['scripts'][] = array(
				'url'   => $this->short_url( $s['url'] ),
				'id'    => $s['id'],
				'bytes' => '' !== $file ? (int) filesize( $file ) : null,
			);
			$groups[ $key ]['bytes']    += '' !== $file ? (int) filesize( $file ) : 0;
		}
		$list = array();
		foreach ( $groups as $g ) {
			$list[] = array(
				'component' => $g['label'],
				'type'      => $g['type'],
				'slug'      => $g['slug'],
				'scripts'   => $g['scripts'],
			);
		}
		$r->data(
			array(
				'blocking_total'      => $total,
				'scripts_in_head'     => $in_head,
				'inline_scripts_head' => (int) $page['analysis']['inline_scripts_head'],
				'by_component'        => $list,
			)
		);

		foreach ( $groups as $g ) {
			$n   = count( $g['scripts'] );
			$sev = $n > 3 ? 'medium' : 'low';
			$r->finding(
				/* translators: %s: component */
				$this->finding( $check, $sev, sprintf( __( 'Render-blocking scripts in <head> from %s', 'helix' ), $g['label'] ) )
					->type( 'PRF' )
					->confidence( 'likely' )
					/* translators: 1: number of scripts, 2: component */
					->description( sprintf( _n( '%1$d script from %2$s is loaded in the <head> without async, defer or type="module". The browser stops building the page until it is downloaded and executed.', '%1$d scripts from %2$s are loaded in the <head> without async, defer or type="module". The browser stops building the page until they are downloaded and executed.', $n, 'helix' ), $n, $g['label'] ) )
					->evidence(
						array(
							'scripts' => wp_list_pluck( $g['scripts'], 'url' ),
							'bytes'   => $g['bytes'],
						)
					)
					->source( $this->source_type( $g['type'] ), $g['slug'] )
					->fingerprint_parts( $this->fp( array( 'render_blocking', $g['type'], $g['slug'] ) ) )
					->recommendation(
						array(
							'what'               => __( 'Synchronous scripts in the document head.', 'helix' ),
							'why'                => __( 'Each blocking script delays the first render (First Contentful Paint) by its download and execution time.', 'helix' ),
							'impact'             => __( 'Time until visitors see content, on every page that loads these scripts.', 'helix' ),
							'how'                => __( 'Enqueue the scripts in the footer or with the "strategy" => "defer" argument of wp_enqueue_script() (WordPress 6.3+), or ask the plugin/theme author; optimisation plugins can defer scripts but test carefully (inline code may depend on them, e.g. jQuery).', 'helix' ),
							/* translators: %d: number of scripts */
							'current'            => sprintf( _n( '%d blocking script', '%d blocking scripts', $n, 'helix' ), $n ),
							'suggested'          => __( 'defer / async / footer', 'helix' ),
							'where'              => $g['label'],
							'hosting_access'     => false,
							'developer_required' => $this->needs_developer( $g['type'] ),
							'priority'           => $sev,
						)
					)
			);
		}
		$this->status_from_findings( $r );
		if ( 0 === $total ) {
			return $r->message( __( 'No render-blocking external scripts in <head>.', 'helix' ) );
		}
		/* translators: %d: number of scripts */
		return $r->message( sprintf( _n( '%d render-blocking script in <head>.', '%d render-blocking scripts in <head>.', $total, 'helix' ), $total ) );
	}

	/**
	 * Images without width and height attributes.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_image_dimensions( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$page = $this->page( $ctx );
		if ( ! $page['ok'] ) {
			return $this->frontend_unavailable( $r, $page );
		}
		$all     = (array) $page['analysis']['images'];
		$images  = array();
		$svg     = 0;
		$missing = array();
		foreach ( $all as $img ) {
			// Vector images scale to their container and are virtually always sized by CSS.
			if ( 'svg' === $img['ext'] ) {
				++$svg;
				continue;
			}
			$images[] = $img;
		}
		foreach ( $images as $img ) {
			if ( empty( $img['has_dims'] ) ) {
				$missing[] = $this->short_url( $img['url'] );
			}
		}
		$missing_unique = array_values( array_unique( $missing ) );
		$r->data(
			array(
				'images'       => count( $images ),
				'svg_excluded' => $svg,
				'missing'      => count( $missing ),
				'list'         => array_slice( $missing_unique, 0, 30 ),
			)
		);
		if ( empty( $images ) ) {
			return $r->status( 'na' )->message( __( 'The home page has no raster <img> elements.', 'helix' ) );
		}
		$r->limitation( __( 'CSS that reserves the image space (aspect-ratio, fixed sizes) cannot be seen in the HTML; SVG images are not counted.', 'helix' ) );
		if ( ! empty( $missing ) ) {
			$n   = count( $missing );
			$sev = $n >= 10 ? 'medium' : 'low';
			$r->finding(
				$this->finding( $check, $sev, __( 'Images without width and height attributes', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'possible' )
					/* translators: 1: missing, 2: total */
					->description( sprintf( __( '%1$d of %2$d images on the home page have no width and height attributes. Unless CSS reserves their space (for example with aspect-ratio or fixed dimensions), the layout jumps while they load (Cumulative Layout Shift).', 'helix' ), $n, count( $images ) ) )
					->evidence( array( 'images' => array_slice( $missing_unique, 0, 15 ) ) )
					->source( 'theme', get_stylesheet() )
					->fingerprint_parts( $this->fp( array( 'image_dimensions', 'missing' ) ) )
					->recommendation(
						array(
							'what'               => __( '<img> elements without intrinsic size.', 'helix' ),
							'why'                => __( 'Browsers use width/height to reserve space before the image arrives; without them content shifts, which annoys visitors and hurts the CLS metric.', 'helix' ),
							'impact'             => __( 'Visual stability of the page.', 'helix' ),
							'how'                => __( 'Output images with wp_get_attachment_image() (adds width/height), add the attributes in custom templates, or give the image container a CSS aspect-ratio.', 'helix' ),
							/* translators: %d: count */
							'current'            => sprintf( __( '%d without dimensions', 'helix' ), $n ),
							'suggested'          => __( 'width and height on every <img>', 'helix' ),
							'where'              => __( 'Theme templates, page builder widgets or content', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => $sev,
						)
					)
			);
		}
		$this->status_from_findings( $r );
		/* translators: 1: missing, 2: total */
		return $r->message( sprintf( __( '%1$d of %2$d images have no width/height attributes.', 'helix' ), count( $missing ), count( $images ) ) );
	}

	/**
	 * Large local CSS, JS, images and fonts (file sizes on disk).
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_large_assets( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$page = $this->page( $ctx );
		if ( ! $page['ok'] ) {
			return $this->frontend_unavailable( $r, $page );
		}
		$a     = $page['analysis'];
		$items = array();
		foreach ( (array) $a['scripts'] as $s ) {
			$items[] = array( 'script', $s['url'], false );
		}
		foreach ( (array) $a['styles'] as $s ) {
			$items[] = array( 'style', $s['url'], false );
		}
		foreach ( (array) $a['images'] as $s ) {
			$items[] = array( 'image', $s['url'], ! empty( $s['srcset'] ) );
		}
		foreach ( (array) $a['font_preloads'] as $url ) {
			$items[] = array( 'font', $url, false );
		}

		$seen       = array();
		$assets     = array();
		$totals     = array();
		$unresolved = 0;
		$external   = 0;
		foreach ( $items as $item ) {
			list( $kind, $url, $srcset ) = $item;
			if ( isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			if ( ! PageAnalyzer::is_own_host( PageAnalyzer::host( $url ) ) ) {
				++$external;
				continue;
			}
			$file = PageAnalyzer::local_file( $url );
			if ( '' === $file ) {
				++$unresolved;
				continue;
			}
			$bytes = (int) filesize( $file );
			if ( ! isset( $totals[ $kind ] ) ) {
				$totals[ $kind ] = array(
					'count' => 0,
					'bytes' => 0,
				);
			}
			++$totals[ $kind ]['count'];
			$totals[ $kind ]['bytes'] += $bytes;
			$comp                      = $this->component_for_url( $url, $file );
			$assets[]                  = array(
				'kind'      => $kind,
				'url'       => $this->short_url( $url ),
				'file'      => Environment::relative_path( $file ),
				'bytes'     => $bytes,
				'size'      => $this->size( $bytes ),
				'srcset'    => $srcset,
				'component' => $comp['label'],
				'ctype'     => $comp['type'],
				'cslug'     => $comp['slug'],
			);
		}
		usort(
			$assets,
			static function ( $x, $y ) {
				return $y['bytes'] <=> $x['bytes'];
			}
		);
		$total_bytes = 0;
		foreach ( $totals as $kind => $t ) {
			$total_bytes            += $t['bytes'];
			$totals[ $kind ]['size'] = $this->size( $t['bytes'] );
		}
		$r->data(
			array(
				'largest'           => array_map(
					static function ( $x ) {
						unset( $x['ctype'], $x['cslug'] );
						return $x;
					},
					array_slice( $assets, 0, 20 )
				),
				'totals'            => $totals,
				'local_total_bytes' => $total_bytes,
				'local_total'       => $this->size( $total_bytes ),
				'external_assets'   => $external,
				'unresolved_assets' => $unresolved,
				'limits'            => self::$large_limits,
			)
		);
		$r->limitation( __( 'Sizes are file sizes on disk before compression. For images with srcset, browsers may download a smaller candidate; external files are not measured.', 'helix' ) );

		$labels = array(
			'script' => array( __( 'Large JavaScript files on the home page', 'helix' ), __( 'JavaScript', 'helix' ) ),
			'style'  => array( __( 'Large CSS files on the home page', 'helix' ), __( 'CSS', 'helix' ) ),
			'image'  => array( __( 'Large image files on the home page', 'helix' ), __( 'image', 'helix' ) ),
			'font'   => array( __( 'Large font files on the home page', 'helix' ), __( 'font', 'helix' ) ),
		);
		foreach ( self::$large_limits as $kind => $limits ) {
			$big   = array();
			$worst = 0;
			$comps = array();
			foreach ( $assets as $x ) {
				if ( $x['kind'] === $kind && $x['bytes'] >= $limits[0] ) {
					$big[]                    = $x['url'] . ' (' . $x['size'] . ( $x['srcset'] ? ', srcset' : '' ) . ')';
					$worst                    = max( $worst, $x['bytes'] );
					$comps[ $x['component'] ] = array( $x['ctype'], $x['cslug'] );
				}
			}
			if ( empty( $big ) ) {
				continue;
			}
			$sev    = $worst >= $limits[1] ? 'medium' : 'low';
			$single = 1 === count( $comps ) ? reset( $comps ) : array( 'other', '' );
			$r->finding(
				$this->finding( $check, $sev, $labels[ $kind ][0] )
					->type( 'PRF' )
					->confidence( 'confirmed' )
					/* translators: 1: number of files, 2: kind, 3: threshold, 4: largest */
					->description( sprintf( __( '%1$d %2$s files are larger than %3$s (largest %4$s).', 'helix' ), count( $big ), $labels[ $kind ][1], $this->size( $limits[0] ), $this->size( $worst ) ) . ' ' . ( in_array( $kind, array( 'script', 'style' ), true ) ? __( 'Big scripts and stylesheets take long to download on mobile connections and delay rendering while the browser parses them.', 'helix' ) : __( 'Big files take long to download on mobile connections and use visitors\' data.', 'helix' ) ) )
					->evidence(
						array(
							'files'      => array_slice( $big, 0, 15 ),
							'components' => array_keys( $comps ),
						)
					)
					->source( $this->source_type( $single[0] ), $single[1] )
					->fingerprint_parts( $this->fp( array( 'large_assets', $kind ) ) )
					->recommendation(
						array(
							'what'               => $labels[ $kind ][0],
							'why'                => __( 'Page weight is the main factor for load time on slow networks.', 'helix' ),
							'impact'             => __( 'Home page load time, mobile data usage.', 'helix' ),
							'how'                => 'image' === $kind
								? __( 'Resize images to the size they are displayed at, compress them and serve WebP/AVIF (an image optimisation plugin can do this for the media library); make sure srcset is output so small screens get small files.', 'helix' )
								: __( 'Load the file only where it is needed, use the minified build, remove unused code, and split large bundles; ask the plugin/theme author if the file belongs to them.', 'helix' ),
							'current'            => $this->size( $worst ),
							/* translators: %s: size */
							'suggested'          => sprintf( __( 'under %s', 'helix' ), $this->size( $limits[0] ) ),
							'where'              => implode( ', ', array_keys( $comps ) ),
							'hosting_access'     => false,
							'developer_required' => 'image' !== $kind,
							'priority'           => $sev,
						)
					)
			);
		}
		$this->status_from_findings( $r );
		$largest = ! empty( $assets ) ? $assets[0] : null;
		if ( null === $largest ) {
			return $r->message( __( 'No local assets could be resolved to files.', 'helix' ) );
		}
		/* translators: 1: number of files, 2: total size, 3: largest file, 4: its size */
		return $r->message( sprintf( __( '%1$d local files total %2$s; largest %3$s (%4$s).', 'helix' ), count( $assets ), $this->size( $total_bytes ), $largest['url'], $largest['size'] ) );
	}

	/**
	 * Share of modern image formats.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_image_formats( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$page = $this->page( $ctx );
		if ( ! $page['ok'] ) {
			return $this->frontend_unavailable( $r, $page );
		}
		$formats = (array) $page['analysis']['image_formats'];
		$raster  = 0;
		$modern  = 0;
		$legacy  = array();
		foreach ( (array) $page['analysis']['images'] as $img ) {
			$f = (string) $img['format'];
			if ( ! in_array( $f, PageAnalyzer::RASTER, true ) ) {
				continue;
			}
			++$raster;
			if ( in_array( $f, PageAnalyzer::MODERN, true ) ) {
				++$modern;
			} elseif ( 'gif' !== $f ) {
				$legacy[] = $this->short_url( $img['url'] );
			}
		}
		$legacy = array_values( array_unique( $legacy ) );
		$share  = $raster > 0 ? $modern / $raster : 0.0;
		$webp   = function_exists( 'wp_image_editor_supports' ) && wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
		$avif   = function_exists( 'wp_image_editor_supports' ) && wp_image_editor_supports( array( 'mime_type' => 'image/avif' ) );
		$r->data(
			array(
				'formats'         => $formats,
				'raster_images'   => $raster,
				'modern_images'   => $modern,
				'modern_percent'  => $raster > 0 ? round( $share * 100, 1 ) : null,
				'legacy_examples' => array_slice( $legacy, 0, 20 ),
				'server_webp'     => $webp,
				'server_avif'     => $avif,
			)
		);
		if ( 0 === $raster ) {
			return $r->status( 'na' )->message( __( 'The home page has no raster images in <img> elements.', 'helix' ) );
		}
		$r->limitation( __( 'Based on the file extension of each <img> (and <picture> sources); CSS background images are not included, and a CDN may convert formats on the fly.', 'helix' ) );
		if ( $raster >= 4 && $share < 0.5 && ! empty( $legacy ) ) {
			$r->finding(
				$this->finding( $check, 'low', __( 'Most images use older formats instead of WebP or AVIF', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'likely' )
					/* translators: 1: modern count, 2: raster count */
					->description( sprintf( __( 'Only %1$d of %2$d raster images on the home page are WebP or AVIF. These formats are typically 25–50%% smaller than JPEG or PNG at similar quality and are supported by all current browsers.', 'helix' ), $modern, $raster ) )
					->evidence(
						array(
							'formats'  => $formats,
							'examples' => array_slice( $legacy, 0, 10 ),
						)
					)
					->source( 'other' )
					->fingerprint_parts( $this->fp( array( 'image_formats', 'legacy' ) ) )
					->recommendation(
						array(
							'what'               => __( 'JPEG/PNG images where WebP/AVIF would be smaller.', 'helix' ),
							'why'                => __( 'Images are usually the largest part of a page\'s weight.', 'helix' ),
							'impact'             => __( 'Page weight and load time, especially on mobile.', 'helix' ),
							'how'                => $webp
								? __( 'This server can create WebP images: use an image optimisation plugin, or the image_editor_output_format filter, to generate WebP/AVIF versions of uploads, and convert theme images.', 'helix' )
								: __( 'Use an image optimisation plugin or service that converts uploads to WebP/AVIF (this server\'s image library cannot create WebP itself), and convert theme images.', 'helix' ),
							/* translators: %s: percent */
							'current'            => sprintf( __( '%s%% modern formats', 'helix' ), number_format_i18n( $share * 100, 0 ) ),
							'suggested'          => __( 'WebP or AVIF for photos and large graphics', 'helix' ),
							'where'              => __( 'Media library, theme images, image optimisation plugin', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'low',
						)
					)
			);
		}
		$this->status_from_findings( $r );
		/* translators: 1: modern, 2: raster, 3: percent */
		return $r->message( sprintf( __( '%1$d of %2$d raster images are WebP/AVIF (%3$s%%).', 'helix' ), $modern, $raster, number_format_i18n( $share * 100, 0 ) ) );
	}

	/**
	 * Font loading: Google Fonts, font-display in inline and local CSS.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_fonts( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$page = $this->page( $ctx );
		if ( ! $page['ok'] ) {
			return $this->frontend_unavailable( $r, $page );
		}
		$a       = $page['analysis'];
		$google  = (array) $a['google_fonts'];
		$faces   = (int) $a['font_faces']['total'];
		$no_disp = array();
		if ( (int) $a['font_faces']['without_display'] > 0 ) {
			$no_disp['inline'] = array(
				'label'    => __( 'Inline <style> in the page', 'helix' ),
				'type'     => 'other',
				'slug'     => '',
				'files'    => array( __( 'inline styles', 'helix' ) ),
				'families' => array(),
				'count'    => (int) $a['font_faces']['without_display'],
			);
		}
		$icon_only = 0;
		$scanned   = 0;
		$start     = microtime( true );
		foreach ( (array) $a['styles'] as $style ) {
			if ( $scanned >= 30 || microtime( true ) - $start > 1.5 ) {
				$r->limitation( __( 'Not every local stylesheet was read within the time budget.', 'helix' ) );
				break;
			}
			if ( ! PageAnalyzer::is_own_host( $style['host'] ) ) {
				continue;
			}
			$file = PageAnalyzer::local_file( $style['url'] );
			if ( '' === $file || filesize( $file ) > 1048576 ) {
				continue;
			}
			++$scanned;
			$css = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === stripos( $css, '@font-face' ) && false === stripos( $css, '@import' ) ) {
				continue;
			}
			foreach ( PageAnalyzer::css_imports( $css, $style['url'] ) as $import ) {
				if ( 'fonts.googleapis.com' === PageAnalyzer::host( $import ) ) {
					$google[] = array(
						'url'     => $import,
						'display' => PageAnalyzer::query_arg( $import, 'display' ),
						'from'    => $this->short_url( $style['url'] ),
					);
				}
			}
			$ff     = PageAnalyzer::font_faces( $css );
			$faces += $ff['total'];
			if ( $ff['without_display'] > 0 ) {
				$text = array_values(
					array_filter(
						$ff['families'],
						static function ( $family ) {
							return ! preg_match( self::$icon_font_regex, $family );
						}
					)
				);
				if ( empty( $text ) && ! empty( $ff['families'] ) ) {
					$icon_only += $ff['without_display'];
					continue;
				}
				$comp = $this->component_for_url( $style['url'], $file );
				$key  = $comp['type'] . ':' . $comp['slug'];
				if ( ! isset( $no_disp[ $key ] ) ) {
					$no_disp[ $key ] = array(
						'label'    => $comp['label'],
						'type'     => $comp['type'],
						'slug'     => $comp['slug'],
						'files'    => array(),
						'families' => array(),
						'count'    => 0,
					);
				}
				$no_disp[ $key ]['files'][]  = $this->short_url( $style['url'] );
				$no_disp[ $key ]['families'] = array_values( array_unique( array_merge( $no_disp[ $key ]['families'], $text ) ) );
				$no_disp[ $key ]['count']   += $ff['without_display'];
			}
		}

		$google_no_display = array();
		foreach ( $google as $g ) {
			if ( '' === (string) $g['display'] ) {
				$google_no_display[] = $this->short_url( $g['url'] );
			}
		}
		$preloads = array_map( array( $this, 'short_url' ), (array) $a['font_preloads'] );
		$r->data(
			array(
				'google_fonts'         => array_map(
					function ( $g ) {
						return array(
							'url'     => $this->short_url( $g['url'] ),
							'display' => (string) $g['display'],
						);
					},
					$google
				),
				'font_faces'           => $faces,
				'without_font_display' => array_values( $no_disp ),
				'icon_fonts_skipped'   => $icon_only,
				'font_preloads'        => $preloads,
				'stylesheets_scanned'  => $scanned,
			)
		);
		$r->limitation( __( 'Local stylesheets of the home page and inline styles were inspected; fonts loaded by scripts or by stylesheets on other domains are not covered. Icon fonts are not reported for missing font-display.', 'helix' ) );

		if ( ! empty( $google_no_display ) ) {
			$r->finding(
				$this->finding( $check, 'low', __( 'Google Fonts are loaded without font-display', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'confirmed' )
					->description( __( 'The Google Fonts stylesheet URL has no display= parameter, so text using these fonts can stay invisible for up to 3 seconds while the font downloads (flash of invisible text).', 'helix' ) )
					->evidence( array( 'urls' => array_slice( $google_no_display, 0, 10 ) ) )
					->source( 'other' )
					->fingerprint_parts( $this->fp( array( 'fonts', 'google_display' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Missing &display=swap on Google Fonts.', 'helix' ),
							'why'                => __( 'With font-display: swap the browser shows text immediately in a fallback font.', 'helix' ),
							'impact'             => __( 'Time until text is readable.', 'helix' ),
							'how'                => __( 'Add &display=swap to the Google Fonts URL (theme or plugin font settings), or self-host the fonts with font-display: swap.', 'helix' ),
							'current'            => __( 'no display parameter', 'helix' ),
							'suggested'          => 'display=swap',
							'where'              => __( 'Theme / page builder font settings', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'low',
						)
					)
			);
		}
		foreach ( $no_disp as $g ) {
			$r->finding(
				/* translators: %s: component */
				$this->finding( $check, 'low', sprintf( __( 'Web fonts without font-display in %s', 'helix' ), $g['label'] ) )
					->type( 'PRF' )
					->confidence( 'likely' )
					/* translators: 1: count, 2: families */
					->description( sprintf( __( '%1$d @font-face rules have no font-display property%2$s. Browsers then hide the text until the font has loaded (up to about 3 seconds).', 'helix' ), $g['count'], ! empty( $g['families'] ) ? ' (' . implode( ', ', array_slice( $g['families'], 0, 5 ) ) . ')' : '' ) )
					->evidence(
						array(
							'files'    => array_slice( array_values( array_unique( $g['files'] ) ), 0, 10 ),
							'families' => $g['families'],
						)
					)
					->source( $this->source_type( $g['type'] ), $g['slug'] )
					->fingerprint_parts( $this->fp( array( 'fonts', 'font_display', $g['type'], $g['slug'] ) ) )
					->recommendation(
						array(
							'what'               => __( '@font-face without font-display.', 'helix' ),
							'why'                => __( 'Invisible text delays reading and the Largest Contentful Paint.', 'helix' ),
							'impact'             => __( 'Time until text is visible on pages using these fonts.', 'helix' ),
							'how'                => __( 'Add font-display: swap (or optional) to each @font-face rule, and preload the most important font file.', 'helix' ),
							'current'            => __( 'font-display not set (auto)', 'helix' ),
							'suggested'          => 'font-display: swap',
							'where'              => $g['label'],
							'hosting_access'     => false,
							'developer_required' => $this->needs_developer( $g['type'] ),
							'priority'           => 'low',
						)
					)
			);
		}
		if ( ! empty( $google ) ) {
			$r->finding(
				$this->finding( $check, 'info', __( 'Fonts are loaded from Google Fonts servers', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'confirmed' )
					/* translators: %d: number of stylesheets */
					->description( sprintf( __( '%d Google Fonts stylesheet(s) are loaded from fonts.googleapis.com. This needs extra connections to two Google domains before text can render, and transmits visitor IP addresses to Google, which is a privacy concern in some jurisdictions.', 'helix' ), count( $google ) ) )
					->evidence( array( 'urls' => array_slice( array_map( array( $this, 'short_url' ), wp_list_pluck( $google, 'url' ) ), 0, 10 ) ) )
					->source( 'other', 'fonts.googleapis.com' )
					->fingerprint_parts( $this->fp( array( 'fonts', 'google_hosted' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Externally hosted Google Fonts.', 'helix' ),
							'why'                => __( 'Self-hosted fonts load from the same connection as the page and avoid sharing visitor data.', 'helix' ),
							'impact'             => __( 'Font load time and privacy compliance.', 'helix' ),
							'how'                => __( 'Self-host the fonts (many themes and page builders have a "load fonts locally" option), keep only the weights in use, and preload the main font.', 'helix' ),
							'current'            => 'fonts.googleapis.com',
							'suggested'          => __( 'Self-hosted WOFF2 with font-display: swap', 'helix' ),
							'where'              => __( 'Theme / page builder font settings', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'info',
						)
					)
			);
		}
		$this->status_from_findings( $r );
		/* translators: 1: font-face count, 2: Google Fonts count, 3: preload count */
		return $r->message( sprintf( __( '%1$d @font-face rules found, %2$d Google Fonts stylesheets, %3$d font preloads.', 'helix' ), $faces, count( $google ), count( $preloads ) ) );
	}

	/**
	 * Third-party domains grouped by purpose.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_third_party( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$page = $this->page( $ctx );
		if ( ! $page['ok'] ) {
			return $this->frontend_unavailable( $r, $page );
		}
		$labels  = PageAnalyzer::purpose_labels();
		$domains = array();
		$own     = 0;
		foreach ( (array) $page['analysis']['resources'] as $res ) {
			$host = (string) $res['host'];
			if ( '' === $host || PageAnalyzer::is_own_host( $host ) ) {
				++$own;
				continue;
			}
			if ( ! isset( $domains[ $host ] ) ) {
				$domains[ $host ] = array(
					'host'     => $host,
					'purpose'  => PageAnalyzer::purpose( $host, (string) $res['path'] ),
					'requests' => 0,
					'kinds'    => array(),
				);
			}
			++$domains[ $host ]['requests'];
			$kind                               = (string) $res['kind'];
			$domains[ $host ]['kinds'][ $kind ] = isset( $domains[ $host ]['kinds'][ $kind ] ) ? $domains[ $host ]['kinds'][ $kind ] + 1 : 1;
		}
		$groups = array();
		foreach ( $labels as $purpose => $label ) {
			$groups[ $purpose ] = array(
				'purpose'  => $purpose,
				'label'    => $label,
				'domains'  => array(),
				'requests' => 0,
			);
		}
		foreach ( $domains as $d ) {
			$p                         = isset( $groups[ $d['purpose'] ] ) ? $d['purpose'] : 'other';
			$groups[ $p ]['domains'][] = $d;
			$groups[ $p ]['requests'] += $d['requests'];
		}
		$groups = array_values(
			array_filter(
				$groups,
				static function ( $g ) {
					return ! empty( $g['domains'] );
				}
			)
		);
		$third  = 0;
		foreach ( $domains as $d ) {
			$third += $d['requests'];
		}
		$hints = array();
		foreach ( (array) $page['analysis']['hints'] as $h ) {
			$hints[] = $h['rel'] . ': ' . $h['host'];
		}
		$r->data(
			array(
				'domains_total'  => count( $domains ),
				'requests_third' => $third,
				'requests_own'   => $own,
				'groups'         => $groups,
				'resource_hints' => array_values( array_unique( $hints ) ),
			)
		);
		$r->limitation( __( 'Only resources referenced directly in the HTML are counted; third-party scripts usually load further domains at run time.', 'helix' ) );

		if ( count( $domains ) >= 10 ) {
			$r->finding(
				$this->finding( $check, 'low', __( 'Many third-party domains on the home page', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'possible' )
					/* translators: %d: number of domains */
					->description( sprintf( __( 'The home page loads resources from %d other domains. Each new domain costs a DNS lookup and connection set-up, and third-party scripts run outside your control.', 'helix' ), count( $domains ) ) )
					->evidence( array( 'domains' => array_slice( array_keys( $domains ), 0, 25 ) ) )
					->source( 'other' )
					->fingerprint_parts( $this->fp( array( 'third_party', 'many_domains' ) ) )
					->recommendation(
						array(
							'what'               => __( 'High number of external origins.', 'helix' ),
							'why'                => __( 'Connection set-up to many origins delays loading, and every third party adds privacy and reliability risks.', 'helix' ),
							'impact'             => __( 'Load time, privacy and stability.', 'helix' ),
							'how'                => __( 'Remove tags and embeds that are no longer needed, self-host fonts and libraries, load chat/analytics widgets after interaction, and add preconnect hints for the essential origins.', 'helix' ),
							/* translators: %d: count */
							'current'            => sprintf( __( '%d domains', 'helix' ), count( $domains ) ),
							'suggested'          => __( 'Only essential third parties', 'helix' ),
							'where'              => __( 'Theme, plugins, tag manager, page content', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'low',
						)
					)
			);
		}
		$this->status_from_findings( $r );
		if ( empty( $domains ) ) {
			return $r->message( __( 'The home page loads no resources from third-party domains.', 'helix' ) );
		}
		$parts = array();
		foreach ( $groups as $g ) {
			$parts[] = $g['label'] . ' ' . count( $g['domains'] );
		}
		/* translators: 1: number of domains, 2: breakdown */
		return $r->message( sprintf( __( '%1$d third-party domains (%2$s).', 'helix' ), count( $domains ), implode( ', ', $parts ) ) );
	}

	/**
	 * Response time of one more URL (the newest post, or another page).
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_second_url( $check, ScanContext $ctx ) {
		$r    = $this->result( $check );
		$home = $ctx->state( 'perf_home' );
		// Last front-end check: drop the stored home page analysis from the scan state.
		$ctx->set_state( 'perf_home', null );
		$front = (int) get_option( 'page_on_front' );
		$ids   = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'publish',
				'posts_per_page'   => 1,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'has_password'     => false,
				'suppress_filters' => true,
			)
		);
		if ( empty( $ids ) ) {
			$ids = get_posts(
				array(
					'post_type'        => 'page',
					'post_status'      => 'publish',
					'posts_per_page'   => 1,
					'orderby'          => 'modified',
					'order'            => 'DESC',
					'fields'           => 'ids',
					'has_password'     => false,
					'post__not_in'     => $front > 0 ? array( $front ) : array(),
					'suppress_filters' => true,
				)
			);
		}
		if ( empty( $ids ) ) {
			return $r->status( 'na' )->message( __( 'There is no published post or page besides the home page to measure.', 'helix' ) );
		}
		$url = (string) get_permalink( (int) $ids[0] );
		if ( '' === $url || ! PageAnalyzer::is_own_host( PageAnalyzer::host( $url ) ) ) {
			return $r->status( 'na' )->message( __( 'The newest post has no permalink on this site.', 'helix' ) );
		}
		$page = $this->fetch_page( $ctx, $url, false );
		$sum  = $this->page_summary( $page );
		unset( $sum['headers'] );
		$r->data(
			array(
				'page'    => $sum,
				'post_id' => (int) $ids[0],
				'home'    => is_array( $home ) && isset( $home['ttfb_ms'] ) ? array(
					'ttfb_ms'  => $home['ttfb_ms'],
					'total_ms' => $home['time_ms'],
				) : null,
			)
		);
		$r->limitation( __( 'Measured once and for information only; issues are raised from the home page measurement.', 'helix' ) );
		if ( ! $page['ok'] ) {
			$why = '' !== $page['error'] ? $page['error'] : sprintf( /* translators: %d: HTTP status */ __( 'HTTP %d', 'helix' ), (int) $page['code'] );
			/* translators: 1: URL, 2: reason */
			return $r->status( 'skip' )->message( sprintf( __( '%1$s could not be fetched (%2$s).', 'helix' ), $page['url'], $why ) );
		}
		$ttfb = null !== $page['ttfb_ms'] ? (float) $page['ttfb_ms'] : (float) $page['time_ms'];
		/* translators: 1: URL, 2: TTFB, 3: total, 4: size */
		return $r->status( 'info' )->message( sprintf( __( '%1$s: time to first byte %2$s, complete %3$s, HTML %4$s.', 'helix' ), $page['url'], $this->ms( $ttfb ), $this->ms( $page['time_ms'] ), $this->size( $page['html_bytes'] ) ) );
	}
}
