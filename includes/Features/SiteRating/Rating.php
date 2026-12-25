<?php
/**
 * Helix Score: pillar grades and the overall score, computed from open issues.
 *
 * @package Helix
 */

namespace Helix\Features\SiteRating;

use Helix\Core\Schema;
use Helix\Diagnostics\ModuleRegistry;
use Helix\Diagnostics\Pillars;
use Helix\Helpers\Http;
use Helix\Issues\SeverityManager;

defined( 'ABSPATH' ) || exit;

/**
 * Scoring model (documented in the "How is this calculated?" panel):
 *
 * - Every open issue adds penalty points: severity weight x confidence multiplier.
 * - A pillar's issue score is 100 x e^(-penalty / DECAY): each extra issue costs a little less
 *   than the one before (diminishing returns), and the score never goes below zero.
 * - Metrics from other features (filter helix_pillar_metrics) that carry a 0-100 `score` are blended
 *   in at METRIC_SHARE; other metrics are shown as context only.
 * - The Helix Score is the weighted mean of the measured pillars.
 */
final class Rating {

	/**
	 * Penalty points at which a pillar falls to ~37 (1/e).
	 */
	const DECAY = 50;

	/**
	 * Share of a pillar score that comes from feature metrics with a score.
	 */
	const METRIC_SHARE = 0.3;

	/**
	 * Cache key (transient) of the current rating.
	 */
	const CACHE = 'helix_rating_current';

	/**
	 * Pillar weights in the Helix Score.
	 *
	 * @var array
	 */
	const WEIGHTS = array(
		'security'      => 1.5,
		'reliability'   => 1.25,
		'performance'   => 1.0,
		'maintenance'   => 1.0,
		'seo'           => 0.75,
		'accessibility' => 0.75,
		'content'       => 0.5,
	);

	/**
	 * Grade thresholds (minimum score), best first.
	 *
	 * @var array
	 */
	const GRADES = array(
		'A+' => 97,
		'A'  => 90,
		'B'  => 80,
		'C'  => 70,
		'D'  => 60,
		'F'  => 0,
	);

	/**
	 * Letter grade for a score.
	 *
	 * @param int|float|null $score Score.
	 * @return string '' when null.
	 */
	public static function grade( $score ) {
		if ( null === $score ) {
			return '';
		}
		$score = (float) $score;
		foreach ( self::GRADES as $grade => $min ) {
			if ( $score >= $min ) {
				return $grade;
			}
		}
		return 'F';
	}

	/**
	 * Plain-language label for a grade.
	 *
	 * @param string $grade Grade.
	 * @return string
	 */
	public static function grade_label( $grade ) {
		$labels = array(
			'A+' => __( 'Excellent', 'helix' ),
			'A'  => __( 'Very good', 'helix' ),
			'B'  => __( 'Good', 'helix' ),
			'C'  => __( 'Needs attention', 'helix' ),
			'D'  => __( 'Poor', 'helix' ),
			'F'  => __( 'Failing', 'helix' ),
		);
		return isset( $labels[ $grade ] ) ? $labels[ $grade ] : __( 'Not rated', 'helix' );
	}

	/**
	 * Next grade above a score: [ grade, min, needed ] or null at A+.
	 *
	 * @param int $score Score.
	 * @return array|null
	 */
	public static function next_grade( $score ) {
		$next = null;
		foreach ( self::GRADES as $grade => $min ) {
			if ( $min > $score ) {
				$next = array(
					'grade'  => $grade,
					'min'    => $min,
					'needed' => $min - (int) $score,
				);
			}
		}
		return $next;
	}

	/**
	 * Penalty points of one issue.
	 *
	 * @param string $severity   Severity.
	 * @param string $confidence Confidence.
	 * @return float
	 */
	public static function points( $severity, $confidence ) {
		$sev  = SeverityManager::normalize_severity( $severity );
		$conf = SeverityManager::normalize_confidence( $confidence );
		return (float) SeverityManager::WEIGHTS[ $sev ] * (float) SeverityManager::CONFIDENCE[ $conf ];
	}

	/**
	 * Pillar score from penalty points (0-100, float).
	 *
	 * @param float $penalty Penalty.
	 * @return float
	 */
	public static function issue_score( $penalty ) {
		return 100.0 * exp( -max( 0.0, (float) $penalty ) / self::DECAY );
	}

	/**
	 * Pillar of an issue row.
	 *
	 * @param array $row Row with pillar, category, check_slug.
	 * @return string
	 */
	private static function pillar_of( array $row ) {
		$pillar = isset( $row['pillar'] ) ? (string) $row['pillar'] : '';
		if ( Pillars::is_valid( $pillar ) ) {
			return $pillar;
		}
		return Pillars::for_check( isset( $row['category'] ) ? $row['category'] : '', isset( $row['check_slug'] ) ? $row['check_slug'] : '' );
	}

	/**
	 * SQL placeholders + values for the open statuses.
	 *
	 * @return array [ placeholders, values ]
	 */
	private static function open_in() {
		$statuses = SeverityManager::OPEN_STATUSES;
		return array( implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ), $statuses );
	}

	/**
	 * Open-issue groups now: [ pillar, category, check_slug, severity, confidence, n ].
	 *
	 * @return array
	 */
	private static function current_groups() {
		global $wpdb;
		$table           = Schema::table( 'issues' );
		list( $ph, $vals ) = self::open_in();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pillar, category, check_slug, severity, confidence, COUNT(*) AS n FROM {$table} WHERE status IN ({$ph}) GROUP BY pillar, category, check_slug, severity, confidence",
				$vals
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Open-issue groups as recorded in a snapshot (severity/status at that time).
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return array
	 */
	public static function snapshot_groups( $snapshot_id ) {
		global $wpdb;
		$si              = Schema::table( 'snapshot_issues' );
		$table           = Schema::table( 'issues' );
		list( $ph, $vals ) = self::open_in();
		$params          = array_merge( array( (int) $snapshot_id ), $vals );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.pillar, i.category, i.check_slug, si.severity, i.confidence, COUNT(*) AS n FROM {$si} si INNER JOIN {$table} i ON i.id = si.issue_id WHERE si.snapshot_id = %d AND si.status IN ({$ph}) GROUP BY i.pillar, i.category, i.check_slug, si.severity, i.confidence",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Number of checks that feed each pillar (from the registered scan modules).
	 *
	 * @return array pillar => int
	 */
	public static function coverage() {
		$out = array_fill_keys( Pillars::ALL, 0 );
		try {
			foreach ( ModuleRegistry::all() as $module ) {
				if ( ! is_object( $module ) || ! method_exists( $module, 'checks' ) ) {
					continue;
				}
				$slug = (string) $module->slug();
				foreach ( array_keys( (array) $module->checks() ) as $check ) {
					$p = Pillars::for_check( $slug, (string) $check );
					if ( isset( $out[ $p ] ) ) {
						++$out[ $p ];
					}
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $out;
	}

	/**
	 * Metrics from other features, sanitised: pillar => list.
	 *
	 * @return array
	 */
	public static function metrics() {
		$raw = array();
		try {
			$raw = apply_filters( 'helix_pillar_metrics', array() );
		} catch ( \Throwable $e ) {
			$raw = array();
		}
		$out = array_fill_keys( Pillars::ALL, array() );
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $pillar => $list ) {
			if ( ! isset( $out[ $pillar ] ) || ! is_array( $list ) ) {
				continue;
			}
			foreach ( $list as $m ) {
				if ( ! is_array( $m ) || empty( $m['label'] ) ) {
					continue;
				}
				$score = null;
				if ( isset( $m['score'] ) && is_numeric( $m['score'] ) ) {
					$score = max( 0, min( 100, (float) $m['score'] ) );
				}
				$out[ $pillar ][] = array(
					'id'      => isset( $m['id'] ) ? sanitize_text_field( (string) $m['id'] ) : '',
					'label'   => sanitize_text_field( (string) $m['label'] ),
					'value'   => isset( $m['value'] ) && is_scalar( $m['value'] ) ? $m['value'] : null,
					'detail'  => isset( $m['detail'] ) ? sanitize_text_field( (string) $m['detail'] ) : '',
					'checked' => isset( $m['checked'] ) ? sanitize_text_field( (string) $m['checked'] ) : '',
					'route'   => isset( $m['route'] ) && is_string( $m['route'] ) && '/' === substr( $m['route'], 0, 1 ) ? sanitize_text_field( $m['route'] ) : '',
					'score'   => $score,
					'scored'  => null !== $score,
				);
			}
		}
		return $out;
	}

	/**
	 * Score a set of issue groups.
	 *
	 * @param array      $groups   Issue groups.
	 * @param array      $coverage pillar => checks.
	 * @param array      $metrics  pillar => metrics.
	 * @param array|null $exclude  Optional [ pillar => points ] to subtract (projections).
	 * @return array { score, grade, pillars: pillar => [...] }
	 */
	public static function compute( array $groups, array $coverage, array $metrics, $exclude = null ) {
		$pillars = array();
		foreach ( Pillars::ALL as $p ) {
			$pillars[ $p ] = array(
				'penalty' => 0.0,
				'counts'  => array_fill_keys( SeverityManager::SEVERITIES, 0 ),
				'open'    => 0,
			);
		}
		foreach ( $groups as $g ) {
			$p = self::pillar_of( $g );
			$n = isset( $g['n'] ) ? (int) $g['n'] : 1;
			$s = SeverityManager::normalize_severity( isset( $g['severity'] ) ? $g['severity'] : 'info' );
			$pillars[ $p ]['penalty']     += self::points( $s, isset( $g['confidence'] ) ? $g['confidence'] : 'likely' ) * $n;
			$pillars[ $p ]['counts'][ $s ] += $n;
			$pillars[ $p ]['open']        += $n;
		}
		$wsum  = 0.0;
		$total = 0.0;
		foreach ( $pillars as $p => &$row ) {
			$penalty = $row['penalty'];
			if ( is_array( $exclude ) && isset( $exclude[ $p ] ) ) {
				$penalty = max( 0.0, $penalty - (float) $exclude[ $p ] );
			}
			$scored = array();
			foreach ( isset( $metrics[ $p ] ) ? $metrics[ $p ] : array() as $m ) {
				if ( null !== $m['score'] ) {
					$scored[] = (float) $m['score'];
				}
			}
			$checks   = isset( $coverage[ $p ] ) ? (int) $coverage[ $p ] : 0;
			$measured = $checks > 0 || $row['open'] > 0 || ! empty( $scored );
			$issue    = self::issue_score( $penalty );
			$metric   = $scored ? array_sum( $scored ) / count( $scored ) : null;
			$score    = null === $metric ? $issue : ( 1 - self::METRIC_SHARE ) * $issue + self::METRIC_SHARE * $metric;
			$row['penalty_used'] = round( $penalty, 2 );
			$row['issue_score']  = round( $issue, 1 );
			$row['metric_score'] = null === $metric ? null : round( $metric, 1 );
			$row['exact']        = $score;
			$row['score']        = $measured ? (int) round( $score ) : null;
			$row['grade']        = $measured ? self::grade( $row['score'] ) : '';
			$row['measured']     = $measured;
			$row['checks']       = $checks;
			$row['weight']       = self::WEIGHTS[ $p ];
			if ( $measured ) {
				$wsum  += self::WEIGHTS[ $p ];
				$total += self::WEIGHTS[ $p ] * $score;
			}
		}
		unset( $row );
		$exact = $wsum > 0 ? $total / $wsum : null;
		return array(
			'exact'   => $exact,
			'score'   => null === $exact ? null : (int) round( $exact ),
			'grade'   => null === $exact ? '' : self::grade( round( $exact ) ),
			'pillars' => $pillars,
		);
	}

	/**
	 * Completed snapshots, newest first.
	 *
	 * @param int $limit Limit.
	 * @return array [ id, number, completed_at, created_at ]
	 */
	public static function completed_snapshots( $limit = 2 ) {
		global $wpdb;
		$table = Schema::table( 'snapshots' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, number, created_at, completed_at FROM {$table} WHERE status IN ('complete','completed','partial') ORDER BY id DESC LIMIT %d", max( 1, (int) $limit ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * ISO 8601 from a GMT MySQL datetime.
	 *
	 * @param string|null $dt Datetime.
	 * @return string|null
	 */
	public static function iso( $dt ) {
		if ( empty( $dt ) || '0000-00-00 00:00:00' === $dt ) {
			return null;
		}
		return gmdate( 'c', strtotime( $dt . ' UTC' ) );
	}

	/**
	 * Labels for pillars.
	 *
	 * @return array
	 */
	private static function labels() {
		return Pillars::labels();
	}

	/**
	 * Formula description for the "How is this calculated?" panel.
	 *
	 * @return array
	 */
	public static function formula() {
		$grades = array();
		foreach ( self::GRADES as $g => $min ) {
			$grades[] = array(
				'grade' => $g,
				'min'   => $min,
				'label' => self::grade_label( $g ),
			);
		}
		$weights = array();
		foreach ( self::WEIGHTS as $p => $w ) {
			$weights[] = array(
				'pillar' => $p,
				'label'  => self::labels()[ $p ],
				'weight' => $w,
			);
		}
		return array(
			'severity'     => SeverityManager::WEIGHTS,
			'confidence'   => SeverityManager::CONFIDENCE,
			'decay'        => self::DECAY,
			'metric_share' => self::METRIC_SHARE,
			'weights'      => $weights,
			'grades'       => $grades,
			'statuses'     => SeverityManager::OPEN_STATUSES,
		);
	}

	/**
	 * Drop the cached rating.
	 *
	 * @return void
	 */
	public static function flush() {
		delete_transient( self::CACHE );
	}

	/**
	 * Current rating (cached 10 minutes; flushed on scans and issue changes).
	 *
	 * @param bool $fresh Skip the cache.
	 * @return array
	 */
	public static function current( $fresh = false ) {
		if ( ! $fresh ) {
			$cached = get_transient( self::CACHE );
			if ( is_array( $cached ) && isset( $cached['version'] ) && 2 === $cached['version'] ) {
				return $cached;
			}
		}
		$data = self::build();
		set_transient( self::CACHE, $data, 10 * MINUTE_IN_SECONDS );
		return $data;
	}

	/**
	 * Build the rating.
	 *
	 * @return array
	 */
	private static function build() {
		$snaps    = self::completed_snapshots( 2 );
		$coverage = self::coverage();
		$metrics  = self::metrics();
		$labels   = self::labels();
		$base     = array(
			'version'     => 2,
			'state'       => $snaps ? 'ok' : 'no_scan',
			'computed_at' => gmdate( 'c' ),
			'host'        => array( 'wpcom' => Http::is_wpcom() ),
			'formula'     => self::formula(),
		);
		if ( ! $snaps ) {
			$pillars = array();
			foreach ( Pillars::ALL as $p ) {
				$pillars[] = array(
					'id'       => $p,
					'label'    => $labels[ $p ],
					'score'    => null,
					'grade'    => '',
					'measured' => false,
					'checks'   => $coverage[ $p ],
					'weight'   => self::WEIGHTS[ $p ],
					'open'     => 0,
					'counts'   => array_fill_keys( SeverityManager::SEVERITIES, 0 ),
					'penalty'  => 0,
					'metrics'  => $metrics[ $p ],
				);
			}
			return array_merge(
				$base,
				array(
					'score'         => null,
					'grade'         => '',
					'label'         => self::grade_label( '' ),
					'last_scan'     => null,
					'previous_scan' => null,
					'delta'         => null,
					'next_grade'    => null,
					'pillars'       => $pillars,
					'actions'       => array(),
					'open'          => 0,
				)
			);
		}

		$now     = self::compute( self::current_groups(), $coverage, $metrics );
		$prev    = null;
		$delta   = null;
		if ( isset( $snaps[1] ) ) {
			$p_calc = self::compute( self::snapshot_groups( (int) $snaps[1]['id'] ), $coverage, $metrics );
			$prev   = array(
				'id'           => (int) $snaps[1]['id'],
				'number'       => (string) $snaps[1]['number'],
				'completed_at' => self::iso( $snaps[1]['completed_at'] ? $snaps[1]['completed_at'] : $snaps[1]['created_at'] ),
				'score'        => $p_calc['score'],
				'grade'        => $p_calc['grade'],
			);
			if ( null !== $p_calc['score'] && null !== $now['score'] ) {
				$delta = $now['score'] - $p_calc['score'];
			}
		}
		$pillars = array();
		$open    = 0;
		foreach ( $now['pillars'] as $p => $row ) {
			$open     += $row['open'];
			$pillars[] = array(
				'id'           => $p,
				'label'        => $labels[ $p ],
				'score'        => $row['score'],
				'grade'        => $row['grade'],
				'measured'     => $row['measured'],
				'checks'       => $row['checks'],
				'weight'       => $row['weight'],
				'open'         => $row['open'],
				'counts'       => $row['counts'],
				'penalty'      => round( $row['penalty'], 2 ),
				'issue_score'  => $row['issue_score'],
				'metric_score' => $row['metric_score'],
				'metrics'      => $metrics[ $p ],
			);
		}
		return array_merge(
			$base,
			array(
				'score'         => $now['score'],
				'exact'         => null === $now['exact'] ? null : round( $now['exact'], 2 ),
				'grade'         => $now['grade'],
				'label'         => self::grade_label( $now['grade'] ),
				'last_scan'     => array(
					'id'           => (int) $snaps[0]['id'],
					'number'       => (string) $snaps[0]['number'],
					'completed_at' => self::iso( $snaps[0]['completed_at'] ? $snaps[0]['completed_at'] : $snaps[0]['created_at'] ),
				),
				'previous_scan' => $prev,
				'delta'         => $delta,
				'next_grade'    => null === $now['score'] ? null : self::next_grade( $now['score'] ),
				'pillars'       => $pillars,
				'actions'       => Actions::top( 3 ),
				'open'          => $open,
			)
		);
	}

	/**
	 * Score of a stored snapshot (for history backfill).
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return array { score, grade, pillars: pillar => score|null, open }
	 */
	public static function for_snapshot( $snapshot_id ) {
		$groups = self::snapshot_groups( $snapshot_id );
		$calc   = self::compute( $groups, self::coverage(), array() );
		return self::compact( $calc );
	}

	/**
	 * Compact { score, grade, pillars, open } for history rows.
	 *
	 * @param array $calc compute() result.
	 * @return array
	 */
	public static function compact( array $calc ) {
		$pillars = array();
		$open    = 0;
		foreach ( $calc['pillars'] as $p => $row ) {
			$pillars[ $p ] = $row['score'];
			$open         += $row['open'];
		}
		return array(
			'score'   => $calc['score'],
			'grade'   => $calc['grade'],
			'pillars' => $pillars,
			'open'    => $open,
		);
	}

	/**
	 * Current rating in compact form (for history rows).
	 *
	 * @return array
	 */
	public static function current_compact() {
		$c       = self::current();
		$pillars = array();
		foreach ( (array) $c['pillars'] as $row ) {
			$pillars[ $row['id'] ] = $row['score'];
		}
		return array(
			'score'   => $c['score'],
			'grade'   => $c['grade'],
			'pillars' => $pillars,
			'open'    => isset( $c['open'] ) ? (int) $c['open'] : 0,
		);
	}

	/**
	 * Pillar context used by projections: current groups, coverage and metrics.
	 *
	 * @return array [ groups, coverage, metrics, base ]
	 */
	public static function context() {
		$groups   = self::current_groups();
		$coverage = self::coverage();
		$metrics  = self::metrics();
		return array( $groups, $coverage, $metrics, self::compute( $groups, $coverage, $metrics ) );
	}
}
