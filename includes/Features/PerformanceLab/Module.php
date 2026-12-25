<?php
/**
 * Scan module: turns stored profiler and real-user data into findings. Reads stored data only;
 * it never starts a profile or touches visitors.
 *
 * @package Helix
 */

namespace Helix\Features\PerformanceLab;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;

defined( 'ABSPATH' ) || exit;

/**
 * Module.
 */
class Module extends BaseModule {

	/**
	 * Minimum visitor samples before a field metric is reported.
	 */
	const MIN_SAMPLES = 50;

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'performance-lab';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Performance lab', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Plugin cost from the latest profile and real-visitor Web Vitals, when collected.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'plugin_cost' => __( 'Plugin cost per page', 'helix' ),
			'field_lcp'   => __( 'Largest Contentful Paint (visitors)', 'helix' ),
			'field_inp'   => __( 'Interaction to Next Paint (visitors)', 'helix' ),
			'field_cls'   => __( 'Cumulative Layout Shift (visitors)', 'helix' ),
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
		unset( $ctx );
		if ( ! isset( $this->checks()[ $check ] ) ) {
			return $this->unknown_check( $check );
		}
		$result = $this->result( $check );
		if ( ! Repository::ready() ) {
			return $result->status( 'skip' )->message( __( 'Performance lab tables are not installed yet.', 'helix' ) );
		}
		if ( 'plugin_cost' === $check ) {
			return $this->plugin_cost( $result );
		}
		return $this->field( $result, substr( $check, 6 ) );
	}

	/**
	 * Plugin cost from the latest successful profile (30 days).
	 *
	 * @param CheckResult $result Result.
	 * @return CheckResult
	 */
	private function plugin_cost( CheckResult $result ) {
		$run = Repository::latest( 'profile', 'done' );
		if ( ! $run || strtotime( $run['created_at'] ) < time() - 30 * DAY_IN_SECONDS ) {
			return $result->status( 'skip' )->message( __( 'No recent profile. Run one from Performance lab › Profiler.', 'helix' ) );
		}
		$data  = $run['data'];
		$total = max( 1.0, (float) $data['total_ms'] );
		foreach ( (array) $data['components'] as $c ) {
			if ( 'plugin' !== $c['type'] && 'mu-plugin' !== $c['type'] && 'theme' !== $c['type'] ) {
				continue;
			}
			if ( 'helix' === $c['slug'] ) {
				continue;
			}
			$ms    = (float) $c['hook_ms'];
			$share = $ms / $total;
			if ( $ms < 100 || $share < 0.15 ) {
				continue;
			}
			$sev = ( $ms >= 400 && $share >= 0.3 ) ? 'high' : 'medium';
			$result->finding(
				$this->finding(
					'plugin_cost',
					$sev,
					/* translators: 1: component name, 2: milliseconds */
					sprintf( __( '%1$s takes about %2$d ms of each page request', 'helix' ), $c['name'], (int) round( $ms ) )
				)
					->pillar( 'performance' )
					->confidence( 'likely' )
					->description(
						sprintf(
							/* translators: 1: percent, 2: url */
							__( 'In the latest profile of %2$s, its hook callbacks used %1$d%% of the server time. One profile is a single sample; run it again to confirm.', 'helix' ),
							(int) round( $share * 100 ),
							$run['url']
						)
					)
					->evidence(
						array(
							'component' => $c['id'],
							'hook_ms'   => $ms,
							'queries'   => (int) $c['queries'],
							'total_ms'  => $total,
							'profile'   => (int) $run['id'],
						)
					)
					->recommendation(
						array(
							'what' => __( 'Check whether this plugin needs to run on every page, and look for a lighter setting or alternative.', 'helix' ),
							'why'  => __( 'Server time adds directly to Time to First Byte for every uncached visit.', 'helix' ),
						)
					)
					->source( 'theme' === $c['type'] ? 'theme' : 'plugin', (string) $c['slug'] )
			);
		}
		return $result;
	}

	/**
	 * Field metric (7 days).
	 *
	 * @param CheckResult $result Result.
	 * @param string      $metric lcp|inp|cls.
	 * @return CheckResult
	 */
	private function field( CheckResult $result, $metric ) {
		$summary = Repository::summary( 7, '', 7 );
		$m       = isset( $summary['metrics'][ $metric ] ) ? $summary['metrics'][ $metric ] : null;
		if ( ! $m || $m['samples'] < self::MIN_SAMPLES ) {
			return $result->status( 'skip' )->message( __( 'Not enough real-visitor samples in the last 7 days (turn on real-user Web Vitals to collect them).', 'helix' ) );
		}
		if ( 'good' === $m['rating'] ) {
			return $result;
		}
		$labels = array(
			'lcp' => __( 'Largest Contentful Paint', 'helix' ),
			'inp' => __( 'Interaction to Next Paint', 'helix' ),
			'cls' => __( 'Cumulative Layout Shift', 'helix' ),
		);
		$value  = 'cls' === $metric ? number_format_i18n( (float) $m['p75'], 2 ) : number_format_i18n( (float) $m['p75'] ) . ' ms';
		$result->finding(
			$this->finding(
				'field_' . $metric,
				'poor' === $m['rating'] ? 'high' : 'medium',
				/* translators: 1: metric name, 2: value */
				sprintf( __( 'Visitors see a slow %1$s (p75 %2$s)', 'helix' ), $labels[ $metric ], $value )
			)
				->pillar( 'performance' )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: %d: samples */
						__( 'Measured in real visitors’ browsers over the last 7 days (%d samples). 75%% of visits were at or below this value.', 'helix' ),
						(int) $m['samples']
					)
				)
				->evidence(
					array(
						'metric'  => $metric,
						'p75'     => $m['p75'],
						'samples' => (int) $m['samples'],
						'poor'    => (int) $m['poor'],
					)
				)
		);
		return $result;
	}
}
