<?php
/**
 * Real-user Web Vitals (opt-in, off by default).
 *
 * The snippet is printed inline in the footer of public pages for logged-out visitors only. It
 * carries no nonce or per-visitor value, so it works behind a full-page edge cache. Sampling
 * happens in the browser. Beacons go to a public, validated, rate-limited REST route that
 * stores the path (no query string), template, device class and connection type. No cookie,
 * IP address or user agent is read or stored.
 *
 * @package Helix
 */

namespace Helix\Features\PerformanceLab;

defined( 'ABSPATH' ) || exit;

/**
 * RUM.
 */
final class Rum {

	/**
	 * Largest accepted beacon body (bytes).
	 */
	const MAX_BODY = 1024;

	/**
	 * Beacons per path per minute.
	 */
	const PER_PATH_MINUTE = 30;

	/**
	 * Beacons per minute, whole site.
	 */
	const PER_SITE_MINUTE = 300;

	/**
	 * Samples stored per UTC day, whole site.
	 */
	const PER_DAY = 50000;

	/**
	 * Upper bounds per metric (larger values are discarded as bogus).
	 */
	const BOUNDS = array(
		'lcp'  => 120000,
		'inp'  => 60000,
		'cls'  => 50,
		'fcp'  => 120000,
		'ttfb' => 120000,
	);

	/**
	 * Feature.
	 *
	 * @var Feature
	 */
	private static $feature;

	/**
	 * Register the public snippet (only called while rum_enabled is on).
	 *
	 * @param Feature $feature Feature.
	 * @return void
	 */
	public static function register_public( Feature $feature ) {
		self::$feature = $feature;
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_snippet' ), 99 );
	}

	/**
	 * Template label for the current request.
	 *
	 * @return string
	 */
	public static function template() {
		if ( is_front_page() ) {
			return 'front';
		}
		if ( is_home() ) {
			return 'blog';
		}
		if ( is_404() ) {
			return '404';
		}
		if ( is_search() ) {
			return 'search';
		}
		if ( is_singular() ) {
			$type = get_post_type();
			return $type ? substr( sanitize_key( $type ), 0, 32 ) : 'singular';
		}
		if ( is_archive() ) {
			return 'archive';
		}
		return 'other';
	}

	/**
	 * Print the snippet (logged-out visitors; skips previews, feeds, embeds and profiling runs).
	 *
	 * @return void
	 */
	public static function enqueue_snippet() {
		if ( is_user_logged_in() || is_feed() || is_embed() || is_preview() || is_customize_preview() || Profiler::active() ) {
			return;
		}
		$rel = 'includes/Features/PerformanceLab/rum.js';
		$abs = HELIX_DIR . $rel;
		if ( ! is_readable( $abs ) ) {
			return;
		}
		$handle = 'helix-rum';
		wp_register_script(
			$handle,
			HELIX_URL . $rel,
			array(),
			HELIX_VERSION,
			array( 'in_footer' => true, 'strategy' => 'async' )
		);
		$sample = max( 1, min( 100, (int) self::$feature->setting( 'rum_sample', 10 ) ) );
		$config = array(
			'u' => esc_url_raw( rest_url( 'helix/v1/performance-lab/rum' ) ),
			's' => $sample,
			't' => self::template(),
		);
		// wp_localize_script queues the data BEFORE the enqueued script loads,
		// which matches the previous execution order (config → rum.js).
		wp_add_inline_script( $handle, 'window.helixRum=' . wp_json_encode( $config ) . ';', 'before' );
		wp_enqueue_script( $handle );
	}

	/**
	 * Count one hit against a limit window. Returns false when the limit is reached.
	 *
	 * @param string $key   Key.
	 * @param int    $limit Limit.
	 * @param int    $ttl   Window (seconds).
	 * @return bool
	 */
	private static function hit( $key, $limit, $ttl ) {
		$key = 'helix_pl_rl_' . $key;
		if ( wp_using_ext_object_cache() ) {
			$n = wp_cache_incr( $key, 1, 'helix' );
			if ( false === $n ) {
				wp_cache_add( $key, 1, 'helix', $ttl );
				$n = 1;
			}
			return $n <= $limit;
		}
		$n = (int) get_transient( $key );
		if ( $n >= $limit ) {
			return false;
		}
		set_transient( $key, $n + 1, $ttl );
		return true;
	}

	/**
	 * Clean a path: no query, no fragment, safe characters, 190 chars max.
	 *
	 * @param mixed $path Raw.
	 * @return string '' when invalid.
	 */
	public static function clean_path( $path ) {
		if ( ! is_string( $path ) || '' === $path || '/' !== $path[0] ) {
			return '';
		}
		$path = (string) strtok( $path, '?#' );
		$path = rawurldecode( $path );
		$path = (string) preg_replace( '#[^A-Za-z0-9/_\-.~%\p{L}\p{N}]#u', '', $path );
		$path = (string) preg_replace( '#/{2,}#', '/', $path );
		if ( '' === $path || '/' !== $path[0] ) {
			return '';
		}
		if ( function_exists( 'mb_substr' ) ) {
			$path = mb_substr( $path, 0, 190 );
		} else {
			$path = substr( $path, 0, 190 );
		}
		// Long numeric/opaque segments (ids, tokens) are collapsed so no identifiers are kept.
		$path = (string) preg_replace( '#/[A-Za-z0-9_\-]{40,}#', '/:id', $path );
		return $path;
	}

	/**
	 * Validate a decoded beacon.
	 *
	 * @param mixed $b Decoded body.
	 * @return array|null
	 */
	public static function validate( $b ) {
		if ( ! is_array( $b ) ) {
			return null;
		}
		$path = self::clean_path( isset( $b['p'] ) ? $b['p'] : '' );
		if ( '' === $path ) {
			return null;
		}
		$device = isset( $b['d'] ) && in_array( $b['d'], Repository::DEVICES, true ) ? $b['d'] : '';
		if ( '' === $device ) {
			return null;
		}
		$conn = isset( $b['n'] ) && in_array( $b['n'], array( 'slow-2g', '2g', '3g', '4g' ), true ) ? $b['n'] : '';
		$tpl  = isset( $b['t'] ) && is_string( $b['t'] ) ? substr( sanitize_key( $b['t'] ), 0, 32 ) : '';
		$out  = array(
			'path'     => $path,
			'template' => $tpl,
			'device'   => $device,
			'conn'     => $conn,
		);
		$any = false;
		foreach ( Repository::METRICS as $m ) {
			$out[ $m ] = null;
			if ( ! isset( $b[ $m ] ) || ! is_numeric( $b[ $m ] ) ) {
				continue;
			}
			$v = (float) $b[ $m ];
			if ( $v < 0 || $v > self::BOUNDS[ $m ] || is_nan( $v ) ) {
				continue;
			}
			$out[ $m ] = 'cls' === $m ? round( $v, 4 ) : (int) round( $v );
			$any       = true;
		}
		return $any ? $out : null;
	}

	/**
	 * Same-origin check: when the browser sends Origin (or Referer), it must be this site.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function same_origin( $request ) {
		$home   = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$origin = (string) $request->get_header( 'origin' );
		if ( '' === $origin ) {
			$origin = (string) $request->get_header( 'referer' );
		}
		if ( '' === $origin || 'null' === $origin ) {
			return true; // Some privacy settings strip both; size/rate limits still apply.
		}
		return strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) ) === $home;
	}

	/**
	 * REST: ingest one beacon. Public by design (see class docblock); always answers 204 or a
	 * small error, never echoes input.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param Feature          $feature Feature.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function ingest( $request, Feature $feature ) {
		if ( ! $feature->setting( 'rum_enabled', false ) ) {
			return new \WP_Error( 'rum_disabled', 'Disabled.', array( 'status' => 404 ) );
		}
		$body = (string) $request->get_body();
		if ( '' === $body || strlen( $body ) > self::MAX_BODY ) {
			return new \WP_Error( 'rum_invalid', 'Invalid.', array( 'status' => 400 ) );
		}
		if ( ! self::same_origin( $request ) ) {
			return new \WP_Error( 'rum_origin', 'Forbidden.', array( 'status' => 403 ) );
		}
		$sample = self::validate( json_decode( $body, true ) );
		if ( null === $sample ) {
			return new \WP_Error( 'rum_invalid', 'Invalid.', array( 'status' => 400 ) );
		}
		$minute = (int) floor( time() / 60 );
		if ( ! self::hit( 'd' . gmdate( 'Ymd' ), self::PER_DAY, DAY_IN_SECONDS ) || ! self::hit( 's' . $minute, self::PER_SITE_MINUTE, 120 ) || ! self::hit( 'p' . substr( md5( $sample['path'] ), 0, 12 ) . $minute, self::PER_PATH_MINUTE, 120 ) ) {
			return new \WP_Error( 'rum_rate_limited', 'Too many requests.', array( 'status' => 429 ) );
		}
		if ( ! Repository::ready() ) {
			return new \WP_Error( 'rum_unavailable', 'Unavailable.', array( 'status' => 503 ) );
		}
		Repository::insert_sample( $sample );
		$response = new \WP_REST_Response( null, 204 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
