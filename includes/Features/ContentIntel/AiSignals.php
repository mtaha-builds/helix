<?php
/**
 * On-site heuristic estimate of machine-written prose. No external service, no model.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * Combines seven stylometric signals into a 0–100 estimate. This is an indicator for an editor
 * to look closer, not a verdict: human writers trip these signals too, and edited machine text
 * often trips none.
 */
final class AiSignals {

	/**
	 * Minimum body words before an estimate is produced.
	 *
	 * @var int
	 */
	const MIN_WORDS = 150;

	/**
	 * Phrases over-represented in LLM output (English).
	 *
	 * @var string[]
	 */
	const PHRASES_EN = array( 'delve into', 'delves into', 'delving into', "in today's fast-paced world", 'in today’s fast-paced world', "in today's digital age", 'in today’s digital age', "in today's dynamic", 'in today’s dynamic', "in today's competitive", 'in today’s competitive', "in today's world", 'in today’s world', 'in the ever-evolving', 'ever-evolving landscape', 'ever-changing landscape', "it's important to note", 'it’s important to note', 'it is important to note', 'it is worth noting', "it's worth noting", 'it’s worth noting', 'a testament to', 'seamlessly', 'seamless integration', 'navigate the complexities', 'navigating the complexities', 'the realm of', 'in the realm of', 'tapestry', 'unlock the potential', 'unlocking the potential', 'unleash the power', 'harness the power', 'game-changer', 'game changer', 'elevate your', 'embark on a journey', 'a myriad of', 'plethora of', 'in conclusion', 'when it comes to', 'look no further', 'whether you are a', "whether you're a", 'stands as a', 'serves as a testament', 'plays a crucial role', 'plays a pivotal role', 'pivotal role', 'crucial role in', 'cutting-edge', 'robust and scalable', 'paving the way', 'a deep dive', 'dive deep into', 'rest assured', 'foster a sense', 'at the forefront', 'meticulously', 'meticulous attention', 'not only enhances', 'cannot be overstated', 'treasure trove', 'bustling', 'vibrant tapestry', 'holistic approach', 'in summary', 'ultimately,', 'transformative', 'empower you to' );

	/**
	 * Phrases over-represented in LLM output (French).
	 *
	 * @var string[]
	 */
	const PHRASES_FR = array( 'dans un monde en constante évolution', 'en constante évolution', 'il est important de noter', 'il est essentiel de', 'il convient de noter', 'il est crucial de', 'joue un rôle crucial', 'joue un rôle essentiel', 'un rôle clé', 'un véritable témoignage', 'témoigne de', 'de manière transparente', 'en toute fluidité', 'plonger dans', 'plongeons dans', 'explorer les profondeurs', 'à l’ère du numérique', "à l'ère du numérique", 'dans le paysage actuel', 'paysage en constante', 'libérer le potentiel', 'exploiter la puissance', 'une myriade de', 'une pléthore de', 'en conclusion', 'en somme', 'que vous soyez', 'ne cherchez plus', 'à la pointe de', 'révolutionnaire', 'au cœur de', 'une approche holistique', 'en fin de compte', 'ouvrir la voie', 'méticuleusement', 'n’oublions pas', "n'oublions pas", 'sans aucun doute' );

	/**
	 * Sentence-initial transitions (English).
	 *
	 * @var string[]
	 */
	const TRANSITIONS_EN = array( 'moreover', 'furthermore', 'additionally', 'in addition', 'overall', 'ultimately', 'in conclusion', 'notably', 'importantly', 'consequently', 'nevertheless', 'similarly', 'conversely', 'indeed', 'thus', 'hence', 'in essence', 'to summarize', 'in summary', 'firstly', 'secondly', 'lastly', 'finally' );

	/**
	 * Sentence-initial transitions (French).
	 *
	 * @var string[]
	 */
	const TRANSITIONS_FR = array( 'de plus', 'en outre', 'par ailleurs', 'en conclusion', 'en somme', 'ainsi', 'enfin', 'notamment', 'cependant', 'néanmoins', 'par conséquent', 'en effet', 'de surcroît', 'premièrement', 'deuxièmement', 'en résumé', 'finalement', 'également', 'dès lors' );

	/**
	 * Signal weights (sum 1.0).
	 *
	 * @var array<string,float>
	 */
	const WEIGHTS = array(
		'phrases'     => 0.26,
		'burstiness'  => 0.18,
		'transitions' => 0.14,
		'uniform'     => 0.12,
		'triads'      => 0.10,
		'punctuation' => 0.10,
		'lexical'     => 0.10,
	);

	/**
	 * Analyse body paragraphs.
	 *
	 * @param string[] $paragraphs Paragraph texts (no headings).
	 * @param string   $lang       'en', 'fr' or 'other'.
	 * @return array { score:int|null, band:string, words:int, signals: array<string,array> }
	 */
	public static function analyse( array $paragraphs, string $lang ): array {
		$text  = implode( "\n", $paragraphs );
		$words = Text::words( $text );
		$n     = count( $words );
		if ( $n < self::MIN_WORDS || ! in_array( $lang, array( 'en', 'fr' ), true ) ) {
			return array(
				'score'   => null,
				'band'    => 'insufficient',
				'words'   => $n,
				'signals' => array(),
			);
		}

		$lower     = Text::lower( $text );
		$sentences = array();
		foreach ( $paragraphs as $p ) {
			foreach ( Text::sentences( $p ) as $s ) {
				$sentences[] = $s;
			}
		}
		$per1k = 1000 / $n;

		$signals = array();

		// 1. Stock phrases.
		$hits               = self::phrase_hits( $lower, 'fr' === $lang ? self::PHRASES_FR : self::PHRASES_EN );
		$cnt                = array_sum( $hits );
		$rate               = $cnt * $per1k;
		$signals['phrases'] = array(
			'value'    => round( $rate, 2 ),
			'strength' => Text::clamp01( $rate / 4 ),
			'detail'   => array_slice( array_keys( $hits ), 0, 8 ),
			'count'    => $cnt,
		);

		// 2. Burstiness: humans vary sentence length more.
		$lens = array();
		foreach ( $sentences as $s ) {
			$lens[] = Text::word_count( $s );
		}
		list( $mean, $cv )     = Text::mean_cv( $lens );
		$signals['burstiness'] = array(
			'value'    => round( $cv, 2 ),
			'strength' => count( $lens ) >= 6 ? Text::clamp01( ( 0.55 - $cv ) / 0.3 ) : 0.0,
			'mean'     => round( $mean, 1 ),
		);

		// 3. Sentence-initial transitions.
		$trans = 'fr' === $lang ? self::TRANSITIONS_FR : self::TRANSITIONS_EN;
		$tcnt  = 0;
		foreach ( $sentences as $s ) {
			$head = Text::lower( substr( $s, 0, 40 ) );
			foreach ( $trans as $t ) {
				if ( 0 === strpos( $head, $t ) && preg_match( '/^' . preg_quote( $t, '/' ) . '\b/u', $head ) ) {
					++$tcnt;
					break;
				}
			}
		}
		$tratio                 = count( $sentences ) ? $tcnt / count( $sentences ) : 0;
		$signals['transitions'] = array(
			'value'    => round( $tratio, 3 ),
			'strength' => Text::clamp01( ( $tratio - 0.06 ) / 0.14 ),
			'count'    => $tcnt,
		);

		// 4. Uniform paragraph lengths.
		$plens = array();
		foreach ( $paragraphs as $p ) {
			$c = Text::word_count( $p );
			if ( $c >= 12 ) {
				$plens[] = $c;
			}
		}
		list( , $pcv )      = Text::mean_cv( $plens );
		$signals['uniform'] = array(
			'value'    => round( $pcv, 2 ),
			'strength' => count( $plens ) >= 4 ? Text::clamp01( ( 0.45 - $pcv ) / 0.3 ) : 0.0,
			'count'    => count( $plens ),
		);

		// 5. Lists of three ("fast, simple, and secure").
		$conj              = 'fr' === $lang ? '(?:et|ou)' : '(?:and|or)';
		$triads            = preg_match_all( '/\b[\p{L}\-]+(?: [\p{L}\-]+)?, [\p{L}\-]+(?: [\p{L}\-]+)?,? ' . $conj . ' [\p{L}\-]+/u', $lower );
		$trate             = (int) $triads * $per1k;
		$signals['triads'] = array(
			'value'    => round( $trate, 2 ),
			'strength' => Text::clamp01( ( $trate - 1.5 ) / 4 ),
			'count'    => (int) $triads,
		);

		// 6. Em-dash and colon density.
		$dashes                 = preg_match_all( '/\x{2014}|\s--\s/u', $text );
		$colons                 = preg_match_all( '/\p{L}:\s/u', $text );
		$prate                  = ( (int) $dashes + 0.5 * (int) $colons ) * $per1k;
		$signals['punctuation'] = array(
			'value'    => round( $prate, 2 ),
			'strength' => Text::clamp01( ( $prate - 2 ) / 8 ),
			'dashes'   => (int) $dashes,
			'colons'   => (int) $colons,
		);

		// 7. Lexical variety: moving-average type-token ratio (length-normalised).
		$mattr              = self::mattr( array_map( array( Text::class, 'lower' ), $words ), 100 );
		$signals['lexical'] = array(
			'value'    => round( $mattr, 3 ),
			'strength' => Text::clamp01( ( 0.66 - $mattr ) / 0.12 ),
		);

		$score = 0.0;
		foreach ( self::WEIGHTS as $k => $w ) {
			$score += $w * $signals[ $k ]['strength'];
		}
		// Scale: a text where every signal fires fully maps to 100; one strong signal alone stays "unlikely".
		$score = (int) round( min( 100, $score * 125 ) );

		return array(
			'score'   => $score,
			'band'    => self::band( $score ),
			'words'   => $n,
			'signals' => $signals,
		);
	}

	/**
	 * Band for a score.
	 *
	 * @param int|null $score Score.
	 * @return string unlikely|possible|likely|insufficient
	 */
	public static function band( $score ): string {
		if ( null === $score ) {
			return 'insufficient';
		}
		if ( $score >= 65 ) {
			return 'likely';
		}
		return $score >= 35 ? 'possible' : 'unlikely';
	}

	/**
	 * Count phrase occurrences.
	 *
	 * @param string   $lower   Lower-cased text.
	 * @param string[] $phrases Phrases.
	 * @return array<string,int>
	 */
	public static function phrase_hits( string $lower, array $phrases ): array {
		$hits = array();
		// Longest first, and remove each match so overlapping shorter phrases are not double-counted.
		usort(
			$phrases,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$work = $lower;
		foreach ( $phrases as $p ) {
			$c = substr_count( $work, $p );
			if ( $c > 0 ) {
				$work         = str_replace( $p, ' ', $work );
				$key          = str_replace( '’', "'", $p );
				$hits[ $key ] = ( isset( $hits[ $key ] ) ? $hits[ $key ] : 0 ) + $c;
			}
		}
		arsort( $hits );
		return $hits;
	}

	/**
	 * Regex pieces used for highlighting in the detail view.
	 *
	 * @param string $lang Language.
	 * @return array<string,string> kind => regex
	 */
	public static function highlight_patterns( string $lang ): array {
		$phrases = 'fr' === $lang ? self::PHRASES_FR : self::PHRASES_EN;
		$trans   = 'fr' === $lang ? self::TRANSITIONS_FR : self::TRANSITIONS_EN;
		usort(
			$phrases,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$p = implode( '|', array_map( array( __CLASS__, 'q' ), $phrases ) );
		$t = implode( '|', array_map( array( __CLASS__, 'q' ), $trans ) );
		return array(
			'phrase'     => '/(?<![\p{L}])(?:' . $p . ')(?![\p{L}])/iu',
			'transition' => '/(?:^|(?<=[.!?]\s))(?:' . $t . ')\b,?/iu',
			'dash'       => '/\x{2014}/u',
		);
	}

	/**
	 * Quote for regex.
	 *
	 * @param string $s String.
	 * @return string
	 */
	public static function q( string $s ): string {
		return preg_quote( $s, '/' );
	}

	/**
	 * Moving-average type-token ratio.
	 *
	 * @param string[] $words  Lower-case words.
	 * @param int      $window Window size.
	 * @return float
	 */
	private static function mattr( array $words, int $window ): float {
		$n = count( $words );
		if ( $n <= $window ) {
			return $n ? count( array_unique( $words ) ) / $n : 0.0;
		}
		$counts = array();
		$types  = 0;
		for ( $i = 0; $i < $window; $i++ ) {
			$w = $words[ $i ];
			if ( empty( $counts[ $w ] ) ) {
				$counts[ $w ] = 0;
				++$types;
			}
			++$counts[ $w ];
		}
		$sum   = $types / $window;
		$steps = 1;
		for ( $i = $window; $i < $n; $i++ ) {
			$out = $words[ $i - $window ];
			--$counts[ $out ];
			if ( 0 === $counts[ $out ] ) {
				--$types;
			}
			$in = $words[ $i ];
			if ( empty( $counts[ $in ] ) ) {
				$counts[ $in ] = 0;
				++$types;
			}
			++$counts[ $in ];
			$sum += $types / $window;
			++$steps;
		}
		return $sum / $steps;
	}
}
