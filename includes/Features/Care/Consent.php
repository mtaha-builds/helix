<?php
/**
 * Consent records: storage, anonymisation, export and retention.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

defined( 'ABSPATH' ) || exit;

/**
 * One row per choice. No raw IP is ever stored: the address is truncated (IPv4 /24, IPv6 /48)
 * and then HMAC-hashed with a per-site salt, which is enough to show a choice was made from
 * a network without identifying the person.
 */
class Consent {

	const SALT_OPTION = 'helix_care_consent_salt';
	const CATEGORIES  = array( 'preferences', 'statistics', 'marketing' );

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_care_consent';
	}

	/**
	 * Salt (created once).
	 *
	 * @return string
	 */
	public static function salt() {
		$salt = (string) get_option( self::SALT_OPTION, '' );
		if ( strlen( $salt ) < 32 ) {
			$salt = bin2hex( random_bytes( 32 ) );
			update_option( self::SALT_OPTION, $salt, false );
		}
		return $salt;
	}

	/**
	 * Truncate an IP address (pure).
	 *
	 * @param string $ip IP.
	 * @return string
	 */
	public static function anonymise_ip( $ip ) {
		$ip = trim( (string) $ip );
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$p    = explode( '.', $ip );
			$p[3] = '0';
			return implode( '.', $p );
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$bin = inet_pton( $ip );
			if ( false === $bin ) {
				return '';
			}
			$bin = substr( $bin, 0, 6 ) . str_repeat( "\0", 10 );
			return (string) inet_ntop( $bin );
		}
		return '';
	}

	/**
	 * Hash of the truncated IP.
	 *
	 * @param string $ip   IP.
	 * @param string $salt Salt.
	 * @return string
	 */
	public static function ip_hash( $ip, $salt ) {
		$anon = self::anonymise_ip( $ip );
		return '' === $anon ? '' : hash_hmac( 'sha256', $anon, $salt );
	}

	/**
	 * Browser family from a user agent (pure, coarse on purpose).
	 *
	 * @param string $ua User agent.
	 * @return string
	 */
	public static function ua_family( $ua ) {
		$ua = (string) $ua;
		if ( '' === $ua ) {
			return 'Unknown';
		}
		if ( preg_match( '/bot|crawl|spider|slurp|headless|lighthouse/i', $ua ) ) {
			return 'Bot';
		}
		$mobile = (bool) preg_match( '/Mobile|Android|iPhone|iPad/i', $ua );
		$name   = 'Other';
		if ( false !== strpos( $ua, 'Edg/' ) ) {
			$name = 'Edge';
		} elseif ( false !== strpos( $ua, 'OPR/' ) ) {
			$name = 'Opera';
		} elseif ( false !== strpos( $ua, 'SamsungBrowser' ) ) {
			$name = 'Samsung Internet';
		} elseif ( false !== strpos( $ua, 'Firefox/' ) || false !== strpos( $ua, 'FxiOS' ) ) {
			$name = 'Firefox';
		} elseif ( false !== strpos( $ua, 'Chrome/' ) || false !== strpos( $ua, 'CriOS' ) ) {
			$name = 'Chrome';
		} elseif ( false !== strpos( $ua, 'Safari/' ) ) {
			$name = 'Safari';
		}
		return $name . ( $mobile ? ' (mobile)' : '' );
	}

	/**
	 * Visitor IP (REMOTE_ADDR only: forwarded headers can be forged).
	 *
	 * @return string
	 */
	private static function remote_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/**
	 * Record a choice from the public banner.
	 *
	 * @param array $in consent_id, choice, categories[], version, gpc.
	 * @return true|\WP_Error
	 */
	public static function record( array $in ) {
		global $wpdb;
		$f = Feature::instance();
		if ( ! $f || ! $f->setting( 'banner_enabled', false ) ) {
			return new \WP_Error( 'care_consent_off', 'Consent banner is off.', array( 'status' => 404 ) );
		}
		if ( ! $f->setting( 'log_consent', true ) ) {
			return true;
		}
		$salt = self::salt();
		$hash = self::ip_hash( self::remote_ip(), $salt );
		// Rate limit: 20 records per network per hour.
		$key = 'helix_care_rl_' . substr( $hash ? $hash : 'none', 0, 20 );
		$n   = (int) get_transient( $key );
		if ( $n >= 20 ) {
			return new \WP_Error( 'care_rate', 'Too many requests.', array( 'status' => 429 ) );
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );

		$id = isset( $in['consent_id'] ) ? strtolower( (string) $in['consent_id'] ) : '';
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
			return new \WP_Error( 'care_consent_id', 'Bad consent id.', array( 'status' => 400 ) );
		}
		$choice = isset( $in['choice'] ) && in_array( $in['choice'], array( 'all', 'necessary', 'custom', 'optout', 'optin' ), true ) ? $in['choice'] : 'custom';
		$cats   = array();
		if ( isset( $in['categories'] ) && is_array( $in['categories'] ) ) {
			foreach ( $in['categories'] as $c ) {
				if ( in_array( $c, self::CATEGORIES, true ) ) {
					$cats[] = $c;
				}
			}
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$wpdb->insert(
			self::table(),
			array(
				'consent_id'     => $id,
				'choice'         => $choice,
				'categories'     => implode( ',', array_unique( $cats ) ),
				'mode'           => 'ccpa' === $f->setting( 'banner_mode', 'gdpr' ) ? 'ccpa' : 'gdpr',
				'banner_version' => max( 1, min( 65535, isset( $in['version'] ) ? (int) $in['version'] : 1 ) ),
				'ip_hash'        => $hash,
				'ua_family'      => self::ua_family( $ua ),
				'gpc'            => ! empty( $in['gpc'] ) ? 1 : 0,
				'created_at'     => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return true;
	}

	/**
	 * Paged records.
	 *
	 * @param array $q page, per_page, choice, q (consent id).
	 * @return array [ rows, total ]
	 */
	public static function query( array $q ) {
		global $wpdb;
		$t     = self::table();
		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $q['choice'] ) ) {
			$where[] = 'choice = %s';
			$args[]  = (string) $q['choice'];
		}
		if ( ! empty( $q['q'] ) ) {
			$where[] = 'consent_id LIKE %s';
			$args[]  = $wpdb->esc_like( strtolower( (string) $q['q'] ) ) . '%';
		}
		$w     = implode( ' AND ', $where );
		$per   = max( 1, min( 200, isset( $q['per_page'] ) ? (int) $q['per_page'] : 25 ) );
		$page  = max( 1, isset( $q['page'] ) ? (int) $q['page'] : 1 );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$w}", $args ) ) : $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$w} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $args, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A );
		// phpcs:enable
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = self::shape( $r );
		}
		return array( $out, $total );
	}

	/**
	 * Row for API/CSV.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function shape( array $r ) {
		return array(
			'id'             => (int) $r['id'],
			'consent_id'     => $r['consent_id'],
			'choice'         => $r['choice'],
			'categories'     => '' === $r['categories'] ? array() : explode( ',', $r['categories'] ),
			'mode'           => $r['mode'],
			'banner_version' => (int) $r['banner_version'],
			'ip_hash'        => substr( (string) $r['ip_hash'], 0, 16 ),
			'ua_family'      => $r['ua_family'],
			'gpc'            => (bool) $r['gpc'],
			'created_at'     => mysql_to_rfc3339( $r['created_at'] ),
		);
	}

	/**
	 * Summary for the last 30 days.
	 *
	 * @return array
	 */
	public static function summary() {
		global $wpdb;
		$t     = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$out   = array(
			'total'     => 0,
			'all'       => 0,
			'necessary' => 0,
			'custom'    => 0,
			'optout'    => 0,
			'optin'     => 0,
		);
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT choice, COUNT(*) AS n FROM {$t} WHERE created_at >= %s GROUP BY choice", $since ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( isset( $out[ $r['choice'] ] ) ) {
				$out[ $r['choice'] ] = (int) $r['n'];
			}
			$out['total'] += (int) $r['n'];
		}
		return $out;
	}

	/**
	 * CSV of every record (streamed in batches).
	 *
	 * @return string
	 */
	public static function csv() {
		global $wpdb;
		$t    = self::table();
		$fh   = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fputcsv( $fh, array( 'time_utc', 'consent_id', 'choice', 'categories', 'mode', 'banner_version', 'network_hash', 'browser', 'gpc' ) );
		$last = 0;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE id > %d ORDER BY id ASC LIMIT 1000", $last ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $rows as $r ) {
				$last = (int) $r['id'];
				fputcsv( $fh, array( $r['created_at'], $r['consent_id'], $r['choice'], $r['categories'], $r['mode'], $r['banner_version'], substr( (string) $r['ip_hash'], 0, 16 ), $r['ua_family'], $r['gpc'] ) );
			}
		} while ( count( $rows ) === 1000 );
		rewind( $fh );
		$csv = (string) stream_get_contents( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $csv;
	}

	/**
	 * Daily cron: drop records older than the retention setting.
	 *
	 * @return void
	 */
	public static function prune_cron() {
		global $wpdb;
		$f = Feature::instance();
		if ( ! $f ) {
			return;
		}
		$days = max( 30, min( 3650, (int) $f->setting( 'consent_retention', 365 ) ) );
		$t    = self::table();
		if ( $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE created_at < %s LIMIT 5000", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
