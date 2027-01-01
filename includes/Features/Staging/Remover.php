<?php
/**
 * Delete a staging copy (its tables and folder only) or a push backup.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

use Helix\Core\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Job handler for staging_remove.
 *
 * Only tables with the copy's own hlxstg<N>_ prefix are dropped, and the folder is removed only
 * when it sits inside helix-staging/ and carries the marker Helix wrote with the same secret
 * token. Anything else is left in place and reported.
 */
final class Remover {

	/**
	 * Start deleting a staging copy.
	 *
	 * @param array  $site    Site.
	 * @param string $confirm Typed confirmation (must equal the name).
	 * @return string|\WP_Error Job id.
	 */
	public static function start( array $site, $confirm ) {
		if ( (string) $confirm !== (string) $site['name'] ) {
			return new \WP_Error( 'helix_staging_confirm', __( 'Type the staging name exactly to confirm.', 'helix' ), array( 'status' => 400 ) );
		}
		return Ops::start(
			Ops::JOB_REMOVE,
			array(
				'kind' => 'site',
				'site' => $site['name'],
			),
			array( 'site' => $site['name'] )
		);
	}

	/**
	 * Start removing a push backup.
	 *
	 * @param array $push Push.
	 * @return string|\WP_Error Job id.
	 */
	public static function start_backup( array $push ) {
		return Ops::start(
			Ops::JOB_REMOVE,
			array(
				'kind' => 'backup',
				'push' => (int) $push['id'],
			),
			array( 'push' => (int) $push['id'] )
		);
	}

	/**
	 * Whether the folder is the one Helix created for this record.
	 *
	 * @param array $site Site.
	 * @return bool
	 */
	public static function owns_folder( array $site ) {
		$root = realpath( Preflight::root() );
		$dir  = realpath( $site['dir'] );
		if ( ! $root || ! $dir ) {
			return false;
		}
		$root = wp_normalize_path( $root );
		$dir  = wp_normalize_path( $dir );
		if ( dirname( $dir ) !== $root || basename( $dir ) !== $site['name'] ) {
			return false;
		}
		$marker = $dir . '/' . Builder::MARKER;
		if ( ! is_file( $marker ) ) {
			return false;
		}
		$raw  = (string) file_get_contents( $marker ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$json = json_decode( trim( substr( $raw, strpos( $raw, "\n" ) + 1 ) ), true );
		return is_array( $json ) && isset( $json['token'] ) && hash_equals( (string) $site['token'], (string) $json['token'] );
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 * @throws \RuntimeException On failure.
	 */
	public static function handle( $cursor, array $args, $deadline ) {
		if ( 'backup' === $args['kind'] ) {
			$push = Registry::push( (int) $args['push'] );
			if ( ! $push ) {
				return array(
					'done' => true,
					'message' => __( 'Nothing to remove.', 'helix' ),
				);
			}
			$done = Pusher::drop_backup( $push, $deadline );
			return array(
				'cursor'   => null,
				'done'     => $done,
				'progress' => $done ? 1 : 0,
				'total'    => 1,
				'message'  => $done ? __( 'Backup removed', 'helix' ) : __( 'Removing backup files', 'helix' ),
			);
		}

		$site = Registry::site( $args['site'] );
		if ( ! $site ) {
			return array(
				'done' => true,
				'message' => __( 'Already deleted.', 'helix' ),
			);
		}
		$c = is_array( $cursor ) ? $cursor : array(
			'phase' => 'tables',
			'notes' => array(),
		);
		if ( 'tables' === $c['phase'] ) {
			Registry::put_site( $site['name'], array( 'status' => 'deleting' ) );
			while ( microtime( true ) < $deadline && Database::drop_prefix( $site['prefix'], 10 ) > 0 ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				// Drop in groups of 10 until none are left.
			}
			if ( ! Database::prefixed( $site['prefix'] ) ) {
				$c['phase'] = 'files';
				if ( is_dir( $site['dir'] ) && ! self::owns_folder( $site ) ) {
					$c['notes'][] = __( 'The staging folder did not carry the Helix marker, so it was left in place. Remove it with your host\'s file manager if you no longer need it.', 'helix' );
					$c['phase']   = 'data';
				}
			}
		}
		if ( 'files' === $c['phase'] && microtime( true ) < $deadline ) {
			if ( ! is_dir( $site['dir'] ) ) {
				$c['phase'] = 'data';
			} else {
				$c['tree'] = Files::delete_tree( $site['dir'], isset( $c['tree'] ) ? $c['tree'] : array(), $deadline );
				if ( ! empty( $c['tree']['done'] ) ) {
					unset( $c['tree'] );
					clearstatcache();
					// Windows (antivirus, indexer, an open file) can hold an entry for a moment and
					// make a folder refuse to go. Try a few more passes before reporting it.
					$c['passes'] = isset( $c['passes'] ) ? $c['passes'] + 1 : 1;
					if ( ! is_dir( $site['dir'] ) || $c['passes'] >= 8 ) {
						if ( is_dir( $site['dir'] ) ) {
							$c['notes'][] = __( 'A few files or folders in the staging folder could not be removed (they may be in use). Delete the rest with your host\'s file manager.', 'helix' );
						}
						$c['phase'] = 'data';
					} else {
						usleep( 400000 * $c['passes'] ); // Give the other process a moment, then try again next pass.
						return self::progress( $c );
					}
				}
			}
		}
		if ( 'data' === $c['phase'] && microtime( true ) < $deadline ) {
			$data = Registry::data_dir( $site['token'] );
			if ( ! is_wp_error( $data ) && Pusher::inside_data( $data ) ) {
				$c['dtree'] = Files::delete_tree( $data, isset( $c['dtree'] ) ? $c['dtree'] : array(), $deadline );
				if ( empty( $c['dtree']['done'] ) ) {
					return self::progress( $c );
				}
			}
			$plan = Registry::plan();
			if ( $plan && $plan['site'] === $site['name'] ) {
				Registry::set_plan( null );
			}
			Registry::forget_site( $site['name'] );
			self::tidy_root();
			/* translators: %s: name */
			$title = sprintf( __( 'Staging copy "%s" was deleted', 'helix' ), $site['name'] );
			Events::emit( 'staging.deleted', 'info', $title, array( 'site' => $site['name'] ) );
			return array(
				'cursor'   => null,
				'done'     => true,
				'progress' => 3,
				'total'    => 3,
				'message'  => $c['notes'] ? $title . ' ' . implode( ' ', $c['notes'] ) : $title,
				'result'   => array( 'notes' => $c['notes'] ),
			);
		}
		return self::progress( $c );
	}

	/**
	 * Remove the helix-staging/ folder when the last copy is gone and only Helix's index.php is left.
	 *
	 * @return void
	 */
	private static function tidy_root() {
		if ( Registry::sites() ) {
			return;
		}
		$root  = Preflight::root();
		$items = is_dir( $root ) ? array_diff( (array) scandir( $root ), array( '.', '..' ) ) : array( 'x' );
		if ( array( 'index.php' ) === array_values( $items ) ) {
			wp_delete_file( $root . '/index.php' );
			@rmdir( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/**
	 * Progress shape.
	 *
	 * @param array $c Cursor.
	 * @return array
	 */
	private static function progress( array $c ) {
		$map = array(
			'tables' => 0,
			'files'  => 1,
			'data'   => 2,
		);
		$msg = array(
			'tables' => __( 'Removing staging tables', 'helix' ),
			'files'  => __( 'Removing staging files', 'helix' ),
			'data'   => __( 'Cleaning up', 'helix' ),
		);
		return array(
			'cursor'   => $c,
			'done'     => false,
			'progress' => $map[ $c['phase'] ],
			'total'    => 3,
			'message'  => $msg[ $c['phase'] ],
		);
	}
}
