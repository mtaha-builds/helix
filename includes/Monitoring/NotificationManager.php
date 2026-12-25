<?php
/**
 * Alert evaluation, de-duplication, throttling and email digests.
 *
 * @package Helix
 */

namespace Helix\Monitoring;

use Helix\Core\Schema;
use Helix\Core\Settings;
use Helix\Diagnostics\SnapshotData;
use Helix\Helpers\Environment;
use Helix\Helpers\Json;
use Helix\Issues\IssueRepository;
use Helix\Issues\SeverityManager;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a completed snapshot into alerts and sends one digest email per scan.
 *
 * This is the only class (besides the manual test-email route) that calls wp_mail(), and only
 * when monitoring is enabled in Settings.
 */
final class NotificationManager {

	/**
	 * Alert types.
	 *
	 * @var string[]
	 */
	const TYPES = array( 'new_issue', 'severity_raised', 'reopened', 'health_worsened', 'php_error', 'update', 'disk_space', 'db_growth' );

	/**
	 * Health status rank (higher = worse).
	 *
	 * @var array
	 */
	const HEALTH_RANK = array(
		'healthy'   => 0,
		'attention' => 1,
		'at_risk'   => 2,
		'critical'  => 3,
	);

	/**
	 * Maximum alerts listed in detail in one email (all are recorded).
	 */
	const MAX_DETAILED = 25;

	/**
	 * DB size history entries kept in the monitor state.
	 */
	const DB_HISTORY = 30;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		return Schema::table( 'notifications' );
	}

	/**
	 * Evaluate alerts for a completed snapshot and send/record them.
	 *
	 * @param int   $snapshot_id Snapshot id.
	 * @param array $args        { force: bool (ignore monitoring_enabled — tests/tools), scan_id: int }.
	 * @return array { evaluated: bool, alerts: n, sent: n, failed: n, throttled: n, recipients: n, items: [alert] }
	 */
	public static function evaluate( $snapshot_id, array $args = array() ) {
		$snapshot_id = (int) $snapshot_id;
		$result      = array(
			'evaluated'  => false,
			'alerts'     => 0,
			'sent'       => 0,
			'failed'     => 0,
			'throttled'  => 0,
			'recipients' => 0,
			'items'      => array(),
		);
		Settings::flush();
		if ( empty( $args['force'] ) && ! Settings::get( 'monitoring_enabled' ) ) {
			return $result;
		}
		$snapshot = SnapshotData::get( $snapshot_id, false );
		if ( ! $snapshot || 'complete' !== $snapshot['status'] ) {
			return $result;
		}
		$result['evaluated'] = true;

		$alerts = self::collect( $snapshot );
		/**
		 * Filter the alerts produced for a snapshot before throttling.
		 *
		 * @param array $alerts   Alerts { type, fingerprint, issue_id, severity, title, message, url }.
		 * @param array $snapshot Snapshot row (light).
		 */
		$alerts = (array) apply_filters( 'helix_alerts', $alerts, $snapshot );
		$alerts = self::unique( $alerts );

		$dispatch = self::dispatch( $alerts, $snapshot );
		$result   = array_merge( $result, $dispatch );

		Monitor::set_run(
			'alerts',
			array(
				'at'          => gmdate( 'Y-m-d H:i:s' ),
				'snapshot_id' => $snapshot_id,
				'alerts'      => $result['alerts'],
				'sent'        => $result['sent'],
				'failed'      => $result['failed'],
				'throttled'   => $result['throttled'],
			)
		);
		if ( $result['alerts'] > 0 ) {
			$severity = 'info';
			if ( $result['failed'] > 0 ) {
				$severity = 'medium';
			}
			Monitor::log_event(
				$severity,
				sprintf(
					/* translators: 1: alerts, 2: sent, 3: throttled, 4: failed, 5: snapshot number */
					__( '%1$d alert(s) for snapshot %5$s: %2$d sent, %3$d throttled, %4$d failed.', 'helix' ),
					$result['alerts'],
					$result['sent'],
					$result['throttled'],
					$result['failed'],
					(string) $snapshot['number']
				),
				array(
					'event'       => 'alerts',
					'snapshot_id' => $snapshot_id,
					'sent'        => $result['sent'],
					'throttled'   => $result['throttled'],
					'failed'      => $result['failed'],
				)
			);
		}
		return $result;
	}

	/**
	 * Build every candidate alert for a snapshot (no side effects except the DB size history).
	 *
	 * @param array $snapshot Light snapshot row.
	 * @return array
	 */
	public static function collect( array $snapshot ) {
		$min    = (string) Settings::get( 'alert_min_severity' );
		$alerts = array_merge(
			self::issue_alerts( $snapshot ),
			self::health_alerts( $snapshot ),
			self::php_error_alerts( $snapshot ),
			self::update_alerts(),
			self::disk_alerts(),
			self::db_growth_alerts( $snapshot )
		);
		$out    = array();
		foreach ( $alerts as $alert ) {
			// Threshold-based alerts have their own setting; the minimum severity applies to the rest.
			if ( empty( $alert['threshold'] ) && SeverityManager::rank( $alert['severity'] ) > SeverityManager::rank( $min ) ) {
				continue;
			}
			unset( $alert['threshold'] );
			$out[] = $alert;
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return SeverityManager::rank( $a['severity'] ) - SeverityManager::rank( $b['severity'] );
			}
		);
		return $out;
	}

	/**
	 * One alert shape.
	 *
	 * @param string   $type      Type.
	 * @param string   $key       Stable identity (hashed into the fingerprint).
	 * @param string   $severity  Severity.
	 * @param string   $title     Title.
	 * @param string   $message   Message.
	 * @param int|null $issue_id  Issue id.
	 * @param string   $url       Admin URL.
	 * @param bool     $threshold Threshold alert (ignores the minimum severity).
	 * @return array
	 */
	private static function alert( $type, $key, $severity, $title, $message, $issue_id = null, $url = '', $threshold = false ) {
		return array(
			'type'        => $type,
			'fingerprint' => sha1( $type . '|' . $key ),
			'issue_id'    => null === $issue_id ? null : (int) $issue_id,
			'severity'    => SeverityManager::normalize_severity( $severity ),
			'title'       => Redactor::redact_string( wp_strip_all_tags( (string) $title ) ),
			'message'     => Redactor::redact_string( wp_strip_all_tags( (string) $message ) ),
			'url'         => '' !== $url ? $url : admin_url( 'admin.php?page=helix' ),
			'threshold'   => (bool) $threshold,
		);
	}

	/**
	 * New issues, raised severities and reopened issues of this snapshot.
	 *
	 * @param array $snapshot Snapshot.
	 * @return array
	 */
	private static function issue_alerts( array $snapshot ) {
		global $wpdb;
		$sid    = (int) $snapshot['id'];
		$issues = IssueRepository::for_snapshot( $sid );
		$open   = array();
		foreach ( $issues as $issue ) {
			$status = isset( $issue['snapshot_status'] ) ? (string) $issue['snapshot_status'] : (string) $issue['status'];
			if ( SeverityManager::is_open( $status ) && SeverityManager::is_open( (string) $issue['status'] ) ) {
				$open[ (int) $issue['id'] ] = $issue;
			}
		}
		if ( empty( $open ) ) {
			return array();
		}

		// Severity of each issue in the most recent earlier snapshot that contained it.
		$si       = Schema::table( 'snapshot_issues' );
		$ids      = array_keys( $open );
		$previous = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$ph     = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$params = array_merge( array( $sid ), $chunk, array( $sid ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$sql  = $wpdb->prepare( "SELECT si.issue_id, si.severity FROM {$si} si INNER JOIN ( SELECT issue_id, MAX(snapshot_id) AS sid FROM {$si} WHERE snapshot_id < %d AND issue_id IN ({$ph}) GROUP BY issue_id ) x ON x.issue_id = si.issue_id AND x.sid = si.snapshot_id WHERE si.snapshot_id < %d", $params );
			$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $rows as $row ) {
				$previous[ (int) $row['issue_id'] ] = (string) $row['severity'];
			}
		}

		$created = strtotime( $snapshot['created_at'] . ' UTC' );
		$out     = array();
		foreach ( $open as $id => $issue ) {
			$severity = SeverityManager::normalize_severity( isset( $issue['snapshot_severity'] ) ? $issue['snapshot_severity'] : $issue['severity'] );
			$url      = admin_url( 'admin.php?page=helix-issues&issue=' . $id );
			$label    = (string) $issue['number'] . ' ' . (string) $issue['title'];
			$fp       = (string) $issue['fingerprint'];
			$desc     = wp_trim_words( wp_strip_all_tags( (string) $issue['description'] ), 40 );

			if ( (int) $issue['first_snapshot_id'] === $sid ) {
				$out[] = self::alert( 'new_issue', $fp . '|' . $severity, $severity, $label, $desc, $id, $url );
				continue;
			}
			if ( self::reopened_in( $issue, $created ) ) {
				$out[] = self::alert( 'reopened', $fp, $severity, $label, __( 'This issue was resolved earlier and has been detected again.', 'helix' ), $id, $url );
				continue;
			}
			if ( isset( $previous[ $id ] ) && SeverityManager::rank( $severity ) < SeverityManager::rank( $previous[ $id ] ) ) {
				$out[] = self::alert(
					'severity_raised',
					$fp . '|' . $severity,
					$severity,
					$label,
					/* translators: 1: old severity, 2: new severity */
					sprintf( __( 'Severity rose from %1$s to %2$s.', 'helix' ), $previous[ $id ], $severity ),
					$id,
					$url
				);
			}
		}
		return $out;
	}

	/**
	 * Whether the issue was reopened during this snapshot (history entry at/after its start).
	 *
	 * @param array $issue   Decoded issue row.
	 * @param int   $created Snapshot start timestamp.
	 * @return bool
	 */
	private static function reopened_in( array $issue, $created ) {
		if ( 'reopened' !== (string) ( isset( $issue['snapshot_status'] ) ? $issue['snapshot_status'] : $issue['status'] ) ) {
			return false;
		}
		$history = isset( $issue['history'] ) && is_array( $issue['history'] ) ? $issue['history'] : array();
		for ( $i = count( $history ) - 1; $i >= 0; $i-- ) {
			$entry = $history[ $i ];
			if ( is_array( $entry ) && isset( $entry['status'] ) && 'reopened' === $entry['status'] ) {
				$at = isset( $entry['at'] ) ? strtotime( $entry['at'] . ' UTC' ) : false;
				return false !== $at && $at >= (int) $created - 5;
			}
		}
		return false;
	}

	/**
	 * Health status worsened compared with the previous complete snapshot of the same modules.
	 *
	 * @param array $snapshot Snapshot.
	 * @return array
	 */
	private static function health_alerts( array $snapshot ) {
		global $wpdb;
		$current = (string) $snapshot['overall_status'];
		if ( ! isset( self::HEALTH_RANK[ $current ] ) ) {
			return array();
		}
		$table   = SnapshotData::table();
		$modules = Json::encode( isset( $snapshot['modules'] ) ? $snapshot['modules'] : array() );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$prev = $wpdb->get_row( $wpdb->prepare( "SELECT id, number, overall_status FROM {$table} WHERE status = 'complete' AND id < %d AND modules = %s ORDER BY id DESC LIMIT 1", (int) $snapshot['id'], $modules ), ARRAY_A );
		if ( ! $prev || ! isset( self::HEALTH_RANK[ (string) $prev['overall_status'] ] ) ) {
			return array();
		}
		$from = (string) $prev['overall_status'];
		if ( self::HEALTH_RANK[ $current ] <= self::HEALTH_RANK[ $from ] ) {
			return array();
		}
		$map = array(
			'critical'  => 'critical',
			'at_risk'   => 'high',
			'attention' => 'medium',
		);
		return array(
			self::alert(
				'health_worsened',
				$current . '|' . (int) $snapshot['id'],
				$map[ $current ],
				/* translators: 1: previous status, 2: new status */
				sprintf( __( 'Site health changed from %1$s to %2$s', 'helix' ), SeverityManager::label( $from ), SeverityManager::label( $current ) ),
				sprintf(
					/* translators: 1: previous snapshot number, 2: current snapshot number, 3: score */
					__( 'Compared with snapshot %1$s, snapshot %2$s reports a worse health status (score %3$s).', 'helix' ),
					(string) $prev['number'],
					(string) $snapshot['number'],
					null === $snapshot['health_score'] ? '–' : (string) (int) $snapshot['health_score']
				),
				null,
				admin_url( 'admin.php?page=helix-snapshots' )
			),
		);
	}

	/**
	 * Critical PHP errors captured at runtime since the last check.
	 *
	 * @param array $snapshot Snapshot.
	 * @return array
	 */
	private static function php_error_alerts( array $snapshot ) {
		global $wpdb;
		$state = Monitor::state();
		$since = ! empty( $state['errors_checked'] ) ? (string) $state['errors_checked'] : gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$now   = gmdate( 'Y-m-d H:i:s' );
		$table = Schema::table( 'events' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, fingerprint, message, context, count, last_at FROM {$table} WHERE type = %s AND severity = %s AND last_at > %s ORDER BY last_at DESC LIMIT 50", 'php_error', 'critical', $since ), ARRAY_A );
		Monitor::update_state( array( 'errors_checked' => $now ) );
		$out = array();
		foreach ( (array) $rows as $row ) {
			$context = Json::decode_array( $row['context'] );
			$where   = '';
			if ( ! empty( $context['file'] ) ) {
				$where = ' (' . (string) $context['file'] . ( ! empty( $context['line'] ) ? ':' . (int) $context['line'] : '' ) . ')';
			}
			$out[] = self::alert(
				'php_error',
				(string) $row['fingerprint'],
				'critical',
				__( 'Critical PHP error captured', 'helix' ),
				sprintf(
					/* translators: 1: message, 2: location, 3: occurrences */
					__( '%1$s%2$s — seen %3$d time(s).', 'helix' ),
					wp_trim_words( (string) $row['message'], 40 ),
					$where,
					(int) $row['count']
				),
				null,
				admin_url( 'admin.php?page=helix-issues&category=errors' )
			);
		}
		return $out;
	}

	/**
	 * Important WordPress core update available.
	 *
	 * Plugin and theme security releases are not flagged by WordPress.org update data, so they
	 * are covered by the issue alerts of the plugins/themes update checks instead.
	 *
	 * @return array
	 */
	private static function update_alerts() {
		global $wp_version;
		$updates = get_site_transient( 'update_core' );
		if ( ! is_object( $updates ) || empty( $updates->updates ) || ! is_array( $updates->updates ) ) {
			return array();
		}
		$branch = implode( '.', array_slice( explode( '.', (string) $wp_version ), 0, 2 ) );
		$best   = null;
		foreach ( $updates->updates as $offer ) {
			if ( ! is_object( $offer ) || empty( $offer->response ) || 'upgrade' !== $offer->response || empty( $offer->current ) ) {
				continue;
			}
			if ( version_compare( (string) $offer->current, (string) $wp_version, '<=' ) ) {
				continue;
			}
			$same = 0 === strpos( (string) $offer->current, $branch . '.' );
			if ( null === $best || ( $same && ! $best[1] ) ) {
				$best = array( (string) $offer->current, $same );
			}
		}
		if ( null === $best ) {
			return array();
		}
		return array(
			self::alert(
				'update',
				'core|' . $best[0],
				$best[1] ? 'high' : 'medium',
				/* translators: %s: version */
				sprintf( __( 'WordPress %s is available', 'helix' ), $best[0] ),
				$best[1]
					/* translators: 1: installed version, 2: new version */
					? sprintf( __( 'A maintenance/security release for your branch is available (installed %1$s, available %2$s). These releases usually contain security fixes.', 'helix' ), $wp_version, $best[0] )
					/* translators: 1: installed version, 2: new version */
					: sprintf( __( 'A new WordPress version is available (installed %1$s, available %2$s).', 'helix' ), $wp_version, $best[0] ),
				null,
				admin_url( 'update-core.php' ),
				true
			),
		);
	}

	/**
	 * Free disk space below the threshold.
	 *
	 * @return array
	 */
	private static function disk_alerts() {
		$threshold = (int) Settings::get( 'disk_threshold_mb' );
		$free      = self::disk_free();
		if ( $threshold <= 0 || null === $free ) {
			return array();
		}
		$limit = $threshold * MB_IN_BYTES;
		if ( $free >= $limit ) {
			return array();
		}
		return array(
			self::alert(
				'disk_space',
				'disk_low',
				$free < $limit / 4 ? 'critical' : 'high',
				__( 'Low free disk space', 'helix' ),
				sprintf(
					/* translators: 1: free space, 2: threshold */
					__( 'Only %1$s free on the partition that holds WordPress (alert threshold %2$s). Hosting quotas may be lower than physical free space.', 'helix' ),
					Environment::format_bytes( (int) $free ),
					Environment::format_bytes( (int) $limit )
				),
				null,
				admin_url( 'admin.php?page=helix-issues&category=server' ),
				true
			),
		);
	}

	/**
	 * Free bytes on the WordPress partition, or null when not exposed.
	 *
	 * @return float|null
	 */
	public static function disk_free() {
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		if ( ! function_exists( 'disk_free_space' ) || in_array( 'disk_free_space', $disabled, true ) ) {
			return null;
		}
		$free = @disk_free_space( ABSPATH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return ( false === $free || $free <= 0 ) ? null : (float) $free;
	}

	/**
	 * Current DB size (site tables, Helix's own tables excluded), or null.
	 *
	 * @return int|null
	 */
	public static function db_size() {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$size     = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT SUM(DATA_LENGTH + INDEX_LENGTH) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s AND TABLE_NAME NOT LIKE %s',
				$wpdb->dbname,
				$wpdb->esc_like( $wpdb->base_prefix ) . '%',
				'%' . $wpdb->esc_like( '_hlx_' ) . '%'
			)
		);
		$wpdb->suppress_errors( $suppress );
		return ( null === $size || '' === $size ) ? null : (int) $size;
	}

	/**
	 * Record the DB size for a snapshot (history used by the growth alert).
	 *
	 * @param int      $snapshot_id Snapshot id.
	 * @param int|null $size        Size (measured when null).
	 * @return int|null Size.
	 */
	public static function record_db_size( $snapshot_id, $size = null ) {
		$size = null === $size ? self::db_size() : (int) $size;
		if ( null === $size ) {
			return null;
		}
		$state                                  = Monitor::state();
		$history                                = is_array( $state['db_sizes'] ) ? $state['db_sizes'] : array();
		$history[ (string) (int) $snapshot_id ] = array(
			'size' => (int) $size,
			'at'   => gmdate( 'Y-m-d H:i:s' ),
		);
		uksort(
			$history,
			static function ( $a, $b ) {
				return (int) $a - (int) $b;
			}
		);
		$history = array_slice( $history, -self::DB_HISTORY, null, true );
		Monitor::update_state( array( 'db_sizes' => $history ) );
		return $size;
	}

	/**
	 * Database growth above the configured percentage vs the previous snapshot.
	 *
	 * @param array $snapshot Snapshot.
	 * @return array
	 */
	private static function db_growth_alerts( array $snapshot ) {
		$sid     = (int) $snapshot['id'];
		$state   = Monitor::state();
		$history = is_array( $state['db_sizes'] ) ? $state['db_sizes'] : array();
		$prev    = null;
		$prev_id = 0;
		foreach ( $history as $id => $entry ) {
			if ( (int) $id < $sid && is_array( $entry ) && isset( $entry['size'] ) && (int) $id > $prev_id ) {
				$prev    = (int) $entry['size'];
				$prev_id = (int) $id;
			}
		}
		$current = isset( $history[ (string) $sid ]['size'] ) ? (int) $history[ (string) $sid ]['size'] : self::record_db_size( $sid );
		if ( null === $current || null === $prev || $prev <= 0 ) {
			return array();
		}
		$growth  = ( $current - $prev ) / $prev * 100;
		$percent = (int) Settings::get( 'db_growth_percent' );
		if ( $growth <= $percent ) {
			return array();
		}
		return array(
			self::alert(
				'db_growth',
				'db_growth|' . $prev_id,
				$growth > $percent * 4 ? 'high' : 'medium',
				__( 'Database grew faster than expected', 'helix' ),
				sprintf(
					/* translators: 1: percent, 2: old size, 3: new size, 4: threshold */
					__( 'The database grew by %1$s%% since the previous snapshot (%2$s → %3$s; alert threshold %4$d%%). Helix tables are excluded.', 'helix' ),
					number_format_i18n( $growth, 1 ),
					Environment::format_bytes( $prev ),
					Environment::format_bytes( $current ),
					$percent
				),
				null,
				admin_url( 'admin.php?page=helix-database' ),
				true
			),
		);
	}

	/**
	 * Drop duplicate fingerprints (first wins) and invalid entries.
	 *
	 * @param array $alerts Alerts.
	 * @return array
	 */
	private static function unique( array $alerts ) {
		$out = array();
		foreach ( $alerts as $alert ) {
			if ( ! is_array( $alert ) || empty( $alert['fingerprint'] ) || ! preg_match( '/^[a-f0-9]{40}$/', (string) $alert['fingerprint'] ) ) {
				continue;
			}
			if ( ! isset( $out[ $alert['fingerprint'] ] ) ) {
				$out[ $alert['fingerprint'] ] = array_merge(
					array(
						'type'     => 'alert',
						'issue_id' => null,
						'severity' => 'info',
						'title'    => '',
						'message'  => '',
						'url'      => admin_url( 'admin.php?page=helix' ),
					),
					$alert
				);
			}
		}
		return array_values( $out );
	}

	/**
	 * Whether an alert fingerprint was already sent within the throttle window.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @param int    $hours       Window.
	 * @return bool
	 */
	public static function is_throttled( $fingerprint, $hours ) {
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - max( 1, (int) $hours ) * HOUR_IN_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE fingerprint = %s AND status = %s AND created_at >= %s LIMIT 1", $fingerprint, 'sent', $since ) );
	}

	/**
	 * Recipients: alert_emails or the site admin email.
	 *
	 * @return string[]
	 */
	public static function recipients() {
		$list = array_filter( array_map( 'trim', explode( ',', (string) Settings::get( 'alert_emails' ) ) ) );
		if ( empty( $list ) ) {
			$admin = (string) get_option( 'admin_email' );
			$list  = is_email( $admin ) ? array( $admin ) : array();
		}
		/**
		 * Filter alert recipients.
		 *
		 * @param string[] $list Email addresses.
		 */
		$list = (array) apply_filters( 'helix_alert_recipients', array_values( $list ) );
		return array_values( array_unique( array_filter( $list, 'is_email' ) ) );
	}

	/**
	 * Throttle, send one digest per recipient and record every notification.
	 *
	 * @param array $alerts   Alerts.
	 * @param array $snapshot Snapshot.
	 * @return array { alerts, sent, failed, throttled, recipients, items }
	 */
	public static function dispatch( array $alerts, array $snapshot ) {
		$out   = array(
			'alerts'     => count( $alerts ),
			'sent'       => 0,
			'failed'     => 0,
			'throttled'  => 0,
			'recipients' => 0,
			'items'      => array(),
		);
		$hours = (int) Settings::get( 'alert_throttle_hours' );
		$send  = array();
		foreach ( $alerts as $alert ) {
			if ( self::is_throttled( $alert['fingerprint'], $hours ) ) {
				self::record( $alert, '', '', 'throttled' );
				++$out['throttled'];
				$alert['status'] = 'throttled';
			} else {
				$send[]          = $alert;
				$alert['status'] = 'pending';
			}
			$out['items'][] = $alert;
		}
		if ( empty( $send ) ) {
			return $out;
		}

		$recipients        = self::recipients();
		$out['recipients'] = count( $recipients );
		$email             = self::build_email( $send, $snapshot );
		$status_by_fp      = array();

		if ( empty( $recipients ) ) {
			foreach ( $send as $alert ) {
				self::record( $alert, '', $email['subject'], 'failed' );
				$status_by_fp[ $alert['fingerprint'] ] = 'failed';
			}
			$out['failed'] = count( $send );
		} else {
			$any_sent = false;
			foreach ( $recipients as $to ) {
				$ok     = self::send( $to, $email );
				$status = $ok ? 'sent' : 'failed';
				foreach ( $send as $alert ) {
					self::record( $alert, $to, $email['subject'], $status );
					if ( $ok || ! isset( $status_by_fp[ $alert['fingerprint'] ] ) ) {
						$status_by_fp[ $alert['fingerprint'] ] = $status;
					}
				}
				$any_sent = $any_sent || $ok;
			}
			$out[ $any_sent ? 'sent' : 'failed' ] = count( $send );
		}
		foreach ( $out['items'] as $i => $item ) {
			if ( isset( $status_by_fp[ $item['fingerprint'] ] ) && 'pending' === $item['status'] ) {
				$out['items'][ $i ]['status'] = $status_by_fp[ $item['fingerprint'] ];
			}
		}
		return $out;
	}

	/**
	 * Send one digest email (HTML + plain-text alternative).
	 *
	 * @param string $to    Recipient.
	 * @param array  $email { subject, text, html }.
	 * @return bool
	 */
	private static function send( $to, array $email ) {
		$text   = $email['text'];
		$alt_cb = static function ( $phpmailer ) use ( $text ) {
			if ( is_object( $phpmailer ) && property_exists( $phpmailer, 'AltBody' ) ) {
				$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
		};
		add_action( 'phpmailer_init', $alt_cb );
		try {
			$ok = wp_mail( $to, $email['subject'], $email['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		remove_action( 'phpmailer_init', $alt_cb );
		return (bool) $ok;
	}

	/**
	 * Insert a notification row.
	 *
	 * @param array  $alert     Alert.
	 * @param string $recipient Recipient.
	 * @param string $subject   Subject.
	 * @param string $status    sent|failed|throttled.
	 * @return void
	 */
	private static function record( array $alert, $recipient, $subject, $status ) {
		global $wpdb;
		$wpdb->insert(
			self::table(),
			array(
				'fingerprint' => (string) $alert['fingerprint'],
				'issue_id'    => empty( $alert['issue_id'] ) ? null : (int) $alert['issue_id'],
				'type'        => substr( sanitize_key( (string) $alert['type'] ), 0, 30 ),
				'channel'     => 'email',
				'recipient'   => substr( (string) $recipient, 0, 190 ),
				'subject'     => substr( '' !== $subject ? (string) $subject : (string) $alert['title'], 0, 255 ),
				'status'      => $status,
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Digest email.
	 *
	 * @param array $alerts   Alerts to include.
	 * @param array $snapshot Snapshot.
	 * @return array { subject, text, html }
	 */
	public static function build_email( array $alerts, array $snapshot ) {
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$site    = '' !== $site ? $site : wp_parse_url( home_url(), PHP_URL_HOST );
		$count   = count( $alerts );
		$top     = $count ? $alerts[0]['severity'] : 'info';
		$labels  = self::severity_labels();
		$subject = sprintf(
			/* translators: 1: site name, 2: alert count, 3: highest severity */
			_n( '[%1$s] Helix: %2$d %3$s alert', '[%1$s] Helix: %2$d alerts (highest: %3$s)', $count, 'helix' ),
			$site,
			$count,
			$labels[ $top ]
		);
		$dash   = admin_url( 'admin.php?page=helix' );
		$number = (string) $snapshot['number'];
		$score  = null === $snapshot['health_score'] ? '–' : (string) (int) $snapshot['health_score'];
		$intro  = sprintf(
			/* translators: 1: snapshot number, 2: health score, 3: status label */
			__( 'Snapshot %1$s finished with health score %2$s (%3$s).', 'helix' ),
			$number,
			$score,
			SeverityManager::label( (string) $snapshot['overall_status'] )
		);
		$detailed = array_slice( $alerts, 0, self::MAX_DETAILED );
		$more     = $count - count( $detailed );
		$types    = self::type_labels();

		$text  = $intro . "\n\n";
		$rows  = '';
		$theme = array(
			'critical' => '#b42318',
			'high'     => '#c4320a',
			'medium'   => '#a15c07',
			'low'      => '#175cd3',
			'info'     => '#475467',
		);
		foreach ( $detailed as $alert ) {
			$sev   = isset( $labels[ $alert['severity'] ] ) ? $labels[ $alert['severity'] ] : $alert['severity'];
			$type  = isset( $types[ $alert['type'] ] ) ? $types[ $alert['type'] ] : $alert['type'];
			$text .= '[' . strtoupper( $sev ) . '] ' . $type . ': ' . $alert['title'] . "\n";
			if ( '' !== $alert['message'] ) {
				$text .= '  ' . $alert['message'] . "\n";
			}
			$text .= '  ' . $alert['url'] . "\n\n";
			$color = isset( $theme[ $alert['severity'] ] ) ? $theme[ $alert['severity'] ] : '#475467';
			$rows .= '<tr><td style="padding:10px 12px;border-bottom:1px solid #eaecf0;vertical-align:top;white-space:nowrap;"><strong style="color:' . esc_attr( $color ) . ';">' . esc_html( $sev ) . '</strong></td>'
				. '<td style="padding:10px 12px;border-bottom:1px solid #eaecf0;vertical-align:top;"><div style="font-size:12px;color:#667085;">' . esc_html( $type ) . '</div>'
				. '<div style="font-weight:600;"><a href="' . esc_url( $alert['url'] ) . '" style="color:#1d2939;">' . esc_html( $alert['title'] ) . '</a></div>'
				. ( '' !== $alert['message'] ? '<div style="color:#475467;">' . esc_html( $alert['message'] ) . '</div>' : '' )
				. '</td></tr>';
		}
		if ( $more > 0 ) {
			/* translators: %d: number of alerts not listed */
			$more_text = sprintf( _n( '…and %d more alert. Open the dashboard to see everything.', '…and %d more alerts. Open the dashboard to see everything.', $more, 'helix' ), $more );
			$text     .= $more_text . "\n\n";
			$rows     .= '<tr><td colspan="2" style="padding:10px 12px;color:#475467;">' . esc_html( $more_text ) . '</td></tr>';
		}
		$footer = sprintf(
			/* translators: %d: hours */
			__( 'Each alert is sent at most once every %d hours. Monitoring relies on WP-Cron and is not real time. Change alert settings in Helix → Settings.', 'helix' ),
			(int) Settings::get( 'alert_throttle_hours' )
		);
		$text .= __( 'Dashboard:', 'helix' ) . ' ' . $dash . "\n\n" . $footer . "\n";

		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>' . esc_html( $subject ) . '</title></head>'
			. '<body style="margin:0;padding:24px;background:#f2f4f7;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.5;color:#1d2939;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;">'
			. '<tr><td style="padding:20px 24px;background:#1e1b4b;color:#ffffff;"><div style="font-size:12px;opacity:.8;">' . esc_html( $site ) . '</div><div style="font-size:18px;font-weight:700;">' . esc_html__( 'Helix alerts', 'helix' ) . '</div></td></tr>'
			. '<tr><td style="padding:16px 24px;">' . esc_html( $intro ) . '</td></tr>'
			. '<tr><td style="padding:0 12px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">' . $rows . '</table></td></tr>'
			. '<tr><td style="padding:16px 24px;"><a href="' . esc_url( $dash ) . '" style="display:inline-block;padding:10px 16px;background:#4338ca;color:#ffffff;border-radius:8px;text-decoration:none;font-weight:600;">' . esc_html__( 'Open the Helix dashboard', 'helix' ) . '</a></td></tr>'
			. '<tr><td style="padding:0 24px 20px;font-size:12px;color:#667085;">' . esc_html( $footer ) . '</td></tr>'
			. '</table></body></html>';

		return array(
			'subject' => $subject,
			'text'    => $text,
			'html'    => $html,
		);
	}

	/**
	 * Severity labels.
	 *
	 * @return array
	 */
	private static function severity_labels() {
		return array(
			'critical' => __( 'Critical', 'helix' ),
			'high'     => __( 'High', 'helix' ),
			'medium'   => __( 'Medium', 'helix' ),
			'low'      => __( 'Low', 'helix' ),
			'info'     => __( 'Info', 'helix' ),
		);
	}

	/**
	 * Alert type labels.
	 *
	 * @return array
	 */
	public static function type_labels() {
		return array(
			'new_issue'       => __( 'New issue', 'helix' ),
			'severity_raised' => __( 'Severity increased', 'helix' ),
			'reopened'        => __( 'Issue reopened', 'helix' ),
			'health_worsened' => __( 'Health worsened', 'helix' ),
			'php_error'       => __( 'Critical PHP error', 'helix' ),
			'update'          => __( 'Important update', 'helix' ),
			'disk_space'      => __( 'Disk space', 'helix' ),
			'db_growth'       => __( 'Database growth', 'helix' ),
		);
	}

	/**
	 * Paginated notification history.
	 *
	 * @param array $args { page, per_page, status, type }.
	 * @return array { items, total }
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$table    = self::table();
		$issues   = IssueRepository::table();
		$page     = max( 1, (int) ( isset( $args['page'] ) ? $args['page'] : 1 ) );
		$per_page = max( 1, min( 100, (int) ( isset( $args['per_page'] ) ? $args['per_page'] : 20 ) ) );
		$where    = array( '1=1' );
		$params   = array();
		if ( ! empty( $args['status'] ) && in_array( $args['status'], array( 'sent', 'failed', 'throttled' ), true ) ) {
			$where[]  = 'n.status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['type'] ) ) {
			$where[]  = 'n.type = %s';
			$params[] = sanitize_key( $args['type'] );
		}
		$where_sql = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} n WHERE {$where_sql}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total    = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );
		$list_sql = "SELECT n.*, i.number AS issue_number FROM {$table} n LEFT JOIN {$issues} i ON i.id = n.issue_id WHERE {$where_sql} ORDER BY n.id DESC LIMIT %d OFFSET %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );
		$types = self::type_labels();
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = array(
				'id'           => (int) $row['id'],
				'fingerprint'  => (string) $row['fingerprint'],
				'issue_id'     => null === $row['issue_id'] ? null : (int) $row['issue_id'],
				'issue_number' => null === $row['issue_number'] ? null : (string) $row['issue_number'],
				'type'         => (string) $row['type'],
				'type_label'   => isset( $types[ $row['type'] ] ) ? $types[ $row['type'] ] : (string) $row['type'],
				'channel'      => (string) $row['channel'],
				'recipient'    => (string) $row['recipient'],
				'subject'      => (string) $row['subject'],
				'status'       => (string) $row['status'],
				'created_at'   => Monitor::iso( $row['created_at'] ),
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}
}
