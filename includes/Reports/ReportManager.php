<?php
/**
 * Report rendering facade.
 *
 * @package Helix
 */

namespace Helix\Reports;

use Helix\Diagnostics\SnapshotData;
use Helix\Security\SecureDownload;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a snapshot into one of the export formats, in memory (nothing is written to disk).
 */
final class ReportManager {

	/**
	 * Format => exporter class.
	 *
	 * @var array
	 */
	const FORMATS = array(
		'pdf'  => PdfExporter::class,
		'json' => JsonExporter::class,
		'csv'  => CsvExporter::class,
		'txt'  => TextExporter::class,
	);

	/**
	 * Supported format slugs.
	 *
	 * @return string[]
	 */
	public static function formats() {
		return array_keys( self::FORMATS );
	}

	/**
	 * Whether a format is supported.
	 *
	 * @param string $format Format.
	 * @return bool
	 */
	public static function is_format( $format ) {
		return is_string( $format ) && isset( self::FORMATS[ $format ] );
	}

	/**
	 * Translated format labels.
	 *
	 * @return array
	 */
	public static function labels() {
		return array(
			'pdf'  => __( 'PDF report', 'helix' ),
			'json' => __( 'JSON (full structured data)', 'helix' ),
			'csv'  => __( 'CSV (issue list)', 'helix' ),
			'txt'  => __( 'Plain text', 'helix' ),
		);
	}

	/**
	 * Download file name, e.g. helix-HLX-SNP-000001.pdf.
	 *
	 * @param array  $snapshot SnapshotSummary or row (needs number or id).
	 * @param string $ext      Extension.
	 * @return string
	 */
	public static function filename( array $snapshot, $ext ) {
		$number = isset( $snapshot['number'] ) ? (string) $snapshot['number'] : '';
		$base   = preg_match( '/^[A-Z]{3}-[A-Z]{2,4}-\d{6,}$/', $number ) ? $number : 'snapshot-' . ( isset( $snapshot['id'] ) ? (int) $snapshot['id'] : 0 );
		return 'helix-' . $base . '.' . preg_replace( '/[^a-z0-9]/', '', (string) $ext );
	}

	/**
	 * Render a snapshot.
	 *
	 * @param int    $snapshot_id Snapshot id.
	 * @param string $format      pdf|json|csv|txt.
	 * @return array|\WP_Error { body, mime, filename, format, snapshot_id, number }
	 */
	public static function render( $snapshot_id, $format ) {
		if ( ! self::is_format( $format ) ) {
			return new \WP_Error( 'helix_invalid_format', __( 'Unsupported report format.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'helix' );
		}
		$report = ReportBuilder::build( (int) $snapshot_id, array( 'include_results' => 'json' === $format ) );
		if ( is_wp_error( $report ) ) {
			return $report;
		}
		$class = self::FORMATS[ $format ];
		$body  = call_user_func( array( $class, 'export' ), $report );

		return array(
			'body'        => (string) $body,
			'mime'        => constant( $class . '::MIME' ),
			'filename'    => self::filename( $report['snapshot'], constant( $class . '::EXT' ) ),
			'format'      => $format,
			'snapshot_id' => (int) $report['snapshot']['id'],
			'number'      => $report['snapshot']['number'],
		);
	}

	/**
	 * Validate that a snapshot can be exported.
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return array|\WP_Error Light row.
	 */
	public static function exportable( $snapshot_id ) {
		$row = SnapshotData::get( (int) $snapshot_id, false );
		if ( ! $row ) {
			return new \WP_Error( 'helix_snapshot_not_found', __( 'Snapshot not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( 'complete' !== $row['status'] ) {
			return new \WP_Error( 'helix_snapshot_incomplete', __( 'Reports are available for completed snapshots only.', 'helix' ), array( 'status' => 409 ) );
		}
		return $row;
	}

	/**
	 * Nonce-protected admin download URL for the current user.
	 *
	 * @param int    $snapshot_id Snapshot id.
	 * @param string $format      Format.
	 * @return string
	 */
	public static function download_url( $snapshot_id, $format ) {
		return SecureDownload::url( (int) $snapshot_id, (string) $format );
	}
}
