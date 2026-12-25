<?php
/**
 * Plain-text helpers for Content intelligence: words, sentences, language, syllables.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless text utilities. All functions are UTF-8 safe and work without intl.
 */
final class Text {

	/**
	 * Frequent English function words used for language detection.
	 *
	 * @var string[]
	 */
	const STOP_EN = array( 'the', 'and', 'of', 'to', 'is', 'in', 'that', 'it', 'for', 'with', 'as', 'on', 'are', 'this', 'be', 'by', 'you', 'your', 'we', 'our', 'from', 'or', 'an', 'at', 'have', 'can', 'will', 'not', 'was', 'they', 'which', 'their', 'has', 'more', 'all', 'but' );

	/**
	 * Frequent French function words used for language detection.
	 *
	 * @var string[]
	 */
	const STOP_FR = array( 'le', 'la', 'les', 'de', 'des', 'du', 'et', 'est', 'un', 'une', 'que', 'qui', 'pour', 'dans', 'sur', 'pas', 'au', 'aux', 'avec', 'ce', 'cette', 'nous', 'vous', 'votre', 'vos', 'sont', 'par', 'plus', 'ou', 'leur', 'ses', 'son', 'sa', 'mais', 'été', 'être' );

	/**
	 * Lower-case a string (multibyte when available).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/**
	 * Character length.
	 *
	 * @param string $s Text.
	 * @return int
	 */
	public static function len( string $s ): int {
		return function_exists( 'mb_strlen' ) ? (int) mb_strlen( $s, 'UTF-8' ) : strlen( $s );
	}

	/**
	 * Normalise whitespace.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function squish( string $s ): string {
		$s = preg_replace( '/[\x{00A0}\x{2007}\x{202F}\s]+/u', ' ', $s );
		return trim( (string) $s );
	}

	/**
	 * Words (letters, digits, apostrophes and inner hyphens).
	 *
	 * @param string $s Text.
	 * @return string[]
	 */
	public static function words( string $s ): array {
		if ( '' === $s ) {
			return array();
		}
		preg_match_all( "/[\\p{L}\\p{N}]+(?:['\x{2019}\\-][\\p{L}\\p{N}]+)*/u", $s, $m );
		return isset( $m[0] ) ? $m[0] : array();
	}

	/**
	 * Word count.
	 *
	 * @param string $s Text.
	 * @return int
	 */
	public static function word_count( string $s ): int {
		return count( self::words( $s ) );
	}

	/**
	 * Split a block of text into sentences.
	 *
	 * @param string $s Text (one paragraph or more).
	 * @return string[]
	 */
	public static function sentences( string $s ): array {
		$s = self::squish( $s );
		if ( '' === $s ) {
			return array();
		}
		// Protect common abbreviations so they do not end a sentence.
		$s     = preg_replace( '/\b(e\.g|i\.e|etc|vs|Mr|Mrs|Ms|Dr|St|M|Mme|p\.ex|env|No|Inc|Ltd)\./u', '$1<DOT>', $s );
		$parts = preg_split( '/(?<=[.!?\x{2026}])["\x{201D}\x{00BB}\)]?\s+(?=["\x{201C}\x{00AB}\(]?[\p{Lu}\p{N}])/u', (string) $s );
		$out   = array();
		foreach ( (array) $parts as $p ) {
			$p = trim( str_replace( '<DOT>', '.', $p ) );
			if ( '' !== $p && self::word_count( $p ) > 0 ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * Detect English or French using stopword frequency.
	 *
	 * @param string $s Plain text.
	 * @return string 'en', 'fr' or 'other'.
	 */
	public static function language( string $s ): string {
		$words = array_slice( self::words( self::lower( $s ) ), 0, 600 );
		if ( count( $words ) < 8 ) {
			return 'other';
		}
		$en  = array_flip( self::STOP_EN );
		$fr  = array_flip( self::STOP_FR );
		$hen = 0;
		$hfr = 0;
		foreach ( $words as $w ) {
			if ( isset( $en[ $w ] ) ) {
				++$hen;
			}
			if ( isset( $fr[ $w ] ) ) {
				++$hfr;
			}
			// Elided French articles: l'entreprise, d'une, qu'il.
			if ( preg_match( "/^(l|d|qu|n|s|j|c)['\x{2019}]/u", $w ) ) {
				++$hfr;
			}
		}
		$n = count( $words );
		if ( max( $hen, $hfr ) / $n < 0.08 ) {
			return 'other';
		}
		return $hfr > $hen ? 'fr' : 'en';
	}

	/**
	 * Estimated syllables in a word (vowel-group heuristic, per language).
	 *
	 * @param string $word Word.
	 * @param string $lang 'en' or 'fr'.
	 * @return int
	 */
	public static function syllables( string $word, string $lang ): int {
		$w = self::lower( $word );
		$w = preg_replace( '/[^\p{L}]/u', '', $w );
		if ( '' === $w ) {
			return 0;
		}
		if ( 'fr' === $lang ) {
			$stem = preg_replace( '/(es|e|ent)$/u', '', $w );
			$w    = ( null === $stem || '' === $stem ) ? $w : $stem;
			preg_match_all( '/[aeiouyàâäéèêëîïôöùûüÿœæ]+/u', $w, $m );
			return max( 1, count( $m[0] ) );
		}
		if ( strlen( $w ) <= 3 ) {
			return 1;
		}
		$w = preg_replace( '/(?:[^laeiouy]es|ed|[^laeiouy]e)$/', '', $w );
		$w = preg_replace( '/^y/', '', (string) $w );
		preg_match_all( '/[aeiouy]+/', (string) $w, $m );
		return max( 1, count( $m[0] ) );
	}

	/**
	 * Mean and coefficient of variation of a list of numbers.
	 *
	 * @param int[]|float[] $xs Numbers.
	 * @return array [ mean, cv ]
	 */
	public static function mean_cv( array $xs ): array {
		$n = count( $xs );
		if ( $n < 2 ) {
			return array( $n ? (float) $xs[0] : 0.0, 0.0 );
		}
		$mean = array_sum( $xs ) / $n;
		if ( $mean <= 0 ) {
			return array( 0.0, 0.0 );
		}
		$var = 0.0;
		foreach ( $xs as $x ) {
			$var += ( $x - $mean ) * ( $x - $mean );
		}
		$sd = sqrt( $var / ( $n - 1 ) );
		return array( $mean, $sd / $mean );
	}

	/**
	 * Clamp to 0..1.
	 *
	 * @param float $x Value.
	 * @return float
	 */
	public static function clamp01( float $x ): float {
		return max( 0.0, min( 1.0, $x ) );
	}
}
