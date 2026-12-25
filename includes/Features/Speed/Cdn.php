<?php
/**
 * CDN hostname validation.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

defined( 'ABSPATH' ) || exit;

/**
 * The owner's own CDN (pull zone). Helix only rewrites URLs; it never contacts the CDN.
 */
final class Cdn {

	/**
	 * Sanitise a hostname typed by the owner ("https://cdn.example.com/" → "cdn.example.com").
	 *
	 * @param string $value Value.
	 * @return string '' when invalid.
	 */
	public static function sanitize_host( $value ) {
		$value = trim( strtolower( (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( false === strpos( $value, '//' ) ) {
			$value = '//' . $value;
		}
		$host = (string) wp_parse_url( $value, PHP_URL_HOST );
		$port = wp_parse_url( $value, PHP_URL_PORT );
		if ( ! preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host ) ) {
			return '';
		}
		return $host . ( $port ? ':' . (int) $port : '' );
	}

	/**
	 * Active CDN host ('' when unset, invalid, or equal to the site host).
	 *
	 * @return string
	 */
	public static function host() {
		$host = self::sanitize_host( (string) Opt::get( 'cdn_host' ) );
		$site = strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) );
		return $host === $site ? '' : $host;
	}
}
