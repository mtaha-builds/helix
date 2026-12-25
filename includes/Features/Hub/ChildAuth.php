<?php
/**
 * Child side: verification of signed hub requests.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies X-Helix-* headers: clock window, key lookup, HMAC (hash_equals), nonce replay.
 */
final class ChildAuth {

	/**
	 * Failed attempts allowed per client fingerprint per window.
	 */
	const FAIL_LIMIT = 30;

	/**
	 * Rate-limit window (seconds).
	 */
	const FAIL_WINDOW = 600;

	/**
	 * Key id of the last verified request (for handlers).
	 *
	 * @var string
	 */
	public static $key_id = '';

	/**
	 * Nonce table.
	 *
	 * @return string
	 */
	public static function nonce_table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_hub_nonces';
	}

	/**
	 * Salted, truncated client fingerprint for rate limiting (raw IPs are never stored).
	 *
	 * @return string
	 */
	private static function client_hash() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 20 );
	}

	/**
	 * Whether the caller is currently rate limited.
	 *
	 * @return bool
	 */
	private static function limited() {
		$count = (int) get_transient( 'helix_hub_rl_' . self::client_hash() );
		return $count >= self::FAIL_LIMIT;
	}

	/**
	 * Count a failure.
	 *
	 * @return void
	 */
	private static function fail_hit() {
		$key   = 'helix_hub_rl_' . self::client_hash();
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, self::FAIL_WINDOW );
	}

	/**
	 * Build an auth error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  Status.
	 * @return \WP_Error
	 */
	private static function error( $code, $message, $status = 401 ) {
		// A client over the limit gets 429 and causes no further writes. Valid signed
		// requests are never blocked, so a flood of bad requests cannot lock out a real hub.
		if ( self::limited() ) {
			return new \WP_Error( 'helix_hub_rate_limited', __( 'Too many failed hub requests. Try again in a few minutes.', 'helix' ), array( 'status' => 429 ) );
		}
		self::fail_hit();
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * REST permission callback for helix/v1/hub/child/*.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$result = self::verify(
			$request->get_method(),
			$request->get_route(),
			(string) $request->get_body(),
			array(
				'key'       => (string) $request->get_header( 'x_helix_key' ),
				'timestamp' => (string) $request->get_header( 'x_helix_timestamp' ),
				'nonce'     => (string) $request->get_header( 'x_helix_nonce' ),
				'signature' => (string) $request->get_header( 'x_helix_signature' ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::$key_id = $result;
		return true;
	}

	/**
	 * Verify a signed request.
	 *
	 * @param string $method  Method.
	 * @param string $route   Route.
	 * @param string $body    Raw body.
	 * @param array  $headers key, timestamp, nonce, signature.
	 * @param int    $now     Clock (tests).
	 * @return string|\WP_Error Key id on success.
	 */
	public static function verify( $method, $route, $body, array $headers, $now = 0 ) {
		$now       = $now ? (int) $now : time();
		$key_id    = isset( $headers['key'] ) ? (string) $headers['key'] : '';
		$timestamp = isset( $headers['timestamp'] ) ? (string) $headers['timestamp'] : '';
		$nonce     = isset( $headers['nonce'] ) ? (string) $headers['nonce'] : '';
		$signature = isset( $headers['signature'] ) ? strtolower( (string) $headers['signature'] ) : '';

		if ( '' === $key_id || '' === $timestamp || '' === $nonce || '' === $signature ) {
			return self::error( 'helix_hub_unsigned', __( 'This endpoint only accepts requests signed by a paired Helix hub.', 'helix' ) );
		}
		if ( ! ctype_digit( $timestamp ) || abs( $now - (int) $timestamp ) > Signer::SKEW ) {
			return self::error( 'helix_hub_stale', __( 'Request timestamp is outside the allowed 5 minute window. Check the server clocks.', 'helix' ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $nonce ) || ! preg_match( '/^[a-f0-9]{64}$/', $signature ) || ! preg_match( '/^hk_[a-z0-9_]{6,40}$/', $key_id ) ) {
			return self::error( 'helix_hub_malformed', __( 'Malformed signature headers.', 'helix' ) );
		}
		$secret = ChildKeys::secret( $key_id );
		if ( '' === $secret ) {
			return self::error( 'helix_hub_unknown_key', __( 'Unknown or revoked hub key. Pair this site again.', 'helix' ) );
		}
		$expected = Signer::sign( $secret, $method, $route, (int) $timestamp, $nonce, $body );
		if ( ! hash_equals( $expected, $signature ) ) {
			return self::error( 'helix_hub_bad_signature', __( 'Signature does not match.', 'helix' ) );
		}
		if ( ! self::remember_nonce( $key_id, $nonce, (int) $timestamp ) ) {
			return self::error( 'helix_hub_replay', __( 'This request was already used (replayed nonce).', 'helix' ) );
		}
		return $key_id;
	}

	/**
	 * Store a nonce; false when it was seen before.
	 *
	 * @param string $key_id    Key id.
	 * @param string $nonce     Nonce.
	 * @param int    $timestamp Timestamp.
	 * @return bool
	 */
	private static function remember_nonce( $key_id, $nonce, $timestamp ) {
		global $wpdb;
		$table = self::nonce_table();
		$hash  = hash( 'sha256', $key_id . '|' . $nonce );
		// Keep nonces a little longer than the accepted window on both sides.
		$expires = max( time(), (int) $timestamp ) + ( 2 * Signer::SKEW ) + 60;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$done = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (nonce_hash, expires_at) VALUES (%s, %d)", $hash, $expires ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $done ) {
			// Table missing or DB error: fail closed.
			return false;
		}
		if ( 1 !== (int) $done ) {
			return false;
		}
		if ( 0 === wp_rand( 0, 49 ) ) {
			self::prune();
		}
		return true;
	}

	/**
	 * Delete expired nonces.
	 *
	 * @return void
	 */
	public static function prune() {
		global $wpdb;
		$table = self::nonce_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %d LIMIT 5000", time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
