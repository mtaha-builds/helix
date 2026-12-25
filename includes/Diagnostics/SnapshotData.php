<?php
/**
 * Snapshot row access and SnapshotSummary shape.
 *
 * Shared helper for the REST controllers, reports and monitoring.
 *
 * @package Helix
 */

namespace Helix\Diagnostics;

use Helix\Core\Schema;
use Helix\Helpers\Json;
use Helix\Issues\IssueRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Read helpers for hlx_snapshots.
 */
final class SnapshotData {

	/**
	 * Columns without the heavy results column.
	 */
	const LIGHT_COLUMNS = 'id, number, type, status, trigger_source, created_by, created_at, completed_at, modules, health_score, overall_status, summary, wp_version, php_version, plugin_version';

	/**
	 * Snapshot table.
	 *
	 * @return string
	 */
	public static function table() {
		return Schema::table( 'snapshots' );
	}

	/**
	 * Raw row (JSON decoded).
	 *
	 * @param int  $id           Id.
	 * @param bool $with_results Include environment + results.
	 * @return array|null
	 */
	public static function get( $id, $with_results = true ) {
		global $wpdb;
		$table = self::table();
		$cols  = $with_results ? '*' : self::LIGHT_COLUMNS;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return self::decode( $row );
	}

	/**
	 * Decode a row.
	 *
	 * @param array|null $row Row.
	 * @return array|null
	 */
	public static function decode( $row ) {
		if ( ! is_array( $row ) ) {
			return null;
		}
		foreach ( array( 'modules', 'summary', 'environment', 'results' ) as $col ) {
			if ( array_key_exists( $col, $row ) ) {
				$row[ $col ] = Json::decode_array( $row[ $col ] );
			}
		}
		$row['id'] = (int) $row['id'];
		return $row;
	}

	/**
	 * Latest complete snapshot (light row).
	 *
	 * @return array|null
	 */
	public static function latest_complete() {
		global $wpdb;
		$table = self::table();
		$cols  = self::LIGHT_COLUMNS;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( "SELECT {$cols} FROM {$table} WHERE status = 'complete' ORDER BY id DESC LIMIT 1", ARRAY_A );
		return self::decode( $row );
	}

	/**
	 * Recent complete snapshots (light rows, newest first).
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function recent_complete( $limit = 12 ) {
		global $wpdb;
		$table = self::table();
		$cols  = self::LIGHT_COLUMNS;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE status = 'complete' ORDER BY id DESC LIMIT %d", max( 1, (int) $limit ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = self::decode( $row );
		}
		return $out;
	}

	/**
	 * Empty check counters.
	 *
	 * @return array
	 */
	public static function empty_checks() {
		return array(
			'total' => 0,
			'pass'  => 0,
			'warn'  => 0,
			'fail'  => 0,
			'info'  => 0,
			'skip'  => 0,
			'na'    => 0,
			'error' => 0,
		);
	}

	/**
	 * SnapshotSummary REST shape.
	 *
	 * @param array $row Decoded row.
	 * @return array
	 */
	public static function summary( array $row ) {
		$summary = isset( $row['summary'] ) && is_array( $row['summary'] ) ? $row['summary'] : array();
		$counts  = isset( $summary['counts'] ) && is_array( $summary['counts'] ) ? $summary['counts'] : array();
		$checks  = isset( $summary['checks'] ) && is_array( $summary['checks'] ) ? $summary['checks'] : array();
		return array(
			'id'             => (int) $row['id'],
			'number'         => isset( $row['number'] ) ? $row['number'] : null,
			'type'           => (string) $row['type'],
			'status'         => (string) $row['status'],
			'trigger'        => (string) $row['trigger_source'],
			'created_at'     => IssueRepository::iso( $row['created_at'] ),
			'completed_at'   => IssueRepository::iso( $row['completed_at'] ),
			'score'          => null === $row['health_score'] || '' === $row['health_score'] ? null : (int) $row['health_score'],
			'overall_status' => isset( $row['overall_status'] ) ? $row['overall_status'] : null,
			'counts'         => array_merge(
				array(
					'critical' => 0,
					'high'     => 0,
					'medium'   => 0,
					'low'      => 0,
					'info'     => 0,
				),
				array_map( 'intval', $counts )
			),
			'checks'         => array_merge( self::empty_checks(), array_map( 'intval', $checks ) ),
			'modules'        => isset( $row['modules'] ) && is_array( $row['modules'] ) ? array_values( $row['modules'] ) : array(),
			'wp_version'     => (string) $row['wp_version'],
			'php_version'    => (string) $row['php_version'],
			'plugin_version' => (string) $row['plugin_version'],
			'duration_ms'    => isset( $summary['duration_ms'] ) ? (int) $summary['duration_ms'] : 0,
		);
	}

	/**
	 * Limitations of a results list: [ {module,check,title,status,note} ].
	 *
	 * @param array $results CheckResult arrays.
	 * @return array
	 */
	public static function limitations( array $results ) {
		$out = array();
		foreach ( $results as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$status = isset( $r['status'] ) ? $r['status'] : '';
			$note   = isset( $r['limitation'] ) ? (string) $r['limitation'] : '';
			if ( '' === $note && ! in_array( $status, array( 'skip', 'na', 'error' ), true ) ) {
				continue;
			}
			if ( '' === $note ) {
				$note = isset( $r['message'] ) ? (string) $r['message'] : '';
			}
			$out[] = array(
				'module' => isset( $r['module'] ) ? $r['module'] : '',
				'check'  => isset( $r['check'] ) ? $r['check'] : '',
				'title'  => isset( $r['title'] ) ? $r['title'] : '',
				'status' => $status,
				'note'   => $note,
			);
		}
		return $out;
	}
}
