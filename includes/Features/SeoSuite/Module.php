<?php
/**
 * Scan module: findings from stored Search Console data, the 404 log, redirects and schema.
 * No HTTP during the main scan.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;

defined( 'ABSPATH' ) || exit;

/**
 * Category "seo-suite", pillar seo.
 */
class Module extends BaseModule {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'seo-suite';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Search and redirects', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Search Console connection and trends, 404s with traffic, redirect loops and structured-data errors.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'gsc_not_connected' => __( 'Search Console connection', 'helix' ),
			'losing_clicks'     => __( 'Pages losing clicks', 'helix' ),
			'traffic_404'       => __( '404s with traffic', 'helix' ),
			'redirect_loops'    => __( 'Redirect loops', 'helix' ),
			'schema_errors'     => __( 'Structured data errors', 'helix' ),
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
		switch ( $check ) {
			case 'gsc_not_connected':
				if ( Gsc::connected() ) {
					return $result->status( 'pass' )->message( __( 'Search Console is connected.', 'helix' ) );
				}
				$result->status( 'info' )->message( __( 'Search Console is not connected.', 'helix' ) );
				$result->finding(
					$this->finding( 'gsc_not_connected', 'info', __( 'Search Console is not connected', 'helix' ) )
						->type( 'REC' )
						->pillar( 'seo' )
						->confidence( 'informational' )
						->description( __( 'Without Search Console, Helix cannot show which searches bring visitors, which pages are losing clicks, or keyword positions.', 'helix' ) )
						->recommendation(
							array(
								'what' => __( 'Connect Search Console with your own Google Cloud OAuth client', 'helix' ),
								'how'  => __( 'Open Search and redirects › Search Console and follow the setup guide. Access is read-only.', 'helix' ),
							)
						)
						->fingerprint_parts( array( 'seo-suite', 'gsc_not_connected' ) )
				);
				return $result;

			case 'losing_clicks':
				if ( ! Gsc::connected() ) {
					return $result->status( 'skip' )->message( __( 'Search Console is not connected.', 'helix' ) );
				}
				$ratio = Feature::$instance ? (int) Feature::$instance->setting( 'losing_clicks_ratio', 30 ) : 30;
				$pages = Gsc::losing_pages( $ratio );
				if ( ! $pages ) {
					return $result->status( 'pass' )->message( __( 'No page lost a large share of its clicks in the last 28 days.', 'helix' ) );
				}
				$result->status( 'warn' )->message( sprintf( /* translators: %d: count */ _n( '%d page is losing clicks.', '%d pages are losing clicks.', count( $pages ), 'helix' ), count( $pages ) ) );
				foreach ( array_slice( $pages, 0, 10 ) as $p ) {
					$drop = (int) round( ( $p['prev_clicks'] - $p['clicks'] ) / max( 1, $p['prev_clicks'] ) * 100 );
					$result->finding(
						$this->finding( 'losing_clicks', $drop >= 60 ? 'medium' : 'low', sprintf( /* translators: 1: URL, 2: percent */ __( 'Clicks down %2$d%% for %1$s', 'helix' ), $p['item'], $drop ) )
							->type( 'REC' )
							->pillar( 'seo' )
							->confidence( 'confirmed' )
							->description( __( 'Clicks from Google search in the last 28 days compared with the 28 days before (Search Console data, about 3 days behind).', 'helix' ) )
							->evidence(
								array(
									'url'             => $p['item'],
									'clicks'          => $p['clicks'],
									'previous_clicks' => $p['prev_clicks'],
									'position'        => $p['position'],
									'previous_position' => $p['prev_position'],
								)
							)
							->recommendation(
								array(
									'what' => __( 'Find out why the page lost clicks', 'helix' ),
									'how'  => __( 'Compare position and impressions: a position drop points at competition or content, falling impressions at demand or indexing.', 'helix' ),
								)
							)
							->fingerprint_parts( array( 'seo-suite', 'losing_clicks', md5( $p['item'] ) ) )
					);
				}
				return $result;

			case 'traffic_404':
				$rows = NotFoundLog::top( 5, 20 );
				if ( ! $rows ) {
					return $result->status( 'pass' )->message( __( 'No missing page has had five or more human visits.', 'helix' ) )
						->limitation( __( 'Only counts visits while the 404 log is on.', 'helix' ) );
				}
				$result->status( 'warn' )->message( sprintf( /* translators: %d: count */ _n( '%d missing address still gets visits.', '%d missing addresses still get visits.', count( $rows ), 'helix' ), count( $rows ) ) );
				foreach ( $rows as $r ) {
					$result->finding(
						$this->finding( 'traffic_404', $r['hits'] >= 50 ? 'medium' : 'low', sprintf( /* translators: 1: path, 2: hits */ __( '404 with %2$d visits: %1$s', 'helix' ), $r['path'], $r['hits'] ) )
							->type( 'BUG' )
							->pillar( 'seo' )
							->confidence( 'likely' )
							->description( __( 'Visitors keep asking for an address that does not exist. Bot traffic is excluded as far as the user agent allows.', 'helix' ) )
							->evidence(
								array(
									'path'          => $r['path'],
									'hits'          => $r['hits'],
									'last_referrer' => $r['referrer'],
									'last_seen'     => $r['last_seen'],
								)
							)
							->recommendation(
								array(
									'what' => __( 'Redirect the address to the closest live page, or mark it gone', 'helix' ),
									'how'  => __( 'Open Search and redirects › 404 log and choose "Create redirect".', 'helix' ),
								)
							)
							->fingerprint_parts( array( 'seo-suite', 'traffic_404', md5( strtolower( $r['path'] ) ) ) )
					);
				}
				return $result;

			case 'redirect_loops':
				$loops = Redirects::loops();
				if ( ! $loops ) {
					return $result->status( 'pass' )->message( __( 'No redirect loops.', 'helix' ) );
				}
				$result->status( 'fail' )->message( sprintf( /* translators: %d: count */ _n( '%d redirect is part of a loop.', '%d redirects are part of a loop.', count( $loops ), 'helix' ), count( $loops ) ) );
				foreach ( array_slice( $loops, 0, 20, true ) as $id => $chain ) {
					$result->finding(
						$this->finding( 'redirect_loops', 'high', sprintf( /* translators: %s: chain */ __( 'Redirect loop: %s', 'helix' ), implode( ' → ', $chain ) ) )
							->type( 'BUG' )
							->pillar( 'seo' )
							->confidence( 'confirmed' )
							->description( __( 'Browsers stop with "too many redirects" and search engines drop the address.', 'helix' ) )
							->evidence(
								array(
									'rule_id' => $id,
									'chain'   => $chain,
								)
							)
							->recommendation(
								array(
									'what' => __( 'Change or switch off one redirect in the chain', 'helix' ),
									'how'  => __( 'Open Search and redirects › Redirects; rules in a loop are marked.', 'helix' ),
								)
							)
							->fingerprint_parts( array( 'seo-suite', 'redirect_loops', (string) $id ) )
					);
				}
				return $result;

			case 'schema_errors':
				$errs = Schema::errors( 30 );
				if ( ! $errs ) {
					return $result->status( 'pass' )->message( __( 'No errors in Helix structured data.', 'helix' ) )
						->limitation( __( 'Checks the structured data edited in Helix only, not markup from the theme or other plugins.', 'helix' ) );
				}
				$result->status( 'warn' )->message( sprintf( /* translators: %d: count */ _n( '%d structured data item has errors.', '%d structured data items have errors.', count( $errs ), 'helix' ), count( $errs ) ) );
				foreach ( $errs as $e ) {
					$result->finding(
						$this->finding( 'schema_errors', 'low', sprintf( /* translators: 1: type, 2: page */ __( '%1$s structured data has errors on %2$s', 'helix' ), $e['type'], $e['title'] ) )
							->type( 'BUG' )
							->pillar( 'seo' )
							->confidence( 'confirmed' )
							->description( implode( ' ', $e['errors'] ) )
							->evidence( $e )
							->recommendation(
								array(
									'what' => __( 'Fill in the missing or invalid fields', 'helix' ),
									'how'  => __( 'Open Search and redirects › Structured data. Items with errors are not printed on the page until they are fixed.', 'helix' ),
								)
							)
							->fingerprint_parts( array( 'seo-suite', 'schema_errors', (string) $e['post_id'], $e['type'], md5( $e['title'] ) ) )
					);
				}
				return $result;
		}
		return $result;
	}
}
