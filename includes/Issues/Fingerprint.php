<?php
/**
 * Stable issue fingerprints.
 *
 * @package Helix
 */

namespace Helix\Issues;

use Helix\Helpers\Environment;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * SHA-1 of normalised identity parts. Never includes timestamps.
 */
final class Fingerprint {

	/**
	 * Fingerprint of a finding array.
	 *
	 * @param array $finding Finding array (may contain fingerprint_parts).
	 * @return string 40-char sha1.
	 */
	public static function from_finding( array $finding ) {
		$parts = isset( $finding['fingerprint_parts'] ) && is_array( $finding['fingerprint_parts'] ) ? $finding['fingerprint_parts'] : array();
		if ( empty( $parts ) ) {
			$source = isset( $finding['source'] ) && is_array( $finding['source'] ) ? $finding['source'] : array();
			$parts  = array(
				isset( $finding['category'] ) ? $finding['category'] : '',
				isset( $finding['check'] ) ? $finding['check'] : '',
				isset( $finding['title'] ) ? $finding['title'] : '',
				isset( $source['type'] ) ? $source['type'] : '',
				isset( $source['slug'] ) ? $source['slug'] : '',
				isset( $source['file'] ) ? $source['file'] : '',
			);
		}
		$normalised = array();
		foreach ( $parts as $part ) {
			$normalised[] = self::normalize( $part );
		}
		return sha1( implode( '|', $normalised ) );
	}

	/**
	 * Fingerprint of arbitrary parts.
	 *
	 * @param array $parts Parts.
	 * @return string
	 */
	public static function from_parts( array $parts ) {
		return self::from_finding( array( 'fingerprint_parts' => $parts ) );
	}

	/**
	 * Normalise one part.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function normalize( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			$value = wp_json_encode( $value );
		}
		$text = (string) $value;

		// Absolute paths → relative (also inside messages).
		$text = Redactor::redact_string(
			$text,
			array(
				'paths'  => true,
				'emails' => false,
			)
		);
		if ( preg_match( '#^([A-Za-z]:)?[\\\\/]#', $text ) ) {
			$text = Environment::relative_path( $text );
		}
		$text = str_replace( '\\', '/', $text );
		$text = strtolower( $text );
		// Quoted strings → '…'.
		$text = (string) preg_replace( '/"[^"]*"|\'[^\']*\'|“[^”]*”|‘[^’]*’/u', "'…'", $text );
		// Hex → #.
		$text = (string) preg_replace( '/\b0x[0-9a-f]+\b/', '#', $text );
		$text = (string) preg_replace( '/\b(?=[0-9a-f]*\d)[0-9a-f]{8,}\b/', '#', $text );
		// Numbers → #.
		$text = (string) preg_replace( '/\d+/', '#', $text );
		$text = (string) preg_replace( '/#(?:[.,:]#)+/', '#', $text );
		// Whitespace collapsed.
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		return trim( $text );
	}
}
