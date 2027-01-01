<?php
/**
 * Resumable background jobs (WP-Cron + REST tick), stored in hlx_jobs.
 *
 * @package Helix
 */

namespace Helix\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Register a handler once (e.g. in Feature::register()):
 *
 *   Jobs::register( 'seo_crawl', function ( $cursor, $args, $deadline ) {
 *       // ...work until microtime( true ) >= $deadline...
 *       return array( 'cursor' => $next, 'done' => false, 'progress' => 10, 'total' => 100, 'message' => '', 'result' => null );
 *   } );
 *
 * Then Jobs::start( 'seo_crawl', $args ) returns a job id. Each pass (cron every ~30 s, or
 * POST helix/v1/jobs/<id>/tick while the UI is open) calls the handler with a time budget.
 */
final class Jobs {

	/**
	 * Cron hook.
	 */
	const CRON_HOOK = 'helix_job_tick';

	/**
	 * Default cron budget (seconds).
	 */
	const BUDGET = 20.0;

	/**
	 * Jobs idle this long while "running" are marked failed.
	 */
	const STALE_SECONDS = 1800;

	/**
	 * Handlers: type => callable.
	 *
	 * @var callable[]
	 */
	private static $handlers = array();

	/**
	 * Boot (cron hook).
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron_tick' ) );
	}

	/**
	 * Register a handler.
	 *
	 * @param string   $type    Type ([a-z0-9_]).
	 * @param callable $handler function( $cursor, array $args, float $deadline, array $job ): array.
	 * @return void
	 */
	public static function register( $type, $handler ) {
		$type = sanitize_key( $type );
		if ( '' !== $type && is_callable( $handler ) ) {
			self::$handlers[ $type ] = $handler;
		}
	}

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		return Schema::table( 'jobs' );
	}

	/**
	 * Start a job. If $single and a job of this type is queued/running, its id is returned instead.
	 *
	 * @param string $type   Type.
	 * @param array  $args   Args (JSON-serialisable).
	 * @param bool   $single One at a time per type.
	 * @return string|\WP_Error Job id.
	 */
	public static function start( $type, array $args = array(), $single = true ) {
		global $wpdb;
		$type = sanitize_key( $type );
		if ( ! isset( self::$handlers[ $type ] ) ) {
			return new \WP_Error( 'helix_job_unknown', __( 'Unknown job type.', 'helix' ), array( 'status' => 400 ) );
		}
		$table = self::table();
		if ( $single ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id LIKE %s AND status IN ('queued','running') ORDER BY started_at DESC LIMIT 1", $wpdb->esc_like( $type . '-' ) . '%' ) );
			if ( $existing ) {
				// Make sure the existing job keeps moving (it may have been stranded by a crash).
				self::schedule( (string) $existing );
				return (string) $existing;
			}
		}
		$id  = $type . '-' . strtolower( wp_generate_password( 10, false ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$table,
			array(
				'id'          => $id,
				'status'      => 'queued',
				'cursor_data' => wp_json_encode(
					array(
						'type'   => $type,
						'args'   => $args,
						'cursor' => null,
					)
				),
				'started_by'  => get_current_user_id(),
				'started_at'  => $now,
				'updated_at'  => $now,
			)
		);
		self::schedule( $id );
		Events::emit( 'job.started', 'info', sprintf( /* translators: %s: job type */ __( 'Background job started: %s', 'helix' ), $type ), array( 'job' => $id ) );
		return $id;
	}

	/**
	 * Job status (public shape).
	 *
	 * @param string $id Id.
	 * @return array|null
	 */
	public static function status( $id ) {
		$row = self::row( $id );
		if ( ! $row ) {
			return null;
		}
		$state  = json_decode( (string) $row['cursor_data'], true );
		$result = json_decode( (string) $row['result'], true );
		$total  = (int) $row['total'];
		return array(
			'id'          => (string) $row['id'],
			'type'        => is_array( $state ) && isset( $state['type'] ) ? (string) $state['type'] : '',
			'status'      => (string) $row['status'],
			'progress'    => (int) $row['progress'],
			'total'       => $total,
			'percent'     => $total > 0 ? min( 100, (int) floor( 100 * (int) $row['progress'] / $total ) ) : ( 'done' === $row['status'] ? 100 : 0 ),
			'message'     => (string) $row['message'],
			'result'      => $result,
			'started_at'  => mysql2date( 'c', $row['started_at'] . '+00:00', false ),
			'updated_at'  => mysql2date( 'c', $row['updated_at'] . '+00:00', false ),
			'finished_at' => $row['finished_at'] ? mysql2date( 'c', $row['finished_at'] . '+00:00', false ) : null,
		);
	}

	/**
	 * Cancel a job.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public static function cancel( $id ) {
		$row = self::row( $id );
		if ( ! $row || in_array( $row['status'], array( 'done', 'failed', 'cancelled' ), true ) ) {
			return false;
		}
		self::save(
			$id,
			array(
				'status' => 'cancelled',
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		wp_clear_scheduled_hook( self::CRON_HOOK, array( $id ) );
		return true;
	}

	/**
	 * Run one pass with a time budget.
	 *
	 * @param string $id     Id.
	 * @param float  $budget Seconds.
	 * @return array|null Status.
	 */
	public static function tick( $id, $budget = self::BUDGET ) {
		$row = self::row( $id );
		if ( ! $row ) {
			return null;
		}
		if ( ! in_array( $row['status'], array( 'queued', 'running' ), true ) ) {
			return self::status( $id );
		}
		$lock = 'helix_job_lock_' . md5( $id );
		if ( get_transient( $lock ) ) {
			// Another pass holds the lock (or crashed holding it): keep a follow-up pass queued.
			self::schedule( $id );
			return self::status( $id );
		}
		set_transient( $lock, 1, (int) ceil( $budget ) + 30 );
		// Safety net: if this pass dies with a fatal error, the next cron pass resumes from the saved cursor.
		self::schedule( $id );

		$state = json_decode( (string) $row['cursor_data'], true );
		$state = is_array( $state ) ? $state : array();
		$type  = isset( $state['type'] ) ? (string) $state['type'] : '';
		if ( ! isset( self::$handlers[ $type ] ) ) {
			// Handler not registered on this request (feature disabled?): fail after the stale window.
			delete_transient( $lock );
			if ( strtotime( $row['updated_at'] . ' UTC' ) < time() - self::STALE_SECONDS ) {
				self::save(
					$id,
					array(
						'status' => 'failed',
						'message' => __( 'Job handler is not available.', 'helix' ),
						'finished_at' => gmdate( 'Y-m-d H:i:s' ),
					)
				);
				wp_clear_scheduled_hook( self::CRON_HOOK, array( $id ) );
			}
			return self::status( $id );
		}

		$deadline = microtime( true ) + max( 1.0, (float) $budget );
		try {
			$out = call_user_func( self::$handlers[ $type ], isset( $state['cursor'] ) ? $state['cursor'] : null, isset( $state['args'] ) ? (array) $state['args'] : array(), $deadline, $row );
			$out = is_array( $out ) ? $out : array( 'done' => true );
		} catch ( \Throwable $e ) {
			delete_transient( $lock );
			self::save(
				$id,
				array(
					'status' => 'failed',
					'message' => substr( $e->getMessage(), 0, 250 ),
					'finished_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $id ) );
			Events::emit( 'job.failed', 'medium', sprintf( /* translators: %s: job type */ __( 'Background job failed: %s', 'helix' ), $type ), array( 'job' => $id ) );
			return self::status( $id );
		}

		$fresh = self::row( $id );
		if ( $fresh && 'cancelled' === $fresh['status'] ) {
			// Cancelled while this pass ran: keep the cancellation.
			delete_transient( $lock );
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $id ) );
			return self::status( $id );
		}
		$done            = ! empty( $out['done'] );
		$state['cursor'] = isset( $out['cursor'] ) ? $out['cursor'] : null;
		$fields          = array(
			'status'      => $done ? 'done' : 'running',
			'cursor_data' => wp_json_encode( $state ),
		);
		foreach ( array( 'progress', 'total' ) as $k ) {
			if ( isset( $out[ $k ] ) ) {
				$fields[ $k ] = max( 0, (int) $out[ $k ] );
			}
		}
		if ( isset( $out['message'] ) ) {
			$fields['message'] = substr( sanitize_text_field( (string) $out['message'] ), 0, 255 );
		}
		if ( array_key_exists( 'result', $out ) ) {
			$fields['result'] = wp_json_encode( $out['result'] );
		}
		if ( $done ) {
			$fields['finished_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		self::save( $id, $fields );
		delete_transient( $lock );
		if ( $done ) {
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $id ) );
			Events::emit( 'job.completed', 'info', sprintf( /* translators: %s: job type */ __( 'Background job finished: %s', 'helix' ), $type ), array( 'job' => $id ) );
		} else {
			self::schedule( $id );
		}
		return self::status( $id );
	}

	/**
	 * Cron callback.
	 *
	 * @param string $id Id.
	 * @return void
	 */
	public static function cron_tick( $id ) {
		self::tick( (string) $id, self::BUDGET );
	}

	/**
	 * Schedule the next cron pass (throttled: 30 s).
	 *
	 * @param string $id Id.
	 * @return void
	 */
	private static function schedule( $id ) {
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( $id ) ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_HOOK, array( $id ) );
		}
	}

	/**
	 * Raw row.
	 *
	 * @param string $id Id.
	 * @return array|null
	 */
	private static function row( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", (string) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Update fields.
	 *
	 * @param string $id     Id.
	 * @param array  $fields Fields.
	 * @return void
	 */
	private static function save( $id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( self::table(), $fields, array( 'id' => (string) $id ) );
	}
}
