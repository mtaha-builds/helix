<?php
/**
 * Hub side: repository of connected child sites ({prefix}hlx_hub_sites).
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD + list queries. Sortable/filterable fields are real indexed columns; the full
 * child summary is kept as JSON for the drawer.
 */
final class Sites {

	/**
	 * Sortable columns (public name => column).
	 */
	const SORTABLE = array(
		'name'         => 'name',
		'url'          => 'url',
		'score'        => 'score',
		'grade'        => 'score',
		'critical'     => 'issues_critical',
		'issues'       => 'issues_total',
		'updates'      => 'updates_total',
		'vulns'        => 'vulns_total',
		'last_checked' => 'last_checked',
		'last_scan'    => 'last_scan',
		'status'       => 'status',
		'created'      => 'created_at',
	);

	/**
	 * Statuses.
	 */
	const STATUSES = array( 'ok', 'error', 'revoked', 'pending' );

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_hub_sites';
	}

	/**
	 * Whether this install is acting as a hub (has at least one site).
	 *
	 * @return bool
	 */
	public static function is_hub() {
		$cached = wp_cache_get( 'helix_hub_count', 'helix' );
		if ( false !== $cached ) {
			return (int) $cached > 0;
		}
		$count = self::count_all();
		wp_cache_set( 'helix_hub_count', $count, 'helix', 300 );
		return $count > 0;
	}

	/**
	 * Count all sites.
	 *
	 * @return int
	 */
	public static function count_all() {
		global $wpdb;
		$table = self::table();
		$wpdb->suppress_errors( true );
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( false );
		return $count;
	}

	/**
	 * Flush count cache.
	 *
	 * @return void
	 */
	private static function flush() {
		wp_cache_delete( 'helix_hub_count', 'helix' );
	}

	/**
	 * Find by id.
	 *
	 * @param int $id Id.
	 * @return array|null Raw row.
	 */
	public static function find( $id ) {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $row : null;
	}

	/**
	 * Find by normalised URL.
	 *
	 * @param string $url URL.
	 * @return array|null
	 */
	public static function find_by_url( $url ) {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE url_hash = %s", self::url_hash( $url ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $row : null;
	}

	/**
	 * Normalised URL hash (scheme-less, no trailing slash, lowercase host).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function url_hash( $url ) {
		$p    = wp_parse_url( (string) $url );
		$host = isset( $p['host'] ) ? strtolower( $p['host'] ) : '';
		$port = isset( $p['port'] ) ? ':' . (int) $p['port'] : '';
		$path = isset( $p['path'] ) ? rtrim( $p['path'], '/' ) : '';
		return hash( 'sha256', $host . $port . $path );
	}

	/**
	 * Insert a site.
	 *
	 * @param array $data Columns.
	 * @return int Id (0 on failure).
	 */
	public static function insert( array $data ) {
		global $wpdb;
		$now              = current_time( 'mysql', true );
		$data             = array_merge(
			array(
				'status'       => 'pending',
				'created_at'   => $now,
				'last_checked' => null,
			),
			$data
		);
		$data['url_hash'] = self::url_hash( $data['url'] );
		$ok               = $wpdb->insert( self::table(), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::flush();
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update a site.
	 *
	 * @param int   $id   Id.
	 * @param array $data Columns.
	 * @return bool
	 */
	public static function update( $id, array $data ) {
		global $wpdb;
		if ( isset( $data['url'] ) ) {
			$data['url_hash'] = self::url_hash( $data['url'] );
		}
		return false !== $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Delete a site.
	 *
	 * @param int $id Id.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;
		$ok = (bool) $wpdb->delete( self::table(), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::flush();
		return $ok;
	}

	/**
	 * Ids of sites due for refresh, oldest first.
	 *
	 * @param int $limit       Limit.
	 * @param int $older_than  Seconds since last check.
	 * @return int[]
	 */
	public static function due( $limit, $older_than ) {
		global $wpdb;
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $older_than );
		$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status <> 'revoked' AND ( last_checked IS NULL OR last_checked < %s ) ORDER BY last_checked ASC LIMIT %d", $cutoff, (int) $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Paginated, filtered list.
	 *
	 * @param array $args page, per_page, search, status, grade (csv), orderby, order.
	 * @return array { items, total }
	 */
	public static function query( array $args ) {
		global $wpdb;
		$table    = self::table();
		$page     = max( 1, (int) ( isset( $args['page'] ) ? $args['page'] : 1 ) );
		$per_page = min( 100, max( 1, (int) ( isset( $args['per_page'] ) ? $args['per_page'] : 25 ) ) );
		$where    = array( '1=1' );
		$params   = array();

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '( name LIKE %s OR url LIKE %s )';
			$params[] = $like;
			$params[] = $like;
		}
		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['grade'] ) ) {
			$grades = array_values( array_intersect( array_map( 'strtoupper', array_map( 'trim', explode( ',', (string) $args['grade'] ) ) ), array( 'A', 'B', 'C', 'D', 'F' ) ) );
			$none   = false !== strpos( (string) $args['grade'], 'none' );
			$parts  = array();
			if ( $grades ) {
				$parts[] = 'LEFT(grade, 1) IN (' . implode( ',', array_fill( 0, count( $grades ), '%s' ) ) . ')';
				$params  = array_merge( $params, $grades );
			}
			if ( $none ) {
				$parts[] = "( grade IS NULL OR grade = '' )";
			}
			if ( $parts ) {
				$where[] = '( ' . implode( ' OR ', $parts ) . ' )';
			}
		}
		if ( ! empty( $args['attention'] ) ) {
			$where[] = "( issues_critical > 0 OR vulns_total > 0 OR status = 'error' )";
		}

		$sortable = self::SORTABLE;
		$orderby  = ( isset( $args['orderby'] ) && array_key_exists( (string) $args['orderby'], $sortable ) ) ? $sortable[ (string) $args['orderby'] ] : 'name';
		$order    = ( isset( $args['order'] ) && 'desc' === strtolower( (string) $args['order'] ) ) ? 'DESC' : 'ASC';
		$sql_w    = implode( ' AND ', $where );
		$offset   = ( $page - 1 ) * $per_page;

		// Null scores always sort last.
		$order_sql = "( {$orderby} IS NULL ) ASC, {$orderby} {$order}, id ASC";

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_w}";
		$list_sql  = "SELECT * FROM {$table} WHERE {$sql_w} ORDER BY {$order_sql} LIMIT %d OFFSET %d";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:enable

		return array(
			'items'    => array_map( array( __CLASS__, 'present' ), (array) $rows ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Aggregate counters for the page header and dashboard card.
	 *
	 * @return array
	 */
	public static function stats() {
		global $wpdb;
		$table = self::table();
		$wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row    = $wpdb->get_row( "SELECT COUNT(*) AS total, SUM(status = 'ok') AS ok, SUM(status = 'error') AS errors, SUM(status = 'revoked') AS revoked, SUM(issues_critical > 0) AS with_critical, SUM(vulns_total > 0) AS with_vulns, SUM(updates_total) AS updates, AVG(score) AS avg_score, MAX(last_checked) AS last_checked FROM {$table}", ARRAY_A );
		$grades = $wpdb->get_results( "SELECT LEFT(grade, 1) AS grade, COUNT(*) AS n FROM {$table} WHERE grade IS NOT NULL AND grade <> '' GROUP BY LEFT(grade, 1)", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( false );
		$row = is_array( $row ) ? $row : array();
		$g   = array(
			'A' => 0,
			'B' => 0,
			'C' => 0,
			'D' => 0,
			'F' => 0,
		);
		foreach ( (array) $grades as $gr ) {
			if ( isset( $g[ $gr['grade'] ] ) ) {
				$g[ $gr['grade'] ] = (int) $gr['n'];
			}
		}
		return array(
			'total'         => (int) ( isset( $row['total'] ) ? $row['total'] : 0 ),
			'ok'            => (int) ( isset( $row['ok'] ) ? $row['ok'] : 0 ),
			'errors'        => (int) ( isset( $row['errors'] ) ? $row['errors'] : 0 ),
			'revoked'       => (int) ( isset( $row['revoked'] ) ? $row['revoked'] : 0 ),
			'with_critical' => (int) ( isset( $row['with_critical'] ) ? $row['with_critical'] : 0 ),
			'with_vulns'    => (int) ( isset( $row['with_vulns'] ) ? $row['with_vulns'] : 0 ),
			'updates'       => (int) ( isset( $row['updates'] ) ? $row['updates'] : 0 ),
			'avg_score'     => isset( $row['avg_score'] ) && null !== $row['avg_score'] ? (int) round( (float) $row['avg_score'] ) : null,
			'last_checked'  => self::iso( isset( $row['last_checked'] ) ? $row['last_checked'] : null ),
			'grades'        => $g,
		);
	}

	/**
	 * MySQL UTC datetime to ISO 8601.
	 *
	 * @param string|null $mysql Datetime.
	 * @return string|null
	 */
	public static function iso( $mysql ) {
		if ( empty( $mysql ) || '0000-00-00 00:00:00' === $mysql ) {
			return null;
		}
		return gmdate( 'c', strtotime( $mysql . ' UTC' ) );
	}

	/**
	 * Public representation of a row (never includes the secret).
	 *
	 * @param array $row Row.
	 * @param bool  $full Include the full summary.
	 * @return array
	 */
	public static function present( $row, $full = false ) {
		$summary = array();
		if ( $full && ! empty( $row['summary'] ) ) {
			$decoded = json_decode( (string) $row['summary'], true );
			$summary = is_array( $decoded ) ? $decoded : array();
		}
		$out = array(
			'id'           => (int) $row['id'],
			'name'         => (string) $row['name'],
			'url'          => (string) $row['url'],
			'admin_url'    => (string) $row['admin_url'],
			'key_id'       => (string) $row['key_id'],
			'status'       => (string) $row['status'],
			'last_error'   => (string) $row['last_error'],
			'error_code'   => isset( $row['error_code'] ) ? (string) $row['error_code'] : '',
			'score'        => null === $row['score'] ? null : (int) $row['score'],
			'grade'        => (string) $row['grade'],
			'issues'       => array(
				'critical' => (int) $row['issues_critical'],
				'high'     => (int) $row['issues_high'],
				'total'    => (int) $row['issues_total'],
			),
			'updates'      => (int) $row['updates_total'],
			'vulns'        => (int) $row['vulns_total'],
			'wp_version'   => (string) $row['wp_version'],
			'php_version'  => (string) $row['php_version'],
			'last_scan'    => self::iso( $row['last_scan'] ),
			'last_checked' => self::iso( $row['last_checked'] ),
			'created'      => self::iso( $row['created_at'] ),
		);
		if ( $full ) {
			$out['summary'] = $summary;
		}
		return $out;
	}
}
