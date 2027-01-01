<?php
/**
 * Storage for links and where they appear.
 *
 * @package Helix
 */

namespace Helix\Features\Links;

defined( 'ABSPATH' ) || exit;

/**
 * All SQL for the links feature lives here.
 */
final class Repository {

	/**
	 * Statuses.
	 */
	const STATUSES = array( 'pending', 'ok', 'redirect', 'warning', 'broken', 'skipped' );

	/**
	 * Sortable columns.
	 */
	const SORTS = array(
		'url'        => 'u.url',
		'status'     => 'u.status',
		'code'       => 'u.http_code',
		'sources'    => 'u.source_count',
		'checked'    => 'u.checked_at',
		'time'       => 'u.response_ms',
		'first_seen' => 'u.first_seen',
	);

	/**
	 * URLs table.
	 *
	 * @return string
	 */
	public static function urls() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_links_urls';
	}

	/**
	 * Sources table.
	 *
	 * @return string
	 */
	public static function sources() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_links_sources';
	}

	/**
	 * Whether the tables exist (feature installed).
	 *
	 * @return bool
	 */
	public static function ready() {
		global $wpdb;
		static $ready = null;
		if ( null === $ready ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ready = self::urls() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::urls() ) ) );
		}
		return $ready;
	}

	/**
	 * Hash a normalised URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function hash( $url ) {
		return md5( (string) $url );
	}

	/**
	 * Insert or touch a URL row; returns its id.
	 *
	 * @param string $url  Normalised URL.
	 * @param string $kind internal|external.
	 * @param string $now  UTC datetime.
	 * @return int
	 */
	public static function upsert_url( $url, $kind, $now ) {
		global $wpdb;
		$table = self::urls();
		$hash  = self::hash( $url );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE url_hash = %s", $hash ) );
		if ( $id ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET last_seen = %s WHERE id = %d", $now, $id ) );
			return $id;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (url_hash, url, host, kind, status, first_seen, last_seen) VALUES (%s, %s, %s, %s, 'pending', %s, %s)",
				$hash,
				$url,
				substr( $host, 0, 190 ),
				'external' === $kind ? 'external' : 'internal',
				$now,
				$now
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE url_hash = %s", $hash ) );
		}
		// phpcs:enable
		return $id;
	}

	/**
	 * Replace the sources of one object (post, menu item set, widget).
	 *
	 * @param string $object_type post|menu|widget.
	 * @param int    $object_id   Id.
	 * @param array  $links       [ [ url, kind, field, anchor, subtype ] ].
	 * @param string $now         UTC datetime.
	 * @return int Links stored.
	 */
	public static function replace_sources( $object_type, $object_id, array $links, $now ) {
		global $wpdb;
		$table = self::sources();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE object_type = %s AND object_id = %d", $object_type, $object_id ) );
		$stored = 0;
		$seen   = array();
		foreach ( $links as $link ) {
			$key = $link['url'] . '|' . $link['field'] . '|' . $link['anchor'];
			if ( isset( $seen[ $key ] ) || $stored >= 500 ) {
				continue;
			}
			$seen[ $key ] = true;
			$url_id       = self::upsert_url( $link['url'], $link['kind'], $now );
			if ( ! $url_id ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				$table,
				array(
					'url_id'         => $url_id,
					'object_type'    => $object_type,
					'object_id'      => (int) $object_id,
					'object_subtype' => substr( (string) $link['subtype'], 0, 60 ),
					'field'          => substr( (string) $link['field'], 0, 40 ),
					'anchor'         => self::clip( (string) $link['anchor'], 255 ),
					'seen_at'        => $now,
				)
			);
			++$stored;
		}
		return $stored;
	}

	/**
	 * Multibyte-safe clip.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max chars.
	 * @return string
	 */
	public static function clip( $text, $max ) {
		$text = trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max - 1 ) . '…' : $text;
		}
		return strlen( $text ) > $max ? substr( $text, 0, $max - 3 ) . '...' : $text;
	}

	/**
	 * After a full extraction: drop sources not seen since $since, drop orphan URLs, recount.
	 *
	 * @param string $since UTC datetime the run started.
	 * @return void
	 */
	public static function prune( $since ) {
		global $wpdb;
		$s = self::sources();
		$u = self::urls();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$s} WHERE seen_at < %s", $since ) );
		$wpdb->query( "UPDATE {$u} u LEFT JOIN (SELECT url_id, COUNT(*) c FROM {$s} GROUP BY url_id) x ON x.url_id = u.id SET u.source_count = COALESCE(x.c, 0)" );
		$wpdb->query( "DELETE FROM {$u} WHERE source_count = 0" );
		// phpcs:enable
	}

	/**
	 * Next URLs to check: never checked first, then oldest.
	 *
	 * @param string   $before      Only rows checked before this UTC datetime (or never).
	 * @param bool     $external    Include external URLs.
	 * @param string[] $skip_hosts Hosts to leave for later (rate limited).
	 * @param int      $limit      Limit.
	 * @return array
	 */
	public static function due( $before, $external, array $skip_hosts, $limit = 40 ) {
		global $wpdb;
		$u     = self::urls();
		$where = array( 'ignored = 0' );
		$args  = array();
		if ( ! $external ) {
			$where[] = "kind = 'internal'";
		}
		$where[] = '(checked_at IS NULL OR checked_at < %s)';
		$args[]  = $before;
		$skip_hosts = array_slice( array_values( array_filter( array_map( 'strval', $skip_hosts ) ) ), 0, 200 );
		if ( $skip_hosts ) {
			$where[] = 'host NOT IN (' . implode( ',', array_fill( 0, count( $skip_hosts ), '%s' ) ) . ')';
			$args    = array_merge( $args, $skip_hosts );
		}
		$args[] = (int) $limit;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, host, kind, status, fail_count FROM {$u} WHERE " . implode( ' AND ', $where ) . ' ORDER BY (checked_at IS NULL) DESC, checked_at ASC, id ASC LIMIT %d', $args ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count URLs still due.
	 *
	 * @param string $before   UTC datetime.
	 * @param bool   $external Include external.
	 * @return int
	 */
	public static function due_count( $before, $external ) {
		global $wpdb;
		$u   = self::urls();
		$sql = "SELECT COUNT(*) FROM {$u} WHERE ignored = 0 AND (checked_at IS NULL OR checked_at < %s)";
		if ( ! $external ) {
			$sql .= " AND kind = 'internal'";
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $before ) );
	}

	/**
	 * Save a check result.
	 *
	 * @param int   $id     Id.
	 * @param array $result Checker result.
	 * @param int   $prev_fails Previous consecutive failure count.
	 * @return void
	 */
	public static function save_result( $id, array $result, $prev_fails ) {
		global $wpdb;
		$failed = in_array( $result['status'], array( 'broken', 'warning' ), true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::urls(),
			array(
				'status'         => $result['status'],
				'http_code'      => (int) $result['code'],
				'error_type'     => substr( (string) $result['error_type'], 0, 20 ),
				'error_message'  => self::clip( (string) $result['error_message'], 255 ),
				'final_url'      => (string) $result['final_url'],
				'redirect_count' => min( 255, (int) $result['redirects'] ),
				'response_ms'    => max( 0, (int) $result['time_ms'] ),
				'fail_count'     => $failed ? min( 65535, (int) $prev_fails + 1 ) : 0,
				'checked_at'     => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Reset rows so the next run checks them again.
	 *
	 * @param int[]  $ids Ids (empty = by status).
	 * @param string $status Optional status filter.
	 * @return int Rows.
	 */
	public static function mark_due( array $ids, $status = '' ) {
		global $wpdb;
		$u = self::urls();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( $ids ) {
			$ids = array_slice( array_filter( array_map( 'absint', $ids ) ), 0, 1000 );
			if ( ! $ids ) {
				return 0;
			}
			return (int) $wpdb->query( "UPDATE {$u} SET checked_at = NULL WHERE id IN (" . implode( ',', $ids ) . ')' );
		}
		if ( in_array( $status, self::STATUSES, true ) ) {
			return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$u} SET checked_at = NULL WHERE status = %s AND ignored = 0", $status ) );
		}
		// phpcs:enable
		return 0;
	}

	/**
	 * Ignore / un-ignore.
	 *
	 * @param int[] $ids     Ids.
	 * @param bool  $ignored Flag.
	 * @return int Rows.
	 */
	public static function set_ignored( array $ids, $ignored ) {
		global $wpdb;
		$ids = array_slice( array_filter( array_map( 'absint', $ids ) ), 0, 1000 );
		if ( ! $ids ) {
			return 0;
		}
		$u = self::urls();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$u} SET ignored = %d, ignored_by = %d WHERE id IN (" . implode( ',', $ids ) . ')', $ignored ? 1 : 0, $ignored ? get_current_user_id() : 0 ) );
	}

	/**
	 * Counts by status (non-ignored) + kinds + ignored.
	 *
	 * @return array
	 */
	public static function counts() {
		global $wpdb;
		$u   = self::urls();
		$out = array_fill_keys( self::STATUSES, 0 );
		$out = array_merge(
			$out,
			array(
				'total'    => 0,
				'ignored'  => 0,
				'internal' => 0,
				'external' => 0,
				'sources'  => 0,
			)
		);
		if ( ! self::ready() ) {
			return $out;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT status, kind, ignored, COUNT(*) c, SUM(source_count) s FROM {$u} GROUP BY status, kind, ignored", ARRAY_A );
		// phpcs:enable
		foreach ( (array) $rows as $r ) {
			$c = (int) $r['c'];
			$out['total']   += $c;
			$out['sources'] += (int) $r['s'];
			$out[ 'external' === $r['kind'] ? 'external' : 'internal' ] += $c;
			if ( (int) $r['ignored'] ) {
				$out['ignored'] += $c;
			} elseif ( isset( $out[ $r['status'] ] ) ) {
				$out[ $r['status'] ] += $c;
			}
		}
		return $out;
	}

	/**
	 * Paginated list.
	 *
	 * @param array $args status, kind, q, host, error, ignored (0|1|all), sort, order, page, per_page.
	 * @return array [ items, total ]
	 */
	public static function query( array $args ) {
		global $wpdb;
		$u      = self::urls();
		$s      = self::sources();
		$where  = array( '1=1' );
		$params = array();

		$ignored = isset( $args['ignored'] ) ? (string) $args['ignored'] : '0';
		if ( '1' === $ignored ) {
			$where[] = 'u.ignored = 1';
		} elseif ( 'all' !== $ignored ) {
			$where[] = 'u.ignored = 0';
		}
		$statuses = array_values( array_intersect( self::STATUSES, (array) ( isset( $args['status'] ) ? $args['status'] : array() ) ) );
		if ( $statuses ) {
			$where[] = 'u.status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$params  = array_merge( $params, $statuses );
		}
		if ( ! empty( $args['kind'] ) && in_array( $args['kind'], array( 'internal', 'external' ), true ) ) {
			$where[]  = 'u.kind = %s';
			$params[] = $args['kind'];
		}
		if ( ! empty( $args['error'] ) ) {
			$where[]  = 'u.error_type = %s';
			$params[] = (string) $args['error'];
		}
		if ( ! empty( $args['host'] ) ) {
			$where[]  = 'u.host = %s';
			$params[] = strtolower( (string) $args['host'] );
		}
		if ( ! empty( $args['object_type'] ) && ! empty( $args['object_id'] ) ) {
			$where[]  = "u.id IN (SELECT url_id FROM {$s} WHERE object_type = %s AND object_id = %d)";
			$params[] = (string) $args['object_type'];
			$params[] = (int) $args['object_id'];
		}
		if ( isset( $args['q'] ) && '' !== trim( (string) $args['q'] ) ) {
			$like     = '%' . $wpdb->esc_like( trim( (string) $args['q'] ) ) . '%';
			$where[]  = "(u.url LIKE %s OR u.final_url LIKE %s OR u.id IN (SELECT url_id FROM {$s} WHERE anchor LIKE %s))";
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$sorts = self::SORTS;
		$sort  = isset( $args['sort'] ) && is_string( $args['sort'] ) && isset( $sorts[ $args['sort'] ] ) ? $sorts[ $args['sort'] ] : '';
		$order = isset( $args['order'] ) && 'asc' === strtolower( (string) $args['order'] ) ? 'ASC' : 'DESC';
		if ( '' === $sort ) {
			// Default: worst first, most used first.
			$order_sql = "FIELD(u.status,'broken','warning','redirect','pending','ok','skipped') ASC, u.source_count DESC, u.id ASC";
		} else {
			$order_sql = $sort . ' ' . $order . ', u.id ASC';
		}

		$page     = max( 1, (int) ( isset( $args['page'] ) ? $args['page'] : 1 ) );
		$per_page = min( 100, max( 1, (int) ( isset( $args['per_page'] ) ? $args['per_page'] : 25 ) ) );
		$offset   = ( $page - 1 ) * $per_page;
		$wsql     = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders
		$count_sql = "SELECT COUNT(*) FROM {$u} u WHERE {$wsql}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$list_sql  = "SELECT u.* FROM {$u} u WHERE {$wsql} ORDER BY {$order_sql} LIMIT %d OFFSET %d";
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:enable

		$rows    = is_array( $rows ) ? $rows : array();
		$sources = self::sources_for( wp_list_pluck( $rows, 'id' ), 3 );
		$items   = array();
		foreach ( $rows as $row ) {
			$items[] = self::shape( $row, isset( $sources[ (int) $row['id'] ] ) ? $sources[ (int) $row['id'] ] : array() );
		}
		return array( $items, $total );
	}

	/**
	 * One URL row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$u = self::urls();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$u} WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Sources for URL ids (first $per sources each).
	 *
	 * @param array $ids Ids.
	 * @param int   $per Max per URL (0 = all, capped at 500).
	 * @return array url_id => sources[]
	 */
	public static function sources_for( array $ids, $per = 3 ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$s = self::sources();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT * FROM {$s} WHERE url_id IN (" . implode( ',', $ids ) . ') ORDER BY url_id ASC, id ASC LIMIT ' . ( $per > 0 ? count( $ids ) * 50 : 500 ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$uid = (int) $r['url_id'];
			if ( ! isset( $out[ $uid ] ) ) {
				$out[ $uid ] = array();
			}
			if ( $per > 0 && count( $out[ $uid ] ) >= $per ) {
				continue;
			}
			$out[ $uid ][] = self::shape_source( $r );
		}
		return $out;
	}

	/**
	 * Public shape of a URL row.
	 *
	 * @param array $row     Row.
	 * @param array $sources Shaped sources.
	 * @return array
	 */
	public static function shape( array $row, array $sources = array() ) {
		return array(
			'id'            => (int) $row['id'],
			'url'           => (string) $row['url'],
			'host'          => (string) $row['host'],
			'kind'          => (string) $row['kind'],
			'status'        => (string) $row['status'],
			'code'          => (int) $row['http_code'],
			'error_type'    => (string) $row['error_type'],
			'error_message' => (string) $row['error_message'],
			'final_url'     => (string) $row['final_url'],
			'redirects'     => (int) $row['redirect_count'],
			'time_ms'       => (int) $row['response_ms'],
			'fail_count'    => (int) $row['fail_count'],
			'source_count'  => (int) $row['source_count'],
			'ignored'       => (bool) (int) $row['ignored'],
			'checked_at'    => $row['checked_at'] ? mysql2date( 'c', $row['checked_at'] . '+00:00', false ) : null,
			'first_seen'    => mysql2date( 'c', $row['first_seen'] . '+00:00', false ),
			'sources'       => $sources,
		);
	}

	/**
	 * Public shape of a source row (with edit / view links where the user may edit).
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function shape_source( array $r ) {
		$type  = (string) $r['object_type'];
		$id    = (int) $r['object_id'];
		$title = '';
		$edit  = '';
		$view  = '';
		if ( 'post' === $type ) {
			$post = get_post( $id );
			if ( $post ) {
				$title = get_the_title( $post );
				$title = '' === $title ? __( '(no title)', 'helix' ) : wp_strip_all_tags( $title );
				$view  = (string) get_permalink( $post );
				if ( current_user_can( 'edit_post', $id ) ) {
					$edit = 'elementor' === $r['field'] && self::is_elementor( $id )
						? admin_url( 'post.php?post=' . $id . '&action=elementor' )
						: (string) get_edit_post_link( $id, 'raw' );
				}
			}
		} elseif ( 'menu' === $type ) {
			$term  = get_term( $id, 'nav_menu' );
			$title = $term && ! is_wp_error( $term ) ? $term->name : __( 'Menu', 'helix' );
			if ( current_user_can( 'edit_theme_options' ) ) {
				$edit = admin_url( 'nav-menus.php?action=edit&menu=' . $id );
			}
		} elseif ( 'widget' === $type ) {
			$title = (string) $r['object_subtype'];
			if ( current_user_can( 'edit_theme_options' ) ) {
				$edit = admin_url( 'widgets.php' );
			}
		}
		return array(
			'type'    => $type,
			'id'      => $id,
			'subtype' => (string) $r['object_subtype'],
			'field'   => (string) $r['field'],
			'anchor'  => (string) $r['anchor'],
			'title'   => (string) $title,
			'edit'    => $edit,
			'view'    => $view,
		);
	}

	/**
	 * Whether a post is built with Elementor.
	 *
	 * @param int $id Post id.
	 * @return bool
	 */
	private static function is_elementor( $id ) {
		return 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) && defined( 'ELEMENTOR_VERSION' );
	}

	/**
	 * Error type counts among failing rows (for filter chips).
	 *
	 * @return array type => count
	 */
	public static function error_counts() {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$u = self::urls();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT error_type, COUNT(*) c FROM {$u} WHERE ignored = 0 AND error_type <> '' GROUP BY error_type ORDER BY c DESC LIMIT 20", ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['error_type'] ] = (int) $r['c'];
		}
		return $out;
	}

	/**
	 * Worst rows for findings.
	 *
	 * @param string $status Status.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public static function top( $status, $limit = 50 ) {
		global $wpdb;
		$u = self::urls();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$u} WHERE status = %s AND ignored = 0 ORDER BY source_count DESC, id ASC LIMIT %d", $status, (int) $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}
}
