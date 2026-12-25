<?php
/**
 * Detects SEO plugins that already print meta tags / schema or run redirects.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

defined( 'ABSPATH' ) || exit;

/**
 * Detection is by constants and classes the plugins define, so it is cheap and works on any host.
 */
final class Conflicts {

	/**
	 * Cached result.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Every detected SEO plugin: [ id, name, meta, schema, redirects (bool: redirect module on) ].
	 *
	 * @return array
	 */
	public static function detect() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$out = array();
		if ( defined( 'WPSEO_VERSION' ) ) {
			$out[] = array(
				'id'        => 'yoast',
				'name'      => 'Yoast SEO',
				'redirects' => defined( 'WPSEO_PREMIUM_VERSION' ) || defined( 'WPSEO_PREMIUM_FILE' ),
			);
		}
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			$modules = get_option( 'rank_math_modules', array() );
			$out[]   = array(
				'id'        => 'rank-math',
				'name'      => 'Rank Math',
				'redirects' => is_array( $modules ) && in_array( 'redirections', $modules, true ),
			);
		}
		if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
			$out[] = array(
				'id'        => 'aioseo',
				'name'      => 'All in One SEO',
				'redirects' => defined( 'AIOSEO_REDIRECTS_VERSION' ),
			);
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			$out[] = array(
				'id'        => 'seopress',
				'name'      => 'SEOPress',
				'redirects' => defined( 'SEOPRESS_PRO_VERSION' ),
			);
		}
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) || function_exists( 'the_seo_framework' ) ) {
			$out[] = array(
				'id'        => 'tsf',
				'name'      => 'The SEO Framework',
				'redirects' => false,
			);
		}
		if ( class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) && \Jetpack::is_module_active( 'seo-tools' ) ) {
			$out[] = array(
				'id'        => 'jetpack-seo',
				'name'      => 'Jetpack SEO',
				'redirects' => false,
			);
		}
		if ( defined( 'REDIRECTION_VERSION' ) ) {
			$out[] = array(
				'id'          => 'redirection',
				'name'        => 'Redirection',
				'redirects'   => true,
				'redirect_only' => true,
			);
		}
		self::$cache = $out;
		return $out;
	}

	/**
	 * First plugin that prints meta tags and schema (redirect-only plugins excluded), or null.
	 *
	 * @return array|null
	 */
	public static function active() {
		foreach ( self::detect() as $p ) {
			if ( empty( $p['redirect_only'] ) ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * Plugins whose redirect module is on.
	 *
	 * @return array
	 */
	public static function redirect_plugins() {
		return array_values(
			array_filter(
				self::detect(),
				function ( $p ) {
					return ! empty( $p['redirects'] );
				}
			)
		);
	}
}
