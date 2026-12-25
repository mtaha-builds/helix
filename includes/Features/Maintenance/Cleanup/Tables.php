<?php
/**
 * Table sizes, overhead and OPTIMIZE / ANALYZE.
 *
 * @package Helix
 */

namespace Helix\Features\Maintenance\Cleanup;

use Helix\Core\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Only tables with this site's prefix are listed or touched.
 *
 * MyISAM/Aria tables are defragmented with OPTIMIZE TABLE. InnoDB tables only get ANALYZE TABLE
 * (refreshes index statistics, no rebuild, no long lock); rebuilding InnoDB is left to the host.
 */
final class Tables {

	/**
	 * All prefixed tables.
	 *
	 * @return array
	 */
	public static function listing() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_A );
		$out  = array();
		$core = array_flip( $wpdb->tables( 'all', true ) );
		foreach ( (array) $rows as $r ) {
			if ( empty( $r['Name'] ) ) {
				continue;
			}
			$engine = (string) $r['Engine'];
			$innodb = 0 === strcasecmp( $engine, 'InnoDB' );
			$out[]  = array(
				'name'     => (string) $r['Name'],
				'engine'   => $engine,
				'rows'     => (int) $r['Rows'],
				'data'     => (int) $r['Data_length'],
				'index'    => (int) $r['Index_length'],
				'size'     => (int) $r['Data_length'] + (int) $r['Index_length'],
				'overhead' => $innodb ? 0 : (int) $r['Data_free'],
				'free'     => (int) $r['Data_free'],
				'core'     => isset( $core[ $r['Name'] ] ),
				'helix'    => 0 === strpos( (string) $r['Name'], $wpdb->prefix . 'hlx_' ),
				'action'   => $innodb ? 'analyze' : ( in_array( strtolower( $engine ), array( 'myisam', 'aria' ), true ) ? 'optimize' : '' ),
				'collation' => (string) $r['Collation'],
			);
		}
		return $out;
	}

	/**
	 * Run OPTIMIZE (MyISAM/Aria) or ANALYZE (InnoDB) on one prefixed table.
	 *
	 * @param string $name Table name.
	 * @return array|\WP_Error
	 */
	public static function maintain( $name ) {
		global $wpdb;
		$found = null;
		foreach ( self::listing() as $t ) {
			if ( $t['name'] === $name ) {
				$found = $t;
			}
		}
		if ( ! $found || '' === $found['action'] ) {
			return new \WP_Error( 'helix_table', __( 'This table cannot be optimized from Helix.', 'helix' ), array( 'status' => 400 ) );
		}
		$sql   = ( 'optimize' === $found['action'] ? 'OPTIMIZE' : 'ANALYZE' ) . ' TABLE `' . str_replace( '`', '', $found['name'] ) . '`';
		$start = microtime( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- name validated against SHOW TABLE STATUS.
		$res  = $wpdb->get_results( $sql, ARRAY_A );
		$msg  = '';
		$type = 'status';
		foreach ( (array) $res as $r ) {
			if ( isset( $r['Msg_text'] ) ) {
				$msg  = (string) $r['Msg_text'];
				$type = isset( $r['Msg_type'] ) ? (string) $r['Msg_type'] : 'status';
			}
		}
		if ( empty( $res ) || 'error' === strtolower( $type ) ) {
			return new \WP_Error( 'helix_table_failed', '' !== $msg ? $msg : __( 'The database refused the request. Your host may not allow table maintenance.', 'helix' ), array( 'status' => 500 ) );
		}
		Events::emit(
			'maintenance.table.' . $found['action'],
			'info',
			sprintf( /* translators: 1: action, 2: table */ __( 'Table %1$s: %2$s', 'helix' ), $found['action'], $found['name'] ),
			array( 'table' => $found['name'] )
		);
		$after = null;
		foreach ( self::listing() as $t ) {
			if ( $t['name'] === $name ) {
				$after = $t;
			}
		}
		return array(
			'action'     => $found['action'],
			'message'    => $msg,
			'before'     => $found,
			'after'      => $after,
			'elapsed_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
		);
	}
}
