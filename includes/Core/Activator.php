<?php
/**
 * Activation.
 *
 * @package Helix
 */

namespace Helix\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Creates tables and default options; network-wide aware.
 */
final class Activator {

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Network activation.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			$offset = 0;
			do {
				$ids = get_sites(
					array(
						'fields'   => 'ids',
						'number'   => 100,
						'offset'   => $offset,
						'archived' => 0,
						'deleted'  => 0,
					)
				);
				foreach ( $ids as $id ) {
					switch_to_blog( (int) $id );
					self::activate_site();
					restore_current_blog();
				}
				$offset += 100;
				$batch   = count( $ids );
			} while ( 100 === $batch );
			return;
		}
		self::activate_site();
	}

	/**
	 * Install for the current site.
	 *
	 * @return void
	 */
	public static function activate_site() {
		Schema::install();
		self::add_default_options();
		Settings::flush();
	}

	/**
	 * Add the settings option if missing (never overwrites).
	 *
	 * @return void
	 */
	public static function add_default_options() {
		if ( false === get_option( Settings::OPTION, false ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', false );
		}
	}
}
