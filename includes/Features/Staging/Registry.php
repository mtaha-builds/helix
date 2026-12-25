<?php
/**
 * Stored records: staging sites, pushes and the current push plan.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Options (never autoloaded): helix_staging_sites, helix_staging_pushes, helix_staging_plan.
 */
final class Registry {

	const SITES  = 'helix_staging_sites';
	const PUSHES = 'helix_staging_pushes';
	const PLAN   = 'helix_staging_plan';

	/**
	 * Upload sub-folder holding manifests, plans and push backups (web access denied).
	 */
	const DATA_DIR = 'helix-staging-data';

	/**
	 * Most staging copies at once.
	 */
	const MAX_SITES = 3;

	/**
	 * All sites keyed by name.
	 *
	 * @return array
	 */
	public static function sites() {
		$v = get_option( self::SITES, array() );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * One site.
	 *
	 * @param string $name Name.
	 * @return array|null
	 */
	public static function site( $name ) {
		$all = self::sites();
		$key = self::clean_name( $name );
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Insert or merge a site record.
	 *
	 * @param string $name   Name.
	 * @param array  $fields Fields.
	 * @return array Site.
	 */
	public static function put_site( $name, array $fields ) {
		$all          = self::sites();
		$key          = self::clean_name( $name );
		$all[ $key ]  = array_merge( isset( $all[ $key ] ) ? $all[ $key ] : array(), $fields, array( 'name' => $key ) );
		update_option( self::SITES, $all, false );
		return $all[ $key ];
	}

	/**
	 * Remove a site record.
	 *
	 * @param string $name Name.
	 * @return void
	 */
	public static function forget_site( $name ) {
		$all = self::sites();
		unset( $all[ self::clean_name( $name ) ] );
		update_option( self::SITES, $all, false );
	}

	/**
	 * Name rules: a-z, 0-9 and "-", 2–20 characters, starting with a letter.
	 *
	 * @param string $name Raw.
	 * @return string
	 */
	public static function clean_name( $name ) {
		$name = strtolower( preg_replace( '/[^a-z0-9\-]/i', '', (string) $name ) );
		return substr( trim( $name, '-' ), 0, 20 );
	}

	/**
	 * Whether a name is acceptable.
	 *
	 * @param string $name Clean name.
	 * @return bool
	 */
	public static function valid_name( $name ) {
		return (bool) preg_match( '/^[a-z][a-z0-9\-]{1,19}$/', (string) $name );
	}

	/**
	 * First free table prefix hlxstg<N>_ (N = 1..9) not used by a record or an existing table.
	 *
	 * @return string '' when none is free.
	 */
	public static function free_prefix() {
		global $wpdb;
		$used = array();
		foreach ( self::sites() as $s ) {
			$used[] = isset( $s['prefix'] ) ? $s['prefix'] : '';
		}
		for ( $n = 1; $n <= 9; $n++ ) {
			$p = 'hlxstg' . $n . '_';
			if ( in_array( $p, $used, true ) || 0 === strpos( $wpdb->prefix, $p ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $p ) . '%' ) );
			if ( ! $exists ) {
				return $p;
			}
		}
		return '';
	}

	/**
	 * Push history (newest first).
	 *
	 * @return array
	 */
	public static function pushes() {
		$v = get_option( self::PUSHES, array() );
		return is_array( $v ) ? array_values( $v ) : array();
	}

	/**
	 * One push.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function push( $id ) {
		foreach ( self::pushes() as $p ) {
			if ( (int) $p['id'] === (int) $id ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * Insert or merge a push (keeps 20).
	 *
	 * @param int   $id     Id.
	 * @param array $fields Fields.
	 * @return array
	 */
	public static function put_push( $id, array $fields ) {
		$all   = self::pushes();
		$found = false;
		foreach ( $all as $i => $p ) {
			if ( (int) $p['id'] === (int) $id ) {
				$all[ $i ] = array_merge( $p, $fields );
				$found     = $i;
				break;
			}
		}
		if ( false === $found ) {
			array_unshift( $all, array_merge( array( 'id' => (int) $id ), $fields ) );
			$found = 0;
		}
		$all = array_slice( $all, 0, 20 );
		update_option( self::PUSHES, $all, false );
		return $all[ $found ];
	}

	/**
	 * Next push id (1..99, wraps; backups of ids still kept are skipped).
	 *
	 * @return int
	 */
	public static function next_push_id() {
		$max = 0;
		foreach ( self::pushes() as $p ) {
			$max = max( $max, (int) $p['id'] );
		}
		return $max >= 99 ? 1 : $max + 1;
	}

	/**
	 * Current plan.
	 *
	 * @return array|null
	 */
	public static function plan() {
		$v = get_option( self::PLAN, null );
		return is_array( $v ) ? $v : null;
	}

	/**
	 * Save / clear the plan.
	 *
	 * @param array|null $plan Plan.
	 * @return void
	 */
	public static function set_plan( $plan ) {
		if ( null === $plan ) {
			delete_option( self::PLAN );
			return;
		}
		update_option( self::PLAN, $plan, false );
	}

	/**
	 * Data folder (protected) or WP_Error.
	 *
	 * @param string $sub Optional sub-folder (a-z0-9-).
	 * @return string|\WP_Error
	 */
	public static function data_dir( $sub = '' ) {
		$up = wp_upload_dir( null, false );
		if ( ! empty( $up['error'] ) || empty( $up['basedir'] ) ) {
			return new \WP_Error( 'helix_staging_uploads', __( 'The uploads folder is not available.', 'helix' ) );
		}
		$base = wp_normalize_path( untrailingslashit( $up['basedir'] ) . '/' . self::DATA_DIR );
		$dir  = '' === $sub ? $base : $base . '/' . preg_replace( '/[^a-z0-9\-]/', '', strtolower( $sub ) );
		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'helix_staging_mkdir', __( 'Could not create the Helix staging data folder in uploads.', 'helix' ) );
		}
		Files::protect( $base );
		Files::protect( $dir );
		return $dir;
	}
}
