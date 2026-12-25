<?php
/**
 * Storage for the alt text inventory, the markup report and the change log (undo).
 *
 * @package Helix
 */

namespace Helix\Features\A11yFixes;

defined( 'ABSPATH' ) || exit;

/**
 * Tables {prefix}hlx_a11yfix_images, _markup and _log.
 */
final class Repository {

	/**
	 * Image statuses. "missing" = no alt attribute / empty library alt, "empty" = alt="" in content
	 * (decorative on purpose, or forgotten), "fixed" = saved through Helix, "decorative" / "ignored" = a
	 * person decided.
	 */
	const STATUSES = array( 'missing', 'empty', 'fixed', 'decorative', 'ignored' );

	/**
	 * Table name.
	 *
	 * @param string $name images|markup|log.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_a11yfix_' . $name;
	}

	/**
	 * Tables exist (cached per request).
	 *
	 * @return bool
	 */
	public static function ready() {
		static $ready = null;
		if ( null === $ready ) {
			global $wpdb;
			$t     = self::table( 'log' );
			$ready = ( $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $ready;
	}

	/**
	 * UTC now.
	 *
	 * @return string
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * ISO date or null.
	 *
	 * @param string|null $dt MySQL UTC datetime.
	 * @return string|null
	 */
	public static function iso( $dt ) {
		return $dt && '0000-00-00 00:00:00' !== $dt ? mysql2date( 'c', $dt . '+00:00', false ) : null;
	}

	/* -------------------------------------------------------------- images */

	/**
	 * Insert or refresh one image row. A person's decision (fixed/decorative/ignored) is kept.
	 *
	 * @param array  $row  hash, source, attachment_id, post_id, src, file, status, context.
	 * @param string $seen Seen-at datetime.
	 * @return void
	 */
	public static function upsert_image( array $row, $seen ) {
		global $wpdb;
		$t   = self::table( 'images' );
		$ctx = wp_json_encode( isset( $row['context'] ) ? $row['context'] : array() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$t} (img_hash, source, attachment_id, post_id, src, file, status, context, seen_at, updated_at)
				VALUES (%s, %s, %d, %d, %s, %s, %s, %s, %s, %s)
				ON DUPLICATE KEY UPDATE src = VALUES(src), file = VALUES(file), context = VALUES(context), seen_at = VALUES(seen_at),
				status = IF(status IN ('fixed','decorative','ignored'), status, VALUES(status))",
				$row['hash'],
				$row['source'],
				(int) $row['attachment_id'],
				(int) $row['post_id'],
				(string) $row['src'],
				substr( (string) $row['file'], 0, 255 ),
				$row['status'],
				$ctx,
				$seen,
				$seen
			)
		);
	}

	/**
	 * Remove rows not seen since $since that nobody acted on (the image got alt text elsewhere or is gone).
	 *
	 * @param string $since Datetime.
	 * @return void
	 */
	public static function prune( $since ) {
		global $wpdb;
		$t = self::table( 'images' );
		$m = self::table( 'markup' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE seen_at < %s AND status IN ('missing','empty')", $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$m} WHERE seen_at < %s", $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Counts by status and by source (open = missing + empty).
	 *
	 * @return array
	 */
	public static function image_counts() {
		global $wpdb;
		$out = array_fill_keys( self::STATUSES, 0 );
		$out += array(
			'media'   => 0,
			'content' => 0,
			'open'    => 0,
			'total'   => 0,
		);
		if ( ! self::ready() ) {
			return $out;
		}
		$t    = self::table( 'images' );
		$rows = $wpdb->get_results( "SELECT status, source, COUNT(*) AS n FROM {$t} GROUP BY status, source", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $r ) {
			$n = (int) $r['n'];
			if ( isset( $out[ $r['status'] ] ) ) {
				$out[ $r['status'] ] += $n;
			}
			$out['total'] += $n;
			if ( in_array( $r['status'], array( 'missing', 'empty' ), true ) ) {
				$out['open'] += $n;
				if ( isset( $out[ $r['source'] ] ) ) {
					$out[ $r['source'] ] += $n;
				}
			}
		}
		return $out;
	}

	/**
	 * Paged image list.
	 *
	 * @param array $args status, source, q, page, per_page.
	 * @return array [ rows, total ]
	 */
	public static function query_images( array $args ) {
		global $wpdb;
		$t     = self::table( 'images' );
		$where = array( '1=1' );
		$st    = isset( $args['status'] ) ? (string) $args['status'] : '';
		if ( 'open' === $st || '' === $st ) {
			$where[] = "status IN ('missing','empty')";
		} elseif ( in_array( $st, self::STATUSES, true ) ) {
			$where[] = $wpdb->prepare( 'status = %s', $st );
		} elseif ( 'done' === $st ) {
			$where[] = "status IN ('fixed','decorative','ignored')";
		}
		if ( ! empty( $args['source'] ) && in_array( $args['source'], array( 'media', 'content' ), true ) ) {
			$where[] = $wpdb->prepare( 'source = %s', $args['source'] );
		}
		if ( ! empty( $args['q'] ) ) {
			$like    = '%' . $wpdb->esc_like( (string) $args['q'] ) . '%';
			$where[] = $wpdb->prepare( '(file LIKE %s OR src LIKE %s OR context LIKE %s)', $like, $like, $like );
		}
		$page     = max( 1, (int) $args['page'] );
		$per_page = min( 100, max( 1, (int) $args['per_page'] ) );
		$offset   = ( $page - 1 ) * $per_page;
		$w        = implode( ' AND ', $where );
		$total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE {$w}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows     = $wpdb->get_results( "SELECT * FROM {$t} WHERE {$w} ORDER BY FIELD(status,'missing','empty','fixed','decorative','ignored'), source DESC, id ASC LIMIT {$offset}, {$per_page}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array( (array) $rows, $total );
	}

	/**
	 * One image row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function image( $id ) {
		global $wpdb;
		$t   = self::table( 'images' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $row : null;
	}

	/**
	 * Update one image row.
	 *
	 * @param int   $id     Id.
	 * @param array $fields Fields.
	 * @return void
	 */
	public static function update_image( $id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = self::now();
		$fields['updated_by'] = get_current_user_id();
		$wpdb->update( self::table( 'images' ), $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/* -------------------------------------------------------------- markup */

	/**
	 * Replace markup problems of one post.
	 *
	 * @param int    $post_id Post id.
	 * @param array  $found   AltSuggest::markup_problems() output.
	 * @param string $seen    Datetime.
	 * @return void
	 */
	public static function replace_markup( $post_id, array $found, $seen ) {
		global $wpdb;
		$t = self::table( 'markup' );
		$wpdb->delete( $t, array( 'post_id' => (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( array_slice( $found['duplicate_ids'], 0, 20, true ) as $id => $n ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$t,
				array(
					'post_id' => (int) $post_id,
					'kind'    => 'duplicate_id',
					'detail'  => substr( (string) $id, 0, 190 ),
					'count'   => (int) $n,
					'seen_at' => $seen,
				)
			);
		}
		if ( $found['empty_headings'] ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$t,
				array(
					'post_id' => (int) $post_id,
					'kind'    => 'empty_heading',
					'detail'  => implode( ', ', array_slice( array_unique( $found['empty_headings'] ), 0, 6 ) ),
					'count'   => count( $found['empty_headings'] ),
					'seen_at' => $seen,
				)
			);
		}
	}

	/**
	 * Markup counts.
	 *
	 * @return array [ duplicate_id (rows), empty_heading (headings), posts ]
	 */
	public static function markup_counts() {
		global $wpdb;
		$out = array(
			'duplicate_id'  => 0,
			'empty_heading' => 0,
			'posts'         => 0,
		);
		if ( ! self::ready() ) {
			return $out;
		}
		$t = self::table( 'markup' );
		foreach ( (array) $wpdb->get_results( "SELECT kind, COUNT(*) AS n, SUM(count) AS c FROM {$t} GROUP BY kind", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out[ $r['kind'] ] = 'empty_heading' === $r['kind'] ? (int) $r['c'] : (int) $r['n'];
		}
		$out['posts'] = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_id) FROM {$t}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $out;
	}

	/**
	 * Markup rows grouped per post (paged by post).
	 *
	 * @param int $page     Page.
	 * @param int $per_page Per page.
	 * @return array [ rows, total ]
	 */
	public static function query_markup( $page, $per_page ) {
		global $wpdb;
		$t      = self::table( 'markup' );
		$page   = max( 1, (int) $page );
		$per    = min( 100, max( 1, (int) $per_page ) );
		$offset = ( $page - 1 ) * $per;
		$total  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_id) FROM {$t}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids    = $wpdb->get_col( "SELECT post_id FROM {$t} GROUP BY post_id ORDER BY SUM(count) DESC, post_id ASC LIMIT {$offset}, {$per}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows   = array();
		if ( $ids ) {
			$in   = implode( ',', array_map( 'intval', $ids ) );
			$all  = $wpdb->get_results( "SELECT * FROM {$t} WHERE post_id IN ({$in}) ORDER BY kind, count DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$by   = array();
			foreach ( (array) $all as $r ) {
				$by[ (int) $r['post_id'] ][] = $r;
			}
			foreach ( $ids as $pid ) {
				$pid    = (int) $pid;
				$rows[] = array(
					'post_id' => $pid,
					'items'   => isset( $by[ $pid ] ) ? $by[ $pid ] : array(),
				);
			}
		}
		return array( $rows, $total );
	}

	/* ----------------------------------------------------------------- log */

	/**
	 * Log a change for undo.
	 *
	 * @param string $action    alt_media|alt_content|title|meta.
	 * @param int    $object_id Post / attachment id.
	 * @param string $field     Field or meta key.
	 * @param mixed  $old       Old value.
	 * @param mixed  $new       New value.
	 * @param int    $image_id  Image row id (0 for writer changes).
	 * @return int Log id.
	 */
	public static function log( $action, $object_id, $field, $old, $new, $image_id = 0 ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table( 'log' ),
			array(
				'action'     => sanitize_key( $action ),
				'object_id'  => (int) $object_id,
				'image_id'   => (int) $image_id,
				'field'      => substr( (string) $field, 0, 64 ),
				'old_value'  => (string) $old,
				'new_value'  => (string) $new,
				'user_id'    => get_current_user_id(),
				'created_at' => self::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * One log row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function log_row( $id ) {
		global $wpdb;
		$t   = self::table( 'log' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $row : null;
	}

	/**
	 * Mark a log row undone.
	 *
	 * @param int $id Id.
	 * @return void
	 */
	public static function mark_undone( $id ) {
		global $wpdb;
		$wpdb->update( self::table( 'log' ), array( 'undone_at' => self::now() ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Recent changes (without the stored old/new post bodies).
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function recent( $limit = 50 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$t = self::table( 'log' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, action, object_id, image_id, field, IF(action = 'alt_content', '', LEFT(old_value, 300)) AS old_value, LEFT(new_value, 300) AS new_value, user_id, created_at, undone_at FROM {$t} ORDER BY id DESC LIMIT %d", (int) $limit ), ARRAY_A );
	}
}
