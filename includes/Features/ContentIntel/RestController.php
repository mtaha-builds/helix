<?php
/**
 * REST routes under helix/v1/content (all require helix_manage).
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

use Helix\Core\Jobs;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Summary, paginated list, detail with highlights, re-analyse and scan.
 */
class RestController extends Controller {

	/**
	 * Option with the id of the latest scan job (not autoloaded).
	 */
	const JOB_OPTION = 'helix_content_intel_job';

	/**
	 * Routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$this->route( '/content/summary', 'GET', array( $this, 'summary' ) );
		$this->route(
			'/content/posts',
			'GET',
			array( $this, 'posts' ),
			array_merge(
				$this->pagination_args(),
				array(
					'flag'    => array(
						'type' => 'string',
						'enum' => array_merge( array( '' ), Repository::FLAGS ),
					),
					'type'    => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'lang'    => array(
						'type' => 'string',
						'enum' => array( '', 'en', 'fr', 'other' ),
					),
					'band'    => array(
						'type' => 'string',
						'enum' => array( '', 'unlikely', 'possible', 'likely', 'insufficient' ),
					),
					'search'  => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'orderby' => array(
						'type'    => 'string',
						'enum'    => Repository::ORDERBY,
						'default' => 'score',
					),
					'order'   => array(
						'type'    => 'string',
						'enum'    => array( 'asc', 'desc' ),
						'default' => 'asc',
					),
				)
			)
		);
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
		);
		$this->route( '/content/posts/(?P<id>\d+)', 'GET', array( $this, 'detail' ), $id_arg );
		$this->route( '/content/posts/(?P<id>\d+)/reanalyse', 'POST', array( $this, 'reanalyse' ), $id_arg );
		$this->route( '/content/scan', 'POST', array( $this, 'scan' ) );
		$this->route( '/content/duplicates', 'GET', array( $this, 'duplicates' ), $this->pagination_args() );
	}

	/**
	 * Guard: table present.
	 *
	 * @return \WP_Error|null
	 */
	private function guard() {
		if ( ! Repository::exists() ) {
			return $this->error( 'helix_content_unavailable', __( 'The content table is missing. Deactivate and reactivate Helix to create it.', 'helix' ), 503 );
		}
		return null;
	}

	/**
	 * GET /content/summary.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function summary() {
		$err = $this->guard();
		if ( $err ) {
			return $err;
		}
		$settings = Feature::current_settings();
		$types    = array();
		foreach ( Scanner::post_types( $settings ) as $pt ) {
			$obj     = get_post_type_object( $pt );
			$types[] = array(
				'type'  => $pt,
				'label' => $obj ? (string) $obj->labels->name : $pt,
			);
		}
		$job_id = (string) get_option( self::JOB_OPTION, '' );
		$job    = '' !== $job_id ? Jobs::status( $job_id ) : null;
		$last   = get_option( Scanner::LAST_OPTION );
		return $this->ok(
			array(
				'summary'   => Repository::summary(),
				'last'      => is_array( $last ) ? $last : null,
				'job'       => $job,
				'scope'     => $types,
				'available' => Scanner::available_types(),
				'settings'  => array(
					'thin_words_post' => (int) $settings['thin_words_post'],
					'thin_words_page' => (int) $settings['thin_words_page'],
					'readability_min' => (int) $settings['readability_min'],
					'stale_months'    => (int) $settings['stale_months'],
					'auto_scan'       => (string) $settings['auto_scan'],
					'post_types'      => array_values( (array) $settings['post_types'] ),
					'featured_types'  => array_values( (array) $settings['featured_types'] ),
					'min_words_ai'    => AiSignals::MIN_WORDS,
				),
			)
		);
	}

	/**
	 * Shape a list row.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	private function item( array $r ) {
		$id = (int) $r['post_id'];
		return array(
			'id'         => $id,
			'title'      => html_entity_decode( (string) $r['title'], ENT_QUOTES, 'UTF-8' ),
			'type'       => (string) $r['post_type'],
			'lang'       => (string) $r['lang'],
			'words'      => (int) $r['words'],
			'source'     => (string) $r['source'],
			'score'      => (int) $r['score'],
			'ai_score'   => (int) $r['ai_score'] < 0 ? null : (int) $r['ai_score'],
			'ai_band'    => (string) $r['ai_band'],
			'read_score' => (int) $r['read_score'] < 0 ? null : (int) $r['read_score'],
			'flags'      => array_values( array_filter( explode( ',', (string) $r['flags'] ) ) ),
			'dup_of'     => (int) $r['dup_of'] ? (int) $r['dup_of'] : null,
			'dup_sim'    => (int) $r['dup_sim'],
			'modified'   => self::iso( $r['modified_gmt'] ),
			'scanned'    => self::iso( $r['scanned_at'] ),
			'edit_url'   => (string) get_edit_post_link( $id, 'raw' ),
			'view_url'   => (string) get_permalink( $id ),
		);
	}

	/**
	 * ISO 8601 UTC or null.
	 *
	 * @param string $dt UTC datetime.
	 * @return string|null
	 */
	private static function iso( $dt ) {
		if ( ! $dt || 0 === strpos( (string) $dt, '1970-01-01' ) || 0 === strpos( (string) $dt, '0000' ) ) {
			return null;
		}
		return gmdate( 'c', strtotime( $dt . ' UTC' ) );
	}

	/**
	 * GET /content/posts.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function posts( $request ) {
		$err = $this->guard();
		if ( $err ) {
			return $err;
		}
		$q                    = array(
			'page'     => (int) $request['page'],
			'per_page' => (int) $request['per_page'],
			'flag'     => (string) $request['flag'],
			'type'     => (string) $request['type'],
			'lang'     => (string) $request['lang'],
			'band'     => (string) $request['band'],
			'search'   => (string) $request['search'],
			'orderby'  => (string) $request['orderby'],
			'order'    => (string) $request['order'],
		);
		list( $rows, $total ) = Repository::query( $q );
		$items                = array();
		foreach ( $rows as $r ) {
			$items[] = $this->item( $r );
		}
		$response = $this->list_response( $items, $total, max( 1, $q['page'] ), max( 1, $q['per_page'] ) );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * GET /content/posts/<id>: fresh analysis plus highlight segments.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function detail( $request ) {
		$err = $this->guard();
		if ( $err ) {
			return $err;
		}
		$id   = (int) $request['id'];
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return $this->error( 'helix_content_not_found', __( 'This post is not published or no longer exists.', 'helix' ), 404 );
		}
		$settings = Feature::current_settings();
		$record   = Analyzer::analyse( $post, $settings );
		$row      = Repository::get( $id );
		$doc      = Extractor::extract( $post );

		// Duplicate information comes from the last full scan (it needs every post).
		$dup = null;
		if ( $row && (int) $row['dup_of'] ) {
			$other = get_post( (int) $row['dup_of'] );
			$dup   = array(
				'id'         => (int) $row['dup_of'],
				'title'      => $other ? html_entity_decode( get_the_title( $other ), ENT_QUOTES, 'UTF-8' ) : '',
				'similarity' => (int) $row['dup_sim'],
				'edit_url'   => (string) get_edit_post_link( (int) $row['dup_of'], 'raw' ),
				'view_url'   => (string) get_permalink( (int) $row['dup_of'] ),
			);
		}
		$flags = $record['flags'];
		if ( $row ) {
			foreach ( array( 'duplicate', 'dup_title' ) as $f ) {
				if ( false !== strpos( (string) $row['flags'], ',' . $f . ',' ) ) {
					$flags[] = $f;
				}
			}
		}
		$score = (int) $record['score'];
		foreach ( array( 'duplicate', 'dup_title' ) as $f ) {
			if ( in_array( $f, $flags, true ) ) {
				$score -= Analyzer::PENALTY[ $f ];
			}
		}

		$type_obj = get_post_type_object( $post->post_type );
		return $this->ok(
			array(
				'id'         => $id,
				'title'      => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
				'type'       => $post->post_type,
				'type_label' => $type_obj ? (string) $type_obj->labels->singular_name : $post->post_type,
				'lang'       => $record['lang'],
				'words'      => $record['words'],
				'source'     => $record['source'],
				'score'      => max( 0, $score ),
				'ai_score'   => $record['ai_score'],
				'ai_band'    => $record['ai_band'],
				'read_score' => $record['read_score'],
				'flags'      => array_values( array_unique( $flags ) ),
				'details'    => $record['details'],
				'duplicate'  => $dup,
				'modified'   => self::iso( $post->post_modified_gmt ),
				'published'  => self::iso( $post->post_date_gmt ),
				'scanned'    => $row ? self::iso( $row['scanned_at'] ) : null,
				'edit_url'   => (string) get_edit_post_link( $id, 'raw' ),
				'view_url'   => (string) get_permalink( $id ),
				'segments'   => Analyzer::segments( $doc, $record['lang'] ),
				'thresholds' => array(
					'long_sentence' => 'fr' === $record['lang'] ? 30 : 25,
					'min_words_ai'  => AiSignals::MIN_WORDS,
				),
			)
		);
	}

	/**
	 * POST /content/posts/<id>/reanalyse.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reanalyse( $request ) {
		$err = $this->guard();
		if ( $err ) {
			return $err;
		}
		$post = get_post( (int) $request['id'] );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return $this->error( 'helix_content_not_found', __( 'This post is not published or no longer exists.', 'helix' ), 404 );
		}
		Repository::save( Analyzer::analyse( $post, Feature::current_settings() ) );
		$row = Repository::get( (int) $post->ID );
		return $this->ok( $row ? $this->item( $row ) : null );
	}

	/**
	 * POST /content/scan: start (or join) the background scan.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function scan() {
		$err = $this->guard();
		if ( $err ) {
			return $err;
		}
		$id = Jobs::start( Scanner::JOB, array( 'trigger' => 'manual' ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_option( self::JOB_OPTION, $id, false );
		return $this->ok( Jobs::status( $id ) );
	}

	/**
	 * GET /content/duplicates: near-duplicate pairs (each pair once).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function duplicates( $request ) {
		global $wpdb;
		$err = $this->guard();
		if ( $err ) {
			return $err;
		}
		$t    = Repository::table();
		$per  = max( 1, min( 100, (int) $request['per_page'] ) );
		$page = max( 1, (int) $request['page'] );
		// A pair is listed from its lower ID, or from either side when the best matches differ.
		$where = "a.dup_of > 0 AND (a.post_id < a.dup_of OR NOT EXISTS (SELECT 1 FROM {$t} b WHERE b.post_id = a.dup_of AND b.dup_of = a.post_id))";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} a WHERE {$where}" );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.post_id, a.title, a.post_type, a.lang, a.words, a.dup_of, a.dup_sim, c.title AS other_title, c.words AS other_words FROM {$t} a LEFT JOIN {$t} c ON c.post_id = a.dup_of WHERE {$where} ORDER BY a.dup_sim DESC, a.post_id ASC LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ), ARRAY_A );
		// phpcs:enable
		$items = array();
		foreach ( $rows as $r ) {
			$items[] = array(
				'a'          => array(
					'id'       => (int) $r['post_id'],
					'title'    => html_entity_decode( (string) $r['title'], ENT_QUOTES, 'UTF-8' ),
					'words'    => (int) $r['words'],
					'edit_url' => (string) get_edit_post_link( (int) $r['post_id'], 'raw' ),
				),
				'b'          => array(
					'id'       => (int) $r['dup_of'],
					'title'    => html_entity_decode( (string) $r['other_title'], ENT_QUOTES, 'UTF-8' ),
					'words'    => (int) $r['other_words'],
					'edit_url' => (string) get_edit_post_link( (int) $r['dup_of'], 'raw' ),
				),
				'type'       => (string) $r['post_type'],
				'lang'       => (string) $r['lang'],
				'similarity' => (int) $r['dup_sim'],
			);
		}
		return $this->list_response( $items, $total, $page, $per );
	}
}
