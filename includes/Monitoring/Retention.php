<?php
/**
 * Retention cleanup of Helix's own data.
 *
 * @package Helix
 */

namespace Helix\Monitoring;

use Helix\Core\Schema;
use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes old snapshots (with their snapshot_issues, scan logs and share tokens), scan logs,
 * events and notifications. Issues are never deleted. Only Helix tables are touched.
 */
final class Retention {

	/**
	 * Rows deleted per query.
	 */
	const BATCH = 200;

	/**
	 * Cron callback.
	 *
	 * @return array
	 */
	public static function cron() {
		if ( ! Schema::tables_exist() ) {
			return array();
		}
		$result = self::run();
		Monitor::set_run( 'retention', array_merge( array( 'at' => gmdate( 'Y-m-d H:i:s' ) ), $result ) );
		$total = $result['snapshots'] + $result['scan_logs'] + $result['events'] + $result['notifications'];
		if ( $total > 0 ) {
			Monitor::log_event(
				'info',
				sprintf(
					/* translators: 1: snapshots, 2: scan logs, 3: events, 4: notifications */
					__( 'Retention cleanup removed %1$d snapshot(s), %2$d scan log(s), %3$d event(s) and %4$d notification(s). Issues are kept.', 'helix' ),
					$result['snapshots'],
					$result['scan_logs'],
					$result['events'],
					$result['notifications']
				),
				array_merge( array( 'event' => 'retention' ), $result )
			);
		}
		return $result;
	}

	/**
	 * Run the cleanup.
	 *
	 * @param float      $time_limit Seconds.
	 * @param array|null $settings   Override { retention_days, max_snapshots } (tests).
	 * @return array { snapshots, snapshot_issues, scan_logs, events, notifications, share_tokens, complete }
	 */
	public static function run( $time_limit = 15.0, $settings = null ) {
		global $wpdb;
		$days     = (int) ( isset( $settings['retention_days'] ) ? $settings['retention_days'] : Settings::get( 'retention_days' ) );
		$max      = (int) ( isset( $settings['max_snapshots'] ) ? $settings['max_snapshots'] : Settings::get( 'max_snapshots' ) );
		$days     = max( 1, $days );
		$max      = max( 1, $max );
		$cutoff   = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$deadline = microtime( true ) + max( 1.0, (float) $time_limit );
		$out      = array(
			'snapshots'       => 0,
			'snapshot_issues' => 0,
			'scan_logs'       => 0,
			'events'          => 0,
			'notifications'   => 0,
			'share_tokens'    => 0,
			'complete'        => true,
		);

		$snapshots = Schema::table( 'snapshots' );
		$logs      = Schema::table( 'scan_logs' );
		$events    = Schema::table( 'events' );
		$notes     = Schema::table( 'notifications' );

		// 1. Snapshots older than the cutoff (never running ones).
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$snapshots} WHERE status <> %s AND created_at < %s ORDER BY id ASC LIMIT %d", 'running', $cutoff, self::BATCH ) );
			self::delete_snapshots( $ids, $out );
			$batch_count = count( $ids );
		} while ( self::BATCH === $batch_count && microtime( true ) < $deadline );

		// 2. Keep at most $max snapshots (newest kept; running ones neither counted nor deleted).
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$snapshots} WHERE status <> %s ORDER BY id DESC LIMIT %d, %d", 'running', $max, self::BATCH ) );
			self::delete_snapshots( $ids, $out );
			$batch_count = count( $ids );
		} while ( self::BATCH === $batch_count && microtime( true ) < $deadline );

		// 3. Scan logs, events and notifications older than the cutoff.
		$tables = array(
			'scan_logs'     => array( $logs, "status <> 'running' AND started_at < %s" ),
			'events'        => array( $events, 'last_at < %s' ),
			'notifications' => array( $notes, 'created_at < %s' ),
		);
		foreach ( $tables as $key => $info ) {
			do {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$n            = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$info[0]} WHERE {$info[1]} ORDER BY id ASC LIMIT %d", $cutoff, self::BATCH * 5 ) );
				$out[ $key ] += max( 0, $n );
			} while ( self::BATCH * 5 === $n && microtime( true ) < $deadline );
		}

		$out['complete'] = microtime( true ) < $deadline;
		if ( ! $out['complete'] && ! wp_next_scheduled( Scheduler::RETENTION_HOOK, array( 'continue' ) ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, Scheduler::RETENTION_HOOK, array( 'continue' ) );
		}
		return $out;
	}

	/**
	 * Delete snapshots and their dependent rows.
	 *
	 * @param array $ids Snapshot ids.
	 * @param array $out Counters (by ref).
	 * @return void
	 */
	private static function delete_snapshots( $ids, array &$out ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		if ( empty( $ids ) ) {
			return;
		}
		$ph = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		foreach (
			array(
				'snapshot_issues' => array( Schema::table( 'snapshot_issues' ), 'snapshot_id' ),
				'scan_logs'       => array( Schema::table( 'scan_logs' ), 'snapshot_id' ),
				'share_tokens'    => array( Schema::table( 'share_tokens' ), 'snapshot_id' ),
				'snapshots'       => array( Schema::table( 'snapshots' ), 'id' ),
			) as $key => $info
		) {
			$extra = 'scan_logs' === $key ? " AND status <> 'running'" : '';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$n            = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$info[0]} WHERE {$info[1]} IN ({$ph}){$extra}", $ids ) );
			$out[ $key ] += max( 0, $n );
		}
		/**
		 * Fires after snapshots were deleted by the retention cleanup (e.g. to remove report files).
		 *
		 * @param int[] $ids Snapshot ids.
		 */
		do_action( 'helix_snapshots_deleted', $ids );
	}
}
