<?php
/**
 * Speed settings, host detection, preview tokens and exclusion lists.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

use Helix\Core\Settings;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Static access to the speed settings (cheap: one cached option read per request).
 */
final class Opt {

	/**
	 * Preview query arg for a logged-in manager ("Test this page").
	 */
	const PREVIEW_ARG = 'helix_speed_preview';

	/**
	 * Signed token arg used by Helix's own loopback measurements (before / after).
	 */
	const TOKEN_ARG = 'helix_speed_token';

	/**
	 * Cached settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Mode for this request: null (unknown), 'off', 'preview', 'live', 'bypass'.
	 *
	 * @var string|null
	 */
	private static $mode = null;

	/**
	 * Defaults. Every behaviour is off.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// Apply the file / image / CDN / hint options to every visitor (off = preview only).
			'live'                  => false,
			// Pages where nothing is optimised or cached (one path or pattern per line, * wildcard).
			'exclude_urls'          => '',

			// Page cache.
			'cache_enabled'         => false,
			'cache_lifetime'        => 10,
			'cache_exclude_cookies' => '',
			'cache_mobile_separate' => false,
			'cache_preload'         => false,
			'cache_preload_limit'   => 200,

			// CSS / JS.
			'minify_css'            => false,
			'minify_js'             => false,
			'defer_js'              => false,
			'defer_jquery'          => false,
			'delay_js'              => false,
			'delay_timeout'         => 0,
			'js_exclude'            => '',
			'remove_query_strings'  => false,
			'disable_emojis'        => false,
			'disable_embeds'        => false,
			'disable_dashicons'     => false,
			'heartbeat'             => 'default',

			// Images.
			'lazy_images'           => false,
			'lazy_iframes'          => false,
			'lazy_skip'             => 2,
			'add_dimensions'        => false,
			'image_quality'         => 82,
			'webp_generate'         => false,
			'webp_serve'            => false,
			'image_exclude'         => '',

			// CDN.
			'cdn_enabled'           => false,
			'cdn_host'              => '',
			'cdn_include'           => "wp-content\nwp-includes",
			'cdn_exclude'           => '.php',

			// Resource hints: list of { type, href, as, crossorigin }.
			'hints'                 => array(),
		);
	}

	/**
	 * All settings.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			self::$cache = Settings::feature( 'speed', array_merge( array( 'enabled' => true ), self::defaults() ) );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}
		$d = self::defaults();
		return isset( $d[ $key ] ) ? $d[ $key ] : null;
	}

	/**
	 * Drop the per-request caches (after a save).
	 *
	 * @return void
	 */
	public static function flush() {
		self::$cache = null;
		self::$mode  = null;
	}

	/**
	 * Kill switch: define( 'HELIX_DISABLE_SPEED', true ) in wp-config.php turns every front-end
	 * change off, including the page cache, without touching the database.
	 *
	 * @return bool
	 */
	public static function killed() {
		return defined( 'HELIX_DISABLE_SPEED' ) && HELIX_DISABLE_SPEED;
	}

	/**
	 * Optimisation keys that act on the HTML / assets (not the page cache, not heartbeat).
	 *
	 * @return string[]
	 */
	public static function optimisation_keys() {
		return array( 'minify_css', 'minify_js', 'defer_js', 'delay_js', 'remove_query_strings', 'disable_emojis', 'disable_embeds', 'disable_dashicons', 'lazy_images', 'lazy_iframes', 'add_dimensions', 'webp_serve', 'cdn_enabled' );
	}

	/**
	 * Whether at least one optimisation option is switched on.
	 *
	 * @return bool
	 */
	public static function any_optimisation() {
		foreach ( self::optimisation_keys() as $k ) {
			if ( self::get( $k ) ) {
				return true;
			}
		}
		return (bool) self::hints();
	}

	/**
	 * Request mode for front-end optimisations (computed once, after pluggable functions load).
	 *
	 * 'bypass'  — Helix's own "before" measurement: nothing applied.
	 * 'preview' — a manager added ?helix_speed_preview=1, or Helix's own "after" measurement.
	 * 'live'    — applied to every visitor.
	 * 'off'     — nothing applied.
	 *
	 * @return string
	 */
	public static function mode() {
		if ( null !== self::$mode ) {
			return self::$mode;
		}
		self::$mode = 'off';
		if ( self::killed() || ! self::get( 'enabled' ) ) {
			return self::$mode;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view switch; signed or capability-checked below.
		if ( isset( $_GET[ self::TOKEN_ARG ] ) ) {
			$variant = self::verify_token( sanitize_text_field( wp_unslash( $_GET[ self::TOKEN_ARG ] ) ) );
			if ( 'before' === $variant ) {
				self::$mode = 'bypass';
				return self::$mode;
			}
			if ( 'after' === $variant ) {
				self::$mode = 'preview';
				return self::$mode;
			}
		}
		if ( isset( $_GET[ self::PREVIEW_ARG ] ) && function_exists( 'current_user_can' ) && current_user_can( 'helix_manage' ) ) {
			self::$mode = '0' === (string) $_GET[ self::PREVIEW_ARG ] ? 'bypass' : 'preview';
			return self::$mode;
		}
		// phpcs:enable
		if ( self::get( 'live' ) && self::any_optimisation() && ! self::url_excluded( self::request_path() ) ) {
			self::$mode = 'live';
		}
		return self::$mode;
	}

	/**
	 * Whether optimisation option $key applies to this request.
	 *
	 * @param string $key Option key.
	 * @return bool
	 */
	public static function on( $key ) {
		$mode = self::mode();
		if ( 'live' !== $mode && 'preview' !== $mode ) {
			return false;
		}
		if ( ! self::get( $key ) ) {
			return false;
		}
		$blocked = self::blocked();
		return ! isset( $blocked[ $key ] );
	}

	/**
	 * Options that cannot run on this host, with the reason (WordPress.com and managed hosts).
	 *
	 * @return array key => reason
	 */
	public static function blocked() {
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		$memo = self::compute_blocked();
		return $memo;
	}

	/**
	 * Compute blocked().
	 *
	 * @return array
	 */
	private static function compute_blocked() {
		$out = array();
		if ( Http::is_wpcom() ) {
			$out['cache_enabled'] = __( 'WordPress.com already serves every public page from its own edge page cache, so a second cache would only add stale pages.', 'helix' );
			$out['cdn_enabled']   = __( 'WordPress.com already serves static files and images from its global CDN (including the Photon image CDN).', 'helix' );
			$out['webp_serve']    = __( 'The WordPress.com Photon image CDN already sends WebP or AVIF to browsers that support it.', 'helix' );
			$out['webp_generate'] = $out['webp_serve'];
			return $out;
		}
		$managed = self::managed_host();
		if ( $managed ) {
			/* translators: %s: host name */
			$out['cache_enabled'] = sprintf( __( '%s runs its own server-level page cache. Use the host\'s cache controls instead; a second cache causes stale pages.', 'helix' ), $managed );
		}
		$other = self::other_page_cache();
		if ( $other && ! isset( $out['cache_enabled'] ) ) {
			/* translators: %s: plugin name */
			$out['cache_enabled'] = sprintf( __( '%s already provides a page cache. Two page caches fight over the same pages; keep one.', 'helix' ), $other );
		}
		return $out;
	}

	/**
	 * Name of a managed host that ships its own page cache, or ''.
	 *
	 * @return string
	 */
	public static function managed_host() {
		$hosts = array(
			'WP Engine'        => defined( 'WPE_APIKEY' ) || class_exists( 'WpeCommon', false ),
			'Kinsta'           => defined( 'KINSTAMU_VERSION' ),
			'Pantheon'         => defined( 'PANTHEON_ENVIRONMENT' ) || isset( $_ENV['PANTHEON_ENVIRONMENT'] ),
			'Flywheel'         => defined( 'FLYWHEEL_CONFIG_DIR' ),
			'Pressable'        => defined( 'IS_PRESSABLE' ),
			'WordPress VIP'    => defined( 'WPCOM_IS_VIP_ENV' ) && WPCOM_IS_VIP_ENV,
			'GoDaddy Managed WordPress' => defined( 'WPAAS_V' ) || defined( 'GD_SYSTEM_PLUGIN_DIR' ),
			'SiteGround'       => defined( 'SG_OPTIMIZER_VERSION' ) || class_exists( 'SiteGround_Optimizer\\Loader\\Loader', false ),
			'Cloudways'        => isset( $_SERVER['cw_allowed_ip'] ),
			'Nexcess'          => defined( 'NEXCESS_MAPPS_SITE' ),
		);
		foreach ( $hosts as $name => $yes ) {
			if ( $yes ) {
				/**
				 * Filters the detected managed host (return '' to allow Helix's page cache anyway).
				 *
				 * @param string $name Host name.
				 */
				return (string) apply_filters( 'helix_speed_managed_host', $name );
			}
		}
		return (string) apply_filters( 'helix_speed_managed_host', '' );
	}

	/**
	 * Name of another active page-cache plugin, or ''.
	 *
	 * @return string
	 */
	public static function other_page_cache() {
		$plugins = self::other_plugins();
		foreach ( $plugins as $p ) {
			if ( in_array( 'page_cache', $p['does'], true ) ) {
				return $p['name'];
			}
		}
		if ( defined( 'WP_CACHE' ) && WP_CACHE && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ) && ! PageCache::dropin_is_ours() ) {
			return __( 'Another advanced-cache.php drop-in', 'helix' );
		}
		return '';
	}

	/**
	 * Other speed plugins that overlap with this toolkit.
	 *
	 * @return array[] { name, does[] }
	 */
	public static function other_plugins() {
		$known = array(
			array( 'WP Rocket', defined( 'WP_ROCKET_VERSION' ), array( 'page_cache', 'minify', 'defer', 'delay', 'lazy', 'cdn' ) ),
			array( 'W3 Total Cache', defined( 'W3TC' ), array( 'page_cache', 'minify', 'cdn' ) ),
			array( 'LiteSpeed Cache', defined( 'LSCWP_V' ), array( 'page_cache', 'minify', 'lazy', 'images', 'cdn' ) ),
			array( 'WP Super Cache', defined( 'WPCACHEHOME' ) || function_exists( 'wp_cache_phase2' ), array( 'page_cache' ) ),
			array( 'WP Fastest Cache', class_exists( 'WpFastestCache', false ), array( 'page_cache', 'minify' ) ),
			array( 'Cache Enabler', defined( 'CACHE_ENABLER_VERSION' ), array( 'page_cache' ) ),
			array( 'Comet Cache', defined( 'COMET_CACHE_PLUGIN_FILE' ), array( 'page_cache' ) ),
			array( 'Hummingbird', defined( 'WPHB_VERSION' ), array( 'page_cache', 'minify' ) ),
			array( 'Breeze', defined( 'BREEZE_VERSION' ), array( 'page_cache', 'minify' ) ),
			array( 'SiteGround Speed Optimizer', defined( 'SG_OPTIMIZER_VERSION' ), array( 'page_cache', 'minify', 'images' ) ),
			array( 'Autoptimize', defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ), array( 'minify', 'defer', 'lazy' ) ),
			array( 'Perfmatters', defined( 'PERFMATTERS_VERSION' ), array( 'defer', 'delay', 'lazy' ) ),
			array( 'Jetpack Boost', defined( 'JETPACK_BOOST_VERSION' ), array( 'defer', 'minify', 'page_cache' ) ),
			array( 'Smush', defined( 'WP_SMUSH_VERSION' ), array( 'images', 'lazy' ) ),
			array( 'ShortPixel', defined( 'SHORTPIXEL_IMAGE_OPTIMISER_VERSION' ), array( 'images' ) ),
			array( 'EWWW Image Optimizer', defined( 'EWWW_IMAGE_OPTIMIZER_VERSION' ), array( 'images', 'lazy' ) ),
			array( 'Imagify', defined( 'IMAGIFY_VERSION' ), array( 'images' ) ),
			array( 'Optimole', defined( 'OPTML_VERSION' ), array( 'images', 'lazy', 'cdn' ) ),
		);
		$out = array();
		foreach ( $known as $k ) {
			if ( $k[1] ) {
				$out[] = array(
					'name' => $k[0],
					'does' => $k[2],
				);
			}
		}
		return $out;
	}

	/**
	 * Resource hints (sanitised).
	 *
	 * @return array[]
	 */
	public static function hints() {
		$raw = self::get( 'hints' );
		return Hints::clean( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Split a textarea list into trimmed non-empty lines.
	 *
	 * @param string $value Value.
	 * @return string[]
	 */
	public static function lines( $value ) {
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) $value ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line && strlen( $line ) <= 300 ) {
				$out[] = $line;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Request path (no query string).
	 *
	 * @return string
	 */
	public static function request_path() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		return '' === $path ? '/' : $path;
	}

	/**
	 * Whether a path matches the exclusion list (substring, or * wildcard pattern).
	 *
	 * @param string $path Path.
	 * @param string $list Optional list (defaults to exclude_urls).
	 * @return bool
	 */
	public static function url_excluded( $path, $list = null ) {
		$patterns = self::lines( null === $list ? self::get( 'exclude_urls' ) : $list );
		return self::matches( $path, $patterns );
	}

	/**
	 * Pattern match: '*' wildcard, otherwise case-insensitive substring.
	 *
	 * @param string   $subject  Subject.
	 * @param string[] $patterns Patterns.
	 * @return bool
	 */
	public static function matches( $subject, array $patterns ) {
		foreach ( $patterns as $p ) {
			if ( false !== strpos( $p, '*' ) ) {
				$re = '#' . str_replace( '\*', '.*', preg_quote( $p, '#' ) ) . '#i';
				if ( preg_match( $re, $subject ) ) {
					return true;
				}
			} elseif ( false !== stripos( $subject, $p ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Signed token for Helix's own loopback measurements (valid 10 minutes).
	 *
	 * @param string $variant 'before' | 'after'.
	 * @return string
	 */
	public static function token( $variant ) {
		$exp = time() + 600;
		return $variant . '.' . $exp . '.' . substr( hash_hmac( 'sha256', 'helix-speed|' . $variant . '|' . $exp, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Verify a token, returning the variant or ''.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function verify_token( $token ) {
		$parts = explode( '.', (string) $token );
		if ( 3 !== count( $parts ) || ! in_array( $parts[0], array( 'before', 'after' ), true ) || (int) $parts[1] < time() ) {
			return '';
		}
		$want = substr( hash_hmac( 'sha256', 'helix-speed|' . $parts[0] . '|' . (int) $parts[1], wp_salt( 'auth' ) ), 0, 32 );
		return hash_equals( $want, $parts[2] ) ? $parts[0] : '';
	}
}
