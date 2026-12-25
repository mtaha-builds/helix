<?php
/**
 * REST routes helix/v1/labs/*, all behind helix_manage (cookie auth + wp_rest nonce).
 *
 * @package Helix
 */

namespace Helix\Features\SpeedTests;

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
		$url_list = array(
			'type'    => 'array',
			'items'   => array( 'type' => 'string' ),
			'default' => array(),
		);
		$this->route( '/labs/summary', 'GET', array( $this, 'summary' ) );
		$this->route(
			'/labs/settings',
			'POST',
			array( $this, 'save_settings' ),
			array(
				'psi_enabled'          => array( 'type' => 'boolean' ),
				'psi_urls'             => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'psi_strategy'         => array(
					'type' => 'string',
					'enum' => array( 'mobile', 'desktop', 'both' ),
				),
				'psi_weekly'           => array( 'type' => 'boolean' ),
				'psi_api_key'          => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'psi_clear_key'        => array( 'type' => 'boolean' ),
				'visual_urls'          => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'visual_widths'        => array(
					'type' => 'string',
					'enum' => array( 'desktop', 'mobile', 'both' ),
				),
				'visual_threshold'     => array(
					'type'    => 'number',
					'minimum' => 0.02,
					'maximum' => 0.5,
				),
				'visual_alert_percent' => array(
					'type'    => 'number',
					'minimum' => 0.1,
					'maximum' => 50,
				),
				'visual_max_height'    => array(
					'type'    => 'integer',
					'minimum' => 1000,
					'maximum' => 15000,
				),
				'visual_keep'          => array(
					'type'    => 'integer',
					'minimum' => 4,
					'maximum' => 200,
				),
			)
		);

		// Speed tests.
		$this->route(
			'/labs/psi/run',
			'POST',
			array( $this, 'psi_run' ),
			array(
				'urls'     => $url_list,
				'strategy' => array(
					'type'    => 'string',
					'enum'    => array( '', 'mobile', 'desktop', 'both' ),
					'default' => '',
				),
			)
		);
		$this->route( '/labs/psi/latest', 'GET', array( $this, 'psi_latest' ) );
		$this->route(
			'/labs/psi/history',
			'GET',
			array( $this, 'psi_history' ),
			array(
				'url'      => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'esc_url_raw',
				),
				'strategy' => array(
					'type'    => 'string',
					'enum'    => array( '', 'mobile', 'desktop' ),
					'default' => '',
				),
				'limit'    => array(
					'type'    => 'integer',
					'default' => 60,
					'minimum' => 1,
					'maximum' => 500,
				),
			)
		);
		$this->route( '/labs/psi/(?P<id>\d+)', 'GET', array( $this, 'psi_item' ) );
		$this->route( '/labs/psi/(?P<id>\d+)', 'DELETE', array( $this, 'psi_delete' ) );

		// Visual check.
		$this->route( '/labs/visual/pages', 'GET', array( $this, 'visual_pages' ) );
		$this->route(
			'/labs/visual/captures',
			'GET',
			array( $this, 'captures' ),
			array_merge(
				$this->pagination_args(),
				array(
					'context' => array(
						'type'    => 'string',
						'enum'    => array( '', 'manual', 'safe-updates' ),
						'default' => '',
					),
					'ref'     => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'role'    => array(
						'type'    => 'string',
						'enum'    => array( '', 'baseline', 'capture' ),
						'default' => '',
					),
				)
			)
		);
		$this->route(
			'/labs/visual/captures',
			'POST',
			array( $this, 'create_capture' ),
			array(
				'label'   => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'context' => array(
					'type'    => 'string',
					'enum'    => array( 'manual', 'safe-updates' ),
					'default' => 'manual',
				),
				'ref'     => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'role'    => array(
					'type'    => 'string',
					'enum'    => array( 'baseline', 'capture' ),
					'default' => 'capture',
				),
			)
		);
		$this->route( '/labs/visual/captures/(?P<id>\d+)', 'GET', array( $this, 'capture' ) );
		$this->route( '/labs/visual/captures/(?P<id>\d+)', 'DELETE', array( $this, 'delete_capture' ) );
		$this->route(
			'/labs/visual/captures/(?P<id>\d+)/shots',
			'POST',
			array( $this, 'add_shot' ),
			array(
				'url'         => array(
					'type'     => 'string',
					'required' => true,
				),
				'viewport'    => array(
					'type'     => 'integer',
					'required' => true,
					'minimum'  => 320,
					'maximum'  => 2560,
				),
				'page_height' => array(
					'type'    => 'integer',
					'default' => 0,
					'minimum' => 0,
				),
				'note'        => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'image'       => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
		$this->route( '/labs/visual/shots/(?P<id>\d+)/image', 'GET', array( $this, 'shot_image' ) );
		$this->route( '/labs/visual/diffs/(?P<id>\d+)/image', 'GET', array( $this, 'diff_image' ) );
		$this->route(
			'/labs/visual/diffs',
			'GET',
			array( $this, 'diffs' ),
			array(
				'capture' => array(
					'type'    => 'integer',
					'default' => 0,
				),
				'context' => array(
					'type'    => 'string',
					'enum'    => array( '', 'manual', 'safe-updates' ),
					'default' => '',
				),
				'ref'     => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
		$this->route(
			'/labs/visual/diffs',
			'POST',
			array( $this, 'add_diff' ),
			array(
				'base_shot'     => array(
					'type'     => 'integer',
					'required' => true,
				),
				'new_shot'      => array(
					'type'     => 'integer',
					'required' => true,
				),
				'diff_percent'  => array(
					'type'     => 'number',
					'required' => true,
					'minimum'  => 0,
					'maximum'  => 100,
				),
				'diff_pixels'   => array(
					'type'    => 'integer',
					'default' => 0,
					'minimum' => 0,
				),
				'total_pixels'  => array(
					'type'    => 'integer',
					'default' => 0,
					'minimum' => 0,
				),
				'height_change' => array(
					'type'    => 'integer',
					'default' => 0,
				),
				'threshold'     => array(
					'type'    => 'number',
					'default' => 0.1,
					'minimum' => 0,
					'maximum' => 1,
				),
				'regions'       => array(
					'type'    => 'array',
					'default' => array(),
				),
				'image'         => array(
					'type'    => 'string',
					'default' => '',
				),
			)
		);
	}

	/**
	 * GET /labs/summary.
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		$cfg    = $this->feature->settings();
		$job_id = $this->active_job();
		return $this->ok(
			array(
				'psi'      => array(
					'enabled'         => (bool) $cfg['psi_enabled'],
					'blocked'         => Psi::blocked( $this->feature ),
					'blocked_message' => '' !== Psi::blocked( $this->feature ) ? Psi::blocked_message( Psi::blocked( $this->feature ) ) : '',
					'external_global' => (bool) Settings::get( 'external_checks' ),
					'urls'            => array_values( (array) $cfg['psi_urls'] ),
					'strategy'        => (string) $cfg['psi_strategy'],
					'weekly'          => (bool) $cfg['psi_weekly'],
					'next_weekly'     => wp_next_scheduled( Feature::WEEKLY_HOOK ) ? gmdate( 'c', (int) wp_next_scheduled( Feature::WEEKLY_HOOK ) ) : null,
					'has_key'         => Secret::has(),
					'key_hint'        => Secret::hint(),
					'job'             => $job_id ? Jobs::status( $job_id ) : null,
					'poor_score'      => Psi::POOR_SCORE,
				),
				'visual'   => array(
					'urls'          => array_values( (array) $cfg['visual_urls'] ),
					'widths'        => (string) $cfg['visual_widths'],
					'threshold'     => (float) $cfg['visual_threshold'],
					'alert_percent' => (float) $cfg['visual_alert_percent'],
					'max_height'    => (int) $cfg['visual_max_height'],
					'keep'          => (int) $cfg['visual_keep'],
					'usage'         => Visual::ready() ? Visual::usage() : array(
						'captures' => 0,
						'shots'    => 0,
						'bytes'    => 0,
					),
				),
				'host'     => array(
					'wpcom' => Http::is_wpcom(),
					'local' => Http::is_local(),
				),
				'home'     => home_url( '/' ),
			)
		);
	}

	/**
	 * POST /labs/settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_settings( $request ) {
		$values = array();
		foreach ( array( 'psi_enabled', 'psi_strategy', 'psi_weekly', 'visual_widths', 'visual_threshold', 'visual_alert_percent', 'visual_max_height', 'visual_keep' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$values[ $key ] = $request->get_param( $key );
			}
		}
		if ( null !== $request->get_param( 'psi_urls' ) ) {
			$values['psi_urls'] = Psi::clean_urls( (array) $request->get_param( 'psi_urls' ) );
		}
		if ( null !== $request->get_param( 'visual_urls' ) ) {
			$values['visual_urls'] = Psi::clean_urls( (array) $request->get_param( 'visual_urls' ) );
		}
		if ( $request->get_param( 'psi_clear_key' ) ) {
			Secret::set( '' );
		} elseif ( null !== $request->get_param( 'psi_api_key' ) && '' !== trim( (string) $request->get_param( 'psi_api_key' ) ) ) {
			$key = trim( (string) $request->get_param( 'psi_api_key' ) );
			if ( ! preg_match( '/^[A-Za-z0-9_\-]{20,80}$/', $key ) ) {
				return $this->error( 'helix_labs_key', __( 'That does not look like a Google API key (letters, numbers, dashes and underscores, usually 39 characters).', 'helix' ), 400 );
			}
			if ( ! Secret::set( $key ) ) {
				return $this->error( 'helix_labs_key_store', __( 'This server cannot encrypt the key (sodium and OpenSSL are both missing), so it was not saved.', 'helix' ), 500 );
			}
		}
		$this->feature->update_settings( $values );
		$this->feature->sync_schedule();
		return $this->summary();
	}

	/**
	 * POST /labs/psi/run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function psi_run( $request ) {
		$id = Psi::start( $this->feature, (array) $request['urls'], (string) $request['strategy'], 'manual' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return $this->ok( Jobs::status( $id ) );
	}

	/**
	 * GET /labs/psi/latest.
	 *
	 * @return \WP_REST_Response
	 */
	public function psi_latest() {
		return $this->ok( array( 'items' => Psi::latest() ) );
	}

	/**
	 * GET /labs/psi/history.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function psi_history( $request ) {
		return $this->ok( array( 'items' => Psi::history( (string) $request['url'], (string) $request['strategy'], (int) $request['limit'] ) ) );
	}

	/**
	 * GET /labs/psi/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function psi_item( $request ) {
		$row = Psi::ready() ? Psi::get( (int) $request['id'] ) : null;
		return $row ? $this->ok( $row ) : $this->error( 'helix_labs_not_found', __( 'Speed test not found.', 'helix' ), 404 );
	}

	/**
	 * DELETE /labs/psi/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function psi_delete( $request ) {
		return $this->ok( array( 'deleted' => Psi::delete( array( (int) $request['id'] ) ) ) );
	}

	/**
	 * GET /labs/visual/pages: suggested pages (home, front/posts pages, recent pages).
	 *
	 * @return \WP_REST_Response
	 */
	public function visual_pages() {
		$items = array(
			array(
				'url'   => home_url( '/' ),
				'title' => __( 'Home page', 'helix' ),
			),
		);
		$ids   = array_filter( array( (int) get_option( 'page_for_posts' ) ) );
		$pages = get_posts(
			array(
				'post_type'        => 'page',
				'post_status'      => 'publish',
				'posts_per_page'   => 20,
				'orderby'          => 'menu_order title',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'has_password'     => false,
				'suppress_filters' => false,
			)
		);
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'has_password'   => false,
			)
		);
		foreach ( array_unique( array_merge( $ids, (array) $pages, (array) $posts ) ) as $id ) {
			if ( (int) get_option( 'page_on_front' ) === (int) $id ) {
				continue;
			}
			$link = get_permalink( $id );
			if ( $link ) {
				$items[] = array(
					'url'   => $link,
					'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
				);
			}
		}
		if ( function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) > 0 ) {
			$items[] = array(
				'url'   => get_permalink( wc_get_page_id( 'shop' ) ),
				'title' => __( 'Shop', 'helix' ),
			);
		}
		return $this->ok( array( 'items' => array_slice( $items, 0, 30 ) ) );
	}

	/**
	 * GET /labs/visual/captures.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function captures( $request ) {
		$per = $request['per_page'] ? (int) $request['per_page'] : 20;
		if ( ! Visual::ready() ) {
			return $this->list_response( array(), 0, 1, $per );
		}
		list( $items, $total ) = Visual::captures(
			array(
				'context'  => (string) $request['context'],
				'ref'      => (string) $request['ref'],
				'role'     => (string) $request['role'],
				'page'     => (int) $request['page'],
				'per_page' => $per,
			)
		);
		return $this->list_response( $items, $total, max( 1, (int) $request['page'] ), $per );
	}

	/**
	 * POST /labs/visual/captures.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_capture( $request ) {
		if ( ! Visual::ready() ) {
			return $this->error( 'helix_labs_tables', __( 'Visual check tables are not installed yet. Reload the page and try again.', 'helix' ), 503 );
		}
		Visual::prune( (int) $this->feature->setting( 'visual_keep', 30 ) );
		$id = Visual::create_capture( (string) $request['label'], (string) $request['context'], (string) $request['ref'], (string) $request['role'] );
		if ( ! $id ) {
			return $this->error( 'helix_labs_capture', __( 'Could not start a capture.', 'helix' ), 500 );
		}
		$row = Visual::capture_row( $id );
		return $this->ok(
			array(
				'id'         => $id,
				'label'      => $row ? $row['label'] : '',
				'context'    => $row ? $row['context'] : 'manual',
				'ref'        => $row ? $row['ref'] : '',
				'role'       => $row ? $row['role'] : 'capture',
				'shots'      => array(),
				'created_at' => gmdate( 'c' ),
			)
		);
	}

	/**
	 * GET /labs/visual/captures/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function capture( $request ) {
		$c = Visual::ready() ? Visual::capture( (int) $request['id'] ) : null;
		if ( ! $c ) {
			return $this->error( 'helix_labs_not_found', __( 'Capture not found. It may have been removed to save space.', 'helix' ), 404 );
		}
		$c['diffs'] = Visual::diffs( array( 'new_capture' => (int) $c['id'] ) );
		return $this->ok( $c );
	}

	/**
	 * DELETE /labs/visual/captures/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function delete_capture( $request ) {
		return $this->ok( array( 'deleted' => Visual::ready() && Visual::delete_capture( (int) $request['id'] ) ) );
	}

	/**
	 * POST /labs/visual/captures/<id>/shots.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_shot( $request ) {
		if ( ! Visual::ready() || ! Visual::capture_row( (int) $request['id'] ) ) {
			return $this->error( 'helix_labs_not_found', __( 'Capture not found.', 'helix' ), 404 );
		}
		$url = Psi::clean_urls( array( (string) $request['url'] ) );
		if ( ! $url ) {
			return $this->error( 'helix_labs_url', __( 'Only pages on this site can be captured.', 'helix' ), 400 );
		}
		$shot = Visual::add_shot( (int) $request['id'], $url[0], (int) $request['viewport'], (int) $request['page_height'], (string) $request['image'], (string) $request['note'] );
		return is_wp_error( $shot ) ? $shot : $this->ok( $shot );
	}

	/**
	 * GET /labs/visual/shots/<id>/image.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Error|void
	 */
	public function shot_image( $request ) {
		return $this->stream( 'shot', (int) $request['id'] );
	}

	/**
	 * GET /labs/visual/diffs/<id>/image.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Error|void
	 */
	public function diff_image( $request ) {
		return $this->stream( 'diff', (int) $request['id'] );
	}

	/**
	 * Send an image file and stop (the REST server would JSON-encode it otherwise).
	 *
	 * @param string $kind shot|diff.
	 * @param int    $id   Id.
	 * @return \WP_Error|void
	 */
	private function stream( $kind, $id ) {
		$file = Visual::ready() ? Visual::file_for( $kind, $id ) : null;
		if ( ! $file ) {
			return $this->error( 'helix_labs_not_found', __( 'Image not found.', 'helix' ), 404 );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: ' . $file['mime'] );
			header( 'Content-Length: ' . (string) filesize( $file['path'] ) );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Cache-Control: private, max-age=3600' );
			header( 'Content-Disposition: inline; filename="helix-' . $kind . '-' . (int) $id . '.' . pathinfo( $file['path'], PATHINFO_EXTENSION ) . '"' );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		readfile( $file['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/**
	 * GET /labs/visual/diffs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function diffs( $request ) {
		if ( ! Visual::ready() ) {
			return $this->ok( array( 'items' => array() ) );
		}
		return $this->ok(
			array(
				'items' => Visual::diffs(
					array(
						'new_capture' => (int) $request['capture'],
						'context'     => (string) $request['context'],
						'ref'         => (string) $request['ref'],
					)
				),
			)
		);
	}

	/**
	 * POST /labs/visual/diffs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_diff( $request ) {
		if ( ! Visual::ready() ) {
			return $this->error( 'helix_labs_tables', __( 'Visual check tables are not installed yet.', 'helix' ), 503 );
		}
		$diff = Visual::add_diff(
			array(
				'base_shot'     => (int) $request['base_shot'],
				'new_shot'      => (int) $request['new_shot'],
				'diff_percent'  => (float) $request['diff_percent'],
				'diff_pixels'   => (int) $request['diff_pixels'],
				'total_pixels'  => (int) $request['total_pixels'],
				'height_change' => (int) $request['height_change'],
				'threshold'     => (float) $request['threshold'],
				'regions'       => (array) $request['regions'],
				'image'         => (string) $request['image'],
			),
			$this->feature
		);
		return is_wp_error( $diff ) ? $diff : $this->ok( $diff );
	}

	/**
	 * Active PSI job id.
	 *
	 * @return string
	 */
	private function active_job() {
		global $wpdb;
		$table = Jobs::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id LIKE %s AND status IN ('queued','running') ORDER BY started_at DESC LIMIT 1", $wpdb->esc_like( Psi::JOB . '-' ) . '%' ) );
		return $id ? (string) $id : '';
	}
}
