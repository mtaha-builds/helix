<?php
/**
 * Built-in writing helper: extractive meta descriptions, title variants and readability hints.
 * Pure PHP rules only. No AI service, no network, nothing leaves the site.
 *
 * @package Helix
 */

namespace Helix\Features\A11yFixes;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless text analysis. Every method is deterministic and safe to unit-test without WordPress.
 */
final class Writer {

	/**
	 * Meta description target window (characters). Google shows roughly 120-160.
	 */
	const META_MIN = 70;
	const META_MAX = 155;

	/**
	 * Title window (characters).
	 */
	const TITLE_MIN = 30;
	const TITLE_MAX = 60;

	/**
	 * Long sentence thresholds (words) per language family.
	 */
	const LONG_SENTENCE = array(
		'en' => 25,
		'fr' => 30,
		'*'  => 28,
	);

	/**
	 * Long paragraph threshold (words).
	 */
	const LONG_PARAGRAPH = 150;

	/**
	 * Abbreviations that end with a dot but do not end a sentence.
	 */
	const ABBREVIATIONS = array( 'mr', 'mrs', 'ms', 'dr', 'prof', 'sr', 'jr', 'st', 'vs', 'etc', 'e.g', 'i.e', 'inc', 'ltd', 'co', 'no', 'fig', 'approx', 'dept', 'est', 'mt', 'jan', 'feb', 'mar', 'apr', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec', 'm', 'mme', 'mlle', 'p', 'pp', 'env', 'cf' );

	/**
	 * Common irregular past participles (for the passive-voice heuristic).
	 */
	const IRREGULAR = array( 'been', 'begun', 'bitten', 'blown', 'born', 'borne', 'bought', 'brought', 'built', 'caught', 'chosen', 'come', 'cut', 'dealt', 'done', 'drawn', 'driven', 'eaten', 'fallen', 'felt', 'found', 'forgiven', 'forgotten', 'frozen', 'given', 'gone', 'grown', 'heard', 'held', 'hidden', 'hit', 'hung', 'hurt', 'kept', 'known', 'laid', 'led', 'left', 'lent', 'lost', 'made', 'meant', 'met', 'paid', 'put', 'read', 'ridden', 'run', 'said', 'seen', 'sent', 'set', 'shaken', 'shown', 'shut', 'sold', 'spent', 'spoken', 'spread', 'stolen', 'struck', 'sung', 'taken', 'taught', 'thrown', 'told', 'thought', 'understood', 'undone', 'won', 'worn', 'written' );

	/**
	 * Words ending in -ed that are usually adjectives after "is/are" (to keep false positives down).
	 */
	const NOT_PASSIVE = array( 'tired', 'bored', 'interested', 'excited', 'pleased', 'worried', 'scared', 'married', 'based', 'located', 'situated', 'supposed', 'used', 'concerned', 'required', 'needed', 'red', 'bed', 'shed', 'need', 'feed', 'seed', 'speed', 'indeed', 'hundred', 'sacred', 'naked', 'wicked', 'rugged', 'ragged', 'beloved', 'learned', 'aged', 'detailed', 'advanced', 'experienced', 'qualified', 'dedicated', 'committed', 'limited', 'talented', 'skilled', 'designed' );

	/**
	 * Hard word => simpler alternatives (plain-language lists, English).
	 */
	const SIMPLER = array(
		'accordingly'    => 'so',
		'accomplish'     => 'do, finish',
		'acquire'        => 'get, buy',
		'additional'     => 'more, extra',
		'advantageous'   => 'helpful',
		'aforementioned' => 'this, that',
		'approximately'  => 'about',
		'ascertain'      => 'find out',
		'assistance'     => 'help',
		'attempt'        => 'try',
		'beneficial'     => 'helpful',
		'capability'     => 'ability',
		'commence'       => 'start, begin',
		'communicate'    => 'tell, talk',
		'component'      => 'part',
		'comprehensive'  => 'full, complete',
		'consequently'   => 'so',
		'constitute'     => 'make up, form',
		'demonstrate'    => 'show',
		'designate'      => 'name, choose',
		'determine'      => 'decide, find out',
		'endeavour'      => 'try',
		'endeavor'       => 'try',
		'equivalent'     => 'equal, the same',
		'expedite'       => 'speed up',
		'facilitate'     => 'help, make easier',
		'frequently'     => 'often',
		'furthermore'    => 'also',
		'however'        => 'but',
		'implement'      => 'carry out, do',
		'indicate'       => 'show, say',
		'initial'        => 'first',
		'initiate'       => 'start',
		'leverage'       => 'use',
		'magnitude'      => 'size',
		'methodology'    => 'method',
		'modification'   => 'change',
		'nevertheless'   => 'still, but',
		'numerous'       => 'many',
		'objective'      => 'aim, goal',
		'obtain'         => 'get',
		'optimal'        => 'best',
		'optimum'        => 'best',
		'participate'    => 'take part',
		'perform'        => 'do',
		'possess'        => 'have, own',
		'previously'     => 'before',
		'prior'          => 'earlier, before',
		'prioritize'     => 'rank, focus on',
		'proficiency'    => 'skill',
		'purchase'       => 'buy',
		'regarding'      => 'about',
		'remainder'      => 'rest',
		'requirement'    => 'need',
		'subsequently'   => 'later, then',
		'substantial'    => 'large, big',
		'sufficient'     => 'enough',
		'terminate'      => 'end, stop',
		'therefore'      => 'so',
		'transmit'       => 'send',
		'utilization'    => 'use',
		'utilisation'    => 'use',
		'utilize'        => 'use',
		'utilise'        => 'use',
		'validate'       => 'check, confirm',
		'whereas'        => 'but, while',
		'with regard to' => 'about',
		'in order to'    => 'to',
		'at this point in time' => 'now',
		'due to the fact that'  => 'because',
		'in the event that'     => 'if',
		'a large number of'     => 'many',
		'prior to'              => 'before',
	);

	/**
	 * Language family of a locale ("en_US" -> "en").
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	public static function lang( $locale ) {
		$l = strtolower( substr( (string) $locale, 0, 2 ) );
		return preg_match( '/^[a-z]{2}$/', $l ) ? $l : 'en';
	}

	/**
	 * HTML (blocks, shortcodes, page-builder markup) to plain text with paragraph breaks.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function plain_text( $html ) {
		$html = (string) $html;
		$html = preg_replace( '#<!--.*?-->#s', ' ', $html );
		$html = preg_replace( '#<(script|style|noscript|svg|template|iframe|figure[^>]*class="[^"]*wp-block-embed)[^>]*>.*?</\1>#is', ' ', $html );
		$html = preg_replace( '#<(figcaption)[^>]*>.*?</figcaption>#is', ' ', $html );
		$html = preg_replace( '#\[/?[a-zA-Z0-9_-]+[^\]]*\]#', ' ', $html );
		$html = preg_replace( '#</(p|div|h[1-6]|li|blockquote|section|article|tr|dd|dt|pre)>|<br\s*/?>#i', "\n\n", $html );
		$text = html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( "\xC2\xA0", ' ', $text );
		$text = preg_replace( "/[ \t\r\f\v]+/u", ' ', $text );
		$text = preg_replace( "/ *\n */", "\n", $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( (string) $text );
	}

	/**
	 * Paragraphs of plain text.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function paragraphs( $text ) {
		$out = array();
		foreach ( preg_split( "/\n{2,}/", (string) $text ) as $p ) {
			$p = trim( preg_replace( '/\s+/u', ' ', $p ) );
			if ( '' !== $p ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * Split text into sentences (abbreviation-aware; headings without a full stop stay separate).
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function sentences( $text ) {
		$out = array();
		foreach ( self::paragraphs( $text ) as $p ) {
			$parts = preg_split( '/(?<=[.!?…])["”»)\']?\s+(?=["“«(\']?[\p{Lu}0-9])/u', $p );
			$buf   = '';
			foreach ( (array) $parts as $part ) {
				$buf = '' === $buf ? $part : $buf . ' ' . $part;
				if ( preg_match( '/(?:^|\s)([\p{L}.]+)\.$/u', $buf, $m ) && in_array( strtolower( rtrim( $m[1], '.' ) ), self::ABBREVIATIONS, true ) ) {
					continue;
				}
				$out[] = trim( $buf );
				$buf   = '';
			}
			if ( '' !== $buf ) {
				$out[] = trim( $buf );
			}
		}
		return array_values( array_filter( $out, 'strlen' ) );
	}

	/**
	 * Words of a string.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function words( $text ) {
		preg_match_all( "/[\p{L}\p{N}][\p{L}\p{N}'’-]*/u", (string) $text, $m );
		return $m[0];
	}

	/**
	 * Character length (multibyte safe).
	 *
	 * @param string $s String.
	 * @return int
	 */
	public static function len( $s ) {
		$s = (string) $s;
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $s, 'UTF-8' );
		}
		// Fallback for installs without mbstring: count UTF-8 characters by
		// stripping continuation bytes (0x80-0xBF). utf8_decode() was removed
		// in PHP 8.2.
		return strlen( preg_replace( '/[\x80-\xBF]/', '', $s ) );
	}

	/**
	 * Estimated English syllables of a word.
	 *
	 * @param string $word Word.
	 * @return int
	 */
	public static function syllables( $word ) {
		$w = strtolower( preg_replace( '/[^a-z]/i', '', (string) $word ) );
		if ( '' === $w ) {
			return 0;
		}
		if ( strlen( $w ) <= 3 ) {
			return 1;
		}
		$w = preg_replace( '/(?:[^laeiouy]es|ed|[^laeiouy]e)$/', '', $w );
		$w = preg_replace( '/^y/', '', $w );
		preg_match_all( '/[aeiouy]{1,2}/', $w, $m );
		return max( 1, count( $m[0] ) );
	}

	/**
	 * Cut a string at a word boundary to at most $max characters.
	 *
	 * @param string $s   String.
	 * @param int    $max Max chars.
	 * @param string $end Suffix when cut.
	 * @return string
	 */
	public static function clip( $s, $max, $end = '…' ) {
		$s = trim( (string) $s );
		if ( self::len( $s ) <= $max ) {
			return $s;
		}
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max - self::len( $end ), 'UTF-8' ) : substr( $s, 0, $max - 1 );
		$sp  = function_exists( 'mb_strrpos' ) ? mb_strrpos( $cut, ' ', 0, 'UTF-8' ) : strrpos( $cut, ' ' );
		if ( false !== $sp && $sp > $max * 0.6 ) {
			$cut = function_exists( 'mb_substr' ) ? mb_substr( $cut, 0, $sp, 'UTF-8' ) : substr( $cut, 0, $sp );
		}
		return rtrim( $cut, ' ,;:-–—' ) . $end;
	}

	/**
	 * Extractive meta description candidates from the page's own sentences.
	 * Scoring: early position, overlap with title words, sentence length near the target window,
	 * penalties for questions, calls to action without content, and link-only text.
	 *
	 * @param string $text  Plain text.
	 * @param string $title Page title.
	 * @param int    $limit Number of candidates.
	 * @return array[] [ text, length, score, source, fits ]
	 */
	public static function meta_suggestions( $text, $title = '', $limit = 3 ) {
		$sentences = self::sentences( $text );
		$title_w   = array();
		foreach ( self::words( strtolower( (string) $title ) ) as $w ) {
			if ( self::len( $w ) > 3 ) {
				$title_w[ $w ] = true;
			}
		}
		$scored = array();
		$n      = count( $sentences );
		foreach ( $sentences as $i => $s ) {
			$words = self::words( $s );
			$wc    = count( $words );
			$len   = self::len( $s );
			if ( $wc < 6 || $len < 40 || ! preg_match( '/[.!?…]$/u', $s ) ) {
				continue; // Fragments, headings, buttons.
			}
			$score  = 1.0 - min( 0.6, $i / max( 8, $n ) ); // Earlier is better.
			$hits   = 0;
			foreach ( $words as $w ) {
				if ( isset( $title_w[ strtolower( $w ) ] ) ) {
					++$hits;
				}
			}
			$score += min( 0.6, 0.2 * $hits );
			if ( $len >= self::META_MIN && $len <= self::META_MAX ) {
				$score += 0.5;
			} elseif ( $len > self::META_MAX ) {
				$score -= min( 0.5, ( $len - self::META_MAX ) / 300 );
			}
			if ( preg_match( '/\?$/u', $s ) ) {
				$score -= 0.3;
			}
			if ( preg_match( '/^(click|read more|learn more|contact us|call|subscribe|sign up|cliquez|en savoir plus)/iu', $s ) ) {
				$score -= 0.5;
			}
			if ( preg_match( '#https?://#', $s ) ) {
				$score -= 0.4;
			}
			$scored[] = array(
				'i'     => $i,
				's'     => $s,
				'len'   => $len,
				'score' => $score,
			);
		}
		usort(
			$scored,
			static function ( $a, $b ) {
				return $b['score'] <=> $a['score'] ?: $a['i'] <=> $b['i'];
			}
		);

		$out  = array();
		$seen = array();
		foreach ( $scored as $row ) {
			$candidate = $row['s'];
			$source    = 'sentence';
			// Too short: join with the next sentence when the pair still fits.
			if ( $row['len'] < self::META_MIN && isset( $sentences[ $row['i'] + 1 ] ) ) {
				$pair = $candidate . ' ' . $sentences[ $row['i'] + 1 ];
				if ( self::len( $pair ) <= self::META_MAX ) {
					$candidate = $pair;
					$source    = 'sentences';
				}
			}
			if ( self::len( $candidate ) > self::META_MAX ) {
				$candidate = self::clip( $candidate, self::META_MAX );
				$source    = 'shortened';
			}
			$key = strtolower( $candidate );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$len          = self::len( $candidate );
			$out[]        = array(
				'text'   => $candidate,
				'length' => $len,
				'score'  => round( $row['score'], 2 ),
				'source' => $source,
				'fits'   => $len >= self::META_MIN && $len <= self::META_MAX,
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Title variants within the length window, built only from words already on the page.
	 *
	 * @param string   $title    Current title.
	 * @param string   $site     Site name.
	 * @param string[] $headings Headings in the content (in order).
	 * @param string   $term     Primary category / term name (optional).
	 * @return array[] [ text, length, source, fits ]
	 */
	public static function title_suggestions( $title, $site = '', array $headings = array(), $term = '' ) {
		$title = trim( preg_replace( '/\s+/u', ' ', (string) $title ) );
		$site  = trim( (string) $site );
		$cands = array();
		$sep   = ' – ';

		if ( '' !== $title ) {
			if ( self::len( $title ) > self::TITLE_MAX ) {
				// Drop a trailing clause after a separator first, then cut at a word boundary.
				$parts = preg_split( '/\s+[|:–—-]\s+/u', $title );
				if ( count( $parts ) > 1 && self::len( $parts[0] ) >= self::TITLE_MIN && self::len( $parts[0] ) <= self::TITLE_MAX ) {
					$cands[] = array( $parts[0], 'title_main_part' );
				}
				$cands[] = array( self::clip( $title, self::TITLE_MAX, '' ), 'title_shortened' );
			} else {
				if ( '' !== $site && self::len( $title . $sep . $site ) <= self::TITLE_MAX && false === stripos( $title, $site ) ) {
					$cands[] = array( $title . $sep . $site, 'title_site' );
				}
				if ( '' !== $term && self::len( $title . $sep . $term ) <= self::TITLE_MAX && false === stripos( $title, $term ) ) {
					$cands[] = array( $title . $sep . $term, 'title_term' );
				}
				if ( self::len( $title ) >= self::TITLE_MIN ) {
					$cands[] = array( $title, 'title_current' );
				}
			}
		}
		foreach ( array_slice( $headings, 0, 6 ) as $h ) {
			$h = trim( preg_replace( '/\s+/u', ' ', self::strip( $h ) ) );
			$l = self::len( $h );
			if ( $l < 12 || 0 === strcasecmp( $h, $title ) ) {
				continue;
			}
			if ( $l < self::TITLE_MIN && '' !== $title && self::len( $title . ': ' . $h ) <= self::TITLE_MAX ) {
				$cands[] = array( $title . ': ' . $h, 'title_heading' );
			} elseif ( $l >= self::TITLE_MIN && $l <= self::TITLE_MAX ) {
				$cands[] = array( $h, 'heading' );
			}
		}

		$out  = array();
		$seen = array();
		foreach ( $cands as $c ) {
			$key = strtolower( $c[0] );
			if ( '' === $c[0] || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$len          = self::len( $c[0] );
			$out[]        = array(
				'text'   => $c[0],
				'length' => $len,
				'source' => $c[1],
				'fits'   => $len >= self::TITLE_MIN && $len <= self::TITLE_MAX,
			);
			if ( count( $out ) >= 4 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Passive-voice candidates in one sentence (English heuristic: a form of "to be" + past participle).
	 *
	 * @param string $sentence Sentence.
	 * @return string[] Matched phrases.
	 */
	public static function passive_phrases( $sentence ) {
		$irr = implode( '|', self::IRREGULAR );
		$re  = '/\b(am|is|are|was|were|be|been|being|is not|are not|was not|were not|isn\'t|aren\'t|wasn\'t|weren\'t)\s+(?:(?:\w+ly)\s+)?(\w+ed|' . $irr . ')\b(?:\s+by\b)?/i';
		if ( ! preg_match_all( $re, (string) $sentence, $m, PREG_SET_ORDER ) ) {
			return array();
		}
		$out = array();
		foreach ( $m as $hit ) {
			$participle = strtolower( $hit[2] );
			if ( in_array( $participle, self::NOT_PASSIVE, true ) && false === stripos( $hit[0], ' by' ) ) {
				continue;
			}
			$out[] = $hit[0];
		}
		return $out;
	}

	/**
	 * Hard words / wordy phrases found in text, with simpler alternatives.
	 *
	 * @param string $text Text.
	 * @return array[] [ word, simpler, count ]
	 */
	public static function hard_words( $text ) {
		$lower = ' ' . strtolower( preg_replace( '/\s+/u', ' ', (string) $text ) ) . ' ';
		$out   = array();
		foreach ( self::SIMPLER as $word => $simpler ) {
			$n = preg_match_all( '/(?<![\p{L}])' . preg_quote( $word, '/' ) . '(?:s|d|ed|es|ing)?(?![\p{L}])/u', $lower );
			if ( $n ) {
				$out[] = array(
					'word'    => $word,
					'simpler' => $simpler,
					'count'   => (int) $n,
				);
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['count'] <=> $a['count'];
			}
		);
		return $out;
	}

	/**
	 * Readability report.
	 *
	 * @param string $text Plain text.
	 * @param string $lang Language family ("en", "fr" ...).
	 * @return array
	 */
	public static function readability( $text, $lang = 'en' ) {
		$sentences  = self::sentences( $text );
		$paragraphs = self::paragraphs( $text );
		$limit      = isset( self::LONG_SENTENCE[ $lang ] ) ? self::LONG_SENTENCE[ $lang ] : self::LONG_SENTENCE['*'];
		$english    = 'en' === $lang;
		$words_all  = 0;
		$syll       = 0;
		$long       = array();
		$passive    = array();
		$counted    = 0;

		foreach ( $sentences as $s ) {
			$words = self::words( $s );
			$wc    = count( $words );
			if ( $wc < 3 ) {
				continue; // Headings, labels.
			}
			++$counted;
			$words_all += $wc;
			if ( $english ) {
				foreach ( $words as $w ) {
					$syll += self::syllables( $w );
				}
			}
			if ( $wc > $limit ) {
				$long[] = array(
					'text'  => self::clip( $s, 240 ),
					'words' => $wc,
				);
			}
			if ( $english ) {
				$hits = self::passive_phrases( $s );
				if ( $hits ) {
					$passive[] = array(
						'text'    => self::clip( $s, 240 ),
						'phrases' => array_values( array_unique( $hits ) ),
					);
				}
			}
		}

		$long_paras = array();
		foreach ( $paragraphs as $p ) {
			$wc = count( self::words( $p ) );
			if ( $wc > self::LONG_PARAGRAPH ) {
				$long_paras[] = array(
					'text'  => self::clip( $p, 140 ),
					'words' => $wc,
				);
			}
		}

		$avg   = $counted ? round( $words_all / $counted, 1 ) : 0;
		$flesch = null;
		$band   = '';
		if ( $english && $counted && $words_all >= 50 ) {
			$flesch = round( 206.835 - 1.015 * ( $words_all / $counted ) - 84.6 * ( $syll / $words_all ), 1 );
			$flesch = max( 0, min( 100, $flesch ) );
			$band   = $flesch >= 70 ? 'easy' : ( $flesch >= 50 ? 'fair' : ( $flesch >= 30 ? 'difficult' : 'very_difficult' ) );
		}
		usort(
			$long,
			static function ( $a, $b ) {
				return $b['words'] <=> $a['words'];
			}
		);

		return array(
			'language'        => $lang,
			'rules'           => $english ? 'full' : 'basic',
			'words'           => $words_all,
			'sentences'       => $counted,
			'paragraphs'      => count( $paragraphs ),
			'avg_sentence'    => $avg,
			'long_limit'      => $limit,
			'long_sentences'  => array_slice( $long, 0, 20 ),
			'long_count'      => count( $long ),
			'long_share'      => $counted ? (int) round( 100 * count( $long ) / $counted ) : 0,
			'passive'         => array_slice( $passive, 0, 20 ),
			'passive_count'   => count( $passive ),
			'passive_share'   => $counted ? (int) round( 100 * count( $passive ) / $counted ) : 0,
			'hard_words'      => $english ? array_slice( self::hard_words( $text ), 0, 25 ) : array(),
			'long_paragraphs' => array_slice( $long_paras, 0, 10 ),
			'flesch'          => $flesch,
			'flesch_band'     => $band,
			'reading_minutes' => $words_all ? max( 1, (int) round( $words_all / 230 ) ) : 0,
		);
	}

	/**
	 * Strip tags without depending on WordPress being loaded (tests).
	 *
	 * @param string $s String.
	 * @return string
	 */
	public static function strip( $s ) {
		return function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( (string) $s ) : trim( strip_tags( (string) $s ) );
	}
}
