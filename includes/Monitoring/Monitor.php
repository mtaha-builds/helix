<?php
/**
 * Monitoring bootstrap: cron callbacks, settings reaction, alert evaluation.
 *
 * @package Helix
 */

namespace Helix\Monitoring;

use Helix\Core\Schema;
use Helix\Core\Settings;
use Helix\Diagnostics\ModuleRegistry;
use Helix\Diagnostics\ScanManager;
use Helix\Diagnostics\SnapshotData;
use Helix\Helpers\Json;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Optional scheduled monitoring (off by default).
 */
final class Monitor {

	/**
	 * Monitoring state option (last runs, DB size history, error cursor).
	 */
	const STATE_OPTION = 'helix_monitor_state';

	/**
	 * Event type used for monitoring log entries in hlx_events.
	 */
	const EVENT_TYPE = 'monitor';

	/**
	 * Modules of the daily light scan.
	 *
	 * @var string[]
	 */
	const DAILY_MODULES = array( 'core', 'server', 'errors', 'security', 'cron', 'plugins' );

	/**
	 * Maximum retries when another scan blocks a scheduled one.
	 */
	const MAX_RETRIES = 3;

	/**
	 * Time limit (seconds) for one cron request; unfinished scans continue via
	 * ScanManager::CRON_HOOK.
	 */
	const TIME_LIMIT = 20.0;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'cron_schedules', array( Scheduler::class, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
		add_action( Scheduler::DAILY_HOOK, array( __CLASS__, 'run_daily' ) );
		add_action( Scheduler::WEEKLY_HOOK, array( __CLASS__, 'run_weekly' ) );
		add_action( Scheduler::RETENTION_HOOK, array( Retention::class, 'cron' ) );
		add_action( 'add_option_' . Settings::OPTION, array( __CLASS__, 'on_settings_changed' ), 10, 0 );
		add_action( 'update_option_' . Settings::OPTION, array( __CLASS__, 'on_settings_changed' ), 10, 0 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_sync' ), 20 );
		add_action( 'helix_scan_completed', array( __CLASS__, 'on_scan_completed' ), 20, 2 );
	}

	/**
	 * Settings saved: (un)schedule to match.
	 *
	 * @return void
	 */
	public static function on_settings_changed() {
		Settings::flush();
		Scheduler::sync();
	}

	/**
	 * Admin requests: repair missing / stale schedules (cheap, writes only on change).
	 *
	 * @return void
	 */
	public static function maybe_sync() {
		if ( wp_doing_ajax() || ! get_option( Schema::VERSION_OPTION ) ) {
			return;
		}
		Scheduler::sync();
	}

	/**
	 * Daily light scan cron callback.
	 *
	 * @param int $attempt Retry attempt (0 for the recurring event).
	 * @return array|\WP_Error|null
	 */
	public static function run_daily( $attempt = 0 ) {
		if ( ! Scheduler::daily_wanted() ) {
			Scheduler::sync();
			return null;
		}
		/**
		 * Modules of the scheduled daily light scan.
		 *
		 * @param string[] $modules Module slugs.
		 */
		$modules = (array) apply_filters( 'helix_daily_modules', self::DAILY_MODULES );
		$modules = array_values( array_intersect( ModuleRegistry::slugs(), array_map( 'sanitize_key', $modules ) ) );
		return self::run_scheduled( 'daily', $modules, 'custom', Scheduler::DAILY_HOOK, (int) $attempt );
	}

	/**
	 * Weekly full scan cron callback.
	 *
	 * @param int $attempt Retry attempt.
	 * @return array|\WP_Error|null
	 */
	public static function run_weekly( $attempt = 0 ) {
		if ( ! Scheduler::weekly_wanted() ) {
			Scheduler::sync();
			return null;
		}
		return self::run_scheduled( 'weekly', array( 'all' ), 'full', Scheduler::WEEKLY_HOOK, (int) $attempt );
	}

	/**
	 * Start a scheduled scan and run it as far as the time limit allows.
	 *
	 * @param string $which   daily|weekly.
	 * @param array  $modules Modules.
	 * @param string $type    Snapshot type.
	 * @param string $hook    Cron hook (for retries).
	 * @param int    $attempt Attempt.
	 * @return array|\WP_Error
	 */
	private static function run_scheduled( $which, array $modules, $type, $hook, $attempt ) {
		if ( ! Schema::tables_exist() ) {
			return new \WP_Error( 'helix_no_tables', 'Helix tables are missing.' );
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		$now      = gmdate( 'Y-m-d H:i:s' );
		$progress = empty( $modules ) ? new \WP_Error( 'helix_no_modules', __( 'No valid diagnostic modules were selected.', 'helix' ) ) : ScanManager::run_to_completion( $modules, $type, 'scheduled', self::TIME_LIMIT );
		$labels   = self::run_labels();

		if ( is_wp_error( $progress ) ) {
			$retry = false;
			if ( 'helix_scan_running' === $progress->get_error_code() && $attempt < self::MAX_RETRIES ) {
				$retry = Scheduler::schedule_retry( $hook, $attempt + 1, 15 * MINUTE_IN_SECONDS );
			}
			self::set_run(
				$which,
				array(
					'at'          => $now,
					'status'      => $retry ? 'deferred' : 'failed',
					'scan_id'     => 0,
					'snapshot_id' => 0,
					'attempt'     => $attempt,
					'error'       => $progress->get_error_message(),
				)
			);
			self::log_event(
				$retry ? 'low' : 'medium',
				/* translators: 1: scan label (daily light scan / weekly full scan), 2: reason */
				sprintf( $retry ? __( 'The %1$s was postponed by 15 minutes: %2$s', 'helix' ) : __( 'The %1$s could not start: %2$s', 'helix' ), $labels[ $which ], $progress->get_error_message() ),
				array(
					'event'   => $retry ? 'scan_deferred' : 'scan_failed',
					'run'     => $which,
					'attempt' => $attempt,
				)
			);
			return $progress;
		}

		$finished = ! empty( $progress['finished'] );
		$current  = self::get_run( $which );
		// on_scan_completed() may already have recorded the completion during this request.
		$completed_here = $finished && (int) ( isset( $current['scan_id'] ) ? $current['scan_id'] : 0 ) === (int) $progress['scan_id'];
		self::set_run(
			$which,
			array(
				'at'          => $now,
				'status'      => $finished ? ( isset( $progress['status'] ) ? (string) $progress['status'] : 'complete' ) : 'running',
				'scan_id'     => (int) $progress['scan_id'],
				'snapshot_id' => (int) $progress['snapshot_id'],
				'attempt'     => $attempt,
				'error'       => '',
			)
		);
		if ( ! $completed_here ) {
			self::log_event(
				'info',
				/* translators: %s: scan label */
				sprintf( $finished ? __( 'The %s finished.', 'helix' ) : __( 'The %s started and continues in the background.', 'helix' ), $labels[ $which ] ),
				array(
					'event'       => $finished ? 'scan_complete' : 'scan_started',
					'run'         => $which,
					'scan_id'     => (int) $progress['scan_id'],
					'snapshot_id' => (int) $progress['snapshot_id'],
				)
			);
		}
		return $progress;
	}

	/**
	 * Translated run labels.
	 *
	 * @return array
	 */
	private static function run_labels() {
		return array(
			'daily'  => __( 'daily light scan', 'helix' ),
			'weekly' => __( 'weekly full scan', 'helix' ),
		);
	}

	/**
	 * A scan finished: record scheduled completions, evaluate alerts when monitoring is on.
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @param int $scan_id     Scan id.
	 * @return array|null Alert result.
	 */
	public static function on_scan_completed( $snapshot_id, $scan_id = 0 ) {
		$snapshot_id = (int) $snapshot_id;
		$scan_id     = (int) $scan_id;
		$state       = self::state();
		foreach ( array( 'daily', 'weekly' ) as $which ) {
			if ( ! empty( $state['runs'][ $which ]['scan_id'] ) && (int) $state['runs'][ $which ]['scan_id'] === $scan_id && 'complete' !== $state['runs'][ $which ]['status'] ) {
				$run             = $state['runs'][ $which ];
				$run['status']   = 'complete';
				$run['ended_at'] = gmdate( 'Y-m-d H:i:s' );
				self::set_run( $which, $run );
				$labels = self::run_labels();
				self::log_event(
					'info',
					/* translators: %s: scan label */
					sprintf( __( 'The %s finished.', 'helix' ), $labels[ $which ] ),
					array(
						'event'       => 'scan_complete',
						'run'         => $which,
						'scan_id'     => $scan_id,
						'snapshot_id' => $snapshot_id,
					)
				);
			}
		}

		Settings::flush();
		if ( ! Settings::get( 'monitoring_enabled' ) ) {
			// Still keep the DB size history so growth can be compared once alerts are enabled.
			NotificationManager::record_db_size( $snapshot_id );
			return null;
		}
		try {
			return NotificationManager::evaluate( $snapshot_id, array( 'scan_id' => $scan_id ) );
		} catch ( \Throwable $e ) {
			self::log_event( 'medium', __( 'Alert evaluation failed.', 'helix' ), array( 'event' => 'alert_error' ) );
			return null;
		}
	}

	/**
	 * Monitoring state.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array_merge(
			array(
				'runs'           => array(),
				'db_sizes'       => array(),
				'last_alert_run' => null,
				'errors_checked' => null,
			),
			$state
		);
	}

	/**
	 * Merge values into the state.
	 *
	 * @param array $values Values.
	 * @return void
	 */
	public static function update_state( array $values ) {
		$state = array_merge( self::state(), $values );
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Last run record.
	 *
	 * @param string $which daily|weekly|retention|alerts.
	 * @return array|null
	 */
	public static function get_run( $which ) {
		$state = self::state();
		return isset( $state['runs'][ $which ] ) && is_array( $state['runs'][ $which ] ) ? $state['runs'][ $which ] : null;
	}

	/**
	 * Save a last-run record.
	 *
	 * @param string $which Key.
	 * @param array  $run   Data (JSON-safe).
	 * @return void
	 */
	public static function set_run( $which, array $run ) {
		$state                          = self::state();
		$runs                           = is_array( $state['runs'] ) ? $state['runs'] : array();
		$runs[ sanitize_key( $which ) ] = $run;
		self::update_state( array( 'runs' => $runs ) );
	}

	/**
	 * Write a monitoring log entry to hlx_events (type 'monitor').
	 *
	 * @param string $severity Severity.
	 * @param string $message  Message.
	 * @param array  $context  Context.
	 * @return int Insert id (0 on failure).
	 */
	public static function log_event( $severity, $message, array $context = array() ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$ok  = $wpdb->insert(
			Schema::table( 'events' ),
			array(
				'type'        => self::EVENT_TYPE,
				'severity'    => in_array( $severity, array( 'critical', 'high', 'medium', 'low', 'info' ), true ) ? $severity : 'info',
				'fingerprint' => sha1( 'monitor|' . wp_generate_uuid4() ),
				'message'     => Redactor::redact_string( wp_strip_all_tags( (string) $message ) ),
				'context'     => Json::encode( Redactor::redact( $context ) ),
				'count'       => 1,
				'first_at'    => $now,
				'last_at'     => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Last scheduled runs with live scan-log status.
	 *
	 * @return array { daily, weekly, retention, alerts }
	 */
	public static function last_runs() {
		$state = self::state();
		$runs  = is_array( $state['runs'] ) ? $state['runs'] : array();
		$out   = array();
		foreach ( array( 'daily', 'weekly' ) as $which ) {
			$run = isset( $runs[ $which ] ) && is_array( $runs[ $which ] ) ? $runs[ $which ] : null;
			if ( ! $run ) {
				$out[ $which ] = null;
				continue;
			}
			$item = array(
				'at'              => self::iso( isset( $run['at'] ) ? $run['at'] : '' ),
				'status'          => isset( $run['status'] ) ? (string) $run['status'] : 'unknown',
				'scan_id'         => (int) ( isset( $run['scan_id'] ) ? $run['scan_id'] : 0 ),
				'snapshot_id'     => (int) ( isset( $run['snapshot_id'] ) ? $run['snapshot_id'] : 0 ),
				'snapshot_number' => null,
				'ended_at'        => self::iso( isset( $run['ended_at'] ) ? $run['ended_at'] : '' ),
				'error'           => isset( $run['error'] ) ? (string) $run['error'] : '',
			);
			if ( $item['scan_id'] ) {
				$log = ScanManager::get_log( $item['scan_id'] );
				if ( $log ) {
					$item['status']   = (string) $log['status'];
					$item['ended_at'] = self::iso( isset( $log['ended_at'] ) ? $log['ended_at'] : '' );
				}
			}
			if ( $item['snapshot_id'] ) {
				$snap = SnapshotData::get( $item['snapshot_id'], false );
				if ( $snap ) {
					$item['snapshot_number'] = $snap['number'];
				}
			}
			$out[ $which ] = $item;
		}
		foreach ( array( 'retention', 'alerts' ) as $which ) {
			$run = isset( $runs[ $which ] ) && is_array( $runs[ $which ] ) ? $runs[ $which ] : null;
			if ( $run && isset( $run['at'] ) ) {
				$run['at'] = self::iso( $run['at'] );
			}
			$out[ $which ] = $run;
		}
		return $out;
	}

	/**
	 * UTC DATETIME → ISO 8601.
	 *
	 * @param string $dt Datetime.
	 * @return string|null
	 */
	public static function iso( $dt ) {
		if ( empty( $dt ) || '0000-00-00 00:00:00' === $dt ) {
			return null;
		}
		$ts = strtotime( $dt . ' UTC' );
		return false === $ts ? null : gmdate( 'c', $ts );
	}
}
