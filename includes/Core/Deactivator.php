<?php
/**
 * Deactivation.
 *
 * @package Helix
 */

namespace Helix\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Clears scheduled events. Data is kept.
 */
final class Deactivator {

	/**
	 * Deactivation hook.
	 *
	 * @param bool $network_wide Network deactivation.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			$offset = 0;
			do {
				$ids = get_sites(
					array(
						'fields' => 'ids',
						'number' => 100,
						'offset' => $offset,
					)
				);
				foreach ( $ids as $id ) {
					switch_to_blog( (int) $id );
					self::clear_cron();
					restore_current_blog();
				}
				$offset += 100;
				$batch   = count( $ids );
			} while ( 100 === $batch );
			return;
		}
		self::clear_cron();
	}

	/**
	 * Unschedule every helix_* cron hook on the current site.
	 *
	 * @return void
	 */
	public static function clear_cron() {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$hooks = array();
		foreach ( (array) $crons as $events ) {
			foreach ( (array) $events as $hook => $unused ) {
				if ( 0 === strpos( (string) $hook, 'helix_' ) ) {
					$hooks[ $hook ] = true;
				}
			}
		}
		foreach ( array_keys( $hooks ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}
}
