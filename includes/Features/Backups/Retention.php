<?php
/**
 * Keep-N retention for local and remote copies.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Only archives Helix created are touched. Safety backups (taken before a restore) keep the
 * newest two. A record is removed only when no copy is left anywhere.
 */
final class Retention {

	const KEEP_SAFETY = 2;

	/**
	 * Apply.
	 *
	 * @param array $settings Feature settings.
	 * @return array { local_deleted, remote_deleted }
	 */
	public static function apply( array $settings ) {
		$keep_local  = max( 1, (int) $settings['keep_local'] );
		$keep_remote = max( 1, (int) $settings['keep_remote'] );
		$out         = array(
			'local_deleted'  => 0,
			'remote_deleted' => 0,
		);

		$i = 0;
		foreach ( Archives::complete( 'regular' ) as $row ) {
			if ( empty( Archives::local_files( $row ) ) ) {
				continue;
			}
			++$i;
			if ( $i > $keep_local ) {
				Storage::delete_archive( $row['uid'] );
				++$out['local_deleted'];
				self::maybe_forget( $row );
			}
		}

		$per_dest = array();
		foreach ( Archives::complete( 'regular' ) as $row ) {
			foreach ( $row['remote'] as $dest => $info ) {
				if ( empty( $info['status'] ) || 'uploaded' !== $info['status'] ) {
					continue;
				}
				$per_dest[ $dest ] = isset( $per_dest[ $dest ] ) ? $per_dest[ $dest ] + 1 : 1;
				if ( $per_dest[ $dest ] <= $keep_remote || ! Destinations::get( $dest ) ) {
					continue;
				}
				$driver = Destinations::driver( $dest );
				if ( is_wp_error( $driver ) ) {
					continue;
				}
				$site = isset( $info['site'] ) ? (string) $info['site'] : '';
				$keys = array();
				foreach ( isset( $row['manifest']['files'] ) ? (array) $row['manifest']['files'] : array() as $f ) {
					$keys[] = $driver->key( $row['uid'], $f['name'], $site );
				}
				$keys[] = $driver->key( $row['uid'], 'manifest.json', $site );
				$driver->delete( $keys );
				$row['remote'][ $dest ]['status'] = 'deleted';
				Archives::update( $row['id'], array( 'remote' => $row['remote'] ) );
				++$out['remote_deleted'];
				self::maybe_forget( Archives::get( $row['id'] ) );
			}
		}

		$i = 0;
		foreach ( Archives::complete( 'safety' ) as $row ) {
			++$i;
			if ( $i > self::KEEP_SAFETY ) {
				Storage::delete_archive( $row['uid'] );
				Archives::delete( $row['id'] );
			}
		}

		// Failed and cancelled records older than 30 days.
		global $wpdb;
		$t = Archives::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$old = $wpdb->get_col( $wpdb->prepare( "SELECT uid FROM {$t} WHERE status IN ('failed','cancelled') AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		foreach ( (array) $old as $uid ) {
			Storage::delete_archive( $uid );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE status IN ('failed','cancelled') AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		return $out;
	}

	/**
	 * Forget a record when no copy is left.
	 *
	 * @param array|null $row Row.
	 * @return void
	 */
	private static function maybe_forget( $row ) {
		if ( ! $row || ! empty( Archives::local_files( $row ) ) ) {
			return;
		}
		foreach ( $row['remote'] as $info ) {
			if ( isset( $info['status'] ) && 'uploaded' === $info['status'] ) {
				return;
			}
		}
		Archives::delete( $row['id'] );
	}
}
