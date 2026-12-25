<?php
/**
 * Batched cleanup runs on top of Helix\Core\Jobs.
 *
 * @package Helix
 */

namespace Helix\Features\Maintenance\Cleanup;

use Helix\Core\Events;
use Helix\Core\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * One job per cleanup. Every batch (max 500 items) is exported to the run's backup file first;
 * if the export fails the batch is not deleted and the job stops.
 */
final class Cleaner {

	/**
	 * Job type.
	 */
	const JOB = 'maintenance_cleanup';

	/**
	 * Batch size.
	 */
	const BATCH = 500;

	/**
	 * Preview cache lifetime.
	 */
	const PREVIEW_TTL = 600;

	/**
	 * Recent runs option (not autoloaded).
	 */
	const RUNS = 'helix_maintenance_runs';

	/**
	 * Register the job handler.
	 *
	 * @return void
	 */
	public static function boot() {
		Jobs::register( self::JOB, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Cached preview of one category.
	 *
	 * @param string $id      Category.
	 * @param bool   $refresh Bypass cache.
	 * @return array
	 */
	public static function preview( $id, $refresh = false ) {
		$key = 'helix_mnt_prev_' . $id;
		if ( ! $refresh ) {
			$hit = get_transient( $key );
			if ( is_array( $hit ) ) {
				return $hit;
			}
		}
		$data              = Categories::preview( $id, 10 );
		$data['checked_at'] = gmdate( 'c' );
		set_transient( $key, $data, self::PREVIEW_TTL );
		return $data;
	}

	/**
	 * Forget cached previews.
	 *
	 * @param string|null $id One category or all.
	 * @return void
	 */
	public static function flush_preview( $id = null ) {
		$ids = $id ? array( $id ) : array_keys( Categories::all() );
		foreach ( $ids as $cat ) {
			delete_transient( 'helix_mnt_prev_' . $cat );
		}
	}

	/**
	 * Start a cleanup.
	 *
	 * @param string     $category Category.
	 * @param array|null $only     Internal scope restriction (tests only; never from REST input).
	 * @return array|\WP_Error { job, backup }
	 */
	public static function start( $category, $only = null ) {
		if ( ! Categories::exists( $category ) ) {
			return new \WP_Error( 'helix_cleanup_category', __( 'Unknown cleanup category.', 'helix' ), array( 'status' => 400 ) );
		}
		foreach ( self::runs() as $run ) {
			if ( in_array( $run['status'], array( 'queued', 'running' ), true ) ) {
				$status = Jobs::status( $run['job'] );
				if ( $status && in_array( $status['status'], array( 'queued', 'running' ), true ) ) {
					return new \WP_Error( 'helix_cleanup_busy', __( 'Another cleanup is still running. Wait for it to finish, then try again.', 'helix' ), array( 'status' => 409 ) );
				}
			}
		}
		$scope = null;
		if ( is_array( $only ) ) {
			$scope = function ( $value, $cat ) use ( $only, $category ) {
				return $cat === $category ? $only : $value;
			};
			add_filter( 'helix_maintenance_cleanup_only', $scope, 10, 2 );
		}
		$preview = Categories::preview( $category, 0 );
		if ( $scope ) {
			remove_filter( 'helix_maintenance_cleanup_only', $scope, 10 );
		}
		if ( (int) $preview['count'] <= 0 ) {
			self::flush_preview( $category );
			return new \WP_Error( 'helix_cleanup_empty', __( 'There is nothing to clean in this category any more. The counts have been refreshed.', 'helix' ), array( 'status' => 409 ) );
		}
		$run_id = strtolower( wp_generate_password( 10, false, false ) );
		$backup = Backups::create( $run_id, $category );
		if ( is_wp_error( $backup ) ) {
			return $backup;
		}
		$args    = array(
			'category' => $category,
			'backup'   => $backup['id'],
			'run'      => $run_id,
			'total'    => (int) $preview['count'],
		);
		if ( is_array( $only ) ) {
			$args['only'] = array_values( $only );
		}
		$job = Jobs::start( self::JOB, $args, true );
		if ( is_wp_error( $job ) ) {
			Backups::delete( $backup['id'] );
			return $job;
		}
		self::save_run(
			array(
				'id'       => $run_id,
				'job'      => (string) $job,
				'category' => $category,
				'backup'   => $backup['id'],
				'status'   => 'running',
				'total'    => (int) $preview['count'],
				'removed'  => 0,
				'user'     => get_current_user_id(),
				'started'  => time(),
				'finished' => null,
				'message'  => '',
			)
		);
		Events::emit(
			'maintenance.cleanup.started',
			'info',
			sprintf( /* translators: %s: category label */ __( 'Database cleanup started: %s', 'helix' ), self::label( $category ) ),
			array(
				'category' => $category,
				'items'    => (int) $preview['count'],
			)
		);
		return array(
			'run'    => $run_id,
			'job'    => (string) $job,
			'backup' => $backup['id'],
			'total'  => (int) $preview['count'],
		);
	}

	/**
	 * Category label.
	 *
	 * @param string $id Id.
	 * @return string
	 */
	private static function label( $id ) {
		$all = Categories::all();
		return isset( $all[ $id ] ) ? $all[ $id ]['label'] : $id;
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	public static function handle( $cursor, array $args, $deadline ) {
		$category = isset( $args['category'] ) ? (string) $args['category'] : '';
		$backup   = isset( $args['backup'] ) ? (string) $args['backup'] : '';
		$run_id   = isset( $args['run'] ) ? (string) $args['run'] : '';
		$total    = isset( $args['total'] ) ? (int) $args['total'] : 0;
		$cursor   = is_array( $cursor ) ? $cursor : array( 'removed' => 0 );
		$removed  = (int) $cursor['removed'];
		$scope    = null;
		if ( isset( $args['only'] ) && is_array( $args['only'] ) ) {
			$only  = $args['only'];
			$scope = function ( $value, $cat ) use ( $only, $category ) {
				return $cat === $category ? $only : $value;
			};
			add_filter( 'helix_maintenance_cleanup_only', $scope, 10, 2 );
		}
		$finish = function ( $status, $message ) use ( $run_id, &$removed, $category, $scope, $total, $backup ) {
			if ( $scope ) {
				remove_filter( 'helix_maintenance_cleanup_only', $scope, 10 );
			}
			self::update_run(
				$run_id,
				array(
					'status'   => $status,
					'removed'  => $removed,
					'finished' => time(),
					'message'  => $message,
				)
			);
			self::flush_preview( $category );
			if ( $removed <= 0 ) {
				Backups::delete( $backup );
			}
			Backups::prune();
			Events::emit(
				'done' === $status ? 'maintenance.cleanup.completed' : 'maintenance.cleanup.failed',
				'done' === $status ? 'info' : 'medium',
				sprintf( /* translators: 1: category, 2: items removed */ __( 'Database cleanup (%1$s): %2$d removed', 'helix' ), self::label( $category ), $removed ),
				array(
					'category' => $category,
					'removed'  => $removed,
					'message'  => $message,
				)
			);
			return array(
				'cursor'   => array( 'removed' => $removed ),
				'done'     => true,
				'progress' => $removed,
				'total'    => max( $total, $removed ),
				'message'  => $message,
				'result'   => array(
					'run'      => $run_id,
					'status'   => $status,
					'removed'  => $removed,
					'category' => $category,
					'backup'   => $backup,
				),
			);
		};

		if ( ! Categories::exists( $category ) ) {
			return $finish( 'failed', __( 'Unknown cleanup category.', 'helix' ) );
		}
		$guard = 0;
		while ( microtime( true ) < $deadline && $guard < 200 ) {
			++$guard;
			$ids = Categories::next_ids( $category, self::BATCH );
			if ( empty( $ids ) ) {
				return $finish( 'done', sprintf( /* translators: %d: items */ _n( '%d item removed.', '%d items removed.', $removed, 'helix' ), $removed ) );
			}
			$written = Backups::export( $backup, Categories::export_plan( $category, $ids ) );
			if ( is_wp_error( $written ) ) {
				return $finish( 'failed', $written->get_error_message() );
			}
			$n = Categories::delete( $category, $ids );
			if ( $n <= 0 ) {
				return $finish(
					'failed',
					sprintf(
						/* translators: %d: items */
						_n( '%d item could not be removed (another plugin may protect it). Everything else was cleaned.', '%d items could not be removed (another plugin may protect them). Everything else was cleaned.', count( $ids ), 'helix' ),
						count( $ids )
					)
				);
			}
			$removed += $n;
		}
		if ( $scope ) {
			remove_filter( 'helix_maintenance_cleanup_only', $scope, 10 );
		}
		self::update_run( $run_id, array( 'removed' => $removed ) );
		return array(
			'cursor'   => array( 'removed' => $removed ),
			'done'     => false,
			'progress' => $removed,
			'total'    => max( $total, $removed ),
			'message'  => sprintf( /* translators: %d: items */ _n( '%d item removed so far.', '%d items removed so far.', $removed, 'helix' ), $removed ),
		);
	}

	/**
	 * Recent runs (newest first, max 20) with live job status merged in.
	 *
	 * @return array
	 */
	public static function runs() {
		$runs = get_option( self::RUNS, array() );
		return is_array( $runs ) ? array_values( $runs ) : array();
	}

	/**
	 * Public listing of runs.
	 *
	 * @return array
	 */
	public static function listing() {
		$out = array();
		foreach ( self::runs() as $run ) {
			if ( in_array( $run['status'], array( 'queued', 'running' ), true ) ) {
				$job = Jobs::status( $run['job'] );
				if ( $job && in_array( $job['status'], array( 'failed', 'cancelled' ), true ) ) {
					$run['status']  = $job['status'];
					$run['message'] = $job['message'];
				} elseif ( $job ) {
					$run['removed'] = (int) $job['progress'];
				}
			}
			$user  = $run['user'] ? get_userdata( (int) $run['user'] ) : null;
			$out[] = array(
				'id'       => (string) $run['id'],
				'job'      => (string) $run['job'],
				'category' => (string) $run['category'],
				'label'    => self::label( $run['category'] ),
				'backup'   => (string) $run['backup'],
				'status'   => (string) $run['status'],
				'total'    => (int) $run['total'],
				'removed'  => (int) $run['removed'],
				'user'     => $user ? $user->display_name : '',
				'started'  => gmdate( 'c', (int) $run['started'] ),
				'finished' => $run['finished'] ? gmdate( 'c', (int) $run['finished'] ) : null,
				'message'  => (string) $run['message'],
			);
		}
		return $out;
	}

	/**
	 * Insert a run.
	 *
	 * @param array $run Run.
	 * @return void
	 */
	private static function save_run( array $run ) {
		$runs = self::runs();
		array_unshift( $runs, $run );
		update_option( self::RUNS, array_slice( $runs, 0, 20 ), false );
	}

	/**
	 * Patch a run.
	 *
	 * @param string $id     Run id.
	 * @param array  $fields Fields.
	 * @return void
	 */
	private static function update_run( $id, array $fields ) {
		$runs = self::runs();
		foreach ( $runs as $i => $run ) {
			if ( $run['id'] === $id ) {
				$runs[ $i ] = array_merge( $run, $fields );
			}
		}
		update_option( self::RUNS, $runs, false );
	}

	/**
	 * Last finished run timestamp (for the dashboard), or 0.
	 *
	 * @return int
	 */
	public static function last_finished() {
		foreach ( self::runs() as $run ) {
			if ( 'done' === $run['status'] && $run['finished'] ) {
				return (int) $run['finished'];
			}
		}
		return 0;
	}
}
