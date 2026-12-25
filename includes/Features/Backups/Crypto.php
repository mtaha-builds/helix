<?php
/**
 * Encrypts destination credentials at rest.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Libsodium secretbox (preferred) or OpenSSL AES-256-GCM with a key derived from wp_salt( 'auth' ).
 *
 * If the site's auth salt changes, stored credentials can no longer be decrypted; the destination
 * then shows "Credentials need to be entered again" instead of failing silently.
 */
final class Crypto {

	const PREFIX_SODIUM = 'hb1s:';
	const PREFIX_GCM    = 'hb1g:';

	/**
	 * Derived 32-byte key.
	 *
	 * @return string
	 */
	private static function key() {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'helix-test-salt';
		return hash_hmac( 'sha256', 'helix-backups-credentials-v1', $salt, true );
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
	 * Encrypt.
	 *
	 * @param string $plain Plain text.
	 * @return string '' when no cipher is available.
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		$key   = self::key();
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return self::PREFIX_SODIUM . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			return false === $ct ? '' : self::PREFIX_GCM . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return '';
	}

	/**
	 * Decrypt.
	 *
	 * @param string $encoded Encoded.
	 * @return string '' when it cannot be decrypted.
	 */
	public static function decrypt( $encoded ) {
		$encoded = (string) $encoded;
		$key     = self::key();
		if ( 0 === strpos( $encoded, self::PREFIX_SODIUM ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$raw = base64_decode( substr( $encoded, strlen( self::PREFIX_SODIUM ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return '';
			}
			$out = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
			return false === $out ? '' : $out;
		}
		if ( 0 === strpos( $encoded, self::PREFIX_GCM ) && function_exists( 'openssl_decrypt' ) ) {
			$raw = base64_decode( substr( $encoded, strlen( self::PREFIX_GCM ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $raw || strlen( $raw ) <= 28 ) {
				return '';
			}
			$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $out ? '' : $out;
		}
		return '';
	}
}
