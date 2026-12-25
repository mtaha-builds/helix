<?php
/**
 * Secret storage and encoding helpers for Helix Hub.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts shared secrets at rest with a key derived from wp_salt( 'auth' ).
 *
 * If the site's auth salt changes, stored secrets can no longer be decrypted and the
 * affected connections have to be paired again (reported as "needs re-pairing").
 */
final class Crypto {

	/**
	 * Format prefix for libsodium payloads.
	 */
	const PREFIX_SODIUM = 'hx1s:';

	/**
	 * Format prefix for OpenSSL AES-256-GCM payloads.
	 */
	const PREFIX_GCM = 'hx1g:';

	/**
	 * Derived 32-byte key.
	 *
	 * @return string
	 */
	private static function key() {
		return hash_hmac( 'sha256', 'helix-hub-secret-v1', wp_salt( 'auth' ), true );
	}

	/**
	 * Base64url encode.
	 *
	 * @param string $bin Binary.
	 * @return string
	 */
	public static function b64url_encode( $bin ) {
		return rtrim( strtr( base64_encode( (string) $bin ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Base64url decode (strict). Returns '' on failure.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function b64url_decode( $text ) {
		$text = (string) $text;
		if ( '' === $text || ! preg_match( '/^[A-Za-z0-9_-]+$/', $text ) ) {
			return '';
		}
		$pad = strlen( $text ) % 4;
		if ( $pad ) {
			$text .= str_repeat( '=', 4 - $pad );
		}
		$out = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return false === $out ? '' : $out;
	}

	/**
	 * Random bytes.
	 *
	 * @param int $length Length.
	 * @return string
	 */
	public static function random( $length = 32 ) {
		return random_bytes( max( 1, (int) $length ) );
	}

	/**
	 * Whether encryption at rest is available.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'sodium_crypto_secretbox' ) || ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) );
	}

	/**
	 * Encrypt a secret.
	 *
	 * @param string $plain Plain secret.
	 * @return string Encoded ciphertext, '' when no cipher is available.
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		$key   = self::key();
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$box   = sodium_crypto_secretbox( $plain, $nonce, $key );
			return self::PREFIX_SODIUM . self::b64url_encode( $nonce . $box );
		}
		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			if ( false === $ct ) {
				return '';
			}
			return self::PREFIX_GCM . self::b64url_encode( $iv . $tag . $ct );
		}
		return '';
	}

	/**
	 * Decrypt a secret.
	 *
	 * @param string $encoded Encoded ciphertext.
	 * @return string Plain secret, '' when it cannot be decrypted.
	 */
	public static function decrypt( $encoded ) {
		$encoded = (string) $encoded;
		$key     = self::key();
		if ( 0 === strpos( $encoded, self::PREFIX_SODIUM ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$raw = self::b64url_decode( substr( $encoded, strlen( self::PREFIX_SODIUM ) ) );
			if ( strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return '';
			}
			$out = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
			return false === $out ? '' : $out;
		}
		if ( 0 === strpos( $encoded, self::PREFIX_GCM ) && function_exists( 'openssl_decrypt' ) ) {
			$raw = self::b64url_decode( substr( $encoded, strlen( self::PREFIX_GCM ) ) );
			if ( strlen( $raw ) <= 28 ) {
				return '';
			}
			$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $out ? '' : $out;
		}
		return '';
	}
}
