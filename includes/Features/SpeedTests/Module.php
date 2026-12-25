<?php
/**
 * Scan module "labs": findings from stored speed tests and visual checks (no HTTP in the scan).
 *
 * @package Helix
 */

namespace Helix\Features\SpeedTests;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;

defined( 'ABSPATH' ) || exit;

/**
 * Module.
 */
class Module extends BaseModule {

	/**
	 * Feature.
	 *
	 * @var Feature
	 */
	private $feature;

	/**
	 * Constructor.
	 *
	 * @param Feature $feature Feature.
	 */
	public function __construct( $feature ) {
		$this->feature = $feature;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'labs';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Speed tests and visual check', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Google Lighthouse scores from the last speed tests, and visual changes found after the last update.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'psi_mobile'     => __( 'Mobile speed score (Google PageSpeed Insights)', 'helix' ),
			'visual_changed' => __( 'Pages that look different after an update', 'helix' ),
		);
	}

	/**
	 * Run.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		if ( ! array_key_exists( $check, $this->checks() ) ) {
			return $this->unknown_check( $check );
		}
		$result = $this->result( $check );
		return 'psi_mobile' === $check ? $this->psi( $result ) : $this->visual( $result );
	}

	/**
	 * Mobile PSI findings (one per page under the threshold, tested in the last 30 days).
	 *
	 * @param CheckResult $result Result.
	 * @return CheckResult
	 */
	private function psi( CheckResult $result ) {
		$rows = array();
		if ( Psi::ready() ) {
			foreach ( Psi::latest() as $r ) {
				if ( 'mobile' === $r['strategy'] && null !== $r['scores']['performance'] && strtotime( $r['created_at'] ) > time() - 30 * DAY_IN_SECONDS ) {
					$rows[] = $r;
				}
			}
		}
		if ( ! $rows ) {
			return $result->status( 'skip' )
				->message( __( 'No recent mobile speed test. Run one from Speed tests.', 'helix' ) )
				->limitation( __( 'Speed tests run on Google servers only when you turn them on; the main scan only reads stored results.', 'helix' ) );
		}
		$poor = 0;
		foreach ( $rows as $r ) {
			$score = (int) $r['scores']['performance'];
			if ( $score >= Psi::POOR_SCORE ) {
				continue;
			}
			++$poor;
			$top = array();
			foreach ( array_slice( $r['opportunities'], 0, 3 ) as $o ) {
				$top[] = $o['title'] . ( $o['saving_ms'] ? ' (' . sprintf( /* translators: %s: seconds */ __( 'about %s s', 'helix' ), number_format_i18n( $o['saving_ms'] / 1000, 1 ) ) . ')' : '' );
			}
			$result->finding(
				$this->finding( 'psi_mobile', $score < 30 ? 'high' : 'medium', sprintf( /* translators: 1: score, 2: path */ __( 'Mobile speed score %1$d on %2$s', 'helix' ), $score, $r['path'] ) )
					->type( 'PRF' )
					->pillar( 'performance' )
					->confidence( 'likely' )
					->description( __( 'Google Lighthouse rates this page as slow on a mid-range phone with a throttled connection. Real visitors on fast devices may see it load faster; the score varies a few points between runs.', 'helix' ) )
					->evidence(
						array(
							'url'          => $r['url'],
							'score'        => $score,
							'lcp_ms'       => $r['lab']['lcp_ms'],
							'tbt_ms'       => $r['lab']['tbt_ms'],
							'cls'          => $r['lab']['cls'],
							'top_fixes'    => $top,
							'field_data'   => $r['field'] ? $r['field']['overall'] : 'none',
							'tested_at'    => $r['created_at'],
							'lighthouse'   => $r['lighthouse'],
						)
					)
					->recommendation(
						array(
							'what'     => __( 'Fix the top opportunities for this page, then test again', 'helix' ),
							'how'      => __( 'Open Speed tests, select the page and work through "What to fix first" from the top.', 'helix' ),
							'current'  => (string) $score,
							'suggested' => __( '50 or more (90+ is good)', 'helix' ),
							'where'    => $r['url'],
						)
					)
					->fingerprint_parts( array( 'labs', 'psi_mobile', md5( $r['url'] ) ) )
			);
		}
		if ( ! $poor ) {
			return $result->status( 'pass' )->message( sprintf( /* translators: %d: pages */ _n( 'The tested page scores %d or more on mobile.', 'All tested pages score %d or more on mobile.', count( $rows ), 'helix' ), Psi::POOR_SCORE ) );
		}
		return $result->status( 'warn' )->message( sprintf( /* translators: %d: pages */ _n( '%d page scores under 50 on mobile.', '%d pages score under 50 on mobile.', $poor, 'helix' ), $poor ) );
	}

	/**
	 * Visual change after the last Safe Updates run.
	 *
	 * @param CheckResult $result Result.
	 * @return CheckResult
	 */
	private function visual( CheckResult $result ) {
		$diffs = Visual::ready() ? Visual::latest_update_diffs( 14 ) : array();
		if ( ! $diffs ) {
			return $result->status( 'skip' )
				->message( __( 'No visual check after an update in the last 14 days.', 'helix' ) )
				->limitation( __( 'Screenshots are taken in your browser when you use Safe Updates or Visual check.', 'helix' ) );
		}
		$limit   = (float) $this->feature->setting( 'visual_alert_percent', 1.0 );
		$changed = array();
		foreach ( $diffs as $d ) {
			if ( (float) $d['diff_percent'] >= $limit ) {
				$changed[] = $d;
			}
		}
		if ( ! $changed ) {
			return $result->status( 'pass' )->message( __( 'Pages looked the same after the last update.', 'helix' ) );
		}
		foreach ( $changed as $d ) {
			$pct = (float) $d['diff_percent'];
			$result->finding(
				$this->finding( 'visual_changed', $pct >= 10 ? 'medium' : 'low', sprintf( /* translators: 1: percent, 2: path, 3: width */ __( '%1$s%% of %2$s looks different after an update (%3$d px wide)', 'helix' ), number_format_i18n( $pct, 1 ), $d['path'], $d['viewport'] ) )
					->type( 'BUG' )
					->pillar( 'reliability' )
					->confidence( 'possible' )
					->description( __( 'A screenshot taken after the update differs from the one taken before it. This can be an expected change (new content, a rotating banner) or a broken layout. Screenshots are an approximation of the real rendering.', 'helix' ) )
					->evidence(
						array(
							'url'           => $d['url'],
							'viewport'      => $d['viewport'],
							'diff_percent'  => $pct,
							'height_change' => $d['height_change'],
							'threshold'     => $d['threshold'],
							'compared_at'   => $d['created_at'],
							'update_run'    => $d['ref'],
						)
					)
					->recommendation(
						array(
							'what'  => __( 'Look at the before and after screenshots', 'helix' ),
							'how'   => __( 'Open Visual check, open the comparison and use the slider. If the layout is broken, roll the update back from Safe Updates.', 'helix' ),
							'where' => $d['url'],
						)
					)
					->fingerprint_parts( array( 'labs', 'visual_changed', md5( $d['url'] ), (string) $d['viewport'] ) )
			);
		}
		return $result->status( 'warn' )->message( sprintf( /* translators: %d: count */ _n( '%d screenshot changed after the last update.', '%d screenshots changed after the last update.', count( $changed ), 'helix' ), count( $changed ) ) );
	}
}
