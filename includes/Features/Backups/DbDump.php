<?php
/**
 * Chunked, resumable SQL export through $wpdb.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Writes database-NNN.sql.gz parts (~32 MB of SQL each). One statement per line: values are
 * escaped by the MySQL client library, which turns newlines into \n, so a line is a statement.
 * Large tables are read in batches by primary key (keyset paging) or by offset when there is no
 * single integer key. The files import with phpMyAdmin, WP-CLI or the mysql client too.
 */
final class DbDump {

	/**
	 * SQL bytes per part before a new part starts.
	 */
	const PART_BYTES = 33554432;

	/**
	 * Rows read per query.
	 */
	const BATCH = 500;

	/**
	 * Tables never exported or restored (Helix keeps working during a restore).
	 *
	 * @return string[]
	 */
	public static function excluded_tables() {
		global $wpdb;
		return array( $wpdb->prefix . 'hlx_jobs', $wpdb->prefix . 'hlx_backups_archives' );
	}

	/**
	 * Whether a table is internal (temporary restore tables or excluded).
	 *
	 * @param string $table Table.
	 * @return bool
	 */
	public static function skip_table( $table ) {
		global $wpdb;
		if ( in_array( $table, self::excluded_tables(), true ) ) {
			return true;
		}
		return 0 === strpos( $table, $wpdb->prefix . 'hlxr_' ) || 0 === strpos( $table, $wpdb->prefix . 'hlxo_' );
	}

	/**
	 * Tables of this site: [ [ name, rows (estimate), bytes ] ].
	 *
	 * @return array
	 */
	public static function tables() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name LIKE %s AND Engine IS NOT NULL', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			if ( self::skip_table( $r['Name'] ) ) {
				continue;
			}
			$out[] = array( (string) $r['Name'], (int) $r['Rows'], (int) $r['Data_length'] + (int) $r['Index_length'] );
		}
		return $out;
	}

	/**
	 * Single integer primary key column, or ''.
	 *
	 * @param string $table Table.
	 * @return array [ pk column or '', all pk columns ]
	 */
	public static function primary_key( $table ) {
		global $wpdb;
		$t = esc_sql( $table );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$keys = $wpdb->get_results( "SHOW KEYS FROM `{$t}` WHERE Key_name = 'PRIMARY'", ARRAY_A );
		$cols = array();
		foreach ( (array) $keys as $k ) {
			$cols[ (int) $k['Seq_in_index'] ] = (string) $k['Column_name'];
		}
		ksort( $cols );
		$cols = array_values( $cols );
		if ( 1 !== count( $cols ) ) {
			return array( '', $cols );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$col = $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM `{$t}` LIKE %s", $cols[0] ), ARRAY_A );
		$int = $col && preg_match( '/int/i', (string) $col['Type'] );
		return array( $int ? $cols[0] : '', $cols );
	}

	/**
	 * Max statement length (bytes) for this server.
	 *
	 * @return int
	 */
	private static function max_statement() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$packet = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' );
		return $packet > 0 ? max( 65536, min( 1048576, (int) ( $packet / 4 ) ) ) : 524288;
	}

	/**
	 * New cursor.
	 *
	 * @return array
	 */
	public static function cursor() {
		$tables = self::tables();
		return array(
			'tables' => $tables,
			't'      => 0,
			'last'   => null,
			'offset' => 0,
			'begun'  => false,
			'part'   => 1,
			'pbytes' => 0,
			'rows'   => 0,
			'counts' => array(),
			'max'    => self::max_statement(),
		);
	}

	/**
	 * Part file name.
	 *
	 * @param int  $n  Part.
	 * @param bool $gz Gzip.
	 * @return string
	 */
	public static function part_name( $n, $gz = true ) {
		return sprintf( 'database-%03d.sql', (int) $n ) . ( $gz ? '.gz' : '' );
	}

	/**
	 * Append text to a part.
	 *
	 * @param string $path Path.
	 * @param string $text Text.
	 * @return bool
	 */
	private static function write( $path, $text ) {
		if ( '.gz' === substr( $path, -3 ) ) {
			$h = gzopen( $path, 'ab6' );
			if ( ! $h ) {
				return false;
			}
			$ok = false !== gzwrite( $h, $text );
			gzclose( $h );
			return $ok;
		}
		return false !== file_put_contents( $path, $text, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Header written at the top of every part.
	 *
	 * @param int $part Part.
	 * @return string
	 */
	private static function header( $part ) {
		return "-- Helix backup: database part {$part}\n"
			. '-- Site: ' . home_url( '/' ) . "\n"
			. '-- Created (UTC): ' . gmdate( 'Y-m-d H:i:s' ) . "\n"
			. "-- One SQL statement per line. Import with phpMyAdmin, \"wp db import\" or Helix restore.\n"
			. "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n";
	}

	/**
	 * Export until the deadline. Returns true when every table is written.
	 *
	 * @param array  $c        Cursor (by reference).
	 * @param string $dir      Archive dir.
	 * @param float  $deadline Deadline.
	 * @return bool|\WP_Error
	 */
	public static function step( array &$c, $dir, $deadline ) {
		global $wpdb;
		$gz   = function_exists( 'gzopen' );
		$path = $dir . '/' . self::part_name( $c['part'], $gz );
		if ( ! file_exists( $path ) && ! self::write( $path, self::header( $c['part'] ) ) ) {
			return new \WP_Error( 'helix_backup_write', __( 'Could not write the database file. Check free disk space.', 'helix' ) );
		}
		$count = count( $c['tables'] );
		while ( $c['t'] < $count && microtime( true ) < $deadline ) {
			$table = (string) $c['tables'][ $c['t'] ][0];
			$t     = esc_sql( $table );
			if ( empty( $c['begun'] ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$create = $wpdb->get_row( "SHOW CREATE TABLE `{$t}`", ARRAY_N );
				if ( ! $create || empty( $create[1] ) ) {
					// Table vanished since the list was made: skip it.
					++$c['t'];
					continue;
				}
				$sql = "-- HLX-TABLE: {$table}\nDROP TABLE IF EXISTS `{$table}`;\n" . preg_replace( '/\s*[\r\n]+\s*/', ' ', (string) $create[1] ) . ";\n";
				if ( ! self::write( $path, $sql ) ) {
					return new \WP_Error( 'helix_backup_write', __( 'Could not write the database file. Check free disk space.', 'helix' ) );
				}
				list( $pk ) = self::primary_key( $table );
				$c['pk']     = $pk;
				$c['last']   = null;
				$c['offset'] = 0;
				$c['begun']  = true;
				$c['counts'][ $table ] = 0;
			}
			$pk = (string) $c['pk'];
			if ( '' !== $pk ) {
				$p = esc_sql( $pk );
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$rows = null === $c['last']
					? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t}` ORDER BY `{$p}` ASC LIMIT %d", self::BATCH ), ARRAY_A )
					: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t}` WHERE `{$p}` > %s ORDER BY `{$p}` ASC LIMIT %d", (string) $c['last'], self::BATCH ), ARRAY_A );
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$t}` LIMIT %d OFFSET %d", self::BATCH, (int) $c['offset'] ), ARRAY_A );
				// phpcs:enable
			}
			if ( '' !== $wpdb->last_error ) {
				return new \WP_Error( 'helix_backup_db', sprintf( /* translators: 1: table, 2: error */ __( 'Reading %1$s failed: %2$s', 'helix' ), $table, $wpdb->last_error ) );
			}
			if ( empty( $rows ) ) {
				++$c['t'];
				$c['begun'] = false;
				continue;
			}
			$sql   = '';
			$stmt  = '';
			$start = 'INSERT INTO `' . $table . '` VALUES ';
			foreach ( $rows as $row ) {
				$vals = array();
				foreach ( $row as $v ) {
					$vals[] = null === $v ? 'NULL' : "'" . $wpdb->remove_placeholder_escape( esc_sql( (string) $v ) ) . "'";
				}
				$tuple = '(' . implode( ',', $vals ) . ')';
				if ( '' !== $stmt && strlen( $stmt ) + strlen( $tuple ) > (int) $c['max'] ) {
					$sql .= $stmt . ";\n";
					$stmt = '';
				}
				$stmt .= ( '' === $stmt ? $start : ',' ) . $tuple;
			}
			$sql .= $stmt . ";\n";
			if ( ! self::write( $path, $sql ) ) {
				return new \WP_Error( 'helix_backup_write', __( 'Could not write the database file. Check free disk space.', 'helix' ) );
			}
			$n                      = count( $rows );
			$c['rows']             += $n;
			$c['counts'][ $table ] += $n;
			$c['pbytes']           += strlen( $sql );
			if ( '' !== $pk ) {
				$last      = end( $rows );
				$c['last'] = (string) $last[ $pk ];
			} else {
				$c['offset'] += $n;
			}
			if ( $n < self::BATCH ) {
				++$c['t'];
				$c['begun'] = false;
			}
			if ( $c['pbytes'] >= self::PART_BYTES && $c['t'] < $count ) {
				++$c['part'];
				$c['pbytes'] = 0;
				$path        = $dir . '/' . self::part_name( $c['part'], $gz );
				if ( ! self::write( $path, self::header( $c['part'] ) ) ) {
					return new \WP_Error( 'helix_backup_write', __( 'Could not write the database file. Check free disk space.', 'helix' ) );
				}
			}
			unset( $rows, $sql, $stmt );
		}
		return $c['t'] >= $count;
	}
}
