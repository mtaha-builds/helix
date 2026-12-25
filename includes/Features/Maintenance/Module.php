<?php
/**
 * Scan module: database clutter, table overhead and hardening opportunities.
 *
 * @package Helix
 */

namespace Helix\Features\Maintenance;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;
use Helix\Features\Maintenance\Cleanup\Categories;
use Helix\Features\Maintenance\Cleanup\Cleaner;
use Helix\Features\Maintenance\Cleanup\Tables;
use Helix\Features\Maintenance\Hardening\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only checks.
 */
class Module extends BaseModule {

	/**
	 * Items above which a category is worth reporting.
	 */
	const THRESHOLDS = array(
		'revisions'          => 500,
		'auto_drafts'        => 50,
		'trashed_posts'      => 100,
		'spam_comments'      => 100,
		'trashed_comments'   => 100,
		'orphan_postmeta'    => 200,
		'orphan_commentmeta' => 200,
		'orphan_termmeta'    => 100,
		'orphan_term_relationships' => 200,
		'orphan_usermeta'    => 100,
		'expired_transients' => 200,
		'oembed_cache'       => 500,
		'as_logs'            => 5000,
	);

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'maintenance';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Maintenance', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Database clutter, table overhead and optional hardening.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'db_cleanup'     => __( 'Database clutter', 'helix' ),
			'table_overhead' => __( 'Table overhead', 'helix' ),
			'hardening'      => __( 'Hardening rules', 'helix' ),
		);
	}

	/**
	 * Run a check.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'db_cleanup':
				return $this->check_cleanup( $check );
			case 'table_overhead':
				return $this->check_overhead( $check );
			case 'hardening':
				return $this->check_hardening( $check );
		}
		return $this->unknown_check( $check );
	}

	/**
	 * Database clutter.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_cleanup( $check ) {
		$r     = $this->result( $check );
		$over  = array();
		$items = 0;
		$bytes = 0;
		foreach ( Categories::all() as $id => $def ) {
			$p      = Cleaner::preview( $id );
			$items += (int) $p['count'];
			$bytes += (int) $p['bytes'];
			$limit  = isset( self::THRESHOLDS[ $id ] ) ? self::THRESHOLDS[ $id ] : 500;
			if ( $p['count'] >= $limit ) {
				$over[ $def['label'] ] = (int) $p['count'];
			}
		}
		if ( empty( $over ) ) {
			$r->status( 'pass' )->message(
				sprintf(
					/* translators: %s: number of rows */
					__( 'No significant clutter (%s removable items in total).', 'helix' ),
					number_format_i18n( $items )
				)
			);
			return $r;
		}
		$list = array();
		foreach ( $over as $label => $n ) {
			$list[] = $label . ': ' . number_format_i18n( $n );
		}
		$r->status( 'warn' )->message( implode( '; ', $list ) );
		$r->finding(
			$this->finding( $check, 'low', __( 'Database has removable clutter', 'helix' ) )
				->pillar( 'maintenance' )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: items, 2: size */
						__( 'About %1$s rows (estimated %2$s) can be removed safely: %3$s.', 'helix' ),
						number_format_i18n( $items ),
						size_format( $bytes ),
						implode( '; ', $list )
					)
				)
				->evidence( array( 'categories' => $over ) )
				->recommendation(
					array(
						'what' => __( 'Review and clean the listed categories.', 'helix' ),
						'how'  => __( 'Helix > Maintenance > Database cleanup. Every removed row is exported to a backup first.', 'helix' ),
					)
				)
		);
		return $r;
	}

	/**
	 * MyISAM overhead.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_overhead( $check ) {
		$r     = $this->result( $check );
		$total = 0;
		$names = array();
		foreach ( Tables::listing() as $t ) {
			if ( $t['overhead'] > 1048576 ) {
				$total  += $t['overhead'];
				$names[] = $t['name'];
			}
		}
		if ( ! $names ) {
			$r->status( 'pass' )->message( __( 'No table has more than 1 MB of reclaimable overhead.', 'helix' ) );
			return $r;
		}
		$r->status( 'warn' )->message( size_format( $total ) );
		$r->finding(
			$this->finding( $check, 'low', __( 'Tables have reclaimable overhead', 'helix' ) )
				->pillar( 'performance' )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: size, 2: table list */
						__( '%1$s can be reclaimed by optimizing: %2$s.', 'helix' ),
						size_format( $total ),
						implode( ', ', array_slice( $names, 0, 10 ) )
					)
				)
				->evidence( array( 'tables' => $names ) )
		);
		return $r;
	}

	/**
	 * Hardening opportunities (informational).
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_hardening( $check ) {
		$r     = $this->result( $check );
		$state = Hardening::status( false );
		$open  = array();
		foreach ( $state['rules'] as $rule ) {
			if ( ! $rule['enabled'] && '' === $rule['blocked'] && empty( $rule['handled'] ) && 'high' !== $rule['risk'] ) {
				$open[] = $rule['title'];
			}
		}
		if ( ! $open ) {
			$r->status( 'pass' )->message( __( 'Every suitable hardening rule is in place or handled elsewhere.', 'helix' ) );
			return $r;
		}
		$r->status( 'info' )->message( implode( ', ', $open ) );
		$r->finding(
			$this->finding( $check, 'info', __( 'Optional hardening rules are available', 'helix' ) )
				->pillar( 'security' )
				->confidence( 'informational' )
				->description(
					sprintf(
						/* translators: %s: rule list */
						__( 'These reversible protections are available and not yet switched on: %s.', 'helix' ),
						implode( ', ', $open )
					)
				)
				->evidence( array( 'rules' => $open ) )
		);
		return $r;
	}
}
