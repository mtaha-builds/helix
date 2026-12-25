<?php
/**
 * "What would raise your grade": open issues grouped by check, ranked by projected gain per effort.
 *
 * @package Helix
 */

namespace Helix\Features\SiteRating;

use Helix\Core\Schema;
use Helix\Diagnostics\Pillars;
use Helix\Issues\SeverityManager;
use Helix\Knowledge\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Projections are exact for the scoring model: each action is re-scored with its points removed.
 */
final class Actions {

	/**
	 * Highest-impact open issues considered.
	 */
	const CANDIDATES = 500;

	/**
	 * Effort weights (divide the gain to rank).
	 *
	 * @var array
	 */
	const EFFORT = array(
		'minutes' => 1.0,
		'hour'    => 2.0,
		'day'     => 4.0,
	);

	/**
	 * Request cache.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Drop the request cache.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$cache = null;
	}

	/**
	 * Top N actions.
	 *
	 * @param int $n Count.
	 * @return array
	 */
	public static function top( $n = 3 ) {
		return array_slice( self::all(), 0, max( 1, (int) $n ) );
	}

	/**
	 * Knowledge entry for an issue's check, if any.
	 *
	 * @param string $category Category.
	 * @param string $check    Check.
	 * @return array|null
	 */
	private static function kb( $category, $check ) {
		foreach ( array( $category . '.' . $check, $check ) as $code ) {
			if ( '' === $code || '.' === $code ) {
				continue;
			}
			$entry = Registry::get( $code );
			if ( is_array( $entry ) && ! empty( $entry ) ) {
				$entry['code'] = $code;
				return $entry;
			}
		}
		return null;
	}

	/**
	 * All ranked actions (bounded by CANDIDATES issues).
	 *
	 * @return array
	 */
	public static function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		global $wpdb;
		$table    = Schema::table( 'issues' );
		$statuses = SeverityManager::OPEN_STATUSES;
		$ph       = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$params   = array_merge( $statuses, array( self::CANDIDATES ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, number, title, category, check_slug, pillar, severity, confidence, last_detected FROM {$table} WHERE status IN ({$ph}) AND severity IN ('critical','high','medium','low') AND confidence <> 'informational' ORDER BY FIELD(severity,'critical','high','medium','low'), FIELD(confidence,'confirmed','likely','possible'), id DESC LIMIT %d",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable
		$rows = is_array( $rows ) ? $rows : array();
		if ( ! $rows ) {
			self::$cache = array();
			return self::$cache;
		}
		list( $groups, $coverage, $metrics, $base ) = Rating::context();
		$labels = Pillars::labels();

		$buckets = array();
		foreach ( $rows as $r ) {
			$pillar = Pillars::is_valid( $r['pillar'] ) ? $r['pillar'] : Pillars::for_check( $r['category'], $r['check_slug'] );
			$key    = $pillar . '|' . $r['category'] . '|' . $r['check_slug'];
			$pts    = Rating::points( $r['severity'], $r['confidence'] );
			if ( $pts <= 0 ) {
				continue;
			}
			if ( ! isset( $buckets[ $key ] ) ) {
				$buckets[ $key ] = array(
					'key'      => $key,
					'pillar'   => $pillar,
					'category' => (string) $r['category'],
					'check'    => (string) $r['check_slug'],
					'title'    => (string) $r['title'],
					'severity' => SeverityManager::normalize_severity( $r['severity'] ),
					'points'   => 0.0,
					'issues'   => array(),
					'count'    => 0,
				);
			}
			$buckets[ $key ]['points'] += $pts;
			++$buckets[ $key ]['count'];
			if ( count( $buckets[ $key ]['issues'] ) < 5 ) {
				$buckets[ $key ]['issues'][] = array(
					'id'       => (int) $r['id'],
					'number'   => (string) $r['number'],
					'title'    => (string) $r['title'],
					'severity' => (string) $r['severity'],
				);
			}
		}

		$current = null === $base['exact'] ? 0.0 : (float) $base['exact'];
		$out     = array();
		foreach ( $buckets as $b ) {
			$proj   = Rating::compute( $groups, $coverage, $metrics, array( $b['pillar'] => $b['points'] ) );
			$gain   = null === $proj['exact'] ? 0.0 : (float) $proj['exact'] - $current;
			$kb     = self::kb( $b['category'], $b['check'] );
			$effort = $kb && isset( $kb['effort'] ) && isset( self::EFFORT[ $kb['effort'] ] ) ? $kb['effort'] : 'hour';
			$prow   = $proj['pillars'][ $b['pillar'] ];
			$out[]  = array(
				'id'              => md5( $b['key'] ),
				'title'           => $b['title'],
				'pillar'          => $b['pillar'],
				'pillar_label'    => $labels[ $b['pillar'] ],
				'category'        => $b['category'],
				'check'           => $b['check'],
				'severity'        => $b['severity'],
				'count'           => $b['count'],
				'points'          => round( $b['points'], 2 ),
				'gain'            => round( $gain, 1 ),
				'projected_score' => $proj['score'],
				'projected_grade' => $proj['grade'],
				'pillar_score'    => $base['pillars'][ $b['pillar'] ]['score'],
				'pillar_projected' => $prow['score'],
				'pillar_projected_grade' => $prow['grade'],
				'effort'          => $effort,
				'effort_source'   => $kb && isset( $kb['effort'] ) ? 'guide' : 'estimated',
				'knowledge'       => $kb ? $kb['code'] : null,
				'summary'         => $kb && ! empty( $kb['summary'] ) ? (string) $kb['summary'] : '',
				'issues'          => $b['issues'],
				'rank'            => $gain / self::EFFORT[ $effort ],
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				if ( $a['rank'] === $b['rank'] ) {
					return $b['points'] <=> $a['points'];
				}
				return $b['rank'] <=> $a['rank'];
			}
		);

		// Cumulative projection: doing the actions in this order.
		$exclude = array();
		foreach ( $out as $i => &$a ) {
			$a['position'] = $i + 1;
			$a['rank']     = round( $a['rank'], 3 );
			if ( $i >= 200 ) {
				$a['cumulative_score'] = null;
				$a['cumulative_grade'] = '';
				continue;
			}
			$exclude[ $a['pillar'] ] = ( isset( $exclude[ $a['pillar'] ] ) ? $exclude[ $a['pillar'] ] : 0 ) + $a['points'];
			$cum                     = Rating::compute( $groups, $coverage, $metrics, $exclude );
			$a['cumulative_score']   = $cum['score'];
			$a['cumulative_grade']   = $cum['grade'];
		}
		unset( $a );
		self::$cache = $out;
		return $out;
	}
}
