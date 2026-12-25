<?php
/**
 * Platform routes: features, knowledge, notifications, jobs, events, preferences.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Core\Events;
use Helix\Core\Jobs;
use Helix\Core\Notifications;
use Helix\Core\Preferences;
use Helix\Features\BaseFeature;
use Helix\Features\FeatureRegistry;
use Helix\Knowledge\Registry as Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Routes used by the shell and every feature.
 */
class PlatformController extends Controller {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$this->route( '/features', 'GET', array( $this, 'features' ) );
		$this->route(
			'/features/(?P<id>[a-z0-9_\-]+)',
			'POST',
			array( $this, 'update_feature' ),
			array(
				'enabled'  => array( 'type' => 'boolean' ),
				'settings' => array( 'type' => 'object' ),
			)
		);
		$this->route( '/knowledge', 'GET', array( $this, 'knowledge' ), array( 'code' => array( 'type' => 'string' ) ) );
		$this->route( '/notifications', 'GET', array( $this, 'notifications' ) );
		$this->route(
			'/notifications',
			'POST',
			array( $this, 'mark_read' ),
			array(
				'ids' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				),
				'all' => array( 'type' => 'boolean' ),
			)
		);
		$this->route( '/notifications/read', 'POST', array( $this, 'mark_read' ) );
		$this->route( '/jobs/(?P<id>[a-z0-9_\-]+)', 'GET', array( $this, 'job' ) );
		$this->route( '/jobs/(?P<id>[a-z0-9_\-]+)/tick', 'POST', array( $this, 'tick' ) );
		$this->route( '/jobs/(?P<id>[a-z0-9_\-]+)/cancel', 'POST', array( $this, 'cancel' ) );
		$this->route(
			'/events',
			'GET',
			array( $this, 'events' ),
			array_merge(
				$this->pagination_args(),
				array(
					'type'     => array( 'type' => 'string' ),
					'severity' => array( 'type' => 'string' ),
					'since'    => array( 'type' => 'string' ),
				)
			)
		);
		$this->route( '/me/preferences', 'GET', array( $this, 'get_prefs' ) );
		$this->route( '/me/preferences', 'POST', array( $this, 'set_prefs' ) );
	}

	/**
	 * GET /features.
	 *
	 * @return \WP_REST_Response
	 */
	public function features() {
		return $this->ok( array( 'items' => FeatureRegistry::describe( true ) ) );
	}

	/**
	 * POST /features/<id> { enabled?, settings? }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_feature( $request ) {
		$id      = sanitize_key( $request['id'] );
		$feature = FeatureRegistry::get( $id );
		if ( ! $feature ) {
			return $this->error( 'helix_feature_unknown', __( 'Unknown feature.', 'helix' ), 404 );
		}
		$values = $request->get_param( 'settings' );
		$values = is_array( $values ) ? $values : array();
		if ( null !== $request->get_param( 'enabled' ) ) {
			$values['enabled'] = (bool) $request->get_param( 'enabled' );
		}
		$was = FeatureRegistry::is_enabled( $id );
		if ( $feature instanceof BaseFeature ) {
			$feature->update_settings( $values );
		} else {
			$defaults = array_merge( array( 'enabled' => true ), $feature->settings_defaults() );
			\Helix\Core\Settings::update_feature( $id, array_intersect_key( $values, $defaults ), $defaults );
		}
		$now = FeatureRegistry::is_enabled( $id );
		if ( $was !== $now ) {
			Events::emit(
				'feature.toggled',
				'info',
				/* translators: 1: feature title, 2: on/off */
				sprintf( __( '%1$s turned %2$s', 'helix' ), $feature->title(), $now ? __( 'on', 'helix' ) : __( 'off', 'helix' ) ),
				array(
					'feature' => $id,
					'enabled' => $now,
				)
			);
		}
		foreach ( FeatureRegistry::describe( true ) as $row ) {
			if ( $row['id'] === $id ) {
				return $this->ok( $row );
			}
		}
		return $this->ok( array() );
	}

	/**
	 * GET /knowledge[?code=].
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function knowledge( $request ) {
		$code = (string) $request->get_param( 'code' );
		if ( '' !== $code ) {
			$entry = Knowledge::get( $code );
			return $entry ? $this->ok( $entry ) : $this->error( 'helix_knowledge_unknown', __( 'No guide for this code.', 'helix' ), 404 );
		}
		return $this->ok( array( 'items' => array_values( Knowledge::all() ) ) );
	}

	/**
	 * GET /notifications.
	 *
	 * @return \WP_REST_Response
	 */
	public function notifications() {
		return $this->ok( Notifications::for_user( get_current_user_id() ) );
	}

	/**
	 * POST /notifications { ids?: int[], all?: bool } and /notifications/read.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function mark_read( $request ) {
		$ids = $request->get_param( 'ids' );
		$ids = is_array( $ids ) && ! $request->get_param( 'all' ) ? array_map( 'absint', $ids ) : null;
		$n   = Notifications::mark_read( get_current_user_id(), $ids );
		return $this->ok( array_merge( array( 'marked' => $n ), Notifications::for_user( get_current_user_id() ) ) );
	}

	/**
	 * GET /jobs/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function job( $request ) {
		$status = Jobs::status( (string) $request['id'] );
		return $status ? $this->ok( $status ) : $this->error( 'helix_job_unknown', __( 'Unknown job.', 'helix' ), 404 );
	}

	/**
	 * POST /jobs/<id>/tick (runs ~8 s of work while the UI is open).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function tick( $request ) {
		$status = Jobs::tick( (string) $request['id'], 8.0 );
		return $status ? $this->ok( $status ) : $this->error( 'helix_job_unknown', __( 'Unknown job.', 'helix' ), 404 );
	}

	/**
	 * POST /jobs/<id>/cancel.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel( $request ) {
		$id = (string) $request['id'];
		if ( ! Jobs::status( $id ) ) {
			return $this->error( 'helix_job_unknown', __( 'Unknown job.', 'helix' ), 404 );
		}
		Jobs::cancel( $id );
		return $this->ok( Jobs::status( $id ) );
	}

	/**
	 * GET /events.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function events( $request ) {
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = max( 1, (int) $request->get_param( 'per_page' ) );
		$since    = (string) $request->get_param( 'since' );
		$since_ts = '' !== $since ? strtotime( $since ) : false;
		$out      = Events::query(
			array(
				'type'     => sanitize_text_field( (string) $request->get_param( 'type' ) ),
				'severity' => sanitize_key( (string) $request->get_param( 'severity' ) ),
				'since'    => $since_ts ? gmdate( 'Y-m-d H:i:s', $since_ts ) : '',
				'page'     => $page,
				'per_page' => $per_page,
			)
		);
		return $this->list_response( $out['items'], $out['total'], $page, $per_page );
	}

	/**
	 * GET /me/preferences.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_prefs() {
		return $this->ok( Preferences::get( get_current_user_id() ) );
	}

	/**
	 * POST /me/preferences (partial).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function set_prefs( $request ) {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : $request->get_body_params();
		return $this->ok( Preferences::update( get_current_user_id(), is_array( $body ) ? $body : array() ) );
	}
}
