<?php
/**
 * Archive records (hlx_backups_archives).
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * One row per backup. The table is excluded from backups and restores, so the list (and the
 * progress of a running restore) survives a database restore.
 */
final class Archives {

	const KINDS    = array( 'full', 'db', 'files', 'uploads', 'safety' );
	const STATUSES = array( 'running', 'complete', 'failed', 'remote', 'cancelled' );

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_backups_archives';
	}

	/**
	 * Whether the table exists (cached per request).
	 *
	 * @return bool
	 */
	public static function ready() {
		static $ready = null;
		if ( null === $ready ) {
			global $wpdb;
			$t = self::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ready = $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) );
		}
		return $ready;
	}

	/**
	 * Create a record.
	 *
	 * @param array $data Fields.
	 * @return array|null Row.
	 */
	public static function create( array $data ) {
		global $wpdb;
		$uid = strtolower( wp_generate_password( 16, false, false ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		$row = array(
			'uid'          => $uid,
			'kind'         => in_array( $data['kind'], self::KINDS, true ) ? $data['kind'] : 'full',
			'trigger_type' => isset( $data['trigger'] ) ? sanitize_key( $data['trigger'] ) : 'manual',
			'status'       => isset( $data['status'] ) ? $data['status'] : 'running',
			'destination'  => isset( $data['destination'] ) ? sanitize_key( $data['destination'] ) : '',
			'site_url'     => isset( $data['site_url'] ) ? esc_url_raw( $data['site_url'] ) : home_url(),
			'note'         => isset( $data['note'] ) ? substr( sanitize_text_field( $data['note'] ), 0, 190 ) : '',
			'created_by'   => get_current_user_id(),
			'created_at'   => isset( $data['created_at'] ) ? $data['created_at'] : $now,
			'remote'       => '{}',
			'manifest'     => '',
		);
		if ( ! empty( $data['uid'] ) && preg_match( '/^[a-z0-9]{16}$/', $data['uid'] ) ) {
			$row['uid'] = $data['uid'];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( ! $wpdb->insert( self::table(), $row ) ) {
			return null;
		}
		return self::get( (int) $wpdb->insert_id );
	}

	/**
	 * Update a record.
	 *
	 * @param int   $id     Id.
	 * @param array $fields Fields.
	 * @return void
	 */
	public static function update( $id, array $fields ) {
		global $wpdb;
		foreach ( array( 'remote', 'manifest' ) as $json ) {
			if ( isset( $fields[ $json ] ) && is_array( $fields[ $json ] ) ) {
				$fields[ $json ] = wp_json_encode( $fields[ $json ] );
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( self::table(), $fields, array( 'id' => (int) $id ) );
	}

	/**
	 * Get by id.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Get by uid.
	 *
	 * @param string $uid Uid.
	 * @return array|null
	 */
	public static function by_uid( $uid ) {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE uid = %s", (string) $uid ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Decode JSON columns.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function hydrate( array $row ) {
		$row['id']       = (int) $row['id'];
		$row['size']     = (int) $row['size'];
		$row['remote']   = json_decode( (string) $row['remote'], true );
		$row['remote']   = is_array( $row['remote'] ) ? $row['remote'] : array();
		$row['manifest'] = json_decode( (string) $row['manifest'], true );
		$row['manifest'] = is_array( $row['manifest'] ) ? $row['manifest'] : array();
		return $row;
	}

	/**
	 * Paged list.
	 *
	 * @param array $args page, per_page, status, kind.
	 * @return array { items, total }
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$t     = self::table();
		$where = array( '1=1' );
		$vals  = array();
		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[] = 'status = %s';
			$vals[]  = $args['status'];
		}
		if ( ! empty( $args['kind'] ) && in_array( $args['kind'], self::KINDS, true ) ) {
			$where[] = 'kind = %s';
			$vals[]  = $args['kind'];
		}
		$per   = max( 1, min( 100, isset( $args['per_page'] ) ? (int) $args['per_page'] : 20 ) );
		$page  = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		$sql_w = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$total = (int) ( $vals ? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$sql_w}", $vals ) ) : $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ) );
		$q     = "SELECT * FROM {$t} WHERE {$sql_w} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d";
		$rows  = $wpdb->get_results( $wpdb->prepare( $q, array_merge( $vals, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A );
		// phpcs:enable
		return array(
			'items' => array_map( array( __CLASS__, 'hydrate' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Latest record matching statuses (optionally excluding safety backups).
	 *
	 * @param string[] $statuses     Statuses.
	 * @param bool     $skip_safety  Skip safety backups.
	 * @return array|null
	 */
	public static function latest( array $statuses, $skip_safety = true ) {
		global $wpdb;
		$t    = self::table();
		$in   = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$skip = $skip_safety ? " AND kind <> 'safety'" : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE status IN ({$in}){$skip} ORDER BY created_at DESC, id DESC LIMIT 1", $statuses ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Complete archives, newest first.
	 *
	 * @param string $kind_filter 'safety' | 'regular'.
	 * @return array
	 */
	public static function complete( $kind_filter = 'regular' ) {
		global $wpdb;
		$t    = self::table();
		$cond = 'safety' === $kind_filter ? "kind = 'safety'" : "kind <> 'safety'";
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT * FROM {$t} WHERE status IN ('complete','remote') AND {$cond} ORDER BY created_at DESC, id DESC", ARRAY_A );
		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	/**
	 * Delete a record.
	 *
	 * @param int $id Id.
	 * @return void
	 */
	public static function delete( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) );
	}

	/**
	 * Counts by status.
	 *
	 * @return array
	 */
	public static function counts() {
		global $wpdb;
		$t   = self::table();
		$out = array_fill_keys( self::STATUSES, 0 );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$t} GROUP BY status", ARRAY_A ) as $r ) {
			$out[ $r['status'] ] = (int) $r['n'];
		}
		$out['total'] = array_sum( $out );
		return $out;
	}

	/**
	 * Public number HLX-BAK-000123.
	 *
	 * @param int $id Id.
	 * @return string
	 */
	public static function number( $id ) {
		return sprintf( 'HLX-BAK-%06d', (int) $id );
	}

	/**
	 * Local files of an archive that exist on disk.
	 *
	 * @param array $row Row.
	 * @return array [ name => size ]
	 */
	public static function local_files( array $row ) {
		$out = array();
		$dir = Storage::archive_dir( $row['uid'], false );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return $out;
		}
		foreach ( (array) scandir( $dir ) as $f ) {
			if ( Storage::valid_name( $f ) && 'files.list' !== $f && is_file( $dir . '/' . $f ) ) {
				$out[ $f ] = (int) filesize( $dir . '/' . $f );
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * API shape.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function to_api( array $row ) {
		$m     = $row['manifest'];
		$local = self::local_files( $row );
		$files = array();
		foreach ( isset( $m['files'] ) ? (array) $m['files'] : array() as $f ) {
			$name    = (string) $f['name'];
			$files[] = array(
				'name'     => $name,
				'role'     => (string) $f['role'],
				'size'     => (int) $f['size'],
				'sha256'   => (string) $f['sha256'],
				'local'    => isset( $local[ $name ] ),
				'download' => isset( $local[ $name ] ) ? Download::url( $row['uid'], $name ) : '',
			);
		}
		if ( isset( $local['manifest.json'] ) ) {
			$files[] = array(
				'name'     => 'manifest.json',
				'role'     => 'manifest',
				'size'     => $local['manifest.json'],
				'sha256'   => '',
				'local'    => true,
				'download' => Download::url( $row['uid'], 'manifest.json' ),
			);
		}
		$remote = array();
		foreach ( $row['remote'] as $dest => $info ) {
			$remote[] = array(
				'destination' => (string) $dest,
				'label'       => Destinations::label( $dest ),
				'status'      => isset( $info['status'] ) ? (string) $info['status'] : '',
				'verified'    => isset( $info['verified'] ) ? (string) $info['verified'] : '',
				'at'          => ! empty( $info['at'] ) ? gmdate( 'c', (int) $info['at'] ) : null,
				'error'       => isset( $info['error'] ) ? (string) $info['error'] : '',
			);
		}
		return array(
			'id'          => $row['id'],
			'number'      => self::number( $row['id'] ),
			'uid'         => $row['uid'],
			'kind'        => $row['kind'],
			'trigger'     => $row['trigger_type'],
			'status'      => $row['status'],
			'size'        => $row['size'],
			'note'        => $row['note'],
			'site_url'    => $row['site_url'],
			'error'       => (string) $row['error'],
			'job_id'      => (string) $row['job_id'],
			'created_at'  => mysql2date( 'c', $row['created_at'] . '+00:00', false ),
			'finished_at' => $row['finished_at'] ? mysql2date( 'c', $row['finished_at'] . '+00:00', false ) : null,
			'tables'      => isset( $m['tables'] ) ? count( (array) $m['tables'] ) : 0,
			'rows'        => isset( $m['rows'] ) ? (int) $m['rows'] : 0,
			'file_count'  => isset( $m['file_count'] ) ? (int) $m['file_count'] : 0,
			'roots'       => isset( $m['roots'] ) ? array_values( (array) $m['roots'] ) : array(),
			'skipped'     => isset( $m['skipped'] ) ? count( (array) $m['skipped'] ) : 0,
			'wp_version'  => isset( $m['wp_version'] ) ? (string) $m['wp_version'] : '',
			'has_local'   => ! empty( $local ),
			'files'       => $files,
			'remote'      => $remote,
		);
	}
}
