<?php
/**
 * Severity, confidence, score and status rules.
 *
 * @package Helix
 */

namespace Helix\Issues;

defined( 'ABSPATH' ) || exit;

/**
 * Score = max(0, round(100 − Σ weight × confidence multiplier)) over open issues.
 */
final class SeverityManager {

	/**
	 * Severity weights.
	 *
	 * @var array
	 */
	const WEIGHTS = array(
		'critical' => 25,
		'high'     => 12,
		'medium'   => 5,
		'low'      => 1,
		'info'     => 0,
	);

	/**
	 * Confidence multipliers.
	 *
	 * @var array
	 */
	const CONFIDENCE = array(
		'confirmed'     => 1.0,
		'likely'        => 0.8,
		'possible'      => 0.5,
		'informational' => 0.0,
	);

	/**
	 * Statuses that count as open.
	 *
	 * @var string[]
	 */
	const OPEN_STATUSES = array( 'new', 'open', 'investigating', 'reopened' );

	/**
	 * All issue statuses.
	 *
	 * @var string[]
	 */
	const STATUSES = array( 'new', 'open', 'investigating', 'resolved', 'reopened', 'ignored', 'false_positive', 'accepted_risk' );

	/**
	 * Severities, most severe first.
	 *
	 * @var string[]
	 */
	const SEVERITIES = array( 'critical', 'high', 'medium', 'low', 'info' );

	/**
	 * Normalise a severity string.
	 *
	 * @param string $severity Severity.
	 * @return string
	 */
	public static function normalize_severity( $severity ) {
		$severity = strtolower( trim( (string) $severity ) );
		$aliases  = array(
			'error'    => 'high',
			'warning'  => 'medium',
			'notice'   => 'low',
			'moderate' => 'medium',
			'minor'    => 'low',
			'major'    => 'high',
		);
		if ( isset( $aliases[ $severity ] ) ) {
			$severity = $aliases[ $severity ];
		}
		return isset( self::WEIGHTS[ $severity ] ) ? $severity : 'info';
	}

	/**
	 * Normalise a confidence string.
	 *
	 * @param string $confidence Confidence.
	 * @return string
	 */
	public static function normalize_confidence( $confidence ) {
		$confidence = strtolower( trim( (string) $confidence ) );
		return isset( self::CONFIDENCE[ $confidence ] ) ? $confidence : 'likely';
	}

	/**
	 * Rank (0 = critical … 4 = info).
	 *
	 * @param string $severity Severity.
	 * @return int
	 */
	public static function rank( $severity ) {
		$pos = array_search( self::normalize_severity( $severity ), self::SEVERITIES, true );
		return false === $pos ? 4 : (int) $pos;
	}

	/**
	 * Whether a status is open.
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	public static function is_open( $status ) {
		return in_array( (string) $status, self::OPEN_STATUSES, true );
	}

	/**
	 * Only open issues.
	 *
	 * @param array $issues Issues (arrays with severity, confidence, status).
	 * @return array
	 */
	private static function open_only( array $issues ) {
		return array_filter(
			$issues,
			static function ( $issue ) {
				return is_array( $issue ) && self::is_open( isset( $issue['status'] ) ? $issue['status'] : 'new' );
			}
		);
	}

	/**
	 * Health score.
	 *
	 * @param array $issues Issues.
	 * @return int
	 */
	public static function score( array $issues ) {
		$sum = 0.0;
		foreach ( self::open_only( $issues ) as $issue ) {
			$sev  = self::normalize_severity( isset( $issue['severity'] ) ? $issue['severity'] : 'info' );
			$conf = self::normalize_confidence( isset( $issue['confidence'] ) ? $issue['confidence'] : 'likely' );
			$sum += self::WEIGHTS[ $sev ] * self::CONFIDENCE[ $conf ];
		}
		return (int) max( 0, round( 100 - $sum ) );
	}

	/**
	 * Overall status: critical | at_risk | attention | healthy.
	 *
	 * @param array $issues Issues.
	 * @return string
	 */
	public static function status( array $issues ) {
		$has_high   = false;
		$has_medium = false;
		foreach ( self::open_only( $issues ) as $issue ) {
			$sev  = self::normalize_severity( isset( $issue['severity'] ) ? $issue['severity'] : 'info' );
			$conf = self::normalize_confidence( isset( $issue['confidence'] ) ? $issue['confidence'] : 'likely' );
			if ( 'critical' === $sev && in_array( $conf, array( 'confirmed', 'likely' ), true ) ) {
				return 'critical';
			}
			if ( 'high' === $sev || 'critical' === $sev ) {
				$has_high = true;
			} elseif ( 'medium' === $sev ) {
				$has_medium = true;
			}
		}
		if ( $has_high ) {
			return 'at_risk';
		}
		return $has_medium ? 'attention' : 'healthy';
	}

	/**
	 * Translated label of an overall/category status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function label( $status ) {
		$labels = array(
			'critical'  => __( 'Critical', 'helix' ),
			'at_risk'   => __( 'At risk', 'helix' ),
			'attention' => __( 'Needs attention', 'helix' ),
			'healthy'   => __( 'Healthy', 'helix' ),
			'unknown'   => __( 'Not scanned yet', 'helix' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $status;
	}

	/**
	 * Count open issues per severity.
	 *
	 * @param array $issues Issues.
	 * @return array
	 */
	public static function counts( array $issues ) {
		$counts = array_fill_keys( self::SEVERITIES, 0 );
		foreach ( self::open_only( $issues ) as $issue ) {
			++$counts[ self::normalize_severity( isset( $issue['severity'] ) ? $issue['severity'] : 'info' ) ];
		}
		return $counts;
	}
}
