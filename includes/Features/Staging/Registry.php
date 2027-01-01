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
	 * No cap at all on the number of staging copies. Kept only because
	 * existing call sites reference the constant; its value is PHP_INT_MAX so
	 * any code that still compares against it is effectively unbounded.
	 *
	 * @deprecated 2.0.0 No replacement; there is no Helix-imposed limit.
	 */
	const MAX_SITES = PHP_INT_MAX;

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
	 * First free table prefix `hlxstg<N>_` not already taken by a staging
	 * record, by an orphaned Helix table in the database, or by the live
	 * site's own prefix.
	 *
	 * No artificial limit on N: the loop walks forward and returns the
	 * first unused prefix. Exit conditions:
	 *
	 *  - `SHOW TABLES` fails (database error): returns '' so Builder::start
	 *    can surface a clear error through WP_Error rather than looping
	 *    forever on a transient DB problem.
	 *  - `$wpdb` is not available: returns '' for the same reason.
	 *  - Counter overflow of PHP_INT_MAX: returns '' (safety net, not
	 *    reachable in practice).
	 *
	 * A truthy `SHOW TABLES` result means an orphaned set of staging tables
	 * still exists with that prefix even though the registry does not list
	 * the copy (for example, a deletion that removed the record but not the
	 * tables). The loop skips such prefixes and tries the next N; it never
	 * hands back a prefix that is already backed by real tables.
	 *
	 * @return string '' only on database error or counter overflow.
	 */
	public static function free_prefix() {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return '';
		}
		$used = array();
		foreach ( self::sites() as $s ) {
			$used[] = isset( $s['prefix'] ) ? (string) $s['prefix'] : '';
		}
		for ( $n = 1; $n < PHP_INT_MAX; $n++ ) {
			$p = 'hlxstg' . $n . '_';
			if ( in_array( $p, $used, true ) || 0 === strpos( $wpdb->prefix, $p ) ) {
				continue;
			}
			$prev_error    = isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '';
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$exists           = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $p ) . '%' ) );
			$after_error      = isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '';
			// Restore any prior error context so we do not hide unrelated errors.
			$wpdb->last_error = '' !== $after_error ? $after_error : $prev_error;
			if ( '' !== $after_error ) {
				// Database is not answering reliably — bail out so the caller
				// can show the operator a specific error instead of silently
				// looping forever.
				return '';
			}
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
