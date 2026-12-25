<?php
/**
 * JSON export.
 *
 * @package Helix
 */

namespace Helix\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Full structured snapshot (report_version 2.0).
 */
final class JsonExporter {

	/**
	 * MIME type.
	 */
	const MIME = 'application/json; charset=utf-8';

	/**
	 * File extension.
	 */
	const EXT = 'json';

	/**
	 * Export a report.
	 *
	 * @param array $report Report from ReportBuilder::build().
	 * @return string
	 */
	public static function export( array $report ) {
		// The findings section references issues by number; full issue objects live in "issues".
		if ( isset( $report['findings']['groups'] ) && is_array( $report['findings']['groups'] ) ) {
			foreach ( $report['findings']['groups'] as $g => $group ) {
				foreach ( (array) $group['categories'] as $c => $cat ) {
					$numbers = array();
					foreach ( (array) $cat['issues'] as $issue ) {
						$numbers[] = isset( $issue['number'] ) ? $issue['number'] : '';
					}
					$report['findings']['groups'][ $g ]['categories'][ $c ]['issues'] = $numbers;
				}
			}
		}
		$json = wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
		return is_string( $json ) ? $json . "\n" : "{}\n";
	}
}
