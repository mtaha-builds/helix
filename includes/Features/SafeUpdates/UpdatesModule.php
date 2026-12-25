<?php
/**
 * Scan module: pending updates that fix known vulnerabilities or carry extra risk.
 *
 * @package Helix
 */

namespace Helix\Features\SafeUpdates;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;

defined( 'ABSPATH' ) || exit;

/**
 * Reads WordPress's stored update data only (no network).
 */
class UpdatesModule extends Module {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'safe-updates';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Pending updates', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Plugin and theme updates waiting, with an estimated risk.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'vulnerable_update' => __( 'Updates that fix a known vulnerability', 'helix' ),
			'risky_update'      => __( 'Higher-risk pending updates', 'helix' ),
			'pending_updates'   => __( 'Pending updates', 'helix' ),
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
		if ( ! isset( $this->checks()[ $check ] ) ) {
			return $this->unknown_check( $check );
		}
		$result = $this->result( $check );
		$items  = Updates::available( false )['items'];
		if ( 'vulnerable_update' === $check ) {
			foreach ( $items as $i ) {
				if ( empty( $i['vulns'] ) ) {
					continue;
				}
				$result->finding(
					$this->finding( $check, 'high', sprintf( /* translators: %s: name */ __( 'Update available for vulnerable %s', 'helix' ), $i['name'] ) )
						->pillar( 'security' )
						->confidence( 'likely' )
						/* translators: 1: from, 2: to */
						->description( sprintf( __( 'Installed %1$s is listed as vulnerable; %2$s is available.', 'helix' ), $i['from'], $i['to'] ) )
						->fingerprint_parts( array( $i['kind'], $i['target'] ) )
				);
			}
			return $result;
		}
		if ( 'risky_update' === $check ) {
			foreach ( $items as $i ) {
				if ( ! in_array( $i['risk']['level'], array( 'high', 'blocked' ), true ) ) {
					continue;
				}
				$reasons = array();
				foreach ( $i['risk']['reasons'] as $r ) {
					if ( in_array( $r['tone'], array( 'warning', 'danger' ), true ) ) {
						$reasons[] = $r['text'];
					}
				}
				$result->finding(
					$this->finding( $check, 'low', sprintf( /* translators: %s: name */ __( 'Pending update for %s needs care', 'helix' ), $i['name'] ) )
						->pillar( 'maintenance' )
						->confidence( 'possible' )
						->description( implode( ' ', $reasons ) )
						->fingerprint_parts( array( $i['kind'], $i['target'] ) )
				);
			}
			return $result;
		}
		$count = count( $items );
		if ( $count > 0 ) {
			$result->finding(
				$this->finding( $check, $count >= 5 ? 'medium' : 'low', sprintf( /* translators: %d: count */ _n( '%d plugin or theme update is waiting', '%d plugin or theme updates are waiting', $count, 'helix' ), $count ) )
					->pillar( 'maintenance' )
					->confidence( 'confirmed' )
					->description( implode( ', ', array_slice( wp_list_pluck( $items, 'name' ), 0, 10 ) ) )
			);
		}
		return $result;
	}
}
