<?php
/**
 * Storage for audit runs and per-page results.
 *
 * @package Helix
 */

namespace Helix\Features\Audits;

defined( 'ABSPATH' ) || exit;

/**
 * All SQL for the audits feature lives here.
 */
final class Repository {

	/**
	 * Runs kept per kind.
	 */
	const KEEP_RUNS = 12;

	/**
	 * Table name.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_' . $name;
	}

	/**
	 * Whether our tables exist (cheap, cached per request).
	 *
	 * @return bool
	 */
	public static function ready() {
		static $ready = null;
		if ( null === $ready ) {
			global $wpdb;
			$t     = self::table( 'audits_runs' );
			$ready = ( $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $ready;
	}

	/**
	 * Current UTC datetime.
	 *
	 * @return string
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/* ---------------------------------------------------------------- runs */

	/**
	 * Create a run.
	 *
	 * @param string $kind  a11y|seo.
	 * @param array  $queue URLs.
	 * @param string $status Initial status.
	 * @return int Run id.
	 */
	public static function create_run( $kind, array $queue, $status = 'running' ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table( 'audits_runs' ),
			array(
				'kind'       => $kind,
				'status'     => $status,
				'started_at' => self::now(),
				'total'      => count( $queue ),
				'done'       => 0,
				'queue'      => wp_json_encode( array_values( $queue ) ),
				'summary'    => '{}',
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		self::prune( $kind );
		return $id;
	}

	/**
	 * Update a run.
	 *
	 * @param int   $id     Run id.
	 * @param array $fields Fields (queue/summary arrays are JSON-encoded).
	 * @return void
	 */
	public static function update_run( $id, array $fields ) {
		global $wpdb;
		foreach ( array( 'queue', 'summary' ) as $json ) {
			if ( isset( $fields[ $json ] ) && is_array( $fields[ $json ] ) ) {
				$fields[ $json ] = wp_json_encode( 'queue' === $json ? array_values( $fields[ $json ] ) : $fields[ $json ] );
			}
		}
		$wpdb->update( self::table( 'audits_runs' ), $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Increment done counter atomically.
	 *
	 * @param int $id Run id.
	 * @return void
	 */
	public static function bump_done( $id ) {
		global $wpdb;
		$t = self::table( 'audits_runs' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET done = LEAST(total, done + 1) WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Get a run (decoded).
	 *
	 * @param int $id Run id.
	 * @return array|null
	 */
	public static function run( $id ) {
		global $wpdb;
		$t   = self::table( 'audits_runs' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? self::decode_run( $row ) : null;
	}

	/**
	 * Latest run of a kind, optionally only finished ones.
	 *
	 * @param string $kind     Kind.
	 * @param bool   $finished Only status=done.
	 * @return array|null
	 */
	public static function latest_run( $kind, $finished = false ) {
		global $wpdb;
		$t   = self::table( 'audits_runs' );
		$sql = $finished
			? $wpdb->prepare( "SELECT * FROM {$t} WHERE kind = %s AND status = 'done' ORDER BY id DESC LIMIT 1", $kind ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: $wpdb->prepare( "SELECT * FROM {$t} WHERE kind = %s ORDER BY id DESC LIMIT 1", $kind ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		return $row ? self::decode_run( $row ) : null;
	}

	/**
	 * Active (unfinished) run of a kind.
	 *
	 * @param string $kind Kind.
	 * @return array|null
	 */
	public static function active_run( $kind ) {
		$run = self::latest_run( $kind );
		if ( $run && in_array( $run['status'], array( 'running', 'discovering' ), true ) ) {
			// Stale after 2 hours: mark failed so a new run can start.
			if ( strtotime( $run['started_at'] . ' UTC' ) < time() - 2 * HOUR_IN_SECONDS ) {
				self::update_run(
					$run['id'],
					array(
						'status'      => 'failed',
						'finished_at' => self::now(),
					)
				);
				return null;
			}
			return $run;
		}
		return null;
	}

	/**
	 * Finished runs for the trend chart (oldest first).
	 *
	 * @param string $kind  Kind.
	 * @param int    $limit Limit.
	 * @return array
	 */
	public static function trend( $kind, $limit = 12 ) {
		global $wpdb;
		$t    = self::table( 'audits_runs' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, started_at, finished_at, total, done, summary FROM {$t} WHERE kind = %s AND status = 'done' ORDER BY id DESC LIMIT %d", $kind, (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array();
		foreach ( array_reverse( (array) $rows ) as $row ) {
			$summary = json_decode( (string) $row['summary'], true );
			$out[]   = array(
				'id'          => (int) $row['id'],
				'finished_at' => self::iso( $row['finished_at'] ),
				'pages'       => (int) $row['done'],
				'totals'      => is_array( $summary ) && isset( $summary['totals'] ) ? $summary['totals'] : array(),
			);
		}
		return $out;
	}

	/**
	 * Decode JSON columns + cast.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function decode_run( array $row ) {
		$queue   = json_decode( (string) $row['queue'], true );
		$summary = json_decode( (string) $row['summary'], true );
		return array(
			'id'          => (int) $row['id'],
			'kind'        => (string) $row['kind'],
			'status'      => (string) $row['status'],
			'started_at'  => (string) $row['started_at'],
			'finished_at' => $row['finished_at'] ? (string) $row['finished_at'] : null,
			'total'       => (int) $row['total'],
			'done'        => (int) $row['done'],
			'queue'       => is_array( $queue ) ? $queue : array(),
			'summary'     => is_array( $summary ) ? $summary : array(),
		);
	}

	/**
	 * Public shape of a run.
	 *
	 * @param array|null $run Run.
	 * @return array|null
	 */
	public static function public_run( $run ) {
		if ( ! $run ) {
			return null;
		}
		return array(
			'id'          => $run['id'],
			'kind'        => $run['kind'],
			'status'      => $run['status'],
			'started_at'  => self::iso( $run['started_at'] ),
			'finished_at' => self::iso( $run['finished_at'] ),
			'total'       => $run['total'],
			'done'        => $run['done'],
			'summary'     => $run['summary'],
		);
	}

	/**
	 * MySQL UTC datetime to ISO 8601.
	 *
	 * @param string|null $dt Datetime.
	 * @return string|null
	 */
	public static function iso( $dt ) {
		if ( ! $dt || '0000-00-00 00:00:00' === $dt ) {
			return null;
		}
		return gmdate( 'c', (int) strtotime( $dt . ' UTC' ) );
	}

	/**
	 * Drop old runs and their pages.
	 *
	 * @param string $kind Kind.
	 * @return void
	 */
	public static function prune( $kind ) {
		global $wpdb;
		$t   = self::table( 'audits_runs' );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE kind = %s ORDER BY id DESC LIMIT 1000 OFFSET %d", $kind, self::KEEP_RUNS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $ids ) {
			return;
		}
		$ids   = array_map( 'intval', $ids );
		$in    = implode( ',', $ids );
		$pages = self::table( 'a11y' === $kind ? 'audits_a11y' : 'audits_seo' );
		$wpdb->query( "DELETE FROM {$pages} WHERE run_id IN ({$in})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$t} WHERE id IN ({$in})" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/* ---------------------------------------------------------------- pages */

	/**
	 * Insert a page row.
	 *
	 * @param string $kind a11y|seo.
	 * @param array  $row  Columns.
	 * @return int
	 */
	public static function insert_page( $kind, array $row ) {
		global $wpdb;
		foreach ( array( 'results', 'issues', 'data' ) as $json ) {
			if ( isset( $row[ $json ] ) && is_array( $row[ $json ] ) ) {
				$row[ $json ] = wp_json_encode( $row[ $json ] );
			}
		}
		$row['url_hash'] = md5( (string) $row['url'] );
		$wpdb->insert( self::table( 'a11y' === $kind ? 'audits_a11y' : 'audits_seo' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a page row.
	 *
	 * @param string $kind Kind.
	 * @param int    $id   Row id.
	 * @param array  $row  Columns.
	 * @return void
	 */
	public static function update_page( $kind, $id, array $row ) {
		global $wpdb;
		foreach ( array( 'issues', 'data' ) as $json ) {
			if ( isset( $row[ $json ] ) && is_array( $row[ $json ] ) ) {
				$row[ $json ] = wp_json_encode( $row[ $json ] );
			}
		}
		$wpdb->update( self::table( 'a11y' === $kind ? 'audits_a11y' : 'audits_seo' ), $row, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether a URL already has a row in a run.
	 *
	 * @param string $kind Kind.
	 * @param int    $run  Run id.
	 * @param string $url  URL.
	 * @return bool
	 */
	public static function has_page( $kind, $run, $url ) {
		global $wpdb;
		$t = self::table( 'a11y' === $kind ? 'audits_a11y' : 'audits_seo' );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE run_id = %d AND url_hash = %s LIMIT 1", (int) $run, md5( $url ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * All page rows of a run (light columns, used for aggregation).
	 *
	 * @param string $kind    Kind.
	 * @param int    $run     Run id.
	 * @param string $columns Columns SQL (internal constant strings only).
	 * @return array
	 */
	public static function run_pages( $kind, $run, $columns = '*' ) {
		global $wpdb;
		$t = self::table( 'a11y' === $kind ? 'audits_a11y' : 'audits_seo' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM {$t} WHERE run_id = %d ORDER BY id ASC LIMIT 2000", (int) $run ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Paginated page rows.
	 *
	 * @param string $kind Kind.
	 * @param array  $args run, page, per_page, orderby, order, search, issue, impact.
	 * @return array [ items, total ]
	 */
	public static function query_pages( $kind, array $args ) {
		global $wpdb;
		$t        = self::table( 'a11y' === $kind ? 'audits_a11y' : 'audits_seo' );
		$page     = max( 1, (int) $args['page'] );
		$per_page = min( 100, max( 1, (int) $args['per_page'] ) );
		$where    = array( $wpdb->prepare( 'run_id = %d', (int) $args['run'] ) );

		if ( ! empty( $args['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[] = $wpdb->prepare( '(url LIKE %s OR title LIKE %s)', $like, $like );
		}
		if ( 'seo' === $kind && ! empty( $args['issue'] ) ) {
			$where[] = $wpdb->prepare( 'issues LIKE %s', '%"' . $wpdb->esc_like( sanitize_key( $args['issue'] ) ) . '"%' );
		}
		if ( 'a11y' === $kind && ! empty( $args['impact'] ) && in_array( $args['impact'], array( 'critical', 'serious', 'moderate', 'minor' ), true ) ) {
			$where[] = sanitize_key( $args['impact'] ) . ' > 0';
		}
		if ( 'a11y' === $kind && ! empty( $args['rule'] ) ) {
			$where[] = $wpdb->prepare( 'results LIKE %s', '%"id":"' . $wpdb->esc_like( sanitize_key( $args['rule'] ) ) . '"%' );
		}

		$sortable = 'a11y' === $kind
			? array( 'url', 'title', 'violations', 'nodes', 'critical', 'serious', 'scanned_at' )
			: array( 'url', 'title', 'status_code', 'ttfb_ms', 'title_len', 'desc_len', 'h1_count', 'words', 'issue_count', 'crawled_at' );
		$orderby  = in_array( $args['orderby'], $sortable, true ) ? $args['orderby'] : ( 'a11y' === $kind ? 'violations' : 'issue_count' );
		$order    = 'asc' === strtolower( (string) $args['order'] ) ? 'ASC' : 'DESC';
		$sql_w    = implode( ' AND ', $where );
		$offset   = ( $page - 1 ) * $per_page;
		$cols     = 'a11y' === $kind
			? 'id, run_id, url, title, status, error, violations, nodes, critical, serious, moderate, minor, passes, incomplete, scanned_at'
			: 'id, run_id, url, status_code, ttfb_ms, title, title_len, desc_len, h1_count, words, canonical, noindex, in_sitemap, img_total, img_no_alt, redirects, issue_count, issues, crawled_at';

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE {$sql_w}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( "SELECT {$cols} FROM {$t} WHERE {$sql_w} ORDER BY {$orderby} {$order}, id ASC LIMIT {$offset}, {$per_page}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array( (array) $rows, $total );
	}

	/**
	 * One page row.
	 *
	 * @param string $kind Kind.
	 * @param int    $id   Id.
	 * @return array|null
	 */
	public static function page( $kind, $id ) {
		global $wpdb;
		$t = self::table( 'a11y' === $kind ? 'audits_a11y' : 'audits_seo' );
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $r ? $r : null;
	}

	/**
	 * Previous scan of the same URL (for per-page trend).
	 *
	 * @param string $kind Kind.
	 * @param string $url  URL.
	 * @param int    $limit Limit.
	 * @return array
	 */
	public static function url_history( $kind, $url, $limit = 10 ) {
		global $wpdb;
		$t    = self::table( 'a11y' === $kind ? 'audits_a11y' : 'audits_seo' );
		$cols = 'a11y' === $kind ? 'id, run_id, violations, nodes, critical, serious, scanned_at AS at' : 'id, run_id, issue_count, status_code, crawled_at AS at';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$cols} FROM {$t} WHERE url_hash = %s ORDER BY id DESC LIMIT %d", md5( $url ), (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_reverse( (array) $rows );
	}

	/**
	 * Delete everything (uninstall / reset).
	 *
	 * @return void
	 */
	public static function truncate() {
		global $wpdb;
		foreach ( array( 'audits_runs', 'audits_a11y', 'audits_seo' ) as $name ) {
			$t = self::table( $name );
			$wpdb->query( "DELETE FROM {$t}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
}
