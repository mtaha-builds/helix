<?php
/**
 * Activity events (hlx_activity) + the helix_event action.
 *
 * @package Helix
 */

namespace Helix\Core;

use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Event log shared by core and features. Types are dotted, e.g. "scan.completed",
 * "issue.opened", "feature.toggled". Data is redacted before storage.
 */
final class Events {

	/**
	 * Severities.
	 *
	 * @var string[]
	 */
	const SEVERITIES = array( 'critical', 'high', 'medium', 'low', 'info' );

	/**
	 * Max stored rows (oldest pruned).
	 */
	const MAX_ROWS = 5000;

	/**
	 * Bridge core actions to events (cheap: callbacks only run when the action fires).
	 *
	 * @return void
	 */
	public static function boot() {
		add_action(
			'helix_scan_started',
			static function ( $scan_id, $snapshot_id ) {
				self::emit(
					'scan.started',
					'info',
					__( 'Scan started', 'helix' ),
					array(
						'scan_id' => (int) $scan_id,
						'snapshot_id' => (int) $snapshot_id,
					)
				);
			},
			10,
			2
		);
		add_action(
			'helix_scan_completed',
			static function ( $snapshot_id, $scan_id ) {
				self::emit(
					'scan.completed',
					'info',
					__( 'Scan completed', 'helix' ),
					array(
						'scan_id' => (int) $scan_id,
						'snapshot_id' => (int) $snapshot_id,
					)
				);
			},
			10,
			2
		);
		add_action(
			'helix_scan_cancelled',
			static function ( $scan_id ) {
				self::emit( 'scan.cancelled', 'info', __( 'Scan cancelled', 'helix' ), array( 'scan_id' => (int) $scan_id ) );
			}
		);
		add_action(
			'helix_issues_synced',
			static function ( $snapshot_id, $stats ) {
				$stats = is_array( $stats ) ? $stats : array();
				$new   = isset( $stats['new'] ) ? (int) $stats['new'] : 0;
				if ( $new > 0 ) {
					/* translators: %d: number of new issues */
					$title = sprintf( _n( '%d new issue found', '%d new issues found', $new, 'helix' ), $new );
					self::emit(
						'issue.opened',
						'medium',
						$title,
						array(
							'snapshot_id' => (int) $snapshot_id,
							'stats' => $stats,
						)
					);
					Notifications::add(
						array(
							'type'     => 'issue.opened',
							'severity' => 'medium',
							'title'    => $title,
							'link'     => admin_url( 'admin.php?page=helix#/issues' ),
							'dedupe'   => 'issues-synced-' . (int) $snapshot_id,
						)
					);
				}
			},
			10,
			2
		);
		add_action(
			'helix_issue_status_changed',
			static function ( $id, $status, $old ) {
				self::emit(
					'issue.status',
					'info',
					__( 'Issue status changed', 'helix' ),
					array(
						'issue_id' => (int) $id,
						'status' => (string) $status,
						'from' => (string) $old,
					)
				);
			},
			10,
			3
		);
		add_action(
			'helix_settings_updated',
			static function () {
				self::emit( 'settings.updated', 'info', __( 'Settings updated', 'helix' ) );
			}
		);
	}

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		return Schema::table( 'activity' );
	}

	/**
	 * Record an event and fire do_action( 'helix_event', $event ).
	 *
	 * @param string $type     Type (lowercase, dotted).
	 * @param string $severity Severity.
	 * @param string $title    Human title.
	 * @param array  $data     Extra data (redacted, JSON-encoded).
	 * @return int Event id (0 when not stored).
	 */
	public static function emit( $type, $severity = 'info', $title = '', array $data = array() ) {
		global $wpdb;
		$type     = substr( preg_replace( '/[^a-z0-9_.\-]/', '', strtolower( (string) $type ) ), 0, 60 );
		$severity = in_array( $severity, self::SEVERITIES, true ) ? $severity : 'info';
		$data     = class_exists( Redactor::class ) ? Redactor::redact( $data ) : $data;
		$event    = array(
			'id'         => 0,
			'type'       => $type,
			'severity'   => $severity,
			'title'      => wp_strip_all_tags( (string) $title ),
			'data'       => $data,
			'user_id'    => get_current_user_id(),
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( '' === $type ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert(
			self::table(),
			array(
				'type'       => $event['type'],
				'severity'   => $event['severity'],
				'title'      => substr( $event['title'], 0, 255 ),
				'data'       => wp_json_encode( $data ),
				'user_id'    => $event['user_id'],
				'created_at' => $event['created_at'],
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		if ( $ok ) {
			$event['id'] = (int) $wpdb->insert_id;
			if ( 0 === $event['id'] % 100 ) {
				self::prune();
			}
		}
		/**
		 * Fires for every Helix event.
		 *
		 * @param array $event id, type, severity, title, data, user_id, created_at.
		 */
		do_action( 'helix_event', $event );
		return $event['id'];
	}

	/**
	 * List events (newest first).
	 *
	 * @param array $args type (prefix match), severity, since (Y-m-d H:i:s UTC), page, per_page.
	 * @return array items, total.
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$table    = self::table();
		$where    = array( '1=1' );
		$params   = array();
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 200, (int) $args['per_page'] ) ) : 50;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		if ( ! empty( $args['type'] ) ) {
			$where[]  = 'type LIKE %s';
			$params[] = $wpdb->esc_like( (string) $args['type'] ) . '%';
		}
		if ( ! empty( $args['severity'] ) && in_array( $args['severity'], self::SEVERITIES, true ) ) {
			$where[]  = 'severity = %s';
			$params[] = $args['severity'];
		}
		if ( ! empty( $args['since'] ) ) {
			$where[]  = 'created_at >= %s';
			$params[] = (string) $args['since'];
		}
		$sql_where = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $row ) {
			$data    = json_decode( (string) $row['data'], true );
			$items[] = array(
				'id'         => (int) $row['id'],
				'type'       => (string) $row['type'],
				'severity'   => (string) $row['severity'],
				'title'      => (string) $row['title'],
				'data'       => is_array( $data ) ? $data : array(),
				'user_id'    => (int) $row['user_id'],
				'created_at' => mysql2date( 'c', $row['created_at'] . '+00:00', false ),
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Keep the table bounded.
	 *
	 * @return void
	 */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$cut = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", self::MAX_ROWS ) );
		if ( $cut > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $cut ) );
		}
		// phpcs:enable
	}
}
