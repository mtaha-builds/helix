<?php
/**
 * Scan module: old or indexable staging copies (reads stored records, no HTTP).
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;

defined( 'ABSPATH' ) || exit;

/**
 * "staging" category, pillar maintenance.
 */
class Module extends BaseModule {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'staging';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Staging', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Staging copies made by Helix: age and search-engine visibility.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'stale'     => __( 'Old staging copies', 'helix' ),
			'indexable' => __( 'Staging copies visible to search engines', 'helix' ),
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
		$sites  = array_filter(
			Registry::sites(),
			function ( $s ) {
				return isset( $s['status'] ) && 'ready' === $s['status'];
			}
		);
		if ( ! $sites ) {
			return $result->status( 'skip' )->message( __( 'No staging copies made by Helix.', 'helix' ) );
		}
		return 'stale' === $check ? $this->stale( $result, $sites ) : $this->indexable( $result, $sites );
	}

	/**
	 * Copies older than the configured number of days.
	 *
	 * @param CheckResult $result Result.
	 * @param array       $sites  Sites.
	 * @return CheckResult
	 */
	private function stale( CheckResult $result, array $sites ) {
		$cfg  = Ops::settings();
		$days = max( 7, (int) $cfg['stale_days'] );
		$old  = 0;
		foreach ( $sites as $s ) {
			$age = (int) floor( ( time() - strtotime( $s['created_at'] . ' UTC' ) ) / DAY_IN_SECONDS );
			if ( $age < $days ) {
				continue;
			}
			++$old;
			$result->finding(
				$this->finding( 'stale', $age > 90 ? 'medium' : 'low', sprintf( /* translators: 1: name, 2: days */ __( 'Staging copy "%1$s" is %2$d days old', 'helix' ), $s['name'], $age ) )
					->type( 'REC' )
					->pillar( 'maintenance' )
					->confidence( 'confirmed' )
					->description( __( 'An old copy drifts away from the live site. Pushing it later would bring back old content and settings, and its plugins stop getting updates.', 'helix' ) )
					->evidence(
						array(
							'name'       => $s['name'],
							'url'        => $s['url'],
							'created_at' => $s['created_at'],
							'age_days'   => $age,
							'size'       => Ops::size( (int) $s['files_bytes'] + (int) $s['db_bytes'] ),
						)
					)
					->recommendation(
						array(
							'what' => __( 'Delete the copy and make a fresh one when you next need it', 'helix' ),
							'how'  => __( 'Open Helix > Staging, choose Delete on the copy and type its name to confirm.', 'helix' ),
						)
					)
					->fingerprint_parts( array( 'staging', 'stale', $s['name'], $s['token'] ) )
			);
		}
		if ( ! $old ) {
			/* translators: %d: days */
			return $result->status( 'pass' )->message( sprintf( __( 'All staging copies are less than %d days old.', 'helix' ), $days ) );
		}
		return $result->status( 'warn' )->message( sprintf( /* translators: %d: count */ _n( '%d staging copy is old.', '%d staging copies are old.', $old, 'helix' ), $old ) );
	}

	/**
	 * Copies that search engines could index.
	 *
	 * @param CheckResult $result Result.
	 * @param array       $sites  Sites.
	 * @return CheckResult
	 */
	private function indexable( CheckResult $result, array $sites ) {
		$bad = 0;
		foreach ( $sites as $s ) {
			$state = self::visibility( $s );
			if ( ! $state['problems'] ) {
				continue;
			}
			++$bad;
			$result->finding(
				$this->finding( 'indexable', 'high', sprintf( /* translators: %s: name */ __( 'Staging copy "%s" can be indexed by search engines', 'helix' ), $s['name'] ) )
					->type( 'BUG' )
					->pillar( 'maintenance' )
					->confidence( 'likely' )
					->description( __( 'If search engines index a staging copy, it competes with the live site as duplicate content and can expose unfinished work.', 'helix' ) )
					->evidence(
						array(
							'name'     => $s['name'],
							'url'      => $s['url'],
							'problems' => $state['problems'],
						)
					)
					->recommendation(
						array(
							'what' => __( 'Restore the staging guard or delete the copy', 'helix' ),
							'how'  => __( 'Open Helix > Staging and choose "Repair protection" on the copy. It puts back the guard plugin and turns "Discourage search engines" on in the copy.', 'helix' ),
						)
					)
					->fingerprint_parts( array( 'staging', 'indexable', $s['name'], $s['token'] ) )
			);
		}
		if ( ! $bad ) {
			return $result->status( 'pass' )->message( __( 'Staging copies require login and ask search engines not to index them.', 'helix' ) );
		}
		return $result->status( 'fail' )->message( sprintf( /* translators: %d: count */ _n( '%d staging copy is visible to search engines.', '%d staging copies are visible to search engines.', $bad, 'helix' ), $bad ) );
	}

	/**
	 * Visibility state of a copy (guard plugin present, blog_public off in its tables).
	 *
	 * @param array $site Site.
	 * @return array { problems: string[] }
	 */
	public static function visibility( array $site ) {
		global $wpdb;
		$problems = array();
		if ( ! is_file( $site['dir'] . '/wp-content/mu-plugins/helix-staging.php' ) ) {
			$problems[] = __( 'The Helix staging guard plugin is missing, so the copy no longer requires login.', 'helix' );
		}
		$table = $site['prefix'] . 'options';
		if ( Database::exists( $table ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$public = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM ' . Database::name( $table ) . ' WHERE option_name = %s', 'blog_public' ) );
			if ( '0' !== (string) $public ) {
				$problems[] = __( '"Discourage search engines from indexing this site" is off in the copy.', 'helix' );
			}
		}
		return array( 'problems' => $problems );
	}
}
