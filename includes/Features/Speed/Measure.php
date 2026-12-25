<?php
/**
 * Before / after page weight measurements.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Two same-site requests per measurement: "before" (a signed token switches every Helix speed
 * option off for that one request) and "after" (a signed token applies the saved options as in
 * the preview). Page weight is estimated from the HTML plus the size on disk of local CSS, JS and
 * eager images it references; third-party files are counted as requests only.
 */
final class Measure {

	/**
	 * Rows kept.
	 */
	const KEEP = 500;

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_speed_results';
	}

	/**
	 * Measure one same-site URL.
	 *
	 * @param string $url URL.
	 * @return array|\WP_Error { batch, before, after }
	 */
	public static function run( $url ) {
		$url = esc_url_raw( (string) $url, array( 'http', 'https' ) );
		// Same host and port as the site (no requests to other ports or hosts).
		if ( '' === $url || ! Http::is_own_host( $url ) ) {
			return new \WP_Error( 'helix_speed_url', __( 'Enter an address on this site.', 'helix' ), array( 'status' => 400 ) );
		}
		$batch = strtolower( wp_generate_password( 12, false ) );
		$out   = array( 'batch' => $batch );
		foreach ( array( 'before', 'after' ) as $variant ) {
			$res = Http::loopback(
				add_query_arg( Opt::TOKEN_ARG, Opt::token( $variant ), $url ),
				array(
					'timeout'     => 20,
					'redirection' => 2,
				)
			);
			if ( empty( $res['ok'] ) && empty( $res['body'] ) ) {
				$code = isset( $res['code'] ) ? (int) $res['code'] : 0;
				if ( 401 === $code || 403 === $code ) {
					return new \WP_Error( 'helix_speed_blocked', __( 'The host blocked Helix\'s test request (401/403). The page itself may be fine; try again later or measure another page.', 'helix' ), array( 'status' => 502 ) );
				}
				/* translators: %s: error */
				return new \WP_Error( 'helix_speed_fetch', sprintf( __( 'Could not load the page: %s', 'helix' ), isset( $res['error'] ) && $res['error'] ? $res['error'] : (string) $code ), array( 'status' => 502 ) );
			}
			$out[ $variant ] = self::record( $batch, $url, $variant, $res );
		}
		self::trim();
		return $out;
	}

	/**
	 * Analyse and store one response.
	 *
	 * @param string $batch   Batch.
	 * @param string $url     URL.
	 * @param string $variant Variant.
	 * @param array  $res     Http result.
	 * @return array Row.
	 */
	private static function record( $batch, $url, $variant, array $res ) {
		global $wpdb;
		$html  = (string) $res['body'];
		$inv   = Html::inventory( $html );
		$bytes = strlen( $html );
		$reqs  = 1;
		$seen  = array();
		foreach ( $inv['assets'] as $a ) {
			list( $kind, $src, $lazy ) = $a;
			$src = html_entity_decode( (string) $src, ENT_QUOTES );
			if ( isset( $seen[ $src ] ) ) {
				continue;
			}
			$seen[ $src ] = true;
			if ( $lazy ) {
				continue; // Not downloaded on first view.
			}
			++$reqs;
			$bytes += self::local_size( $src );
		}
		$row = array(
			'batch'        => $batch,
			'url'          => substr( $url, 0, 255 ),
			'variant'      => $variant,
			'http_code'    => (int) $res['code'],
			'html_bytes'   => strlen( $html ),
			'total_bytes'  => $bytes,
			'requests'     => min( 65535, $reqs ),
			'scripts'      => $inv['scripts'],
			'blocking'     => $inv['blocking'],
			'styles'       => $inv['styles'],
			'images'       => $inv['images'],
			'lazy_images'  => $inv['lazy_images'],
			'ttfb_ms'      => (int) ( isset( $res['ttfb_ms'] ) ? $res['ttfb_ms'] : 0 ),
			'time_ms'      => (int) ( isset( $res['time_ms'] ) ? $res['time_ms'] : 0 ),
			'cache_header' => substr( self::cache_header( isset( $res['headers'] ) ? (array) $res['headers'] : array() ), 0, 120 ),
			'created_by'   => get_current_user_id(),
			'created_at'   => gmdate( 'Y-m-d H:i:s' ),
		);
		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row['id'] = (int) $wpdb->insert_id;
		return self::shape( $row );
	}

	/**
	 * Size on disk of a local asset (follows the CDN host back to the site), 0 if unknown.
	 *
	 * @param string $src Src.
	 * @return int
	 */
	private static function local_size( $src ) {
		$cdn = Cdn::host();
		if ( '' !== $cdn && false !== stripos( $src, '//' . $cdn ) ) {
			$src = preg_replace( '#//' . preg_quote( $cdn, '#' ) . '#i', '//' . wp_parse_url( site_url(), PHP_URL_HOST ), $src );
		}
		$path = Assets::local_path( $src );
		return '' !== $path ? (int) @filesize( $path ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Cache-related response header summary ('' when none).
	 *
	 * @param array $headers Headers.
	 * @return string
	 */
	public static function cache_header( array $headers ) {
		$out = array();
		foreach ( array( 'x-helix-cache', 'x-cache', 'cf-cache-status', 'x-litespeed-cache', 'x-proxy-cache', 'x-nginx-cache', 'x-fastcgi-cache', 'x-ac', 'x-sucuri-cache', 'x-wpe-cached', 'x-kinsta-cache', 'x-cache-status' ) as $h ) {
			foreach ( $headers as $k => $v ) {
				if ( strtolower( (string) $k ) === $h ) {
					$out[] = $h . ': ' . ( is_array( $v ) ? implode( ',', $v ) : (string) $v );
				}
			}
		}
		return implode( '; ', $out );
	}

	/**
	 * Recent batches (before + after pairs).
	 *
	 * @param int $limit Pairs.
	 * @return array[]
	 */
	public static function recent( $limit = 20 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit * 2 ), ARRAY_A );
		$pairs = array();
		foreach ( (array) $rows as $r ) {
			$b = $r['batch'];
			if ( ! isset( $pairs[ $b ] ) ) {
				$pairs[ $b ] = array(
					'batch'      => $b,
					'url'        => $r['url'],
					'created_at' => mysql_to_rfc3339( $r['created_at'] ),
					'before'     => null,
					'after'      => null,
				);
			}
			$pairs[ $b ][ 'after' === $r['variant'] ? 'after' : 'before' ] = self::shape( $r );
		}
		return array_values(
			array_filter(
				$pairs,
				static function ( $p ) {
					return $p['before'] && $p['after'];
				}
			)
		);
	}

	/**
	 * Latest "before" row for a URL path ('' = home), or null.
	 *
	 * @return array|null
	 */
	public static function latest_home() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE variant = 'before' AND url = %s ORDER BY id DESC LIMIT 1", home_url( '/' ) ), ARRAY_A );
		return $row ? self::shape( $row ) : null;
	}

	/**
	 * Public shape.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	private static function shape( array $r ) {
		$ints = array( 'id', 'http_code', 'html_bytes', 'total_bytes', 'requests', 'scripts', 'blocking', 'styles', 'images', 'lazy_images', 'ttfb_ms', 'time_ms' );
		$out  = array(
			'variant'      => $r['variant'],
			'url'          => $r['url'],
			'cache_header' => isset( $r['cache_header'] ) ? $r['cache_header'] : '',
			'created_at'   => isset( $r['created_at'] ) ? mysql_to_rfc3339( $r['created_at'] ) : '',
		);
		foreach ( $ints as $k ) {
			$out[ $k ] = isset( $r[ $k ] ) ? (int) $r[ $k ] : 0;
		}
		return $out;
	}

	/**
	 * Keep the newest rows only.
	 *
	 * @return void
	 */
	private static function trim() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$cut = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", self::KEEP ) );
		if ( $cut > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Delete all measurements.
	 *
	 * @return void
	 */
	public static function clear() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}
}
