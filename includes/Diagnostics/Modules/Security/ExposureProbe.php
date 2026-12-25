<?php
/**
 * Loopback exposure probes shared by the Security and Files modules.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Security;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;

/**
 * Requests URLs on the site itself (never with the admin's cookies) and reports whether the
 * response proves that something is exposed. A probe is only "exposed" when the status code
 * is 200/206 AND the body carries a content signature, so soft-404 pages never count.
 */
final class ExposureProbe {

	/**
	 * Timeout of one probe request in seconds.
	 */
	const TIMEOUT = 5;

	/**
	 * Request a path on this site: HEAD first (cheap), GET when HEAD suggests content.
	 *
	 * @param ScanContext $ctx  Scan context.
	 * @param string      $path Path relative to home_url(), with leading slash.
	 * @param array       $opts get_only (bool), method (GET|POST), body, headers, range (bool), redirection (int).
	 * @return array{tested:bool,code:int,head_code:int,body:string,headers:array,location:string,error:string,time_ms:float,method:string}
	 */
	public static function fetch( ScanContext $ctx, $path, array $opts = array() ) {
		$http        = $ctx->http();
		$redirection = isset( $opts['redirection'] ) ? (int) $opts['redirection'] : 0;
		$headers     = isset( $opts['headers'] ) && is_array( $opts['headers'] ) ? $opts['headers'] : array();
		$method      = isset( $opts['method'] ) ? strtoupper( (string) $opts['method'] ) : 'GET';
		$get_only    = ! empty( $opts['get_only'] ) || 'GET' !== $method;
		$time        = 0.0;
		$head_code   = 0;

		if ( ! $get_only ) {
			$head      = $http->loopback_request(
				$path,
				array(
					'method'      => 'HEAD',
					'timeout'     => self::TIMEOUT,
					'redirection' => $redirection,
					'headers'     => $headers,
				)
			);
			$time     += (float) $head['time_ms'];
			$head_code = (int) $head['code'];
			if ( 0 === $head_code ) {
				return self::shape( $head, 'HEAD', $head_code, $time, false );
			}
			// 405/501 = HEAD not supported; 200/206 = there is content to verify.
			if ( ! in_array( $head_code, array( 200, 206, 405, 501 ), true ) ) {
				return self::shape( $head, 'HEAD', $head_code, $time, true );
			}
		}

		if ( ! empty( $opts['range'] ) ) {
			$headers['Range'] = 'bytes=0-8191';
		}
		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => $redirection,
			'headers'     => $headers,
		);
		if ( isset( $opts['body'] ) ) {
			$args['body'] = $opts['body'];
		}
		$get   = $http->loopback_request( $path, $args );
		$time += (float) $get['time_ms'];
		return self::shape( $get, $method, $head_code, $time, 0 !== (int) $get['code'] );
	}

	/**
	 * Normalise an Http result.
	 *
	 * @param array  $r         Http result.
	 * @param string $method    Method of the final request.
	 * @param int    $head_code HEAD status (0 when not sent).
	 * @param float  $time      Total time.
	 * @param bool   $tested    Whether the server answered.
	 * @return array
	 */
	private static function shape( array $r, $method, $head_code, $time, $tested ) {
		$headers = isset( $r['headers'] ) && is_array( $r['headers'] ) ? $r['headers'] : array();
		return array(
			'tested'    => (bool) $tested,
			'code'      => (int) $r['code'],
			'head_code' => (int) $head_code,
			'body'      => 'HEAD' === $method ? '' : (string) $r['body'],
			'headers'   => $headers,
			'location'  => isset( $headers['location'] ) ? (string) $headers['location'] : '',
			'error'     => (string) $r['error'],
			'time_ms'   => round( (float) $time, 1 ),
			'method'    => (string) $method,
		);
	}

	/**
	 * Whether a status code carries content.
	 *
	 * @param int $code Status.
	 * @return bool
	 */
	public static function has_content( $code ) {
		return in_array( (int) $code, array( 200, 206 ), true );
	}

	/**
	 * Whether a body looks like an HTML page.
	 *
	 * @param string $body Body.
	 * @return bool
	 */
	public static function looks_like_html( $body ) {
		$head = strtolower( substr( ltrim( (string) $body ), 0, 512 ) );
		return 0 === strpos( $head, '<!doctype html' ) || false !== strpos( $head, '<html' ) || false !== strpos( $head, '<head' );
	}

	/**
	 * Short, redacted summary of a probe for the UI (never the body itself).
	 *
	 * @param string $path Path tested.
	 * @param array  $r    fetch() result.
	 * @return array
	 */
	public static function summary( $path, array $r ) {
		$location = '';
		if ( '' !== $r['location'] ) {
			$parsed   = wp_parse_url( $r['location'] );
			$location = ( isset( $parsed['path'] ) ? $parsed['path'] : '/' ) . ( isset( $parsed['query'] ) ? '?' . $parsed['query'] : '' );
		}
		return array(
			'path'     => (string) $path,
			'method'   => $r['method'],
			'code'     => $r['code'],
			'location' => $location,
			'time_ms'  => $r['time_ms'],
			'error'    => '' !== $r['error'] ? self::short_error( $r['error'] ) : '',
		);
	}

	/**
	 * Shorten a transport error.
	 *
	 * @param string $error Error.
	 * @return string
	 */
	public static function short_error( $error ) {
		$error = (string) $error;
		return strlen( $error ) > 160 ? substr( $error, 0, 157 ) . '...' : $error;
	}

	/**
	 * URL path (relative to home_url()) of an absolute file path inside ABSPATH, or '' when
	 * the file is not inside the document root of this install.
	 *
	 * @param string $abs Absolute path.
	 * @return string
	 */
	public static function url_path_for_file( $abs ) {
		$rel = Environment::relative_path( $abs );
		if ( '' === $rel || 0 === strpos( $rel, '[outside-root]' ) || '.' === $rel ) {
			return '';
		}
		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$site_path = (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH );
		// WordPress in a sub-directory of the home URL (site_url = home_url/wp).
		$prefix = '';
		if ( strlen( $site_path ) > strlen( $home_path ) && 0 === strpos( $site_path, $home_path ) ) {
			$prefix = substr( $site_path, strlen( $home_path ) );
		}
		return '/' . ltrim( $prefix . $rel, '/' );
	}
}
