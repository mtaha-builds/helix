<?php
/**
 * Snapshot repository: listing, detail and deletion.
 *
 * @package Helix
 */

namespace Helix\Snapshots;

use Helix\Core\Schema;
use Helix\Diagnostics\ScanManager;
use Helix\Diagnostics\SnapshotData;
use Helix\Issues\IssueRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Prepared-query access to hlx_snapshots and its related rows.
 */
final class SnapshotRepository {

	/**
	 * Snapshot statuses.
	 *
	 * @var string[]
	 */
	const STATUSES = array( 'running', 'complete', 'failed', 'cancelled' );

	/**
	 * Snapshot table.
	 *
	 * @return string
	 */
	public static function table() {
		return SnapshotData::table();
	}

	/**
	 * Decoded row.
	 *
	 * @param int  $id           Snapshot id.
	 * @param bool $with_results Include environment + results.
	 * @return array|null
	 */
	public static function get( $id, $with_results = true ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}
		return SnapshotData::get( $id, $with_results );
	}

	/**
	 * Decoded row by number (HLX-SNP-000001).
	 *
	 * @param string $number Number.
	 * @param bool   $with_results Include environment + results.
	 * @return array|null
	 */
	public static function get_by_number( $number, $with_results = true ) {
		global $wpdb;
		$table = self::table();
		$cols  = $with_results ? '*' : SnapshotData::LIGHT_COLUMNS;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE number = %s", (string) $number ), ARRAY_A );
		return SnapshotData::decode( $row );
	}

	/**
	 * Paginated list of light rows (newest first).
	 *
	 * Args: page, per_page (≤100), type, status.
	 *
	 * @param array $args Args.
	 * @return array { items (SnapshotSummary), total, page, per_page, pages }
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$table    = self::table();
		$page     = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		$per_page = max( 1, min( 100, isset( $args['per_page'] ) ? (int) $args['per_page'] : 20 ) );
		$where    = array( '1=1' );

		if ( ! empty( $args['type'] ) ) {
			$type = sanitize_key( (string) $args['type'] );
			if ( in_array( $type, ScanManager::TYPES, true ) ) {
				$where[] = $wpdb->prepare( 'type = %s', $type );
			}
		}
		if ( ! empty( $args['status'] ) ) {
			$status = sanitize_key( (string) $args['status'] );
			if ( in_array( $status, self::STATUSES, true ) ) {
				$where[] = $wpdb->prepare( 'status = %s', $status );
			}
		}

		$where_sql = implode( ' AND ', $where );
		$cols      = SnapshotData::LIGHT_COLUMNS;
		$offset    = ( $page - 1 ) * $per_page;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, $offset ),
			ARRAY_A
		);
		// phpcs:enable

		$items = array();
		foreach ( (array) $rows as $row ) {
			$decoded = SnapshotData::decode( $row );
			if ( $decoded ) {
				$items[] = SnapshotData::summary( $decoded );
			}
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * Issue REST shape with the severity/status recorded in the snapshot.
	 *
	 * @param array $row Decoded issue row from IssueRepository::for_snapshot().
	 * @return array
	 */
	public static function issue_for_snapshot( array $row ) {
		$issue                     = IssueRepository::to_api( $row );
		$issue['current_status']   = $issue['status'];
		$issue['current_severity'] = $issue['severity'];
		if ( ! empty( $row['snapshot_severity'] ) ) {
			$issue['severity'] = (string) $row['snapshot_severity'];
		}
		if ( ! empty( $row['snapshot_status'] ) ) {
			$issue['status'] = (string) $row['snapshot_status'];
		}
		$issue['first_snapshot_id'] = isset( $row['first_snapshot_id'] ) ? (int) $row['first_snapshot_id'] : 0;
		return $issue;
	}

	/**
	 * Issues of a snapshot in REST shape (snapshot-time severity/status).
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return array
	 */
	public static function issues( $snapshot_id ) {
		$out = array();
		foreach ( IssueRepository::for_snapshot( (int) $snapshot_id ) as $row ) {
			if ( is_array( $row ) ) {
				$out[] = self::issue_for_snapshot( $row );
			}
		}
		return $out;
	}

	/**
	 * SnapshotSummary + { environment, results, issues, limitations }.
	 *
	 * @param int $id Snapshot id.
	 * @return array|null
	 */
	public static function detail( $id ) {
		$row = self::get( $id, true );
		if ( ! $row ) {
			return null;
		}
		$results = is_array( $row['results'] ) ? array_values( $row['results'] ) : array();
		$summary = SnapshotData::summary( $row );
		$extra   = is_array( $row['summary'] ) ? $row['summary'] : array();

		return array_merge(
			$summary,
			array(
				'sync'        => isset( $extra['sync'] ) && is_array( $extra['sync'] ) ? $extra['sync'] : null,
				'categories'  => isset( $extra['categories'] ) && is_array( $extra['categories'] ) ? $extra['categories'] : array(),
				'environment' => is_array( $row['environment'] ) ? $row['environment'] : array(),
				'results'     => $results,
				'issues'      => self::issues( (int) $row['id'] ),
				'limitations' => SnapshotData::limitations( $results ),
			)
		);
	}

	/**
	 * The complete snapshot created before the given one, if any.
	 *
	 * @param int $id Snapshot id.
	 * @return array|null Light row.
	 */
	public static function previous_complete( $id ) {
		global $wpdb;
		$table = self::table();
		$cols  = SnapshotData::LIGHT_COLUMNS;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$cols} FROM {$table} WHERE status = 'complete' AND id < %d ORDER BY id DESC LIMIT 1", (int) $id ), ARRAY_A );
		return SnapshotData::decode( $row );
	}

	/**
	 * Delete a snapshot with its membership rows, scan logs and share links.
	 *
	 * Issues themselves are kept (they belong to the site's issue history).
	 *
	 * @param int $id Snapshot id.
	 * @return true|\WP_Error
	 */
	public static function delete( $id ) {
		global $wpdb;
		$id  = (int) $id;
		$row = self::get( $id, false );
		if ( ! $row ) {
			return new \WP_Error( 'helix_snapshot_not_found', __( 'Snapshot not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( 'running' === $row['status'] ) {
			return new \WP_Error( 'helix_snapshot_running', __( 'This snapshot is still being created. Cancel the scan before deleting it.', 'helix' ), array( 'status' => 409 ) );
		}

		$wpdb->delete( Schema::table( 'snapshot_issues' ), array( 'snapshot_id' => $id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'share_tokens' ), array( 'snapshot_id' => $id ), array( '%d' ) );
		$wpdb->delete( Schema::table( 'scan_logs' ), array( 'snapshot_id' => $id ), array( '%d' ) );
		$deleted = $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
		if ( ! $deleted ) {
			return new \WP_Error( 'helix_db_error', __( 'The snapshot could not be deleted.', 'helix' ), array( 'status' => 500 ) );
		}

		/**
		 * Fires after a snapshot was deleted.
		 *
		 * @param int   $id  Snapshot id.
		 * @param array $row Light row of the deleted snapshot.
		 */
		do_action( 'helix_snapshot_deleted', $id, $row );
		return true;
	}
}
