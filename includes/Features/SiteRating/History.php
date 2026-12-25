<?php
/**
 * Daily Helix Score history ({prefix}hlx_rating_history, one row per UTC day).
 *
 * @package Helix
 */

namespace Helix\Features\SiteRating;

use Helix\Core\Events;
use Helix\Core\Notifications;
use Helix\Core\Schema;
use Helix\Diagnostics\Pillars;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the latest score of each day; backfills once from stored scans.
 */
final class History {

	/**
	 * Option flag: backfill done.
	 */
	const BACKFILL_OPTION = 'helix_rating_backfilled';

	/**
	 * Rows kept (about three years of days).
	 */
	const MAX_ROWS = 1100;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		return Schema::table( 'rating_history' );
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
			$ready = ( $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) );
		}
		return $ready;
	}

	/**
	 * Decode a row.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function decode( array $row ) {
		$pillars = json_decode( (string) $row['pillars'], true );
		$clean   = array();
		foreach ( Pillars::ALL as $p ) {
			$clean[ $p ] = is_array( $pillars ) && isset( $pillars[ $p ] ) && is_numeric( $pillars[ $p ] ) ? (int) $pillars[ $p ] : null;
		}
		return array(
			'id'          => (int) $row['id'],
			'day'         => (string) $row['day'],
			'score'       => null === $row['score'] ? null : (int) $row['score'],
			'grade'       => (string) $row['grade'],
			'pillars'     => $clean,
			'open'        => (int) $row['open_issues'],
			'snapshot_id' => (int) $row['snapshot_id'],
			'source'      => (string) $row['source'],
			'recorded_at' => Rating::iso( $row['recorded_at'] ),
		);
	}

	/**
	 * Row of a day, or null.
	 *
	 * @param string $day Y-m-d.
	 * @return array|null
	 */
	public static function get_day( $day ) {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE day = %s", $day ), ARRAY_A );
		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Most recent row before a day.
	 *
	 * @param string $day Y-m-d.
	 * @return array|null
	 */
	public static function before( $day ) {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE day < %s ORDER BY day DESC LIMIT 1", $day ), ARRAY_A );
		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Insert or replace the row of a day.
	 *
	 * @param string $day         Y-m-d.
	 * @param array  $compact     { score, grade, pillars, open }.
	 * @param int    $snapshot_id Snapshot.
	 * @param string $source      scan|change|daily|manual|backfill.
	 * @return void
	 */
	private static function upsert( $day, array $compact, $snapshot_id, $source ) {
		global $wpdb;
		$t = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$t} (day, score, grade, pillars, open_issues, snapshot_id, source, recorded_at) VALUES (%s, %d, %s, %s, %d, %d, %s, %s)
				ON DUPLICATE KEY UPDATE score = VALUES(score), grade = VALUES(grade), pillars = VALUES(pillars), open_issues = VALUES(open_issues), snapshot_id = VALUES(snapshot_id), source = VALUES(source), recorded_at = VALUES(recorded_at)",
				$day,
				(int) $compact['score'],
				substr( (string) $compact['grade'], 0, 3 ),
				wp_json_encode( $compact['pillars'] ),
				(int) $compact['open'],
				(int) $snapshot_id,
				substr( sanitize_key( $source ), 0, 20 ),
				current_time( 'mysql', true )
			)
		);
		// phpcs:enable
	}

	/**
	 * Record today's score from the current rating. Notifies when the grade drops.
	 *
	 * @param string $source      Source.
	 * @param int    $snapshot_id Snapshot (0 = latest).
	 * @return array|null Row written.
	 */
	public static function record( $source = 'scan', $snapshot_id = 0 ) {
		if ( ! self::ready() ) {
			return null;
		}
		Rating::flush();
		Actions::reset();
		$current = Rating::current( true );
		if ( 'ok' !== $current['state'] || null === $current['score'] ) {
			return null;
		}
		$day   = gmdate( 'Y-m-d' );
		$prior = self::get_day( $day );
		if ( ! $prior ) {
			$prior = self::before( $day );
		}
		$compact = Rating::current_compact();
		$snap    = $snapshot_id ? (int) $snapshot_id : ( $current['last_scan'] ? (int) $current['last_scan']['id'] : 0 );
		self::upsert( $day, $compact, $snap, $source );
		self::prune();

		if ( $prior && '' !== $prior['grade'] && self::rank( $compact['grade'] ) > self::rank( $prior['grade'] ) ) {
			/* translators: 1: old grade, 2: new grade, 3: score */
			$title = sprintf( __( 'Helix grade dropped from %1$s to %2$s (score %3$d)', 'helix' ), $prior['grade'], $compact['grade'], (int) $compact['score'] );
			Events::emit(
				'site-rating.grade_dropped',
				'medium',
				$title,
				array(
					'from'  => $prior['grade'],
					'to'    => $compact['grade'],
					'score' => (int) $compact['score'],
				)
			);
			$feature = \Helix\Features\FeatureRegistry::get( 'site-rating' );
			if ( ! $feature || ! method_exists( $feature, 'setting' ) || $feature->setting( 'notify_grade_drop', true ) ) {
				Notifications::add(
					array(
						'type'     => 'site-rating.grade_dropped',
						'severity' => 'medium',
						'title'    => $title,
						'body'     => __( 'Open the rating page to see which pillar changed and what would raise it again.', 'helix' ),
						'link'     => admin_url( 'admin.php?page=helix&p=/rating' ),
						'dedupe'   => 'grade-drop-' . $day . '-' . $compact['grade'],
					)
				);
			}
		}
		return self::get_day( $day );
	}

	/**
	 * Grade rank (0 = best).
	 *
	 * @param string $grade Grade.
	 * @return int
	 */
	private static function rank( $grade ) {
		$pos = array_search( (string) $grade, array_keys( Rating::GRADES ), true );
		return false === $pos ? 99 : (int) $pos;
	}

	/**
	 * Daily cron: record a row when today has none yet and a scan exists.
	 *
	 * @return void
	 */
	public static function daily() {
		if ( ! self::ready() || self::get_day( gmdate( 'Y-m-d' ) ) ) {
			return;
		}
		self::record( 'daily' );
	}

	/**
	 * One-time backfill from stored scans (latest scan of each day, last 365 days, max 120 scans).
	 *
	 * @return int Rows written.
	 */
	public static function backfill() {
		if ( ! self::ready() || get_option( self::BACKFILL_OPTION ) ) {
			return 0;
		}
		update_option( self::BACKFILL_OPTION, gmdate( 'c' ), false );
		global $wpdb;
		$sn = Schema::table( 'snapshots' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, completed_at FROM {$sn} WHERE status IN ('complete','completed','partial') AND created_at >= %s ORDER BY id DESC LIMIT 120", gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS ) ), ARRAY_A );
		$written = 0;
		$seen    = array();
		foreach ( (array) $rows as $row ) {
			$when = $row['completed_at'] ? $row['completed_at'] : $row['created_at'];
			$day  = substr( (string) $when, 0, 10 );
			if ( isset( $seen[ $day ] ) || gmdate( 'Y-m-d' ) === $day || self::get_day( $day ) ) {
				continue;
			}
			$seen[ $day ] = true;
			$compact      = Rating::for_snapshot( (int) $row['id'] );
			if ( null === $compact['score'] ) {
				continue;
			}
			self::upsert( $day, $compact, (int) $row['id'], 'backfill' );
			++$written;
		}
		return $written;
	}

	/**
	 * Keep the newest MAX_ROWS rows.
	 *
	 * @return void
	 */
	private static function prune() {
		global $wpdb;
		$t = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$cut = $wpdb->get_var( $wpdb->prepare( "SELECT day FROM {$t} ORDER BY day DESC LIMIT 1 OFFSET %d", self::MAX_ROWS ) );
		if ( $cut ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE day <= %s", $cut ) );
		}
		// phpcs:enable
	}

	/**
	 * Paginated rows, newest first, optionally since a day.
	 *
	 * @param int         $page     Page.
	 * @param int         $per_page Per page.
	 * @param string|null $since    Y-m-d.
	 * @return array [ items, total ]
	 */
	public static function page( $page, $per_page, $since = null ) {
		global $wpdb;
		$t      = self::table();
		$where  = '1=1';
		$params = array();
		if ( $since ) {
			$where    = 'day >= %s';
			$params[] = $since;
		}
		$offset = ( max( 1, (int) $page ) - 1 ) * (int) $per_page;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$total = $params ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$where}", $params ) ) : (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$where} ORDER BY day DESC LIMIT %d OFFSET %d", array_merge( $params, array( (int) $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::decode( $row );
		}
		return array( $items, $total );
	}

	/**
	 * Rows since a day, oldest first (for charts; max 400).
	 *
	 * @param string $since Y-m-d.
	 * @return array
	 */
	public static function series( $since ) {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE day >= %s ORDER BY day ASC LIMIT 400", $since ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = self::decode( $row );
		}
		return $out;
	}

	/**
	 * Trend over N days: change from the last row at or before the window start (or the first row
	 * inside it) to the current score.
	 *
	 * @param int      $days    Days.
	 * @param int|null $current Current score.
	 * @return array { days, change, from, from_day, to, points, min, max }
	 */
	public static function trend( $days, $current ) {
		global $wpdb;
		$t     = self::table();
		$start = gmdate( 'Y-m-d', time() - (int) $days * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$base = $wpdb->get_row( $wpdb->prepare( "SELECT day, score FROM {$t} WHERE day <= %s ORDER BY day DESC LIMIT 1", $start ), ARRAY_A );
		if ( ! $base ) {
			$base = $wpdb->get_row( $wpdb->prepare( "SELECT day, score FROM {$t} WHERE day > %s ORDER BY day ASC LIMIT 1", $start ), ARRAY_A );
		}
		$agg = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, MIN(score) AS lo, MAX(score) AS hi FROM {$t} WHERE day > %s", $start ), ARRAY_A );
		// phpcs:enable
		// Only today's row: there is nothing to compare with yet.
		if ( $base && gmdate( 'Y-m-d' ) === (string) $base['day'] ) {
			$base = null;
		}
		$from = $base ? (int) $base['score'] : null;
		return array(
			'days'     => (int) $days,
			'from'     => $from,
			'from_day' => $base ? (string) $base['day'] : null,
			'to'       => null === $current ? null : (int) $current,
			'change'   => ( null === $from || null === $current ) ? null : (int) $current - $from,
			'points'   => $agg ? (int) $agg['n'] : 0,
			'min'      => $agg && null !== $agg['lo'] ? (int) $agg['lo'] : null,
			'max'      => $agg && null !== $agg['hi'] ? (int) $agg['hi'] : null,
		);
	}
}
