<?php
/**
 * Link metrics for the rating (helix_pillar_metrics) and a client report section
 * (helix_report_sections). Reads stored results only.
 *
 * @package Helix
 */

namespace Helix\Features\Links;

defined( 'ABSPATH' ) || exit;

/**
 * Filter callbacks.
 */
final class Integrations {

	/**
	 * Last finished run (ISO) or '' when none.
	 *
	 * @return string
	 */
	private static function checked() {
		$state = Scanner::state();
		return ! empty( $state['last_run_finished'] ) ? mysql2date( 'c', $state['last_run_finished'] . '+00:00', false ) : '';
	}

	/**
	 * Pillar metrics.
	 *
	 * @param array $metrics Metrics.
	 * @return array
	 */
	public static function pillar_metrics( $metrics ) {
		if ( ! is_array( $metrics ) || ! Repository::ready() ) {
			return $metrics;
		}
		$checked = self::checked();
		if ( '' === $checked ) {
			return $metrics;
		}
		$c                    = Repository::counts();
		$metrics['content'][] = array(
			'id'      => 'links.broken',
			'label'   => __( 'Broken links', 'helix' ),
			'value'   => (int) $c['broken'],
			/* translators: %d: number of unique links */
			'detail'  => sprintf( _n( 'of %d unique link checked', 'of %d unique links checked', (int) $c['total'], 'helix' ), (int) $c['total'] ),
			'checked' => $checked,
			'route'   => '/links',
		);
		$metrics['seo'][]     = array(
			'id'      => 'links.redirects',
			'label'   => __( 'Links that go through a redirect', 'helix' ),
			'value'   => (int) $c['redirect'],
			'detail'  => '',
			'checked' => $checked,
			'route'   => '/links',
		);
		return $metrics;
	}

	/**
	 * Report section.
	 *
	 * @param array $sections Sections.
	 * @param array $context  Context.
	 * @return array
	 */
	public static function report_sections( $sections, $context = array() ) {
		unset( $context );
		if ( ! is_array( $sections ) || ! Repository::ready() || '' === self::checked() ) {
			return $sections;
		}
		$c      = Repository::counts();
		$blocks = array(
			array(
				'type'  => 'stats',
				'items' => array(
					array( __( 'Unique links', 'helix' ), (string) (int) $c['total'] ),
					array( __( 'Broken', 'helix' ), (string) (int) $c['broken'] ),
					array( __( 'Need a look', 'helix' ), (string) (int) $c['warning'] ),
					array( __( 'Redirects', 'helix' ), (string) (int) $c['redirect'] ),
				),
			),
		);
		$rows = array();
		foreach ( Repository::top( 'broken', 15 ) as $row ) {
			$rows[] = array(
				Repository::clip( (string) $row['url'], 90 ),
				$row['http_code'] ? (string) (int) $row['http_code'] : (string) $row['error_type'],
				(string) (int) $row['source_count'],
			);
		}
		if ( $rows ) {
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Broken link', 'helix' ), __( 'Result', 'helix' ), __( 'Places', 'helix' ) ),
				'rows'    => $rows,
			);
		} else {
			$blocks[] = array(
				'type' => 'paragraph',
				'text' => __( 'No broken links were found in the last check.', 'helix' ),
			);
		}
		$sections['links'] = array(
			'title'       => __( 'Links', 'helix' ),
			'description' => __( 'Links in published posts, pages, menus and widgets, from the last link check.', 'helix' ),
			'blocks'      => $blocks,
		);
		return $sections;
	}
}
