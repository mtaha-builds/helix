<?php
/**
 * Capability mapping.
 *
 * @package Helix
 */

namespace Helix\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Maps the helix_manage meta capability to manage_options.
 */
final class Capabilities {

	/**
	 * Plugin capability.
	 */
	const CAP = 'helix_manage';

	/**
	 * Register filters.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_cap' ), 10, 2 );
	}

	/**
	 * The primitive capability required.
	 *
	 * @return string
	 */
	public static function required() {
		$cap = ( is_multisite() && is_network_admin() ) ? 'manage_network_options' : 'manage_options';
		/**
		 * Filters the capability required to use Helix.
		 *
		 * @param string $cap Capability.
		 */
		$cap = apply_filters( 'helix_required_capability', $cap );
		if ( ! is_string( $cap ) || '' === $cap || self::CAP === $cap ) {
			$cap = 'manage_options';
		}
		return $cap;
	}

	/**
	 * Filter map_meta_cap.
	 *
	 * @param string[] $caps Primitive caps.
	 * @param string   $cap  Requested cap.
	 * @return string[]
	 */
	public static function map_meta_cap( $caps, $cap ) {
		if ( self::CAP === $cap ) {
			return array( self::required() );
		}
		return $caps;
	}

	/**
	 * Whether the current user may use Helix.
	 *
	 * @return bool
	 */
	public static function can() {
		return is_user_logged_in() && current_user_can( self::CAP );
	}
}
