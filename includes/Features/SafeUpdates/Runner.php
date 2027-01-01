<?php
/**
 * One update at a time: backup -> checks before -> update -> checks after -> impact report.
 * The UI drives each step with a separate request so no single request runs long.
 * Rollback is always a user click; Helix never updates or rolls back on its own.
 *
 * @package Helix
 */

namespace Helix\Features\SafeUpdates;

use Helix\Core\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Update runs ({prefix}hlx_su_runs).
 */
final class Runner {

	/**
	 * Step order.
	 *
	 * @var string[]
	 */
	const STEPS = array( 'backup', 'precheck', 'update', 'postcheck', 'done' );

	/**
	 * Lock transient.
	 */
	const LOCK = 'helix_su_lock';

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_su_runs';
	}

	/**
	 * Start a run.
	 *
	 * @param string $kind   plugin|theme.
	 * @param string $target Target.
	 * @return array|\WP_Error Run.
	 */
	public static function start( $kind, $target ) {
		global $wpdb;
		$env = Updates::environment();
		if ( ! $env['file_mods'] ) {
			return new \WP_Error( 'helix_file_mods', __( 'File changes are disabled on this site (DISALLOW_FILE_MODS). Updates are managed elsewhere.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( ! $env['fs_direct'] ) {
			return new \WP_Error( 'helix_fs', __( 'WordPress needs FTP credentials to write files here. Use the Plugins screen to update.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( ! $env['zip'] ) {
			return new \WP_Error( 'helix_no_zip', __( 'The ZipArchive PHP extension is missing, so no backup can be made. Helix will not update without a backup.', 'helix' ), array( 'status' => 409 ) );
		}
		$cap = 'theme' === $kind ? 'update_themes' : 'update_plugins';
		if ( ! current_user_can( $cap ) ) {
			return new \WP_Error( 'helix_cap', __( 'Your account cannot update this component.', 'helix' ), array( 'status' => 403 ) );
		}
		$item = Updates::find( $kind, $target );
		if ( ! $item ) {
			return new \WP_Error( 'helix_no_update', __( 'No update is available for this component.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( 'blocked' === $item['risk']['level'] ) {
			return new \WP_Error( 'helix_blocked', __( 'This update needs a newer PHP or WordPress version than this site runs.', 'helix' ), array( 'status' => 409 ) );
		}
		$active = self::active_run();
		if ( $active ) {
			return new \WP_Error( 'helix_busy', __( 'Another update is in progress. Helix updates one component at a time.', 'helix' ), array( 'status' => 409 ) );
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			self::table(),
			array(
				'kind'         => $kind,
				'target'       => $target,
				'name'         => $item['name'],
				'from_version' => $item['from'],
				'to_version'   => $item['to'],
				'status'       => 'running',
				'step'         => 'backup',
				'state'        => wp_json_encode(
					array(
						'was_active' => (bool) $item['active'],
						'risk' => $item['risk'],
						'log' => array(),
					)
				),
				'user_id'      => get_current_user_id(),
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		$id = (int) $wpdb->insert_id;
		set_transient( self::LOCK, $id, 15 * MINUTE_IN_SECONDS );
		Events::emit(
			'safe-updates.started',
			'info',
			/* translators: 1: name, 2: from, 3: to */
			sprintf( __( 'Safe update started: %1$s %2$s to %3$s', 'helix' ), $item['name'], $item['from'], $item['to'] ),
			array(
				'run_id' => $id,
				'kind' => $kind,
				'target' => $target,
			)
		);
		return self::get( $id );
	}

	/**
	 * Running run id (lock respected, stale lock cleared).
	 *
	 * @return int
	 */
	public static function active_run() {
		$id = (int) get_transient( self::LOCK );
		if ( ! $id ) {
			return 0;
		}
		$run = self::get( $id );
		if ( ! $run || 'running' !== $run['status'] ) {
			delete_transient( self::LOCK );
			return 0;
		}
		return $id;
	}

	/**
	 * One run.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return $row ? self::shape( $row ) : null;
	}

	/**
	 * Recent runs.
	 *
	 * @param int $page     Page.
	 * @param int $per_page Per page.
	 * @return array items, total.
	 */
	public static function recent( $page = 1, $per_page = 20 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", (int) $per_page, ( max( 1, (int) $page ) - 1 ) * (int) $per_page ), ARRAY_A );
		// phpcs:enable
		return array(
			'items' => array_map( array( __CLASS__, 'shape' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * API shape.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function shape( array $row ) {
		$state = json_decode( (string) $row['state'], true );
		$state = is_array( $state ) ? $state : array();
		unset( $state['before']['targets'], $state['after']['targets'] );
		$user = get_userdata( (int) $row['user_id'] );
		return array(
			'id'           => (int) $row['id'],
			'kind'         => (string) $row['kind'],
			'target'       => (string) $row['target'],
			'name'         => (string) $row['name'],
			'from'         => (string) $row['from_version'],
			'to'           => (string) $row['to_version'],
			'status'       => (string) $row['status'],
			'step'         => (string) $row['step'],
			'verdict'      => (string) $row['verdict'],
			'can_rollback' => '' !== $row['backup_dir'] && in_array( $row['status'], array( 'done', 'failed' ), true ) && Backups::exists( $row['backup_dir'] ),
			'state'        => $state,
			'user'         => $user ? $user->display_name : '',
			'created_at'   => mysql2date( 'c', $row['created_at'] . '+00:00', false ),
			'updated_at'   => mysql2date( 'c', $row['updated_at'] . '+00:00', false ),
		);
	}

	/**
	 * Save fields.
	 *
	 * @param int   $id     Id.
	 * @param array $fields Fields (state as array).
	 * @return void
	 */
	private static function save( $id, array $fields ) {
		global $wpdb;
		if ( isset( $fields['state'] ) && is_array( $fields['state'] ) ) {
			$fields['state'] = wp_json_encode( $fields['state'] );
		}
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( self::table(), $fields, array( 'id' => (int) $id ) );
	}

	/**
	 * Raw state.
	 *
	 * @param int $id Id.
	 * @return array [ row, state ]
	 */
	private static function raw( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		$state = $row ? json_decode( (string) $row['state'], true ) : array();
		return array( $row, is_array( $state ) ? $state : array() );
	}

	/**
	 * Fail a run (lock released).
	 *
	 * @param int    $id      Id.
	 * @param array  $state   State.
	 * @param string $step    Step that failed.
	 * @param string $message Message.
	 * @param array  $row     Row.
	 * @return array
	 */
	private static function fail( $id, array $state, $step, $message, array $row ) {
		$state['error']  = array(
			'step'    => $step,
			'message' => $message,
		);
		$state['log'][]  = array(
			'step' => $step,
			'ok' => false,
			'message' => $message,
			'at' => gmdate( 'c' ),
		);
		self::save(
			$id,
			array(
				'status' => 'failed',
				'state'  => $state,
			)
		);
		delete_transient( self::LOCK );
		Events::emit(
			'safe-updates.failed',
			'high',
			/* translators: 1: name, 2: message */
			sprintf( __( 'Safe update stopped: %1$s (%2$s)', 'helix' ), $row['name'], $message ),
			array(
				'run_id' => (int) $id,
				'step' => $step,
				'target' => $row['target'],
			)
		);
		return self::get( $id );
	}

	/**
	 * Advance one step.
	 *
	 * @param int $id Run id.
	 * @return array|\WP_Error
	 */
	public static function step( $id ) {
		list( $row, $state ) = self::raw( $id );
		if ( ! $row ) {
			return new \WP_Error( 'helix_run_missing', __( 'Update run not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( 'running' !== $row['status'] ) {
			return self::get( $id );
		}
		$lock = 'helix_su_step_' . (int) $id;
		if ( get_transient( $lock ) ) {
			return self::get( $id );
		}
		set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );
		$step = (string) $row['step'];
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$t0 = microtime( true );
		switch ( $step ) {
			case 'backup':
				$label  = ( 'plugin' === $row['kind'] ? sanitize_key( dirname( $row['target'] ) ) : sanitize_key( $row['target'] ) ) . '-' . $row['from_version'];
				$backup = Backups::create( $row['kind'], $row['target'], $label );
				if ( is_wp_error( $backup ) ) {
					delete_transient( $lock );
					return self::fail( $id, $state, 'backup', $backup->get_error_message(), $row );
				}
				$state['backup'] = array(
					'files'     => $backup['files'],
					'bytes'     => $backup['bytes'],
					'zip_bytes' => $backup['zip_bytes'],
				);
				$state['log'][]  = array(
					'step' => 'backup',
					'ok' => true,
					'ms' => (int) ( ( microtime( true ) - $t0 ) * 1000 ),
					'at' => gmdate( 'c' ),
				);
				self::save(
					$id,
					array(
						'backup_dir' => $backup['id'],
						'step'       => 'precheck',
						'state'      => $state,
					)
				);
				break;
			case 'precheck':
				$state['before'] = HealthCheck::run();
				$state['log'][]  = array(
					'step' => 'precheck',
					'ok' => true,
					'ms' => (int) ( ( microtime( true ) - $t0 ) * 1000 ),
					'at' => gmdate( 'c' ),
				);
				self::save(
					$id,
					array(
						'step'  => 'update',
						'state' => $state,
					)
				);
				break;
			case 'update':
				$result = self::upgrade( $row['kind'], $row['target'] );
				if ( is_wp_error( $result ) ) {
					delete_transient( $lock );
					return self::fail( $id, $state, 'update', $result->get_error_message(), $row );
				}
				$state['upgrade'] = $result;
				$state['log'][]   = array(
					'step' => 'update',
					'ok' => true,
					'ms' => (int) ( ( microtime( true ) - $t0 ) * 1000 ),
					'at' => gmdate( 'c' ),
				);
				self::save(
					$id,
					array(
						'step'  => 'postcheck',
						'state' => $state,
					)
				);
				break;
			case 'postcheck':
				$targets         = isset( $state['before']['targets'] ) ? $state['before']['targets'] : null;
				$state['after']  = HealthCheck::run( $targets );
				$report          = HealthCheck::compare( $state['before'], $state['after'] );
				$state['report'] = $report;
				$state['log'][]  = array(
					'step' => 'postcheck',
					'ok' => true,
					'ms' => (int) ( ( microtime( true ) - $t0 ) * 1000 ),
					'at' => gmdate( 'c' ),
				);
				self::save(
					$id,
					array(
						'step'    => 'done',
						'status'  => 'done',
						'verdict' => $report['verdict'],
						'state'   => $state,
					)
				);
				delete_transient( self::LOCK );
				$sev = 'broken' === $report['verdict'] ? 'high' : ( 'degraded' === $report['verdict'] ? 'medium' : 'info' );
				Events::emit(
					'safe-updates.completed',
					$sev,
					/* translators: 1: name, 2: version, 3: verdict */
					sprintf( __( 'Updated %1$s to %2$s (%3$s)', 'helix' ), $row['name'], $row['to_version'], $report['verdict'] ),
					array(
						'run_id' => (int) $id,
						'target' => $row['target'],
						'verdict' => $report['verdict'],
					)
				);
				if ( 'broken' === $report['verdict'] && class_exists( '\Helix\Core\Notifications' ) ) {
					\Helix\Core\Notifications::add(
						array(
							'type'     => 'safe-updates.broken',
							'severity' => 'high',
							/* translators: %s: name */
							'title'    => sprintf( __( 'Checks failed after updating %s', 'helix' ), $row['name'] ),
							'body'     => implode( ' ', $report['notes'] ),
							'link'     => admin_url( 'admin.php?page=helix&p=/updates' ),
							'dedupe'   => 'su-broken-' . (int) $id,
						)
					);
				}
				break;
		}
		delete_transient( $lock );
		return self::get( $id );
	}

	/**
	 * Run the core upgrader quietly for one component.
	 *
	 * @param string $kind   plugin|theme.
	 * @param string $target Target.
	 * @return array|\WP_Error messages, version.
	 */
	private static function upgrade( $kind, $target ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! WP_Filesystem() ) {
			return new \WP_Error( 'helix_fs', __( 'WordPress could not access the file system.', 'helix' ) );
		}
		$skin = new \WP_Ajax_Upgrader_Skin();
		if ( 'theme' === $kind ) {
			$upgrader = new \Theme_Upgrader( $skin );
			$res      = $upgrader->bulk_upgrade( array( $target ) );
		} else {
			$was_active = is_plugin_active( $target );
			$upgrader   = new \Plugin_Upgrader( $skin );
			$res        = $upgrader->bulk_upgrade( array( $target ) );
		}
		$messages = array_map( 'wp_strip_all_tags', (array) $skin->get_upgrade_messages() );
		if ( is_wp_error( $skin->result ) ) {
			return $skin->result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return new \WP_Error( 'helix_upgrade', $skin->get_error_messages() );
		}
		if ( ! is_array( $res ) || empty( $res[ $target ] ) || is_wp_error( $res[ $target ] ) ) {
			$err = ( is_array( $res ) && isset( $res[ $target ] ) && is_wp_error( $res[ $target ] ) ) ? $res[ $target ]->get_error_message() : __( 'The update did not complete. Nothing was changed, or WordPress rolled back on its own.', 'helix' );
			return new \WP_Error( 'helix_upgrade', $err );
		}
		$version = '';
		if ( 'theme' === $kind ) {
			wp_clean_themes_cache( true );
			$theme   = wp_get_theme( $target );
			$version = $theme->exists() ? (string) $theme->get( 'Version' ) : '';
		} else {
			wp_clean_plugins_cache( true );
			$data    = get_plugin_data( WP_PLUGIN_DIR . '/' . $target, false, false );
			$version = isset( $data['Version'] ) ? (string) $data['Version'] : '';
			if ( ! empty( $was_active ) && ! is_plugin_active( $target ) ) {
				// Keep the site as it was: reactivate silently only if the upgrader left it off.
				activate_plugin( $target, '', false, true );
			}
		}
		return array(
			'messages' => array_slice( array_values( array_filter( $messages ) ), 0, 20 ),
			'version'  => $version,
		);
	}

	/**
	 * Roll back a run from its backup (explicit user click).
	 *
	 * @param int $id Run id.
	 * @return array|\WP_Error
	 */
	public static function rollback( $id ) {
		list( $row, $state ) = self::raw( $id );
		if ( ! $row ) {
			return new \WP_Error( 'helix_run_missing', __( 'Update run not found.', 'helix' ), array( 'status' => 404 ) );
		}
		$cap = 'theme' === $row['kind'] ? 'update_themes' : 'update_plugins';
		if ( ! current_user_can( $cap ) ) {
			return new \WP_Error( 'helix_cap', __( 'Your account cannot change this component.', 'helix' ), array( 'status' => 403 ) );
		}
		if ( ! in_array( $row['status'], array( 'done', 'failed' ), true ) || '' === $row['backup_dir'] ) {
			return new \WP_Error( 'helix_no_rollback', __( 'This run cannot be rolled back.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( self::active_run() ) {
			return new \WP_Error( 'helix_busy', __( 'Another update is in progress.', 'helix' ), array( 'status' => 409 ) );
		}
		// Record the user's CURRENT activation choice (may differ from what was
		// active when the update ran) so we can respect a deliberate
		// deactivation and never silently switch a plugin back on.
		$reactivated = false;
		$skipped     = false;
		if ( 'plugin' === $row['kind'] ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$was_active_before_update   = ! empty( $state['was_active'] );
			$active_right_now           = is_plugin_active( $row['target'] );
			$ok                         = Backups::restore( $row['backup_dir'] );
			if ( is_wp_error( $ok ) ) {
				$ok->add_data( array( 'status' => 500 ) );
				return $ok;
			}
			// Only restore activation when BOTH were true: the plugin was active when
			// the update ran AND it is still active now (the upgrader may have flipped
			// it off, but the user has not). If the user deactivated it since, leave
			// it deactivated.
			if ( $was_active_before_update && $active_right_now && ! is_plugin_active( $row['target'] ) ) {
				activate_plugin( $row['target'], '', false, true );
				$reactivated = true;
			} elseif ( $was_active_before_update && ! $active_right_now ) {
				$skipped = true;
			}
		} else {
			$ok = Backups::restore( $row['backup_dir'] );
			if ( is_wp_error( $ok ) ) {
				$ok->add_data( array( 'status' => 500 ) );
				return $ok;
			}
		}
		$state['rollback'] = array(
			'at'                     => gmdate( 'c' ),
			'user_id'                => get_current_user_id(),
			'reactivated'            => $reactivated,
			'skipped_reactivation'   => $skipped,
		);
		self::save(
			$id,
			array(
				'status' => 'rolled_back',
				'state'  => $state,
			)
		);
		ActivityLog::log(
			'plugin' === $row['kind'] ? 'plugin' : 'theme',
			$row['kind'] . '.rolled_back',
			array(
				'severity'    => 'medium',
				'object_type' => $row['kind'],
				'object_id'   => $row['target'],
				'object_name' => $row['name'],
				'details'     => array(
					'version' => $row['from_version'],
					'from' => $row['to_version'],
				),
			)
		);
		Events::emit(
			'safe-updates.rolled_back',
			'medium',
			/* translators: 1: name, 2: version */
			sprintf( __( 'Rolled back %1$s to %2$s', 'helix' ), $row['name'], $row['from_version'] ),
			array(
				'run_id' => (int) $id,
				'target' => $row['target'],
			)
		);
		return self::get( $id );
	}
}
