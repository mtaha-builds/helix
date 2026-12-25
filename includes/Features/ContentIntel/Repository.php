<?php
/**
 * Storage for per-post content results ({prefix}hlx_content).
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * All queries prepared; list filters are whitelisted.
 */
final class Repository {

	/**
	 * Flags that can be filtered on.
	 *
	 * @var string[]
	 */
	const FLAGS = array( 'empty', 'placeholder', 'thin', 'duplicate', 'dup_title', 'stale', 'readability', 'long_sentences', 'passive', 'headings', 'no_featured', 'img_alt', 'ai_possible', 'ai_likely' );

	/**
	 * Advisory flags: shown, but a post with only these does not "need attention".
	 *
	 * @var string[]
	 */
	const ADVISORY = array( 'ai_possible', 'ai_likely', 'stale', 'long_sentences', 'passive' );

	/**
	 * Sortable columns.
	 *
	 * @var string[]
	 */
	const ORDERBY = array( 'score', 'ai_score', 'read_score', 'words', 'title', 'modified_gmt', 'post_type' );

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_content';
	}

	/**
	 * CREATE TABLE (dbDelta format with tokens).
	 *
	 * @return string
	 */
	public static function schema() {
		return 'CREATE TABLE {prefix}content (
  post_id bigint(20) unsigned NOT NULL,
  post_type varchar(40) NOT NULL DEFAULT \'\',
  title varchar(255) NOT NULL DEFAULT \'\',
  lang varchar(8) NOT NULL DEFAULT \'\',
  words int(10) unsigned NOT NULL DEFAULT 0,
  source varchar(16) NOT NULL DEFAULT \'\',
  score smallint(6) NOT NULL DEFAULT 0,
  ai_score smallint(6) NOT NULL DEFAULT -1,
  ai_band varchar(16) NOT NULL DEFAULT \'\',
  read_score smallint(6) NOT NULL DEFAULT -1,
  flags varchar(255) NOT NULL DEFAULT \'\',
  flag_count smallint(6) NOT NULL DEFAULT 0,
  dup_of bigint(20) unsigned NOT NULL DEFAULT 0,
  dup_sim smallint(6) NOT NULL DEFAULT 0,
  title_hash char(32) NOT NULL DEFAULT \'\',
  minhash varchar(512) NOT NULL DEFAULT \'\',
  details longtext NULL,
  modified_gmt datetime NOT NULL DEFAULT \'1970-01-01 00:00:00\',
  scanned_at datetime NOT NULL DEFAULT \'1970-01-01 00:00:00\',
  PRIMARY KEY  (post_id),
  KEY post_type (post_type),
  KEY score (score),
  KEY ai_score (ai_score),
  KEY title_hash (title_hash),
  KEY scanned_at (scanned_at)
) {charset};';
	}

	/**
	 * Whether the table exists.
	 *
	 * @return bool
	 */
	public static function exists() {
		global $wpdb;
		static $exists = null;
		if ( null === $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$exists = self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) );
		}
		return $exists;
	}

	/**
	 * Insert or replace one analysed record.
	 *
	 * @param array $r Record from Analyzer::analyse().
	 * @return void
	 */
	public static function save( array $r ) {
		global $wpdb;
		$flags = $r['flags'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->replace(
			self::table(),
			array(
				'post_id'      => (int) $r['post_id'],
				'post_type'    => substr( (string) $r['post_type'], 0, 40 ),
				'title'        => function_exists( 'mb_substr' ) ? mb_substr( (string) $r['title'], 0, 250 ) : substr( (string) $r['title'], 0, 250 ),
				'lang'         => (string) $r['lang'],
				'words'        => (int) $r['words'],
				'source'       => (string) $r['source'],
				'score'        => (int) $r['score'],
				'ai_score'     => null === $r['ai_score'] ? -1 : (int) $r['ai_score'],
				'ai_band'      => (string) $r['ai_band'],
				'read_score'   => null === $r['read_score'] ? -1 : (int) $r['read_score'],
				'flags'        => $flags ? ',' . implode( ',', $flags ) . ',' : '',
				'flag_count'   => count( array_diff( $flags, self::ADVISORY ) ),
				'dup_of'       => 0,
				'dup_sim'      => 0,
				'title_hash'   => (string) $r['title_hash'],
				'minhash'      => (string) $r['minhash'],
				'details'      => wp_json_encode( $r['details'] ),
				'modified_gmt' => preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $r['modified_gmt'] ) && '0000' !== substr( $r['modified_gmt'], 0, 4 ) ? $r['modified_gmt'] : '1970-01-01 00:00:00',
				'scanned_at'   => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%d', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Delete one row.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function delete( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::table(), array( 'post_id' => (int) $post_id ), array( '%d' ) );
	}

	/**
	 * Delete rows not touched since a time (posts removed or unpublished).
	 *
	 * @param string $since UTC datetime.
	 * @return int
	 */
	public static function delete_older_than( $since ) {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE scanned_at < %s", $since ) );
	}

	/**
	 * Add/remove a flag and adjust the score.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $flag    Flag.
	 * @param array  $extra   Extra columns.
	 * @return void
	 */
	public static function add_flag( $post_id, $flag, array $extra = array() ) {
		global $wpdb;
		$t   = self::table();
		$pen = isset( Analyzer::PENALTY[ $flag ] ) ? (int) Analyzer::PENALTY[ $flag ] : 0;
		$sql = "UPDATE {$t} SET flags = IF(flags = '', %s, CONCAT(flags, %s)), flag_count = flag_count + 1, score = GREATEST(0, score - %d)";
		$arg = array( ',' . $flag . ',', $flag . ',', $pen );
		if ( isset( $extra['dup_of'] ) ) {
			$sql  .= ', dup_of = %d, dup_sim = %d';
			$arg[] = (int) $extra['dup_of'];
			$arg[] = (int) $extra['dup_sim'];
		}
		$sql  .= ' WHERE post_id = %d AND flags NOT LIKE %s';
		$arg[] = (int) $post_id;
		$arg[] = '%,' . $wpdb->esc_like( $flag ) . ',%';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( $sql, $arg ) );
	}

	/**
	 * Rows for duplicate detection.
	 *
	 * @return array
	 */
	public static function signatures() {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results( "SELECT post_id, post_type, lang, minhash, title_hash FROM {$t}", ARRAY_A );
	}

	/**
	 * Paginated, filtered list.
	 *
	 * @param array $q Query: page, per_page, flag, type, band, search, orderby, order.
	 * @return array [ rows, total ]
	 */
	public static function query( array $q ) {
		global $wpdb;
		$t     = self::table();
		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $q['flag'] ) && in_array( $q['flag'], self::FLAGS, true ) ) {
			$where[] = 'flags LIKE %s';
			$args[]  = '%,' . $wpdb->esc_like( $q['flag'] ) . ',%';
		}
		if ( ! empty( $q['type'] ) ) {
			$where[] = 'post_type = %s';
			$args[]  = sanitize_key( $q['type'] );
		}
		if ( ! empty( $q['lang'] ) && in_array( $q['lang'], array( 'en', 'fr', 'other' ), true ) ) {
			$where[] = 'lang = %s';
			$args[]  = $q['lang'];
		}
		if ( ! empty( $q['band'] ) && in_array( $q['band'], array( 'unlikely', 'possible', 'likely', 'insufficient' ), true ) ) {
			$where[] = 'ai_band = %s';
			$args[]  = $q['band'];
		}
		if ( ! empty( $q['search'] ) ) {
			$where[] = 'title LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( (string) $q['search'] ) . '%';
		}
		$orderby = in_array( isset( $q['orderby'] ) ? $q['orderby'] : '', self::ORDERBY, true ) ? $q['orderby'] : 'score';
		$order   = isset( $q['order'] ) && 'desc' === strtolower( $q['order'] ) ? 'DESC' : 'ASC';
		$per     = max( 1, min( 100, (int) ( isset( $q['per_page'] ) ? $q['per_page'] : 20 ) ) );
		$page    = max( 1, (int) ( isset( $q['page'] ) ? $q['page'] : 1 ) );
		$w       = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$t} WHERE {$w}";
		$list_sql  = "SELECT post_id, post_type, title, lang, words, source, score, ai_score, ai_band, read_score, flags, flag_count, dup_of, dup_sim, modified_gmt, scanned_at FROM {$t} WHERE {$w} ORDER BY {$orderby} {$order}, post_id ASC LIMIT %d OFFSET %d";
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $args, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A );
		// phpcs:enable
		return array( $rows, $total );
	}

	/**
	 * One row.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public static function get( $post_id ) {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE post_id = %d", (int) $post_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Aggregate counts for the summary.
	 *
	 * @return array
	 */
	public static function summary() {
		global $wpdb;
		$t = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$agg   = $wpdb->get_row( "SELECT COUNT(*) AS total, COALESCE(ROUND(AVG(score)),0) AS avg_score, SUM(flag_count = 0) AS clean, SUM(score < 60) AS poor, SUM(score >= 60 AND score < 85) AS fair, SUM(score >= 85) AS good, MAX(scanned_at) AS last_scanned, COALESCE(SUM(words),0) AS words FROM {$t}", ARRAY_A );
		$bands = $wpdb->get_results( "SELECT ai_band, COUNT(*) AS n FROM {$t} GROUP BY ai_band", ARRAY_A );
		$types = $wpdb->get_results( "SELECT post_type, COUNT(*) AS n, ROUND(AVG(score)) AS avg FROM {$t} GROUP BY post_type ORDER BY n DESC", ARRAY_A );
		$langs = $wpdb->get_results( "SELECT lang, COUNT(*) AS n FROM {$t} GROUP BY lang", ARRAY_A );
		$flags = array();
		foreach ( self::FLAGS as $f ) {
			$flags[ $f ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE flags LIKE %s", '%,' . $wpdb->esc_like( $f ) . ',%' ) );
		}
		// phpcs:enable
		$band_out = array(
			'unlikely'     => 0,
			'possible'     => 0,
			'likely'       => 0,
			'insufficient' => 0,
		);
		foreach ( (array) $bands as $b ) {
			if ( isset( $band_out[ $b['ai_band'] ] ) ) {
				$band_out[ $b['ai_band'] ] = (int) $b['n'];
			}
		}
		$lang_out = array();
		foreach ( (array) $langs as $l ) {
			$lang_out[ (string) $l['lang'] ] = (int) $l['n'];
		}
		$type_out = array();
		foreach ( (array) $types as $ty ) {
			$obj        = get_post_type_object( $ty['post_type'] );
			$type_out[] = array(
				'type'  => (string) $ty['post_type'],
				'label' => $obj ? (string) $obj->labels->name : (string) $ty['post_type'],
				'count' => (int) $ty['n'],
				'avg'   => (int) $ty['avg'],
			);
		}
		return array(
			'total'        => (int) ( $agg ? $agg['total'] : 0 ),
			'avg_score'    => (int) ( $agg ? $agg['avg_score'] : 0 ),
			'clean'        => (int) ( $agg ? $agg['clean'] : 0 ),
			'distribution' => array(
				'good' => (int) ( $agg ? $agg['good'] : 0 ),
				'fair' => (int) ( $agg ? $agg['fair'] : 0 ),
				'poor' => (int) ( $agg ? $agg['poor'] : 0 ),
			),
			'words'        => (int) ( $agg ? $agg['words'] : 0 ),
			'last_scanned' => $agg && $agg['last_scanned'] ? gmdate( 'c', strtotime( $agg['last_scanned'] . ' UTC' ) ) : null,
			'flags'        => $flags,
			'ai'           => $band_out,
			'types'        => $type_out,
			'langs'        => $lang_out,
		);
	}

	/**
	 * Rows with a flag (for findings evidence).
	 *
	 * @param string $flag  Flag.
	 * @param int    $limit Limit.
	 * @return array [ rows, total ]
	 */
	public static function with_flag( $flag, $limit = 10 ) {
		list( $rows, $total ) = self::query(
			array(
				'flag'     => $flag,
				'per_page' => $limit,
				'orderby'  => 'score',
				'order'    => 'asc',
			)
		);
		return array( $rows, $total );
	}

	/**
	 * Drop all rows (used by uninstall via table drop; here for "reset results").
	 *
	 * @return void
	 */
	public static function truncate() {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "TRUNCATE TABLE {$t}" );
	}
}
