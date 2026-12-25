<?php
/**
 * Rating metrics and client-report section.
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

defined( 'ABSPATH' ) || exit;

/**
 * helix_pillar_metrics + helix_report_sections.
 */
final class Integrations {

	/**
	 * Average 30-day uptime over all enabled monitors.
	 *
	 * @return array avg (float|null), count, down
	 */
	public static function overview() {
		$sum   = 0.0;
		$n     = 0;
		$down  = 0;
		$items = array();
		foreach ( Repo::ready() ? Repo::monitors( array( 'enabled' => true ) ) : array() as $m ) {
			$u = Repo::uptime_windows( $m );
			if ( null !== $u['30d']['pct'] ) {
				$sum += (float) $u['30d']['pct'];
				++$n;
			}
			if ( 'down' === $m['status'] ) {
				++$down;
			}
			$items[] = array( $m, $u );
		}
		return array(
			'avg'   => $n ? round( $sum / $n, 3 ) : null,
			'count' => count( $items ),
			'down'  => $down,
			'items' => $items,
		);
	}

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
		$o = self::overview();
		if ( ! $o['count'] ) {
			return $metrics;
		}
		$metrics['reliability'][] = array(
			'id'      => 'uptime.30d',
			'label'   => __( 'Uptime (30 days, average of monitored sites)', 'helix' ),
			'value'   => null === $o['avg'] ? null : $o['avg'],
			/* translators: %d: count */
			'detail'  => sprintf( _n( '%d monitored site', '%d monitored sites', $o['count'], 'helix' ), $o['count'] ),
			'checked' => gmdate( 'c' ),
			'route'   => '/uptime',
		);
		$metrics['reliability'][] = array(
			'id'      => 'uptime.down',
			'label'   => __( 'Sites down now', 'helix' ),
			'value'   => (int) $o['down'],
			'detail'  => '',
			'checked' => gmdate( 'c' ),
			'route'   => '/uptime',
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
		if ( ! is_array( $sections ) ) {
			return $sections;
		}
		$o = self::overview();
		if ( ! $o['count'] ) {
			return $sections;
		}
		$rows = array();
		foreach ( array_slice( $o['items'], 0, 25 ) as $pair ) {
			list( $m, $u ) = $pair;
			$rows[]        = array(
				'' !== (string) $m['name'] ? (string) $m['name'] : (string) $m['url'],
				null === $u['30d']['pct'] ? '—' : number_format_i18n( (float) $u['30d']['pct'], 2 ) . '%',
				null === $u['90d']['pct'] ? '—' : number_format_i18n( (float) $u['90d']['pct'], 2 ) . '%',
				'down' === $m['status'] ? __( 'Down', 'helix' ) : ( 'up' === $m['status'] ? __( 'Up', 'helix' ) : __( 'Checking', 'helix' ) ),
			);
		}
		$recent = Repo::incidents(
			array(
				'page'     => 1,
				'per_page' => 10,
			)
		);
		$blocks = array(
			array(
				'type'  => 'stats',
				'items' => array(
					array( __( 'Monitored sites', 'helix' ), (string) $o['count'] ),
					array( __( 'Average uptime, 30 days', 'helix' ), null === $o['avg'] ? '—' : number_format_i18n( $o['avg'], 2 ) . '%' ),
					array( __( 'Down now', 'helix' ), (string) $o['down'] ),
				),
			),
			array(
				'type'    => 'table',
				'columns' => array( __( 'Site', 'helix' ), __( '30 days', 'helix' ), __( '90 days', 'helix' ), __( 'Now', 'helix' ) ),
				'rows'    => $rows,
			),
		);
		if ( $recent['items'] ) {
			$inc_rows = array();
			foreach ( $recent['items'] as $i ) {
				$inc_rows[] = array(
					'' !== $i['monitor_name'] ? $i['monitor_name'] : $i['monitor_url'],
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( (string) $i['started_at'] ) ),
					$i['open'] ? __( 'Ongoing', 'helix' ) : Logic::human_duration( (int) $i['duration_s'] ),
					Alerts::cause_label( $i['cause'] ),
				);
			}
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Site', 'helix' ), __( 'Started', 'helix' ), __( 'Duration', 'helix' ), __( 'Cause', 'helix' ) ),
				'rows'    => $inc_rows,
			);
		}
		$sections['uptime'] = array(
			'title'       => __( 'Uptime', 'helix' ),
			'description' => __( 'Availability measured from outside each site (Helix hub or UptimeRobot).', 'helix' ),
			'blocks'      => $blocks,
		);
		return $sections;
	}
}
