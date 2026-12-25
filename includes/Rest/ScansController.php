<?php
/**
 * Scan routes.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Diagnostics\ScanManager;

defined( 'ABSPATH' ) || exit;

/**
 * POST /scans, GET /scans/{id}, POST /scans/{id}/step, POST /scans/{id}/cancel.
 */
class ScansController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/scans',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_scan' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'modules' => array(
							'description'       => __( 'Module slugs, or "all".', 'helix' ),
							'default'           => 'all',
							'validate_callback' => array( $this, 'validate_modules' ),
						),
						'type'    => array(
							'type' => 'string',
							'enum' => ScanManager::TYPES,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_running' ),
					'permission_callback' => array( $this, 'permission' ),
				),
			)
		);
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
		);
		register_rest_route(
			$this->namespace,
			'/scans/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_scan' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => $id_arg,
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/scans/(?P<id>\d+)/step',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'step_scan' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => $id_arg,
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/scans/(?P<id>\d+)/cancel',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel_scan' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * Validate the modules argument.
	 *
	 * @param mixed $value Value.
	 * @return bool|\WP_Error
	 */
	public function validate_modules( $value ) {
		if ( 'all' === $value ) {
			return true;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $slug ) {
				if ( ! is_string( $slug ) || ! preg_match( '/^[a-z0-9_\-]{1,40}$/', $slug ) ) {
					return new \WP_Error( 'rest_invalid_param', __( 'Invalid module slug.', 'helix' ), array( 'status' => 400 ) );
				}
			}
			return true;
		}
		return new \WP_Error( 'rest_invalid_param', __( 'modules must be "all" or a list of module slugs.', 'helix' ), array( 'status' => 400 ) );
	}

	/**
	 * POST /scans.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_scan( $request ) {
		$modules = $request->get_param( 'modules' );
		$modules = 'all' === $modules ? array( 'all' ) : array_map( 'sanitize_key', (array) $modules );
		$type    = (string) $request->get_param( 'type' );
		if ( '' === $type ) {
			$type = in_array( 'all', $modules, true ) ? 'full' : 'custom';
		}
		$started = ScanManager::start( $modules, $type, 'manual' );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$response = $this->respond( ScanManager::progress( ScanManager::get_log( $started['scan_id'] ) ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * GET /scans — the running scan or null.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_running() {
		$log = ScanManager::running();
		return $this->respond( $log ? ScanManager::progress( $log ) : null );
	}

	/**
	 * GET /scans/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_scan( $request ) {
		ScanManager::fail_stale();
		$log = ScanManager::get_log( (int) $request['id'] );
		if ( ! $log ) {
			return new \WP_Error( 'helix_scan_not_found', __( 'Scan not found.', 'helix' ), array( 'status' => 404 ) );
		}
		return $this->respond( ScanManager::progress( $log ) );
	}

	/**
	 * POST /scans/{id}/step.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function step_scan( $request ) {
		return $this->respond( ScanManager::step( (int) $request['id'], 3.0 ) );
	}

	/**
	 * POST /scans/{id}/cancel.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_scan( $request ) {
		return $this->respond( ScanManager::cancel( (int) $request['id'] ) );
	}
}
