<?php
/**
 * Base REST controller.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Shared namespace, permission callback and helpers.
 */
abstract class RestController extends \WP_REST_Controller {

	/**
	 * REST namespace.
	 */
	const NS = 'helix/v1';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->namespace = self::NS;
	}

	/**
	 * Permission callback for every route.
	 *
	 * Cookie-authenticated requests need the wp_rest nonce (enforced by core); without it the
	 * user is treated as logged out and this check fails.
	 *
	 * @return true|\WP_Error
	 */
	public function permission() {
		if ( Capabilities::can() ) {
			return true;
		}
		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to use Helix.', 'helix' ),
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}

	/**
	 * Pagination args schema.
	 *
	 * @return array
	 */
	protected function pagination_args() {
		return array(
			'page'     => array(
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
			'per_page' => array(
				'type'              => 'integer',
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
			),
		);
	}

	/**
	 * List response { items, total, page, per_page, pages }.
	 *
	 * @param array $items    Items.
	 * @param int   $total    Total.
	 * @param int   $page     Page.
	 * @param int   $per_page Per page.
	 * @return \WP_REST_Response
	 */
	protected function list_response( array $items, $total, $page, $per_page ) {
		$per_page = max( 1, (int) $per_page );
		$response = rest_ensure_response(
			array(
				'items'    => array_values( $items ),
				'total'    => (int) $total,
				'page'     => (int) $page,
				'per_page' => $per_page,
				'pages'    => (int) ceil( (int) $total / $per_page ),
			)
		);
		$response->header( 'X-WP-Total', (string) (int) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( (int) $total / $per_page ) );
		return $response;
	}

	/**
	 * Response that is never cached.
	 *
	 * @param mixed $data Data.
	 * @return \WP_REST_Response|\WP_Error
	 */
	protected function respond( $data ) {
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$response = rest_ensure_response( $data );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
