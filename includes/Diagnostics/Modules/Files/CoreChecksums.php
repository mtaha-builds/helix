<?php
/**
 * Official WordPress core checksums.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Files;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\ScanContext;

/**
 * Fetches and caches md5 checksums of core files from api.wordpress.org (the same public
 * endpoint WordPress core uses). Only called when "External reference checks" are allowed.
 */
final class CoreChecksums {

	/**
	 * Transient lifetime.
	 */
	const TTL = 43200;

	/**
	 * Checksums for the running version, excluding wp-content/ entries.
	 *
	 * @param ScanContext $ctx Context.
	 * @return array{ok:bool,checksums:array,version:string,locale:string,fallback:bool,error:string}
	 */
	public static function get( ScanContext $ctx ) {
		return $ctx->cache(
			'files.core_checksums',
			static function () use ( $ctx ) {
				return self::load( $ctx );
			}
		);
	}

	/**
	 * Load from cache or the API.
	 *
	 * @param ScanContext $ctx Context.
	 * @return array
	 */
	private static function load( ScanContext $ctx ) {
		global $wp_version;
		$version = (string) $wp_version;
		$locale  = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
		$out     = array(
			'ok'        => false,
			'checksums' => array(),
			'version'   => $version,
			'locale'    => $locale,
			'fallback'  => false,
			'error'     => '',
		);
		if ( ! $ctx->external_allowed() ) {
			$out['error'] = 'external_disabled';
			return $out;
		}

		$tries = array_values( array_unique( array( $locale, 'en_US' ) ) );
		foreach ( $tries as $try ) {
			$key    = 'helix_core_sums_' . md5( $version . '|' . $try );
			$cached = get_site_transient( $key );
			if ( is_array( $cached ) && ! empty( $cached ) ) {
				$out['ok']        = true;
				$out['checksums'] = $cached;
				$out['locale']    = $try;
				$out['fallback']  = $try !== $locale;
				return $out;
			}
			$url = add_query_arg(
				array(
					'version' => $version,
					'locale'  => $try,
				),
				'https://api.wordpress.org/core/checksums/1.0/'
			);
			$r   = $ctx->http()->remote(
				$url,
				array(
					'timeout'  => 10,
					'no_cache' => true,
				)
			);
			if ( 200 !== (int) $r['code'] ) {
				$out['error'] = '' !== $r['error'] ? (string) $r['error'] : 'HTTP ' . (int) $r['code'];
				if ( 0 === (int) $r['code'] ) {
					return $out; // Network problem: do not retry another locale.
				}
				continue;
			}
			$json = json_decode( (string) $r['body'], true );
			if ( ! is_array( $json ) || empty( $json['checksums'] ) || ! is_array( $json['checksums'] ) ) {
				$out['error'] = 'not_published';
				continue;
			}
			$sums = array();
			foreach ( $json['checksums'] as $file => $md5 ) {
				$file = (string) $file;
				if ( 0 === strpos( $file, 'wp-content/' ) || ! is_string( $md5 ) || ! preg_match( '/^[0-9a-f]{32}$/', $md5 ) ) {
					continue;
				}
				$sums[ $file ] = $md5;
			}
			if ( empty( $sums ) ) {
				$out['error'] = 'not_published';
				continue;
			}
			ksort( $sums, SORT_STRING );
			set_site_transient( $key, $sums, self::TTL );
			$out['ok']        = true;
			$out['checksums'] = $sums;
			$out['locale']    = $try;
			$out['fallback']  = $try !== $locale;
			$out['error']     = '';
			return $out;
		}
		return $out;
	}
}
