<?php
/**
 * CSV export (issue list).
 *
 * @package Helix
 */

namespace Helix\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * One row per issue, protected against spreadsheet formula injection.
 */
final class CsvExporter {

	/**
	 * MIME type.
	 */
	const MIME = 'text/csv; charset=utf-8';

	/**
	 * File extension.
	 */
	const EXT = 'csv';

	/**
	 * Export a report.
	 *
	 * @param array $report Report from ReportBuilder::build().
	 * @return string
	 */
	public static function export( array $report ) {
		$header = array(
			__( 'Number', 'helix' ),
			__( 'Severity', 'helix' ),
			__( 'Confidence', 'helix' ),
			__( 'Category', 'helix' ),
			__( 'Title', 'helix' ),
			__( 'Status', 'helix' ),
			__( 'First detected (UTC)', 'helix' ),
			__( 'Last detected (UTC)', 'helix' ),
			__( 'Occurrences', 'helix' ),
			__( 'File', 'helix' ),
			__( 'Line', 'helix' ),
			__( 'Recommendation', 'helix' ),
		);
		$issues = array_merge(
			isset( $report['issues'] ) ? (array) $report['issues'] : array(),
			isset( $report['excluded'] ) ? (array) $report['excluded'] : array()
		);

		$handle = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return '';
		}
		self::put( $handle, $header );
		foreach ( $issues as $issue ) {
			$rec = isset( $issue['recommendation'] ) && is_array( $issue['recommendation'] ) ? $issue['recommendation'] : array();
			$how = isset( $rec['how'] ) && is_scalar( $rec['how'] ) ? (string) $rec['how'] : '';
			if ( '' === $how && isset( $rec['what'] ) && is_scalar( $rec['what'] ) ) {
				$how = (string) $rec['what'];
			}
			self::put(
				$handle,
				array(
					$issue['number'],
					$issue['severity_label'],
					$issue['confidence_label'],
					$issue['category_label'],
					$issue['title'],
					$issue['status_label'],
					self::date( $issue['first_detected'] ),
					self::date( $issue['last_detected'] ),
					(string) (int) $issue['occurrence_count'],
					$issue['file'],
					$issue['line'] > 0 ? (string) (int) $issue['line'] : '',
					$how,
				)
			);
		}
		rewind( $handle );
		$csv = stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		// UTF-8 BOM so spreadsheet applications detect the encoding.
		return "\xEF\xBB\xBF" . ( is_string( $csv ) ? $csv : '' );
	}

	/**
	 * Write one row.
	 *
	 * @param resource $handle Handle.
	 * @param array    $cells  Cells.
	 * @return void
	 */
	private static function put( $handle, array $cells ) {
		$cells = array_map( array( __CLASS__, 'cell' ), $cells );
		fputcsv( $handle, $cells, ',', '"', '\\' );
	}

	/**
	 * Neutralise formula injection: prefix cells starting with = + - @ (or tab, CR, LF) with '.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function cell( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		if ( '' !== $value && false !== strpos( "=+-@\t\r\n", $value[0] ) ) {
			$value = "'" . $value;
		}
		return $value;
	}

	/**
	 * ISO date as "Y-m-d H:i".
	 *
	 * @param string|null $iso ISO string.
	 * @return string
	 */
	private static function date( $iso ) {
		if ( empty( $iso ) ) {
			return '';
		}
		$ts = strtotime( (string) $iso );
		return false === $ts ? '' : gmdate( 'Y-m-d H:i', $ts );
	}
}
