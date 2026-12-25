<?php
/**
 * 404 log: one row per missing path (grouped), hit count, last referrer. Opt-in.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

defined( 'ABSPATH' ) || exit;

/**
 * No IP addresses are stored. The user agent is kept shortened, only to tell bots from people.
 */
final class NotFoundLog {

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_seo_404';
	}

	/**
	 * Rough bot test on a user agent.
	 *
	 * @param string $ua User agent.
	 * @return bool
	 */
	public static function is_bot( $ua ) {
		return '' === (string) $ua || (bool) preg_match( '/bot|crawl|spider|slurp|curl|wget|python|httpclient|headless|lighthouse|monitor|scan|preview|facebookexternalhit|bingpreview|ahrefs|semrush|mj12/i', (string) $ua );
	}

	/**
	 * template_redirect (priority 99): log real 404s on the front end.
	 *
	 * @return void
	 */
	public static function maybe_log() {
		if ( ! is_404() || is_admin() || wp_doing_ajax() ) {
			return;
		}
		if ( ! empty( $_SERVER['HTTP_X_HELIX_SCAN'] ) ) {
			return; // Helix's own loopback checks.
		}
		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 200 ) : '';
		$bot = self::is_bot( $ua );
		if ( $bot && ! ( Feature::$instance && Feature::$instance->setting( 'log_404_bots', false ) ) ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$path = function_exists( 'mb_substr' ) ? mb_substr( sanitize_text_field( rawurldecode( $path ) ), 0, 700 ) : substr( sanitize_text_field( rawurldecode( $path ) ), 0, 700 );
		if ( '' === $path || preg_match( '/\.(map|ico)$/i', $path ) ) {
			return;
		}
		$ref = isset( $_SERVER['HTTP_REFERER'] ) ? substr( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), 0, 500 ) : '';
		self::record( $path, $ref, $ua, $bot );
	}

	/**
	 * Upsert one hit.
	 *
	 * @param string $path Path.
	 * @param string $ref  Referrer.
	 * @param string $ua   User agent.
	 * @param bool   $bot  Bot.
	 * @return void
	 */
	public static function record( $path, $ref, $ua, $bot ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->prepare(
				'INSERT INTO ' . self::table() . ' (path_hash, path, hits, last_referrer, last_agent, is_bot, first_seen, last_seen) VALUES (%s, %s, 1, %s, %s, %d, %s, %s)
				ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = VALUES(last_seen), last_agent = VALUES(last_agent), last_referrer = IF(VALUES(last_referrer) = \'\', last_referrer, VALUES(last_referrer))',
				md5( strtolower( $path ) ),
				$path,
				$ref,
				$ua,
				$bot ? 1 : 0,
				$now,
				$now
			)
		);
	}

	/**
	 * Prune by age and cap the row count (lowest-hit rows first).
	 *
	 * @param int $days Days.
	 * @param int $max  Max rows.
	 * @return void
	 */
	public static function prune( $days, $max ) {
		global $wpdb;
		$days = max( 7, (int) $days );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE last_seen < %s AND redirect_id = 0', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL
		$max   = max( 100, (int) $max );
		if ( $count > $max ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' ORDER BY hits ASC, last_seen ASC LIMIT %d', $count - $max ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
	}

	/**
	 * List.
	 *
	 * @param array $args page, per_page, q, view (open|ignored|redirected), bots (0|1), sort.
	 * @return array
	 */
	public static function query( array $args ) {
		global $wpdb;
		$where = array( '1=1' );
		$vals  = array();
		$view  = isset( $args['view'] ) ? $args['view'] : 'open';
		if ( 'ignored' === $view ) {
			$where[] = 'ignored = 1';
		} elseif ( 'redirected' === $view ) {
			$where[] = 'redirect_id > 0';
		} else {
			$where[] = 'ignored = 0 AND redirect_id = 0';
		}
		if ( empty( $args['bots'] ) ) {
			$where[] = 'is_bot = 0';
		}
		if ( ! empty( $args['q'] ) ) {
			$where[] = 'path LIKE %s';
			$vals[]  = '%' . $wpdb->esc_like( $args['q'] ) . '%';
		}
		$sort  = isset( $args['sort'] ) && 'last_seen' === $args['sort'] ? 'last_seen' : 'hits';
		$order = isset( $args['order'] ) && 'asc' === $args['order'] ? 'ASC' : 'DESC';
		$per   = max( 1, min( 200, (int) $args['per_page'] ) );
		$page  = max( 1, (int) $args['page'] );
		$w     = implode( ' AND ', $where );
		$cq    = 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . $w;
		$total = (int) ( $vals ? $wpdb->get_var( $wpdb->prepare( $cq, $vals ) ) : $wpdb->get_var( $cq ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ' . $w . " ORDER BY $sort $order LIMIT %d OFFSET %d", array_merge( $vals, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = self::shape( $r );
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per,
			'pages'    => (int) ceil( $total / $per ),
		);
	}

	/**
	 * Shape.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function shape( array $r ) {
		return array(
			'id'          => (int) $r['id'],
			'path'        => (string) $r['path'],
			'hits'        => (int) $r['hits'],
			'referrer'    => (string) $r['last_referrer'],
			'agent'       => (string) $r['last_agent'],
			'is_bot'      => (bool) (int) $r['is_bot'],
			'ignored'     => (bool) (int) $r['ignored'],
			'redirect_id' => (int) $r['redirect_id'],
			'first_seen'  => mysql_to_rfc3339( $r['first_seen'] ),
			'last_seen'   => mysql_to_rfc3339( $r['last_seen'] ),
		);
	}

	/**
	 * One row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $r ? self::shape( $r ) : null;
	}

	/**
	 * Bulk action.
	 *
	 * @param string $action ignore|unignore|delete.
	 * @param int[]  $ids    Ids.
	 * @return int
	 */
	public static function bulk( $action, array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		$in = implode( ',', $ids );
		if ( 'delete' === $action ) {
			return (int) $wpdb->query( 'DELETE FROM ' . self::table() . " WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL -- ints only.
		}
		return (int) $wpdb->query( 'UPDATE ' . self::table() . ' SET ignored = ' . ( 'ignore' === $action ? 1 : 0 ) . " WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Link a 404 row to the redirect created from it.
	 *
	 * @param int $id          404 id.
	 * @param int $redirect_id Redirect id.
	 * @return void
	 */
	public static function link_redirect( $id, $redirect_id ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'redirect_id' => (int) $redirect_id ), array( 'id' => (int) $id ) );
	}

	/**
	 * Top open (not ignored, not redirected, human) 404s.
	 *
	 * @param int $min_hits Minimum hits.
	 * @param int $limit    Limit.
	 * @return array
	 */
	public static function top( $min_hits = 5, $limit = 20 ) {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ignored = 0 AND redirect_id = 0 AND is_bot = 0 AND hits >= %d ORDER BY hits DESC LIMIT %d', (int) $min_hits, (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( false );
		return array_map( array( __CLASS__, 'shape' ), (array) $rows );
	}

	/**
	 * Counts.
	 *
	 * @return array
	 */
	public static function counts() {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$row = $wpdb->get_row( 'SELECT COUNT(*) AS paths, SUM(hits) AS hits, SUM(CASE WHEN ignored = 0 AND redirect_id = 0 AND is_bot = 0 THEN 1 ELSE 0 END) AS open FROM ' . self::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( false );
		return array(
			'paths' => $row ? (int) $row['paths'] : 0,
			'hits'  => $row ? (int) $row['hits'] : 0,
			'open'  => $row ? (int) $row['open'] : 0,
		);
	}
}
