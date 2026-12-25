<?php
/**
 * REST: runtime error events and JavaScript error intake.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Core\Schema;
use Helix\Core\Settings;
use Helix\Errors\JsErrorCollector;
use Helix\Helpers\Json;

defined( 'ABSPATH' ) || exit;

/**
 * GET /errors/events, POST /errors/js.
 */
class ErrorsController extends RestController {

	/**
	 * Event types listed by default.
	 *
	 * @var string[]
	 */
	const DEFAULT_TYPES = array( 'php_error', 'js_error' );

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/errors/events',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_events' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array_merge(
						$this->pagination_args(),
						array(
							'type'     => array(
								'type'              => 'string',
								'default'           => '',
								'sanitize_callback' => 'sanitize_key',
							),
							'severity' => array(
								'type'              => 'string',
								'default'           => '',
								'enum'              => array( '', 'critical', 'high', 'medium', 'low', 'info' ),
								'sanitize_callback' => 'sanitize_key',
							),
							'search'   => array(
								'type'              => 'string',
								'default'           => '',
								'sanitize_callback' => 'sanitize_text_field',
							),
							'orderby'  => array(
								'type'    => 'string',
								'default' => 'last_at',
								'enum'    => array( 'last_at', 'first_at', 'count', 'severity' ),
							),
							'order'    => array(
								'type'    => 'string',
								'default' => 'desc',
								'enum'    => array( 'asc', 'desc' ),
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/errors/js',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'post_js' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'message' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => array( $this, 'sanitize_message' ),
						),
						'source'  => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_url_field' ),
						),
						'line'    => array(
							'type'              => 'integer',
							'default'           => 0,
							'minimum'           => 0,
							'sanitize_callback' => 'absint',
						),
						'column'  => array(
							'type'              => 'integer',
							'default'           => 0,
							'minimum'           => 0,
							'sanitize_callback' => 'absint',
						),
						'stack'   => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_stack' ),
						),
						'url'     => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_url_field' ),
						),
						'kind'    => array(
							'type'    => 'string',
							'default' => 'error',
							'enum'    => array( 'error', 'unhandledrejection' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Sanitise a message (single line-ish, max 1000 chars).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public function sanitize_message( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		return substr( sanitize_textarea_field( $value ), 0, 1000 );
	}

	/**
	 * Sanitise a URL-ish field (max 500 chars, no control characters).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public function sanitize_url_field( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		return substr( sanitize_text_field( $value ), 0, 500 );
	}

	/**
	 * Sanitise a stack trace (multi-line, max 4000 chars).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public function sanitize_stack( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		return substr( sanitize_textarea_field( $value ), 0, 4000 );
	}

	/**
	 * GET /errors/events.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_events( $request ) {
		global $wpdb;
		$table    = Schema::table( 'events' );
		$page     = max( 1, (int) $request['page'] );
		$per_page = min( 100, max( 1, (int) $request['per_page'] ) );
		$where    = array();
		$params   = array();

		$type = (string) $request['type'];
		if ( '' !== $type ) {
			$where[]  = 'type = %s';
			$params[] = $type;
		} else {
			$where[] = 'type IN (' . implode( ', ', array_fill( 0, count( self::DEFAULT_TYPES ), '%s' ) ) . ')';
			$params  = array_merge( $params, self::DEFAULT_TYPES );
		}
		$severity = (string) $request['severity'];
		if ( '' !== $severity ) {
			$where[]  = 'severity = %s';
			$params[] = $severity;
		}
		$search = trim( (string) $request['search'] );
		if ( '' !== $search ) {
			$where[]  = 'message LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$order_map = array(
			'last_at'  => 'last_at',
			'first_at' => 'first_at',
			'count'    => 'count',
			'severity' => "FIELD(severity, 'critical', 'high', 'medium', 'low', 'info')",
		);
		$orderby   = isset( $order_map[ $request['orderby'] ] ) ? $order_map[ $request['orderby'] ] : 'last_at';
		$order     = 'asc' === strtolower( (string) $request['order'] ) ? 'ASC' : 'DESC';
		if ( 'severity' === $request['orderby'] ) {
			// FIELD() ranks critical first with ASC.
			$order = 'ASC' === $order ? 'DESC' : 'ASC';
		}
		$where_sql = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $params ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type, severity, fingerprint, message, context, count, first_at, last_at FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order}, id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::prepare_event( $row );
		}
		$response = $this->list_response( $items, $total, $page, $per_page );
		$response->header( 'Cache-Control', 'no-store, private' );
		$data            = $response->get_data();
		$data['capture'] = array(
			'php' => (bool) Settings::get( 'capture_php_errors' ),
			'js'  => (bool) Settings::get( 'capture_js_errors' ),
		);
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Event row → API shape.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function prepare_event( array $row ) {
		$context = Json::decode_array( isset( $row['context'] ) ? $row['context'] : '' );
		unset( $context['key'], $context['user_id'] );
		return array(
			'id'          => (int) $row['id'],
			'type'        => (string) $row['type'],
			'severity'    => (string) $row['severity'],
			'fingerprint' => (string) $row['fingerprint'],
			'message'     => (string) $row['message'],
			'context'     => $context,
			'count'       => (int) $row['count'],
			'first_at'    => self::iso( $row['first_at'] ),
			'last_at'     => self::iso( $row['last_at'] ),
		);
	}

	/**
	 * UTC DATETIME → ISO 8601.
	 *
	 * @param string $dt Datetime.
	 * @return string|null
	 */
	private static function iso( $dt ) {
		if ( empty( $dt ) || '0000-00-00 00:00:00' === $dt ) {
			return null;
		}
		return gmdate( 'c', strtotime( $dt . ' UTC' ) );
	}

	/**
	 * POST /errors/js.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function post_js( $request ) {
		if ( ! Settings::get( 'capture_js_errors' ) ) {
			return new \WP_Error( 'helix_js_capture_disabled', __( 'JavaScript error capture is turned off in Helix settings.', 'helix' ), array( 'status' => 403 ) );
		}
		$result = JsErrorCollector::record(
			array(
				'message' => (string) $request['message'],
				'source'  => (string) $request['source'],
				'line'    => (int) $request['line'],
				'column'  => (int) $request['column'],
				'stack'   => (string) $request['stack'],
				'url'     => (string) $request['url'],
				'kind'    => (string) $request['kind'],
			),
			get_current_user_id()
		);
		if ( 'empty' === $result['reason'] ) {
			return new \WP_Error( 'helix_invalid_js_error', __( 'An error message is required.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( 'db_error' === $result['reason'] ) {
			return new \WP_Error( 'helix_store_failed', __( 'The error could not be stored.', 'helix' ), array( 'status' => 500 ) );
		}
		unset( $result['fingerprint'] );
		return $this->respond( $result );
	}
}
