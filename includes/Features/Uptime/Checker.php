<?php
/**
 * Network probes: DNS, HTTP (in parallel) and TLS certificate expiry.
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

defined( 'ABSPATH' ) || exit;

/**
 * Every probe goes only to public addresses (SSRF guard); redirects are not followed
 * blindly: a 3xx counts as "up", and keyword checks follow redirects with wp_safe_remote_get().
 */
final class Checker {

	/**
	 * Largest body read for keyword checks.
	 */
	const MAX_BYTES = 524288;

	/**
	 * User agent (disclosed in the UI).
	 *
	 * @return string
	 */
	public static function user_agent() {
		return 'Helix uptime monitor (WordPress; +' . home_url( '/' ) . ')';
	}

	/**
	 * Validate a URL and resolve its host.
	 *
	 * @param string $url URL.
	 * @return array ok (bool), cause (dns|unsafe|error), error (string), ips (string[])
	 */
	public static function resolve( $url ) {
		$p = wp_parse_url( (string) $url );
		if ( ! is_array( $p ) || empty( $p['host'] ) || empty( $p['scheme'] ) || ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return array(
				'ok'    => false,
				'cause' => 'error',
				'error' => __( 'Not a valid http or https address.', 'helix' ),
				'ips'   => array(),
			);
		}
		$host = strtolower( trim( $p['host'], '[]' ) );
		$ips  = array();
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips[] = $host;
		} else {
			$v4 = gethostbynamel( $host );
			if ( is_array( $v4 ) ) {
				$ips = $v4;
			}
			if ( ! $ips && function_exists( 'dns_get_record' ) && defined( 'DNS_AAAA' ) ) {
				$v6 = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				foreach ( (array) $v6 as $rec ) {
					if ( ! empty( $rec['ipv6'] ) ) {
						$ips[] = $rec['ipv6'];
					}
				}
			}
		}
		if ( ! $ips ) {
			return array(
				'ok'    => false,
				'cause' => 'dns',
				/* translators: %s: host name */
				'error' => sprintf( __( 'The domain %s does not resolve (DNS).', 'helix' ), $host ),
				'ips'   => array(),
			);
		}
		$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		/**
		 * Allow private addresses (for example a monitoring hub inside a private network).
		 *
		 * @param bool   $allow Allow.
		 * @param string $host  Host.
		 */
		$allow_private = (bool) apply_filters( 'helix_uptime_allow_private', $host === $own, $host );
		if ( ! $allow_private ) {
			/**
			 * Ports Helix may contact on other hosts (same idea as core's http_allowed_safe_ports).
			 *
			 * @param int[]  $ports Ports.
			 * @param string $host  Host.
			 */
			$ports = array_map( 'intval', (array) apply_filters( 'helix_uptime_allowed_ports', array( 80, 443, 8080, 8443 ), $host ) );
			$port  = ! empty( $p['port'] ) ? (int) $p['port'] : ( 'https' === strtolower( $p['scheme'] ) ? 443 : 80 );
			if ( ! in_array( $port, $ports, true ) ) {
				return array(
					'ok'    => false,
					'cause' => 'unsafe',
					/* translators: %d: port number */
					'error' => sprintf( __( 'Port %d is not allowed. Use the standard web ports (80, 443, 8080 or 8443).', 'helix' ), $port ),
					'ips'   => $ips,
				);
			}
			foreach ( $ips as $ip ) {
				if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
					return array(
						'ok'    => false,
						'cause' => 'unsafe',
						'error' => __( 'The address points to a private or reserved network, which Helix does not contact.', 'helix' ),
						'ips'   => $ips,
					);
				}
			}
		}
		return array(
			'ok'    => true,
			'cause' => 'ok',
			'error' => '',
			'ips'   => $ips,
		);
	}

	/**
	 * Probe many monitors at once.
	 *
	 * @param array $monitors Monitor rows.
	 * @param int   $timeout  Seconds.
	 * @return array id => { at, ok, code, ms, cause, detail, dns_ok }
	 */
	public static function probe_many( array $monitors, $timeout ) {
		$timeout  = max( 3, min( 30, (int) $timeout ) );
		$results  = array();
		$requests = array();
		$timings  = array();
		foreach ( $monitors as $m ) {
			$id  = (int) $m['id'];
			$dns = self::resolve( $m['url'] );
			if ( ! $dns['ok'] ) {
				$results[ $id ] = array(
					'at'     => time(),
					'ok'     => false,
					'code'   => 0,
					'ms'     => 0,
					'cause'  => $dns['cause'],
					'detail' => $dns['error'],
					'dns_ok' => 'dns' !== $dns['cause'],
				);
				continue;
			}
			$requests[ $id ] = $m;
		}
		if ( ! $requests ) {
			return $results;
		}

		$raw = self::fetch_parallel( $requests, $timeout, $timings );
		foreach ( $requests as $id => $m ) {
			$r       = isset( $raw[ $id ] ) ? $raw[ $id ] : array(
				'code'  => 0,
				'error' => 'No response',
				'body'  => '',
			);
			$keyword = (string) $m['keyword'];
			$mode    = (string) $m['keyword_mode'];
			// Keyword checks need the final page: follow redirects safely (one sequential request).
			if ( '' !== $keyword && 'none' !== $mode && $r['code'] >= 300 && $r['code'] < 400 ) {
				$start = microtime( true );
				$res   = wp_safe_remote_get(
					$m['url'],
					array(
						'timeout'             => $timeout,
						'redirection'         => 5,
						'user-agent'          => self::user_agent(),
						'limit_response_size' => self::MAX_BYTES,
						'headers'             => array( 'Cache-Control' => 'no-cache' ),
					)
				);
				$timings[ $id ] = (int) round( ( microtime( true ) - $start ) * 1000 );
				$r              = is_wp_error( $res ) ? array(
					'code'  => 0,
					'error' => $res->get_error_message(),
					'body'  => '',
				) : array(
					'code'  => (int) wp_remote_retrieve_response_code( $res ),
					'error' => '',
					'body'  => (string) wp_remote_retrieve_body( $res ),
				);
			}
			$c              = Logic::classify(
				array(
					'code'         => $r['code'],
					'error'        => $r['error'],
					'body'         => $r['body'],
					'keyword'      => 'none' === $mode ? '' : $keyword,
					'keyword_mode' => $mode,
				)
			);
			$results[ $id ] = array(
				'at'     => time(),
				'ok'     => $c['ok'],
				'code'   => (int) $r['code'],
				'ms'     => isset( $timings[ $id ] ) ? (int) $timings[ $id ] : 0,
				'cause'  => $c['cause'],
				'detail' => $c['detail'],
				'dns_ok' => true,
			);
		}
		return $results;
	}

	/**
	 * Parallel GET requests through the Requests library bundled with WordPress.
	 *
	 * @param array $monitors id => row.
	 * @param int   $timeout  Timeout.
	 * @param array $timings  Out: id => ms.
	 * @return array id => { code, error, body }
	 */
	private static function fetch_parallel( array $monitors, $timeout, array &$timings ) {
		$class = class_exists( '\WpOrg\Requests\Requests' ) ? '\WpOrg\Requests\Requests' : ( class_exists( '\Requests' ) ? '\Requests' : '' );
		$hooks = class_exists( '\WpOrg\Requests\Hooks' ) ? '\WpOrg\Requests\Hooks' : ( class_exists( '\Requests_Hooks' ) ? '\Requests_Hooks' : '' );
		$out   = array();
		if ( '' === $class || '' === $hooks ) {
			foreach ( $monitors as $id => $m ) {
				$start          = microtime( true );
				$res            = wp_safe_remote_get(
					$m['url'],
					array(
						'timeout'             => $timeout,
						'redirection'         => 0,
						'user-agent'          => self::user_agent(),
						'limit_response_size' => self::MAX_BYTES,
					)
				);
				$timings[ $id ] = (int) round( ( microtime( true ) - $start ) * 1000 );
				$out[ $id ]     = is_wp_error( $res ) ? array(
					'code'  => 0,
					'error' => $res->get_error_message(),
					'body'  => '',
				) : array(
					'code'  => (int) wp_remote_retrieve_response_code( $res ),
					'error' => '',
					'body'  => (string) wp_remote_retrieve_body( $res ),
				);
			}
			return $out;
		}
		$verify   = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		$requests = array();
		$started  = microtime( true );
		foreach ( $monitors as $id => $m ) {
			$h = new $hooks();
			$h->register(
				'curl.after_request',
				function ( $headers, $info = null ) use ( $id, &$timings ) {
					if ( is_array( $info ) && isset( $info['total_time'] ) ) {
						$timings[ $id ] = (int) round( (float) $info['total_time'] * 1000 );
					}
				}
			);
			$requests[ $id ] = array(
				'url'     => add_query_arg( 'hlx_up', (string) time(), (string) $m['url'] ),
				'type'    => 'GET',
				'headers' => array(
					'Cache-Control' => 'no-cache',
					'Accept'        => 'text/html,application/xhtml+xml,*/*;q=0.8',
				),
				'data'    => array(),
				'options' => array(
					'timeout'          => $timeout,
					'connect_timeout'  => min( 10, $timeout ),
					'useragent'        => self::user_agent(),
					'follow_redirects' => false,
					'verify'           => file_exists( $verify ) ? $verify : true,
					'max_bytes'        => '' !== (string) $m['keyword'] ? self::MAX_BYTES : 65536,
					'hooks'            => $h,
				),
			);
		}
		try {
			$responses = call_user_func( array( ltrim( $class, '\\' ), 'request_multiple' ), $requests, array( 'timeout' => $timeout ) );
		} catch ( \Throwable $e ) {
			$responses = array();
		}
		$fallback_ms = (int) round( ( microtime( true ) - $started ) * 1000 );
		foreach ( $monitors as $id => $m ) {
			$res = isset( $responses[ $id ] ) ? $responses[ $id ] : null;
			if ( ! isset( $timings[ $id ] ) ) {
				$timings[ $id ] = $fallback_ms;
			}
			if ( is_object( $res ) && isset( $res->status_code ) && ! ( $res instanceof \Exception ) ) {
				$out[ $id ] = array(
					'code'  => (int) $res->status_code,
					'error' => '',
					'body'  => isset( $res->body ) ? (string) $res->body : '',
				);
			} else {
				$out[ $id ] = array(
					'code'  => 0,
					'error' => $res instanceof \Exception ? $res->getMessage() : 'No response',
					'body'  => '',
				);
			}
		}
		return $out;
	}

	/**
	 * Read the TLS certificate of a host (no verification, so expired certificates are still read).
	 *
	 * @param string $url URL.
	 * @return array ok, expires (unix|0), issuer, subject, names_match (bool|null), error
	 */
	public static function certificate( $url ) {
		$out  = array(
			'ok'          => false,
			'expires'     => 0,
			'issuer'      => '',
			'subject'     => '',
			'names_match' => null,
			'error'       => '',
		);
		$p    = wp_parse_url( (string) $url );
		$host = is_array( $p ) && ! empty( $p['host'] ) ? strtolower( $p['host'] ) : '';
		if ( '' === $host || empty( $p['scheme'] ) || 'https' !== strtolower( $p['scheme'] ) ) {
			$out['error'] = 'not_https';
			return $out;
		}
		if ( ! function_exists( 'stream_socket_client' ) || ! function_exists( 'openssl_x509_parse' ) ) {
			$out['error'] = 'openssl_missing';
			return $out;
		}
		$dns = self::resolve( $url );
		if ( ! $dns['ok'] ) {
			$out['error'] = $dns['error'];
			return $out;
		}
		$port = ! empty( $p['port'] ) ? (int) $p['port'] : 443;
		$ctx  = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					'verify_peer'       => false,
					'verify_peer_name'  => false,
					'SNI_enabled'       => true,
					'peer_name'         => $host,
				),
			)
		);
		$errno  = 0;
		$errstr = '';
		$fp     = @stream_socket_client( 'ssl://' . $host . ':' . $port, $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $ctx ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $fp ) {
			$out['error'] = '' !== $errstr ? Logic::clip( $errstr, 180 ) : 'tls_connect_failed';
			return $out;
		}
		$params = stream_context_get_params( $fp );
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$cert = isset( $params['options']['ssl']['peer_certificate'] ) ? $params['options']['ssl']['peer_certificate'] : null;
		if ( ! $cert ) {
			$out['error'] = 'no_certificate';
			return $out;
		}
		$info = openssl_x509_parse( $cert );
		if ( ! is_array( $info ) ) {
			$out['error'] = 'unreadable_certificate';
			return $out;
		}
		$out['ok']      = true;
		$out['expires'] = isset( $info['validTo_time_t'] ) ? (int) $info['validTo_time_t'] : 0;
		$issuer         = isset( $info['issuer'] ) && is_array( $info['issuer'] ) ? $info['issuer'] : array();
		$out['issuer']  = Logic::clip( isset( $issuer['O'] ) ? (string) $issuer['O'] : ( isset( $issuer['CN'] ) ? (string) $issuer['CN'] : '' ), 180 );
		$out['subject'] = isset( $info['subject']['CN'] ) ? (string) $info['subject']['CN'] : '';
		$names          = array();
		if ( '' !== $out['subject'] ) {
			$names[] = strtolower( $out['subject'] );
		}
		if ( ! empty( $info['extensions']['subjectAltName'] ) ) {
			foreach ( explode( ',', (string) $info['extensions']['subjectAltName'] ) as $san ) {
				$san = trim( $san );
				if ( 0 === stripos( $san, 'DNS:' ) ) {
					$names[] = strtolower( trim( substr( $san, 4 ) ) );
				}
			}
		}
		$out['names_match'] = self::host_matches( $host, $names );
		return $out;
	}

	/**
	 * Host matches certificate names (supports one-label wildcards).
	 *
	 * @param string   $host  Host.
	 * @param string[] $names Names.
	 * @return bool
	 */
	public static function host_matches( $host, array $names ) {
		foreach ( $names as $n ) {
			if ( $n === $host ) {
				return true;
			}
			if ( 0 === strpos( $n, '*.' ) ) {
				$suffix = substr( $n, 1 );
				$dot    = strpos( $host, '.' );
				if ( false !== $dot && substr( $host, $dot ) === $suffix ) {
					return true;
				}
			}
		}
		return false;
	}
}
