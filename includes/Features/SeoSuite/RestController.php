<?php
/**
 * REST routes under helix/v1/seo-suite/*, all behind helix_manage (cookie auth + wp_rest nonce).
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

use Helix\Core\Events;
use Helix\Core\Jobs;
use Helix\Helpers\Http;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Controller.
 */
class RestController extends Controller {

	const JOB_OPTION = 'helix_seo_suite_job';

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
	 * Common arg helpers.
	 *
	 * @param string $default Default.
	 * @return array
	 */
	private function str( $default = '' ) {
		return array(
			'type'              => 'string',
			'default'           => $default,
			'sanitize_callback' => 'sanitize_text_field',
		);
	}

	/**
	 * Ids arg.
	 *
	 * @return array
	 */
	private function ids() {
		return array(
			'type'    => 'array',
			'items'   => array( 'type' => 'integer' ),
			'default' => array(),
		);
	}

	/**
	 * Routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$b = '/seo-suite';
		$this->route( $b . '/summary', 'GET', array( $this, 'summary' ) );
		$this->route(
			$b . '/settings',
			'POST',
			array( $this, 'save_settings' ),
			array(
				'redirects_enabled'   => array( 'type' => 'boolean' ),
				'redirect_hits'       => array( 'type' => 'boolean' ),
				'log_404'             => array( 'type' => 'boolean' ),
				'log_404_bots'        => array( 'type' => 'boolean' ),
				'log_404_max'         => array(
					'type'    => 'integer',
					'minimum' => 100,
					'maximum' => 50000,
				),
				'log_404_days'        => array(
					'type'    => 'integer',
					'minimum' => 7,
					'maximum' => 365,
				),
				'schema_output'       => array( 'type' => 'boolean' ),
				'meta_output'         => array( 'type' => 'boolean' ),
				'override_conflicts'  => array( 'type' => 'boolean' ),
				'gsc_daily_sync'      => array( 'type' => 'boolean' ),
				'rank_alert_delta'    => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 50,
				),
				'losing_clicks_ratio' => array(
					'type'    => 'integer',
					'minimum' => 10,
					'maximum' => 90,
				),
			)
		);

		// Search Console.
		$this->route(
			$b . '/gsc/report',
			'GET',
			array( $this, 'gsc_report' ),
			array(
				'days'  => array(
					'type'    => 'integer',
					'enum'    => Gsc::RANGES,
					'default' => 28,
				),
				'dim'   => array(
					'type'    => 'string',
					'enum'    => Gsc::DIMENSIONS,
					'default' => 'query',
				),
				'view'  => array(
					'type'    => 'string',
					'enum'    => array( 'top', 'winners', 'losers', 'low_ctr' ),
					'default' => 'top',
				),
				'q'     => $this->str(),
				'limit' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 500,
					'default' => 100,
				),
			)
		);
		$this->route(
			$b . '/gsc/client',
			'POST',
			array( $this, 'gsc_client' ),
			array(
				'client_id'     => array_merge( $this->str(), array( 'required' => true ) ),
				'client_secret' => $this->str(),
			)
		);
		$this->route( $b . '/gsc/connect', 'POST', array( $this, 'gsc_connect' ) );
		$this->route( $b . '/gsc/disconnect', 'POST', array( $this, 'gsc_disconnect' ) );
		$this->route( $b . '/gsc/forget', 'POST', array( $this, 'gsc_forget' ) );
		$this->route( $b . '/gsc/sites', 'GET', array( $this, 'gsc_sites' ) );
		$this->route( $b . '/gsc/property', 'POST', array( $this, 'gsc_property' ), array( 'property' => array_merge( $this->str(), array( 'required' => true ) ) ) );
		$this->route( $b . '/gsc/sync', 'POST', array( $this, 'gsc_sync' ) );
		$this->route( $b . '/gsc/sitemaps', 'GET', array( $this, 'gsc_sitemaps' ) );
		$this->route(
			$b . '/gsc/inspect',
			'POST',
			array( $this, 'gsc_inspect' ),
			array(
				'url' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'esc_url_raw',
				),
			)
		);

		// Keywords.
		$this->route( $b . '/keywords', 'GET', array( $this, 'keywords' ) );
		$this->route(
			$b . '/keywords',
			'POST',
			array( $this, 'keywords_add' ),
			array(
				'keywords' => array(
					'type'     => 'array',
					'items'    => array( 'type' => 'string' ),
					'required' => true,
				),
				'target'   => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'esc_url_raw',
				),
			)
		);
		$this->route( $b . '/keywords/delete', 'POST', array( $this, 'keywords_delete' ), array( 'ids' => $this->ids() ) );

		// Redirects.
		$list_args = array_merge(
			$this->pagination_args(),
			array(
				'q'      => $this->str(),
				'status' => $this->str(),
				'code'   => array(
					'type'    => 'integer',
					'default' => 0,
				),
				'sort'   => $this->str(),
				'order'  => $this->str( 'desc' ),
			)
		);
		$rule_args = array(
			'source'      => array( 'type' => 'string' ),
			'target'      => array( 'type' => 'string' ),
			'status_code' => array(
				'type' => 'integer',
				'enum' => Redirects::CODES,
			),
			'match_type'  => array(
				'type' => 'string',
				'enum' => Redirects::MATCH_TYPES,
			),
			'query_mode'  => array(
				'type' => 'string',
				'enum' => Redirects::QUERY_MODES,
			),
			'enabled'     => array( 'type' => 'boolean' ),
			'note'        => array( 'type' => 'string' ),
		);
		$this->route( $b . '/redirects', 'GET', array( $this, 'redirects' ), $list_args );
		$this->route( $b . '/redirects', 'POST', array( $this, 'redirect_create' ), $rule_args );
		$this->route( $b . '/redirects/(?P<id>\d+)', 'POST', array( $this, 'redirect_update' ), $rule_args );
		$this->route(
			$b . '/redirects/bulk',
			'POST',
			array( $this, 'redirects_bulk' ),
			array(
				'action' => array(
					'type'     => 'string',
					'enum'     => array( 'enable', 'disable', 'delete', 'reset_hits' ),
					'required' => true,
				),
				'ids'    => $this->ids(),
			)
		);
		$this->route( $b . '/redirects/export', 'GET', array( $this, 'redirects_export' ) );
		$this->route(
			$b . '/redirects/import',
			'POST',
			array( $this, 'redirects_import' ),
			array(
				'csv'     => array(
					'type'     => 'string',
					'required' => true,
				),
				'dry_run' => array(
					'type'    => 'boolean',
					'default' => true,
				),
			)
		);
		$this->route( $b . '/redirects/test', 'POST', array( $this, 'redirects_test' ), array( 'url' => array_merge( $this->str(), array( 'required' => true ) ) ) );

		// 404 log.
		$this->route(
			$b . '/404',
			'GET',
			array( $this, 'log404' ),
			array_merge(
				$this->pagination_args(),
				array(
					'q'     => $this->str(),
					'view'  => $this->str( 'open' ),
					'bots'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'sort'  => $this->str(),
					'order' => $this->str( 'desc' ),
				)
			)
		);
		$this->route(
			$b . '/404/bulk',
			'POST',
			array( $this, 'log404_bulk' ),
			array(
				'action' => array(
					'type'     => 'string',
					'enum'     => array( 'ignore', 'unignore', 'delete' ),
					'required' => true,
				),
				'ids'    => $this->ids(),
			)
		);
		$this->route( $b . '/404/(?P<id>\d+)/redirect', 'POST', array( $this, 'log404_redirect' ), $rule_args );

		// Schema.
		$this->route( $b . '/schema/templates', 'GET', array( $this, 'schema_templates' ) );
		$this->route(
			$b . '/schema/templates',
			'POST',
			array( $this, 'schema_templates_save' ),
			array(
				'items' => array(
					'type'     => 'array',
					'required' => true,
				),
			)
		);
		$this->route( $b . '/schema/post/(?P<id>\d+)', 'GET', array( $this, 'schema_post' ) );
		$this->route(
			$b . '/schema/post/(?P<id>\d+)',
			'POST',
			array( $this, 'schema_post_save' ),
			array(
				'nodes' => array(
					'type'     => 'array',
					'required' => true,
				),
			)
		);
		$this->route(
			$b . '/schema/validate',
			'POST',
			array( $this, 'schema_validate' ),
			array(
				'node'    => array(
					'type'     => 'object',
					'required' => true,
				),
				'post_id' => array(
					'type'    => 'integer',
					'default' => 0,
				),
			)
		);

		// Meta.
		$this->route(
			$b . '/meta',
			'GET',
			array( $this, 'meta' ),
			array_merge(
				$this->pagination_args(),
				array(
					'q'       => $this->str(),
					'type'    => $this->str(),
					'missing' => $this->str(),
				)
			)
		);
		$this->route(
			$b . '/meta/(?P<id>\d+)',
			'POST',
			array( $this, 'meta_save' ),
			array(
				'title'       => array(
					'type'    => 'string',
					'default' => '',
				),
				'description' => array(
					'type'    => 'string',
					'default' => '',
				),
			)
		);
	}

	/**
	 * Running sync job, if any.
	 *
	 * @return array|null
	 */
	private function job() {
		$id = (string) get_option( self::JOB_OPTION, '' );
		if ( '' === $id ) {
			return null;
		}
		$st = Jobs::status( $id );
		return $st ? $st : null;
	}

	/**
	 * Summary.
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		$cfg      = $this->feature->settings();
		$conflict = Conflicts::active();
		$wpcom    = Http::is_wpcom();
		return $this->ok(
			array(
				'settings'  => $cfg,
				'gsc'       => Gsc::status(),
				'totals'    => array(
					'7'  => Gsc::totals( 7 ),
					'28' => Gsc::totals( 28 ),
					'90' => Gsc::totals( 90 ),
				),
				'job'       => $this->job(),
				'conflicts' => array(
					'seo'       => $conflict,
					'all'       => Conflicts::detect(),
					'redirects' => Conflicts::redirect_plugins(),
				),
				'output'    => array(
					'schema'    => $cfg['schema_output'] && ( ! $conflict || $cfg['override_conflicts'] ),
					'meta'      => $cfg['meta_output'] && ( ! $conflict || $cfg['override_conflicts'] ),
					'redirects' => $cfg['redirects_enabled'] && ! Feature::shield_off(),
					'log_404'   => $cfg['log_404'] && ! Feature::shield_off(),
					'shield_off' => Feature::shield_off(),
				),
				'redirects' => Redirects::counts(),
				'loops'     => count( Redirects::loops() ),
				'log404'    => NotFoundLog::counts(),
				'coverage'  => Meta::coverage(),
				'types'     => Meta::post_types(),
				'host'      => array(
					'wpcom' => $wpcom,
					'local' => Http::is_local(),
				),
				'next_sync' => wp_next_scheduled( Feature::DAILY_HOOK ) ? gmdate( 'c', (int) wp_next_scheduled( Feature::DAILY_HOOK ) ) : null,
			)
		);
	}

	/**
	 * Save settings.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function save_settings( $req ) {
		$keys   = array_keys( $this->feature->settings_defaults() );
		$values = array();
		foreach ( $keys as $k ) {
			if ( null !== $req->get_param( $k ) && 'gsc_property' !== $k ) {
				$values[ $k ] = $req->get_param( $k );
			}
		}
		$before = $this->feature->settings();
		$this->feature->update_settings( $values );
		Redirects::flush_cache();
		$this->feature->sync_schedule();
		$changed = array();
		foreach ( $values as $k => $v ) {
			if ( isset( $before[ $k ] ) && $before[ $k ] != $v ) { // phpcs:ignore Universal.Operators.StrictComparisons
				$changed[ $k ] = $v;
			}
		}
		if ( $changed ) {
			Events::emit( 'seo-suite.settings', 'info', __( 'Search and redirects settings changed', 'helix' ), array( 'changed' => $changed ) );
		}
		return $this->summary();
	}

	/**
	 * Report.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function gsc_report( $req ) {
		$days = (int) $req['days'];
		return $this->ok(
			array(
				'items'  => Gsc::rows( $days, $req['dim'], $req['view'], (int) $req['limit'], (string) $req['q'] ),
				'totals' => Gsc::totals( $days ),
				'window' => Gsc::window( $days ),
			)
		);
	}

	/**
	 * Save the OAuth client.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function gsc_client( $req ) {
		$ok = Gsc::save_client( $req['client_id'], (string) $req->get_param( 'client_secret' ) );
		return is_wp_error( $ok ) ? $ok : $this->ok( Gsc::status() );
	}

	/**
	 * Consent URL.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function gsc_connect() {
		$url = Gsc::auth_url();
		return is_wp_error( $url ) ? $url : $this->ok( array( 'url' => $url ) );
	}

	/**
	 * Disconnect.
	 *
	 * @return \WP_REST_Response
	 */
	public function gsc_disconnect() {
		Gsc::disconnect();
		$this->feature->sync_schedule();
		return $this->ok( Gsc::status() );
	}

	/**
	 * Forget client.
	 *
	 * @return \WP_REST_Response
	 */
	public function gsc_forget() {
		Gsc::forget_client();
		$this->feature->sync_schedule();
		return $this->ok( Gsc::status() );
	}

	/**
	 * Properties.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function gsc_sites() {
		$sites = Gsc::sites();
		if ( is_wp_error( $sites ) ) {
			return $sites;
		}
		$home    = untrailingslashit( home_url() );
		$host    = (string) wp_parse_url( $home, PHP_URL_HOST );
		$suggest = '';
		foreach ( $sites as $s ) {
			if ( untrailingslashit( $s['url'] ) === $home || 'sc-domain:' . preg_replace( '/^www\./', '', $host ) === $s['url'] ) {
				$suggest = $s['url'];
				break;
			}
		}
		return $this->ok(
			array(
				'items'   => $sites,
				'suggest' => $suggest,
			)
		);
	}

	/**
	 * Choose property.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function gsc_property( $req ) {
		Gsc::set_property( (string) $req['property'] );
		return $this->ok( Gsc::status() );
	}

	/**
	 * Start a sync.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function gsc_sync() {
		if ( ! Gsc::connected() || '' === Gsc::property() ) {
			return $this->error( 'helix_seo_not_ready', __( 'Connect Search Console and choose a property first.', 'helix' ), 400 );
		}
		$id = Jobs::start( Gsc::JOB, array( 'trigger' => 'manual' ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_option( self::JOB_OPTION, $id, false );
		return $this->ok( array( 'job' => Jobs::status( $id ) ) );
	}

	/**
	 * Sitemaps (cached 1 h).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function gsc_sitemaps() {
		$key    = 'helix_seo_suite_sitemaps';
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $this->ok( array( 'items' => $cached ) );
		}
		$maps = Gsc::sitemaps();
		if ( is_wp_error( $maps ) ) {
			return $maps;
		}
		set_transient( $key, $maps, HOUR_IN_SECONDS );
		return $this->ok( array( 'items' => $maps ) );
	}

	/**
	 * Inspect a URL (must be on this site).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function gsc_inspect( $req ) {
		$url = (string) $req['url'];
		if ( ! wp_http_validate_url( $url ) || ! Http::is_own_host( $url ) ) {
			return $this->error( 'helix_seo_inspect_url', __( 'Enter a full address on this site.', 'helix' ), 400 );
		}
		$res = Gsc::inspect( $url );
		return is_wp_error( $res ) ? $res : $this->ok( $res );
	}

	/**
	 * Keywords.
	 *
	 * @return \WP_REST_Response
	 */
	public function keywords() {
		return $this->ok(
			array(
				'items' => Keywords::all(),
				'max'   => Keywords::MAX,
			)
		);
	}

	/**
	 * Add keywords.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function keywords_add( $req ) {
		$res = Keywords::add( array_slice( (array) $req['keywords'], 0, 200 ), (string) $req['target'] );
		return $this->ok( array_merge( $res, array( 'items' => Keywords::all() ) ) );
	}

	/**
	 * Remove keywords.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function keywords_delete( $req ) {
		Keywords::remove( (array) $req['ids'] );
		return $this->ok( array( 'items' => Keywords::all() ) );
	}

	/**
	 * Redirect list.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function redirects( $req ) {
		$data = Redirects::query( $req->get_params() );
		return $this->list_response( $data['items'], $data['total'], $data['page'], $data['per_page'] );
	}

	/**
	 * Rule payload from a request.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return array
	 */
	private function rule( $req ) {
		$out = array();
		foreach ( array( 'source', 'target', 'status_code', 'match_type', 'query_mode', 'enabled', 'note' ) as $k ) {
			if ( null !== $req->get_param( $k ) ) {
				$out[ $k ] = $req->get_param( $k );
			}
		}
		return $out;
	}

	/**
	 * Create.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function redirect_create( $req ) {
		$saved = Redirects::save( $this->rule( $req ) );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		Events::emit( 'seo-suite.redirect_added', 'info', sprintf( /* translators: %s: source */ __( 'Redirect added: %s', 'helix' ), $saved['source'] ), array( 'id' => $saved['id'] ) );
		return $this->ok( $saved );
	}

	/**
	 * Update.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function redirect_update( $req ) {
		$cur = Redirects::get( (int) $req['id'] );
		if ( ! $cur ) {
			return $this->error( 'helix_seo_not_found', __( 'Redirect not found.', 'helix' ), 404 );
		}
		$saved = Redirects::save( array_merge( $cur, $this->rule( $req ) ), (int) $req['id'] );
		return is_wp_error( $saved ) ? $saved : $this->ok( $saved );
	}

	/**
	 * Bulk.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function redirects_bulk( $req ) {
		$ids = (array) $req['ids'];
		switch ( $req['action'] ) {
			case 'delete':
				$n = Redirects::delete( $ids );
				break;
			case 'reset_hits':
				global $wpdb;
				$clean = array_filter( array_map( 'absint', $ids ) );
				$n     = $clean ? (int) $wpdb->query( 'UPDATE ' . Redirects::table() . ' SET hits = 0, last_hit = NULL WHERE id IN (' . implode( ',', $clean ) . ')' ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL -- ints.
				break;
			default:
				$n = Redirects::set_enabled( $ids, 'enable' === $req['action'] );
		}
		return $this->ok( array( 'changed' => $n ) );
	}

	/**
	 * CSV export.
	 *
	 * @return \WP_REST_Response
	 */
	public function redirects_export() {
		return $this->ok(
			array(
				'filename' => 'helix-redirects-' . gmdate( 'Y-m-d' ) . '.csv',
				'csv'      => Redirects::export_csv(),
			)
		);
	}

	/**
	 * CSV import (dry run first by default).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function redirects_import( $req ) {
		$csv = (string) $req['csv'];
		if ( strlen( $csv ) > 2 * MB_IN_BYTES ) {
			return $this->error( 'helix_seo_csv_size', __( 'The file is larger than 2 MB.', 'helix' ), 400 );
		}
		$res = Redirects::import_csv( $csv, (bool) $req['dry_run'] );
		if ( ! $res['dry_run'] && $res['added'] ) {
			Events::emit( 'seo-suite.redirects_imported', 'info', sprintf( /* translators: %d: count */ __( '%d redirects imported', 'helix' ), $res['added'] ) );
		}
		return $this->ok( $res );
	}

	/**
	 * Test which rule a URL would hit (works even while redirects are switched off).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function redirects_test( $req ) {
		list( $path, $query ) = Redirects::split( (string) $req['url'] );
		if ( '' === $path ) {
			return $this->ok(
				array(
					'match'  => null,
					'reason' => 'external',
				)
			);
		}
		$hit = Redirects::match( $path, $query );
		return $this->ok(
			array(
				'match'  => $hit ? array_merge( $hit, array( 'target_abs' => '' !== $hit['target'] ? Redirects::absolute( $hit['target'] ) : '' ) ) : null,
				'path'   => $path,
				'reason' => $hit ? 'matched' : 'none',
			)
		);
	}

	/**
	 * 404 list.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function log404( $req ) {
		$data = NotFoundLog::query( $req->get_params() );
		return $this->list_response( $data['items'], $data['total'], $data['page'], $data['per_page'] );
	}

	/**
	 * 404 bulk.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function log404_bulk( $req ) {
		return $this->ok( array( 'changed' => NotFoundLog::bulk( $req['action'], (array) $req['ids'] ) ) );
	}

	/**
	 * Create a redirect from a 404 row.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function log404_redirect( $req ) {
		$row = NotFoundLog::get( (int) $req['id'] );
		if ( ! $row ) {
			return $this->error( 'helix_seo_not_found', __( '404 entry not found.', 'helix' ), 404 );
		}
		$rule               = $this->rule( $req );
		$rule['source']     = $row['path'];
		$rule['match_type'] = 'exact';
		$saved              = Redirects::save( $rule );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		NotFoundLog::link_redirect( $row['id'], $saved['id'] );
		return $this->ok( $saved );
	}

	/**
	 * Templates.
	 *
	 * @return \WP_REST_Response
	 */
	public function schema_templates() {
		$items = array();
		foreach ( Schema::templates() as $t ) {
			list( $e, $w ) = Schema::validate( Schema::fill( $t['node'], Schema::vars( null ) ) );
			$t['errors']   = 'BreadcrumbList' === $t['node']['@type'] || 0 === strpos( $t['scope'], 'post_type:' ) ? array() : $e;
			$t['warnings'] = $w;
			$items[]       = $t;
		}
		return $this->ok(
			array(
				'items' => $items,
				'vars'  => array_keys( Schema::vars( null ) ),
				'types' => Schema::TYPES,
			)
		);
	}

	/**
	 * Save templates.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function schema_templates_save( $req ) {
		$res = Schema::save_templates( (array) $req['items'] );
		return is_wp_error( $res ) ? $res : $this->schema_templates();
	}

	/**
	 * Post nodes.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function schema_post( $req ) {
		$post = get_post( (int) $req['id'] );
		if ( ! $post ) {
			return $this->error( 'helix_seo_post', __( 'That page could not be found.', 'helix' ), 404 );
		}
		return $this->ok(
			array(
				'post'  => array(
					'id'    => (int) $post->ID,
					'title' => get_the_title( $post ),
					'url'   => (string) get_permalink( $post ),
					'type'  => $post->post_type,
				),
				'nodes' => Schema::for_post( $post->ID ),
				'vars'  => Schema::vars( $post ),
			)
		);
	}

	/**
	 * Save post nodes.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function schema_post_save( $req ) {
		$post = get_post( (int) $req['id'] );
		if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $this->error( 'helix_seo_post', __( 'You cannot edit this page.', 'helix' ), 403 );
		}
		$res = Schema::save_post_nodes( $post->ID, (array) $req['nodes'] );
		return is_wp_error( $res ) ? $res : $this->schema_post( $req );
	}

	/**
	 * Validate one node (placeholders filled for the given post).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function schema_validate( $req ) {
		$post   = (int) $req['post_id'] ? get_post( (int) $req['post_id'] ) : null;
		$node   = Schema::clean( (array) $req['node'] );
		$filled = Schema::fill( $node, Schema::vars( $post ) );
		list( $errors, $warnings ) = Schema::validate( $filled );
		return $this->ok(
			array(
				'errors'   => $errors,
				'warnings' => $warnings,
				'filled'   => $filled,
			)
		);
	}

	/**
	 * Meta list.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function meta( $req ) {
		$data = Meta::query( $req->get_params() );
		return $this->list_response( $data['items'], $data['total'], $data['page'], $data['per_page'] );
	}

	/**
	 * Save meta.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function meta_save( $req ) {
		$res = Meta::save( (int) $req['id'], (string) $req['title'], (string) $req['description'] );
		return is_wp_error( $res ) ? $res : $this->ok( $res );
	}
}
