<?php
/**
 * Snapshot routes.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Diagnostics\ScanManager;
use Helix\Snapshots\SnapshotComparison;
use Helix\Snapshots\SnapshotRepository;

defined( 'ABSPATH' ) || exit;

/**
 * GET /snapshots, GET /snapshots/compare, GET|DELETE /snapshots/{id}.
 */
class SnapshotsController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/snapshots',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_snapshots' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array_merge(
						$this->pagination_args(),
						array(
							'type'   => array(
								'type' => 'string',
								'enum' => array_merge( array( '' ), ScanManager::TYPES ),
							),
							'status' => array(
								'type' => 'string',
								'enum' => array_merge( array( '' ), SnapshotRepository::STATUSES ),
							),
						)
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/snapshots/compare',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'compare' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'a' => array(
							'type'              => 'integer',
							'required'          => true,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
						'b' => array(
							'type'              => 'integer',
							'required'          => true,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/snapshots/(?P<id>\d+)',
			array(
				'args' => array(
					'id' => array(
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_snapshot' ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_snapshot' ),
					'permission_callback' => array( $this, 'permission' ),
				),
			)
		);
	}

	/**
	 * GET /snapshots.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function list_snapshots( $request ) {
		$result   = SnapshotRepository::query(
			array(
				'page'     => (int) $request['page'],
				'per_page' => (int) $request['per_page'],
				'type'     => (string) $request['type'],
				'status'   => (string) $request['status'],
			)
		);
		$response = $this->list_response( $result['items'], $result['total'], $result['page'], $result['per_page'] );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * GET /snapshots/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_snapshot( $request ) {
		$detail = SnapshotRepository::detail( (int) $request['id'] );
		if ( ! $detail ) {
			return new \WP_Error( 'helix_snapshot_not_found', __( 'Snapshot not found.', 'helix' ), array( 'status' => 404 ) );
		}
		return $this->respond( $detail );
	}

	/**
	 * DELETE /snapshots/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_snapshot( $request ) {
		$id     = (int) $request['id'];
		$result = SnapshotRepository::delete( $id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->respond(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * GET /snapshots/compare?a=&b=.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function compare( $request ) {
		return $this->respond( SnapshotComparison::compare( (int) $request['a'], (int) $request['b'] ) );
	}
}
