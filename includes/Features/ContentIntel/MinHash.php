<?php
/**
 * MinHash signatures over word shingles, with LSH banding for near-duplicate candidates.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * 64 hash functions, 16 bands of 4 rows: pairs with Jaccard >= 0.8 become candidates with
 * probability > 99.9%. Candidates are then confirmed by the signature estimate.
 */
final class MinHash {

	const HASHES  = 64;
	const BANDS   = 16;
	const ROWS    = 4;
	const SHINGLE = 5;
	const PRIME   = 2147483647;

	/**
	 * Deterministic hash coefficients.
	 *
	 * @return array [ a[], b[] ]
	 */
	private static function coefficients(): array {
		static $c = null;
		if ( null === $c ) {
			$a = array();
			$b = array();
			for ( $i = 0; $i < self::HASHES; $i++ ) {
				$a[] = ( crc32( 'helix-a-' . $i ) % ( self::PRIME - 1 ) ) + 1;
				$b[] = crc32( 'helix-b-' . $i ) % self::PRIME;
			}
			$c = array( $a, $b );
		}
		return $c;
	}

	/**
	 * Signature for a text, or '' if the text is too short to compare.
	 *
	 * @param string $text Plain body text.
	 * @return string Hex string (64 x 8 chars).
	 */
	public static function signature( string $text ): string {
		$words = Text::words( Text::lower( $text ) );
		$n     = count( $words );
		if ( $n < 50 ) {
			return '';
		}
		$shingles = array();
		for ( $i = 0; $i + self::SHINGLE <= $n; $i++ ) {
			$shingles[ crc32( implode( ' ', array_slice( $words, $i, self::SHINGLE ) ) ) % self::PRIME ] = true;
			if ( count( $shingles ) >= 4000 ) {
				break;
			}
		}
		list( $a, $b ) = self::coefficients();
		$mins          = array_fill( 0, self::HASHES, self::PRIME );
		foreach ( array_keys( $shingles ) as $x ) {
			for ( $h = 0; $h < self::HASHES; $h++ ) {
				$v = ( $a[ $h ] * $x + $b[ $h ] ) % self::PRIME;
				if ( $v < $mins[ $h ] ) {
					$mins[ $h ] = $v;
				}
			}
		}
		$hex = '';
		foreach ( $mins as $m ) {
			$hex .= sprintf( '%08x', $m );
		}
		return $hex;
	}

	/**
	 * Band keys for LSH.
	 *
	 * @param string $sig Signature hex.
	 * @return string[]
	 */
	public static function bands( string $sig ): array {
		$out = array();
		$w   = 8 * self::ROWS;
		for ( $i = 0; $i < self::BANDS; $i++ ) {
			$out[] = $i . ':' . substr( $sig, $i * $w, $w );
		}
		return $out;
	}

	/**
	 * Estimated Jaccard similarity of two signatures.
	 *
	 * @param string $s1 Signature.
	 * @param string $s2 Signature.
	 * @return float
	 */
	public static function similarity( string $s1, string $s2 ): float {
		if ( strlen( $s1 ) !== self::HASHES * 8 || strlen( $s2 ) !== self::HASHES * 8 ) {
			return 0.0;
		}
		$same = 0;
		for ( $i = 0; $i < self::HASHES; $i++ ) {
			if ( substr( $s1, $i * 8, 8 ) === substr( $s2, $i * 8, 8 ) ) {
				++$same;
			}
		}
		return $same / self::HASHES;
	}
}
