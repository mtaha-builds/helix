<?php
/**
 * Scan module: turns the latest finished audits into findings (no new crawling during a scan).
 *
 * @package Helix
 */

namespace Helix\Features\Audits;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;

defined( 'ABSPATH' ) || exit;

/**
 * Reads stored results only, so it stays fast and side-effect free.
 */
class AuditsModule extends Module {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'audits';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Accessibility & SEO', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Findings from the most recent accessibility audit and SEO crawl.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'a11y' => __( 'Latest accessibility audit', 'helix' ),
			'seo'  => __( 'Latest SEO crawl', 'helix' ),
		);
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		unset( $ctx );
		if ( 'a11y' === $check ) {
			return $this->run_a11y();
		}
		if ( 'seo' === $check ) {
			return $this->run_seo();
		}
		return $this->unknown_check( $check );
	}

	/**
	 * Accessibility findings, one per failing rule.
	 *
	 * @return CheckResult
	 */
	private function run_a11y() {
		$result = $this->result( 'a11y' );
		if ( ! Repository::ready() ) {
			return $result->status( 'skip' )->message( __( 'Audit tables are not installed.', 'helix' ) );
		}
		$run = Repository::latest_run( 'a11y', true );
		if ( ! $run ) {
			return $result->status( 'skip' )->message( __( 'No accessibility audit has been run yet. Run one from Accessibility.', 'helix' ) );
		}
		$map   = array(
			'critical' => 'high',
			'serious'  => 'medium',
			'moderate' => 'low',
			'minor'    => 'info',
		);
		$rules = isset( $run['summary']['rules'] ) ? (array) $run['summary']['rules'] : array();
		foreach ( $rules as $rule ) {
			$advice = A11yRules::get( $rule['id'] );
			$title  = $advice ? $advice['title'] : ( '' !== $rule['help'] ? $rule['help'] : $rule['id'] );
			$result->finding(
				$this->finding( 'a11y', isset( $map[ $rule['impact'] ] ) ? $map[ $rule['impact'] ] : 'low', $title )
					->pillar( 'accessibility' )
					->type( 'REC' )
					->confidence( 'likely' )
					->description(
						sprintf(
							/* translators: 1: rule id, 2: pages, 3: elements */
							__( 'axe-core rule "%1$s" failed on %2$d page(s), %3$d element(s) in total.', 'helix' ),
							$rule['id'],
							(int) $rule['pages'],
							(int) $rule['nodes']
						)
					)
					->evidence(
						array(
							'kb'     => $advice ? A11yRules::code( $rule['id'] ) : 'audits.a11y.other',
							'rule'   => $rule['id'],
							'impact' => $rule['impact'],
							'wcag'   => $rule['wcag'],
							'pages'  => (int) $rule['pages'],
							'nodes'  => (int) $rule['nodes'],
							'run'    => (int) $run['id'],
						)
					)
					->recommendation(
						array(
							'what'  => $title,
							'why'   => $advice ? $advice['who'] : '',
							'how'   => $advice ? $advice['advice'] : $rule['help'],
							'where' => admin_url( 'admin.php?page=helix&p=' . rawurlencode( '/accessibility' ) . '&view=pages&rule=' . rawurlencode( $rule['id'] ) ),
						)
					)
					->source( 'other', 'audits' )
					->fingerprint_parts( array( 'audits', 'a11y', $rule['id'] ) )
			);
		}
		return $result->status( $rules ? 'warn' : 'pass' )->message(
			sprintf(
				/* translators: 1: rules, 2: pages */
				__( '%1$d failing rules across %2$d audited pages.', 'helix' ),
				count( $rules ),
				isset( $run['summary']['totals']['pages'] ) ? (int) $run['summary']['totals']['pages'] : 0
			)
		);
	}

	/**
	 * SEO findings, one per issue code.
	 *
	 * @return CheckResult
	 */
	private function run_seo() {
		$result = $this->result( 'seo' );
		if ( ! Repository::ready() ) {
			return $result->status( 'skip' )->message( __( 'Audit tables are not installed.', 'helix' ) );
		}
		$run = Repository::latest_run( 'seo', true );
		if ( ! $run ) {
			return $result->status( 'skip' )->message( __( 'No SEO crawl has been run yet. Run one from SEO.', 'helix' ) );
		}
		$wpcom = Fetcher::is_wpcom();
		$codes = isset( $run['summary']['counts'] ) ? (array) $run['summary']['counts'] : array();
		$site  = isset( $run['summary']['site']['issues'] ) ? (array) $run['summary']['site']['issues'] : array();
		$items = array();
		foreach ( $site as $code ) {
			$items[ $code ] = 0;
		}
		foreach ( $codes as $code => $n ) {
			$items[ $code ] = (int) $n;
		}
		foreach ( $items as $code => $pages ) {
			$rule = SeoRules::get( $code );
			if ( ! $rule ) {
				continue;
			}
			$severity = $rule['severity'];
			$conf     = 'likely';
			if ( in_array( $code, array( 'thin_content', 'slow_ttfb' ), true ) ) {
				$conf = 'possible';
			}
			if ( 'http_blocked' === $code && $wpcom ) {
				$severity = 'info';
				$conf     = 'informational';
			}
			$f = $this->finding( 'seo', $severity, $rule['title'] )
				->pillar( 'seo' )
				->type( in_array( $code, array( 'http_5xx', 'http_4xx', 'redirect_loop' ), true ) ? 'ERR' : 'REC' )
				->confidence( $conf )
				->description(
					$pages > 0
						/* translators: 1: summary, 2: page count */
						? sprintf( __( '%1$s Affects %2$d crawled page(s).', 'helix' ), $rule['summary'], $pages )
						: $rule['summary']
				)
				->evidence(
					array(
						'kb'    => $rule['kb'],
						'code'  => $code,
						'pages' => $pages,
						'run'   => (int) $run['id'],
					)
				)
				->recommendation(
					array(
						'what'  => $rule['title'],
						'how'   => implode( ' ', $rule['steps'] ),
						'where' => admin_url( 'admin.php?page=helix&p=' . rawurlencode( '/seo' ) . '&issue=' . rawurlencode( $code ) ),
					)
				)
				->source( 'other', 'audits' )
				->fingerprint_parts( array( 'audits', 'seo', $code ) );
			$result->finding( $f );
		}
		return $result->status( $items ? 'warn' : 'pass' )->message(
			sprintf(
				/* translators: 1: issue types, 2: pages */
				__( '%1$d issue types across %2$d crawled pages.', 'helix' ),
				count( $items ),
				isset( $run['summary']['totals']['pages'] ) ? (int) $run['summary']['totals']['pages'] : 0
			)
		);
	}
}
