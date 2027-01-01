<?php
/**
 * REST routes for links (helix/v1/links*), all behind helix_manage.
 *
 * @package Helix
 */

namespace Helix\Features\Links;

use Helix\Core\Jobs;
use Helix\Core\Settings;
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
		$this->route( '/links/summary', 'GET', array( $this, 'summary' ) );
		$this->route(
			'/links',
			'GET',
			array( $this, 'items' ),
			array_merge( $this->pagination_args(), $this->filter_args() )
		);
		$this->route( '/links/export', 'GET', array( $this, 'export' ), $this->filter_args() );
		$this->route( '/links/(?P<id>\d+)', 'GET', array( $this, 'item' ) );
		$this->route( '/links/(?P<id>\d+)/recheck', 'POST', array( $this, 'recheck_one' ) );
		$this->route(
			'/links/scan',
			'POST',
			array( $this, 'scan' ),
			array(
				'mode' => array(
					'type'    => 'string',
					'enum'    => array( 'full', 'check' ),
					'default' => 'full',
				),
			)
		);
		$this->route(
			'/links/bulk',
			'POST',
			array( $this, 'bulk' ),
			array(
				'action' => array(
					'type'     => 'string',
					'enum'     => array( 'ignore', 'unignore', 'recheck' ),
					'required' => true,
				),
				'ids'    => array(
					'type'    => 'array',
					'items'   => array( 'type' => 'integer' ),
					'default' => array(),
				),
				'status' => array(
					'type'    => 'string',
					'enum'    => array_merge( array( '' ), Repository::STATUSES ),
					'default' => '',
				),
			)
		);
		$this->route(
			'/links/settings',
			'POST',
			array( $this, 'save_settings' ),
			array(
				'check_external' => array( 'type' => 'boolean' ),
				'weekly_recheck' => array( 'type' => 'boolean' ),
				'max_per_run'    => array(
					'type'    => 'integer',
					'minimum' => 50,
					'maximum' => 2000,
				),
				'timeout'        => array(
					'type'    => 'integer',
					'minimum' => 3,
					'maximum' => 20,
				),
			)
		);
	}

	/**
	 * Filter args shared by the list and the export.
	 *
	 * @return array
	 */
	private function filter_args() {
		return array(
			'status'  => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'kind'    => array(
				'type' => 'string',
				'enum' => array( '', 'internal', 'external' ),
				'default' => '',
			),
			'error'   => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_key',
			),
			'host'    => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'q'       => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'ignored' => array(
				'type'    => 'string',
				'enum'    => array( '0', '1', 'all' ),
				'default' => '0',
			),
			'sort'    => array(
				'type'    => 'string',
				'enum'    => array_merge( array( '' ), array_keys( Repository::SORTS ) ),
				'default' => '',
			),
			'order'   => array(
				'type'    => 'string',
				'enum'    => array( 'asc', 'desc' ),
				'default' => 'desc',
			),
			'post_id' => array(
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
			),
		);
	}

	/**
	 * GET /links/summary.
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		$state  = Scanner::state();
		$job    = null;
		$job_id = $this->active_job();
		if ( $job_id ) {
			$job = Jobs::status( $job_id );
		}
		$cfg = $this->feature->settings();
		return $this->ok(
			array(
				'counts'   => Repository::counts(),
				'errors'   => Repository::error_counts(),
				'state'    => array(
					'last_run_started'  => ! empty( $state['last_run_started'] ) ? mysql2date( 'c', $state['last_run_started'] . '+00:00', false ) : null,
					'last_run_finished' => ! empty( $state['last_run_finished'] ) ? mysql2date( 'c', $state['last_run_finished'] . '+00:00', false ) : null,
					'checked_last_run'  => isset( $state['checked_last_run'] ) ? (int) $state['checked_last_run'] : 0,
					'posts_scanned'     => isset( $state['posts_scanned'] ) ? (int) $state['posts_scanned'] : 0,
					'left_for_next'     => isset( $state['left_for_next'] ) ? (int) $state['left_for_next'] : 0,
					'new_broken'        => isset( $state['new_broken'] ) ? (int) $state['new_broken'] : 0,
					'last_trigger'      => isset( $state['last_trigger'] ) ? (string) $state['last_trigger'] : '',
				),
				'job'      => $job,
				'settings' => array(
					'check_external'   => (bool) $cfg['check_external'],
					'external_global'  => (bool) Settings::get( 'external_checks' ),
					'external_active'  => Checker::external_allowed(),
					'weekly_recheck'   => (bool) $cfg['weekly_recheck'],
					'next_weekly'      => wp_next_scheduled( Feature::WEEKLY_HOOK ) ? gmdate( 'c', (int) wp_next_scheduled( Feature::WEEKLY_HOOK ) ) : null,
					'max_per_run'      => (int) $cfg['max_per_run'],
					'timeout'          => (int) $cfg['timeout'],
					'user_agent'       => Checker::UA,
				),
				'host'     => array(
					'wpcom' => Http::is_wpcom(),
					'local' => Http::is_local(),
				),
			)
		);
	}

	/**
	 * GET /links.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function items( $request ) {
		if ( ! Repository::ready() ) {
			return $this->list_response( array(), 0, 1, (int) $request['per_page'] );
		}
		$args = $this->query_args( $request );
		list( $items, $total ) = Repository::query( $args );
		return $this->list_response( $items, $total, $args['page'], $args['per_page'] );
	}

	/**
	 * Query args from a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private function query_args( $request ) {
		$status = array_filter( array_map( 'sanitize_key', explode( ',', (string) $request['status'] ) ) );
		$args   = array(
			'status'   => $status,
			'kind'     => (string) $request['kind'],
			'error'    => (string) $request['error'],
			'host'     => (string) $request['host'],
			'q'        => (string) $request['q'],
			'ignored'  => (string) $request['ignored'],
			'sort'     => (string) $request['sort'],
			'order'    => (string) $request['order'],
			'page'     => max( 1, (int) $request['page'] ),
			'per_page' => $request['per_page'] ? (int) $request['per_page'] : 25,
		);
		if ( (int) $request['post_id'] > 0 ) {
			$args['object_type'] = 'post';
			$args['object_id']   = (int) $request['post_id'];
		}
		return $args;
	}

	/**
	 * GET /links/export: CSV of the filtered list (max 10,000 rows), returned as JSON { filename, csv, rows }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function export( $request ) {
		$args             = $this->query_args( $request );
		$args['per_page'] = 100;
		$cells            = static function ( $v ) {
			$v = (string) $v;
			if ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
				$v = "'" . $v; // Spreadsheet formula injection guard.
			}
			return '"' . str_replace( '"', '""', $v ) . '"';
		};
		$lines = array( implode( ',', array_map( $cells, array( 'URL', 'Status', 'HTTP code', 'Reason', 'Final URL', 'Type', 'Places', 'First place', 'Link text', 'Last checked (UTC)' ) ) ) );
		$rows  = 0;
		if ( Repository::ready() ) {
			for ( $page = 1; $page <= 100; $page++ ) {
				$args['page']     = $page;
				list( $items, $total ) = Repository::query( $args );
				foreach ( $items as $it ) {
					$first   = isset( $it['sources'][0] ) ? $it['sources'][0] : array(
						'title' => '',
						'anchor' => '',
					);
					$lines[] = implode(
						',',
						array_map(
							$cells,
							array( $it['url'], $it['status'], $it['code'] ? $it['code'] : '', '' !== $it['error_message'] ? $it['error_message'] : $it['error_type'], $it['final_url'], $it['kind'], $it['source_count'], $first['title'], $first['anchor'], $it['checked_at'] ? gmdate( 'Y-m-d H:i', strtotime( $it['checked_at'] ) ) : '' )
						)
					);
					++$rows;
				}
				if ( $page * $args['per_page'] >= $total || ! $items ) {
					break;
				}
			}
		}
		return $this->ok(
			array(
				'filename' => 'helix-links-' . gmdate( 'Y-m-d' ) . '.csv',
				'rows'     => $rows,
				'csv'      => implode( "\r\n", $lines ) . "\r\n",
			)
		);
	}

	/**
	 * GET /links/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function item( $request ) {
		$row = Repository::get( (int) $request['id'] );
		if ( ! $row ) {
			return $this->error( 'helix_link_not_found', __( 'Link not found. It may have been removed from the content since the last check.', 'helix' ), 404 );
		}
		$sources = Repository::sources_for( array( (int) $row['id'] ), 0 );
		return $this->ok( Repository::shape( $row, isset( $sources[ (int) $row['id'] ] ) ? $sources[ (int) $row['id'] ] : array() ) );
	}

	/**
	 * POST /links/<id>/recheck (synchronous, one URL).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function recheck_one( $request ) {
		$row = Repository::get( (int) $request['id'] );
		if ( ! $row ) {
			return $this->error( 'helix_link_not_found', __( 'Link not found.', 'helix' ), 404 );
		}
		$throttle = 'helix_links_rc_' . md5( $row['host'] );
		if ( get_transient( $throttle ) ) {
			return $this->error( 'helix_link_throttled', __( 'This site was checked a moment ago. Try again in a few seconds.', 'helix' ), 429 );
		}
		set_transient( $throttle, 1, 2 );
		$cfg    = $this->feature->settings();
		$result = Checker::check( (string) $row['url'], min( 10, max( 3, (int) $cfg['timeout'] ) ), (int) $row['fail_count'] );
		Repository::save_result( (int) $row['id'], $result, (int) $row['fail_count'] );
		return $this->item( $request );
	}

	/**
	 * POST /links/scan.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function scan( $request ) {
		$id = Scanner::start( (string) $request['mode'], 'manual' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return $this->ok( Jobs::status( $id ) );
	}

	/**
	 * POST /links/bulk.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function bulk( $request ) {
		$ids    = array_map( 'absint', (array) $request['ids'] );
		$action = (string) $request['action'];
		if ( ! $ids && ! ( 'recheck' === $action && '' !== (string) $request['status'] ) ) {
			return $this->error( 'helix_links_no_selection', __( 'Select at least one link.', 'helix' ), 400 );
		}
		if ( 'recheck' === $action ) {
			$n  = Repository::mark_due( $ids, (string) $request['status'] );
			$id = $n > 0 ? Scanner::start( 'check', 'recheck' ) : '';
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			return $this->ok(
				array(
					'updated' => $n,
					'job'     => $id ? Jobs::status( $id ) : null,
				)
			);
		}
		return $this->ok( array( 'updated' => Repository::set_ignored( $ids, 'ignore' === $action ) ) );
	}

	/**
	 * POST /links/settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function save_settings( $request ) {
		$values = array();
		foreach ( array( 'check_external', 'weekly_recheck', 'max_per_run', 'timeout' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$values[ $key ] = $request->get_param( $key );
			}
		}
		$this->feature->update_settings( $values );
		$this->feature->sync_schedule();
		return $this->summary();
	}

	/**
	 * Active links job id ('' when none).
	 *
	 * @return string
	 */
	private function active_job() {
		global $wpdb;
		$table = Jobs::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id LIKE %s AND status IN ('queued','running') ORDER BY started_at DESC LIMIT 1", $wpdb->esc_like( Scanner::JOB . '-' ) . '%' ) );
		return $id ? (string) $id : '';
	}
}
