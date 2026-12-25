<?php
/**
 * Shield storage: security events, rate counters, lockouts.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * All queries are prepared. Tables are small and pruned daily.
 */
final class Store {

	/**
	 * Hard cap on stored events (oldest removed first).
	 */
	const MAX_EVENTS = 50000;

	/**
	 * Max events stored per IP per hour (the request is still blocked; only logging is skipped).
	 */
	const MAX_PER_IP_HOUR = 300;

	/**
	 * Event kinds.
	 */
	const KINDS = array( 'firewall', 'rate', 'login', 'lockout', 'twofa', 'captcha', 'admin' );

	/**
	 * Event actions.
	 */
	const ACTIONS = array( 'blocked', 'logged', 'failed', 'success', 'locked', 'released', 'changed' );

	/**
	 * Whether the tables exist (cached per request).
	 *
	 * @var bool|null
	 */
	private static $ready = null;

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public static function schema() {
		return array(
			'CREATE TABLE {prefix}shield_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  ip varchar(45) NOT NULL DEFAULT \'\',
  kind varchar(20) NOT NULL DEFAULT \'firewall\',
  rule varchar(40) NOT NULL DEFAULT \'\',
  action varchar(12) NOT NULL DEFAULT \'logged\',
  method varchar(10) NOT NULL DEFAULT \'\',
  uri varchar(255) NOT NULL DEFAULT \'\',
  ua varchar(255) NOT NULL DEFAULT \'\',
  user_login varchar(60) NOT NULL DEFAULT \'\',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  detail varchar(255) NOT NULL DEFAULT \'\',
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY ip_created (ip,created_at),
  KEY kind_action (kind,action,created_at)
) {charset};',
			'CREATE TABLE {prefix}shield_rate (
  bucket char(32) NOT NULL DEFAULT \'\',
  scope varchar(20) NOT NULL DEFAULT \'\',
  ip varchar(45) NOT NULL DEFAULT \'\',
  hits int(10) unsigned NOT NULL DEFAULT 0,
  expires_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (bucket),
  KEY expires_at (expires_at)
) {charset};',
			'CREATE TABLE {prefix}shield_lockouts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ip varchar(45) NOT NULL DEFAULT \'\',
  scope varchar(20) NOT NULL DEFAULT \'login\',
  reason varchar(80) NOT NULL DEFAULT \'\',
  strike smallint(5) unsigned NOT NULL DEFAULT 1,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  until_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  released tinyint(1) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY ip_until (ip,until_at),
  KEY until_at (until_at)
) {charset};',
		);
	}

	/**
	 * Table name.
	 *
	 * @param string $name events|rate|lockouts.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_shield_' . $name;
	}

	/**
	 * Tables exist.
	 *
	 * @return bool
	 */
	public static function ready() {
		if ( null === self::$ready ) {
			global $wpdb;
			$t           = self::table( 'events' );
			self::$ready = $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! self::$ready && is_admin() && class_exists( '\Helix\Features\FeatureRegistry' ) && ! get_transient( 'helix_shield_install_tried' ) ) {
				set_transient( 'helix_shield_install_tried', 1, HOUR_IN_SECONDS ); // At most one forced install per hour if it keeps failing.
				\Helix\Features\FeatureRegistry::maybe_install( true );
				self::$ready = $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
		return self::$ready;
	}

	/**
	 * Record an event. Returns the id (0 when skipped).
	 *
	 * @param array $e kind, rule, action, ip, user_login, user_id, detail (+ request fields filled in).
	 * @return int
	 */
	public static function log( array $e ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		$ip = isset( $e['ip'] ) ? (string) $e['ip'] : '';
		if ( '' !== $ip && self::count_ip_since( $ip, 3600 ) >= self::MAX_PER_IP_HOUR ) {
			return 0;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$row = array(
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'ip'         => substr( $ip, 0, 45 ),
			'kind'       => in_array( $e['kind'], self::KINDS, true ) ? $e['kind'] : 'firewall',
			'rule'       => substr( sanitize_key( isset( $e['rule'] ) ? $e['rule'] : '' ), 0, 40 ),
			'action'     => in_array( $e['action'], self::ACTIONS, true ) ? $e['action'] : 'logged',
			'method'     => substr( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '', 0, 10 ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'uri'        => self::clip( self::redact_uri( $uri ), 255 ),
			'ua'         => self::clip( isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '', 255 ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'user_login' => self::clip( sanitize_user( isset( $e['user_login'] ) ? (string) $e['user_login'] : '', true ), 60 ),
			'user_id'    => isset( $e['user_id'] ) ? (int) $e['user_id'] : 0,
			'detail'     => self::clip( sanitize_text_field( isset( $e['detail'] ) ? (string) $e['detail'] : '' ), 255 ),
		);
		$ok = $wpdb->insert( self::table( 'events' ), $row, array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Remove secrets from a logged URI (passwords, tokens, keys, nonces).
	 *
	 * @param string $uri URI.
	 * @return string
	 */
	public static function redact_uri( $uri ) {
		return preg_replace( '/([?&](?:pwd|pass|password|token|key|secret|nonce|_wpnonce|hlx_t|helix_shield_recovery|code|auth)[^=&]*=)[^&#]*/i', '$1[redacted]', (string) $uri );
	}

	/**
	 * Multibyte-safe clip.
	 *
	 * @param string $text Text.
	 * @param int    $len  Length.
	 * @return string
	 */
	public static function clip( $text, $len ) {
		$text = (string) $text;
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $len ) : substr( $text, 0, $len );
	}

	/**
	 * Events from one IP in the last N seconds.
	 *
	 * @param string $ip      IP.
	 * @param int    $seconds Seconds.
	 * @return int
	 */
	public static function count_ip_since( $ip, $seconds ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table( 'events' ) . ' WHERE ip = %s AND created_at >= %s', $ip, gmdate( 'Y-m-d H:i:s', time() - (int) $seconds ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Count events by kind/action (and optional ip) since N seconds.
	 *
	 * @param string $kind    Kind.
	 * @param string $action  Action.
	 * @param int    $seconds Seconds.
	 * @param string $ip      IP ('' = any).
	 * @return int
	 */
	public static function count( $kind, $action, $seconds, $ip = '' ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $seconds );
		if ( '' !== $ip ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table( 'events' ) . ' WHERE ip = %s AND kind = %s AND action = %s AND created_at >= %s', $ip, $kind, $action, $since ) ); // phpcs:ignore WordPress.DB
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table( 'events' ) . ' WHERE kind = %s AND action = %s AND created_at >= %s', $kind, $action, $since ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Distinct IPs with failed logins since N seconds.
	 *
	 * @param int $seconds Seconds.
	 * @return int
	 */
	public static function failed_login_ips( $seconds ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT ip) FROM ' . self::table( 'events' ) . ' WHERE kind = %s AND action = %s AND created_at >= %s', 'login', 'failed', gmdate( 'Y-m-d H:i:s', time() - (int) $seconds ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Blocked / logged / failed-login counts per UTC day for the last N days (oldest first).
	 *
	 * @param int $days Days.
	 * @return array [ { date, blocked, logged, failed_logins } ]
	 */
	public static function daily( $days = 14 ) {
		global $wpdb;
		$out   = array();
		$start = strtotime( gmdate( 'Y-m-d 00:00:00', time() - ( $days - 1 ) * DAY_IN_SECONDS ) );
		for ( $i = 0; $i < $days; $i++ ) {
			$d         = gmdate( 'Y-m-d', $start + $i * DAY_IN_SECONDS );
			$out[ $d ] = array(
				'date'          => $d,
				'blocked'       => 0,
				'logged'        => 0,
				'failed_logins' => 0,
			);
		}
		if ( ! self::ready() ) {
			return array_values( $out );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT DATE(created_at) AS d, kind, action, COUNT(*) AS n FROM ' . self::table( 'events' ) . ' WHERE created_at >= %s GROUP BY d, kind, action', gmdate( 'Y-m-d H:i:s', $start ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $r ) {
			if ( ! isset( $out[ $r['d'] ] ) ) {
				continue;
			}
			if ( 'blocked' === $r['action'] ) {
				$out[ $r['d'] ]['blocked'] += (int) $r['n'];
			} elseif ( 'logged' === $r['action'] ) {
				$out[ $r['d'] ]['logged'] += (int) $r['n'];
			} elseif ( 'login' === $r['kind'] && 'failed' === $r['action'] ) {
				$out[ $r['d'] ]['failed_logins'] += (int) $r['n'];
			}
		}
		return array_values( $out );
	}

	/**
	 * Top rules and IPs over N days.
	 *
	 * @param int $days Days.
	 * @return array { rules: [ {rule, n} ], ips: [ {ip, n} ] }
	 */
	public static function top( $days = 7 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return array(
				'rules' => array(),
				'ips'   => array(),
			);
		}
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$t     = self::table( 'events' );
		$rules = $wpdb->get_results( $wpdb->prepare( "SELECT rule, COUNT(*) AS n FROM {$t} WHERE created_at >= %s AND action IN ('blocked','logged') GROUP BY rule ORDER BY n DESC LIMIT 8", $since ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$ips   = $wpdb->get_results( $wpdb->prepare( "SELECT ip, COUNT(*) AS n FROM {$t} WHERE created_at >= %s AND action IN ('blocked','logged','failed') AND ip <> '' GROUP BY ip ORDER BY n DESC LIMIT 8", $since ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array(
			'rules' => array_map(
				static function ( $r ) {
					return array(
						'rule' => (string) $r['rule'],
						'n'    => (int) $r['n'],
					);
				},
				(array) $rules
			),
			'ips'   => array_map(
				static function ( $r ) {
					return array(
						'ip' => (string) $r['ip'],
						'n'  => (int) $r['n'],
					);
				},
				(array) $ips
			),
		);
	}

	/**
	 * Query events.
	 *
	 * @param array $args kind, action, rule, ip, q, since (days), page, per_page.
	 * @return array [ items, total ]
	 */
	public static function query( array $args ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return array( array(), 0 );
		}
		$where  = array( '1=1' );
		$params = array();
		foreach ( array( 'kind', 'action', 'rule', 'ip' ) as $k ) {
			if ( ! empty( $args[ $k ] ) ) {
				$vals = array_slice( array_filter( (array) $args[ $k ] ), 0, 10 );
				if ( $vals ) {
					$where[] = $k . ' IN (' . implode( ',', array_fill( 0, count( $vals ), '%s' ) ) . ')';
					$params  = array_merge( $params, $vals );
				}
			}
		}
		if ( ! empty( $args['since'] ) ) {
			$where[]  = 'created_at >= %s';
			$params[] = gmdate( 'Y-m-d H:i:s', time() - (int) $args['since'] * DAY_IN_SECONDS );
		}
		if ( ! empty( $args['q'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['q'] ) . '%';
			$where[]  = '(uri LIKE %s OR ua LIKE %s OR user_login LIKE %s OR detail LIKE %s OR ip LIKE %s)';
			$params   = array_merge( $params, array( $like, $like, $like, $like, $like ) );
		}
		$per   = max( 1, min( 100, isset( $args['per_page'] ) ? (int) $args['per_page'] : 25 ) );
		$page  = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		$sql_w = implode( ' AND ', $where );
		$t     = self::table( 'events' );
		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$sql_w}", $params ) : "SELECT COUNT(*) FROM {$t} WHERE {$sql_w}" ); // phpcs:ignore WordPress.DB
		$p2    = array_merge( $params, array( $per, ( $page - 1 ) * $per ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$sql_w} ORDER BY id DESC LIMIT %d OFFSET %d", $p2 ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array( array_map( array( __CLASS__, 'shape' ), (array) $rows ), $total );
	}

	/**
	 * API shape of an event row.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function shape( $r ) {
		return array(
			'id'         => (int) $r['id'],
			'ref'        => sprintf( 'HLX-SEC-%06d', (int) $r['id'] ),
			'created_at' => mysql2date( 'c', $r['created_at'] . '+00:00', false ),
			'ip'         => (string) $r['ip'],
			'kind'       => (string) $r['kind'],
			'rule'       => (string) $r['rule'],
			'action'     => (string) $r['action'],
			'method'     => (string) $r['method'],
			'uri'        => (string) $r['uri'],
			'ua'         => (string) $r['ua'],
			'user_login' => (string) $r['user_login'],
			'user_id'    => (int) $r['user_id'],
			'detail'     => (string) $r['detail'],
		);
	}

	/**
	 * Count a hit in a fixed 60-second window and return the hits so far in it.
	 *
	 * @param string $scope Scope.
	 * @param string $ip    IP.
	 * @return int
	 */
	public static function hit( $scope, $ip ) {
		global $wpdb;
		if ( ! self::ready() || '' === $ip ) {
			return 0;
		}
		$win    = intdiv( time(), 60 );
		$bucket = md5( $scope . '|' . $ip . '|' . $win );
		$t      = self::table( 'rate' );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (bucket, scope, ip, hits, expires_at) VALUES (%s, %s, %s, 1, %d) ON DUPLICATE KEY UPDATE hits = hits + 1", $bucket, $scope, $ip, ( $win + 2 ) * 60 ) ); // phpcs:ignore WordPress.DB
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT hits FROM {$t} WHERE bucket = %s", $bucket ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Active lockout for an IP and scope (null when none).
	 *
	 * @param string $ip    IP.
	 * @param string $scope login|rate.
	 * @return array|null
	 */
	public static function active_lockout( $ip, $scope ) {
		global $wpdb;
		if ( ! self::ready() || '' === $ip ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'lockouts' ) . ' WHERE ip = %s AND scope = %s AND released = 0 AND until_at > %s ORDER BY until_at DESC LIMIT 1', $ip, $scope, gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ? $row : null;
	}

	/**
	 * Lockouts of an IP in the last N seconds (for progressive durations).
	 *
	 * @param string $ip      IP.
	 * @param string $scope   Scope.
	 * @param int    $seconds Seconds.
	 * @return int
	 */
	public static function recent_lockouts( $ip, $scope, $seconds ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table( 'lockouts' ) . ' WHERE ip = %s AND scope = %s AND created_at >= %s', $ip, $scope, gmdate( 'Y-m-d H:i:s', time() - (int) $seconds ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Create a lockout.
	 *
	 * @param string $ip      IP.
	 * @param string $scope   Scope.
	 * @param int    $minutes Minutes.
	 * @param string $reason  Reason.
	 * @param int    $strike  Strike number.
	 * @return int
	 */
	public static function lock( $ip, $scope, $minutes, $reason, $strike = 1 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table( 'lockouts' ),
			array(
				'ip'         => substr( $ip, 0, 45 ),
				'scope'      => $scope,
				'reason'     => substr( sanitize_text_field( $reason ), 0, 80 ),
				'strike'     => max( 1, (int) $strike ),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'until_at'   => gmdate( 'Y-m-d H:i:s', time() + max( 1, (int) $minutes ) * MINUTE_IN_SECONDS ),
				'released'   => 0,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%d' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Active lockouts (for the UI).
	 *
	 * @return array
	 */
	public static function lockouts() {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'lockouts' ) . ' WHERE released = 0 AND until_at > %s ORDER BY until_at DESC LIMIT 200', gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_map(
			static function ( $r ) {
				return array(
					'id'         => (int) $r['id'],
					'ip'         => (string) $r['ip'],
					'scope'      => (string) $r['scope'],
					'reason'     => (string) $r['reason'],
					'strike'     => (int) $r['strike'],
					'created_at' => mysql2date( 'c', $r['created_at'] . '+00:00', false ),
					'until'      => mysql2date( 'c', $r['until_at'] . '+00:00', false ),
				);
			},
			(array) $rows
		);
	}

	/**
	 * Release lockouts by ids, by IP, or all.
	 *
	 * @param int[]  $ids IDs.
	 * @param string $ip  IP.
	 * @param bool   $all All.
	 * @return int Released count.
	 */
	public static function release( array $ids = array(), $ip = '', $all = false ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		$t = self::table( 'lockouts' );
		if ( $all ) {
			return (int) $wpdb->query( "UPDATE {$t} SET released = 1 WHERE released = 0" ); // phpcs:ignore WordPress.DB
		}
		if ( '' !== $ip ) {
			return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET released = 1 WHERE released = 0 AND ip = %s", $ip ) ); // phpcs:ignore WordPress.DB
		}
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET released = 1 WHERE released = 0 AND id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Daily cleanup: old events, expired counters, lockouts older than 7 days.
	 *
	 * @return void
	 */
	public static function cleanup() {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		$cfg  = Feature::config();
		$days = max( 1, min( 365, (int) $cfg['retention_days'] ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'events' ) . ' WHERE created_at < %s LIMIT 20000', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'rate' ) . ' WHERE expires_at < %d', time() ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'lockouts' ) . ' WHERE until_at < %s', gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		$max = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . self::table( 'events' ) ); // phpcs:ignore WordPress.DB
		if ( $max > self::MAX_EVENTS ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'events' ) . ' WHERE id <= %d LIMIT 50000', $max - self::MAX_EVENTS ) ); // phpcs:ignore WordPress.DB
		}
	}
}
