<?php
/**
 * Installed components (core, plugins, themes) with the slug + version sent to the feed.
 *
 * @package Helix
 */

namespace Helix\Features\Vulnerabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the component list. Only slugs and versions ever leave the site.
 */
class Inventory {

	/**
	 * Slug pattern accepted by the feeds (wordpress.org style).
	 */
	const SLUG_RE = '/^[a-z0-9][a-z0-9._\-]{0,189}$/';

	/**
	 * Version pattern.
	 */
	const VERSION_RE = '/^[0-9A-Za-z.\-+_]{1,50}$/';

	/**
	 * Components.
	 *
	 * @return array{items:array,skipped:array} items: [ type, slug, name, version, active, file ].
	 */
	public static function components() {
		global $wp_version;
		$cfg     = Feature::config();
		$exclude = array_filter( array_map( 'trim', explode( ',', strtolower( (string) $cfg['exclude'] ) ) ) );
		$items   = array();
		$skipped = array();

		$items[] = array(
			'type'    => 'core',
			'slug'    => 'wordpress',
			'name'    => 'WordPress',
			'version' => (string) $wp_version,
			'active'  => true,
			'file'    => '',
		);

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( (array) get_plugins() as $file => $data ) {
			$slug = false !== strpos( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' );
			$slug = strtolower( (string) $slug );
			$name = isset( $data['Name'] ) ? (string) $data['Name'] : $slug;
			if ( self::is_helix( $file ) ) {
				continue;
			}
			$reason = self::skip_reason( $slug, isset( $data['Version'] ) ? (string) $data['Version'] : '', isset( $data['UpdateURI'] ) ? (string) $data['UpdateURI'] : '', $exclude );
			if ( $reason ) {
				$skipped[] = array(
					'type'   => 'plugin',
					'slug'   => $slug,
					'name'   => $name,
					'reason' => $reason,
				);
				continue;
			}
			$items[] = array(
				'type'    => 'plugin',
				'slug'    => $slug,
				'name'    => $name,
				'version' => (string) $data['Version'],
				'active'  => in_array( $file, $active, true ),
				'file'    => (string) $file,
			);
		}

		$stylesheet = get_stylesheet();
		$template   = get_template();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$slug = strtolower( (string) $slug );
			$name = (string) $theme->get( 'Name' );
			$ver  = (string) $theme->get( 'Version' );
			$uri  = (string) $theme->get( 'UpdateURI' );
			$reason = self::skip_reason( $slug, $ver, $uri, $exclude );
			if ( $reason ) {
				$skipped[] = array(
					'type'   => 'theme',
					'slug'   => $slug,
					'name'   => $name,
					'reason' => $reason,
				);
				continue;
			}
			$items[] = array(
				'type'    => 'theme',
				'slug'    => $slug,
				'name'    => $name,
				'version' => $ver,
				'active'  => $slug === $stylesheet || $slug === $template,
				'file'    => '',
			);
		}
		return array(
			'items'   => $items,
			'skipped' => $skipped,
		);
	}

	/**
	 * Whether a plugin file is Helix itself.
	 *
	 * @param string $file Plugin file.
	 * @return bool
	 */
	private static function is_helix( $file ) {
		return defined( 'HELIX_FILE' ) && plugin_basename( HELIX_FILE ) === $file;
	}

	/**
	 * Why a component is not sent to the feed ('' = it is sent).
	 *
	 * @param string $slug    Slug.
	 * @param string $version Version.
	 * @param string $uri     Update URI header.
	 * @param array  $exclude Excluded slugs.
	 * @return string
	 */
	private static function skip_reason( $slug, $version, $uri, array $exclude ) {
		if ( in_array( $slug, $exclude, true ) ) {
			return 'excluded';
		}
		if ( ! preg_match( self::SLUG_RE, $slug ) ) {
			return 'invalid_slug';
		}
		if ( '' === $version || ! preg_match( self::VERSION_RE, $version ) ) {
			return 'no_version';
		}
		if ( '' !== $uri && false === strpos( $uri, 'wordpress.org' ) && false === strpos( $uri, 'w.org' ) ) {
			// The author declared the component is not distributed on wordpress.org (custom code):
			// its name is not sent anywhere.
			return 'private';
		}
		return '';
	}

	/**
	 * Map plugin directory => version (for integrity baselines).
	 *
	 * @return array
	 */
	public static function plugin_versions() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = array();
		foreach ( (array) get_plugins() as $file => $data ) {
			$dir         = false !== strpos( $file, '/' ) ? dirname( $file ) : $file;
			$out[ $dir ] = isset( $data['Version'] ) ? (string) $data['Version'] : '';
		}
		return $out;
	}

	/**
	 * Map theme directory => version.
	 *
	 * @return array
	 */
	public static function theme_versions() {
		$out = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$out[ (string) $slug ] = (string) $theme->get( 'Version' );
		}
		return $out;
	}
}
