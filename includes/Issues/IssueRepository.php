<?php
/**
 * Issue persistence.
 *
 * @package Helix
 */

namespace Helix\Issues;

use Helix\Core\Schema;
use Helix\Diagnostics\ModuleRegistry;
use Helix\Helpers\Json;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD with prepared queries, filters and pagination.
 */
final class IssueRepository {

	/**
	 * JSON columns.
	 *
	 * @var string[]
	 */
	const JSON_COLUMNS = array( 'evidence', 'recommendation', 'source', 'history' );

	/**
	 * Writable columns.
	 *
	 * @var string[]
	 */
	const COLUMNS = array(
		'number',
		'type',
		'fingerprint',
		'category',
		'pillar',
		'module',
		'check_slug',
		'severity',
		'confidence',
		'title',
		'description',
		'evidence',
		'recommendation',
		'source',
		'status',
		'first_detected',
		'last_detected',
		'resolved_at',
		'occurrence_count',
		'detection_count',
		'first_snapshot_id',
		'last_snapshot_id',
		'notes',
		'history',
		'updated_at',
	);

	/**
	 * Allowed orderby values.
	 *
	 * @var string[]
	 */
	const ORDERBY = array( 'severity', 'last_detected', 'first_detected', 'occurrence_count', 'number', 'id', 'status' );

	/**
	 * Issues table.
	 *
	 * @return string
	 */
	public static function table() {
		return Schema::table( 'issues' );
	}

	/**
	 * Decode JSON columns of a DB row.
	 *
	 * @param array|null $row Row.
	 * @return array|null
	 */
	public static function decode( $row ) {
		if ( ! is_array( $row ) ) {
			return null;
		}
		foreach ( self::JSON_COLUMNS as $col ) {
			if ( array_key_exists( $col, $row ) ) {
				$row[ $col ] = Json::decode_array( $row[ $col ] );
			}
		}
		foreach ( array( 'id', 'occurrence_count', 'detection_count', 'first_snapshot_id', 'last_snapshot_id' ) as $col ) {
			if ( isset( $row[ $col ] ) ) {
				$row[ $col ] = (int) $row[ $col ];
			}
		}
		return $row;
	}

	/**
	 * Prepare data for writing.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	private static function encode( array $data ) {
		$out = array();
		foreach ( $data as $key => $value ) {
			if ( ! in_array( $key, self::COLUMNS, true ) ) {
				continue;
			}
			if ( in_array( $key, self::JSON_COLUMNS, true ) && ! is_string( $value ) ) {
				$value = Json::encode( $value );
			}
			if ( 'title' === $key ) {
				$value = function_exists( 'mb_substr' ) ? mb_substr( (string) $value, 0, 255 ) : substr( (string) $value, 0, 255 );
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * Get one issue by id.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::decode( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A ) );
	}

	/**
	 * Get one issue by fingerprint.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @return array|null
	 */
	public static function get_by_fingerprint( $fingerprint ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::decode( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE fingerprint = %s", (string) $fingerprint ), ARRAY_A ) );
	}

	/**
	 * Get one issue by number.
	 *
	 * @param string $number Number.
	 * @return array|null
	 */
	public static function get_by_number( $number ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::decode( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE number = %s", strtoupper( (string) $number ) ), ARRAY_A ) );
	}

	/**
	 * Insert an issue.
	 *
	 * @param array $data Data.
	 * @return int New id (0 on failure).
	 */
	public static function insert( array $data ) {
		global $wpdb;
		$data = self::encode( $data );
		$ok   = $wpdb->insert( self::table(), $data );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update an issue.
	 *
	 * @param int   $id   Id.
	 * @param array $data Data.
	 * @return bool
	 */
	public static function update( $id, array $data ) {
		global $wpdb;
		$data = self::encode( $data );
		if ( empty( $data ) ) {
			return true;
		}
		return false !== $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Parse a list filter (array or comma string) against allowed values.
	 *
	 * @param mixed      $value   Value.
	 * @param array|null $allowed Allowed values (null = sanitize_key only).
	 * @return string[]
	 */
	private static function list_filter( $value, $allowed = null ) {
		if ( null === $value || '' === $value ) {
			return array();
		}
		$items = is_array( $value ) ? $value : explode( ',', (string) $value );
		$out   = array();
		foreach ( $items as $item ) {
			$item = sanitize_key( (string) $item );
			if ( '' === $item ) {
				continue;
			}
			if ( null !== $allowed && ! in_array( $item, $allowed, true ) ) {
				continue;
			}
			$out[] = $item;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Build an IN() clause.
	 *
	 * @param string $column Column.
	 * @param array  $values Values.
	 * @return string
	 */
	private static function in_clause( $column, array $values ) {
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return $wpdb->prepare( "{$column} IN ({$placeholders})", $values );
	}

	/**
	 * Query issues.
	 *
	 * Args: page, per_page (≤100), severity, status ('active' = all open statuses), category,
	 * confidence, type, module, search, snapshot, orderby, order, ids.
	 *
	 * @param array $args Args.
	 * @return array { items, total, page, per_page, pages } (items are decoded rows).
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$table    = self::table();
		$page     = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		$per_page = isset( $args['per_page'] ) ? (int) $args['per_page'] : 20;
		$per_page = max( 1, min( 100, $per_page ) );
		$where    = array( '1=1' );
		$join     = '';

		$severity = self::list_filter( isset( $args['severity'] ) ? $args['severity'] : null, SeverityManager::SEVERITIES );
		if ( $severity ) {
			$where[] = self::in_clause( 'i.severity', $severity );
		}
		$status_raw = isset( $args['status'] ) ? $args['status'] : null;
		$status     = self::list_filter( $status_raw, array_merge( SeverityManager::STATUSES, array( 'active' ) ) );
		if ( in_array( 'active', $status, true ) ) {
			$status = array_unique( array_merge( array_diff( $status, array( 'active' ) ), SeverityManager::OPEN_STATUSES ) );
		}
		if ( $status ) {
			$where[] = self::in_clause( 'i.status', array_values( $status ) );
		}
		$category = self::list_filter( isset( $args['category'] ) ? $args['category'] : null );
		if ( $category ) {
			$where[] = self::in_clause( 'i.category', $category );
		}
		$pillar = self::list_filter( isset( $args['pillar'] ) ? $args['pillar'] : null, \Helix\Diagnostics\Pillars::ALL );
		if ( $pillar ) {
			$where[] = self::in_clause( 'i.pillar', $pillar );
		}
		$module = self::list_filter( isset( $args['module'] ) ? $args['module'] : null );
		if ( $module ) {
			$where[] = self::in_clause( 'i.module', $module );
		}
		$confidence = self::list_filter( isset( $args['confidence'] ) ? $args['confidence'] : null, array_keys( SeverityManager::CONFIDENCE ) );
		if ( $confidence ) {
			$where[] = self::in_clause( 'i.confidence', $confidence );
		}
		if ( ! empty( $args['type'] ) ) {
			$types = array_values(
				array_intersect(
					array_map( 'strtoupper', is_array( $args['type'] ) ? $args['type'] : explode( ',', (string) $args['type'] ) ),
					Numbering::TYPES
				)
			);
			if ( $types ) {
				$where[] = self::in_clause( 'i.type', $types );
			}
		}
		if ( ! empty( $args['ids'] ) && is_array( $args['ids'] ) ) {
			$ids = array_filter( array_map( 'absint', $args['ids'] ) );
			if ( $ids ) {
				$where[] = 'i.id IN (' . implode( ',', $ids ) . ')';
			}
		}
		if ( isset( $args['search'] ) && '' !== trim( (string) $args['search'] ) ) {
			$search  = trim( (string) $args['search'] );
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = $wpdb->prepare( '(i.number LIKE %s OR i.title LIKE %s)', $like, $like );
		}
		if ( ! empty( $args['snapshot'] ) ) {
			$si   = Schema::table( 'snapshot_issues' );
			$join = $wpdb->prepare( " INNER JOIN {$si} si ON si.issue_id = i.id AND si.snapshot_id = %d", (int) $args['snapshot'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$orderby = isset( $args['orderby'] ) && in_array( $args['orderby'], self::ORDERBY, true ) ? $args['orderby'] : 'severity';
		$order   = isset( $args['order'] ) && 'asc' === strtolower( (string) $args['order'] ) ? 'ASC' : 'DESC';
		if ( 'severity' === $orderby ) {
			// DESC = most severe first.
			$sev_dir   = 'DESC' === $order ? 'ASC' : 'DESC';
			$order_sql = "FIELD(i.severity, 'critical', 'high', 'medium', 'low', 'info') {$sev_dir}, i.last_detected DESC, i.id DESC";
		} else {
			$order_sql = "i.{$orderby} {$order}, i.id {$order}";
		}

		$where_sql = implode( ' AND ', $where );
		$offset    = ( $page - 1 ) * $per_page;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} i{$join} WHERE {$where_sql}" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT i.* FROM {$table} i{$join} WHERE {$where_sql} ORDER BY {$order_sql} LIMIT %d OFFSET %d", $per_page, $offset ),
			ARRAY_A
		);
		// phpcs:enable

		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::decode( $row );
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * ISO 8601 UTC string or null.
	 *
	 * @param string|null $datetime DB datetime.
	 * @return string|null
	 */
	public static function iso( $datetime ) {
		if ( empty( $datetime ) || '0000-00-00 00:00:00' === $datetime ) {
			return null;
		}
		$ts = strtotime( $datetime . ' UTC' );
		return false === $ts ? null : gmdate( 'c', $ts );
	}

	/**
	 * Issue REST shape.
	 *
	 * @param array $row Decoded row.
	 * @return array
	 */
	public static function to_api( array $row ) {
		$history = array();
		foreach ( (array) ( isset( $row['history'] ) ? $row['history'] : array() ) as $entry ) {
			if ( is_array( $entry ) ) {
				$entry['at'] = isset( $entry['at'] ) ? self::iso( $entry['at'] ) : null;
				$history[]   = $entry;
			}
		}
		$category = isset( $row['category'] ) ? (string) $row['category'] : '';
		return array(
			'id'               => (int) $row['id'],
			'number'           => (string) $row['number'],
			'type'             => (string) $row['type'],
			'category'         => $category,
			'category_label'   => ModuleRegistry::category_label( $category ),
			'pillar'           => ! empty( $row['pillar'] ) ? (string) $row['pillar'] : \Helix\Diagnostics\Pillars::for_check( $category, isset( $row['check_slug'] ) ? (string) $row['check_slug'] : '' ),
			'module'           => (string) $row['module'],
			'check'            => (string) $row['check_slug'],
			'severity'         => (string) $row['severity'],
			'confidence'       => (string) $row['confidence'],
			'title'            => (string) $row['title'],
			'description'      => (string) $row['description'],
			'evidence'         => isset( $row['evidence'] ) ? $row['evidence'] : array(),
			'recommendation'   => isset( $row['recommendation'] ) ? $row['recommendation'] : array(),
			'source'           => isset( $row['source'] ) ? $row['source'] : array(),
			'status'           => (string) $row['status'],
			'first_detected'   => self::iso( $row['first_detected'] ),
			'last_detected'    => self::iso( $row['last_detected'] ),
			'resolved_at'      => self::iso( $row['resolved_at'] ),
			'occurrence_count' => (int) $row['occurrence_count'],
			'detection_count'  => (int) $row['detection_count'],
			'notes'            => (string) $row['notes'],
			'history'          => $history,
		);
	}

	/**
	 * Snapshots an issue was part of (newest first).
	 *
	 * @param int $issue_id Issue id.
	 * @param int $limit    Limit.
	 * @return array [ {id,number,created_at,severity,status} ]
	 */
	public static function snapshots_for_issue( $issue_id, $limit = 50 ) {
		global $wpdb;
		$si = Schema::table( 'snapshot_issues' );
		$sn = Schema::table( 'snapshots' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT s.id, s.number, s.created_at, si.severity, si.status FROM {$si} si INNER JOIN {$sn} s ON s.id = si.snapshot_id WHERE si.issue_id = %d ORDER BY s.id DESC LIMIT %d", (int) $issue_id, max( 1, (int) $limit ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'         => (int) $row['id'],
				'number'     => $row['number'],
				'created_at' => self::iso( $row['created_at'] ),
				'severity'   => $row['severity'],
				'status'     => $row['status'],
			);
		}
		return $out;
	}

	/**
	 * Issues recorded in a snapshot, with the severity/status at snapshot time.
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return array Decoded rows; keys snapshot_severity / snapshot_status added.
	 */
	public static function for_snapshot( $snapshot_id ) {
		global $wpdb;
		$si    = Schema::table( 'snapshot_issues' );
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT i.*, si.severity AS snapshot_severity, si.status AS snapshot_status FROM {$si} si INNER JOIN {$table} i ON i.id = si.issue_id WHERE si.snapshot_id = %d ORDER BY FIELD(si.severity, 'critical', 'high', 'medium', 'low', 'info'), i.id", (int) $snapshot_id ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = self::decode( $row );
		}
		return $out;
	}

	/**
	 * Open issue counts grouped by category and severity.
	 *
	 * @return array [ category => [ severity => n ] ]
	 */
	public static function open_counts_by_category() {
		global $wpdb;
		$table = self::table();
		$in    = self::in_clause( 'status', SeverityManager::OPEN_STATUSES );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( "SELECT category, severity, confidence, COUNT(*) AS n FROM {$table} WHERE {$in} GROUP BY category, severity, confidence", ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'category'   => $row['category'],
				'severity'   => $row['severity'],
				'confidence' => $row['confidence'],
				'n'          => (int) $row['n'],
			);
		}
		return $out;
	}

	/**
	 * Count issues by status.
	 *
	 * @return array status => n
	 */
	public static function status_counts() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$table} GROUP BY status", ARRAY_A );
		$out  = array_fill_keys( SeverityManager::STATUSES, 0 );
		foreach ( (array) $rows as $row ) {
			$out[ $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}
}
