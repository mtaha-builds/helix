<?php
/**
 * JSON helpers.
 *
 * @package Helix
 */

namespace Helix\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Safe JSON encode / decode wrappers.
 */
final class Json {

	/**
	 * Encode a value. Never returns false.
	 *
	 * @param mixed $value Value.
	 * @param int   $flags Extra json flags.
	 * @return string
	 */
	public static function encode( $value, $flags = 0 ) {
		$json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | $flags );
		if ( false === $json || null === $json ) {
			return 'null';
		}
		return $json;
	}

	/**
	 * Decode a JSON string to an associative array/scalar.
	 *
	 * @param mixed $json    JSON string (or already-decoded value).
	 * @param mixed $fallback Returned when invalid/empty.
	 * @return mixed
	 */
	public static function decode( $json, $fallback = array() ) {
		if ( is_array( $json ) ) {
			return $json;
		}
		if ( ! is_string( $json ) || '' === $json ) {
			return $fallback;
		}
		$value = json_decode( $json, true );
		if ( null === $value && 'null' !== trim( $json ) ) {
			return $fallback;
		}
		return null === $value ? $fallback : $value;
	}

	/**
	 * Decode and guarantee an array.
	 *
	 * @param mixed $json JSON string.
	 * @return array
	 */
	public static function decode_array( $json ) {
		$value = self::decode( $json, array() );
		return is_array( $value ) ? $value : array();
	}
}
