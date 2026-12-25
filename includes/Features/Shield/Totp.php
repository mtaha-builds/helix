<?php
/**
 * TOTP (RFC 6238 / RFC 4226), Base32 (RFC 4648), backup codes and secret encryption.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers. 30 s step, 6 digits, HMAC-SHA1 (what every authenticator app supports).
 */
final class Totp {

	const STEP   = 30;
	const DIGITS = 6;
	const B32    = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	/**
	 * New random 160-bit secret, Base32 encoded (32 chars).
	 *
	 * @return string
	 */
	public static function new_secret() {
		return self::base32_encode( random_bytes( 20 ) );
	}

	/**
	 * Base32 encode (no padding).
	 *
	 * @param string $bin Binary.
	 * @return string
	 */
	public static function base32_encode( $bin ) {
		$bits = '';
		$len  = strlen( $bin );
		for ( $i = 0; $i < $len; $i++ ) {
			$bits .= str_pad( decbin( ord( $bin[ $i ] ) ), 8, '0', STR_PAD_LEFT );
		}
		$out = '';
		foreach ( str_split( $bits, 5 ) as $chunk ) {
			$out .= self::B32[ bindec( str_pad( $chunk, 5, '0', STR_PAD_RIGHT ) ) ];
		}
		return $out;
	}

	/**
	 * Base32 decode (case-insensitive, spaces and padding ignored). '' on invalid input.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function base32_decode( $text ) {
		$text = strtoupper( preg_replace( '/[\s=-]+/', '', (string) $text ) );
		if ( '' === $text || ! preg_match( '/^[A-Z2-7]+$/', $text ) ) {
			return '';
		}
		$bits = '';
		$len  = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$bits .= str_pad( decbin( strpos( self::B32, $text[ $i ] ) ), 5, '0', STR_PAD_LEFT );
		}
		$out = '';
		foreach ( str_split( $bits, 8 ) as $byte ) {
			if ( 8 === strlen( $byte ) ) {
				$out .= chr( bindec( $byte ) );
			}
		}
		return $out;
	}

	/**
	 * HOTP value for a counter.
	 *
	 * @param string $key     Raw key bytes.
	 * @param int    $counter Counter.
	 * @param int    $digits  Digits.
	 * @param string $algo    sha1|sha256|sha512.
	 * @return string Zero-padded code.
	 */
	public static function hotp( $key, $counter, $digits = self::DIGITS, $algo = 'sha1' ) {
		$counter = (int) $counter;
		$msg     = pack( 'N', ( $counter >> 32 ) & 0xffffffff ) . pack( 'N', $counter & 0xffffffff );
		$hash    = hash_hmac( $algo, $msg, $key, true );
		$offset  = ord( $hash[ strlen( $hash ) - 1 ] ) & 0x0f;
		$value   = ( ( ord( $hash[ $offset ] ) & 0x7f ) << 24 )
			| ( ( ord( $hash[ $offset + 1 ] ) & 0xff ) << 16 )
			| ( ( ord( $hash[ $offset + 2 ] ) & 0xff ) << 8 )
			| ( ord( $hash[ $offset + 3 ] ) & 0xff );
		return str_pad( (string) ( $value % ( 10 ** $digits ) ), $digits, '0', STR_PAD_LEFT );
	}

	/**
	 * TOTP code at a time.
	 *
	 * @param string $secret_b32 Base32 secret.
	 * @param int    $time       Unix time.
	 * @return string
	 */
	public static function code( $secret_b32, $time = null ) {
		$time = null === $time ? time() : (int) $time;
		return self::hotp( self::base32_decode( $secret_b32 ), intdiv( $time, self::STEP ) );
	}

	/**
	 * Verify a code within ±window steps. Returns the matched time step (int) or false.
	 * Pass $last_step to refuse replays of an already used step.
	 *
	 * @param string $secret_b32 Secret.
	 * @param string $code       User input.
	 * @param int    $last_step  Last accepted step (0 = none).
	 * @param int    $window     Steps of clock drift allowed each way.
	 * @param int    $time       Unix time (tests).
	 * @return int|false
	 */
	public static function verify( $secret_b32, $code, $last_step = 0, $window = 1, $time = null ) {
		$code = preg_replace( '/\D+/', '', (string) $code );
		if ( strlen( $code ) !== self::DIGITS ) {
			return false;
		}
		$key = self::base32_decode( $secret_b32 );
		if ( '' === $key ) {
			return false;
		}
		$now   = intdiv( null === $time ? time() : (int) $time, self::STEP );
		$match = false;
		for ( $i = -$window; $i <= $window; $i++ ) {
			$step = $now + $i;
			// Constant-time compare over every candidate (no early exit on the first match).
			if ( hash_equals( self::hotp( $key, $step ), $code ) && $step > (int) $last_step ) {
				$match = $step;
			}
		}
		return $match;
	}

	/**
	 * Provisioning URI for authenticator apps.
	 *
	 * @param string $secret  Secret.
	 * @param string $account Account label (login or email).
	 * @param string $issuer  Issuer (site name).
	 * @return string
	 */
	public static function uri( $secret, $account, $issuer ) {
		$issuer  = trim( str_replace( ':', '', (string) $issuer ) );
		$account = trim( str_replace( ':', '', (string) $account ) );
		$label   = rawurlencode( '' !== $issuer ? $issuer . ':' . $account : $account );
		$q       = 'secret=' . $secret . ( '' !== $issuer ? '&issuer=' . rawurlencode( $issuer ) : '' ) . '&algorithm=SHA1&digits=6&period=30';
		return 'otpauth://totp/' . $label . '?' . $q;
	}

	/**
	 * Ten one-time backup codes, formatted xxxx-xxxx (no ambiguous characters).
	 *
	 * @param int $count Count.
	 * @return string[]
	 */
	public static function backup_codes( $count = 10 ) {
		$alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
		$codes    = array();
		while ( count( $codes ) < $count ) {
			$c = '';
			for ( $i = 0; $i < 8; $i++ ) {
				$c .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
			}
			$codes[ substr( $c, 0, 4 ) . '-' . substr( $c, 4 ) ] = true;
		}
		return array_keys( $codes );
	}

	/**
	 * Normalise a typed backup code (case, spaces, dash).
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function normalize_backup( $code ) {
		return strtolower( preg_replace( '/[^a-zA-Z0-9]/', '', (string) $code ) );
	}

	/**
	 * Hash a backup code for storage (keyed, so a database leak alone does not reveal codes).
	 *
	 * @param string $code  Code.
	 * @param string $pepper Key material.
	 * @return string
	 */
	public static function hash_backup( $code, $pepper ) {
		return hash_hmac( 'sha256', self::normalize_backup( $code ), (string) $pepper );
	}

	/**
	 * Encrypt a secret at rest (libsodium secretbox, else AES-256-GCM). Key from wp_salt.
	 *
	 * @param string $plain Plain text.
	 * @param string $key   32-byte key (tests); default derived from wp_salt( 'auth' ).
	 * @return string
	 */
	public static function encrypt( $plain, $key = null ) {
		$key = null === $key ? self::key() : $key;
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return 'hs1s:' . base64_encode( $nonce . sodium_crypto_secretbox( (string) $plain, $nonce, $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( (string) $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			if ( false !== $ct ) {
				return 'hs1g:' . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			}
		}
		return '';
	}

	/**
	 * Decrypt. '' when it cannot be decrypted (salt changed, tampered).
	 *
	 * @param string $payload Payload.
	 * @param string $key     Key (tests).
	 * @return string
	 */
	public static function decrypt( $payload, $key = null ) {
		$key     = null === $key ? self::key() : $key;
		$payload = (string) $payload;
		$raw     = base64_decode( substr( $payload, 5 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw ) {
			return '';
		}
		if ( 0 === strpos( $payload, 'hs1s:' ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
			if ( strlen( $raw ) <= $n ) {
				return '';
			}
			$out = sodium_crypto_secretbox_open( substr( $raw, $n ), substr( $raw, 0, $n ), $key );
			return false === $out ? '' : $out;
		}
		if ( 0 === strpos( $payload, 'hs1g:' ) && function_exists( 'openssl_decrypt' ) && strlen( $raw ) > 28 ) {
			$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $out ? '' : $out;
		}
		return '';
	}

	/**
	 * Derived key.
	 *
	 * @return string
	 */
	public static function key() {
		return hash_hmac( 'sha256', 'helix-shield-2fa-v1', wp_salt( 'auth' ), true );
	}
}
