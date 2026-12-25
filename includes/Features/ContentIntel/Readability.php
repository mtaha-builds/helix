<?php
/**
 * Readability: Flesch reading ease (English), Kandel–Moles (French), long sentences, passive
 * voice (English) and heading structure.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * Formula-based estimates. Syllables are counted heuristically, so scores are approximate.
 */
final class Readability {

	/**
	 * Irregular English past participles for the passive heuristic.
	 *
	 * @var string
	 */
	const IRREGULAR = 'known|built|made|done|given|taken|written|shown|seen|found|chosen|held|kept|left|lost|paid|put|read|run|said|sent|set|sold|spent|told|thought|understood|won|worn|broken|driven|eaten|fallen|forgotten|gotten|hidden|spoken|stolen|frozen|grown|thrown|drawn|brought|bought|caught|taught|felt|meant|met|led|cut|hit|shut|split|spread|begun|sung|swum|drunk|rung|bound|ground|wound|laid|hung|struck|dealt|sought|fed|bred|fled|shed|lit|slid|spun|stuck|sworn|torn|woken|forbidden|undertaken|overseen|rebuilt|designed|installed';

	/**
	 * Analyse.
	 *
	 * @param array  $doc  Extracted document.
	 * @param string $lang Language.
	 * @return array
	 */
	public static function analyse( array $doc, string $lang ): array {
		$paragraphs = array();
		$headings   = array();
		foreach ( $doc['blocks'] as $b ) {
			if ( 'h' === $b['type'] ) {
				$headings[] = array(
					'level' => (int) $b['level'],
					'text'  => $b['text'],
				);
			} elseif ( Text::word_count( $b['text'] ) >= 4 ) {
				$paragraphs[] = $b['text'];
			}
		}

		$sentences = array();
		foreach ( $paragraphs as $p ) {
			foreach ( Text::sentences( $p ) as $s ) {
				$sentences[] = $s;
			}
		}
		$wc         = 0;
		$syll       = 0;
		$long       = 0;
		$passive    = 0;
		$long_at    = 'fr' === $lang ? 30 : 25;
		$passive_re = '/\b(am|is|are|was|were|be|been|being|get|gets|got)\s+(?:\w+ly\s+)?(\w+ed|' . self::IRREGULAR . ')\b/i';
		foreach ( $sentences as $s ) {
			$ws  = Text::words( $s );
			$c   = count( $ws );
			$wc += $c;
			if ( $c > $long_at ) {
				++$long;
			}
			if ( 'en' === $lang ) {
				foreach ( $ws as $w ) {
					$syll += Text::syllables( $w, 'en' );
				}
				if ( preg_match( $passive_re, $s ) ) {
					++$passive;
				}
			} elseif ( 'fr' === $lang ) {
				foreach ( $ws as $w ) {
					$syll += Text::syllables( $w, 'fr' );
				}
			}
		}
		$ns = count( $sentences );

		$score   = null;
		$formula = '';
		if ( $ns >= 3 && $wc >= 100 && in_array( $lang, array( 'en', 'fr' ), true ) ) {
			$wps = $wc / $ns;
			$spw = $syll / max( 1, $wc );
			if ( 'en' === $lang ) {
				$score   = 206.835 - 1.015 * $wps - 84.6 * $spw;
				$formula = 'flesch';
			} else {
				$score   = 207 - 1.015 * $wps - 73.6 * $spw;
				$formula = 'kandel-moles';
			}
			$score = (int) round( max( 0, min( 100, $score ) ) );
		}

		return array(
			'score'          => $score,
			'formula'        => $formula,
			'grade'          => self::grade( $score ),
			'sentences'      => $ns,
			'avg_sentence'   => $ns ? round( $wc / $ns, 1 ) : 0,
			'long_sentences' => $long,
			'long_ratio'     => $ns ? round( $long / $ns, 3 ) : 0,
			'long_at'        => $long_at,
			'passive'        => 'en' === $lang ? $passive : null,
			'passive_ratio'  => ( 'en' === $lang && $ns ) ? round( $passive / $ns, 3 ) : null,
			'headings'       => self::headings( $headings, $wc ),
		);
	}

	/**
	 * Grade label key for a score.
	 *
	 * @param int|null $score Score.
	 * @return string
	 */
	public static function grade( $score ): string {
		if ( null === $score ) {
			return 'n/a';
		}
		if ( $score >= 70 ) {
			return 'easy';
		}
		if ( $score >= 50 ) {
			return 'standard';
		}
		if ( $score >= 30 ) {
			return 'difficult';
		}
		return 'very-difficult';
	}

	/**
	 * Heading structure problems.
	 *
	 * @param array $headings Headings in order.
	 * @param int   $words    Body words.
	 * @return array { outline: array, issues: string[] }
	 */
	private static function headings( array $headings, int $words ): array {
		$issues = array();
		$h1     = 0;
		$prev   = 0;
		$skips  = array();
		$empty  = 0;
		foreach ( $headings as $h ) {
			if ( 1 === $h['level'] ) {
				++$h1;
			}
			if ( $prev && $h['level'] > $prev + 1 ) {
				$skips[] = 'H' . $prev . '→H' . $h['level'];
			}
			if ( '' === trim( $h['text'] ) ) {
				++$empty;
			}
			$prev = $h['level'];
		}
		if ( $h1 > 1 ) {
			$issues[] = 'multiple_h1';
		}
		if ( $skips ) {
			$issues[] = 'skipped_level';
		}
		if ( empty( $headings ) && $words >= 600 ) {
			$issues[] = 'no_headings';
		}
		return array(
			'count'   => count( $headings ),
			'h1'      => $h1,
			'skips'   => array_slice( array_values( array_unique( $skips ) ), 0, 5 ),
			'issues'  => $issues,
			'outline' => array_slice( $headings, 0, 60 ),
		);
	}
}
