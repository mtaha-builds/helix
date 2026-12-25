<?php
/**
 * Encrypted storage for the owner's PageSpeed Insights API key.
 *
 * @package Helix
 */

namespace Helix\Features\SpeedTests;

defined( 'ABSPATH' ) || exit;

/**
 * The key lives in its own option (never in feature settings, so it never appears in
 * GET features, exports or reports), encrypted with a key derived from wp_salt( 'auth' ).
 */
final class Secret {

	/**
	 * Option name.
	 */
	const OPTION = 'helix_labs_psi_key';

	/**
	 * Derived key.
	 *
	 * @return string 32 raw bytes.
	 */
	private static function key() {
		return hash_hmac( 'sha256', 'helix-labs-psi-v1', wp_salt( 'auth' ), true );
	}

	/**
	 * Store (empty string deletes).
	 *
	 * @param string $plain API key.
	 * @return bool
	 */
	public static function set( $plain ) {
		$plain = trim( (string) $plain );
		if ( '' === $plain ) {
			delete_option( self::OPTION );
			return true;
		}
		$enc = self::encrypt( $plain );
		if ( '' === $enc ) {
			return false;
		}
		return update_option( self::OPTION, $enc, false );
	}

	/**
	 * Whether a key is stored.
	 *
	 * @return bool
	 */
	public static function has() {
		return '' !== (string) get_option( self::OPTION, '' );
	}

	/**
	 * Decrypted key ('' when none or unreadable, e.g. after a salt change).
	 *
	 * @return string
	 */
	public static function get() {
		$enc = (string) get_option( self::OPTION, '' );
		return '' === $enc ? '' : self::decrypt( $enc );
	}

	/**
	 * Last four characters, for display.
	 *
	 * @return string
	 */
	public static function hint() {
		$k = self::get();
		return strlen( $k ) > 4 ? '…' . substr( $k, -4 ) : '';
	}

	/**
	 * Encrypt.
	 *
	 * @param string $plain Plain text.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return 's1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
			if ( false !== $ct ) {
				return 'g1:' . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			}
		}
		return '';
	}

	/**
	 * Decrypt.
	 *
	 * @param string $enc Encoded.
	 * @return string
	 */
	public static function decrypt( $enc ) {
		$raw = base64_decode( substr( (string) $enc, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw ) {
			return '';
		}
		if ( 0 === strpos( $enc, 's1:' ) && function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $raw ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			$out = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
			return false === $out ? '' : $out;
		}
		if ( 0 === strpos( $enc, 'g1:' ) && function_exists( 'openssl_decrypt' ) && strlen( $raw ) > 28 ) {
			$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $out ? '' : $out;
		}
		return '';
	}
}
