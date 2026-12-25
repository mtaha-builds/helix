<?php
/**
 * Hub side: signed, SSRF-safe requests to child sites.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

defined( 'ABSPATH' ) || exit;

/**
 * Sends signed requests to a child's helix/v1/hub/child/* routes.
 */
final class Client {

	/**
	 * Request timeout (seconds).
	 */
	const TIMEOUT = 12;

	/**
	 * Largest child response accepted.
	 */
	const MAX_BYTES = 1048576;

	/**
	 * Validate a child URL: http/https only, no credentials, and the host must not resolve
	 * to a private, loopback or reserved address unless it is this site's own host.
	 *
	 * @param string $url URL.
	 * @return true|\WP_Error
	 */
	public static function validate_url( $url ) {
		$p = wp_parse_url( (string) $url );
		if ( ! is_array( $p ) || empty( $p['host'] ) || empty( $p['scheme'] ) ) {
			return new \WP_Error( 'helix_hub_bad_url', __( 'The child site address is not a valid URL.', 'helix' ), array( 'status' => 400 ) );
		}
		$scheme = strtolower( $p['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return new \WP_Error( 'helix_hub_bad_url', __( 'Only http and https child addresses are allowed.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return new \WP_Error( 'helix_hub_bad_url', __( 'Child addresses with embedded credentials are not allowed.', 'helix' ), array( 'status' => 400 ) );
		}
		$host     = strtolower( $p['host'] );
		$own_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( $host === $own_host ) {
			// This site itself, but never another service on the same host (other port).
			if ( \Helix\Helpers\Http::is_own_host( $url ) ) {
				return true;
			}
			return new \WP_Error( 'helix_hub_bad_url', __( 'The child address uses this server on another port, which Helix does not contact.', 'helix' ), array( 'status' => 400 ) );
		}
		$ips = array();
		if ( filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ) {
			$ips[] = trim( $host, '[]' );
		} else {
			$v4 = gethostbynamel( $host );
			if ( is_array( $v4 ) ) {
				$ips = array_merge( $ips, $v4 );
			}
			if ( function_exists( 'dns_get_record' ) && defined( 'DNS_AAAA' ) ) {
				$v6 = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				foreach ( (array) $v6 as $rec ) {
					if ( ! empty( $rec['ipv6'] ) ) {
						$ips[] = $rec['ipv6'];
					}
				}
			}
		}
		if ( ! $ips ) {
			return new \WP_Error( 'helix_hub_dns', __( 'The child host name does not resolve.', 'helix' ), array( 'status' => 400 ) );
		}
		foreach ( $ips as $ip ) {
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return new \WP_Error( 'helix_hub_private_ip', __( 'The child address points to a private or reserved network address, which Helix does not contact.', 'helix' ), array( 'status' => 400 ) );
			}
		}
		return true;
	}

	/**
	 * Child REST URL for a route.
	 *
	 * @param string $rest_base Child rest_url() value.
	 * @param string $route     Route without namespace, e.g. hub/child/summary.
	 * @return string
	 */
	public static function endpoint( $rest_base, $route ) {
		$rest_base = (string) $rest_base;
		$path      = 'helix/v1/' . ltrim( $route, '/' );
		if ( false !== strpos( $rest_base, 'rest_route=' ) ) {
			return add_query_arg( 'rest_route', '/' . $path, remove_query_arg( 'rest_route', $rest_base ) );
		}
		return trailingslashit( $rest_base ) . $path;
	}

	/**
	 * Send a signed request.
	 *
	 * @param array  $site   rest_url, key_id and secret (raw).
	 * @param string $method Method.
	 * @param string $route  Route without namespace.
	 * @param array  $body   Body (JSON-encoded for POST).
	 * @return array|\WP_Error Decoded JSON on 2xx.
	 */
	public static function request( array $site, $method, $route, array $body = array() ) {
		$url   = self::endpoint( $site['rest_url'], $route );
		$valid = self::validate_url( $url );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$method  = strtoupper( $method );
		$payload = 'GET' === $method ? '' : (string) wp_json_encode( $body );
		$signed  = Signer::headers( $site['key_id'], $site['secret'], $method, '/helix/v1/' . ltrim( $route, '/' ), $payload );

		// Random query arg + no-cache headers so edge caches (WordPress.com, CDNs) never answer.
		$url = add_query_arg( '_hlx', strtolower( wp_generate_password( 10, false ) ), $url );

		$own_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$is_self  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === $own_host;

		// Same host: follow core's loopback TLS rule; other hosts: always verify certificates.
		$ssl = $is_self ? (bool) apply_filters( 'https_local_ssl_verify', false ) : true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.

		$args = array(
			'method'              => $method,
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'reject_unsafe_urls'  => ! $is_self,
			'limit_response_size' => self::MAX_BYTES,
			'sslverify'           => $ssl,
			'user-agent'          => 'Helix-Hub/' . ( defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '2.0.0' ) . '; ' . home_url( '/' ),
			'headers'             => array_merge(
				$signed,
				array(
					'Accept'        => 'application/json',
					'Content-Type'  => 'application/json',
					'Cache-Control' => 'no-cache',
					'Pragma'        => 'no-cache',
				)
			),
		);
		if ( '' !== $payload ) {
			$args['body'] = $payload;
		}

		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'helix_hub_unreachable', sprintf( /* translators: %s: error */ __( 'Could not reach the child site: %s', 'helix' ), $res->get_error_message() ), array( 'status' => 502 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$raw  = (string) wp_remote_retrieve_body( $res );
		$json = json_decode( $raw, true );

		if ( $code >= 200 && $code < 300 && is_array( $json ) ) {
			return $json;
		}
		if ( is_array( $json ) && ! empty( $json['code'] ) && 0 === strpos( (string) $json['code'], 'helix_hub_' ) ) {
			$status = (string) $json['code'];
			return new \WP_Error(
				$status,
				isset( $json['message'] ) ? sanitize_text_field( (string) $json['message'] ) : $status,
				array(
					'status'       => 502,
					'child_status' => $code,
				)
			);
		}
		if ( 404 === $code ) {
			return new \WP_Error(
				'helix_hub_not_found',
				__( 'The child site answered 404: Helix is not active there, the Hub feature is off, or its REST API is disabled.', 'helix' ),
				array(
					'status'       => 502,
					'child_status' => $code,
				)
			);
		}
		if ( 401 === $code || 403 === $code ) {
			return new \WP_Error(
				'helix_hub_blocked',
				sprintf( /* translators: %d: HTTP status */ __( 'The child site or its host refused the request (HTTP %d). A firewall or host protection may be blocking signed REST calls.', 'helix' ), $code ),
				array(
					'status'       => 502,
					'child_status' => $code,
				)
			);
		}
		if ( $code >= 300 && $code < 400 ) {
			return new \WP_Error(
				'helix_hub_redirect',
				sprintf( /* translators: %d: HTTP status */ __( 'The child site redirected the request (HTTP %d). Pair again using the site\'s final address (for example https:// instead of http://).', 'helix' ), $code ),
				array(
					'status'       => 502,
					'child_status' => $code,
				)
			);
		}
		return new \WP_Error(
			'helix_hub_bad_response',
			sprintf( /* translators: %d: HTTP status */ __( 'The child site returned an unexpected response (HTTP %d).', 'helix' ), $code ),
			array(
				'status'       => 502,
				'child_status' => $code,
			)
		);
	}
}
