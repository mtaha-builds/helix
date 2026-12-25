<?php
/**
 * Loopback and remote HTTP helper.
 *
 * @package Helix
 */

namespace Helix\Helpers;

use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around wp_remote_request() with a uniform result shape.
 */
class Http {

	/**
	 * Maximum response body size kept.
	 */
	const MAX_BODY = 2097152;

	/**
	 * Largest body stored in the per-scan transient cache.
	 */
	const MAX_CACHED_BODY = 1048576;

	/**
	 * Scan id used for caching (0 = no cross-step cache).
	 *
	 * @var int
	 */
	private $scan_id;

	/**
	 * In-memory cache for this request.
	 *
	 * @var array
	 */
	private static $memory = array();

	/**
	 * Constructor.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function __construct( $scan_id = 0 ) {
		$this->scan_id = (int) $scan_id;
	}

	/**
	 * Empty result shape.
	 *
	 * @param string $error Error code/message.
	 * @return array
	 */
	public static function empty_result( $error = '' ) {
		return array(
			'ok'      => false,
			'code'    => 0,
			'headers' => array(),
			'body'    => '',
			'time_ms' => 0.0,
			'ttfb_ms' => null,
			'error'   => (string) $error,
		);
	}

	/**
	 * Request a URL on this site.
	 *
	 * @param string $path Path relative to home_url(), or a full URL on this site.
	 * @param array  $args method, headers, body, timeout, authenticated, redirection, no_cache.
	 * @return array
	 */
	public function loopback_request( $path = '/', array $args = array() ) {
		$path = (string) $path;
		if ( preg_match( '#^https?://#i', $path ) ) {
			$url = $path;
		} else {
			$url = home_url( '/' . ltrim( $path, '/' ) );
		}
		$args['_loopback'] = true;
		return $this->request( $url, $args );
	}

	/**
	 * Static loopback helper (extension contract). Bypasses edge caches; 401/403 from host
	 * protection come back as a normal result (ok=false, code set) and must be tolerated.
	 *
	 * @param string $path Path or same-site URL.
	 * @param array  $args Args (see loopback_request()).
	 * @return array ok, code, headers, body, time_ms, ttfb_ms, error.
	 */
	public static function loopback( $path = '/', array $args = array() ) {
		$args['no_cache'] = isset( $args['no_cache'] ) ? $args['no_cache'] : true;
		return ( new self( 0 ) )->loopback_request( $path, $args );
	}

	/**
	 * Static external request helper (extension contract). Returns empty_result('external_disabled')
	 * unless the "external_checks" setting is on.
	 *
	 * @param string $url  URL.
	 * @param array  $args Args.
	 * @return array
	 */
	public static function external( $url, array $args = array() ) {
		return ( new self( 0 ) )->remote( $url, $args );
	}

	/**
	 * Whether this is a local/dev install.
	 *
	 * @return bool
	 */
	public static function is_local() {
		return Environment::is_local();
	}

	/**
	 * Whether the site runs on WordPress.com (Atomic / Business plans).
	 *
	 * @return bool
	 */
	public static function is_wpcom() {
		$wpcom = defined( 'IS_ATOMIC' ) || defined( 'WPCOMSH_VERSION' ) || defined( 'ATOMIC_SITE_ID' ) || defined( 'IS_WPCOM' );
		/**
		 * Filters WordPress.com detection.
		 *
		 * @param bool $wpcom Detected.
		 */
		return (bool) apply_filters( 'helix_is_wpcom', $wpcom );
	}

	/**
	 * Whether a URL points at this site's own host (home or site URL, same port).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_own_host( $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		$port = (int) wp_parse_url( (string) $url, PHP_URL_PORT );
		if ( '' === $host ) {
			return false;
		}
		foreach ( array( home_url( '/' ), site_url( '/' ) ) as $own ) {
			$own_host = strtolower( (string) wp_parse_url( $own, PHP_URL_HOST ) );
			$own_port = (int) wp_parse_url( $own, PHP_URL_PORT );
			if ( $own_host === $host && $own_port === $port ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Request an external URL (respects the "External reference checks" setting).
	 *
	 * @param string $url  URL.
	 * @param array  $args Args.
	 * @return array
	 */
	public function remote( $url, array $args = array() ) {
		if ( ! Settings::get( 'external_checks' ) ) {
			return self::empty_result( 'external_disabled' );
		}
		$args['_loopback'] = false;
		return $this->request( (string) $url, $args );
	}

	/**
	 * Perform a request.
	 *
	 * @param string $url  URL.
	 * @param array  $args Args.
	 * @return array
	 */
	private function request( $url, array $args ) {
		$method        = strtoupper( isset( $args['method'] ) ? (string) $args['method'] : 'GET' );
		$loopback      = ! empty( $args['_loopback'] );
		$authenticated = $loopback && ! empty( $args['authenticated'] ) && self::is_own_host( $url );
		$scheme        = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return self::empty_result( 'invalid_scheme' );
		}
		$use_cache     = ! isset( $args['no_cache'] ) || ! $args['no_cache'];
		$cache_key     = 'helix_http_' . md5( $this->scan_id . '|' . $method . '|' . $url . '|' . ( $authenticated ? 1 : 0 ) . '|' . ( isset( $args['body'] ) ? wp_json_encode( $args['body'] ) : '' ) );

		if ( $use_cache && isset( self::$memory[ $cache_key ] ) ) {
			return self::$memory[ $cache_key ];
		}
		if ( $use_cache && $this->scan_id > 0 ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['ok'] ) ) {
				self::$memory[ $cache_key ] = $cached;
				return $cached;
			}
		}

		$headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
		if ( $loopback ) {
			$headers['X-Helix-Scan'] = '1';
			$headers['Cache-Control']      = 'no-cache';
		}

		if ( $loopback ) {
			// Bypass edge/page caches (WordPress.com, Varnish, CDN): unique query arg per request.
			$url = add_query_arg( 'hlx_nc', wp_generate_password( 8, false ), $url );
		}

		$host       = (string) wp_parse_url( $url, PHP_URL_HOST );
		$local_host = Environment::is_local_host( $host ) || Environment::is_local();
		$request    = array(
			'method'              => $method,
			'timeout'             => isset( $args['timeout'] ) ? max( 1, (int) $args['timeout'] ) : 10,
			'redirection'         => isset( $args['redirection'] ) ? (int) $args['redirection'] : 3,
			'headers'             => $headers,
			'limit_response_size' => self::MAX_BODY,
			'user-agent'          => 'Helix/' . HELIX_VERSION . '; ' . home_url( '/' ),
		);
		if ( $loopback ) {
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			$request['sslverify'] = $local_host ? false : apply_filters( 'https_local_ssl_verify', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		}
		if ( isset( $args['body'] ) ) {
			$request['body'] = $args['body'];
		}
		if ( $authenticated ) {
			$cookies = array();
			foreach ( (array) $_COOKIE as $name => $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				if ( is_string( $value ) ) {
					$cookies[ (string) $name ] = wp_unslash( $value );
				}
			}
			$request['cookies'] = $cookies;
			// Never carry the admin's cookies across a redirect to another host.
			$request['redirection'] = 0;
		}
		if ( ! $loopback ) {
			// External requests: refuse private, loopback and reserved targets (also on redirects).
			$request['reject_unsafe_urls'] = true;
		}

		$ttfb     = null;
		$listener = static function ( $headers_ref, $info ) use ( &$ttfb ) {
			if ( is_array( $info ) && isset( $info['starttransfer_time'] ) && $info['starttransfer_time'] > 0 ) {
				$ttfb = round( (float) $info['starttransfer_time'] * 1000, 1 );
			}
		};
		add_action( 'requests-curl.after_request', $listener, 10, 2 );

		$start    = microtime( true );
		$response = wp_remote_request( $url, $request );
		if ( $authenticated ) {
			// Follow redirects by hand, and only while they stay on this site's own host.
			$hops = isset( $args['redirection'] ) ? max( 0, (int) $args['redirection'] ) : 3;
			while ( $hops > 0 && ! is_wp_error( $response ) ) {
				$status   = (int) wp_remote_retrieve_response_code( $response );
				$location = (string) wp_remote_retrieve_header( $response, 'location' );
				if ( $status < 300 || $status >= 400 || '' === $location ) {
					break;
				}
				$next = \WP_Http::make_absolute_url( $location, $url );
				if ( ! self::is_own_host( $next ) ) {
					break;
				}
				$url      = $next;
				$response = wp_remote_request( $url, $request );
				--$hops;
			}
		}
		$elapsed  = round( ( microtime( true ) - $start ) * 1000, 1 );

		remove_action( 'requests-curl.after_request', $listener, 10 );

		if ( is_wp_error( $response ) ) {
			$result            = self::empty_result( $response->get_error_message() );
			$result['time_ms'] = $elapsed;
		} else {
			$raw_headers = wp_remote_retrieve_headers( $response );
			$out_headers = array();
			if ( is_object( $raw_headers ) && method_exists( $raw_headers, 'getAll' ) ) {
				$raw_headers = $raw_headers->getAll();
			}
			foreach ( (array) $raw_headers as $name => $value ) {
				$out_headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
			}
			$code   = (int) wp_remote_retrieve_response_code( $response );
			$body   = (string) wp_remote_retrieve_body( $response );
			$result = array(
				'ok'      => $code >= 200 && $code < 400,
				'code'    => $code,
				'headers' => $out_headers,
				'body'    => strlen( $body ) > self::MAX_BODY ? substr( $body, 0, self::MAX_BODY ) : $body,
				'time_ms' => $elapsed,
				'ttfb_ms' => $ttfb,
				'error'   => '',
			);
		}

		if ( $use_cache ) {
			self::$memory[ $cache_key ] = $result;
			if ( $this->scan_id > 0 && strlen( $result['body'] ) <= self::MAX_CACHED_BODY ) {
				set_transient( $cache_key, $result, 15 * MINUTE_IN_SECONDS );
			}
		}
		return $result;
	}
}
