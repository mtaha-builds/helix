<?php
/**
 * REST: helix/v1/rating*.
 *
 * @package Helix
 */

namespace Helix\Features\SiteRating;

use Helix\Core\Schema;
use Helix\Diagnostics\Pillars;
use Helix\Issues\SeverityManager;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Routes (all need helix_manage except the token-gated, rate-limited badge image).
 */
class RestController extends Controller {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$this->route( '/rating', 'GET', array( $this, 'get_rating' ) );
		$this->route( '/rating/refresh', 'POST', array( $this, 'refresh' ) );
		$this->route(
			'/rating/history',
			'GET',
			array( $this, 'get_history' ),
			array_merge(
				$this->pagination_args(),
				array(
					'days' => array(
						'type'              => 'integer',
						'default'           => 90,
						'minimum'           => 1,
						'maximum'           => 1100,
						'sanitize_callback' => 'absint',
					),
				)
			)
		);
		$this->route(
			'/rating/actions',
			'GET',
			array( $this, 'get_actions' ),
			array_merge(
				$this->pagination_args(),
				array(
					'pillar' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
				)
			)
		);
		$this->route(
			'/rating/pillars/(?P<id>[a-z]+)',
			'GET',
			array( $this, 'get_pillar' ),
			$this->pagination_args()
		);
		$this->route( '/rating/badge', 'GET', array( $this, 'get_badge' ) );
		$this->route( '/rating/badge', 'POST', array( $this, 'create_badge' ) );
		$this->route( '/rating/badge', 'DELETE', array( $this, 'delete_badge' ) );
		$this->route(
			'/rating/badge.svg',
			'GET',
			array( $this, 'badge_svg' ),
			array(
				't' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
			array( $this, 'badge_permission' )
		);
	}

	/**
	 * Public badge: token-gated and rate-limited; anyone with a valid link may load it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function badge_permission( $request ) {
		if ( ! Badge::allow() ) {
			return new \WP_Error( 'helix_rate_limited', __( 'Too many requests. Try again in a minute.', 'helix' ), array( 'status' => 429 ) );
		}
		if ( ! Badge::verify( (string) $request->get_param( 't' ) ) ) {
			return new \WP_Error( 'helix_badge_unknown', __( 'This badge link is not valid.', 'helix' ), array( 'status' => 404 ) );
		}
		return true;
	}

	/**
	 * GET /rating.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_rating() {
		$data = Rating::current();
		if ( 'ok' === $data['state'] && History::ready() ) {
			History::backfill();
			$today = History::get_day( gmdate( 'Y-m-d' ) );
			// Keep today's row in step with the live score (cheap: only writes when it differs).
			if ( ! $today || ( null !== $data['score'] && (int) $today['score'] !== (int) $data['score'] ) ) {
				History::record( $today ? 'change' : 'daily' );
				$data = Rating::current();
			}
		}
		return $this->ok( $data );
	}

	/**
	 * POST /rating/refresh: recompute now and record today's row.
	 *
	 * @return \WP_REST_Response
	 */
	public function refresh() {
		Rating::flush();
		Actions::reset();
		History::record( 'manual' );
		return $this->ok( Rating::current( true ) );
	}

	/**
	 * GET /rating/history.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_history( $request ) {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$days     = min( 1100, max( 1, (int) $request->get_param( 'days' ) ) );
		if ( ! History::ready() ) {
			$response = $this->list_response( array(), 0, $page, $per_page );
			$data     = $response->get_data();
			$data['series'] = array();
			$data['trends'] = array();
			$response->set_data( $data );
			return $response;
		}
		History::backfill();
		$since              = gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
		list( $items, $total ) = History::page( $page, $per_page, $since );
		$current            = Rating::current();
		$response           = $this->list_response( $items, $total, $page, $per_page );
		$data               = $response->get_data();
		$data['days']       = $days;
		$data['series']     = History::series( $since );
		$data['trends']     = array(
			'7'  => History::trend( 7, $current['score'] ),
			'30' => History::trend( 30, $current['score'] ),
			'90' => History::trend( 90, $current['score'] ),
		);
		$response->set_data( $data );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * GET /rating/actions.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_actions( $request ) {
		$pillar = (string) $request->get_param( 'pillar' );
		if ( '' !== $pillar && ! Pillars::is_valid( $pillar ) ) {
			return $this->error( 'helix_bad_pillar', __( 'Unknown pillar.', 'helix' ), 400 );
		}
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$all      = Actions::all();
		if ( '' !== $pillar ) {
			$all = array_values(
				array_filter(
					$all,
					static function ( $a ) use ( $pillar ) {
						return $a['pillar'] === $pillar;
					}
				)
			);
		}
		$response = $this->list_response( array_slice( $all, ( $page - 1 ) * $per_page, $per_page ), count( $all ), $page, $per_page );
		$data     = $response->get_data();
		$data['considered'] = Actions::CANDIDATES;
		$response->set_data( $data );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * GET /rating/pillars/<id>: pillar detail + contributing open issues by points.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_pillar( $request ) {
		$id = (string) $request['id'];
		if ( ! Pillars::is_valid( $id ) ) {
			return $this->error( 'helix_bad_pillar', __( 'Unknown pillar.', 'helix' ), 404 );
		}
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$rating   = Rating::current();
		$pillar   = null;
		foreach ( $rating['pillars'] as $row ) {
			if ( $row['id'] === $id ) {
				$pillar = $row;
			}
		}

		global $wpdb;
		$table    = Schema::table( 'issues' );
		$statuses = SeverityManager::OPEN_STATUSES;
		$ph       = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		// Issues with an empty pillar column fall back to their category mapping.
		$cats = array();
		foreach ( Pillars::CATEGORY as $cat => $p ) {
			if ( $p === $id ) {
				$cats[] = $cat;
			}
		}
		if ( in_array( $id, array_keys( Pillars::CATEGORY ), true ) ) {
			$cats[] = $id;
		}
		$cats    = array_values( array_unique( $cats ) );
		$where   = "status IN ({$ph}) AND ( pillar = %s";
		$params  = array_merge( $statuses, array( $id ) );
		if ( $cats ) {
			$where .= " OR ( pillar = '' AND category IN (" . implode( ', ', array_fill( 0, count( $cats ), '%s' ) ) . ') )';
			$params = array_merge( $params, $cats );
		}
		$where .= ' )';
		$order  = "FIELD(severity,'critical','high','medium','low','info'), FIELD(confidence,'confirmed','likely','possible','informational'), id DESC";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, number, title, category, check_slug, severity, confidence, status, last_detected FROM {$table} WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = array(
				'id'            => (int) $r['id'],
				'number'        => (string) $r['number'],
				'title'         => (string) $r['title'],
				'category'      => (string) $r['category'],
				'check'         => (string) $r['check_slug'],
				'severity'      => (string) $r['severity'],
				'confidence'    => (string) $r['confidence'],
				'status'        => (string) $r['status'],
				'points'        => Rating::points( $r['severity'], $r['confidence'] ),
				'last_detected' => Rating::iso( $r['last_detected'] ),
			);
		}
		$response = $this->list_response( $items, $total, $page, $per_page );
		$data     = $response->get_data();
		$data['pillar']  = $pillar;
		$data['actions'] = array_slice(
			array_values(
				array_filter(
					Actions::all(),
					static function ( $a ) use ( $id ) {
						return $a['pillar'] === $id;
					}
				)
			),
			0,
			5
		);
		$response->set_data( $data );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * GET /rating/badge.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_badge() {
		return $this->ok( Badge::describe() );
	}

	/**
	 * POST /rating/badge: create or replace the link (token shown once).
	 *
	 * @return \WP_REST_Response
	 */
	public function create_badge() {
		return $this->ok( Badge::create() );
	}

	/**
	 * DELETE /rating/badge.
	 *
	 * @return \WP_REST_Response
	 */
	public function delete_badge() {
		Badge::revoke();
		return $this->ok( Badge::describe() );
	}

	/**
	 * GET /rating/badge.svg (raw SVG via rest_pre_serve_request).
	 *
	 * @return \WP_REST_Response
	 */
	public function badge_svg() {
		$response = new \WP_REST_Response( Badge::cached_svg() );
		$response->header( 'Content-Type', 'image/svg+xml; charset=utf-8' );
		$response->header( 'Cache-Control', 'public, max-age=900' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'" );
		$response->header( 'X-Helix-Badge', '1' );
		return $response;
	}

	/**
	 * Serve the badge body raw instead of JSON.
	 *
	 * @param bool              $served  Served.
	 * @param \WP_HTTP_Response $result  Result.
	 * @param \WP_REST_Request  $request Request.
	 * @return bool
	 */
	public static function serve_svg( $served, $result, $request ) {
		if ( $served || ! $request instanceof \WP_REST_Request || '/helix/v1/rating/badge.svg' !== $request->get_route() ) {
			return $served;
		}
		if ( ! $result instanceof \WP_HTTP_Response || 200 !== (int) $result->get_status() ) {
			return $served;
		}
		$body = $result->get_data();
		if ( ! is_string( $body ) || 0 !== strpos( $body, '<svg' ) ) {
			return $served;
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in Badge::svg().
		return true;
	}
}
