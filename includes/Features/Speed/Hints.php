<?php
/**
 * Resource hints manager: preconnect, dns-prefetch, prefetch and preload.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

defined( 'ABSPATH' ) || exit;

/**
 * Hints are stored as a short list in the feature settings and printed only when the toolkit
 * applies to the request (live, or the admin preview).
 */
final class Hints {

	/**
	 * Allowed hint types.
	 */
	const TYPES = array( 'preconnect', 'dns-prefetch', 'prefetch', 'preload' );

	/**
	 * Allowed "as" values for preload / prefetch.
	 */
	const AS_VALUES = array( '', 'style', 'script', 'font', 'image', 'fetch', 'document' );

	/**
	 * Most hints kept (more than a handful hurts instead of helping).
	 */
	const MAX = 20;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'wp_resource_hints', array( __CLASS__, 'resource_hints' ), 20, 2 );
		add_action( 'wp_head', array( __CLASS__, 'preload_tags' ), 2 );
	}

	/**
	 * Clean a hint list from the settings or the REST body.
	 *
	 * @param array $raw Raw list.
	 * @return array[]
	 */
	public static function clean( array $raw ) {
		$out  = array();
		$seen = array();
		foreach ( $raw as $h ) {
			if ( ! is_array( $h ) ) {
				continue;
			}
			$type = isset( $h['type'] ) ? sanitize_key( $h['type'] ) : '';
			$href = isset( $h['href'] ) ? esc_url_raw( trim( (string) $h['href'] ), array( 'http', 'https' ) ) : '';
			if ( ! in_array( $type, self::TYPES, true ) || '' === $href ) {
				continue;
			}
			$as = isset( $h['as'] ) ? sanitize_key( $h['as'] ) : '';
			$as = in_array( $as, self::AS_VALUES, true ) ? $as : '';
			if ( 'preload' === $type && '' === $as ) {
				continue; // Preload without "as" is ignored by browsers and wastes a request.
			}
			if ( in_array( $type, array( 'preconnect', 'dns-prefetch' ), true ) ) {
				$p    = wp_parse_url( $href );
				$href = ( isset( $p['scheme'] ) ? $p['scheme'] : 'https' ) . '://' . ( isset( $p['host'] ) ? $p['host'] : '' ) . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' );
				$as   = '';
			}
			$key = $type . '|' . $href;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'type'        => $type,
				'href'        => $href,
				'as'          => $as,
				'crossorigin' => ! empty( $h['crossorigin'] ) && 'false' !== $h['crossorigin'] && '0' !== (string) $h['crossorigin'],
			);
			if ( count( $out ) >= self::MAX ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether hints apply to this request.
	 *
	 * @return bool
	 */
	private static function active() {
		$mode = Opt::mode();
		return 'live' === $mode || 'preview' === $mode;
	}

	/**
	 * Add preconnect / dns-prefetch / prefetch through core's resource hints.
	 *
	 * @param array  $urls Hints.
	 * @param string $rel  Relation.
	 * @return array
	 */
	public static function resource_hints( $urls, $rel ) {
		if ( ! self::active() || 'preload' === $rel ) {
			return $urls;
		}
		foreach ( Opt::hints() as $h ) {
			if ( $h['type'] !== $rel ) {
				continue;
			}
			$item = array( 'href' => $h['href'] );
			if ( $h['crossorigin'] ) {
				$item['crossorigin'] = 'anonymous';
			}
			if ( '' !== $h['as'] ) {
				$item['as'] = $h['as'];
			}
			$urls[] = $item;
		}
		return $urls;
	}

	/**
	 * Print preload links early in the head.
	 *
	 * @return void
	 */
	public static function preload_tags() {
		if ( ! self::active() ) {
			return;
		}
		foreach ( Opt::hints() as $h ) {
			if ( 'preload' !== $h['type'] ) {
				continue;
			}
			$type = '';
			if ( 'font' === $h['as'] && preg_match( '#\.(woff2?|ttf|otf)(\?|$)#i', $h['href'], $m ) ) {
				$map  = array(
					'woff2' => 'font/woff2',
					'woff'  => 'font/woff',
					'ttf'   => 'font/ttf',
					'otf'   => 'font/otf',
				);
				$type = isset( $map[ strtolower( $m[1] ) ] ) ? $map[ strtolower( $m[1] ) ] : '';
			}
			printf(
				'<link rel="preload" href="%1$s" as="%2$s"%3$s%4$s>' . "\n",
				esc_url( $h['href'] ),
				esc_attr( $h['as'] ),
				'' !== $type ? ' type="' . esc_attr( $type ) . '"' : '',
				( $h['crossorigin'] || 'font' === $h['as'] ) ? ' crossorigin' : ''
			);
		}
	}

	/**
	 * Suggestions from the home page markup: third-party origins used by styles, scripts and
	 * fonts (candidates for preconnect). Read-only.
	 *
	 * @param string $html HTML.
	 * @return array[] { type, href, reason }
	 */
	public static function suggest( $html ) {
		$site    = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$origins = array();
		if ( preg_match_all( '#<(?:script|link)\b[^>]*(?:src|href)\s*=\s*["\'](https?:)?//([^/"\']+)#i', (string) $html, $m ) ) {
			foreach ( $m[2] as $i => $host ) {
				$host = strtolower( $host );
				if ( $host === $site || isset( $origins[ $host ] ) ) {
					continue;
				}
				$origins[ $host ] = ( $m[1][ $i ] ? rtrim( $m[1][ $i ], ':' ) : 'https' ) . '://' . $host;
			}
		}
		$have = array();
		foreach ( Opt::hints() as $h ) {
			$have[ $h['href'] ] = true;
		}
		$out = array();
		foreach ( $origins as $host => $origin ) {
			if ( isset( $have[ $origin ] ) ) {
				continue;
			}
			$out[] = array(
				'type'        => 'preconnect',
				'href'        => $origin,
				'crossorigin' => false !== strpos( $host, 'fonts.gstatic' ),
				'reason'      => __( 'Files load from this address on the home page.', 'helix' ),
			);
			if ( count( $out ) >= 8 ) {
				break;
			}
		}
		return $out;
	}
}
