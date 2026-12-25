<?php
/**
 * Content metrics for the rating (helix_pillar_metrics) and a report section
 * (helix_report_sections).
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * Both read the stored scan only; nothing is computed on demand.
 */
final class Integrations {

	/**
	 * Flag labels for reports.
	 *
	 * @return array
	 */
	private static function labels() {
		return array(
			'empty'          => __( 'Published with no content', 'helix' ),
			'placeholder'    => __( 'Placeholder or dummy text', 'helix' ),
			'duplicate'      => __( 'Near-duplicate of another post', 'helix' ),
			'img_alt'        => __( 'Images without alt text', 'helix' ),
			'thin'           => __( 'Thin content', 'helix' ),
			'headings'       => __( 'Heading structure problems', 'helix' ),
			'readability'    => __( 'Low reading-ease score', 'helix' ),
			'dup_title'      => __( 'Title shared with another post', 'helix' ),
			'no_featured'    => __( 'Missing featured image', 'helix' ),
			'stale'          => __( 'Possibly out of date', 'helix' ),
			'long_sentences' => __( 'Many long sentences', 'helix' ),
			'passive'        => __( 'Frequent passive voice', 'helix' ),
		);
	}

	/**
	 * Summary when a scan exists.
	 *
	 * @return array|null
	 */
	private static function summary() {
		$last = get_option( Scanner::LAST_OPTION );
		if ( ! $last || ! Repository::exists() ) {
			return null;
		}
		$s = Repository::summary();
		return $s['total'] > 0 ? $s : null;
	}

	/**
	 * Filter callback for helix_pillar_metrics.
	 *
	 * @param array $metrics Metrics.
	 * @return array
	 */
	public static function pillar_metrics( $metrics ) {
		if ( ! is_array( $metrics ) ) {
			return $metrics;
		}
		$s = self::summary();
		if ( ! $s ) {
			return $metrics;
		}
		$checked                    = $s['last_scanned'] ? $s['last_scanned'] : gmdate( 'c' );
		$metrics['content'][]       = array(
			'id'      => 'content-intel.score',
			'label'   => __( 'Average content score', 'helix' ),
			'value'   => (int) $s['avg_score'],
			/* translators: %d: number of posts */
			'detail'  => sprintf( _n( 'across %d published post', 'across %d published posts', $s['total'], 'helix' ), $s['total'] ),
			'checked' => $checked,
			'route'   => '/content',
		);
		$metrics['content'][]       = array(
			'id'      => 'content-intel.placeholder',
			'label'   => __( 'Posts with placeholder text or no content', 'helix' ),
			'value'   => (int) $s['flags']['placeholder'] + (int) $s['flags']['empty'],
			'detail'  => '',
			'checked' => $checked,
			'route'   => '/content',
		);
		$metrics['accessibility'][] = array(
			'id'      => 'content-intel.img_alt',
			'label'   => __( 'Posts with images missing alt text', 'helix' ),
			'value'   => (int) $s['flags']['img_alt'],
			'detail'  => __( 'From the content scan', 'helix' ),
			'checked' => $checked,
			'route'   => '/content',
		);
		return $metrics;
	}

	/**
	 * Filter callback for helix_report_sections.
	 *
	 * @param array $sections Sections.
	 * @param array $context  Context.
	 * @return array
	 */
	public static function report_sections( $sections, $context = array() ) {
		unset( $context );
		if ( ! is_array( $sections ) ) {
			return $sections;
		}
		$s = self::summary();
		if ( ! $s ) {
			return $sections;
		}
		$labels = self::labels();
		$items  = array();
		$counts = $s['flags'];
		arsort( $counts );
		foreach ( $counts as $flag => $n ) {
			if ( $n > 0 && isset( $labels[ $flag ] ) ) {
				/* translators: 1: problem, 2: number of posts */
				$items[] = sprintf( __( '%1$s: %2$s', 'helix' ), $labels[ $flag ], number_format_i18n( $n ) );
			}
		}
		list( $worst ) = Repository::query(
			array(
				'per_page' => 10,
				'orderby'  => 'score',
				'order'    => 'asc',
			)
		);
		$rows          = array();
		foreach ( $worst as $r ) {
			$flags = array();
			foreach ( array_filter( explode( ',', (string) $r['flags'] ) ) as $f ) {
				if ( isset( $labels[ $f ] ) ) {
					$flags[] = $labels[ $f ];
				}
			}
			if ( ! $flags ) {
				continue;
			}
			$rows[] = array( html_entity_decode( (string) $r['title'], ENT_QUOTES, 'UTF-8' ), (string) (int) $r['score'], implode( ', ', array_slice( $flags, 0, 3 ) ) );
		}
		$blocks = array(
			array(
				'type'  => 'stats',
				'items' => array(
					array( __( 'Average content score', 'helix' ), (string) (int) $s['avg_score'], __( 'out of 100', 'helix' ) ),
					array( __( 'Posts analysed', 'helix' ), number_format_i18n( $s['total'] ) ),
					array( __( 'Posts needing attention', 'helix' ), number_format_i18n( $s['total'] - $s['clean'] ) ),
				),
			),
		);
		if ( $items ) {
			$blocks[] = array(
				'type'  => 'list',
				'items' => array_slice( $items, 0, 8 ),
			);
		}
		if ( $rows ) {
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Post', 'helix' ), __( 'Score', 'helix' ), __( 'Problems', 'helix' ) ),
				'rows'    => $rows,
			);
		}
		$sections['content_intel'] = array(
			'title'       => __( 'Content', 'helix' ),
			'description' => __( 'Placeholder text, duplicates, freshness, readability and alt text in published content, from the latest content scan.', 'helix' ),
			'blocks'      => $blocks,
		);
		return $sections;
	}
}
