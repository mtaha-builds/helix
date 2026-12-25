<?php
/**
 * Base REST controller for features (extension contract).
 *
 * @package Helix
 */

namespace Helix\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Extend in a feature, then in Feature::register():
 *   add_action( 'rest_api_init', array( new MyController(), 'register_routes' ) );
 * Routes live under helix/v1; every route defaults to the helix_manage permission.
 */
abstract class Controller extends RestController {

	/**
	 * Register routes (override).
	 *
	 * @return void
	 */
	public function register_routes() {}

	/**
	 * Register one route under helix/v1 with the helix_manage permission by default.
	 *
	 * @param string        $path       Route, e.g. '/seo/pages'.
	 * @param string        $methods    'GET', 'POST', 'DELETE' or WP_REST_Server constants.
	 * @param callable      $callback   Callback( WP_REST_Request ).
	 * @param array         $args       Arg schema.
	 * @param callable|null $permission Permission callback (default: helix_manage).
	 * @return void
	 */
	protected function route( $path, $methods, $callback, array $args = array(), $permission = null ) {
		register_rest_route(
			$this->namespace,
			'/' . ltrim( (string) $path, '/' ),
			array(
				'methods'             => $methods,
				'callback'            => $callback,
				'permission_callback' => $permission ? $permission : array( $this, 'permission' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Uniform no-store response (WP_Error passes through).
	 *
	 * @param mixed $data Data.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function ok( $data ) {
		return $this->respond( $data );
	}

	/**
	 * Uniform error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return \WP_Error
	 */
	public function error( $code, $message, $status = 400 ) {
		return new \WP_Error( (string) $code, (string) $message, array( 'status' => (int) $status ) );
	}
}
