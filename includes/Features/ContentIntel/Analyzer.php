<?php
/**
 * Runs every content check on one post and returns a storable record.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * Pure analysis (reads the post and its meta only).
 */
final class Analyzer {

	/**
	 * Flag => score penalty.
	 *
	 * @var array<string,int>
	 */
	const PENALTY = array(
		'empty'          => 50,
		'placeholder'    => 35,
		'duplicate'      => 20,
		'thin'           => 15,
		'stale'          => 8,
		'readability'    => 8,
		'dup_title'      => 5,
		'long_sentences' => 4,
		'headings'       => 4,
		'no_featured'    => 4,
		'passive'        => 3,
	);

	/**
	 * Analyse one post.
	 *
	 * @param \WP_Post $post     Post.
	 * @param array    $settings Feature settings.
	 * @return array
	 */
	public static function analyse( \WP_Post $post, array $settings ): array {
		$doc   = Extractor::extract( $post );
		$all   = Extractor::plain( $doc );
		$body  = Extractor::plain( $doc, true );
		$paras = array();
		foreach ( $doc['blocks'] as $b ) {
			if ( 'p' === $b['type'] ) {
				$paras[] = $b['text'];
			}
		}
		$words = Text::word_count( $body );
		$lang  = self::language( $post, $post->post_title . "\n" . $all );

		$flags = array();

		// Pages rendered by a theme template (or the posts page) legitimately have no editor content.
		$template = false;
		if ( 0 === $words && empty( $doc['images'] ) ) {
			$tpl      = (string) get_post_meta( $post->ID, '_wp_page_template', true );
			$template = ( '' !== $tpl && 'default' !== $tpl ) || ! empty( $doc['widgets'] ) || (int) get_option( 'page_for_posts' ) === (int) $post->ID || ! post_type_supports( $post->post_type, 'editor' );
			if ( $template ) {
				$doc['source'] = 'template';
			}
		}

		// Placeholders.
		$ph = Placeholders::detect( $post, $all, $doc['images'], $template ? -1 : $words );
		foreach ( $ph as $h ) {
			if ( 'empty' === $h['kind'] ) {
				$flags[] = 'empty';
			}
		}
		if ( Placeholders::has_strong( $ph ) && ! in_array( 'empty', $flags, true ) ) {
			$flags[] = 'placeholder';
		}

		// Thin content.
		$thin_at = 'post' === $post->post_type ? (int) $settings['thin_words_post'] : (int) $settings['thin_words_page'];
		if ( $words > 0 && $words < $thin_at ) {
			$flags[] = 'thin';
		}

		// AI-style estimate.
		$ai = AiSignals::analyse( $paras, $lang );
		if ( 'likely' === $ai['band'] ) {
			$flags[] = 'ai_likely';
		} elseif ( 'possible' === $ai['band'] ) {
			$flags[] = 'ai_possible';
		}

		// Readability.
		$read = Readability::analyse( $doc, $lang );
		if ( null !== $read['score'] && $read['score'] < (int) $settings['readability_min'] ) {
			$flags[] = 'readability';
		}
		if ( $read['sentences'] >= 8 && $read['long_ratio'] > 0.25 ) {
			$flags[] = 'long_sentences';
		}
		if ( null !== $read['passive_ratio'] && $read['sentences'] >= 8 && $read['passive_ratio'] > 0.25 ) {
			$flags[] = 'passive';
		}
		if ( ! empty( $read['headings']['issues'] ) ) {
			$flags[] = 'headings';
		}

		// Freshness.
		$stale = self::freshness( $post, $all, (int) $settings['stale_months'] );
		if ( $stale['old'] || ! empty( $stale['years'] ) ) {
			$flags[] = 'stale';
		}

		// Featured image.
		$featured = null;
		if ( in_array( $post->post_type, (array) $settings['featured_types'], true ) && post_type_supports( $post->post_type, 'thumbnail' ) ) {
			$featured = (bool) get_post_thumbnail_id( $post );
			if ( ! $featured ) {
				$flags[] = 'no_featured';
			}
		}

		// Images without alt text.
		$missing_alt = 0;
		$alt_samples = array();
		foreach ( $doc['images'] as $img ) {
			$alt = $img['alt'];
			if ( ( null === $alt || '' === trim( (string) $alt ) ) && ! empty( $img['id'] ) ) {
				$alt = (string) get_post_meta( (int) $img['id'], '_wp_attachment_image_alt', true );
				$alt = '' === $alt && null === $img['alt'] ? null : $alt;
			}
			if ( null === $alt ) {
				++$missing_alt;
				if ( count( $alt_samples ) < 10 ) {
					$alt_samples[] = basename( (string) wp_parse_url( (string) $img['src'], PHP_URL_PATH ) );
				}
			}
		}
		if ( $missing_alt > 0 ) {
			$flags[] = 'img_alt';
		}

		$score = 100;
		foreach ( $flags as $f ) {
			if ( isset( self::PENALTY[ $f ] ) ) {
				$score -= self::PENALTY[ $f ];
			}
		}
		if ( $missing_alt ) {
			$score -= min( 12, 3 * $missing_alt );
		}

		return array(
			'post_id'      => (int) $post->ID,
			'post_type'    => (string) $post->post_type,
			'title'        => (string) $post->post_title,
			'lang'         => $lang,
			'words'        => $words,
			'source'       => $doc['source'],
			'ai_score'     => $ai['score'],
			'ai_band'      => $ai['band'],
			'read_score'   => $read['score'],
			'flags'        => array_values( array_unique( $flags ) ),
			'score'        => max( 0, $score ),
			'modified_gmt' => (string) $post->post_modified_gmt,
			'minhash'      => MinHash::signature( $body ),
			'title_hash'   => md5( Text::lower( Text::squish( wp_strip_all_tags( $post->post_title ) ) ) ),
			'details'      => array(
				'ai'           => $ai,
				'readability'  => $read,
				'placeholders' => $ph,
				'images'       => array(
					'total'       => count( $doc['images'] ),
					'missing_alt' => $missing_alt,
					'samples'     => $alt_samples,
				),
				'featured'     => $featured,
				'freshness'    => $stale,
				'thin_at'      => $thin_at,
			),
		);
	}

	/**
	 * Post language: from Polylang or WPML when they know it, else stopword detection.
	 *
	 * @param \WP_Post $post Post.
	 * @param string   $text Plain text.
	 * @return string 'en', 'fr' or 'other'.
	 */
	public static function language( \WP_Post $post, string $text ): string {
		$code = '';
		if ( function_exists( 'pll_get_post_language' ) && $post->ID ) {
			$code = (string) pll_get_post_language( $post->ID, 'slug' );
		} elseif ( defined( 'ICL_SITEPRESS_VERSION' ) && $post->ID ) {
			$details = apply_filters( 'wpml_post_language_details', null, $post->ID );
			$code    = is_array( $details ) && isset( $details['language_code'] ) ? (string) $details['language_code'] : '';
		}
		$code = strtolower( substr( $code, 0, 2 ) );
		if ( in_array( $code, array( 'en', 'fr' ), true ) ) {
			return $code;
		}
		if ( '' !== $code ) {
			return 'other';
		}
		return Text::language( $text );
	}

	/**
	 * Freshness and stale-year mentions.
	 *
	 * @param \WP_Post $post   Post.
	 * @param string   $text   Plain text.
	 * @param int      $months Threshold in months.
	 * @return array
	 */
	public static function freshness( \WP_Post $post, string $text, int $months ): array {
		$modified = strtotime( $post->post_modified_gmt . ' UTC' );
		if ( ! $modified || '0000-00-00 00:00:00' === $post->post_modified_gmt ) {
			$modified = strtotime( $post->post_date_gmt . ' UTC' );
		}
		$age_days = $modified ? (int) floor( ( time() - $modified ) / DAY_IN_SECONDS ) : 0;
		$old      = $modified && $age_days > $months * 30.44;

		$limit = (int) gmdate( 'Y' ) - 2;
		$years = array();
		if ( preg_match_all( '/\b(20\d\d)\b/', (string) $post->post_title, $m ) ) {
			foreach ( $m[1] as $y ) {
				if ( (int) $y <= $limit && (int) $y >= 2000 ) {
					$years[] = $y;
				}
			}
		}
		$re = '/\b(?:as of|updated(?: in)?|last updated|en date de|mis à jour(?: en)?|à jour en|copyright|©|(?:best|top|trends|guide|tendances|meilleurs?)\b[^.\n]{0,30}?)\s*(20\d\d)\b|\b(20\d\d)\s+(?:guide|edition|édition|trends|tendances|update|roundup)\b/iu';
		if ( preg_match_all( $re, $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$y = ! empty( $hit[1] ) ? $hit[1] : ( isset( $hit[2] ) ? $hit[2] : '' );
				if ( '' !== $y && (int) $y <= $limit && (int) $y >= 2000 ) {
					$years[] = $y;
				}
			}
		}
		return array(
			'old'       => (bool) $old,
			'age_days'  => $age_days,
			'threshold' => $months,
			'years'     => array_values( array_unique( $years ) ),
		);
	}

	/**
	 * Segment text into highlight runs for the detail view.
	 *
	 * @param array  $doc  Extracted document.
	 * @param string $lang Language.
	 * @return array<int,array{type:string,level?:int,runs:array}>
	 */
	public static function segments( array $doc, string $lang ): array {
		$patterns = array();
		if ( in_array( $lang, array( 'en', 'fr' ), true ) ) {
			$patterns = AiSignals::highlight_patterns( $lang );
		}
		foreach ( Placeholders::highlight_patterns() as $i => $re ) {
			$patterns[ 'placeholder' . $i ] = $re;
		}
		$long_at = 'fr' === $lang ? 30 : 25;
		$out     = array();
		$total   = 0;
		foreach ( $doc['blocks'] as $b ) {
			if ( $total > 60000 ) {
				$out[] = array(
					'type' => 'truncated',
					'runs' => array(),
				);
				break;
			}
			$total += strlen( $b['text'] );
			if ( 'h' === $b['type'] ) {
				$out[] = array(
					'type'  => 'h',
					'level' => (int) $b['level'],
					'runs'  => self::runs( $b['text'], $patterns ),
				);
				continue;
			}
			$sentences = Text::sentences( $b['text'] );
			$runs      = array();
			foreach ( $sentences as $i => $s ) {
				$long = Text::word_count( $s ) > $long_at;
				foreach ( self::runs( $s, $patterns ) as $r ) {
					if ( $long && '' === $r['k'] ) {
						$r['k'] = 'long';
					}
					$runs[] = $r;
				}
				if ( $i < count( $sentences ) - 1 ) {
					$runs[] = array(
						't' => ' ',
						'k' => '',
					);
				}
			}
			$out[] = array(
				'type' => 'p',
				'runs' => $runs,
			);
		}
		return $out;
	}

	/**
	 * Split a string into runs of plain/highlighted text.
	 *
	 * @param string $text     Text.
	 * @param array  $patterns kind => regex.
	 * @return array<int,array{t:string,k:string}>
	 */
	private static function runs( string $text, array $patterns ): array {
		$marks = array();
		foreach ( $patterns as $kind => $re ) {
			$k = 0 === strpos( (string) $kind, 'placeholder' ) ? 'placeholder' : (string) $kind;
			if ( @preg_match_all( $re, $text, $m, PREG_OFFSET_CAPTURE ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				foreach ( $m[0] as $hit ) {
					if ( '' === $hit[0] ) {
						continue;
					}
					$marks[] = array( $hit[1], strlen( $hit[0] ), $k );
				}
			}
		}
		usort(
			$marks,
			function ( $a, $b ) {
				return $a[0] - $b[0];
			}
		);
		$runs = array();
		$pos  = 0;
		foreach ( $marks as $mk ) {
			if ( $mk[0] < $pos ) {
				continue;
			}
			if ( $mk[0] > $pos ) {
				$runs[] = array(
					't' => substr( $text, $pos, $mk[0] - $pos ),
					'k' => '',
				);
			}
			$runs[] = array(
				't' => substr( $text, $mk[0], $mk[1] ),
				'k' => $mk[2],
			);
			$pos    = $mk[0] + $mk[1];
		}
		if ( $pos < strlen( $text ) ) {
			$runs[] = array(
				't' => substr( $text, $pos ),
				'k' => '',
			);
		}
		return $runs;
	}
}
