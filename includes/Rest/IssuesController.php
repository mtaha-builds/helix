<?php
/**
 * Issue routes.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Diagnostics\ModuleRegistry;
use Helix\Issues\IssueManager;
use Helix\Issues\IssueRepository;
use Helix\Issues\Numbering;
use Helix\Issues\SeverityManager;

defined( 'ABSPATH' ) || exit;

/**
 * GET /issues, GET|PATCH /issues/{id}, POST /issues/bulk.
 */
class IssuesController extends RestController {

	/**
	 * Maximum ids per bulk request.
	 */
	const BULK_MAX = 500;

	/**
	 * Maximum notes length.
	 */
	const NOTES_MAX = 5000;

	/**
	 * Maximum search length.
	 */
	const SEARCH_MAX = 200;

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/issues',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/issues/bulk',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'bulk_update' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'ids'    => array(
							'description'       => __( 'Issue ids.', 'helix' ),
							'type'              => 'array',
							'required'          => true,
							'minItems'          => 1,
							'maxItems'          => self::BULK_MAX,
							'items'             => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'validate_callback' => array( $this, 'validate_ids' ),
							'sanitize_callback' => array( $this, 'sanitize_ids' ),
						),
						'status' => $this->status_arg( true ),
						'note'   => $this->note_arg(),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/issues/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'id' => $this->id_arg(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'id'     => $this->id_arg(),
						'status' => $this->status_arg( false ),
						'note'   => $this->note_arg(),
						'notes'  => array(
							'description'       => __( 'Free-text notes stored on the issue.', 'helix' ),
							'type'              => 'string',
							'maxLength'         => self::NOTES_MAX,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => array( $this, 'sanitize_notes' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Arg: issue id.
	 *
	 * @return array
	 */
	private function id_arg() {
		return array(
			'description'       => __( 'Issue id.', 'helix' ),
			'type'              => 'integer',
			'minimum'           => 1,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'absint',
		);
	}

	/**
	 * Arg: issue status.
	 *
	 * @param bool $required Required.
	 * @return array
	 */
	private function status_arg( $required ) {
		return array(
			'description'       => __( 'New issue status.', 'helix' ),
			'type'              => 'string',
			'enum'              => SeverityManager::STATUSES,
			'required'          => (bool) $required,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_key',
		);
	}

	/**
	 * Arg: history note for a status change.
	 *
	 * @return array
	 */
	private function note_arg() {
		return array(
			'description'       => __( 'Optional note recorded in the status history.', 'helix' ),
			'type'              => 'string',
			'maxLength'         => 1000,
			'default'           => '',
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_textarea_field',
		);
	}

	/**
	 * Allowed values for each list filter.
	 *
	 * @return array param => allowed values
	 */
	private function list_filters() {
		$types = array_values( array_diff( Numbering::TYPES, array( 'SNP' ) ) );
		return array(
			'severity'   => SeverityManager::SEVERITIES,
			'status'     => array_merge( SeverityManager::STATUSES, array( 'active' ) ),
			'category'   => ModuleRegistry::category_slugs(),
			'module'     => array_values( array_unique( array_merge( ModuleRegistry::category_slugs(), ModuleRegistry::slugs() ) ) ),
			'confidence' => array_keys( SeverityManager::CONFIDENCE ),
			'type'       => $types,
			'pillar'     => \Helix\Diagnostics\Pillars::ALL,
		);
	}

	/**
	 * Collection query args.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		$args = $this->pagination_args();
		foreach ( array( 'page', 'per_page' ) as $key ) {
			$args[ $key ]['validate_callback'] = 'rest_validate_request_arg';
		}
		$labels = array(
			'severity'   => __( 'Severity filter (comma list).', 'helix' ),
			'status'     => __( 'Status filter (comma list; "active" = all open statuses).', 'helix' ),
			'category'   => __( 'Category filter (comma list).', 'helix' ),
			'module'     => __( 'Module filter (comma list).', 'helix' ),
			'confidence' => __( 'Confidence filter (comma list).', 'helix' ),
			'type'       => __( 'Issue type filter (comma list, e.g. SEC,ERR).', 'helix' ),
			'pillar'     => __( 'Pillar filter (comma list, e.g. security,seo).', 'helix' ),
		);
		foreach ( $this->list_filters() as $param => $allowed ) {
			$args[ $param ] = array(
				'description'       => $labels[ $param ],
				'type'              => array( 'string', 'array' ),
				'items'             => array(
					'type' => 'string',
					'enum' => $allowed,
				),
				'validate_callback' => array( $this, 'validate_list' ),
				'sanitize_callback' => array( $this, 'sanitize_list' ),
			);
		}
		$args['search']   = array(
			'description'       => __( 'Search by issue number or title.', 'helix' ),
			'type'              => 'string',
			'maxLength'         => self::SEARCH_MAX,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_text_field',
		);
		$args['snapshot'] = array(
			'description'       => __( 'Only issues recorded in this snapshot id.', 'helix' ),
			'type'              => 'integer',
			'minimum'           => 1,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'absint',
		);
		$args['orderby']  = array(
			'description'       => __( 'Sort column.', 'helix' ),
			'type'              => 'string',
			'enum'              => IssueRepository::ORDERBY,
			'default'           => 'severity',
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_key',
		);
		$args['order']    = array(
			'description'       => __( 'Sort direction.', 'helix' ),
			'type'              => 'string',
			'enum'              => array( 'asc', 'desc' ),
			'default'           => 'desc',
			'validate_callback' => array( $this, 'validate_order' ),
			'sanitize_callback' => array( $this, 'sanitize_order' ),
		);
		return $args;
	}

	/**
	 * Split a list filter value into trimmed items.
	 *
	 * @param mixed $value Value.
	 * @return array|null Null when the shape is invalid.
	 */
	private static function split_list( $value ) {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return null;
		}
		$out = array();
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) && ! is_int( $item ) ) {
				return null;
			}
			$item = trim( (string) $item );
			if ( '' !== $item ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * Validate a comma-list filter against its allowed values.
	 *
	 * @param mixed            $value   Value.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Param name.
	 * @return true|\WP_Error
	 */
	public function validate_list( $value, $request, $param ) {
		$filters = $this->list_filters();
		$allowed = isset( $filters[ $param ] ) ? $filters[ $param ] : array();
		$items   = self::split_list( $value );
		if ( null === $items || count( $items ) > 50 ) {
			/* translators: %s: parameter name */
			return new \WP_Error( 'rest_invalid_param', sprintf( __( '%s must be a comma-separated list.', 'helix' ), $param ), array( 'status' => 400 ) );
		}
		foreach ( $items as $item ) {
			$normal = 'type' === $param ? strtoupper( $item ) : strtolower( $item );
			if ( ! in_array( $normal, $allowed, true ) ) {
				return new \WP_Error(
					'rest_invalid_param',
					/* translators: 1: parameter name, 2: allowed values */
					sprintf( __( '%1$s contains an invalid value. Allowed: %2$s.', 'helix' ), $param, implode( ', ', $allowed ) ),
					array(
						'status' => 400,
						'params' => array( $param => __( 'Invalid value.', 'helix' ) ),
					)
				);
			}
		}
		return true;
	}

	/**
	 * Sanitise a comma-list filter (only allowed values survive).
	 *
	 * @param mixed            $value   Value.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Param name.
	 * @return string[]
	 */
	public function sanitize_list( $value, $request, $param ) {
		$filters = $this->list_filters();
		$allowed = isset( $filters[ $param ] ) ? $filters[ $param ] : array();
		$items   = self::split_list( $value );
		$out     = array();
		foreach ( (array) $items as $item ) {
			$normal = 'type' === $param ? strtoupper( $item ) : strtolower( $item );
			if ( in_array( $normal, $allowed, true ) ) {
				$out[] = $normal;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Validate order (case-insensitive).
	 *
	 * @param mixed $value Value.
	 * @return true|\WP_Error
	 */
	public function validate_order( $value ) {
		if ( is_string( $value ) && in_array( strtolower( $value ), array( 'asc', 'desc' ), true ) ) {
			return true;
		}
		return new \WP_Error( 'rest_invalid_param', __( 'order must be asc or desc.', 'helix' ), array( 'status' => 400 ) );
	}

	/**
	 * Sanitise order.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public function sanitize_order( $value ) {
		return 'asc' === strtolower( (string) $value ) ? 'asc' : 'desc';
	}

	/**
	 * Validate bulk ids.
	 *
	 * @param mixed            $value   Value.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Param.
	 * @return true|\WP_Error
	 */
	public function validate_ids( $value, $request, $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		foreach ( (array) $value as $id ) {
			if ( ! is_numeric( $id ) || (int) $id < 1 || trim( (string) $id ) !== (string) (int) $id ) {
				return new \WP_Error( 'rest_invalid_param', __( 'ids must be positive integers.', 'helix' ), array( 'status' => 400 ) );
			}
		}
		return true;
	}

	/**
	 * Sanitise bulk ids.
	 *
	 * @param mixed $value Value.
	 * @return int[]
	 */
	public function sanitize_ids( $value ) {
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) );
	}

	/**
	 * Sanitise notes.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public function sanitize_notes( $value ) {
		$value = sanitize_textarea_field( (string) $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::NOTES_MAX ) : substr( $value, 0, self::NOTES_MAX );
	}

	/**
	 * GET /issues.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$args = array(
			'page'     => (int) $request->get_param( 'page' ),
			'per_page' => (int) $request->get_param( 'per_page' ),
			'orderby'  => (string) $request->get_param( 'orderby' ),
			'order'    => (string) $request->get_param( 'order' ),
		);
		foreach ( array_keys( $this->list_filters() ) as $param ) {
			$value = $request->get_param( $param );
			if ( is_array( $value ) && $value ) {
				$args[ $param ] = $value;
			}
		}
		$search = $request->get_param( 'search' );
		if ( is_string( $search ) && '' !== trim( $search ) ) {
			$args['search'] = trim( $search );
		}
		$snapshot = (int) $request->get_param( 'snapshot' );
		if ( $snapshot > 0 ) {
			$args['snapshot'] = $snapshot;
		}

		$result = IssueRepository::query( $args );
		$items  = array();
		foreach ( $result['items'] as $row ) {
			if ( is_array( $row ) ) {
				$items[] = IssueRepository::to_api( $row );
			}
		}
		$response = $this->list_response( $items, $result['total'], $result['page'], $result['per_page'] );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * GET /issues/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$row = IssueRepository::get( (int) $request['id'] );
		if ( ! $row ) {
			return $this->not_found();
		}
		$issue              = IssueRepository::to_api( $row );
		$issue['snapshots'] = IssueRepository::snapshots_for_issue( (int) $row['id'], 100 );
		return $this->respond( $issue );
	}

	/**
	 * PATCH /issues/{id} body { status?, notes?, note? }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$id  = (int) $request['id'];
		$row = IssueRepository::get( $id );
		if ( ! $row ) {
			return $this->not_found();
		}
		$params     = $this->body_params( $request );
		$has_status = array_key_exists( 'status', $params );
		$has_notes  = array_key_exists( 'notes', $params );
		if ( ! $has_status && ! $has_notes ) {
			return new \WP_Error( 'rest_missing_callback_param', __( 'Provide a status or notes to update.', 'helix' ), array( 'status' => 400 ) );
		}

		$issue = null;
		if ( $has_notes ) {
			$issue = IssueManager::set_notes( $id, (string) $request->get_param( 'notes' ) );
			if ( is_wp_error( $issue ) ) {
				return $issue;
			}
		}
		if ( $has_status ) {
			$issue = IssueManager::set_status( $id, (string) $request->get_param( 'status' ), (string) $request->get_param( 'note' ) );
			if ( is_wp_error( $issue ) ) {
				return $issue;
			}
		}
		$issue['snapshots'] = IssueRepository::snapshots_for_issue( $id, 100 );
		return $this->respond( $issue );
	}

	/**
	 * POST /issues/bulk body { ids, status, note? } → { updated, not_found }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function bulk_update( $request ) {
		$ids    = (array) $request->get_param( 'ids' );
		$status = (string) $request->get_param( 'status' );
		$note   = (string) $request->get_param( 'note' );
		if ( empty( $ids ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'ids must contain at least one issue id.', 'helix' ), array( 'status' => 400 ) );
		}
		$updated   = 0;
		$not_found = array();
		$failed    = array();
		foreach ( $ids as $id ) {
			$result = IssueManager::set_status( (int) $id, $status, $note );
			if ( is_wp_error( $result ) ) {
				if ( 'helix_issue_not_found' === $result->get_error_code() ) {
					$not_found[] = (int) $id;
				} else {
					$failed[] = (int) $id;
				}
				continue;
			}
			++$updated;
		}
		return $this->respond(
			array(
				'updated'   => $updated,
				'not_found' => $not_found,
				'failed'    => $failed,
			)
		);
	}

	/**
	 * Body params actually sent (JSON or form), excluding URL params.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private function body_params( $request ) {
		$json = $request->get_json_params();
		$body = $request->get_body_params();
		$out  = array_merge( is_array( $body ) ? $body : array(), is_array( $json ) ? $json : array() );
		// Query-string params are accepted too (e.g. method override clients).
		$query = $request->get_query_params();
		foreach ( array( 'status', 'notes' ) as $key ) {
			if ( ! array_key_exists( $key, $out ) && is_array( $query ) && array_key_exists( $key, $query ) ) {
				$out[ $key ] = $query[ $key ];
			}
		}
		return $out;
	}

	/**
	 * 404 error.
	 *
	 * @return \WP_Error
	 */
	private function not_found() {
		return new \WP_Error( 'helix_issue_not_found', __( 'Issue not found.', 'helix' ), array( 'status' => 404 ) );
	}
}
