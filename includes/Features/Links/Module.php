<?php
/**
 * Scan module: turns stored link results into findings (no HTTP during the main scan).
 *
 * @package Helix
 */

namespace Helix\Features\Links;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;

defined( 'ABSPATH' ) || exit;

/**
 * "links" category.
 */
class Module extends BaseModule {

	/**
	 * Max individual broken-link findings (the rest are summarised).
	 */
	const MAX_FINDINGS = 50;

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'links';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Links', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Broken links, redirects and links that could not be verified, from the last link check.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'broken'    => __( 'Broken links', 'helix' ),
			'redirects' => __( 'Redirected links', 'helix' ),
			'warnings'  => __( 'Links that need a look', 'helix' ),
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
		$state  = Scanner::state();
		if ( ! Repository::ready() || empty( $state['last_run_finished'] ) ) {
			return $result->status( 'skip' )
				->message( __( 'No link check has run yet. Start one from Links.', 'helix' ) )
				->limitation( __( 'Links are checked by their own background job, not during the main scan.', 'helix' ) );
		}
		$counts = Repository::counts();
		$when   = mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), get_date_from_gmt( $state['last_run_finished'] ) );
		$result->data(
			array(
				'counts'       => $counts,
				'last_checked' => $state['last_run_finished'],
			)
		);

		if ( 'broken' === $check ) {
			return $this->broken( $result, $counts, $when );
		}
		if ( 'redirects' === $check ) {
			if ( ! $counts['redirect'] ) {
				return $result->status( 'pass' )->message( __( 'No redirected links.', 'helix' ) );
			}
			$sample = array();
			foreach ( Repository::top( 'redirect', 10 ) as $row ) {
				$sample[] = $row['url'] . ' → ' . $row['final_url'];
			}
			$result->status( 'info' )->message( sprintf( /* translators: %d: count */ _n( '%d link redirects.', '%d links redirect.', $counts['redirect'], 'helix' ), $counts['redirect'] ) );
			$result->finding(
				$this->finding( 'redirects', $counts['redirect'] > 50 ? 'low' : 'info', sprintf( /* translators: %d: count */ _n( '%d link goes through a redirect', '%d links go through a redirect', $counts['redirect'], 'helix' ), $counts['redirect'] ) )
					->type( 'REC' )
					->pillar( 'seo' )
					->confidence( 'confirmed' )
					->description( __( 'These links work but pass through one or more redirects. Pointing them at the final address saves a round trip and keeps link equity.', 'helix' ) )
					->evidence(
						array(
							'count'        => $counts['redirect'],
							'examples'     => $sample,
							'last_checked' => $when,
						)
					)
					->recommendation(
						array(
							'what' => __( 'Update links to their final address', 'helix' ),
							'how'  => __( 'Open Links, filter by "Redirect" and edit each source.', 'helix' ),
						)
					)
					->fingerprint_parts( array( 'links', 'redirects' ) )
			);
			return $result;
		}

		// Warnings.
		if ( ! $counts['warning'] ) {
			return $result->status( 'pass' )->message( __( 'No links need a manual look.', 'helix' ) );
		}
		$result->status( 'warn' )->message( sprintf( /* translators: %d: count */ _n( '%d link could not be fully verified.', '%d links could not be fully verified.', $counts['warning'], 'helix' ), $counts['warning'] ) );
		$sample = array();
		foreach ( Repository::top( 'warning', 10 ) as $row ) {
			$sample[] = $row['url'] . ' (' . ( $row['error_type'] ? $row['error_type'] : $row['http_code'] ) . ')';
		}
		$result->finding(
			$this->finding( 'warnings', 'low', sprintf( /* translators: %d: count */ _n( '%d link needs a manual look', '%d links need a manual look', $counts['warning'], 'helix' ), $counts['warning'] ) )
				->type( 'REC' )
				->pillar( 'content' )
				->confidence( 'possible' )
				->description( __( 'Timeouts, server errors seen once, access denied to automated checks, certificate problems or possible soft 404 pages. They may work in a browser.', 'helix' ) )
				->evidence(
					array(
						'count'        => $counts['warning'],
						'examples'     => $sample,
						'last_checked' => $when,
					)
				)
				->recommendation(
					array(
						'what' => __( 'Open each link in a browser to confirm', 'helix' ),
						'how'  => __( 'Open Links, filter by "Warning", open the link and recheck or ignore it.', 'helix' ),
					)
				)
				->fingerprint_parts( array( 'links', 'warnings' ) )
		);
		return $result;
	}

	/**
	 * Broken-link findings: one per URL (most used first), the rest summarised.
	 *
	 * @param CheckResult $result Result.
	 * @param array       $counts Counts.
	 * @param string      $when   Last check (local time).
	 * @return CheckResult
	 */
	private function broken( CheckResult $result, array $counts, $when ) {
		if ( ! $counts['broken'] ) {
			return $result->status( 'pass' )->message( __( 'No broken links found in the last check.', 'helix' ) );
		}
		$result->status( 'fail' )->message( sprintf( /* translators: %d: count */ _n( '%d broken link.', '%d broken links.', $counts['broken'], 'helix' ), $counts['broken'] ) );
		$rows    = Repository::top( 'broken', self::MAX_FINDINGS );
		$sources = Repository::sources_for( wp_list_pluck( $rows, 'id' ), 5 );
		foreach ( $rows as $row ) {
			$where = array();
			foreach ( isset( $sources[ (int) $row['id'] ] ) ? $sources[ (int) $row['id'] ] : array() as $s ) {
				$where[] = $s['title'] . ( '' !== $s['anchor'] ? ' — "' . $s['anchor'] . '"' : '' );
			}
			$internal = 'internal' === $row['kind'];
			$result->finding(
				$this->finding( 'broken', $internal || (int) $row['source_count'] >= 5 ? 'medium' : 'low', sprintf( /* translators: %s: URL */ __( 'Broken link: %s', 'helix' ), Repository::clip( $row['url'], 120 ) ) )
					->type( 'BUG' )
					->pillar( 'content' )
					->confidence( in_array( (int) $row['http_code'], array( 404, 410 ), true ) || 'dns' === $row['error_type'] ? 'confirmed' : 'likely' )
					->description( '' !== $row['error_message'] ? $row['error_message'] : __( 'The link does not lead to a working page.', 'helix' ) )
					->evidence(
						array(
							'url'          => $row['url'],
							'kind'         => $row['kind'],
							'http_code'    => (int) $row['http_code'],
							'error'        => $row['error_type'],
							'used_in'      => $where,
							'used_count'   => (int) $row['source_count'],
							'last_checked' => $when,
						)
					)
					->recommendation(
						array(
							'what'  => __( 'Fix or remove the link where it is used', 'helix' ),
							'how'   => __( 'Open Links, select the link and use "Edit" next to each place it appears. Helix never edits content for you.', 'helix' ),
							'where' => implode( '; ', array_slice( $where, 0, 5 ) ),
						)
					)
					->fingerprint_parts( array( 'links', 'broken', $row['url_hash'] ) )
			);
		}
		if ( $counts['broken'] > self::MAX_FINDINGS ) {
			$result->limitation( sprintf( /* translators: %d: count */ __( 'Only the %d most-used broken links are listed as issues; Links shows all of them.', 'helix' ), self::MAX_FINDINGS ) );
		}
		return $result;
	}
}
