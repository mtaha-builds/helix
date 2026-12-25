<?php
/**
 * Report and share-link routes.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Reports\ReportManager;
use Helix\Security\ShareTokens;

defined( 'ABSPATH' ) || exit;

/**
 * POST /reports, GET|POST /reports/shares, DELETE /reports/shares/{id}.
 */
class ReportsController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$snapshot_arg = array(
			'type'              => 'integer',
			'required'          => true,
			'minimum'           => 1,
			'sanitize_callback' => 'absint',
		);
		$format_arg   = array(
			'type'     => 'string',
			'required' => true,
			'enum'     => ReportManager::formats(),
		);

		register_rest_route(
			$this->namespace,
			'/reports',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_report' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'snapshot_id' => $snapshot_arg,
						'format'      => $format_arg,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/reports/shares',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_shares' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array_merge(
						$this->pagination_args(),
						array(
							'snapshot' => array(
								'type'              => 'integer',
								'minimum'           => 0,
								'sanitize_callback' => 'absint',
							),
						)
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_share' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'snapshot_id' => $snapshot_arg,
						'format'      => $format_arg,
						'hours'       => array(
							'type'              => 'integer',
							'minimum'           => 1,
							'maximum'           => ShareTokens::MAX_HOURS,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/reports/shares/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'revoke_share' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);
	}

	/**
	 * POST /reports → { url }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_report( $request ) {
		$id     = (int) $request['snapshot_id'];
		$format = (string) $request['format'];
		$row    = ReportManager::exportable( $id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		return $this->respond(
			array(
				'url'         => ReportManager::download_url( $id, $format ),
				'filename'    => ReportManager::filename( $row, $format ),
				'format'      => $format,
				'snapshot_id' => $id,
				'number'      => $row['number'],
			)
		);
	}

	/**
	 * GET /reports/shares.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function list_shares( $request ) {
		$result                = ShareTokens::query(
			array(
				'snapshot' => (int) $request['snapshot'],
				'page'     => (int) $request['page'],
				'per_page' => (int) $request['per_page'],
			)
		);
		$response              = $this->list_response( $result['items'], $result['total'], $result['page'], $result['per_page'] );
		$data                  = $response->get_data();
		$data['enabled']       = ShareTokens::enabled();
		$data['default_hours'] = (int) \Helix\Core\Settings::get( 'share_link_hours' );
		$response->set_data( $data );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * POST /reports/shares → { id, url, expires_at }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_share( $request ) {
		$hours = $request->has_param( 'hours' ) ? (int) $request['hours'] : null;
		return $this->respond( ShareTokens::create( (int) $request['snapshot_id'], (string) $request['format'], $hours ) );
	}

	/**
	 * DELETE /reports/shares/{id} (revoke).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function revoke_share( $request ) {
		$share = ShareTokens::revoke( (int) $request['id'] );
		if ( is_wp_error( $share ) ) {
			return $share;
		}
		return $this->respond(
			array(
				'revoked' => true,
				'share'   => $share,
			)
		);
	}
}
