<?php
/**
 * Performance metrics for the rating (helix_pillar_metrics) and a report section
 * (helix_report_sections). Reads stored data only.
 *
 * @package Helix
 */

namespace Helix\Features\PerformanceLab;

defined( 'ABSPATH' ) || exit;

/**
 * Filter callbacks.
 */
final class Integrations {

	/**
	 * Minimum samples before field data is published.
	 */
	const MIN_SAMPLES = 30;

	/**
	 * Field summary for the last 7 days, or null when there is not enough data.
	 *
	 * @return array|null
	 */
	private static function field() {
		static $cache = false;
		if ( false !== $cache ) {
			return $cache;
		}
		$cache = null;
		if ( Repository::ready() && Repository::has_raw() ) {
			$s = Repository::summary( 7, '', 7 );
			if ( $s['samples'] >= self::MIN_SAMPLES ) {
				$cache = $s;
			}
		}
		return $cache;
	}

	/**
	 * Pillar metrics (performance).
	 *
	 * @param array $metrics Metrics.
	 * @return array
	 */
	public static function pillar_metrics( $metrics ) {
		if ( ! is_array( $metrics ) || ! Repository::ready() ) {
			return $metrics;
		}
		$field = self::field();
		if ( $field ) {
			$labels = array(
				'lcp' => __( 'Largest Contentful Paint, p75 (visitors, 7 days)', 'helix' ),
				'inp' => __( 'Interaction to Next Paint, p75 (visitors, 7 days)', 'helix' ),
				'cls' => __( 'Cumulative Layout Shift, p75 (visitors, 7 days)', 'helix' ),
			);
			foreach ( $labels as $m => $label ) {
				$v = $field['metrics'][ $m ];
				if ( null === $v['p75'] ) {
					continue;
				}
				$metrics['performance'][] = array(
					'id'      => 'performance-lab.' . $m . '_p75',
					'label'   => $label,
					'value'   => $v['p75'],
					'unit'    => 'cls' === $m ? '' : 'ms',
					'rating'  => $v['rating'],
					/* translators: %d: samples */
					'detail'  => sprintf( _n( '%d sample', '%d samples', (int) $v['samples'], 'helix' ), (int) $v['samples'] ),
					'checked' => gmdate( 'c' ),
					'route'   => '/vitals',
				);
			}
		}
		$run = Repository::latest( 'profile', 'done' );
		if ( $run && strtotime( $run['created_at'] ) > time() - 30 * DAY_IN_SECONDS ) {
			$top = null;
			foreach ( (array) $run['data']['components'] as $c ) {
				if ( in_array( $c['type'], array( 'plugin', 'mu-plugin', 'theme' ), true ) && 'helix' !== $c['slug'] && ( null === $top || $c['hook_ms'] > $top['hook_ms'] ) ) {
					$top = $c;
				}
			}
			$metrics['performance'][] = array(
				'id'      => 'performance-lab.server_ms',
				'label'   => __( 'Server time of the last profiled page', 'helix' ),
				'value'   => (float) $run['total_ms'],
				'unit'    => 'ms',
				/* translators: 1: plugin name, 2: ms */
				'detail'  => $top ? sprintf( __( 'Heaviest: %1$s, %2$s ms', 'helix' ), $top['name'], number_format_i18n( (float) $top['hook_ms'], 1 ) ) : '',
				'checked' => $run['created_at'],
				'route'   => '/profiler',
			);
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
		if ( ! is_array( $sections ) || ! Repository::ready() ) {
			return $sections;
		}
		$field = self::field();
		$run   = Repository::latest( 'profile', 'done' );
		if ( ! $field && ! $run ) {
			return $sections;
		}
		$blocks = array();
		if ( $field ) {
			$rows   = array();
			$names  = array(
				'lcp'  => 'LCP',
				'inp'  => 'INP',
				'cls'  => 'CLS',
				'fcp'  => 'FCP',
				'ttfb' => 'TTFB',
			);
			$rating = array(
				'good' => __( 'Good', 'helix' ),
				'ni'   => __( 'Needs improvement', 'helix' ),
				'poor' => __( 'Poor', 'helix' ),
				''     => '–',
			);
			foreach ( $names as $m => $label ) {
				$v      = $field['metrics'][ $m ];
				$rows[] = array(
					$label,
					null === $v['p75'] ? '–' : ( 'cls' === $m ? number_format_i18n( (float) $v['p75'], 2 ) : number_format_i18n( (float) $v['p75'] ) . ' ms' ),
					$rating[ $v['rating'] ],
					(string) (int) $v['samples'],
				);
			}
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Metric (p75, visitors, 7 days)', 'helix' ), __( 'Value', 'helix' ), __( 'Rating', 'helix' ), __( 'Samples', 'helix' ) ),
				'rows'    => $rows,
			);
		}
		if ( $run ) {
			$rows = array();
			foreach ( array_slice( (array) $run['data']['components'], 0, 8 ) as $c ) {
				$rows[] = array( (string) $c['name'], number_format_i18n( (float) $c['hook_ms'], 1 ) . ' ms', (string) (int) $c['queries'] );
			}
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Code (last profile)', 'helix' ), __( 'Hook time', 'helix' ), __( 'Queries', 'helix' ) ),
				'rows'    => $rows,
			);
		}
		$sections['performance-lab'] = array(
			'title'       => __( 'Speed', 'helix' ),
			'description' => __( 'Real-visitor Web Vitals (when collected) and the server cost of plugins from the latest profile.', 'helix' ),
			'blocks'      => $blocks,
		);
		return $sections;
	}
}
