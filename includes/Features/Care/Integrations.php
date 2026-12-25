<?php
/**
 * Rating metrics and client report section.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

defined( 'ABSPATH' ) || exit;

/**
 * Filters helix_pillar_metrics and helix_report_sections.
 */
class Integrations {

	/**
	 * Pillar metrics.
	 *
	 * @param array $metrics Metrics.
	 * @return array
	 */
	public static function pillar_metrics( $metrics ) {
		if ( ! is_array( $metrics ) ) {
			return $metrics;
		}
		$scan = CookieScanner::last();
		if ( $scan && ! empty( $scan['finished_at'] ) ) {
			$metrics['security'][] = array(
				'id'      => 'care.pre_consent',
				'label'   => __( 'Tracking cookies before consent', 'helix' ),
				'value'   => count( CookieScanner::pre_consent_tracking() ),
				'detail'  => __( 'from the last cookie scan', 'helix' ),
				'checked' => (string) $scan['finished_at'],
				'route'   => '/care',
			);
		}
		if ( Tickets::ready() ) {
			$c = Tickets::counts();
			if ( $c['open'] + $c['pending'] + $c['waiting'] + $c['resolved'] + $c['closed'] > 0 ) {
				$metrics['reliability'][] = array(
					'id'      => 'care.overdue',
					'label'   => __( 'Overdue support tickets', 'helix' ),
					'value'   => (int) $c['breached'],
					'detail'  => '',
					'checked' => gmdate( 'c' ),
					'route'   => '/care',
				);
			}
		}
		return $metrics;
	}

	/**
	 * Report section: support summary and privacy status (no ticket content).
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
		$items = array();
		if ( Tickets::ready() ) {
			$s     = Tickets::stats_30d();
			$c     = Tickets::counts();
			$items = array(
				array( __( 'Tickets opened (30 days)', 'helix' ), (string) (int) $s['created'] ),
				array( __( 'First response on time', 'helix' ), null === $s['met_percent'] ? '—' : $s['met_percent'] . '%' ),
				array( __( 'Open now', 'helix' ), (string) (int) ( $c['open'] + $c['pending'] + $c['waiting'] ) ),
			);
		}
		$scan = CookieScanner::last();
		if ( $scan && ! empty( $scan['finished_at'] ) ) {
			$items[] = array( __( 'Cookies found', 'helix' ), (string) count( CookieScanner::cookie_list() ) );
			$items[] = array( __( 'Tracking before consent', 'helix' ), (string) count( CookieScanner::pre_consent_tracking() ) );
		}
		if ( ! $items ) {
			return $sections;
		}
		$sections['care'] = array(
			'title'       => __( 'Support and privacy', 'helix' ),
			'description' => __( 'Support tickets and response times, and the result of the last cookie scan.', 'helix' ),
			'blocks'      => array(
				array(
					'type'  => 'stats',
					'items' => $items,
				),
			),
		);
		return $sections;
	}
}
