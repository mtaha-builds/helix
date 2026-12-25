<?php
/**
 * REST routes for the speed toolkit (helix/v1/speed/*), all behind helix_manage.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

use Helix\Core\Events;
use Helix\Core\Jobs;
use Helix\Helpers\Http;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Controller.
 */
class RestController extends Controller {

	/**
	 * Boolean settings.
	 */
	const BOOLS = array( 'live', 'cache_enabled', 'cache_mobile_separate', 'cache_preload', 'minify_css', 'minify_js', 'defer_js', 'defer_jquery', 'delay_js', 'remove_query_strings', 'disable_emojis', 'disable_embeds', 'disable_dashicons', 'lazy_images', 'lazy_iframes', 'add_dimensions', 'webp_generate', 'webp_serve', 'cdn_enabled' );

	/**
	 * Integer settings: key => [ min, max ].
	 */
	const INTS = array(
		'cache_lifetime'      => array( 1, 168 ),
		'cache_preload_limit' => array( 10, 2000 ),
		'delay_timeout'       => array( 0, 30 ),
		'lazy_skip'           => array( 0, 20 ),
		'image_quality'       => array( 40, 95 ),
	);

	/**
	 * List (textarea) settings.
	 */
	const LISTS = array( 'exclude_urls', 'cache_exclude_cookies', 'js_exclude', 'image_exclude', 'cdn_include', 'cdn_exclude' );

	/**
	 * Heartbeat modes.
	 */
	const HEARTBEAT = array( 'default', 'reduce', 'disable_front', 'reduce_disable_front' );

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
		$this->route( '/speed/summary', 'GET', array( $this, 'summary' ) );
		$this->route(
			'/speed/settings',
			'POST',
			array( $this, 'save_settings' ),
			array(
				'settings' => array(
					'type'     => 'object',
					'required' => true,
				),
			)
		);
		$this->route( '/speed/cache/purge', 'POST', array( $this, 'purge' ) );
		$this->route( '/speed/cache/preload', 'POST', array( $this, 'preload' ) );
		$this->route(
			'/speed/cache/dropin',
			'POST',
			array( $this, 'dropin' ),
			array(
				'action' => array(
					'type'     => 'string',
					'enum'     => array( 'install', 'remove' ),
					'required' => true,
				),
			)
		);
		$this->route( '/speed/snippets', 'GET', array( $this, 'snippets' ) );
		$this->route( '/speed/hints/suggest', 'GET', array( $this, 'suggest_hints' ) );
		$this->route(
			'/speed/images',
			'GET',
			array( $this, 'images' ),
			array_merge(
				$this->pagination_args(),
				array(
					'status' => array(
						'type'    => 'string',
						'enum'    => array( '', 'optimized', 'skipped', 'failed' ),
						'default' => '',
					),
				)
			)
		);
		$this->route(
			'/speed/images/run',
			'POST',
			array( $this, 'images_run' ),
			array(
				'mode' => array(
					'type'     => 'string',
					'enum'     => array( 'optimize', 'restore' ),
					'required' => true,
				),
			)
		);
		$this->route(
			'/speed/images/(?P<id>\d+)',
			'POST',
			array( $this, 'image_one' ),
			array(
				'action' => array(
					'type'     => 'string',
					'enum'     => array( 'optimize', 'restore' ),
					'required' => true,
				),
			)
		);
		$this->route(
			'/speed/measure',
			'POST',
			array( $this, 'measure' ),
			array(
				'url' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'esc_url_raw',
				),
			)
		);
		$this->route( '/speed/results', 'GET', array( $this, 'results' ) );
		$this->route( '/speed/results', 'DELETE', array( $this, 'clear_results' ) );
	}

	/**
	 * GET /speed/summary.
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		Opt::flush();
		$settings = $this->feature->settings();
		$support  = Images::support();
		return $this->ok(
			array(
				'settings'  => $settings,
				'blocked'   => (object) Opt::blocked(),
				'killed'    => Opt::killed(),
				'host'      => array(
					'wpcom'   => Http::is_wpcom(),
					'local'   => Http::is_local(),
					'managed' => Opt::managed_host(),
					'server'  => Snippets::server(),
				),
				'conflicts' => Opt::other_plugins(),
				'cache'     => array(
					'active' => PageCache::active(),
					'stats'  => $this->rfc( PageCache::stats(), array( 'last_purge', 'last_purge_all' ) ),
					'dropin'   => PageCache::dropin_state(),
					'writable' => is_dir( PageCache::dir() ) ? wp_is_writable( PageCache::dir() ) : wp_is_writable( WP_CONTENT_DIR ),
					'dir'    => str_replace( wp_normalize_path( ABSPATH ), '', PageCache::dir() ),
				),
				'assets'    => Assets::stats(),
				'images'    => array(
					'stats'   => Images::stats(),
					'support' => $support,
				),
				'cdn'       => array(
					'host'  => Cdn::host(),
					'valid' => '' !== Cdn::host(),
				),
				'jobs'      => array(
					'preload' => $this->active_job( Preloader::JOB ),
					'images'  => $this->active_job( Images::JOB ),
				),
				'pages'     => $this->pages(),
				'preview'   => array(
					'arg' => Opt::PREVIEW_ARG,
				),
				'results'   => Measure::recent( 10 ),
			)
		);
	}

	/**
	 * Convert listed GMT datetime keys to RFC 3339.
	 *
	 * @param array $data Data.
	 * @param array $keys Keys.
	 * @return array
	 */
	private function rfc( array $data, array $keys ) {
		foreach ( $keys as $k ) {
			if ( ! empty( $data[ $k ] ) ) {
				$data[ $k ] = mysql_to_rfc3339( $data[ $k ] );
			}
		}
		return $data;
	}

	/**
	 * Pages offered in the "Test this page" picker.
	 *
	 * @return array[]
	 */
	private function pages() {
		$out = array(
			array(
				'url'   => home_url( '/' ),
				'title' => __( 'Home page', 'helix' ),
			),
		);
		$ids = get_posts(
			array(
				'post_type'      => array( 'page', 'post' ),
				'post_status'    => 'publish',
				'posts_per_page' => 12,
				'orderby'        => 'modified',
				'fields'         => 'ids',
				'has_password'   => false,
			)
		);
		foreach ( $ids as $id ) {
			$url = get_permalink( $id );
			if ( $url && untrailingslashit( $url ) !== untrailingslashit( home_url( '/' ) ) ) {
				$out[] = array(
					'url'   => $url,
					'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES ),
				);
			}
		}
		return $out;
	}

	/**
	 * POST /speed/settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_settings( $request ) {
		$in      = (array) $request->get_param( 'settings' );
		$before  = $this->feature->settings();
		$blocked = Opt::blocked();
		$values  = array();
		$notes   = array();

		foreach ( self::BOOLS as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$v = filter_var( $in[ $k ], FILTER_VALIDATE_BOOLEAN );
				if ( $v && isset( $blocked[ $k ] ) ) {
					$v       = false;
					$notes[] = $blocked[ $k ];
				}
				$values[ $k ] = $v;
			}
		}
		foreach ( self::INTS as $k => $range ) {
			if ( array_key_exists( $k, $in ) && is_numeric( $in[ $k ] ) ) {
				$values[ $k ] = max( $range[0], min( $range[1], (int) $in[ $k ] ) );
			}
		}
		foreach ( self::LISTS as $k ) {
			if ( array_key_exists( $k, $in ) && is_scalar( $in[ $k ] ) ) {
				$values[ $k ] = implode( "\n", array_slice( Opt::lines( sanitize_textarea_field( substr( (string) $in[ $k ], 0, 5000 ) ) ), 0, 100 ) );
			}
		}
		if ( array_key_exists( 'heartbeat', $in ) ) {
			$values['heartbeat'] = in_array( $in['heartbeat'], self::HEARTBEAT, true ) ? $in['heartbeat'] : 'default';
		}
		if ( array_key_exists( 'cdn_host', $in ) ) {
			$raw  = is_scalar( $in['cdn_host'] ) ? (string) $in['cdn_host'] : '';
			$host = Cdn::sanitize_host( $raw );
			if ( '' !== trim( $raw ) && '' === $host ) {
				return $this->error( 'helix_speed_cdn_host', __( 'Enter the CDN as a hostname, for example cdn.example.com.', 'helix' ), 400 );
			}
			if ( '' !== $host && strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ) === $host ) {
				return $this->error( 'helix_speed_cdn_host', __( 'The CDN hostname must be different from the site\'s own hostname.', 'helix' ), 400 );
			}
			$values['cdn_host'] = $host;
		}
		$cdn_host = array_key_exists( 'cdn_host', $values ) ? $values['cdn_host'] : (string) $before['cdn_host'];
		if ( ! empty( $values['cdn_enabled'] ) && '' === $cdn_host ) {
			return $this->error( 'helix_speed_cdn_host', __( 'Add your CDN hostname before switching the CDN on.', 'helix' ), 400 );
		}
		if ( array_key_exists( 'hints', $in ) ) {
			$values['hints'] = Hints::clean( is_array( $in['hints'] ) ? $in['hints'] : array() );
		}

		$after = $this->feature->update_settings( $values );
		Opt::flush();

		$changed = array();
		foreach ( $after as $k => $v ) {
			if ( ! array_key_exists( $k, $before ) || $before[ $k ] !== $v ) {
				$changed[] = $k;
			}
		}
		// Keep files on disk in line with the switches (each Off fully undoes its On).
		if ( in_array( 'cache_enabled', $changed, true ) && empty( $after['cache_enabled'] ) ) {
			PageCache::purge_all( false );
			PageCache::remove_dropin();
		}
		PageCache::write_config();
		if ( in_array( 'webp_generate', $changed, true ) ) {
			Images::invalidate();
		}
		if ( in_array( 'minify_css', $changed, true ) || in_array( 'minify_js', $changed, true ) ) {
			if ( empty( $after['minify_css'] ) && empty( $after['minify_js'] ) ) {
				Assets::clear();
			}
		}
		$affects_html = array_intersect( $changed, array_merge( Opt::optimisation_keys(), array( 'live', 'hints', 'js_exclude', 'image_exclude', 'cdn_host', 'cdn_include', 'cdn_exclude', 'lazy_skip', 'delay_timeout', 'defer_jquery', 'exclude_urls' ) ) );
		if ( $affects_html && PageCache::active() ) {
			PageCache::purge_all();
		}
		if ( $changed ) {
			Events::emit(
				'speed.settings',
				'info',
				in_array( 'live', $changed, true )
					? ( ! empty( $after['live'] ) ? __( 'Speed optimisations applied to visitors', 'helix' ) : __( 'Speed optimisations switched back to preview only', 'helix' ) )
					: __( 'Speed toolkit settings changed', 'helix' ),
				array( 'changed' => array_values( $changed ) )
			);
		}
		$res = $this->summary();
		if ( $res instanceof \WP_REST_Response ) {
			$data          = $res->get_data();
			$data['notes'] = array_values( array_unique( $notes ) );
			$res->set_data( $data );
		}
		return $res;
	}

	/**
	 * POST /speed/cache/purge.
	 *
	 * @return \WP_REST_Response
	 */
	public function purge() {
		$n = PageCache::purge_all();
		Events::emit( 'speed.purge', 'info', __( 'Page cache purged', 'helix' ), array( 'files' => $n ) );
		return $this->ok(
			array(
				'removed' => $n,
				'stats'   => $this->rfc( PageCache::stats(), array( 'last_purge', 'last_purge_all' ) ),
			)
		);
	}

	/**
	 * POST /speed/cache/preload.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preload() {
		$id = Preloader::start( 'manual' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return $this->ok( Jobs::status( $id ) );
	}

	/**
	 * POST /speed/cache/dropin.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dropin( $request ) {
		if ( 'install' === $request['action'] ) {
			$ok = PageCache::install_dropin();
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		} else {
			PageCache::remove_dropin();
		}
		return $this->ok( PageCache::dropin_state() );
	}

	/**
	 * GET /speed/snippets.
	 *
	 * @return \WP_REST_Response
	 */
	public function snippets() {
		return $this->ok( Snippets::all() );
	}

	/**
	 * GET /speed/hints/suggest (one same-site request to the home page).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function suggest_hints() {
		$res = Http::loopback( '/', array( 'timeout' => 15 ) );
		if ( empty( $res['body'] ) ) {
			return $this->error( 'helix_speed_fetch', __( 'Could not load the home page to look for third-party files.', 'helix' ), 502 );
		}
		return $this->ok( array( 'items' => Hints::suggest( (string) $res['body'] ) ) );
	}

	/**
	 * GET /speed/images.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function images( $request ) {
		$page     = max( 1, (int) $request['page'] );
		$per_page = max( 1, min( 100, (int) $request['per_page'] ) );
		$list     = Images::items( $page, $per_page, (string) $request['status'] );
		return $this->ok(
			array(
				'items'    => $list['items'],
				'total'    => $list['total'],
				'page'     => $page,
				'per_page' => $per_page,
				'pages'    => (int) ceil( $list['total'] / $per_page ),
			)
		);
	}

	/**
	 * POST /speed/images/run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function images_run( $request ) {
		$id = Images::start( (string) $request['mode'] );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return $this->ok( Jobs::status( $id ) );
	}

	/**
	 * POST /speed/images/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function image_one( $request ) {
		$id = (int) $request['id'];
		if ( 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) {
			return $this->error( 'helix_speed_image', __( 'Image not found.', 'helix' ), 404 );
		}
		if ( 'restore' === $request['action'] ) {
			if ( ! Images::restore( $id ) ) {
				return $this->error( 'helix_speed_restore', __( 'Some originals could not be copied back. Check that the uploads folder is writable.', 'helix' ), 500 );
			}
			return $this->ok( array( 'restored' => true ) );
		}
		return $this->ok( Images::optimize( $id ) );
	}

	/**
	 * POST /speed/measure.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function measure( $request ) {
		$throttle = 'helix_speed_measure_' . get_current_user_id();
		if ( get_transient( $throttle ) ) {
			return $this->error( 'helix_speed_throttled', __( 'A measurement is already running. Try again in a few seconds.', 'helix' ), 429 );
		}
		set_transient( $throttle, 1, 30 );
		$res = Measure::run( (string) $request['url'] );
		delete_transient( $throttle );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $this->ok( $res );
	}

	/**
	 * GET /speed/results.
	 *
	 * @return \WP_REST_Response
	 */
	public function results() {
		return $this->ok( array( 'items' => Measure::recent( 50 ) ) );
	}

	/**
	 * DELETE /speed/results.
	 *
	 * @return \WP_REST_Response
	 */
	public function clear_results() {
		Measure::clear();
		return $this->ok( array( 'items' => array() ) );
	}

	/**
	 * Active job status of a type, or null.
	 *
	 * @param string $type Type.
	 * @return array|null
	 */
	private function active_job( $type ) {
		global $wpdb;
		$table = Jobs::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id LIKE %s AND status IN ('queued','running') ORDER BY started_at DESC LIMIT 1", $wpdb->esc_like( $type . '-' ) . '%' ) );
		return $id ? Jobs::status( (string) $id ) : null;
	}
}
