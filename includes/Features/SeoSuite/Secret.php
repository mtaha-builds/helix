<?php
/**
 * Encrypted storage for the Google OAuth client secret and refresh token.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

defined( 'ABSPATH' ) || exit;

/**
 * Libsodium secretbox (or AES-256-GCM) with a key derived from the site's auth salts.
 * Values are never logged and never returned by the REST API.
 */
final class Secret {

	const PREFIX_SODIUM = 'hs1:';
	const PREFIX_GCM    = 'hg1:';

	/**
	 * Whether a cipher is available.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'sodium_crypto_secretbox' ) || ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) );
	}

	/**
	 * 32-byte key from wp_salt (changes if the salts change, which simply forces a reconnect).
	 *
	 * @return string
	 */
	private static function key() {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) : 'helix';
		return hash_hmac( 'sha256', 'helix-seo-suite-v1', $salt, true );
	}

	/**
	 * Encrypt.
	 *
	 * @param string $plain Plain text.
	 * @return string '' when no cipher is available.
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		$key = self::key();
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return self::PREFIX_SODIUM . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			return false === $ct ? '' : self::PREFIX_GCM . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		return '';
	}

	/**
	 * Decrypt.
	 *
	 * @param string $encoded Ciphertext.
	 * @return string '' when it cannot be decrypted.
	 */
	public static function decrypt( $encoded ) {
		$encoded = (string) $encoded;
		$key     = self::key();
		if ( 0 === strpos( $encoded, self::PREFIX_SODIUM ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$raw = base64_decode( substr( $encoded, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return '';
			}
			$out = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
			return false === $out ? '' : $out;
		}
		if ( 0 === strpos( $encoded, self::PREFIX_GCM ) && function_exists( 'openssl_decrypt' ) ) {
			$raw = base64_decode( substr( $encoded, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			if ( false === $raw || strlen( $raw ) <= 28 ) {
				return '';
			}
			$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $out ? '' : $out;
		}
		return '';
	}
}
