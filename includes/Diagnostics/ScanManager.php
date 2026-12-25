<?php
/**
 * Resumable scan runner.
 *
 * All methods are static (they may also be called on an instance).
 *
 * @package Helix
 */

namespace Helix\Diagnostics;

use Helix\Core\Schema;
use Helix\Helpers\Environment;
use Helix\Helpers\Json;
use Helix\Issues\IssueManager;
use Helix\Issues\IssueRepository;
use Helix\Issues\Numbering;
use Helix\Issues\SeverityManager;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Runs queued checks in time-boxed steps, persisting after each check.
 */
final class ScanManager {

	/**
	 * Minutes without activity after which a running scan is failed.
	 */
	const STALE_MINUTES = 30;

	/**
	 * Maximum again() passes per check.
	 */
	const MAX_PASSES = 500;

	/**
	 * Recent results kept in progress.
	 */
	const RECENT = 8;

	/**
	 * Cron hook used to continue unfinished background scans.
	 */
	const CRON_HOOK = 'helix_continue_scan';

	/**
	 * Snapshot types.
	 *
	 * @var string[]
	 */
	const TYPES = array( 'full', 'core', 'security', 'performance', 'database', 'errors', 'custom' );

	/**
	 * Scan log table.
	 *
	 * @return string
	 */
	public static function log_table() {
		return Schema::table( 'scan_logs' );
	}

	/**
	 * Get a scan log row (state decoded).
	 *
	 * @param int $scan_id Scan id.
	 * @return array|null
	 */
	public static function get_log( $scan_id ) {
		global $wpdb;
		$table = self::log_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $scan_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row['state']  = Json::decode_array( $row['state'] );
		$row['errors'] = Json::decode_array( $row['errors'] );
		foreach ( array( 'id', 'snapshot_id', 'checks_total', 'checks_done', 'checks_failed', 'checks_skipped', 'duration_ms' ) as $col ) {
			$row[ $col ] = (int) $row[ $col ];
		}
		return $row;
	}

	/**
	 * The running scan (after failing stale ones), or null.
	 *
	 * @return array|null Log row.
	 */
	public static function running() {
		global $wpdb;
		self::fail_stale();
		$table = self::log_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = (int) $wpdb->get_var( "SELECT id FROM {$table} WHERE status = 'running' ORDER BY id DESC LIMIT 1" );
		return $id ? self::get_log( $id ) : null;
	}

	/**
	 * Mark scans without activity for STALE_MINUTES as failed.
	 *
	 * @return int Number failed.
	 */
	public static function fail_stale() {
		global $wpdb;
		$table  = self::log_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::STALE_MINUTES * MINUTE_IN_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, snapshot_id, errors FROM {$table} WHERE status = 'running' AND last_activity < %s", $cutoff ), ARRAY_A );
		$now  = gmdate( 'Y-m-d H:i:s' );
		foreach ( (array) $rows as $row ) {
			$errors   = Json::decode_array( $row['errors'] );
			$errors[] = array(
				'at'      => $now,
				'message' => __( 'The scan stopped responding and was marked as failed.', 'helix' ),
			);
			$wpdb->update(
				$table,
				array(
					'status'   => 'failed',
					'ended_at' => $now,
					'errors'   => Json::encode( $errors ),
				),
				array(
					'id'     => (int) $row['id'],
					'status' => 'running',
				)
			);
			$wpdb->update(
				SnapshotData::table(),
				array(
					'status'       => 'failed',
					'completed_at' => $now,
				),
				array(
					'id'     => (int) $row['snapshot_id'],
					'status' => 'running',
				)
			);
		}
		return count( (array) $rows );
	}

	/**
	 * Start a scan.
	 *
	 * @param array  $modules Module slugs, or [ 'all' ].
	 * @param string $type    Snapshot type.
	 * @param string $trigger Trigger source (manual, scheduled, …).
	 * @return array|\WP_Error [ scan_id, snapshot_id, total ]
	 */
	public static function start( array $modules, $type = 'full', $trigger = 'manual' ) {
		global $wpdb;

		$running = self::running();
		if ( $running ) {
			return new \WP_Error(
				'helix_scan_running',
				__( 'Another scan is already running. Wait for it to finish or cancel it.', 'helix' ),
				array(
					'status'  => 409,
					'scan_id' => (int) $running['id'],
				)
			);
		}

		$available = ModuleRegistry::slugs();
		$all       = empty( $modules ) || in_array( 'all', $modules, true );
		$requested = $all ? $available : array_map( 'sanitize_key', $modules );
		$selected  = array_values( array_intersect( $available, $requested ) );
		if ( empty( $selected ) ) {
			return new \WP_Error( 'helix_no_modules', __( 'No valid diagnostic modules were selected.', 'helix' ), array( 'status' => 400 ) );
		}

		$type = sanitize_key( (string) $type );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			$type = ( count( $selected ) === count( $available ) ) ? 'full' : 'custom';
		}
		$trigger = substr( sanitize_key( (string) $trigger ), 0, 20 );
		$trigger = '' === $trigger ? 'manual' : $trigger;

		$queue      = array();
		$per_module = array();
		foreach ( $selected as $slug ) {
			$checks              = ModuleRegistry::checks( $slug );
			$per_module[ $slug ] = array(
				'total'   => count( $checks ),
				'done'    => 0,
				'failed'  => 0,
				'skipped' => 0,
			);
			foreach ( array_keys( $checks ) as $check ) {
				$queue[] = array( $slug, (string) $check );
			}
		}

		global $wp_version;
		$now     = gmdate( 'Y-m-d H:i:s' );
		$created = $wpdb->insert(
			SnapshotData::table(),
			array(
				'type'           => $type,
				'status'         => 'running',
				'trigger_source' => $trigger,
				'created_by'     => get_current_user_id(),
				'created_at'     => $now,
				'modules'        => Json::encode( $selected ),
				'summary'        => '{}',
				'environment'    => Json::encode( Redactor::redact( self::environment() ) ),
				'results'        => '[]',
				'wp_version'     => substr( (string) $wp_version, 0, 20 ),
				'php_version'    => substr( PHP_VERSION, 0, 20 ),
				'plugin_version' => HELIX_VERSION,
			)
		);
		if ( ! $created ) {
			return new \WP_Error( 'helix_db_error', __( 'Could not create the snapshot record. Are the Helix tables installed?', 'helix' ), array( 'status' => 500 ) );
		}
		$snapshot_id = (int) $wpdb->insert_id;

		$state = array(
			'modules'    => $selected,
			'queue'      => $queue,
			'pos'        => 0,
			'ctx'        => array(),
			'cursors'    => array(),
			'partial'    => array(),
			'passes'     => array(),
			'per_module' => $per_module,
			'recent'     => array(),
			'current'    => null,
			'sync'       => null,
		);
		$wpdb->insert(
			self::log_table(),
			array(
				'snapshot_id'    => $snapshot_id,
				'scan_type'      => $type,
				'trigger_source' => $trigger,
				'started_at'     => $now,
				'last_activity'  => $now,
				'status'         => 'running',
				'checks_total'   => count( $queue ),
				'errors'         => '[]',
				'state'          => Json::encode( $state ),
			)
		);
		$scan_id = (int) $wpdb->insert_id;
		if ( ! $scan_id ) {
			$wpdb->delete( SnapshotData::table(), array( 'id' => $snapshot_id ) );
			return new \WP_Error( 'helix_db_error', __( 'Could not create the scan log record.', 'helix' ), array( 'status' => 500 ) );
		}

		/**
		 * Fires when a scan starts.
		 *
		 * @param int   $scan_id     Scan id.
		 * @param int   $snapshot_id Snapshot id.
		 * @param array $modules     Module slugs.
		 */
		do_action( 'helix_scan_started', $scan_id, $snapshot_id, $selected );

		return array(
			'scan_id'     => $scan_id,
			'snapshot_id' => $snapshot_id,
			'total'       => count( $queue ),
		);
	}

	/**
	 * Environment captured with the snapshot (redacted by the caller).
	 *
	 * @return array
	 */
	public static function environment() {
		global $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active  = (array) get_option( 'active_plugins', array() );
		$network = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
		$plugins = array();
		foreach ( (array) get_plugins() as $file => $data ) {
			$plugins[] = array(
				'slug'    => (string) $file,
				'name'    => isset( $data['Name'] ) ? wp_strip_all_tags( $data['Name'] ) : $file,
				'version' => isset( $data['Version'] ) ? (string) $data['Version'] : '',
				'active'  => in_array( $file, $active, true ) || in_array( $file, $network, true ),
			);
		}
		$themes     = array();
		$stylesheet = get_stylesheet();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$themes[] = array(
				'slug'    => (string) $slug,
				'name'    => wp_strip_all_tags( (string) $theme->get( 'Name' ) ),
				'version' => (string) $theme->get( 'Version' ),
				'active'  => $stylesheet === $slug || get_template() === $slug,
			);
		}
		return array_merge(
			Environment::site_info(),
			array(
				'php_sapi'            => PHP_SAPI,
				'memory_limit'        => (string) ini_get( 'memory_limit' ),
				'max_execution_time'  => (string) ini_get( 'max_execution_time' ),
				'upload_max_filesize' => (string) ini_get( 'upload_max_filesize' ),
				'post_max_size'       => (string) ini_get( 'post_max_size' ),
				'wp_memory_limit'     => defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : '',
				'db_server'           => method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : (string) $wpdb->db_version(),
				'db_charset'          => (string) $wpdb->charset,
				'locale'              => get_locale(),
				'https'               => 0 === strpos( home_url(), 'https://' ),
				'permalink_structure' => (string) get_option( 'permalink_structure' ),
				'object_cache'        => (bool) wp_using_ext_object_cache(),
				'wp_debug'            => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'plugins'             => $plugins,
				'themes'              => $themes,
			)
		);
	}

	/**
	 * Acquire the per-scan lock.
	 *
	 * @param int $scan_id Scan id.
	 * @return bool
	 */
	private static function lock( $scan_id ) {
		global $wpdb;
		$name = self::lock_name( $scan_id );
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
		if ( '1' === (string) $got ) {
			return true;
		}
		if ( '0' === (string) $got ) {
			return false;
		}
		// GET_LOCK unavailable: fall back to a transient lock.
		$key = 'helix_scan_lock_' . (int) $scan_id;
		if ( get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, time(), 120 );
		return true;
	}

	/**
	 * Release the per-scan lock.
	 *
	 * @param int $scan_id Scan id.
	 * @return void
	 */
	private static function unlock( $scan_id ) {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $scan_id ) ) );
		delete_transient( 'helix_scan_lock_' . (int) $scan_id );
	}

	/**
	 * Server-wide unique lock name (≤ 64 chars).
	 *
	 * @param int $scan_id Scan id.
	 * @return string
	 */
	private static function lock_name( $scan_id ) {
		global $wpdb;
		return 'hlx_' . substr( md5( DB_NAME . '|' . $wpdb->prefix ), 0, 12 ) . '_' . (int) $scan_id;
	}

	/**
	 * Run queued checks until the budget is used (at least one check).
	 *
	 * @param int   $scan_id Scan id.
	 * @param float $budget  Seconds.
	 * @return array|\WP_Error ScanProgress.
	 */
	public static function step( $scan_id, $budget = 3.0 ) {
		$scan_id = (int) $scan_id;
		self::fail_stale();
		$log = self::get_log( $scan_id );
		if ( ! $log ) {
			return new \WP_Error( 'helix_scan_not_found', __( 'Scan not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( 'running' !== $log['status'] ) {
			return self::progress( $log );
		}
		if ( ! self::lock( $scan_id ) ) {
			$progress           = self::progress( $log );
			$progress['locked'] = true;
			return $progress;
		}

		$step_start = microtime( true );
		$budget     = max( 0.5, (float) $budget );
		$max_exec   = (int) ini_get( 'max_execution_time' );
		if ( $max_exec > 0 ) {
			$request_start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : $step_start;
			$remaining     = $max_exec - ( $step_start - $request_start ) - 5;
			$budget        = min( $budget, max( 0.5, $remaining ) );
		}
		$deadline = $step_start + $budget;

		try {
			$state    = $log['state'];
			$snapshot = SnapshotData::get( $log['snapshot_id'], true );
			$results  = $snapshot && is_array( $snapshot['results'] ) ? $snapshot['results'] : array();
			$counts   = array(
				'done'    => $log['checks_done'],
				'failed'  => $log['checks_failed'],
				'skipped' => $log['checks_skipped'],
				'errors'  => $log['errors'],
				'ms'      => $log['duration_ms'],
			);
			$queue    = isset( $state['queue'] ) && is_array( $state['queue'] ) ? $state['queue'] : array();
			$ran_any  = false;

			while ( true ) {
				$pos = isset( $state['pos'] ) ? (int) $state['pos'] : 0;
				if ( $pos >= count( $queue ) ) {
					self::finalize( $log, $state, $results, $counts );
					break;
				}
				if ( $ran_any && microtime( true ) >= $deadline ) {
					break;
				}
				$check_start = microtime( true );
				self::run_one( $log, $state, $results, $counts, $deadline );
				$counts['ms'] += (int) round( ( microtime( true ) - $check_start ) * 1000 );
				self::persist( $log, $state, $results, $counts );
				$ran_any = true;
			}
		} finally {
			self::unlock( $scan_id );
		}

		return self::progress( self::get_log( $scan_id ) );
	}

	/**
	 * Run the check at the queue position.
	 *
	 * @param array $log      Log row.
	 * @param array $state    State (by ref).
	 * @param array $results  Results (by ref).
	 * @param array $counts   Counters (by ref).
	 * @param float $deadline Step deadline.
	 * @return void
	 */
	private static function run_one( array $log, array &$state, array &$results, array &$counts, $deadline ) {
		$pos    = (int) $state['pos'];
		$item   = $state['queue'][ $pos ];
		$slug   = (string) $item[0];
		$check  = (string) $item[1];
		$key    = $slug . ':' . $check;
		$module = ModuleRegistry::get( $slug );
		$checks = ModuleRegistry::checks( $slug );
		$title  = isset( $checks[ $check ] ) ? (string) $checks[ $check ] : $check;

		$state['current'] = array(
			'module' => $slug,
			'check'  => $check,
			'title'  => $title,
		);

		$ctx = new ScanContext(
			(int) $log['id'],
			(int) $log['snapshot_id'],
			isset( $state['modules'] ) ? (array) $state['modules'] : array(),
			isset( $state['ctx'] ) && is_array( $state['ctx'] ) ? $state['ctx'] : array(),
			isset( $state['cursors'] ) && is_array( $state['cursors'] ) ? $state['cursors'] : array(),
			(float) $deadline
		);

		$t0    = microtime( true );
		$level = ob_get_level();
		ob_start();
		try {
			if ( ! $module ) {
				$result = CheckResult::make( $slug, $check, $title )
					->status( 'error' )
					->message( __( 'This diagnostic module is not available.', 'helix' ) );
			} else {
				$result = $module->run( $check, $ctx );
				if ( ! $result instanceof CheckResult ) {
					$result = CheckResult::make( $slug, $check, $title )
						->status( 'error' )
						->message( __( 'The check returned an invalid result.', 'helix' ) );
				}
			}
		} catch ( \Throwable $e ) {
			$message = Redactor::redact_string( $e->getMessage() );
			$result  = CheckResult::make( $slug, $check, $title )
				->status( 'error' )
				/* translators: %s: error message */
				->message( sprintf( __( 'The check failed with an unexpected error: %s', 'helix' ), $message ) )
				->data(
					array(
						'exception' => get_class( $e ),
						'file'      => Environment::relative_path( $e->getFile() ),
						'line'      => $e->getLine(),
					)
				)
				->limitation( __( 'This check could not complete, so its findings are unknown.', 'helix' ) );
			$counts['errors'][] = array(
				'at'      => gmdate( 'Y-m-d H:i:s' ),
				'module'  => $slug,
				'check'   => $check,
				'message' => $message,
			);
		}
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		$ms = ( microtime( true ) - $t0 ) * 1000;

		$state['ctx']     = $ctx->export_state();
		$state['cursors'] = $ctx->export_cursors();
		$passes           = isset( $state['passes'][ $key ] ) ? (int) $state['passes'][ $key ] : 0;
		$array            = $result->duration( $ms )->to_array();
		$wants_again      = 'error' !== $array['status'] && $ctx->wants_again( $check );

		if ( $wants_again && $passes < self::MAX_PASSES ) {
			$partial                  = isset( $state['partial'][ $key ] ) ? $state['partial'][ $key ] : array(
				'findings' => array(),
				'ms'       => 0,
			);
			$partial['findings']      = array_merge( $partial['findings'], Redactor::redact( $array['findings'] ) );
			$partial['ms']           += $ms;
			$state['partial'][ $key ] = $partial;
			$state['passes'][ $key ]  = $passes + 1;
			return;
		}

		if ( isset( $state['partial'][ $key ] ) ) {
			$array['findings']    = array_merge( $state['partial'][ $key ]['findings'], $array['findings'] );
			$array['duration_ms'] = round( $array['duration_ms'] + (float) $state['partial'][ $key ]['ms'], 1 );
			unset( $state['partial'][ $key ] );
		}
		if ( $wants_again ) {
			/* translators: %d: number of passes */
			$note                = sprintf( __( 'Stopped after %d batches; results are partial.', 'helix' ), self::MAX_PASSES );
			$array['limitation'] = trim( $array['limitation'] . ' ' . $note );
		}
		unset( $state['passes'][ $key ] );
		$array = Redactor::redact( $array );

		// Replace a previous entry for the same check (resumed step), else append.
		$replaced = false;
		foreach ( $results as $i => $existing ) {
			if ( isset( $existing['module'], $existing['check'] ) && $existing['module'] === $slug && $existing['check'] === $check ) {
				$results[ $i ] = $array;
				$replaced      = true;
				break;
			}
		}
		if ( ! $replaced ) {
			$results[] = $array;
		}

		$status = $array['status'];
		++$counts['done'];
		if ( ! isset( $state['per_module'][ $slug ] ) ) {
			$state['per_module'][ $slug ] = array(
				'total'   => count( $checks ),
				'done'    => 0,
				'failed'  => 0,
				'skipped' => 0,
			);
		}
		++$state['per_module'][ $slug ]['done'];
		if ( in_array( $status, array( 'fail', 'error' ), true ) ) {
			++$counts['failed'];
			++$state['per_module'][ $slug ]['failed'];
		} elseif ( in_array( $status, array( 'skip', 'na' ), true ) ) {
			++$counts['skipped'];
			++$state['per_module'][ $slug ]['skipped'];
		}

		$recent = isset( $state['recent'] ) && is_array( $state['recent'] ) ? $state['recent'] : array();
		array_unshift(
			$recent,
			array(
				'module'  => $slug,
				'check'   => $check,
				'title'   => $array['title'],
				'status'  => $status,
				'message' => $array['message'],
			)
		);
		$state['recent'] = array_slice( $recent, 0, self::RECENT );
		$state['pos']    = $pos + 1;
	}

	/**
	 * Persist state, counters and results.
	 *
	 * @param array $log     Log row.
	 * @param array $state   State.
	 * @param array $results Results.
	 * @param array $counts  Counters.
	 * @return void
	 */
	private static function persist( array $log, array $state, array $results, array $counts ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update(
			self::log_table(),
			array(
				'state'          => Json::encode( $state ),
				'checks_done'    => (int) $counts['done'],
				'checks_failed'  => (int) $counts['failed'],
				'checks_skipped' => (int) $counts['skipped'],
				'errors'         => Json::encode( array_slice( (array) $counts['errors'], -50 ) ),
				'duration_ms'    => (int) $counts['ms'],
				'last_activity'  => $now,
			),
			array( 'id' => (int) $log['id'] )
		);
		$wpdb->update(
			SnapshotData::table(),
			array( 'results' => Json::encode( array_values( $results ) ) ),
			array( 'id' => (int) $log['snapshot_id'] )
		);
	}

	/**
	 * Complete the scan: sync issues, compute summary and score, number the snapshot.
	 *
	 * @param array $log     Log row.
	 * @param array $state   State (by ref).
	 * @param array $results Results.
	 * @param array $counts  Counters.
	 * @return void
	 */
	private static function finalize( array $log, array &$state, array $results, array $counts ) {
		global $wpdb;
		$snapshot_id = (int) $log['snapshot_id'];
		$findings    = array();
		$ran_checks  = array();
		$checks      = SnapshotData::empty_checks();
		$per_module  = array();

		foreach ( $results as $result ) {
			if ( ! is_array( $result ) ) {
				continue;
			}
			$module = (string) $result['module'];
			$status = isset( $result['status'] ) ? (string) $result['status'] : 'info';
			if ( ! isset( $per_module[ $module ] ) ) {
				$per_module[ $module ] = SnapshotData::empty_checks();
			}
			++$checks['total'];
			++$per_module[ $module ]['total'];
			if ( isset( $checks[ $status ] ) ) {
				++$checks[ $status ];
				++$per_module[ $module ][ $status ];
			}
			if ( 'error' !== $status ) {
				$ran_checks[ $module ][] = (string) $result['check'];
			}
			foreach ( (array) ( isset( $result['findings'] ) ? $result['findings'] : array() ) as $finding ) {
				if ( is_array( $finding ) ) {
					$finding['module'] = $module;
					if ( empty( $finding['check'] ) ) {
						$finding['check'] = (string) $result['check'];
					}
					$findings[] = $finding;
				}
			}
		}

		$sync   = IssueManager::sync( $snapshot_id, $findings, $ran_checks );
		$issues = IssueRepository::for_snapshot( $snapshot_id );

		$categories = array();
		foreach ( $issues as $issue ) {
			$categories[ $issue['category'] ][] = $issue;
		}
		$category_status = array();
		foreach ( $categories as $cat => $list ) {
			$category_status[ $cat ] = array(
				'status' => SeverityManager::status( $list ),
				'counts' => SeverityManager::counts( $list ),
			);
		}

		$summary = array(
			'counts'      => SeverityManager::counts( $issues ),
			'checks'      => $checks,
			'modules'     => $per_module,
			'categories'  => $category_status,
			'sync'        => $sync,
			'duration_ms' => (int) $counts['ms'],
			'limitations' => count( SnapshotData::limitations( $results ) ),
			'errors'      => count( (array) $counts['errors'] ),
		);
		$score   = SeverityManager::score( $issues );
		$overall = SeverityManager::status( $issues );
		$number  = Numbering::next( 'SNP' );
		$now     = gmdate( 'Y-m-d H:i:s' );

		$wpdb->update(
			SnapshotData::table(),
			array(
				'number'         => '' === $number ? null : $number,
				'status'         => 'complete',
				'completed_at'   => $now,
				'health_score'   => $score,
				'overall_status' => $overall,
				'summary'        => Json::encode( $summary ),
			),
			array( 'id' => $snapshot_id )
		);

		$state['sync']    = $sync;
		$state['current'] = null;
		$state['partial'] = array();
		$state['ctx']     = array();
		$state['cursors'] = array();

		$wpdb->update(
			self::log_table(),
			array(
				'status'        => 'complete',
				'ended_at'      => $now,
				'last_activity' => $now,
				'state'         => Json::encode( $state ),
				'duration_ms'   => (int) $counts['ms'],
			),
			array( 'id' => (int) $log['id'] )
		);

		/**
		 * Fires when a scan completed and its snapshot was saved.
		 *
		 * @param int $snapshot_id Snapshot id.
		 * @param int $scan_id     Scan id.
		 */
		do_action( 'helix_scan_completed', $snapshot_id, (int) $log['id'] );
	}

	/**
	 * Cancel a running scan.
	 *
	 * @param int $scan_id Scan id.
	 * @return array|\WP_Error ScanProgress.
	 */
	public static function cancel( $scan_id ) {
		global $wpdb;
		$log = self::get_log( (int) $scan_id );
		if ( ! $log ) {
			return new \WP_Error( 'helix_scan_not_found', __( 'Scan not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( 'running' === $log['status'] ) {
			$now = gmdate( 'Y-m-d H:i:s' );
			$wpdb->update(
				self::log_table(),
				array(
					'status'        => 'cancelled',
					'ended_at'      => $now,
					'last_activity' => $now,
				),
				array( 'id' => (int) $log['id'] )
			);
			$wpdb->update(
				SnapshotData::table(),
				array(
					'status'       => 'cancelled',
					'completed_at' => $now,
				),
				array( 'id' => (int) $log['snapshot_id'] )
			);
			wp_clear_scheduled_hook( self::CRON_HOOK, array( (int) $log['id'] ) );
			/**
			 * Fires when a scan was cancelled.
			 *
			 * @param int $scan_id Scan id.
			 */
			do_action( 'helix_scan_cancelled', (int) $log['id'] );
			$log = self::get_log( (int) $scan_id );
		}
		return self::progress( $log );
	}

	/**
	 * Start a scan and step it until finished or the time limit (for cron).
	 *
	 * @param array  $modules    Module slugs or [ 'all' ].
	 * @param string $type       Type.
	 * @param string $trigger    Trigger.
	 * @param float  $time_limit Seconds.
	 * @return array|\WP_Error ScanProgress.
	 */
	public static function run_to_completion( array $modules, $type = 'full', $trigger = 'scheduled', $time_limit = 20.0 ) {
		$started = self::start( $modules, $type, $trigger );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		return self::continue_scan( $started['scan_id'], $time_limit );
	}

	/**
	 * Continue a scan in the background (cron callback for helix_continue_scan).
	 *
	 * @param int   $scan_id    Scan id.
	 * @param float $time_limit Seconds.
	 * @return array|\WP_Error ScanProgress.
	 */
	public static function continue_scan( $scan_id, $time_limit = 20.0 ) {
		$scan_id  = (int) $scan_id;
		$deadline = microtime( true ) + max( 1.0, (float) $time_limit );
		$progress = null;
		do {
			$progress = self::step( $scan_id, min( 5.0, max( 0.5, $deadline - microtime( true ) ) ) );
			if ( is_wp_error( $progress ) || ! empty( $progress['finished'] ) || ! empty( $progress['locked'] ) ) {
				break;
			}
		} while ( microtime( true ) < $deadline );

		if ( is_array( $progress ) && empty( $progress['finished'] ) && ! wp_next_scheduled( self::CRON_HOOK, array( $scan_id ) ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_HOOK, array( $scan_id ) );
		}
		return $progress;
	}

	/**
	 * ScanProgress shape.
	 *
	 * @param array|null $log Log row.
	 * @return array
	 */
	public static function progress( $log ) {
		if ( ! is_array( $log ) ) {
			return array();
		}
		$state    = is_array( $log['state'] ) ? $log['state'] : array();
		$status   = (string) $log['status'];
		$total    = (int) $log['checks_total'];
		$done     = (int) $log['checks_done'];
		$finished = in_array( $status, array( 'complete', 'failed', 'cancelled' ), true );
		$current  = null;
		if ( 'running' === $status ) {
			$pos   = isset( $state['pos'] ) ? (int) $state['pos'] : 0;
			$queue = isset( $state['queue'] ) ? (array) $state['queue'] : array();
			if ( isset( $queue[ $pos ] ) ) {
				$checks  = ModuleRegistry::checks( $queue[ $pos ][0] );
				$current = array(
					'module' => (string) $queue[ $pos ][0],
					'check'  => (string) $queue[ $pos ][1],
					'title'  => isset( $checks[ $queue[ $pos ][1] ] ) ? (string) $checks[ $queue[ $pos ][1] ] : (string) $queue[ $pos ][1],
				);
			}
		}

		$modules    = array();
		$per_module = isset( $state['per_module'] ) ? (array) $state['per_module'] : array();
		foreach ( (array) ( isset( $state['modules'] ) ? $state['modules'] : array() ) as $slug ) {
			$pm = isset( $per_module[ $slug ] ) ? $per_module[ $slug ] : array(
				'total'   => 0,
				'done'    => 0,
				'failed'  => 0,
				'skipped' => 0,
			);
			if ( (int) $pm['done'] >= (int) $pm['total'] ) {
				$m_status = 'complete';
			} elseif ( $finished ) {
				$m_status = $status;
			} elseif ( $current && $current['module'] === $slug ) {
				$m_status = 'running';
			} else {
				$m_status = (int) $pm['done'] > 0 ? 'running' : 'pending';
			}
			$modules[] = array(
				'slug'    => (string) $slug,
				'label'   => ModuleRegistry::label( $slug ),
				'total'   => (int) $pm['total'],
				'done'    => (int) $pm['done'],
				'failed'  => (int) $pm['failed'],
				'skipped' => (int) $pm['skipped'],
				'status'  => $m_status,
			);
		}

		$snapshot = null;
		if ( $finished ) {
			$row      = SnapshotData::get( (int) $log['snapshot_id'], false );
			$snapshot = $row ? SnapshotData::summary( $row ) : null;
		}
		$errors = is_array( $log['errors'] ) ? $log['errors'] : array();
		$last   = end( $errors );

		return array(
			'scan_id'     => (int) $log['id'],
			'snapshot_id' => (int) $log['snapshot_id'],
			'status'      => $status,
			'type'        => (string) $log['scan_type'],
			'trigger'     => (string) $log['trigger_source'],
			'started_at'  => IssueRepository::iso( $log['started_at'] ),
			'total'       => $total,
			'done'        => $done,
			'failed'      => (int) $log['checks_failed'],
			'skipped'     => (int) $log['checks_skipped'],
			'percent'     => $total > 0 ? (int) floor( min( $done, $total ) / $total * 100 ) : ( $finished ? 100 : 0 ),
			'current'     => $current,
			'modules'     => $modules,
			'recent'      => isset( $state['recent'] ) ? array_values( (array) $state['recent'] ) : array(),
			'finished'    => $finished,
			'snapshot'    => $snapshot,
			'sync'        => isset( $state['sync'] ) && is_array( $state['sync'] ) ? $state['sync'] : null,
			'error'       => ( 'failed' === $status && is_array( $last ) && isset( $last['message'] ) ) ? (string) $last['message'] : null,
		);
	}
}
