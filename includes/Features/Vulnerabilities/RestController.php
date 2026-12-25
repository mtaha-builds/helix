<?php
/**
 * REST routes: helix/v1/vulnerabilities* and helix/v1/integrity*. All require helix_manage.
 *
 * @package Helix
 */

namespace Helix\Features\Vulnerabilities;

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
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$list_args = array_merge(
			$this->pagination_args(),
			array(
				'severity'  => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'type'      => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'status'    => array(
					'type'    => 'string',
					'default' => 'open',
					'enum'    => array( 'open', 'ignored', 'all' ),
				),
				'fix'       => array(
					'type'    => 'string',
					'default' => '',
					'enum'    => array( '', 'available', 'none' ),
				),
				'q'         => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'component' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'orderby'   => array(
					'type'    => 'string',
					'default' => 'severity',
					'enum'    => array( 'severity', 'cvss', 'component', 'published', 'first_seen' ),
				),
				'order'     => array(
					'type'    => 'string',
					'default' => '',
					'enum'    => array( '', 'asc', 'desc' ),
				),
			)
		);
		$this->route( '/vulnerabilities', 'GET', array( $this, 'list_vulns' ), $list_args );
		$this->route( '/vulnerabilities/summary', 'GET', array( $this, 'summary' ) );
		$this->route(
			'/vulnerabilities/components',
			'GET',
			array( $this, 'components' ),
			array_merge(
				$this->pagination_args(),
				array(
					'flag' => array(
						'type'    => 'string',
						'default' => '',
						'enum'    => array( '', 'closed', 'abandoned', 'vulnerable', 'unlisted' ),
					),
					'type' => array(
						'type'    => 'string',
						'default' => '',
						'enum'    => array( '', 'core', 'plugin', 'theme' ),
					),
					'q'    => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				)
			)
		);
		$this->route(
			'/vulnerabilities/refresh',
			'POST',
			array( $this, 'refresh' ),
			array(
				'force' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		$this->route(
			'/vulnerabilities/(?P<id>\d+)/ignore',
			'POST',
			array( $this, 'ignore' ),
			array(
				'id'      => array(
					'type'              => 'integer',
					'required'          => true,
					'sanitize_callback' => 'absint',
				),
				'ignored' => array(
					'type'    => 'boolean',
					'default' => true,
				),
			)
		);

		$this->route( '/integrity', 'GET', array( $this, 'integrity' ) );
		$this->route(
			'/integrity/files',
			'GET',
			array( $this, 'files' ),
			array_merge(
				$this->pagination_args(),
				array(
					'view' => array(
						'type'    => 'string',
						'default' => 'changed',
						'enum'    => array( 'changed', 'added', 'modified', 'removed', 'suspicious', 'official', 'all' ),
					),
					'area' => array(
						'type'    => 'string',
						'default' => '',
						'enum'    => array( '', 'plugins', 'themes', 'mu-plugins', 'uploads' ),
					),
					'q'    => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				)
			)
		);
		$this->route(
			'/integrity/scan',
			'POST',
			array( $this, 'integrity_scan' ),
			array(
				'mode' => array(
					'type'    => 'string',
					'default' => 'compare',
					'enum'    => array( 'compare', 'baseline' ),
				),
			)
		);
		$this->route(
			'/integrity/accept',
			'POST',
			array( $this, 'accept' ),
			array(
				'ids' => array(
					'type'    => 'array',
					'items'   => array( 'type' => 'integer' ),
					'default' => array(),
				),
				'all' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
	}

	/**
	 * Comma list param to array.
	 *
	 * @param string $value Value.
	 * @return array
	 */
	private function csv( $value ) {
		return array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) $value ) ) ) );
	}

	/**
	 * Not-ready error.
	 *
	 * @return \WP_Error|null
	 */
	private function not_ready() {
		return Store::ready() ? null : $this->error( 'helix_vulns_not_installed', __( 'Helix tables are not installed yet. Reload the Helix admin page once to finish setup.', 'helix' ), 503 );
	}

	/**
	 * Active job of a type.
	 *
	 * @param string $type Job type.
	 * @return array|null
	 */
	private function active_job( $type ) {
		global $wpdb;
		$table = Jobs::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id LIKE %s ORDER BY started_at DESC LIMIT 1", $wpdb->esc_like( $type . '-' ) . '%' ) );
		return $id ? Jobs::status( (string) $id ) : null;
	}

	/**
	 * GET /vulnerabilities.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_vulns( $request ) {
		$err = $this->not_ready();
		if ( $err ) {
			return $err;
		}
		$args = array(
			'severity'  => $this->csv( $request['severity'] ),
			'type'      => $this->csv( $request['type'] ),
			'status'    => (string) $request['status'],
			'fix'       => (string) $request['fix'],
			'q'         => (string) $request['q'],
			'component' => (string) $request['component'],
			'orderby'   => (string) $request['orderby'],
			'page'      => (int) $request['page'],
			'per_page'  => (int) $request['per_page'],
		);
		if ( '' !== (string) $request['order'] ) {
			$args['order'] = (string) $request['order'];
		}
		$r    = Store::query_vulns( $args );
		$resp = $this->list_response( $r['items'], $r['total'], $r['page'], $r['per_page'] );
		$resp->header( 'Cache-Control', 'no-store, private' );
		return $resp;
	}

	/**
	 * GET /vulnerabilities/summary.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function summary() {
		$state   = Store::state();
		$ready   = Store::ready();
		$inv     = Inventory::components();
		$flagged = $ready ? Store::flagged_components() : array();
		return $this->ok(
			array(
				'ready'        => $ready,
				'counts'       => Store::counts(),
				'last_checked' => $state['last_checked'],
				'checked'      => (int) $state['checked'],
				'failed'       => (int) $state['failed'],
				'error'        => (string) $state['error'],
				'installed'    => count( $inv['items'] ),
				'skipped'      => $inv['skipped'],
				'closed'       => array_values(
					array_filter(
						$flagged,
						static function ( $c ) {
							return $c['closed'];
						}
					)
				),
				'abandoned'    => array_values(
					array_filter(
						$flagged,
						static function ( $c ) {
							return $c['abandoned'] && ! $c['closed'];
						}
					)
				),
				'external'     => (bool) Settings::get( 'external_checks' ),
				'wpcom'        => Http::is_wpcom(),
				'attribution'  => Feed::attribution(),
				'settings'     => Feature::config(),
				'job'          => $ready ? $this->active_job( Refresher::JOB ) : null,
				'next_run'     => wp_next_scheduled( Feature::CRON_DAILY ) ? gmdate( 'c', (int) wp_next_scheduled( Feature::CRON_DAILY ) ) : null,
			)
		);
	}

	/**
	 * GET /vulnerabilities/components.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function components( $request ) {
		$err = $this->not_ready();
		if ( $err ) {
			return $err;
		}
		$r    = Store::query_components(
			array(
				'flag'     => (string) $request['flag'],
				'type'     => (string) $request['type'],
				'q'        => (string) $request['q'],
				'page'     => (int) $request['page'],
				'per_page' => (int) $request['per_page'],
			)
		);
		$resp = $this->list_response( $r['items'], $r['total'], $r['page'], $r['per_page'] );
		$resp->header( 'Cache-Control', 'no-store, private' );
		return $resp;
	}

	/**
	 * POST /vulnerabilities/refresh.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh( $request ) {
		$err = $this->not_ready();
		if ( $err ) {
			return $err;
		}
		if ( ! Settings::get( 'external_checks' ) ) {
			return $this->error( 'helix_external_disabled', __( 'External checks are switched off in Settings. Turn them on to compare components with WPVulnerability.net (only slugs and versions are sent).', 'helix' ), 409 );
		}
		$id = Jobs::start(
			Refresher::JOB,
			array(
				'force'   => (bool) $request['force'],
				'trigger' => 'manual',
			)
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return $this->ok( Jobs::status( $id ) );
	}

	/**
	 * POST /vulnerabilities/<id>/ignore.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function ignore( $request ) {
		$err = $this->not_ready();
		if ( $err ) {
			return $err;
		}
		$row = Store::set_ignored( (int) $request['id'], (bool) $request['ignored'] );
		if ( ! $row ) {
			return $this->error( 'helix_not_found', __( 'Vulnerability not found.', 'helix' ), 404 );
		}
		\Helix\Core\Events::emit(
			'vulnerabilities.ignored',
			'info',
			/* translators: %s: title */
			sprintf( $row['ignored'] ? __( 'Vulnerability ignored: %s', 'helix' ) : __( 'Vulnerability restored: %s', 'helix' ), $row['title'] ),
			array( 'id' => $row['id'] )
		);
		return $this->ok( $row );
	}

	/**
	 * GET /integrity.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function integrity() {
		$err = $this->not_ready();
		if ( $err ) {
			return $err;
		}
		$data        = Integrity::summary();
		$data['job'] = $this->active_job( Integrity::JOB );
		return $this->ok( $data );
	}

	/**
	 * GET /integrity/files.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function files( $request ) {
		$err = $this->not_ready();
		if ( $err ) {
			return $err;
		}
		$r    = Integrity::query(
			array(
				'view'     => (string) $request['view'],
				'area'     => (string) $request['area'],
				'q'        => (string) $request['q'],
				'page'     => (int) $request['page'],
				'per_page' => (int) $request['per_page'],
			)
		);
		$resp = $this->list_response( $r['items'], $r['total'], $r['page'], $r['per_page'] );
		$resp->header( 'Cache-Control', 'no-store, private' );
		return $resp;
	}

	/**
	 * POST /integrity/scan.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function integrity_scan( $request ) {
		$err = $this->not_ready();
		if ( $err ) {
			return $err;
		}
		$id = Jobs::start( Integrity::JOB, array( 'mode' => (string) $request['mode'] ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		Feature::maybe_schedule();
		return $this->ok( Jobs::status( $id ) );
	}

	/**
	 * POST /integrity/accept.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function accept( $request ) {
		$err = $this->not_ready();
		if ( $err ) {
			return $err;
		}
		$all = (bool) $request['all'];
		$ids = (array) $request['ids'];
		if ( ! $all && ! $ids ) {
			return $this->error( 'helix_nothing_selected', __( 'Select at least one file.', 'helix' ), 400 );
		}
		$n = Integrity::accept( $all ? null : $ids );
		\Helix\Core\Events::emit(
			'vulnerabilities.accepted',
			'info',
			/* translators: %d: files */
			sprintf( _n( 'Accepted %d file change into the baseline', 'Accepted %d file changes into the baseline', $n, 'helix' ), $n ),
			array( 'count' => $n )
		);
		return $this->ok(
			array(
				'accepted' => $n,
				'counts'   => Integrity::counts(),
			)
		);
	}
}
