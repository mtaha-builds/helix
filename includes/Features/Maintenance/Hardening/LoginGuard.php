<?php
/**
 * Limit login attempts (hashed addresses, temporary lockouts, admin unlock).
 *
 * @package Helix
 */

namespace Helix\Features\Maintenance\Hardening;

use Helix\Core\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Raw IP addresses are never stored: rows are keyed by an HMAC of the address with this site's
 * auth salt, so the value cannot be reversed or compared across sites.
 *
 * Lockout escape: add define( 'HELIX_DISABLE_LOGIN_GUARD', true ); to wp-config.php, or rename
 * the plugin folder, or wait for the lockout to end.
 */
final class LoginGuard {

	/**
	 * Default settings.
	 */
	const DEFAULTS = array(
		'attempts' => 5,
		'window'   => 15,
		'lockout'  => 20,
	);

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_login_guard';
	}

	/**
	 * CREATE TABLE (contract tokens).
	 *
	 * @return string
	 */
	public static function schema() {
		return 'CREATE TABLE {prefix}login_guard (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ip_hash char(64) NOT NULL,
  failures int(10) unsigned NOT NULL DEFAULT 0,
  window_start datetime NOT NULL,
  locked_until datetime DEFAULT NULL,
  lockouts int(10) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ip_hash (ip_hash),
  KEY locked_until (locked_until),
  KEY updated_at (updated_at)
) {charset};';
	}

	/**
	 * Whether the table exists (cached per request).
	 *
	 * @return bool
	 */
	public static function ready() {
		global $wpdb;
		static $ready = null;
		if ( null === $ready ) {
			$table = self::table();
			$ready = ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $ready;
	}

	/**
	 * Settings (sanitised).
	 *
	 * @return array
	 */
	public static function settings() {
		$state = Hardening::state();
		$s     = isset( $state['login'] ) && is_array( $state['login'] ) ? $state['login'] : array();
		return array(
			'attempts' => max( 3, min( 20, isset( $s['attempts'] ) ? (int) $s['attempts'] : self::DEFAULTS['attempts'] ) ),
			'window'   => max( 5, min( 120, isset( $s['window'] ) ? (int) $s['window'] : self::DEFAULTS['window'] ) ),
			'lockout'  => max( 5, min( 1440, isset( $s['lockout'] ) ? (int) $s['lockout'] : self::DEFAULTS['lockout'] ) ),
		);
	}

	/**
	 * Hook in (only when the rule is on).
	 *
	 * @return void
	 */
	public static function boot() {
		if ( defined( 'HELIX_DISABLE_LOGIN_GUARD' ) && HELIX_DISABLE_LOGIN_GUARD ) {
			return;
		}
		add_filter( 'authenticate', array( __CLASS__, 'authenticate' ), 99, 2 );
		add_action( 'wp_login_failed', array( __CLASS__, 'failed' ), 10, 2 );
		add_action( 'wp_login', array( __CLASS__, 'succeeded' ), 10, 0 );
	}

	/**
	 * Current visitor's hashed address, or '' when unknown.
	 *
	 * Only REMOTE_ADDR is used: forwarded headers can be forged by the visitor.
	 *
	 * @return string
	 */
	public static function current_hash() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		return hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
	}

	/**
	 * Block authentication while locked.
	 *
	 * @param \WP_User|\WP_Error|null $user     Result so far.
	 * @param string                  $username Username.
	 * @return \WP_User|\WP_Error|null
	 */
	public static function authenticate( $user, $username ) {
		if ( '' === (string) $username || ! self::ready() ) {
			return $user;
		}
		$row = self::row( self::current_hash() );
		if ( $row && $row['locked_until'] && strtotime( $row['locked_until'] . ' UTC' ) > time() ) {
			$minutes = max( 1, (int) ceil( ( strtotime( $row['locked_until'] . ' UTC' ) - time() ) / 60 ) );
			return new \WP_Error(
				'helix_login_locked',
				sprintf(
					/* translators: %d: minutes */
					_n( 'Too many failed login attempts from your network. Try again in %d minute.', 'Too many failed login attempts from your network. Try again in %d minutes.', $minutes, 'helix' ),
					$minutes
				)
			);
		}
		return $user;
	}

	/**
	 * Record a failure.
	 *
	 * @param string         $username Username.
	 * @param \WP_Error|null $error    Error (WP 5.4+).
	 * @return void
	 */
	public static function failed( $username, $error = null ) {
		global $wpdb;
		if ( ( $error instanceof \WP_Error && 'helix_login_locked' === $error->get_error_code() ) || ! self::ready() ) {
			return;
		}
		$hash = self::current_hash();
		if ( '' === $hash ) {
			return;
		}
		$s     = self::settings();
		$now   = time();
		$row   = self::row( $hash );
		$table = self::table();
		$fmt   = 'Y-m-d H:i:s';
		if ( ! $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				$table,
				array(
					'ip_hash'      => $hash,
					'failures'     => 0,
					'window_start' => gmdate( $fmt, $now ),
					'lockouts'     => 0,
					'updated_at'   => gmdate( $fmt, $now ),
				)
			);
			$row = self::row( $hash );
			if ( ! $row ) {
				return;
			}
		}
		$failures = (int) $row['failures'];
		$start    = strtotime( $row['window_start'] . ' UTC' );
		if ( $start < $now - $s['window'] * MINUTE_IN_SECONDS ) {
			$failures = 0;
			$start    = $now;
		}
		++$failures;
		$fields = array(
			'failures'     => $failures,
			'window_start' => gmdate( $fmt, $start ),
			'updated_at'   => gmdate( $fmt, $now ),
		);
		if ( $failures >= $s['attempts'] ) {
			$fields['locked_until'] = gmdate( $fmt, $now + $s['lockout'] * MINUTE_IN_SECONDS );
			$fields['failures']     = 0;
			$fields['lockouts']     = (int) $row['lockouts'] + 1;
			Events::emit(
				'maintenance.login.locked',
				'medium',
				sprintf( /* translators: %d: minutes */ __( 'Login temporarily blocked for one address after repeated failures (%d minutes)', 'helix' ), $s['lockout'] ),
				array( 'visitor' => substr( $hash, 0, 10 ) )
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( $table, $fields, array( 'id' => (int) $row['id'] ) );
		if ( 1 === wp_rand( 1, 20 ) ) {
			self::prune();
		}
	}

	/**
	 * Reset the failure count after a successful login.
	 *
	 * @return void
	 */
	public static function succeeded() {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		$hash = self::current_hash();
		if ( '' !== $hash ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->update( self::table(), array( 'failures' => 0 ), array( 'ip_hash' => $hash ) );
		}
	}

	/**
	 * One row.
	 *
	 * @param string $hash Hash.
	 * @return array|null
	 */
	private static function row( $hash ) {
		global $wpdb;
		if ( '' === $hash ) {
			return null;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE ip_hash = %s", $hash ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Delete rows idle for 7 days and not locked.
	 *
	 * @return void
	 */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		$cut   = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE updated_at < %s AND ( locked_until IS NULL OR locked_until < %s )", $cut, $now ) );
	}

	/**
	 * Recent activity for the admin screen (paged).
	 *
	 * @param int $page     Page.
	 * @param int $per_page Per page.
	 * @return array { items, total, active }
	 */
	public static function listing( $page = 1, $per_page = 20 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return array(
				'items'  => array(),
				'total'  => 0,
				'active' => 0,
				'ready'  => false,
			);
		}
		$table    = self::table();
		$per_page = max( 1, min( 100, (int) $per_page ) );
		$offset   = ( max( 1, (int) $page ) - 1 ) * $per_page;
		$now      = gmdate( 'Y-m-d H:i:s' );
		$mine     = self::current_hash();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$active = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE locked_until > %s", $now ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY (locked_until > %s) DESC, updated_at DESC LIMIT %d OFFSET %d", $now, $per_page, $offset ), ARRAY_A );
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $r ) {
			$locked  = $r['locked_until'] && strtotime( $r['locked_until'] . ' UTC' ) > time();
			$items[] = array(
				'id'           => (int) $r['id'],
				'visitor'      => substr( (string) $r['ip_hash'], 0, 10 ),
				'is_you'       => '' !== $mine && hash_equals( (string) $r['ip_hash'], $mine ),
				'failures'     => (int) $r['failures'],
				'lockouts'     => (int) $r['lockouts'],
				'locked'       => $locked,
				'locked_until' => $r['locked_until'] ? gmdate( 'c', strtotime( $r['locked_until'] . ' UTC' ) ) : null,
				'updated_at'   => gmdate( 'c', strtotime( $r['updated_at'] . ' UTC' ) ),
			);
		}
		return array(
			'items'  => $items,
			'total'  => $total,
			'active' => $active,
			'ready'  => true,
		);
	}

	/**
	 * Unlock one row (id) or all (0).
	 *
	 * @param int $id Row id or 0.
	 * @return int Rows unlocked.
	 */
	public static function unlock( $id = 0 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $id > 0 ) {
			$n = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET locked_until = NULL, failures = 0 WHERE id = %d", (int) $id ) );
		} else {
			$n = (int) $wpdb->query( "UPDATE {$table} SET locked_until = NULL, failures = 0 WHERE locked_until IS NOT NULL OR failures > 0" );
		}
		// phpcs:enable
		if ( $n ) {
			Events::emit( 'maintenance.login.unlocked', 'info', __( 'Login lockouts cleared by an administrator', 'helix' ), array( 'count' => $n ) );
		}
		return $n;
	}
}
