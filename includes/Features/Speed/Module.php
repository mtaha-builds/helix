<?php
/**
 * Scan module: page cache presence, uncompressed images, render-blocking scripts.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * "speed" category, pillar performance.
 */
class Module extends BaseModule {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'speed';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Speed toolkit', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Page cache, image compression and scripts that block the first paint.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'no_page_cache'       => __( 'Page cache', 'helix' ),
			'images_uncompressed' => __( 'Image compression', 'helix' ),
			'render_blocking'     => __( 'Render-blocking scripts', 'helix' ),
		);
	}

	/**
	 * Run.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		if ( ! array_key_exists( $check, $this->checks() ) ) {
			return $this->unknown_check( $check );
		}
		if ( 'no_page_cache' === $check ) {
			return $this->page_cache();
		}
		if ( 'images_uncompressed' === $check ) {
			return $this->images();
		}
		return $this->blocking();
	}

	/**
	 * Page cache on a host without its own.
	 *
	 * @return CheckResult
	 */
	private function page_cache() {
		$r = $this->result( 'no_page_cache' );
		if ( Http::is_wpcom() ) {
			return $r->status( 'pass' )->message( __( 'WordPress.com serves pages from its edge cache.', 'helix' ) );
		}
		$managed = Opt::managed_host();
		if ( '' !== $managed ) {
			/* translators: %s: host */
			return $r->status( 'pass' )->message( sprintf( __( '%s provides a server-level page cache.', 'helix' ), $managed ) );
		}
		if ( PageCache::active() ) {
			return $r->status( 'pass' )->message( __( 'Helix page cache is on.', 'helix' ) );
		}
		$other = Opt::other_page_cache();
		if ( '' !== $other ) {
			/* translators: %s: plugin */
			return $r->status( 'pass' )->message( sprintf( __( 'Page cache provided by %s.', 'helix' ), $other ) );
		}
		// Anonymous requests to the home page (a second one only when the first was quick, so a
		// cold cache can answer), looking for any cache header.
		$header = '';
		$slow   = false;
		for ( $i = 0; $i < 2 && '' === $header && ! $slow; $i++ ) {
			$start = microtime( true );
			$res   = wp_remote_get(
				home_url( '/' ),
				array(
					'timeout'     => 15,
					'redirection' => 2,
					'sslverify'   => ! Http::is_local(),
					'user-agent'  => 'Helix/' . ( defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '' ) . ' cache check',
				)
			);
			if ( is_wp_error( $res ) ) {
				return $r->status( 'skip' )->message( __( 'Could not request the home page to look for a cache.', 'helix' ) )
					->limitation( $res->get_error_message() );
			}
			$slow    = ( microtime( true ) - $start ) > 5;
			$headers = wp_remote_retrieve_headers( $res );
			$header  = Measure::cache_header( is_object( $headers ) && method_exists( $headers, 'getAll' ) ? $headers->getAll() : (array) $headers );
			if ( '' === $header ) {
				$age = (int) wp_remote_retrieve_header( $res, 'age' );
				if ( $age > 0 ) {
					$header = 'age: ' . $age;
				}
			}
		}
		if ( '' !== $header ) {
			/* translators: %s: header */
			return $r->status( 'pass' )->message( sprintf( __( 'A cache answered the home page (%s).', 'helix' ), $header ) );
		}
		$r->status( 'warn' )->message( __( 'No page cache was detected.', 'helix' ) );
		$r->finding(
			$this->finding( 'no_page_cache', Http::is_local() ? 'info' : 'medium', __( 'No page cache detected', 'helix' ) )
				->type( 'REC' )
				->pillar( 'performance' )
				->confidence( 'likely' )
				->description( __( 'Every visit makes WordPress build the page again from PHP and the database. A page cache stores the finished HTML and serves it in a few milliseconds.', 'helix' ) )
				->evidence(
					array(
						'host'          => wp_parse_url( home_url(), PHP_URL_HOST ),
						'wp_cache'      => defined( 'WP_CACHE' ) && WP_CACHE,
						'advanced_cache' => file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ),
						'cache_headers' => __( 'none on two anonymous requests', 'helix' ),
					)
				)
				->recommendation(
					array(
						'what'     => __( 'Switch on a page cache', 'helix' ),
						'why'      => __( 'Lower server load and a much faster first byte for visitors who are not logged in.', 'helix' ),
						'how'      => __( 'Open Speed toolkit › Page cache and switch it on, or ask your host whether they offer server-level caching.', 'helix' ),
						'priority' => 'medium',
					)
				)
				->fingerprint_parts( array( 'speed', 'no_page_cache' ) )
		);
		return $r;
	}

	/**
	 * Large images that were never compressed.
	 *
	 * @return CheckResult
	 */
	private function images() {
		$r = $this->result( 'images_uncompressed' );
		foreach ( Opt::other_plugins() as $p ) {
			if ( in_array( 'images', $p['does'], true ) ) {
				/* translators: %s: plugin */
				return $r->status( 'pass' )->message( sprintf( __( 'Images are handled by %s.', 'helix' ), $p['name'] ) );
			}
		}
		$heavy = Images::heavy_unprocessed( 300 * 1024 );
		if ( ! $heavy['count'] ) {
			return $r->status( 'pass' )->message( __( 'No large uncompressed JPEG or PNG originals found.', 'helix' ) )
				->limitation( __( 'Checks the 1,500 most recent images using the file size WordPress recorded at upload.', 'helix' ) );
		}
		$wpcom = Http::is_wpcom();
		$r->status( $wpcom ? 'info' : 'warn' )->message( sprintf( /* translators: %d: count */ _n( '%d large image has not been compressed.', '%d large images have not been compressed.', $heavy['count'], 'helix' ), $heavy['count'] ) );
		$r->finding(
			$this->finding( 'images_uncompressed', $wpcom ? 'info' : ( $heavy['count'] >= 20 ? 'medium' : 'low' ), sprintf( /* translators: %d: count */ _n( '%d large image is not compressed', '%d large images are not compressed', $heavy['count'], 'helix' ), $heavy['count'] ) )
				->type( 'REC' )
				->pillar( 'performance' )
				->confidence( 'possible' )
				->description(
					$wpcom
						? __( 'WordPress.com\'s Photon CDN compresses images when it serves them, so visitors already get smaller files. Compressing the originals still saves storage and helps if Photon is turned off.', 'helix' )
						: __( 'These originals are 300 KB or larger. Compression usually saves 30–70% on photos with no visible change. The size is estimated from what WordPress recorded at upload.', 'helix' )
				)
				->evidence(
					array(
						'count'       => $heavy['count'],
						'total_bytes' => size_format( $heavy['bytes'] ),
						'examples'    => $heavy['examples'],
					)
				)
				->recommendation(
					array(
						'what' => __( 'Compress images in bulk', 'helix' ),
						'how'  => __( 'Open Speed toolkit › Images, choose a quality and start compression. Originals are kept and can be restored.', 'helix' ),
					)
				)
				->fingerprint_parts( array( 'speed', 'images_uncompressed' ) )
		);
		return $r;
	}

	/**
	 * Render-blocking scripts in the head of the home page.
	 *
	 * @return CheckResult
	 */
	private function blocking() {
		$r   = $this->result( 'render_blocking' );
		$res = Http::loopback( '/', array( 'timeout' => 15 ) );
		if ( empty( $res['body'] ) ) {
			$code = isset( $res['code'] ) ? (int) $res['code'] : 0;
			return $r->status( 'skip' )->message( __( 'Could not load the home page to count scripts.', 'helix' ) )
				->limitation( 401 === $code || 403 === $code ? __( 'The host blocked the test request (401/403).', 'helix' ) : (string) ( isset( $res['error'] ) ? $res['error'] : '' ) );
		}
		$inv   = Html::inventory( (string) $res['body'] );
		$names = array();
		$head  = (string) $res['body'];
		$pos   = stripos( $head, '</head>' );
		$head  = false === $pos ? $head : substr( $head, 0, $pos );
		if ( preg_match_all( '#<script\b[^>]*>#i', $head, $m ) ) {
			foreach ( $m[0] as $tag ) {
				$src = Html::attr( $tag, 'src' );
				if ( $src && Html::is_js( $tag ) && null === Html::attr( $tag, 'defer' ) && null === Html::attr( $tag, 'async' ) && 'module' !== strtolower( (string) Html::attr( $tag, 'type' ) ) ) {
					$names[] = preg_replace( '#\?.*$#', '', basename( (string) wp_parse_url( $src, PHP_URL_PATH ) ) );
				}
			}
		}
		$count = (int) $inv['blocking'];
		if ( $count <= 2 ) {
			return $r->status( 'pass' )->message( sprintf( /* translators: %d: count */ _n( '%d render-blocking script in the head.', '%d render-blocking scripts in the head.', $count, 'helix' ), $count ) );
		}
		$r->status( 'warn' )->message( sprintf( /* translators: %d: count */ __( '%d scripts in the head block the first paint.', 'helix' ), $count ) );
		$r->finding(
			$this->finding( 'render_blocking', $count >= 8 ? 'medium' : 'low', sprintf( /* translators: %d: count */ __( '%d render-blocking scripts on the home page', 'helix' ), $count ) )
				->type( 'REC' )
				->pillar( 'performance' )
				->confidence( 'likely' )
				->description( __( 'The browser stops drawing the page until each of these scripts has downloaded and run. Deferring them lets text and images appear first.', 'helix' ) )
				->evidence(
					array(
						'count'   => $count,
						'scripts' => array_slice( array_values( array_unique( $names ) ), 0, 15 ),
						'url'     => home_url( '/' ),
					)
				)
				->recommendation(
					array(
						'what' => __( 'Defer non-critical JavaScript', 'helix' ),
						'how'  => __( 'Open Speed toolkit › CSS and JavaScript, switch on "Defer JavaScript", test with the preview link and then apply it to visitors.', 'helix' ),
					)
				)
				->fingerprint_parts( array( 'speed', 'render_blocking' ) )
		);
		return $r;
	}
}
