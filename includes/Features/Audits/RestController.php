<?php
/**
 * REST routes for the audits feature (helix/v1/audits/*).
 *
 * @package Helix
 */

namespace Helix\Features\Audits;

use Helix\Core\Jobs;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Every route requires helix_manage (default permission of Helix\Rest\Controller).
 */
class RestController extends Controller {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$id = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);

		$this->route( '/audits/overview', 'GET', array( $this, 'overview' ) );

		// Accessibility.
		$this->route( '/audits/a11y/targets', 'GET', array( $this, 'a11y_targets' ) );
		$this->route(
			'/audits/a11y/runs',
			'POST',
			array( $this, 'a11y_start' ),
			array(
				'urls' => array(
					'type'     => 'array',
					'required' => true,
					'items'    => array( 'type' => 'string' ),
					'maxItems' => A11yService::MAX_PAGES * 2,
				),
				'viewport' => array(
					'type'    => 'string',
					'default' => 'desktop',
					'enum'    => array( 'desktop', 'mobile' ),
				),
			)
		);
		$this->route( '/audits/a11y/runs/(?P<id>\d+)', 'GET', array( $this, 'a11y_run' ), $id );
		$this->route( '/audits/a11y/runs/(?P<id>\d+)/pages', 'POST', array( $this, 'a11y_save' ), $id );
		$this->route( '/audits/a11y/runs/(?P<id>\d+)/finish', 'POST', array( $this, 'a11y_finish' ), $id );
		$this->route(
			'/audits/a11y/pages',
			'GET',
			array( $this, 'a11y_pages' ),
			array_merge(
				$this->pagination_args(),
				$this->list_args(),
				array(
					'impact' => array(
						'type' => 'string',
						'enum' => array( '', 'critical', 'serious', 'moderate', 'minor' ),
					),
					'rule'   => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				)
			)
		);
		$this->route( '/audits/a11y/pages/(?P<id>\d+)', 'GET', array( $this, 'a11y_page' ), $id );

		// SEO.
		$this->route(
			'/audits/seo/runs',
			'POST',
			array( $this, 'seo_start' ),
			array(
				'limit' => array(
					'type'              => 'integer',
					'default'           => SeoCrawler::MAX_URLS,
					'minimum'           => 1,
					'maximum'           => SeoCrawler::MAX_URLS,
					'sanitize_callback' => 'absint',
				),
			)
		);
		$this->route( '/audits/seo/runs/(?P<id>\d+)', 'GET', array( $this, 'seo_run' ), $id );
		$this->route( '/audits/seo/runs/(?P<id>\d+)/step', 'POST', array( $this, 'seo_step' ), $id );
		$this->route( '/audits/seo/runs/(?P<id>\d+)/cancel', 'POST', array( $this, 'seo_cancel' ), $id );
		$this->route(
			'/audits/seo/pages',
			'GET',
			array( $this, 'seo_pages' ),
			array_merge(
				$this->pagination_args(),
				$this->list_args(),
				array(
					'issue' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				)
			)
		);
		$this->route( '/audits/seo/pages/(?P<id>\d+)', 'GET', array( $this, 'seo_page' ), $id );
	}

	/**
	 * Shared list args.
	 *
	 * @return array
	 */
	private function list_args() {
		return array(
			'run'     => array(
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
			),
			'orderby' => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_key',
			),
			'order'   => array(
				'type'    => 'string',
				'default' => 'desc',
				'enum'    => array( 'asc', 'desc' ),
			),
			'search'  => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Tables missing guard.
	 *
	 * @return \WP_Error|null
	 */
	private function guard() {
		if ( ! Repository::ready() ) {
			return $this->error( 'helix_audits_not_installed', __( 'Audit tables are not installed yet. Deactivate and reactivate Helix, or open Settings to repair.', 'helix' ), 503 );
		}
		return null;
	}

	/* ------------------------------------------------------------ overview */

	/**
	 * Overview for both audits.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function overview() {
		$g = $this->guard();
		if ( $g ) {
			return $g;
		}
		$plugin = SeoCrawler::seo_plugin();
		return $this->ok(
			array(
				'a11y'     => array(
					'latest' => $this->a11y_public( Repository::latest_run( 'a11y', true ) ),
					'active' => Repository::public_run( Repository::active_run( 'a11y' ) ),
					'trend'  => Repository::trend( 'a11y' ),
				),
				'seo'      => array(
					'latest'      => $this->seo_public( Repository::latest_run( 'seo', true ) ),
					'active'      => Repository::public_run( Repository::active_run( 'seo' ) ),
					'trend'       => Repository::trend( 'seo' ),
					'plugin'      => $plugin,
					'plugin_hint' => SeoRules::plugin_hint( $plugin['slug'] ),
				),
				'wpcom'    => Fetcher::is_wpcom(),
				'axe_url'  => HELIX_URL . 'assets/vendor/axe/axe.min.js?ver=4.14.1',
				'settings' => $this->feature_settings(),
				'home_url' => home_url( '/' ),
			)
		);
	}

	/**
	 * Feature settings (seo_limit, a11y_settle_ms), clamped.
	 *
	 * @return array
	 */
	private function feature_settings() {
		$feature = \Helix\Features\FeatureRegistry::get( 'audits' );
		$all     = $feature && method_exists( $feature, 'settings' ) ? (array) $feature->settings() : array();
		return array(
			'seo_limit'      => isset( $all['seo_limit'] ) ? max( 1, min( SeoCrawler::MAX_URLS, (int) $all['seo_limit'] ) ) : SeoCrawler::MAX_URLS,
			'a11y_settle_ms' => isset( $all['a11y_settle_ms'] ) ? max( 0, min( 10000, (int) $all['a11y_settle_ms'] ) ) : 1500,
			'seo_weekly'     => ! empty( $all['seo_weekly'] ),
		);
	}

	/**
	 * A11y run with rule advice attached.
	 *
	 * @param array|null $run Run.
	 * @return array|null
	 */
	private function a11y_public( $run ) {
		$out = Repository::public_run( $run );
		if ( ! $out ) {
			return null;
		}
		$rules = array();
		foreach ( isset( $out['summary']['rules'] ) ? (array) $out['summary']['rules'] : array() as $rule ) {
			$rule['advice'] = A11yRules::get( $rule['id'] );
			$rule['kb']     = $rule['advice'] ? A11yRules::code( $rule['id'] ) : 'audits.a11y.other';
			$rules[]        = $rule;
		}
		$out['summary']['rules'] = $rules;
		return $out;
	}

	/**
	 * SEO run with decorated issue counts.
	 *
	 * @param array|null $run Run.
	 * @return array|null
	 */
	private function seo_public( $run ) {
		$out = Repository::public_run( $run );
		if ( ! $out ) {
			return null;
		}
		$issues = array();
		$counts = isset( $run['summary']['counts'] ) ? (array) $run['summary']['counts'] : array();
		foreach ( isset( $run['summary']['site']['issues'] ) ? (array) $run['summary']['site']['issues'] : array() as $code ) {
			$rule = SeoRules::get( $code );
			if ( $rule ) {
				$rule['pages'] = 0;
				$issues[]      = $rule;
			}
		}
		foreach ( $counts as $code => $n ) {
			$rule = SeoRules::get( $code );
			if ( $rule ) {
				$rule['pages'] = (int) $n;
				$issues[]      = $rule;
			}
		}
		$order = array(
			'critical' => 0,
			'high'     => 1,
			'medium'   => 2,
			'low'      => 3,
			'info'     => 4,
		);
		usort(
			$issues,
			static function ( $a, $b ) use ( $order ) {
				$d = $order[ $a['severity'] ] - $order[ $b['severity'] ];
				return 0 !== $d ? $d : $b['pages'] - $a['pages'];
			}
		);
		$out['issues'] = $issues;
		return $out;
	}

	/* ------------------------------------------------------------ a11y */

	/**
	 * Suggested pages.
	 *
	 * @return \WP_REST_Response
	 */
	public function a11y_targets() {
		return $this->ok( array( 'items' => A11yService::targets() ) );
	}

	/**
	 * Start an a11y run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function a11y_start( $request ) {
		$g = $this->guard();
		if ( $g ) {
			return $g;
		}
		$run = A11yService::start( (array) $request->get_param( 'urls' ), (string) $request->get_param( 'viewport' ) );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		return $this->ok( $this->a11y_run_shape( $run ) );
	}

	/**
	 * Run + queue.
	 *
	 * @param array $run Run.
	 * @return array
	 */
	private function a11y_run_shape( array $run ) {
		$out          = Repository::public_run( $run );
		$out['queue'] = $run['queue'];
		$done         = array();
		foreach ( Repository::run_pages( 'a11y', $run['id'], 'url' ) as $row ) {
			$done[] = $row['url'];
		}
		$out['completed'] = $done;
		return $out;
	}

	/**
	 * One run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function a11y_run( $request ) {
		$run = Repository::run( (int) $request['id'] );
		if ( ! $run || 'a11y' !== $run['kind'] ) {
			return $this->error( 'helix_not_found', __( 'Audit run not found.', 'helix' ), 404 );
		}
		return $this->ok( $this->a11y_run_shape( $run ) );
	}

	/**
	 * Save one page result.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function a11y_save( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return $this->error( 'helix_bad_request', __( 'Expected a JSON body.', 'helix' ), 400 );
		}
		if ( strlen( (string) $request->get_body() ) > 2 * MB_IN_BYTES ) {
			return $this->error( 'helix_too_large', __( 'Result too large.', 'helix' ), 413 );
		}
		$run = A11yService::save_page( (int) $request['id'], $body );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		return $this->ok( Repository::public_run( $run ) );
	}

	/**
	 * Finish early.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function a11y_finish( $request ) {
		$run = A11yService::finish( (int) $request['id'], false );
		if ( ! $run ) {
			return $this->error( 'helix_not_found', __( 'Audit run not found.', 'helix' ), 404 );
		}
		return $this->ok( Repository::public_run( $run ) );
	}

	/**
	 * Resolve run param (0 = latest finished).
	 *
	 * @param string $kind Kind.
	 * @param int    $run  Run id.
	 * @return int
	 */
	private function run_param( $kind, $run ) {
		if ( $run > 0 ) {
			return (int) $run;
		}
		$latest = Repository::latest_run( $kind, true );
		return $latest ? (int) $latest['id'] : 0;
	}

	/**
	 * Paginated a11y pages.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function a11y_pages( $request ) {
		$g = $this->guard();
		if ( $g ) {
			return $g;
		}
		$args                 = $this->query_args( $request );
		$args['run']          = $this->run_param( 'a11y', $args['run'] );
		list( $rows, $total ) = Repository::query_pages( 'a11y', $args );
		$items                = array();
		foreach ( $rows as $r ) {
			$items[] = $this->a11y_row( $r );
		}
		return $this->list_response( $items, $total, $args['page'], $args['per_page'] );
	}

	/**
	 * Cast an a11y row.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	private function a11y_row( array $r ) {
		return array(
			'id'         => (int) $r['id'],
			'run_id'     => (int) $r['run_id'],
			'url'        => (string) $r['url'],
			'title'      => (string) $r['title'],
			'status'     => (string) $r['status'],
			'error'      => (string) $r['error'],
			'violations' => (int) $r['violations'],
			'nodes'      => (int) $r['nodes'],
			'critical'   => (int) $r['critical'],
			'serious'    => (int) $r['serious'],
			'moderate'   => (int) $r['moderate'],
			'minor'      => (int) $r['minor'],
			'passes'     => (int) $r['passes'],
			'incomplete' => (int) $r['incomplete'],
			'scanned_at' => Repository::iso( $r['scanned_at'] ),
		);
	}

	/**
	 * One a11y page with violations + advice + history.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function a11y_page( $request ) {
		$row = Repository::page( 'a11y', (int) $request['id'] );
		if ( ! $row ) {
			return $this->error( 'helix_not_found', __( 'Page result not found.', 'helix' ), 404 );
		}
		$out     = $this->a11y_row( $row );
		$results = json_decode( (string) $row['results'], true );
		$viol    = array();
		foreach ( is_array( $results ) ? $results : array() as $v ) {
			$v['advice'] = A11yRules::get( $v['id'] );
			$v['kb']     = A11yRules::code( $v['id'] );
			$viol[]      = $v;
		}
		$out['violations_list'] = $viol;
		$history                = array();
		foreach ( Repository::url_history( 'a11y', $row['url'] ) as $h ) {
			$history[] = array(
				'run_id'     => (int) $h['run_id'],
				'violations' => (int) $h['violations'],
				'nodes'      => (int) $h['nodes'],
				'critical'   => (int) $h['critical'],
				'serious'    => (int) $h['serious'],
				'at'         => Repository::iso( $h['at'] ),
			);
		}
		$out['history'] = $history;
		return $this->ok( $out );
	}

	/* ------------------------------------------------------------ seo */

	/**
	 * Start a crawl (background job + UI-driven steps).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function seo_start( $request ) {
		$g = $this->guard();
		if ( $g ) {
			return $g;
		}
		$limit = (int) $request->get_param( 'limit' );
		$run   = SeoCrawler::start( $limit > 0 ? $limit : SeoCrawler::MAX_URLS );
		if ( class_exists( Jobs::class ) ) {
			$job = Jobs::start( 'audits_seo_crawl', array( 'run' => (int) $run['id'] ) );
			if ( is_string( $job ) ) {
				set_transient( 'helix_audits_seo_job', $job, DAY_IN_SECONDS );
			}
		}
		return $this->ok( Repository::public_run( $run ) );
	}

	/**
	 * Run status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function seo_run( $request ) {
		$run = Repository::run( (int) $request['id'] );
		if ( ! $run || 'seo' !== $run['kind'] ) {
			return $this->error( 'helix_not_found', __( 'Audit run not found.', 'helix' ), 404 );
		}
		return $this->ok( 'done' === $run['status'] ? $this->seo_public( $run ) : Repository::public_run( $run ) );
	}

	/**
	 * Advance the crawl.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function seo_step( $request ) {
		$run = SeoCrawler::step( (int) $request['id'], 8.0 );
		if ( ! $run ) {
			return $this->error( 'helix_not_found', __( 'Audit run not found.', 'helix' ), 404 );
		}
		return $this->ok( 'done' === $run['status'] ? $this->seo_public( $run ) : Repository::public_run( $run ) );
	}

	/**
	 * Cancel.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function seo_cancel( $request ) {
		SeoCrawler::cancel( (int) $request['id'] );
		$job = get_transient( 'helix_audits_seo_job' );
		if ( $job && class_exists( Jobs::class ) ) {
			Jobs::cancel( (string) $job );
			delete_transient( 'helix_audits_seo_job' );
		}
		$run = Repository::run( (int) $request['id'] );
		if ( ! $run ) {
			return $this->error( 'helix_not_found', __( 'Audit run not found.', 'helix' ), 404 );
		}
		return $this->ok( Repository::public_run( $run ) );
	}

	/**
	 * Paginated SEO pages.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function seo_pages( $request ) {
		$g = $this->guard();
		if ( $g ) {
			return $g;
		}
		$args                 = $this->query_args( $request );
		$args['run']          = $this->run_param( 'seo', $args['run'] );
		$args['issue']        = (string) $request->get_param( 'issue' );
		list( $rows, $total ) = Repository::query_pages( 'seo', $args );
		$items                = array();
		foreach ( $rows as $r ) {
			$items[] = $this->seo_row( $r );
		}
		return $this->list_response( $items, $total, $args['page'], $args['per_page'] );
	}

	/**
	 * Cast an SEO row.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	private function seo_row( array $r ) {
		$issues = json_decode( (string) $r['issues'], true );
		return array(
			'id'          => (int) $r['id'],
			'run_id'      => (int) $r['run_id'],
			'url'         => (string) $r['url'],
			'status_code' => (int) $r['status_code'],
			'ttfb_ms'     => (int) $r['ttfb_ms'],
			'title'       => (string) $r['title'],
			'title_len'   => (int) $r['title_len'],
			'desc_len'    => (int) $r['desc_len'],
			'h1_count'    => (int) $r['h1_count'],
			'words'       => (int) $r['words'],
			'canonical'   => (string) $r['canonical'],
			'noindex'     => (bool) $r['noindex'],
			'in_sitemap'  => (bool) $r['in_sitemap'],
			'img_total'   => (int) $r['img_total'],
			'img_no_alt'  => (int) $r['img_no_alt'],
			'redirects'   => (int) $r['redirects'],
			'issue_count' => (int) $r['issue_count'],
			'issues'      => is_array( $issues ) ? $issues : array(),
			'crawled_at'  => Repository::iso( $r['crawled_at'] ),
		);
	}

	/**
	 * One SEO page with rule details.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function seo_page( $request ) {
		$row = Repository::page( 'seo', (int) $request['id'] );
		if ( ! $row ) {
			return $this->error( 'helix_not_found', __( 'Page result not found.', 'helix' ), 404 );
		}
		$out         = $this->seo_row( $row );
		$out['desc'] = (string) $row['meta_desc'];
		$data        = json_decode( (string) $row['data'], true );
		$out['data'] = is_array( $data ) ? $data : array();
		$rules       = array();
		foreach ( $out['issues'] as $code ) {
			$rule = SeoRules::get( $code );
			if ( $rule ) {
				$rules[] = $rule;
			}
		}
		$out['rules'] = $rules;
		$history      = array();
		foreach ( Repository::url_history( 'seo', $row['url'] ) as $h ) {
			$history[] = array(
				'run_id'      => (int) $h['run_id'],
				'issue_count' => (int) $h['issue_count'],
				'status_code' => (int) $h['status_code'],
				'at'          => Repository::iso( $h['at'] ),
			);
		}
		$out['history'] = $history;
		return $this->ok( $out );
	}

	/**
	 * Common list query args.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private function query_args( $request ) {
		return array(
			'run'      => (int) $request->get_param( 'run' ),
			'page'     => max( 1, (int) $request->get_param( 'page' ) ),
			'per_page' => max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) ),
			'orderby'  => (string) $request->get_param( 'orderby' ),
			'order'    => (string) $request->get_param( 'order' ),
			'search'   => (string) $request->get_param( 'search' ),
			'impact'   => (string) $request->get_param( 'impact' ),
			'rule'     => (string) $request->get_param( 'rule' ),
		);
	}
}
