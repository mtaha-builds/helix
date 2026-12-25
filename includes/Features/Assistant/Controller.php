<?php
/**
 * REST routes for Ask Helix, the guide and the client summary.
 *
 * @package Helix
 */

namespace Helix\Features\Assistant;

use Helix\Diagnostics\Pillars;
use Helix\Knowledge\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under helix/v1/assistant/*. All require helix_manage.
 */
class Controller extends \Helix\Rest\Controller {

	const RATE_LIMIT = 40; // Questions per user per minute.

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$this->route(
			'/assistant/ask',
			'POST',
			array( $this, 'ask' ),
			array(
				'question' => array(
					'type'              => 'string',
					'required'          => false,
					'default'           => '',
					'sanitize_callback' => 'sanitize_textarea_field',
					'validate_callback' => static function ( $v ) {
						return is_string( $v ) && strlen( $v ) <= 500;
					},
				),
				'issue_id' => array(
					'type'              => 'integer',
					'required'          => false,
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
			)
		);
		$this->route(
			'/assistant/suggestions',
			'GET',
			array( $this, 'suggestions' )
		);
		$this->route(
			'/assistant/guides',
			'GET',
			array( $this, 'guides' ),
			array_merge(
				$this->pagination_args(),
				array(
					'q'      => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'pillar' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
				)
			)
		);
		$this->route(
			'/assistant/guides/(?P<code>[a-z0-9_.:\-]{1,120})',
			'GET',
			array( $this, 'guide' )
		);
		$this->route(
			'/assistant/summary',
			'GET',
			array( $this, 'summary' )
		);
	}

	/**
	 * POST assistant/ask.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function ask( $request ) {
		$uid  = get_current_user_id();
		$key  = 'helix_assistant_rl_' . $uid;
		$used = (int) get_transient( $key );
		if ( $used >= self::RATE_LIMIT ) {
			return $this->error( 'helix_rate_limited', __( 'Too many questions in a minute. Wait a moment and try again.', 'helix' ), 429 );
		}
		set_transient( $key, $used + 1, MINUTE_IN_SECONDS );

		$question = (string) $request->get_param( 'question' );
		$issue_id = (int) $request->get_param( 'issue_id' );
		try {
			$answer = Assistant::ask( $question, array( 'issue_id' => $issue_id ) );
		} catch ( \Throwable $e ) {
			return $this->error( 'helix_assistant_failed', __( 'Helix could not build an answer. Try again, or rephrase the question.', 'helix' ), 500 );
		}
		$answer['question']     = $question;
		$answer['generated_at'] = gmdate( 'c' );
		return $this->ok( $answer );
	}

	/**
	 * GET assistant/suggestions: starter questions tailored to the site's state.
	 *
	 * @return \WP_REST_Response
	 */
	public function suggestions() {
		$items  = array();
		$snaps  = SiteState::snapshots( 2 );
		$counts = SiteState::counts();
		if ( ! $snaps ) {
			$items[] = __( 'What can you do?', 'helix' );
		} else {
			if ( $counts['total'] > 0 ) {
				$items[] = __( 'What should I fix first?', 'helix' );
				$top     = SiteState::open_issues( array( 'limit' => 1 ) );
				if ( $top ) {
					/* translators: %s: issue number */
					$items[] = sprintf( __( 'Explain %s', 'helix' ), $top[0]['number'] );
				}
			}
			$items[] = __( 'Is my site secure?', 'helix' );
			$items[] = __( 'Why is my site slow?', 'helix' );
			if ( count( $snaps ) > 1 ) {
				$items[] = __( 'What changed since the last scan?', 'helix' );
			}
			$items[] = __( 'Summarize the site for my client', 'helix' );
		}
		return $this->ok(
			array(
				'items'    => array_slice( $items, 0, 6 ),
				'has_scan' => (bool) $snaps,
				'open'     => $counts['total'],
			)
		);
	}

	/**
	 * GET assistant/guides.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function guides( $request ) {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
		$pillar   = (string) $request->get_param( 'pillar' );
		if ( '' !== $pillar && ! Pillars::is_valid( $pillar ) ) {
			$pillar = '';
		}
		$res    = Search::listing( (string) $request->get_param( 'q' ), $pillar, $page, $per_page );
		$counts = array();
		foreach ( Registry::all() as $e ) {
			$counts[ $e['pillar'] ] = ( isset( $counts[ $e['pillar'] ] ) ? $counts[ $e['pillar'] ] : 0 ) + 1;
		}
		$open  = $this->open_by_code();
		$items = array();
		foreach ( $res['items'] as $e ) {
			$items[] = array(
				'code'    => $e['code'],
				'title'   => $e['title'],
				'summary' => $e['summary'],
				'pillar'  => $e['pillar'],
				'effort'  => $e['effort'],
				'impact'  => $e['impact'],
				'open'    => isset( $open[ $e['code'] ] ) ? $open[ $e['code'] ] : 0,
			);
		}
		$response = $this->list_response( $items, $res['total'], $page, $per_page );
		if ( $response instanceof \WP_REST_Response ) {
			$data                   = $response->get_data();
			$data['pillar_counts']  = $counts;
			$data['total_all']      = array_sum( $counts );
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Open issue counts keyed by knowledge code.
	 *
	 * @return array
	 */
	private function open_by_code() {
		$out = array();
		foreach ( SiteState::open_issues( array( 'limit' => 100 ) ) as $i ) {
			$out[ $i['code'] ] = ( isset( $out[ $i['code'] ] ) ? $out[ $i['code'] ] : 0 ) + 1;
		}
		return $out;
	}

	/**
	 * GET assistant/guides/<code>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function guide( $request ) {
		$code  = strtolower( (string) $request['code'] );
		$entry = Registry::get( $code );
		if ( ! $entry ) {
			return $this->error( 'helix_not_found', __( 'No guide with that code.', 'helix' ), 404 );
		}
		$issues = array();
		foreach ( SiteState::open_issues( array( 'limit' => 100 ) ) as $i ) {
			if ( $i['code'] === $code ) {
				$issues[] = $i;
			}
		}
		$entry['host_note'] = Guides::host_note( $code, true );
		$entry['on_wpcom']  = \Helix\Helpers\Http::is_wpcom();
		if ( $entry['on_wpcom'] && '' !== $entry['host_note'] && $entry['steps'] ) {
			array_pop( $entry['steps'] ); // Shown as the host note instead.
		}
		$entry['issues']    = $issues;
		$related            = array();
		foreach ( Search::query( $entry['title'], array( 'limit' => 4 ) ) as $r ) {
			if ( $r['code'] !== $code ) {
				$related[] = array(
					'code'  => $r['code'],
					'title' => $r['entry']['title'],
				);
			}
		}
		$entry['related'] = array_slice( $related, 0, 3 );
		return $this->ok( $entry );
	}

	/**
	 * GET assistant/summary.
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		return $this->ok( Summary::build() );
	}
}
