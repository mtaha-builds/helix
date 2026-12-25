<?php
/**
 * Request signing for hub to child calls.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

defined( 'ABSPATH' ) || exit;

/**
 * HMAC-SHA256 over METHOD, route, timestamp, nonce and the SHA-256 of the body.
 *
 * Canonical string (newline separated):
 *   METHOD\n/helix/v1/hub/child/summary\n1700000000\n<nonce>\n<hex sha256(body)>
 */
final class Signer {

	/**
	 * Allowed clock skew in seconds.
	 */
	const SKEW = 300;

	/**
	 * Canonical string.
	 *
	 * @param string $method    HTTP method.
	 * @param string $route     REST route, e.g. /helix/v1/hub/child/summary.
	 * @param int    $timestamp Unix time.
	 * @param string $nonce     Nonce.
	 * @param string $body      Raw body.
	 * @return string
	 */
	public static function canonical( $method, $route, $timestamp, $nonce, $body ) {
		return strtoupper( (string) $method ) . "\n" . '/' . ltrim( (string) $route, '/' ) . "\n" . (int) $timestamp . "\n" . (string) $nonce . "\n" . hash( 'sha256', (string) $body );
	}

	/**
	 * Signature (lowercase hex).
	 *
	 * @param string $secret    Raw shared secret.
	 * @param string $method    Method.
	 * @param string $route     Route.
	 * @param int    $timestamp Timestamp.
	 * @param string $nonce     Nonce.
	 * @param string $body      Body.
	 * @return string
	 */
	public static function sign( $secret, $method, $route, $timestamp, $nonce, $body ) {
		return hash_hmac( 'sha256', self::canonical( $method, $route, $timestamp, $nonce, $body ), (string) $secret );
	}

	/**
	 * Fresh nonce (22 chars base64url, 128 bits).
	 *
	 * @return string
	 */
	public static function nonce() {
		return Crypto::b64url_encode( random_bytes( 16 ) );
	}

	/**
	 * Signed headers for a request.
	 *
	 * @param string $key_id Key id.
	 * @param string $secret Raw secret.
	 * @param string $method Method.
	 * @param string $route  Route.
	 * @param string $body   Body.
	 * @param int    $now    Optional timestamp (tests).
	 * @return array
	 */
	public static function headers( $key_id, $secret, $method, $route, $body, $now = 0 ) {
		$ts    = $now ? (int) $now : time();
		$nonce = self::nonce();
		return array(
			'X-Helix-Key'       => (string) $key_id,
			'X-Helix-Timestamp' => (string) $ts,
			'X-Helix-Nonce'     => $nonce,
			'X-Helix-Signature' => self::sign( $secret, $method, $route, $ts, $nonce, $body ),
		);
	}
}
