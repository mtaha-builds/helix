<?php
/**
 * Rating metrics and report section for speed tests and visual check.
 *
 * @package Helix
 */

namespace Helix\Features\SpeedTests;

defined( 'ABSPATH' ) || exit;

/**
 * Filters helix_pillar_metrics and helix_report_sections.
 */
final class Integrations {

	/**
	 * Latest mobile results.
	 *
	 * @return array[]
	 */
	private static function mobile() {
		return array_values(
			array_filter(
				Psi::latest(),
				static function ( $r ) {
					return 'mobile' === $r['strategy'] && null !== $r['scores']['performance'];
				}
			)
		);
	}

	/**
	 * Pillar metrics.
	 *
	 * @param array $metrics Metrics.
	 * @return array
	 */
	public static function pillar_metrics( $metrics ) {
		if ( ! is_array( $metrics ) || ! Psi::ready() ) {
			return $metrics;
		}
		$rows = self::mobile();
		if ( $rows ) {
			$sum    = 0;
			$latest = '';
			foreach ( $rows as $r ) {
				$sum   += (int) $r['scores']['performance'];
				$latest = max( $latest, (string) $r['created_at'] );
			}
			$metrics['performance'][] = array(
				'id'      => 'labs.psi_mobile',
				'label'   => __( 'Mobile Lighthouse score (Google)', 'helix' ),
				'value'   => (int) round( $sum / count( $rows ) ),
				/* translators: %d: number of pages */
				'detail'  => sprintf( _n( 'average of %d page', 'average of %d pages', count( $rows ), 'helix' ), count( $rows ) ),
				'checked' => $latest,
				'route'   => '/speed-tests',
			);
		}
		if ( Visual::ready() ) {
			$diffs = Visual::latest_update_diffs( 30 );
			if ( $diffs ) {
				$max = 0.0;
				foreach ( $diffs as $d ) {
					$max = max( $max, (float) $d['diff_percent'] );
				}
				$metrics['reliability'][] = array(
					'id'      => 'labs.visual_change',
					'label'   => __( 'Largest visual change after the last update', 'helix' ),
					'value'   => round( $max, 1 ),
					'detail'  => __( '% of the page that looks different (estimated)', 'helix' ),
					'checked' => (string) $diffs[0]['created_at'],
					'route'   => '/visual-check',
				);
			}
		}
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
		if ( ! is_array( $sections ) || ! Psi::ready() ) {
			return $sections;
		}
		$latest = Psi::latest();
		if ( ! $latest ) {
			return $sections;
		}
		$fmt  = static function ( $ms ) {
			return null === $ms ? '—' : number_format_i18n( $ms / 1000, 1 ) . ' s';
		};
		$rows = array();
		foreach ( array_slice( $latest, 0, 20 ) as $r ) {
			$rows[] = array(
				$r['path'],
				'mobile' === $r['strategy'] ? __( 'Mobile', 'helix' ) : __( 'Desktop', 'helix' ),
				null === $r['scores']['performance'] ? '—' : (string) $r['scores']['performance'],
				$fmt( $r['lab']['lcp_ms'] ),
				null === $r['lab']['cls'] ? '—' : number_format_i18n( $r['lab']['cls'], 2 ),
				null === $r['lab']['tbt_ms'] ? '—' : number_format_i18n( $r['lab']['tbt_ms'] ) . ' ms',
			);
		}
		$sections['labs'] = array(
			'title'       => __( 'Speed tests (Google PageSpeed Insights)', 'helix' ),
			'description' => __( 'Lab results from Google Lighthouse, run from Google servers. Scores vary by a few points between runs.', 'helix' ),
			'blocks'      => array(
				array(
					'type'    => 'table',
					'columns' => array( __( 'Page', 'helix' ), __( 'Device', 'helix' ), __( 'Performance', 'helix' ), __( 'LCP', 'helix' ), __( 'CLS', 'helix' ), __( 'TBT', 'helix' ) ),
					'rows'    => $rows,
				),
			),
		);
		return $sections;
	}
}
