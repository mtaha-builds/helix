<?php
/**
 * Shared filters: helix_component_vulnerabilities, helix_pillar_metrics, helix_report_sections.
 * Reads stored data only.
 *
 * @package Helix
 */

namespace Helix\Features\Vulnerabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Filter callbacks.
 */
class Integrations {

	/**
	 * helix_component_vulnerabilities: flat list of open vulnerabilities, keyed "type:slug:uuid".
	 * Each item: component, slug, type, version, title, severity, cvss, cve, fixed_in.
	 *
	 * @param array $list List.
	 * @return array
	 */
	public static function component_vulnerabilities( $list ) {
		$list = is_array( $list ) ? $list : array();
		foreach ( Store::open_vulns( 500 ) as $v ) {
			$list[ $v['component_type'] . ':' . $v['slug'] . ':' . $v['uuid'] ] = array(
				'component' => $v['name'],
				'slug'      => $v['slug'],
				'type'      => $v['component_type'],
				'version'   => $v['version'],
				'title'     => $v['title'],
				'severity'  => $v['severity'],
				'cvss'      => $v['cvss'],
				'cve'       => $v['cve'],
				'fixed_in'  => $v['unfixed'] ? '' : $v['fixed_in'],
			);
		}
		return $list;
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
		$state = Store::state();
		if ( ! empty( $state['last_checked'] ) ) {
			$c                     = Store::counts();
			$metrics['security'][] = array(
				'id'      => 'vulnerabilities.known',
				'label'   => __( 'Known vulnerabilities', 'helix' ),
				'value'   => (int) $c['open'],
				/* translators: 1: critical, 2: high */
				'detail'  => sprintf( __( '%1$d critical, %2$d high', 'helix' ), $c['critical'], $c['high'] ),
				'checked' => (string) $state['last_checked'],
				'route'   => '/vulnerabilities',
			);
		}
		$sum = Integrity::summary_option();
		if ( ! empty( $sum['baseline_at'] ) ) {
			$c                     = Integrity::counts();
			$metrics['security'][] = array(
				'id'      => 'vulnerabilities.integrity',
				'label'   => __( 'Files needing review', 'helix' ),
				'value'   => (int) ( $c['modified'] + $c['added'] + $c['removed'] + $c['suspicious'] + $c['official_mismatch'] ),
				/* translators: %d: files */
				'detail'  => sprintf( __( '%d executable files in uploads', 'helix' ), $c['suspicious'] ),
				'checked' => (string) ( $sum['checked_at'] ? $sum['checked_at'] : $sum['baseline_at'] ),
				'route'   => '/integrity',
			);
		}
		return $metrics;
	}

	/**
	 * helix_report_sections: a short vulnerability section for client reports.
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
		$state = Store::state();
		if ( empty( $state['last_checked'] ) ) {
			return $sections;
		}
		$c    = Store::counts();
		$rows = array();
		foreach ( array_slice( Store::open_vulns( 10 ), 0, 10 ) as $v ) {
			$rows[] = array( $v['name'] . ' ' . $v['version'], $v['title'], ucfirst( $v['severity'] ), $v['unfixed'] || '' === $v['fixed_in'] ? __( 'No fix yet', 'helix' ) : $v['fixed_in'] );
		}
		$blocks = array(
			array(
				'type'  => 'stats',
				'items' => array(
					array( __( 'Components checked', 'helix' ), (string) (int) $state['checked'], '' ),
					array( __( 'Open vulnerabilities', 'helix' ), (string) (int) $c['open'], '' ),
					array( __( 'Fix available', 'helix' ), (string) (int) $c['fixable'], '' ),
				),
			),
		);
		if ( $rows ) {
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Component', 'helix' ), __( 'Vulnerability', 'helix' ), __( 'Severity', 'helix' ), __( 'Fixed in', 'helix' ) ),
				'rows'    => $rows,
			);
		}
		$sections['vulnerabilities'] = array(
			'title'  => __( 'Vulnerabilities', 'helix' ),
			'description' => __( 'Data from WPVulnerability.net.', 'helix' ),
			'blocks' => $blocks,
		);
		return $sections;
	}
}
