<?php
/**
 * Hub REST routes.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Admin routes (helix_manage):
 *   GET    hub/sites                 list (paginated, sort, filter)
 *   POST   hub/sites                 add from pairing code
 *   GET    hub/sites/{id}            one site with full summary
 *   DELETE hub/sites/{id}            remove
 *   POST   hub/sites/{id}/refresh    refresh summary now
 *   POST   hub/sites/{id}/scan       ask child to run a full scan
 *   GET    hub/stats                 counters
 *   GET    hub/settings, POST hub/settings
 *   GET    hub/pairing               keys issued by this site (as a child)
 *   POST   hub/pairing               new pairing code
 *   DELETE hub/pairing/{key}         revoke a hub's access to this site
 *
 * Signed child routes (public at REST level, ChildAuth rejects unsigned/invalid):
 *   POST hub/child/hello, GET hub/child/summary, POST hub/child/scan, POST hub/child/disconnect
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
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);

		$this->route(
			'/hub/sites',
			'GET',
			array( $this, 'list_sites' ),
			array_merge(
				$this->pagination_args(),
				array(
					'search'    => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'status'    => array(
						'type' => 'string',
						'enum' => array_merge( array( '' ), Sites::STATUSES ),
					),
					'grade'     => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'attention' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'orderby'   => array(
						'type'    => 'string',
						'enum'    => array_keys( Sites::SORTABLE ),
						'default' => 'name',
					),
					'order'     => array(
						'type'    => 'string',
						'enum'    => array( 'asc', 'desc' ),
						'default' => 'asc',
					),
				)
			)
		);
		$this->route(
			'/hub/sites',
			'POST',
			array( $this, 'add_site' ),
			array(
				'code'  => array(
					'type'     => 'string',
					'required' => true,
				),
				'label' => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
		$this->route( '/hub/sites/(?P<id>\d+)', 'GET', array( $this, 'get_site' ), $id_arg );
		$this->route( '/hub/sites/(?P<id>\d+)', 'DELETE', array( $this, 'delete_site' ), $id_arg );
		$this->route( '/hub/sites/(?P<id>\d+)/refresh', 'POST', array( $this, 'refresh_site' ), $id_arg );
		$this->route( '/hub/sites/(?P<id>\d+)/scan', 'POST', array( $this, 'scan_site' ), $id_arg );
		$this->route( '/hub/stats', 'GET', array( $this, 'stats' ) );
		$this->route( '/hub/refresh-all', 'POST', array( $this, 'refresh_all' ) );
		$this->route( '/hub/settings', 'GET', array( $this, 'get_settings' ) );
		$this->route(
			'/hub/settings',
			'POST',
			array( $this, 'save_settings' ),
			array(
				'auto_refresh' => array( 'type' => 'boolean' ),
			)
		);
		$this->route( '/hub/pairing', 'GET', array( $this, 'list_keys' ) );
		$this->route(
			'/hub/pairing',
			'POST',
			array( $this, 'new_code' ),
			array(
				'label' => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
		$this->route(
			'/hub/pairing/(?P<key>hk_[a-z0-9_]+)',
			'DELETE',
			array( $this, 'revoke_key' ),
			array(
				'key' => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);

		// Signed child routes.
		$auth = array( ChildAuth::class, 'permission' );
		$this->route( '/hub/child/hello', 'POST', array( $this, 'child_hello' ), array(), $auth );
		$this->route( '/hub/child/summary', 'GET', array( $this, 'child_summary' ), array(), $auth );
		$this->route( '/hub/child/scan', 'POST', array( $this, 'child_scan' ), array(), $auth );
		$this->route( '/hub/child/disconnect', 'POST', array( $this, 'child_disconnect' ), array(), $auth );
	}

	/**
	 * No-store response for child routes.
	 *
	 * @param array $data Data.
	 * @param int   $status Status.
	 * @return \WP_REST_Response
	 */
	private function child_response( array $data, $status = 200 ) {
		$res = new \WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
		$res->header( 'Pragma', 'no-cache' );
		$res->header( 'X-Robots-Tag', 'noindex' );
		return $res;
	}

	/**
	 * GET hub/sites.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function list_sites( $request ) {
		$result = Sites::query(
			array(
				'page'      => $request['page'],
				'per_page'  => $request['per_page'],
				'search'    => $request['search'],
				'status'    => $request['status'],
				'grade'     => $request['grade'],
				'attention' => $request['attention'],
				'orderby'   => $request['orderby'],
				'order'     => $request['order'],
			)
		);
		return $this->paginated( $result['items'], $result['total'], $result['page'], $result['per_page'] );
	}

	/**
	 * List response (uses the base helper when present).
	 *
	 * @param array $items    Items.
	 * @param int   $total    Total.
	 * @param int   $page     Page.
	 * @param int   $per_page Per page.
	 * @return \WP_REST_Response
	 */
	private function paginated( $items, $total, $page, $per_page ) {
		return $this->ok(
			array(
				'items'    => array_values( $items ),
				'total'    => (int) $total,
				'page'     => (int) $page,
				'per_page' => (int) $per_page,
				'pages'    => (int) max( 1, ceil( $total / max( 1, $per_page ) ) ),
			)
		);
	}

	/**
	 * POST hub/sites.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_site( $request ) {
		return $this->ok( Service::add( (string) $request['code'], (string) $request['label'] ) );
	}

	/**
	 * GET hub/sites/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_site( $request ) {
		$row = Sites::find( (int) $request['id'] );
		if ( ! $row ) {
			return $this->error( 'helix_hub_not_found', __( 'Site not found.', 'helix' ), 404 );
		}
		return $this->ok( Sites::present( $row, true ) );
	}

	/**
	 * DELETE hub/sites/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_site( $request ) {
		return $this->ok( Service::remove( (int) $request['id'] ) );
	}

	/**
	 * POST hub/sites/{id}/refresh.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh_site( $request ) {
		$res = Service::refresh( (int) $request['id'] );
		if ( is_wp_error( $res ) ) {
			// Return the stored row with the error so the table can update in place.
			$row = Sites::find( (int) $request['id'] );
			if ( ! $row ) {
				return $res;
			}
			$site          = Sites::present( $row, true );
			$site['error'] = array(
				'code'    => $res->get_error_code(),
				'message' => $res->get_error_message(),
			);
			return $this->ok( $site );
		}
		return $this->ok( $res );
	}

	/**
	 * POST hub/sites/{id}/scan.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function scan_site( $request ) {
		return $this->ok( Service::scan( (int) $request['id'] ) );
	}

	/**
	 * POST hub/refresh-all: start (or return) the background refresh job.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh_all() {
		if ( ! class_exists( '\Helix\Core\Jobs' ) ) {
			return $this->error( 'helix_hub_no_jobs', __( 'Background jobs are not available.', 'helix' ), 500 );
		}
		$id = \Helix\Core\Jobs::start( Service::JOB, array() );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return $this->ok( \Helix\Core\Jobs::status( $id ) );
	}

	/**
	 * GET hub/stats.
	 *
	 * @return \WP_REST_Response
	 */
	public function stats() {
		return $this->ok(
			array_merge(
				Sites::stats(),
				array(
					'auto_refresh' => (bool) $this->feature->setting( 'auto_refresh', false ),
					'next_refresh' => Cron::next_run(),
				)
			)
		);
	}

	/**
	 * GET hub/settings.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_settings() {
		return $this->ok(
			array(
				'auto_refresh' => (bool) $this->feature->setting( 'auto_refresh', false ),
				'next_refresh' => Cron::next_run(),
			)
		);
	}

	/**
	 * POST hub/settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function save_settings( $request ) {
		if ( null !== $request['auto_refresh'] ) {
			$this->feature->update_settings( array( 'auto_refresh' => (bool) $request['auto_refresh'] ) );
		}
		Cron::sync( (bool) $this->feature->setting( 'auto_refresh', false ) );
		return $this->get_settings();
	}

	/**
	 * GET hub/pairing.
	 *
	 * @return \WP_REST_Response
	 */
	public function list_keys() {
		return $this->ok(
			array(
				'items'    => ChildKeys::public_list(),
				'site_url' => home_url( '/' ),
				'ttl'      => ChildKeys::PAIRING_TTL,
				'crypto'   => Crypto::available(),
				'rest_ok'  => '' !== rest_url(),
				'wpcom'    => class_exists( '\Helix\Helpers\Http' ) && method_exists( '\Helix\Helpers\Http', 'is_wpcom' ) ? \Helix\Helpers\Http::is_wpcom() : false,
			)
		);
	}

	/**
	 * POST hub/pairing.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function new_code( $request ) {
		return $this->ok( ChildKeys::issue( (string) $request['label'] ) );
	}

	/**
	 * DELETE hub/pairing/{key}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function revoke_key( $request ) {
		$rec = ChildKeys::get( (string) $request['key'] );
		if ( ! $rec || ! ChildKeys::revoke( (string) $request['key'] ) ) {
			return $this->error( 'helix_hub_not_found', __( 'Key not found.', 'helix' ), 404 );
		}
		if ( 'active' === $rec['status'] && class_exists( '\Helix\Core\Events' ) ) {
			/* translators: %s: hub address */
			\Helix\Core\Events::emit( 'hub.revoked', 'info', sprintf( __( 'Hub access revoked: %s', 'helix' ), $rec['hub_url'] ? $rec['hub_url'] : $rec['id'] ), array( 'key' => $rec['id'] ) );
		}
		return $this->ok( array( 'revoked' => true ) );
	}

	/**
	 * POST hub/child/hello.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function child_hello( $request ) {
		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : array();
		$before = ChildKeys::get( ChildAuth::$key_id );
		ChildKeys::touch(
			ChildAuth::$key_id,
			array(
				'hub_url'  => isset( $params['hub_url'] ) ? (string) $params['hub_url'] : '',
				'hub_name' => isset( $params['hub_name'] ) ? (string) $params['hub_name'] : '',
			)
		);
		if ( $before && 'pending' === $before['status'] ) {
			$hub = isset( $params['hub_url'] ) ? esc_url_raw( (string) $params['hub_url'] ) : '';
			/* translators: %s: hub address */
			$title = sprintf( __( 'A Helix hub connected to this site: %s', 'helix' ), $hub ? $hub : __( 'unknown address', 'helix' ) );
			if ( class_exists( '\Helix\Core\Events' ) ) {
				\Helix\Core\Events::emit(
					'hub.paired',
					'medium',
					$title,
					array(
						'key' => ChildAuth::$key_id,
						'hub' => $hub,
					)
				);
			}
			if ( class_exists( '\Helix\Core\Notifications' ) ) {
				\Helix\Core\Notifications::add(
					array(
						'type'     => 'hub.paired',
						'severity' => 'medium',
						'title'    => $title,
						'body'     => __( 'It can read this site\'s Helix summary and start scans. If you did not expect this, revoke it in Hub > This site.', 'helix' ),
						'link'     => admin_url( 'admin.php?page=helix&p=/hub&tab=this-site' ),
						'dedupe'   => 'hub.paired.' . ChildAuth::$key_id,
					)
				);
			}
		}
		return $this->child_response(
			array(
				'ok'        => true,
				'name'      => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'url'       => home_url( '/' ),
				'admin_url' => admin_url( 'admin.php?page=helix' ),
				'helix'     => defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '',
			)
		);
	}

	/**
	 * GET hub/child/summary.
	 *
	 * @return \WP_REST_Response
	 */
	public function child_summary() {
		ChildKeys::touch( ChildAuth::$key_id );
		return $this->child_response( Summary::build() );
	}

	/**
	 * POST hub/child/scan.
	 *
	 * @return \WP_REST_Response
	 */
	public function child_scan() {
		ChildKeys::touch( ChildAuth::$key_id );
		$res = Summary::start_scan();
		return $this->child_response( $res, $res['started'] ? 202 : 200 );
	}

	/**
	 * POST hub/child/disconnect.
	 *
	 * @return \WP_REST_Response
	 */
	public function child_disconnect() {
		ChildKeys::revoke( ChildAuth::$key_id );
		return $this->child_response( array( 'ok' => true ) );
	}
}
