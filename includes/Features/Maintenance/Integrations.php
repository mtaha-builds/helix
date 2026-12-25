<?php
/**
 * Pillar metrics and report sections contributed by the maintenance feature.
 *
 * @package Helix
 */

namespace Helix\Features\Maintenance;

use Helix\Features\Maintenance\Cleanup\Categories;
use Helix\Features\Maintenance\Cleanup\Cleaner;
use Helix\Features\Maintenance\Hardening\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * Filter callbacks (admin / report generation only).
 */
final class Integrations {

	/**
	 * Totals from (cached) previews.
	 *
	 * @return array { items, bytes }
	 */
	private static function totals() {
		$items = 0;
		$bytes = 0;
		foreach ( array_keys( Categories::all() ) as $id ) {
			$p      = Cleaner::preview( $id );
			$items += (int) $p['count'];
			$bytes += (int) $p['bytes'];
		}
		return array(
			'items' => $items,
			'bytes' => $bytes,
		);
	}

	/**
	 * helix_pillar_metrics.
	 *
	 * @param array $metrics Metrics.
	 * @return array
	 */
	public static function pillar_metrics( $metrics ) {
		if ( ! is_array( $metrics ) ) {
			return $metrics;
		}
		$t = self::totals();
		$metrics['maintenance'][] = array(
			'id'      => 'maintenance.db_cleanup',
			'label'   => __( 'Removable database rows', 'helix' ),
			'value'   => $t['items'],
			/* translators: %s: size */
			'detail'  => sprintf( __( 'About %s (estimated)', 'helix' ), size_format( $t['bytes'] ) ),
			'checked' => gmdate( 'c' ),
			'route'   => '/cleanup',
		);
		$h = Hardening::status( false );
		$metrics['security'][] = array(
			'id'      => 'maintenance.hardening',
			'label'   => __( 'Hardening rules switched on', 'helix' ),
			'value'   => (int) $h['on_count'],
			/* translators: %d: total rules */
			'detail'  => sprintf( __( 'of %d optional rules', 'helix' ), count( $h['rules'] ) ),
			'checked' => gmdate( 'c' ),
			'route'   => '/hardening',
		);
		return $metrics;
	}

	/**
	 * helix_report_sections.
	 *
	 * @param array $sections Sections.
	 * @param array $context  { start, end, selected }.
	 * @return array
	 */
	public static function report_sections( $sections, $context = array() ) {
		if ( ! is_array( $sections ) ) {
			return $sections;
		}
		$start = isset( $context['start'] ) ? strtotime( $context['start'] . ' UTC' ) : 0;
		$end   = isset( $context['end'] ) ? strtotime( $context['end'] . ' UTC' ) : time();
		$rows  = array();
		$sum   = 0;
		foreach ( Cleaner::runs() as $run ) {
			if ( 'done' !== $run['status'] || (int) $run['started'] < $start || (int) $run['started'] > $end ) {
				continue;
			}
			$sum   += (int) $run['removed'];
			$all    = Categories::all();
			$rows[] = array(
				gmdate( 'Y-m-d', (int) $run['started'] ),
				isset( $all[ $run['category'] ] ) ? $all[ $run['category'] ]['label'] : (string) $run['category'],
				number_format_i18n( (int) $run['removed'] ),
			);
		}
		$t      = self::totals();
		$h      = Hardening::status( false );
		$on     = array();
		foreach ( $h['rules'] as $rule ) {
			if ( $rule['applied'] ) {
				$on[] = $rule['title'];
			}
		}
		$blocks = array(
			array(
				'type'  => 'stats',
				'items' => array(
					array( __( 'Rows removed in this period', 'helix' ), number_format_i18n( $sum ) ),
					/* translators: %s: size */
					array( __( 'Still removable', 'helix' ), number_format_i18n( $t['items'] ), sprintf( __( 'about %s', 'helix' ), size_format( $t['bytes'] ) ) ),
					array( __( 'Hardening rules on', 'helix' ), sprintf( '%d / %d', (int) $h['on_count'], count( $h['rules'] ) ) ),
				),
			),
		);
		if ( $rows ) {
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Date', 'helix' ), __( 'Cleanup', 'helix' ), __( 'Rows removed', 'helix' ) ),
				'rows'    => $rows,
			);
		} else {
			$blocks[] = array(
				'type' => 'paragraph',
				'text' => __( 'No database cleanup was run in this period.', 'helix' ),
			);
		}
		if ( $on ) {
			$blocks[] = array(
				'type'  => 'list',
				'items' => $on,
			);
		}
		$sections['maintenance'] = array(
			'title'       => __( 'Database and hardening', 'helix' ),
			'description' => __( 'Cleanups run with Helix and the optional hardening rules in place.', 'helix' ),
			'blocks'      => $blocks,
		);
		return $sections;
	}
}
