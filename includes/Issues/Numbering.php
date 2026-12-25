<?php
/**
 * Permanent, concurrency-safe numbering.
 *
 * @package Helix
 */

namespace Helix\Issues;

use Helix\Core\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * HLX-{TYPE}-000001 numbers from hlx_sequences (never from COUNT).
 */
final class Numbering {

	/**
	 * Allowed sequence types.
	 *
	 * @var string[]
	 */
	const TYPES = array( 'SNP', 'ERR', 'SEC', 'PRF', 'CMP', 'DB', 'BUG', 'REC' );

	/**
	 * Next number for a type.
	 *
	 * @param string $type Type (SNP, ERR, SEC, PRF, CMP, DB, BUG, REC).
	 * @return string e.g. HLX-SEC-000001; '' on database failure.
	 */
	public static function next( $type ) {
		global $wpdb;
		$type = strtoupper( (string) $type );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			$type = 'BUG';
		}
		$table = Schema::table( 'sequences' );

		// Atomic: the row is created with 1, or incremented; LAST_INSERT_ID(expr) makes the new value
		// readable on this connection without a race.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (name, value) VALUES (%s, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE value = LAST_INSERT_ID(value + 1)", $type ) );
		if ( false === $ok ) {
			return '';
		}
		$value = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		if ( $value < 1 ) {
			return '';
		}
		return self::format( $type, $value );
	}

	/**
	 * Format a number.
	 *
	 * @param string $type  Type.
	 * @param int    $value Value.
	 * @return string
	 */
	public static function format( $type, $value ) {
		return sprintf( '%s-%s-%06d', HELIX_PREFIX, strtoupper( (string) $type ), (int) $value );
	}

	/**
	 * Current value of a sequence (0 if unused).
	 *
	 * @param string $type Type.
	 * @return int
	 */
	public static function current( $type ) {
		global $wpdb;
		$table = Schema::table( 'sequences' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT value FROM {$table} WHERE name = %s", strtoupper( (string) $type ) ) );
	}
}
