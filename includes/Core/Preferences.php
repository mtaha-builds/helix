<?php
/**
 * Per-user Helix preferences (hlx_prefs), so Helix never writes to user meta.
 *
 * @package Helix
 */

namespace Helix\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Keys: onboarding_done (bool), theme (auto|light|dark), dismissed_tips (string[]),
 * density (comfortable|compact), pinned (string[] of paths), extra (free-form object, max 8 KB).
 */
final class Preferences {

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'onboarding_done' => false,
			'theme'           => 'auto',
			'dismissed_tips'  => array(),
			'density'         => 'comfortable',
			'pinned'          => array(),
			'extra'           => array(),
		);
	}

	/**
	 * Get preferences.
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public static function get( $user_id ) {
		global $wpdb;
		$table = Schema::table( 'prefs' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$raw  = $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$table} WHERE user_id = %d", (int) $user_id ) );
		$data = json_decode( (string) $raw, true );
		return self::sanitize( is_array( $data ) ? $data : array(), self::defaults() );
	}

	/**
	 * Partial update.
	 *
	 * @param int   $user_id User.
	 * @param array $values  Values.
	 * @return array New preferences.
	 */
	public static function update( $user_id, array $values ) {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return self::defaults();
		}
		$new = self::sanitize( $values, self::get( $user_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->replace(
			Schema::table( 'prefs' ),
			array(
				'user_id'    => $user_id,
				'data'       => wp_json_encode( $new ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s' )
		);
		return $new;
	}

	/**
	 * Sanitize values over a base.
	 *
	 * @param array $values Values.
	 * @param array $base   Base.
	 * @return array
	 */
	private static function sanitize( array $values, array $base ) {
		$out = $base;
		if ( array_key_exists( 'onboarding_done', $values ) ) {
			$out['onboarding_done'] = (bool) $values['onboarding_done'];
		}
		if ( isset( $values['theme'] ) && in_array( $values['theme'], array( 'auto', 'light', 'dark' ), true ) ) {
			$out['theme'] = $values['theme'];
		}
		if ( isset( $values['density'] ) && in_array( $values['density'], array( 'comfortable', 'compact' ), true ) ) {
			$out['density'] = $values['density'];
		}
		foreach ( array( 'dismissed_tips', 'pinned' ) as $key ) {
			if ( isset( $values[ $key ] ) && is_array( $values[ $key ] ) ) {
				$list        = array_map( 'sanitize_text_field', array_filter( $values[ $key ], 'is_scalar' ) );
				$out[ $key ] = array_slice( array_values( array_unique( $list ) ), 0, 200 );
			}
		}
		if ( isset( $values['extra'] ) && is_array( $values['extra'] ) ) {
			$extra = map_deep( $values['extra'], 'sanitize_text_field' );
			if ( strlen( (string) wp_json_encode( $extra ) ) <= 8192 ) {
				$out['extra'] = $extra;
			}
		}
		return $out;
	}
}
