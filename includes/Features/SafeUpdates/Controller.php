<?php
/**
 * REST routes: helix/v1/safe-updates/* (all helix_manage).
 *
 * @package Helix
 */

namespace Helix\Features\SafeUpdates;

use Helix\Rest\Controller as BaseController;

defined( 'ABSPATH' ) || exit;

/**
 * Activity, timeline, updates, runs.
 */
class Controller extends BaseController {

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
		parent::__construct();
		$this->feature = $feature;
	}

	/**
	 * Routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$filters = array(
			'category' => array(
				'type' => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'severity' => array(
				'type' => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'user'     => array(
				'type' => 'integer',
				'minimum' => 0,
			),
			'q'        => array(
				'type' => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'since'    => array(
				'type' => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'until'    => array(
				'type' => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
		$paging  = array(
			'page'     => array(
				'type' => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			'per_page' => array(
				'type' => 'integer',
				'default' => 50,
				'minimum' => 1,
				'maximum' => 200,
			),
			'order'    => array(
				'type' => 'string',
				'enum' => array( 'asc', 'desc' ),
				'default' => 'desc',
			),
		);
		$this->route( '/safe-updates/summary', 'GET', array( $this, 'summary' ) );
		$this->route( '/safe-updates/activity', 'GET', array( $this, 'activity' ), array_merge( $filters, $paging ) );
		$this->route( '/safe-updates/activity/facets', 'GET', array( $this, 'facets' ) );
		$this->route( '/safe-updates/activity/export', 'GET', array( $this, 'export' ), $filters );
		$this->route(
			'/safe-updates/timeline',
			'GET',
			array( $this, 'timeline' ),
			array(
				'before'   => array(
					'type' => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'per_page' => array(
					'type' => 'integer',
					'default' => 40,
					'minimum' => 5,
					'maximum' => 100,
				),
				'sources'  => array(
					'type' => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'days'     => array(
					'type' => 'integer',
					'default' => 90,
					'minimum' => 1,
					'maximum' => 365,
				),
			)
		);
		$this->route(
			'/safe-updates/timeline/before',
			'GET',
			array( $this, 'before' ),
			array(
				'source' => array(
					'type' => 'string',
					'required' => true,
					'enum' => array( 'activity', 'event', 'error' ),
				),
				'id'     => array(
					'type' => 'integer',
					'required' => true,
					'minimum' => 1,
				),
			)
		);
		$this->route( '/safe-updates/updates', 'GET', array( $this, 'updates' ) );
		$this->route( '/safe-updates/updates/refresh', 'POST', array( $this, 'refresh' ) );
		$this->route(
			'/safe-updates/runs',
			'GET',
			array( $this, 'runs' ),
			array(
				'page'     => array(
					'type' => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
				'per_page' => array(
					'type' => 'integer',
					'default' => 20,
					'minimum' => 1,
					'maximum' => 100,
				),
			)
		);
		$this->route(
			'/safe-updates/runs',
			'POST',
			array( $this, 'start' ),
			array(
				'kind'    => array(
					'type' => 'string',
					'required' => true,
					'enum' => array( 'plugin', 'theme' ),
				),
				'target'  => array(
					'type' => 'string',
					'required' => true,
					'sanitize_callback' => array( __CLASS__, 'clean_target' ),
				),
				'confirm' => array(
					'type' => 'boolean',
					'required' => true,
				),
			)
		);
		$this->route( '/safe-updates/runs/(?P<id>\d+)', 'GET', array( $this, 'run' ) );
		$this->route( '/safe-updates/runs/(?P<id>\d+)/step', 'POST', array( $this, 'step' ) );
		$this->route(
			'/safe-updates/runs/(?P<id>\d+)/rollback',
			'POST',
			array( $this, 'rollback' ),
			array(
				'confirm' => array(
					'type' => 'boolean',
					'required' => true,
				),
			)
		);
	}

	/**
	 * Clean a plugin file / theme slug (no traversal).
	 *
	 * @param string $v Value.
	 * @return string
	 */
	public static function clean_target( $v ) {
		$v = str_replace( '\\', '/', (string) $v );
		$v = preg_replace( '#[^A-Za-z0-9_./\-]#', '', $v );
		return false !== strpos( $v, '..' ) ? '' : trim( $v, '/' );
	}

	/**
	 * Paged list response.
	 *
	 * @param array $items Items.
	 * @param int   $total Total.
	 * @param int   $page  Page.
	 * @param int   $per   Per page.
	 * @param array $extra Extra keys.
	 * @return \WP_REST_Response
	 */
	private function paged( array $items, $total, $page, $per, array $extra = array() ) {
		$res = $this->ok(
			array_merge(
				array(
					'items'    => $items,
					'total'    => (int) $total,
					'page'     => (int) $page,
					'per_page' => (int) $per,
					'pages'    => (int) max( 1, ceil( $total / max( 1, $per ) ) ),
				),
				$extra
			)
		);
		if ( $res instanceof \WP_REST_Response ) {
			$res->header( 'X-WP-Total', (string) (int) $total );
		}
		return $res;
	}

	/**
	 * Dashboard summary.
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		$recent  = ActivityLog::query( array( 'per_page' => 6 ) );
		$updates = Updates::available( false );
		$vulns   = 0;
		foreach ( $updates['items'] as $i ) {
			if ( ! empty( $i['vulns'] ) ) {
				++$vulns;
			}
		}
		$week = ActivityLog::query(
			array(
				'per_page' => 1,
				'since'    => gmdate( 'c', time() - WEEK_IN_SECONDS ),
			)
		);
		return $this->ok(
			array(
				'recent'          => $recent['items'],
				'total'           => $recent['total'],
				'changes_7d'      => $week['total'],
				'pending_updates' => count( $updates['items'] ),
				'vulnerable'      => $vulns,
				'active_run'      => Runner::active_run(),
			)
		);
	}

	/**
	 * Activity list.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function activity( $req ) {
		$args = $req->get_params();
		$res  = ActivityLog::query( $args );
		return $this->paged( $res['items'], $res['total'], (int) $req['page'], (int) $req['per_page'] );
	}

	/**
	 * Facets.
	 *
	 * @return \WP_REST_Response
	 */
	public function facets() {
		return $this->ok(
			array_merge(
				ActivityLog::facets(),
				array( 'retention_days' => (int) $this->feature->setting( 'retention_days', 90 ) )
			)
		);
	}

	/**
	 * CSV export (max 10,000 rows) as JSON { filename, csv, rows }.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function export( $req ) {
		$csv = ActivityLog::csv( $req->get_params() );
		return $this->ok(
			array(
				'filename' => 'helix-activity-' . gmdate( 'Y-m-d' ) . '.csv',
				'csv'      => $csv,
				'rows'     => max( 0, substr_count( $csv, "\n" ) - 1 ),
			)
		);
	}

	/**
	 * Timeline page.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function timeline( $req ) {
		$res = Timeline::page( $req->get_params() );
		foreach ( $res['items'] as &$it ) {
			unset( $it['ts'] );
		}
		unset( $it );
		return $this->ok( $res );
	}

	/**
	 * "What changed before this?".
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function before( $req ) {
		$anchor = Timeline::find( (string) $req['source'], (int) $req['id'] );
		if ( ! $anchor ) {
			return $this->error( 'helix_not_found', __( 'Timeline entry not found.', 'helix' ), 404 );
		}
		$res = Timeline::before( $anchor );
		unset( $res['anchor']['ts'] );
		foreach ( $res['items'] as &$it ) {
			unset( $it['change']['ts'] );
		}
		unset( $it );
		return $this->ok( $res );
	}

	/**
	 * Updates.
	 *
	 * @return \WP_REST_Response
	 */
	public function updates() {
		$res               = Updates::available();
		$res['active_run'] = Runner::active_run();
		return $this->ok( $res );
	}

	/**
	 * Ask WordPress.org for fresh update data (external; only with external checks on).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh() {
		if ( ! \Helix\Core\Settings::get( 'external_checks' ) ) {
			return $this->error( 'helix_external_disabled', __( 'External checks are off in Helix settings, so Helix does not contact WordPress.org. WordPress still checks for updates on its own about twice a day.', 'helix' ), 409 );
		}
		Updates::includes();
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
			wp_update_themes();
		}
		return $this->updates();
	}

	/**
	 * Runs list.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function runs( $req ) {
		$res = Runner::recent( (int) $req['page'], (int) $req['per_page'] );
		return $this->paged( $res['items'], $res['total'], (int) $req['page'], (int) $req['per_page'] );
	}

	/**
	 * Start.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start( $req ) {
		if ( true !== $req['confirm'] ) {
			return $this->error( 'helix_confirm', __( 'Please confirm the update.', 'helix' ), 400 );
		}
		if ( '' === (string) $req['target'] ) {
			return $this->error( 'helix_target', __( 'Unknown component.', 'helix' ), 400 );
		}
		return $this->ok( Runner::start( (string) $req['kind'], (string) $req['target'] ) );
	}

	/**
	 * One run.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run( $req ) {
		$run = Runner::get( (int) $req['id'] );
		return $run ? $this->ok( $run ) : $this->error( 'helix_run_missing', __( 'Update run not found.', 'helix' ), 404 );
	}

	/**
	 * Step.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function step( $req ) {
		return $this->ok( Runner::step( (int) $req['id'] ) );
	}

	/**
	 * Rollback.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rollback( $req ) {
		if ( true !== $req['confirm'] ) {
			return $this->error( 'helix_confirm', __( 'Please confirm the rollback.', 'helix' ), 400 );
		}
		return $this->ok( Runner::rollback( (int) $req['id'] ) );
	}
}
