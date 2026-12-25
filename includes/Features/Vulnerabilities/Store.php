<?php
/**
 * Tables and queries for vulnerabilities and components.
 *
 * @package Helix
 */

namespace Helix\Features\Vulnerabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Data access. Every query is prepared; table names come from $wpdb->prefix only.
 */
class Store {

	/**
	 * Severity order (rank 0 = worst).
	 */
	const SEVERITIES = array( 'critical', 'high', 'medium', 'low' );

	/**
	 * State option (last refresh, errors).
	 */
	const STATE_OPTION = 'helix_vulns_state';

	/**
	 * Table name.
	 *
	 * @param string $name items|components|files.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		$map = array(
			'items'      => 'vulns_items',
			'components' => 'vulns_components',
			'files'      => 'vulns_files',
		);
		return $wpdb->prefix . 'hlx_' . ( isset( $map[ $name ] ) ? $map[ $name ] : 'vulns_items' );
	}

	/**
	 * Schema (dbDelta format).
	 *
	 * @return string[]
	 */
	public static function schema() {
		return array(
			"CREATE TABLE {prefix}vulns_items (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ukey char(32) NOT NULL DEFAULT '',
  component_type varchar(10) NOT NULL DEFAULT '',
  slug varchar(190) NOT NULL DEFAULT '',
  name varchar(255) NOT NULL DEFAULT '',
  version varchar(50) NOT NULL DEFAULT '',
  uuid varchar(64) NOT NULL DEFAULT '',
  title varchar(500) NOT NULL DEFAULT '',
  description text NULL,
  cve varchar(40) NOT NULL DEFAULT '',
  cvss decimal(3,1) NULL,
  severity varchar(10) NOT NULL DEFAULT 'medium',
  rated tinyint(1) NOT NULL DEFAULT 1,
  affected varchar(190) NOT NULL DEFAULT '',
  fixed_in varchar(50) NOT NULL DEFAULT '',
  unfixed tinyint(1) NOT NULL DEFAULT 0,
  refs text NULL,
  published date NULL,
  ignored tinyint(1) NOT NULL DEFAULT 0,
  first_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  last_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  UNIQUE KEY ukey (ukey),
  KEY component (component_type,slug),
  KEY severity (severity),
  KEY ignored (ignored)
) {charset};",
			"CREATE TABLE {prefix}vulns_components (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ckey char(32) NOT NULL DEFAULT '',
  component_type varchar(10) NOT NULL DEFAULT '',
  slug varchar(190) NOT NULL DEFAULT '',
  name varchar(255) NOT NULL DEFAULT '',
  version varchar(50) NOT NULL DEFAULT '',
  active tinyint(1) NOT NULL DEFAULT 0,
  on_wporg tinyint(1) NOT NULL DEFAULT 2,
  closed tinyint(1) NOT NULL DEFAULT 0,
  closed_reason varchar(190) NOT NULL DEFAULT '',
  closed_date date NULL,
  last_updated datetime NULL,
  latest_version varchar(50) NOT NULL DEFAULT '',
  abandoned tinyint(1) NOT NULL DEFAULT 0,
  vuln_count int(10) unsigned NOT NULL DEFAULT 0,
  max_severity varchar(10) NOT NULL DEFAULT '',
  error varchar(190) NOT NULL DEFAULT '',
  checked_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  UNIQUE KEY ckey (ckey),
  KEY component_type (component_type),
  KEY flags (closed,abandoned)
) {charset};",
			"CREATE TABLE {prefix}vulns_files (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  phash char(32) NOT NULL DEFAULT '',
  path varchar(1024) NOT NULL DEFAULT '',
  area varchar(12) NOT NULL DEFAULT '',
  component varchar(190) NOT NULL DEFAULT '',
  comp_version varchar(50) NOT NULL DEFAULT '',
  base_md5 varchar(40) NOT NULL DEFAULT '',
  base_size bigint(20) unsigned NOT NULL DEFAULT 0,
  cur_md5 varchar(40) NOT NULL DEFAULT '',
  cur_size bigint(20) unsigned NOT NULL DEFAULT 0,
  cur_mtime int(10) unsigned NOT NULL DEFAULT 0,
  state varchar(12) NOT NULL DEFAULT 'ok',
  official tinyint(1) NOT NULL DEFAULT -1,
  suspicious tinyint(1) NOT NULL DEFAULT 0,
  seen_run int(10) unsigned NOT NULL DEFAULT 0,
  baseline_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  changed_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY phash (phash),
  KEY state (state),
  KEY area (area),
  KEY component (component),
  KEY official (official),
  KEY suspicious (suspicious),
  KEY seen_run (seen_run)
) {charset};",
		);
	}

	/**
	 * Whether our tables exist (feature may be enabled before dbDelta ran).
	 *
	 * @return bool
	 */
	public static function ready() {
		global $wpdb;
		static $ready = null;
		if ( null === $ready ) {
			$table = self::table( 'items' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ready = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}
		return $ready;
	}

	/**
	 * Severity from a CVSS score.
	 *
	 * @param float|null $score Score.
	 * @return string
	 */
	public static function severity_from_cvss( $score ) {
		if ( null === $score ) {
			return 'medium';
		}
		$score = (float) $score;
		if ( $score >= 9.0 ) {
			return 'critical';
		}
		if ( $score >= 7.0 ) {
			return 'high';
		}
		if ( $score >= 4.0 ) {
			return 'medium';
		}
		return 'low';
	}

	/**
	 * Rank of a severity (lower = worse).
	 *
	 * @param string $severity Severity.
	 * @return int
	 */
	public static function rank( $severity ) {
		$i = array_search( (string) $severity, self::SEVERITIES, true );
		return false === $i ? 9 : (int) $i;
	}

	/**
	 * Component key.
	 *
	 * @param string $type Type.
	 * @param string $slug Slug.
	 * @return string
	 */
	public static function ckey( $type, $slug ) {
		return md5( $type . '|' . $slug );
	}

	/**
	 * Upsert a component row.
	 *
	 * @param array $c Component fields.
	 * @return void
	 */
	public static function save_component( array $c ) {
		global $wpdb;
		$table = self::table( 'components' );
		$row   = array(
			'ckey'           => self::ckey( $c['component_type'], $c['slug'] ),
			'component_type' => (string) $c['component_type'],
			'slug'           => substr( (string) $c['slug'], 0, 190 ),
			'name'           => substr( wp_strip_all_tags( (string) $c['name'] ), 0, 255 ),
			'version'        => substr( (string) $c['version'], 0, 50 ),
			'active'         => empty( $c['active'] ) ? 0 : 1,
			'on_wporg'       => isset( $c['on_wporg'] ) ? (int) $c['on_wporg'] : 2,
			'closed'         => empty( $c['closed'] ) ? 0 : 1,
			'closed_reason'  => isset( $c['closed_reason'] ) ? substr( sanitize_text_field( (string) $c['closed_reason'] ), 0, 190 ) : '',
			'closed_date'    => ! empty( $c['closed_date'] ) ? (string) $c['closed_date'] : null,
			'last_updated'   => ! empty( $c['last_updated'] ) ? (string) $c['last_updated'] : null,
			'latest_version' => isset( $c['latest_version'] ) ? substr( (string) $c['latest_version'], 0, 50 ) : '',
			'abandoned'      => empty( $c['abandoned'] ) ? 0 : 1,
			'vuln_count'     => isset( $c['vuln_count'] ) ? (int) $c['vuln_count'] : 0,
			'max_severity'   => isset( $c['max_severity'] ) ? (string) $c['max_severity'] : '',
			'error'          => isset( $c['error'] ) ? substr( (string) $c['error'], 0, 190 ) : '',
			'checked_at'     => gmdate( 'Y-m-d H:i:s' ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->replace( $table, $row );
	}

	/**
	 * Upsert one vulnerability (keeps first_seen and the ignored flag).
	 *
	 * @param array $v Vulnerability fields.
	 * @return bool True when the row is new.
	 */
	public static function save_vuln( array $v ) {
		global $wpdb;
		$table = self::table( 'items' );
		$ukey  = md5( $v['component_type'] . '|' . $v['slug'] . '|' . $v['uuid'] );
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE ukey = %s", $ukey ) );
		$fields = array(
			'component_type' => (string) $v['component_type'],
			'slug'           => substr( (string) $v['slug'], 0, 190 ),
			'name'           => substr( (string) $v['name'], 0, 255 ),
			'version'        => substr( (string) $v['version'], 0, 50 ),
			'uuid'           => substr( (string) $v['uuid'], 0, 64 ),
			'title'          => substr( (string) $v['title'], 0, 500 ),
			'description'    => (string) $v['description'],
			'cve'            => substr( (string) $v['cve'], 0, 40 ),
			'cvss'           => null === $v['cvss'] ? null : (float) $v['cvss'],
			'severity'       => (string) $v['severity'],
			'rated'          => empty( $v['rated'] ) ? 0 : 1,
			'affected'       => substr( (string) $v['affected'], 0, 190 ),
			'fixed_in'       => substr( (string) $v['fixed_in'], 0, 50 ),
			'unfixed'        => empty( $v['unfixed'] ) ? 0 : 1,
			'refs'           => wp_json_encode( $v['refs'] ),
			'published'      => $v['published'] ? (string) $v['published'] : null,
			'last_seen'      => $now,
		);
		if ( $exists ) {
			$wpdb->update( $table, $fields, array( 'id' => $exists ) );
			$new = false;
		} else {
			$fields['ukey']       = $ukey;
			$fields['first_seen'] = $now;
			$fields['ignored']    = 0;
			$wpdb->insert( $table, $fields );
			$new = true;
		}
		// phpcs:enable
		return $new;
	}

	/**
	 * Remove vulnerabilities of a component that were not seen since $since (fixed by an update).
	 *
	 * @param string $type  Type.
	 * @param string $slug  Slug.
	 * @param string $since MySQL datetime (UTC).
	 * @return int Rows removed.
	 */
	public static function prune_component( $type, $slug, $since ) {
		global $wpdb;
		$table = self::table( 'items' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE component_type = %s AND slug = %s AND last_seen < %s", $type, $slug, $since ) );
	}

	/**
	 * Remove components (and their vulnerabilities) that are no longer installed.
	 *
	 * @param array $keep ckeys still installed.
	 * @return void
	 */
	public static function prune_uninstalled( array $keep ) {
		global $wpdb;
		$ct   = self::table( 'components' );
		$it   = self::table( 'items' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT ckey, component_type, slug FROM {$ct}", ARRAY_A );
		foreach ( (array) $rows as $row ) {
			if ( in_array( $row['ckey'], $keep, true ) ) {
				continue;
			}
			$wpdb->delete( $ct, array( 'ckey' => $row['ckey'] ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$it} WHERE component_type = %s AND slug = %s", $row['component_type'], $row['slug'] ) );
		}
		// phpcs:enable
	}

	/**
	 * Query vulnerabilities.
	 *
	 * @param array $args severity[], type, status open|ignored|all, q, orderby, order, page, per_page.
	 * @return array items, total.
	 */
	public static function query_vulns( array $args ) {
		global $wpdb;
		$table  = self::table( 'items' );
		$where  = array( '1=1' );
		$params = array();
		$sev    = isset( $args['severity'] ) ? array_values( array_intersect( (array) $args['severity'], self::SEVERITIES ) ) : array();
		if ( $sev ) {
			$where[] = 'severity IN (' . implode( ',', array_fill( 0, count( $sev ), '%s' ) ) . ')';
			$params  = array_merge( $params, $sev );
		}
		$types = isset( $args['type'] ) ? array_values( array_intersect( (array) $args['type'], array( 'core', 'plugin', 'theme' ) ) ) : array();
		if ( $types ) {
			$where[] = 'component_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
			$params  = array_merge( $params, $types );
		}
		$status = isset( $args['status'] ) ? (string) $args['status'] : 'open';
		if ( 'ignored' === $status ) {
			$where[] = 'ignored = 1';
		} elseif ( 'all' !== $status ) {
			$where[] = 'ignored = 0';
		}
		if ( ! empty( $args['fix'] ) ) {
			if ( 'available' === $args['fix'] ) {
				$where[] = "unfixed = 0 AND fixed_in <> ''";
			} elseif ( 'none' === $args['fix'] ) {
				$where[] = "( unfixed = 1 OR fixed_in = '' )";
			}
		}
		if ( ! empty( $args['q'] ) ) {
			$like    = '%' . $wpdb->esc_like( (string) $args['q'] ) . '%';
			$where[] = '( title LIKE %s OR name LIKE %s OR slug LIKE %s OR cve LIKE %s )';
			$params  = array_merge( $params, array( $like, $like, $like, $like ) );
		}
		if ( ! empty( $args['component'] ) ) {
			$where[]  = 'slug = %s';
			$params[] = (string) $args['component'];
		}
		$orders  = array(
			'severity'  => "FIELD(severity,'critical','high','medium','low') %s, cvss DESC",
			'cvss'      => 'cvss %s',
			'component' => 'name %s',
			'published' => 'published %s',
			'first_seen' => 'first_seen %s',
		);
		$orderby = isset( $args['orderby'], $orders[ $args['orderby'] ] ) ? $args['orderby'] : 'severity';
		$dir     = isset( $args['order'] ) && 'desc' === strtolower( (string) $args['order'] ) ? 'DESC' : 'ASC';
		if ( 'severity' === $orderby && ! isset( $args['order'] ) ) {
			$dir = 'ASC';
		}
		$order    = sprintf( $orders[ $orderby ], $dir ) . ', id ASC';
		$page     = max( 1, (int) ( isset( $args['page'] ) ? $args['page'] : 1 ) );
		$per_page = min( 100, max( 1, (int) ( isset( $args['per_page'] ) ? $args['per_page'] : 25 ) ) );
		$sql_w    = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_w}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$list_sql  = "SELECT * FROM {$table} WHERE {$sql_w} ORDER BY {$order} LIMIT %d OFFSET %d";
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );
		// phpcs:enable
		return array(
			'items'    => array_map( array( __CLASS__, 'vuln_to_api' ), (array) $rows ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * API shape for a vulnerability row.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function vuln_to_api( $r ) {
		$refs = json_decode( (string) $r['refs'], true );
		return array(
			'id'             => (int) $r['id'],
			'component_type' => (string) $r['component_type'],
			'slug'           => (string) $r['slug'],
			'name'           => (string) $r['name'],
			'version'        => (string) $r['version'],
			'uuid'           => (string) $r['uuid'],
			'title'          => (string) $r['title'],
			'description'    => (string) $r['description'],
			'cve'            => (string) $r['cve'],
			'cvss'           => null === $r['cvss'] ? null : (float) $r['cvss'],
			'severity'       => (string) $r['severity'],
			'rated'          => (bool) (int) $r['rated'],
			'affected'       => (string) $r['affected'],
			'fixed_in'       => (string) $r['fixed_in'],
			'unfixed'        => (bool) (int) $r['unfixed'],
			'refs'           => is_array( $refs ) ? $refs : array(),
			'published'      => $r['published'] ? (string) $r['published'] : null,
			'ignored'        => (bool) (int) $r['ignored'],
			'first_seen'     => mysql2date( 'c', $r['first_seen'] . '+00:00', false ),
			'last_seen'      => mysql2date( 'c', $r['last_seen'] . '+00:00', false ),
		);
	}

	/**
	 * All open vulnerabilities (bounded) for filters / modules.
	 *
	 * @param int $limit Limit.
	 * @return array API rows.
	 */
	public static function open_vulns( $limit = 500 ) {
		if ( ! self::ready() ) {
			return array();
		}
		global $wpdb;
		$table = self::table( 'items' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE ignored = 0 ORDER BY FIELD(severity,'critical','high','medium','low'), cvss DESC LIMIT %d", (int) $limit ), ARRAY_A );
		return array_map( array( __CLASS__, 'vuln_to_api' ), (array) $rows );
	}

	/**
	 * Counts by severity (open only) plus totals.
	 *
	 * @return array
	 */
	public static function counts() {
		$out = array(
			'critical'   => 0,
			'high'       => 0,
			'medium'     => 0,
			'low'        => 0,
			'open'       => 0,
			'ignored'    => 0,
			'components' => 0,
			'fixable'    => 0,
		);
		if ( ! self::ready() ) {
			return $out;
		}
		global $wpdb;
		$table = self::table( 'items' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT severity, ignored, COUNT(*) AS n FROM {$table} GROUP BY severity, ignored", ARRAY_A );
		foreach ( (array) $rows as $row ) {
			if ( (int) $row['ignored'] ) {
				$out['ignored'] += (int) $row['n'];
				continue;
			}
			if ( isset( $out[ $row['severity'] ] ) ) {
				$out[ $row['severity'] ] += (int) $row['n'];
			}
			$out['open'] += (int) $row['n'];
		}
		$out['components'] = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT component_type, slug) FROM {$table} WHERE ignored = 0" );
		$out['fixable']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE ignored = 0 AND unfixed = 0 AND fixed_in <> ''" );
		// phpcs:enable
		return $out;
	}

	/**
	 * Components list.
	 *
	 * @param array $args flag (closed|abandoned|vulnerable|unlisted), type, q, page, per_page.
	 * @return array items, total.
	 */
	public static function query_components( array $args ) {
		global $wpdb;
		$table  = self::table( 'components' );
		$where  = array( '1=1' );
		$params = array();
		$flag   = isset( $args['flag'] ) ? (string) $args['flag'] : '';
		if ( 'closed' === $flag ) {
			$where[] = 'closed = 1';
		} elseif ( 'abandoned' === $flag ) {
			$where[] = 'abandoned = 1';
		} elseif ( 'vulnerable' === $flag ) {
			$where[] = 'vuln_count > 0';
		} elseif ( 'unlisted' === $flag ) {
			$where[] = 'on_wporg = 0';
		}
		if ( ! empty( $args['type'] ) && in_array( $args['type'], array( 'core', 'plugin', 'theme' ), true ) ) {
			$where[]  = 'component_type = %s';
			$params[] = (string) $args['type'];
		}
		if ( ! empty( $args['q'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['q'] ) . '%';
			$where[]  = '( name LIKE %s OR slug LIKE %s )';
			$params[] = $like;
			$params[] = $like;
		}
		$page     = max( 1, (int) ( isset( $args['page'] ) ? $args['page'] : 1 ) );
		$per_page = min( 100, max( 1, (int) ( isset( $args['per_page'] ) ? $args['per_page'] : 50 ) ) );
		$sql_w    = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_w}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$sql_w} ORDER BY vuln_count DESC, closed DESC, abandoned DESC, FIELD(component_type,'core','plugin','theme'), name ASC LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = self::component_to_api( $r );
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * API shape of a component row.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function component_to_api( $r ) {
		return array(
			'id'             => (int) $r['id'],
			'component_type' => (string) $r['component_type'],
			'slug'           => (string) $r['slug'],
			'name'           => (string) $r['name'],
			'version'        => (string) $r['version'],
			'active'         => (bool) (int) $r['active'],
			'on_wporg'       => 2 === (int) $r['on_wporg'] ? null : (bool) (int) $r['on_wporg'],
			'closed'         => (bool) (int) $r['closed'],
			'closed_reason'  => (string) $r['closed_reason'],
			'closed_date'    => $r['closed_date'] ? (string) $r['closed_date'] : null,
			'last_updated'   => $r['last_updated'] ? mysql2date( 'c', $r['last_updated'] . '+00:00', false ) : null,
			'latest_version' => (string) $r['latest_version'],
			'abandoned'      => (bool) (int) $r['abandoned'],
			'vuln_count'     => (int) $r['vuln_count'],
			'max_severity'   => (string) $r['max_severity'],
			'error'          => (string) $r['error'],
			'checked_at'     => mysql2date( 'c', $r['checked_at'] . '+00:00', false ),
		);
	}

	/**
	 * Flagged components (closed / abandoned), bounded.
	 *
	 * @return array
	 */
	public static function flagged_components() {
		if ( ! self::ready() ) {
			return array();
		}
		global $wpdb;
		$table = self::table( 'components' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE closed = 1 OR abandoned = 1 ORDER BY closed DESC, name ASC LIMIT 200", ARRAY_A );
		return array_map( array( __CLASS__, 'component_to_api' ), (array) $rows );
	}

	/**
	 * Component row count.
	 *
	 * @return int
	 */
	public static function component_count() {
		if ( ! self::ready() ) {
			return 0;
		}
		global $wpdb;
		$table = self::table( 'components' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * Ignore / restore a vulnerability.
	 *
	 * @param int  $id      Id.
	 * @param bool $ignored Ignored.
	 * @return array|null Row.
	 */
	public static function set_ignored( $id, $ignored ) {
		global $wpdb;
		$table = self::table( 'items' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $table, array( 'ignored' => $ignored ? 1 : 0 ), array( 'id' => (int) $id ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		// phpcs:enable
		return $row ? self::vuln_to_api( $row ) : null;
	}

	/**
	 * Refresh state.
	 *
	 * @return array
	 */
	public static function state() {
		$s = get_option( self::STATE_OPTION, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'last_checked' => null,
				'last_job'     => '',
				'checked'      => 0,
				'failed'       => 0,
				'skipped'      => array(),
				'error'        => '',
				'trigger'      => '',
			)
		);
	}

	/**
	 * Save state.
	 *
	 * @param array $state State.
	 * @return void
	 */
	public static function save_state( array $state ) {
		update_option( self::STATE_OPTION, $state, false );
	}
}
