<?php
/**
 * Encrypted storage for the owner's own third-party credentials (UptimeRobot, Twilio).
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

defined( 'ABSPATH' ) || exit;

/**
 * Secrets live in option helix_uptime_secrets (not autoloaded), each value encrypted with
 * libsodium (or AES-256-GCM) using a key derived from wp_salt( 'auth' ). Plain values are never
 * returned by REST, logged, or put in events; the UI only sees "set" plus the last 4 characters.
 */
final class Vault {

	/**
	 * Option.
	 */
	const OPTION = 'helix_uptime_secrets';

	/**
	 * Known secret names.
	 */
	const KEYS = array( 'robot_key', 'twilio_sid', 'twilio_token', 'twilio_from' );

	/**
	 * Key.
	 *
	 * @return string
	 */
	private static function key() {
		return hash_hmac( 'sha256', 'helix-uptime-secret-v1', wp_salt( 'auth' ), true );
	}

	/**
	 * Whether encryption is available.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'sodium_crypto_secretbox' ) || ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) );
	}

	/**
	 * Encrypt.
	 *
	 * @param string $plain Plain.
	 * @return string '' when no cipher.
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		$key   = self::key();
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return 's1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			return false === $ct ? '' : 'g1:' . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return '';
	}

	/**
	 * Decrypt.
	 *
	 * @param string $enc Encoded.
	 * @return string '' on failure.
	 */
	public static function decrypt( $enc ) {
		$enc = (string) $enc;
		$key = self::key();
		if ( 0 === strpos( $enc, 's1:' ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$raw = base64_decode( substr( $enc, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return '';
			}
			$out = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
			return false === $out ? '' : $out;
		}
		if ( 0 === strpos( $enc, 'g1:' ) && function_exists( 'openssl_decrypt' ) ) {
			$raw = base64_decode( substr( $enc, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $raw || strlen( $raw ) <= 28 ) {
				return '';
			}
			$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $out ? '' : $out;
		}
		return '';
	}

	/**
	 * Raw stored map.
	 *
	 * @return array
	 */
	private static function stored() {
		$v = get_option( self::OPTION, array() );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * Get one secret (plain).
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function get( $name ) {
		$all = self::stored();
		return isset( $all[ $name ] ) ? self::decrypt( $all[ $name ] ) : '';
	}

	/**
	 * Set (or clear with '') one secret.
	 *
	 * @param string $name  Name.
	 * @param string $value Plain value.
	 * @return bool
	 */
	public static function set( $name, $value ) {
		if ( ! in_array( $name, self::KEYS, true ) ) {
			return false;
		}
		$all = self::stored();
		if ( '' === (string) $value ) {
			unset( $all[ $name ] );
		} else {
			$enc = self::encrypt( (string) $value );
			if ( '' === $enc ) {
				return false;
			}
			$all[ $name ] = $enc;
		}
		if ( ! $all ) {
			delete_option( self::OPTION );
			return true;
		}
		update_option( self::OPTION, $all, false );
		return true;
	}

	/**
	 * Masked description for the UI.
	 *
	 * @return array name => { set, hint, readable }
	 */
	public static function describe() {
		$out = array();
		$all = self::stored();
		foreach ( self::KEYS as $k ) {
			$plain     = isset( $all[ $k ] ) ? self::decrypt( $all[ $k ] ) : '';
			$out[ $k ] = array(
				'set'      => isset( $all[ $k ] ),
				'readable' => '' !== $plain,
				'hint'     => '' !== $plain ? ( 'twilio_from' === $k ? $plain : '…' . substr( $plain, -4 ) ) : '',
			);
		}
		return $out;
	}
}
