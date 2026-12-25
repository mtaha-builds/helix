<?php
/**
 * REST routes for database cleanup and hardening (helix/v1/maintenance/*).
 *
 * @package Helix
 */

namespace Helix\Features\Maintenance;

use Helix\Features\Maintenance\Cleanup\Backups;
use Helix\Features\Maintenance\Cleanup\Categories;
use Helix\Features\Maintenance\Cleanup\Cleaner;
use Helix\Features\Maintenance\Cleanup\Tables;
use Helix\Features\Maintenance\Hardening\Hardening;
use Helix\Features\Maintenance\Hardening\LoginGuard;
use Helix\Rest\Controller as BaseController;

defined( 'ABSPATH' ) || exit;

/**
 * Every route uses the helix_manage permission (inherited default).
 */
class Controller extends BaseController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$cat  = '(?P<category>[a-z_]{3,40})';
		$bool = array(
			'type'    => 'boolean',
			'default' => false,
		);
		$this->route( '/maintenance/summary', 'GET', array( $this, 'summary' ) );
		$this->route( '/maintenance/cleanup', 'GET', array( $this, 'cleanup_index' ) );
		$this->route( '/maintenance/cleanup/' . $cat, 'GET', array( $this, 'cleanup_preview' ), array( 'refresh' => $bool ) );
		$this->route(
			'/maintenance/cleanup/' . $cat . '/run',
			'POST',
			array( $this, 'cleanup_run' ),
			array(
				'confirm' => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
		$this->route( '/maintenance/runs', 'GET', array( $this, 'runs' ) );
		$this->route( '/maintenance/backups', 'GET', array( $this, 'backups' ) );
		$this->route( '/maintenance/backups/(?P<backup>[a-z0-9]{12})', 'DELETE', array( $this, 'backup_delete' ) );
		$this->route(
			'/maintenance/tables',
			'GET',
			array( $this, 'tables' ),
			array(
				'page'     => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'default' => 50,
					'minimum' => 1,
					'maximum' => 200,
				),
				'orderby'  => array(
					'type'    => 'string',
					'enum'    => array( 'name', 'size', 'rows', 'overhead', 'engine' ),
					'default' => 'size',
				),
				'order'    => array(
					'type'    => 'string',
					'enum'    => array( 'asc', 'desc' ),
					'default' => 'desc',
				),
				'search'   => array(
					'type'    => 'string',
					'default' => '',
				),
			)
		);
		$this->route(
			'/maintenance/tables/optimize',
			'POST',
			array( $this, 'table_optimize' ),
			array(
				'table' => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
		$this->route( '/maintenance/hardening', 'GET', array( $this, 'hardening' ), array( 'probe' => $bool ) );
		$this->route( '/maintenance/hardening/revert', 'POST', array( $this, 'hardening_revert' ) );
		$this->route(
			'/maintenance/hardening/login-settings',
			'POST',
			array( $this, 'login_settings' ),
			array(
				'attempts' => array(
					'type'    => 'integer',
					'minimum' => 3,
					'maximum' => 20,
				),
				'window'   => array(
					'type'    => 'integer',
					'minimum' => 5,
					'maximum' => 120,
				),
				'lockout'  => array(
					'type'    => 'integer',
					'minimum' => 5,
					'maximum' => 1440,
				),
			)
		);
		$this->route(
			'/maintenance/hardening/(?P<rule>[a-z_]{3,30})',
			'POST',
			array( $this, 'hardening_set' ),
			array(
				'enabled' => array(
					'type'     => 'boolean',
					'required' => true,
				),
			)
		);
		$this->route(
			'/maintenance/lockouts',
			'GET',
			array( $this, 'lockouts' ),
			array(
				'page'     => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'default' => 20,
					'minimum' => 1,
					'maximum' => 100,
				),
			)
		);
		$this->route(
			'/maintenance/lockouts/unlock',
			'POST',
			array( $this, 'unlock' ),
			array(
				'id' => array(
					'type'    => 'integer',
					'default' => 0,
					'minimum' => 0,
				),
			)
		);
	}

	/**
	 * Dashboard summary (uses cached previews; computes missing ones).
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		$items = 0;
		$bytes = 0;
		$top   = array();
		foreach ( Categories::all() as $id => $def ) {
			$p      = Cleaner::preview( $id );
			$items += (int) $p['count'];
			$bytes += (int) $p['bytes'];
			if ( $p['count'] > 0 ) {
				$top[] = array(
					'id'    => $id,
					'label' => $def['label'],
					'count' => (int) $p['count'],
					'bytes' => (int) $p['bytes'],
				);
			}
		}
		usort(
			$top,
			static function ( $a, $b ) {
				return $b['bytes'] - $a['bytes'];
			}
		);
		$overhead = 0;
		foreach ( Tables::listing() as $t ) {
			$overhead += (int) $t['overhead'];
		}
		$h    = Hardening::status( false );
		$last = Cleaner::last_finished();
		return $this->ok(
			array(
				'cleanable_items' => $items,
				'cleanable_bytes' => $bytes,
				'top'             => array_slice( $top, 0, 3 ),
				'overhead_bytes'  => $overhead,
				'hardening_on'    => (int) $h['on_count'],
				'hardening_total' => count( $h['rules'] ),
				'hardening_available' => count(
					array_filter(
						$h['rules'],
						static function ( $r ) {
							return ! $r['enabled'] && '' === $r['blocked'] && empty( $r['handled'] );
						}
					)
				),
				'last_cleanup'    => $last ? gmdate( 'c', $last ) : null,
				'backups'         => count( Backups::index() ),
				'wpcom'           => Hardening::is_wpcom(),
			)
		);
	}

	/**
	 * Category definitions + runs + backups.
	 *
	 * @return \WP_REST_Response
	 */
	public function cleanup_index() {
		$cats = array();
		foreach ( Categories::all() as $id => $def ) {
			$cats[] = $def;
		}
		return $this->ok(
			array(
				'categories'     => $cats,
				'runs'           => Cleaner::listing(),
				'backups'        => Backups::listing(),
				'keep_revisions' => Categories::keep_revisions(),
				'keep_backups'   => Backups::KEEP,
				'batch'          => Cleaner::BATCH,
				'object_cache'   => wp_using_ext_object_cache(),
				'gzip'           => function_exists( 'gzopen' ),
				'wpcom'          => Hardening::is_wpcom(),
			)
		);
	}

	/**
	 * Preview one category.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cleanup_preview( $request ) {
		$id = (string) $request['category'];
		if ( ! Categories::exists( $id ) ) {
			return $this->error( 'helix_cleanup_category', __( 'Unknown cleanup category.', 'helix' ), 404 );
		}
		return $this->ok( array_merge( array( 'id' => $id ), Cleaner::preview( $id, (bool) $request['refresh'] ) ) );
	}

	/**
	 * Start a cleanup (explicit confirmation: confirm must equal the category id).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cleanup_run( $request ) {
		$id = (string) $request['category'];
		if ( ! Categories::exists( $id ) ) {
			return $this->error( 'helix_cleanup_category', __( 'Unknown cleanup category.', 'helix' ), 404 );
		}
		if ( ! hash_equals( $id, (string) $request['confirm'] ) ) {
			return $this->error( 'helix_cleanup_confirm', __( 'Confirm the cleanup before running it.', 'helix' ), 400 );
		}
		$res = Cleaner::start( $id );
		return is_wp_error( $res ) ? $res : $this->ok( $res );
	}

	/**
	 * Runs.
	 *
	 * @return \WP_REST_Response
	 */
	public function runs() {
		return $this->ok( array( 'items' => Cleaner::listing() ) );
	}

	/**
	 * Backups.
	 *
	 * @return \WP_REST_Response
	 */
	public function backups() {
		return $this->ok(
			array(
				'items' => Backups::listing(),
				'keep'  => Backups::KEEP,
			)
		);
	}

	/**
	 * Delete a backup.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function backup_delete( $request ) {
		if ( ! Backups::delete( (string) $request['backup'] ) ) {
			return $this->error( 'helix_backup_missing', __( 'Backup not found.', 'helix' ), 404 );
		}
		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * Tables (paged, sorted, searchable).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function tables( $request ) {
		$all    = Tables::listing();
		$search = strtolower( sanitize_text_field( (string) $request['search'] ) );
		if ( '' !== $search ) {
			$all = array_values(
				array_filter(
					$all,
					static function ( $t ) use ( $search ) {
						return false !== strpos( strtolower( $t['name'] ), $search );
					}
				)
			);
		}
		$orderby = (string) $request['orderby'];
		$desc    = 'desc' === (string) $request['order'];
		usort(
			$all,
			static function ( $a, $b ) use ( $orderby, $desc ) {
				$x = $a[ $orderby ];
				$y = $b[ $orderby ];
				$c = is_string( $x ) ? strcmp( $x, $y ) : ( $x <=> $y );
				return $desc ? -$c : $c;
			}
		);
		$totals = array(
			'size'     => 0,
			'overhead' => 0,
			'rows'     => 0,
		);
		foreach ( $all as $t ) {
			$totals['size']     += $t['size'];
			$totals['overhead'] += $t['overhead'];
			$totals['rows']     += $t['rows'];
		}
		$per   = (int) $request['per_page'];
		$page  = (int) $request['page'];
		$total = count( $all );
		return $this->ok(
			array(
				'items'    => array_slice( $all, ( $page - 1 ) * $per, $per ),
				'total'    => $total,
				'page'     => $page,
				'per_page' => $per,
				'pages'    => (int) max( 1, ceil( $total / $per ) ),
				'totals'   => $totals,
			)
		);
	}

	/**
	 * OPTIMIZE / ANALYZE one table.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function table_optimize( $request ) {
		$res = Tables::maintain( (string) $request['table'] );
		return is_wp_error( $res ) ? $res : $this->ok( $res );
	}

	/**
	 * Hardening status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function hardening( $request ) {
		return $this->ok( Hardening::status( (bool) $request['probe'] ) );
	}

	/**
	 * Switch one rule.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function hardening_set( $request ) {
		$res = Hardening::set( (string) $request['rule'], (bool) $request['enabled'] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $this->ok( Hardening::status( false ) );
	}

	/**
	 * Switch all rules off.
	 *
	 * @return \WP_REST_Response
	 */
	public function hardening_revert() {
		$n = Hardening::revert_all();
		return $this->ok( array_merge( Hardening::status( false ), array( 'reverted' => $n ) ) );
	}

	/**
	 * Login limiter settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function login_settings( $request ) {
		return $this->ok( array( 'login' => Hardening::save_login_settings( $request->get_params() ) ) );
	}

	/**
	 * Lockouts.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function lockouts( $request ) {
		return $this->ok( LoginGuard::listing( (int) $request['page'], (int) $request['per_page'] ) );
	}

	/**
	 * Unlock.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function unlock( $request ) {
		return $this->ok( array( 'unlocked' => LoginGuard::unlock( (int) $request['id'] ) ) );
	}
}
