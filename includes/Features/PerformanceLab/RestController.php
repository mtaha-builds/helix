<?php
/**
 * REST routes for the performance lab (helix/v1/performance-lab/*).
 *
 * @package Helix
 */

namespace Helix\Features\PerformanceLab;

use Helix\Core\Events;
use Helix\Helpers\Http;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Controller.
 */
class RestController extends Controller {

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
	public function __construct( Feature $feature ) {
		parent::__construct();
		$this->feature = $feature;
	}

	/**
	 * Routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$days   = array(
			'type'    => 'integer',
			'default' => 7,
			'minimum' => 1,
			'maximum' => 90,
		);
		$device = array(
			'type'    => 'string',
			'default' => '',
			'enum'    => array( '', 'mobile', 'tablet', 'desktop' ),
		);

		$this->route( '/performance-lab/overview', 'GET', array( $this, 'overview' ) );
		$this->route( '/performance-lab/profiles', 'GET', array( $this, 'list_profiles' ), $this->pagination_args() );
		$this->route(
			'/performance-lab/profiles',
			'POST',
			array( $this, 'run_profile' ),
			array(
				'target' => array(
					'type'    => 'string',
					'default' => 'home',
					'enum'    => Runner::TARGETS,
				),
				'url'    => array(
					'type'    => 'string',
					'default' => '',
				),
			)
		);
		$this->route( '/performance-lab/labs', 'GET', array( $this, 'list_labs' ), $this->pagination_args() );
		$this->route(
			'/performance-lab/labs',
			'POST',
			array( $this, 'run_lab' ),
			array(
				'url' => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
		$this->route( '/performance-lab/runs/(?P<id>\d+)', 'GET', array( $this, 'get_run' ) );
		$this->route( '/performance-lab/runs/(?P<id>\d+)', 'DELETE', array( $this, 'delete_run' ) );
		$this->route(
			'/performance-lab/vitals/summary',
			'GET',
			array( $this, 'vitals_summary' ),
			array(
				'days'   => $days,
				'device' => $device,
			)
		);
		$this->route(
			'/performance-lab/vitals/pages',
			'GET',
			array( $this, 'vitals_pages' ),
			array_merge(
				$this->pagination_args(),
				array(
					'days'    => $days,
					'device'  => $device,
					'q'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'orderby' => array(
						'type'    => 'string',
						'default' => 'samples',
						'enum'    => array( 'samples', 'path', 'lcp', 'inp', 'cls', 'fcp', 'ttfb' ),
					),
					'order'   => array(
						'type'    => 'string',
						'default' => 'desc',
						'enum'    => array( 'asc', 'desc' ),
					),
				)
			)
		);
		$this->route( '/performance-lab/vitals', 'DELETE', array( $this, 'clear_vitals' ) );
		$this->route(
			'/performance-lab/settings',
			'POST',
			array( $this, 'save_settings' ),
			array(
				'rum_enabled' => array( 'type' => 'boolean' ),
				'rum_sample'  => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
				),
			)
		);
		// Public beacon ingest: validated, size-capped and rate-limited in Rum::ingest().
		register_rest_route(
			$this->namespace,
			'/performance-lab/rum',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'ingest' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Settings + host info.
	 *
	 * @return array
	 */
	private function settings_payload() {
		$s = $this->feature->settings();
		return array(
			'rum_enabled'  => (bool) $s['rum_enabled'],
			'rum_sample'   => (int) $s['rum_sample'],
			'rum_raw_days' => (int) $s['rum_raw_days'],
		);
	}

	/**
	 * GET overview.
	 *
	 * @return \WP_REST_Response
	 */
	public function overview() {
		$profile = Repository::latest( 'profile' );
		$lab     = Repository::latest( 'lab' );
		$s       = $this->settings_payload();
		$vitals  = null;
		if ( Repository::has_raw() ) {
			$vitals = Repository::summary( 7, '', max( 1, $s['rum_raw_days'] ) );
		}
		return $this->ok(
			array(
				'settings'   => $s,
				'profile'    => $profile,
				'lab'        => $lab,
				'vitals'     => $vitals,
				'thresholds' => Repository::thresholds(),
				'host'       => array(
					'wpcom' => Http::is_wpcom(),
					'local' => Http::is_local(),
				),
				'home'       => home_url( '/' ),
			)
		);
	}

	/**
	 * Concurrency guard so two runs never overlap.
	 *
	 * @return bool
	 */
	private function lock() {
		if ( get_transient( 'helix_pl_running' ) ) {
			return false;
		}
		set_transient( 'helix_pl_running', 1, 60 );
		return true;
	}

	/**
	 * POST profiles.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run_profile( $request ) {
		if ( ! $this->lock() ) {
			return $this->error( 'busy', __( 'Another profile or lab test is running. Try again in a minute.', 'helix' ), 409 );
		}
		try {
			$run = Runner::profile( (string) $request['target'], (string) $request['url'] );
		} finally {
			delete_transient( 'helix_pl_running' );
		}
		return $this->ok( $run );
	}

	/**
	 * POST labs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run_lab( $request ) {
		if ( ! $this->lock() ) {
			return $this->error( 'busy', __( 'Another profile or lab test is running. Try again in a minute.', 'helix' ), 409 );
		}
		try {
			$run = Runner::lab( (string) $request['url'] );
		} finally {
			delete_transient( 'helix_pl_running' );
		}
		return $this->ok( $run );
	}

	/**
	 * GET profiles.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function list_profiles( $request ) {
		list( $items, $total ) = Repository::runs( 'profile', (int) $request['page'], (int) $request['per_page'] );
		return $this->list_response( $items, $total, (int) $request['page'], (int) $request['per_page'] );
	}

	/**
	 * GET labs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function list_labs( $request ) {
		list( $items, $total ) = Repository::runs( 'lab', (int) $request['page'], (int) $request['per_page'] );
		return $this->list_response( $items, $total, (int) $request['page'], (int) $request['per_page'] );
	}

	/**
	 * GET runs/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_run( $request ) {
		$run = Repository::get_run( (int) $request['id'] );
		return $run ? $this->ok( $run ) : $this->error( 'not_found', __( 'That run no longer exists.', 'helix' ), 404 );
	}

	/**
	 * DELETE runs/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_run( $request ) {
		$ok = Repository::delete_run( (int) $request['id'] );
		return $ok ? $this->ok( array( 'deleted' => true ) ) : $this->error( 'not_found', __( 'That run no longer exists.', 'helix' ), 404 );
	}

	/**
	 * GET vitals/summary.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function vitals_summary( $request ) {
		$s    = $this->settings_payload();
		$days = self::days( $request['days'] );
		$out  = Repository::summary( $days, (string) $request['device'], max( 1, $s['rum_raw_days'] ) );
		$out['trend']      = Repository::trend( max( 7, $days ), (string) $request['device'] );
		$out['days']       = $days;
		$out['settings']   = $s;
		$out['thresholds'] = Repository::thresholds();
		return $this->ok( $out );
	}

	/**
	 * GET vitals/pages.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function vitals_pages( $request ) {
		$s = $this->settings_payload();
		list( $items, $total, $estimated, $trunc ) = Repository::pages(
			array(
				'days'     => self::days( $request['days'] ),
				'device'   => (string) $request['device'],
				'search'   => sanitize_text_field( (string) $request['q'] ),
				'orderby'  => (string) $request['orderby'],
				'order'    => (string) $request['order'],
				'page'     => (int) $request['page'],
				'per_page' => (int) $request['per_page'],
				'raw_days' => max( 1, $s['rum_raw_days'] ),
			)
		);
		$response = $this->list_response( $items, $total, (int) $request['page'], (int) $request['per_page'] );
		$data     = $response->get_data();
		$data['estimated'] = $estimated;
		$data['truncated'] = $trunc;
		$response->set_data( $data );
		return $response;
	}

	/**
	 * DELETE vitals (all collected samples and rollups).
	 *
	 * @return \WP_REST_Response
	 */
	public function clear_vitals() {
		Repository::clear_rum();
		Events::emit( 'performance-lab.vitals_cleared', 'info', __( 'Real-user Web Vitals data deleted', 'helix' ), array() );
		return $this->ok( array( 'cleared' => true ) );
	}

	/**
	 * POST settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function save_settings( $request ) {
		$values = array();
		if ( null !== $request['rum_enabled'] ) {
			$values['rum_enabled'] = (bool) $request['rum_enabled'];
		}
		if ( null !== $request['rum_sample'] ) {
			$values['rum_sample'] = max( 1, min( 100, (int) $request['rum_sample'] ) );
		}
		$before = $this->settings_payload();
		$this->feature->update_settings( $values );
		$after = $this->settings_payload();
		if ( $before['rum_enabled'] !== $after['rum_enabled'] ) {
			Events::emit(
				'performance-lab.rum_toggled',
				'info',
				$after['rum_enabled'] ? __( 'Real-user Web Vitals turned on', 'helix' ) : __( 'Real-user Web Vitals turned off', 'helix' ),
				array( 'sample' => $after['rum_sample'] )
			);
		}
		$this->feature->sync_schedule();
		return $this->ok( $after );
	}

	/**
	 * POST rum (public).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function ingest( $request ) {
		return Rum::ingest( $request, $this->feature );
	}

	/**
	 * Allowed range in days (1, 7, 28 or 90; anything else becomes 7).
	 *
	 * @param mixed $days Raw.
	 * @return int
	 */
	private static function days( $days ) {
		$days = (int) $days;
		return in_array( $days, array( 1, 7, 28, 90 ), true ) ? $days : 7;
	}
}
