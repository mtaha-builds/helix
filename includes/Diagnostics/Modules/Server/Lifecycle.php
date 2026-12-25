<?php
/**
 * Dated support / end-of-life tables for PHP and database servers.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Embedded lifecycle data, compared against the current date at scan time.
 *
 * The tables are static data shipped with the plugin. They are dated so that the UI can say
 * how old the reference data is; versions newer than the table are reported as "unknown"
 * (never as end of life).
 */
final class Lifecycle {

	/**
	 * Date the tables below were last reviewed (Y-m-d).
	 */
	const TABLE_DATE = '2026-12-01';

	/**
	 * WordPress recommended PHP branch (fallback when core's cached php_check is absent).
	 */
	const WP_RECOMMENDED_PHP = '8.3';

	/**
	 * WordPress recommended MySQL branch.
	 */
	const WP_RECOMMENDED_MYSQL = '8.0';

	/**
	 * WordPress recommended MariaDB branch.
	 */
	const WP_RECOMMENDED_MARIADB = '10.6';

	/**
	 * PHP branches: branch => [ active support until, security support until (EOL) ].
	 *
	 * Source: php.net supported versions / unsupported branches.
	 *
	 * @return array
	 */
	public static function php_table() {
		return array(
			'5.6' => array( '2017-01-19', '2018-12-31' ),
			'7.0' => array( '2018-01-04', '2019-01-10' ),
			'7.1' => array( '2018-12-01', '2019-12-01' ),
			'7.2' => array( '2019-11-30', '2020-11-30' ),
			'7.3' => array( '2020-12-06', '2021-12-06' ),
			'7.4' => array( '2021-11-28', '2022-11-28' ),
			'8.0' => array( '2022-11-26', '2023-11-26' ),
			'8.1' => array( '2023-11-25', '2025-12-31' ),
			'8.2' => array( '2024-12-31', '2026-12-31' ),
			'8.3' => array( '2025-12-31', '2027-12-31' ),
			'8.4' => array( '2026-12-31', '2028-12-31' ),
			'8.5' => array( '2027-12-31', '2029-12-31' ),
		);
	}

	/**
	 * Database server branches: product => branch => EOL date (Y-m-d).
	 *
	 * Sources: MySQL and MariaDB vendor lifecycle pages. Short-term MariaDB releases and MySQL
	 * innovation releases are listed with their (approximate) end dates; all of them ended
	 * before the table date.
	 *
	 * @return array
	 */
	public static function db_table() {
		return array(
			'mysql'   => array(
				'5.5' => '2018-12-31',
				'5.6' => '2021-02-28',
				'5.7' => '2023-10-31',
				'8.0' => '2026-04-30',
				'8.1' => '2023-10-25',
				'8.2' => '2024-01-16',
				'8.3' => '2024-04-30',
				'8.4' => '2032-04-30',
			),
			'mariadb' => array(
				'5.5'   => '2020-04-11',
				'10.0'  => '2019-03-31',
				'10.1'  => '2020-10-17',
				'10.2'  => '2022-05-23',
				'10.3'  => '2023-05-25',
				'10.4'  => '2024-06-18',
				'10.5'  => '2025-06-24',
				'10.6'  => '2026-07-06',
				'10.7'  => '2023-02-09',
				'10.8'  => '2023-05-20',
				'10.9'  => '2023-08-22',
				'10.10' => '2023-11-17',
				'10.11' => '2028-02-16',
				'11.0'  => '2024-06-06',
				'11.1'  => '2024-08-21',
				'11.2'  => '2024-11-21',
				'11.3'  => '2024-05-29',
				'11.4'  => '2029-05-29',
			),
		);
	}

	/**
	 * "major.minor" of a version string.
	 *
	 * @param string $version Version.
	 * @return string
	 */
	public static function branch( $version ) {
		if ( preg_match( '/^(\d+)\.(\d+)/', (string) $version, $m ) ) {
			return (int) $m[1] . '.' . (int) $m[2];
		}
		return '';
	}

	/**
	 * Support status of a PHP version at a given time.
	 *
	 * @param string $version PHP version (e.g. PHP_VERSION).
	 * @param int    $now     Unix time.
	 * @return array {branch, phase: active|security|eol|unknown_newer|unknown, active_until, eol, days_to_eol}
	 */
	public static function php_status( $version, $now ) {
		$branch = self::branch( $version );
		$table  = self::php_table();
		$out    = array(
			'branch'       => $branch,
			'phase'        => 'unknown',
			'active_until' => '',
			'eol'          => '',
			'days_to_eol'  => null,
			'table_date'   => self::TABLE_DATE,
		);
		if ( '' === $branch ) {
			return $out;
		}
		if ( isset( $table[ $branch ] ) ) {
			list( $active, $eol ) = $table[ $branch ];
			$out['active_until']  = $active;
			$out['eol']           = $eol;
			$eol_ts               = strtotime( $eol . ' 23:59:59 UTC' );
			$active_ts            = strtotime( $active . ' 23:59:59 UTC' );
			$out['days_to_eol']   = (int) floor( ( $eol_ts - $now ) / DAY_IN_SECONDS );
			if ( $now > $eol_ts ) {
				$out['phase'] = 'eol';
			} elseif ( $now > $active_ts ) {
				$out['phase'] = 'security';
			} else {
				$out['phase'] = 'active';
			}
			return $out;
		}
		$branches = array_keys( $table );
		$oldest   = reset( $branches );
		$newest   = end( $branches );
		if ( version_compare( $branch, $oldest, '<' ) ) {
			$out['phase'] = 'eol';
			$out['eol']   = '';
		} elseif ( version_compare( $branch, $newest, '>' ) ) {
			$out['phase'] = 'unknown_newer';
		}
		return $out;
	}

	/**
	 * Parse a database server version string.
	 *
	 * @param string $raw Raw server info, e.g. "10.4.32-MariaDB" or "5.5.5-10.6.12-MariaDB-log" or "8.0.36".
	 * @return array {product: mysql|mariadb, version, branch, label}
	 */
	public static function parse_db_version( $raw ) {
		$raw     = (string) $raw;
		$product = false !== stripos( $raw, 'mariadb' ) ? 'mariadb' : 'mysql';
		$version = '';
		if ( 'mariadb' === $product ) {
			// Older clients report a "5.5.5-" replication prefix in front of the real version.
			$clean = preg_replace( '/^5\.5\.5-/', '', $raw );
			if ( preg_match( '/(\d+\.\d+\.\d+)/', (string) $clean, $m ) ) {
				$version = $m[1];
			}
		} elseif ( preg_match( '/(\d+\.\d+(?:\.\d+)?)/', $raw, $m ) ) {
			$version = $m[1];
		}
		return array(
			'product' => $product,
			'version' => $version,
			'branch'  => self::branch( $version ),
			'label'   => ( 'mariadb' === $product ? 'MariaDB ' : 'MySQL ' ) . $version,
		);
	}

	/**
	 * Lifecycle status of a database server branch.
	 *
	 * @param string $product mysql|mariadb.
	 * @param string $branch  Branch.
	 * @param int    $now     Unix time.
	 * @return array {phase: supported|eol|unknown|unknown_newer, eol, days_to_eol}
	 */
	public static function db_status( $product, $branch, $now ) {
		$table = self::db_table();
		$list  = isset( $table[ $product ] ) ? $table[ $product ] : array();
		$out   = array(
			'phase'       => 'unknown',
			'eol'         => '',
			'days_to_eol' => null,
			'table_date'  => self::TABLE_DATE,
		);
		if ( '' === $branch || empty( $list ) ) {
			return $out;
		}
		if ( isset( $list[ $branch ] ) ) {
			$eol_ts             = strtotime( $list[ $branch ] . ' 23:59:59 UTC' );
			$out['eol']         = $list[ $branch ];
			$out['days_to_eol'] = (int) floor( ( $eol_ts - $now ) / DAY_IN_SECONDS );
			$out['phase']       = $now > $eol_ts ? 'eol' : 'supported';
			return $out;
		}
		$branches = array_keys( $list );
		usort( $branches, 'version_compare' );
		$oldest = reset( $branches );
		$newest = end( $branches );
		if ( version_compare( $branch, $oldest, '<' ) ) {
			$out['phase'] = 'eol';
		} elseif ( version_compare( $branch, $newest, '>' ) ) {
			$out['phase'] = 'unknown_newer';
		}
		return $out;
	}

	/**
	 * WordPress recommended PHP version: core's cached php_check response when present
	 * (no request is made), else the embedded value.
	 *
	 * @return array {version, source: wordpress.org|embedded}
	 */
	public static function wp_recommended_php() {
		$cached = get_site_transient( 'php_check_' . md5( PHP_VERSION ) );
		if ( is_array( $cached ) && ! empty( $cached['recommended_version'] ) && preg_match( '/^\d+\.\d+/', (string) $cached['recommended_version'] ) ) {
			$cached_branch = self::branch( (string) $cached['recommended_version'] );
			// Never report a lower recommendation than the embedded one.
			if ( version_compare( $cached_branch, self::WP_RECOMMENDED_PHP, '>=' ) ) {
				return array(
					'version' => $cached_branch,
					'source'  => 'wordpress.org',
				);
			}
		}
		return array(
			'version' => self::WP_RECOMMENDED_PHP,
			'source'  => 'embedded',
		);
	}
}
