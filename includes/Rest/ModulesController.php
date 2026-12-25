<?php
/**
 * GET /modules.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Diagnostics\ModuleRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Lists available modules and their checks.
 */
class ModulesController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/modules',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_modules' ),
					'permission_callback' => array( $this, 'permission' ),
				),
			)
		);
	}

	/**
	 * Callback.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_modules() {
		return $this->respond( ModuleRegistry::describe() );
	}
}
