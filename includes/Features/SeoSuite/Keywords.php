<?php
/**
 * Keyword watchlist with daily average positions taken from Search Console.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

use Helix\Core\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Positions are Search Console's average position for the exact query on each day. They are not a
 * live search-results scrape, and days without impressions have no position.
 */
final class Keywords {

	const MAX = 200;

	/**
	 * Tables.
	 *
	 * @param string $which keywords|days.
	 * @return string
	 */
	private static function t( $which ) {
		global $wpdb;
		return $wpdb->prefix . ( 'days' === $which ? 'hlx_seo_keyword_days' : 'hlx_seo_keywords' );
	}

	/**
	 * All ids.
	 *
	 * @return int[]
	 */
	public static function ids() {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$ids = $wpdb->get_col( 'SELECT id FROM ' . self::t( 'keywords' ) . ' ORDER BY id ASC LIMIT ' . self::MAX ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( false );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Add keywords (one per line), lower-cased like Search Console reports them.
	 *
	 * @param string[] $keywords Keywords.
	 * @param string   $target   Optional target URL.
	 * @return array [ added, skipped ]
	 */
	public static function add( array $keywords, $target = '' ) {
		global $wpdb;
		$count   = count( self::ids() );
		$added   = 0;
		$skipped = 0;
		foreach ( $keywords as $kw ) {
			$kw = trim( preg_replace( '/\s+/', ' ', function_exists( 'mb_strtolower' ) ? mb_strtolower( sanitize_text_field( (string) $kw ) ) : strtolower( sanitize_text_field( (string) $kw ) ) ) );
			if ( '' === $kw || strlen( $kw ) > 190 || $count >= self::MAX ) {
				++$skipped;
				continue;
			}
			$ok = $wpdb->insert(
				self::t( 'keywords' ),
				array(
					'keyword'    => $kw,
					'target_url' => substr( esc_url_raw( (string) $target ), 0, 700 ),
					'created_at' => current_time( 'mysql', true ),
				)
			);
			if ( $ok ) {
				++$added;
				++$count;
			} else {
				++$skipped;
			}
		}
		return array(
			'added'   => $added,
			'skipped' => $skipped,
		);
	}

	/**
	 * Remove keywords and their history.
	 *
	 * @param int[] $ids Ids.
	 * @return int
	 */
	public static function remove( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		$in = implode( ',', $ids );
		$wpdb->query( 'DELETE FROM ' . self::t( 'days' ) . " WHERE keyword_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL -- ints.
		return (int) $wpdb->query( 'DELETE FROM ' . self::t( 'keywords' ) . " WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Pull the last 90 days for one keyword (dimension date, query equals keyword).
	 *
	 * @param int $id Keyword id.
	 * @return true|\WP_Error
	 */
	public static function sync_one( $id ) {
		global $wpdb;
		$kw = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'keywords' ) . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $kw ) {
			return true;
		}
		list( $s, $e ) = Gsc::window( 90 );
		$filters       = array(
			array(
				'dimension'  => 'query',
				'operator'   => 'equals',
				'expression' => $kw['keyword'],
			),
		);
		if ( '' !== $kw['target_url'] ) {
			$filters[] = array(
				'dimension'  => 'page',
				'operator'   => 'equals',
				'expression' => $kw['target_url'],
			);
		}
		$rows = Gsc::search_analytics(
			array(
				'startDate'             => $s,
				'endDate'               => $e,
				'dimensions'            => array( 'date' ),
				'dimensionFilterGroups' => array( array( 'filters' => $filters ) ),
				'rowLimit'              => 100,
			)
		);
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		foreach ( $rows as $r ) {
			$day = isset( $r['keys'][0] ) ? (string) $r['keys'][0] : '';
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
				continue;
			}
			$wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL
				$wpdb->prepare(
					'INSERT INTO ' . self::t( 'days' ) . ' (keyword_id, day, position, clicks, impressions) VALUES (%d, %s, %f, %d, %d) ON DUPLICATE KEY UPDATE position = VALUES(position), clicks = VALUES(clicks), impressions = VALUES(impressions)',
					(int) $id,
					$day,
					round( (float) $r['position'], 2 ),
					(int) $r['clicks'],
					(int) $r['impressions']
				)
			);
		}
		self::refresh_summary( (int) $id );
		return true;
	}

	/**
	 * Update last / previous (7 days earlier) / best positions from the history.
	 *
	 * @param int $id Id.
	 * @return void
	 */
	private static function refresh_summary( $id ) {
		global $wpdb;
		$days = $wpdb->get_results( $wpdb->prepare( 'SELECT day, position FROM ' . self::t( 'days' ) . ' WHERE keyword_id = %d AND position > 0 ORDER BY day DESC LIMIT 120', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $days ) {
			return;
		}
		$last = $days[0];
		$prev = null;
		$best = (float) $last['position'];
		$cut  = gmdate( 'Y-m-d', strtotime( $last['day'] . ' -7 days' ) );
		foreach ( $days as $d ) {
			$best = min( $best, (float) $d['position'] );
			if ( null === $prev && $d['day'] <= $cut ) {
				$prev = (float) $d['position'];
			}
		}
		$wpdb->update(
			self::t( 'keywords' ),
			array(
				'last_position' => (float) $last['position'],
				'prev_position' => null === $prev ? 0 : $prev,
				'best_position' => $best,
				'last_date'     => $last['day'],
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Watchlist with a 90-day history each.
	 *
	 * @return array
	 */
	public static function all() {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::t( 'keywords' ) . ' ORDER BY keyword ASC LIMIT ' . self::MAX, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$hist = $wpdb->get_results( $wpdb->prepare( 'SELECT keyword_id, day, position, clicks, impressions FROM ' . self::t( 'days' ) . ' WHERE day >= %s ORDER BY day ASC', gmdate( 'Y-m-d', time() - 95 * DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( false );
		$by = array();
		foreach ( (array) $hist as $h ) {
			$by[ (int) $h['keyword_id'] ][] = array(
				'day'         => $h['day'],
				'position'    => (float) $h['position'],
				'clicks'      => (int) $h['clicks'],
				'impressions' => (int) $h['impressions'],
			);
		}
		$out = array();
		foreach ( (array) $rows as $r ) {
			$id     = (int) $r['id'];
			$last   = (float) $r['last_position'];
			$prev   = (float) $r['prev_position'];
			$out[]  = array(
				'id'            => $id,
				'keyword'       => (string) $r['keyword'],
				'target_url'    => (string) $r['target_url'],
				'last_position' => $last,
				'prev_position' => $prev,
				'best_position' => (float) $r['best_position'],
				'change'        => $last && $prev ? round( $prev - $last, 1 ) : null,
				'last_date'     => $r['last_date'],
				'history'       => isset( $by[ $id ] ) ? $by[ $id ] : array(),
			);
		}
		return $out;
	}

	/**
	 * Movement alerts after a sync: a keyword that dropped by at least $delta positions.
	 *
	 * @param float $delta Positions.
	 * @return int Alerts raised.
	 */
	public static function alerts( $delta ) {
		$n = 0;
		foreach ( self::all() as $k ) {
			if ( null === $k['change'] || abs( $k['change'] ) < max( 1, $delta ) ) {
				continue;
			}
			$down  = $k['change'] < 0;
			$title = $down
				/* translators: 1: keyword, 2: old position, 3: new position */
				? sprintf( __( '“%1$s” dropped from %2$s to %3$s', 'helix' ), $k['keyword'], number_format_i18n( $k['prev_position'], 1 ), number_format_i18n( $k['last_position'], 1 ) )
				/* translators: 1: keyword, 2: old position, 3: new position */
				: sprintf( __( '“%1$s” rose from %2$s to %3$s', 'helix' ), $k['keyword'], number_format_i18n( $k['prev_position'], 1 ), number_format_i18n( $k['last_position'], 1 ) );
			Events::emit( 'seo-suite.rank_' . ( $down ? 'drop' : 'rise' ), $down ? 'medium' : 'info', $title, array( 'keyword' => $k['keyword'] ) );
			if ( $down ) {
				Gsc::notify( $title, __( 'Average position in Search Console, week over week.', 'helix' ), 'seo-rank-' . $k['id'] . '-' . $k['last_date'] );
			}
			++$n;
		}
		return $n;
	}
}
