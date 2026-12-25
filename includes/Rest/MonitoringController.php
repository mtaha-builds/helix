<?php
/**
 * Monitoring routes.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Core\Schema;
use Helix\Core\Settings;
use Helix\Helpers\Json;
use Helix\Monitoring\Monitor;
use Helix\Monitoring\NotificationManager;
use Helix\Monitoring\Scheduler;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * GET /monitoring, POST /monitoring/run (re-schedules only; scans start via /scans).
 */
class MonitoringController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/monitoring',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_monitoring' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => $this->list_args(),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/monitoring/run',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reschedule' ),
					'permission_callback' => array( $this, 'permission' ),
				),
			)
		);
	}

	/**
	 * Query args: separate pagination for events and notifications.
	 *
	 * @return array
	 */
	private function list_args() {
		$int = static function ( $default, $max ) {
			return array(
				'type'              => 'integer',
				'default'           => $default,
				'minimum'           => 1,
				'maximum'           => $max,
				'sanitize_callback' => 'absint',
			);
		};
		return array(
			'events_page'            => $int( 1, 100000 ),
			'events_per_page'        => $int( 20, 100 ),
			'event_type'             => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_key',
			),
			'notifications_page'     => $int( 1, 100000 ),
			'notifications_per_page' => $int( 20, 100 ),
			'notification_status'    => array(
				'type'    => 'string',
				'default' => '',
				'enum'    => array( '', 'sent', 'failed', 'throttled' ),
			),
		);
	}

	/**
	 * GET /monitoring.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_monitoring( $request ) {
		return $this->respond( $this->payload( $request ) );
	}

	/**
	 * POST /monitoring/run — clear and re-create the schedules from the current settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function reschedule( $request ) {
		Scheduler::sync( true );
		$data                = $this->payload( $request );
		$data['rescheduled'] = true;
		return $this->respond( $data );
	}

	/**
	 * Response body.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private function payload( $request ) {
		Settings::flush();
		$next      = Scheduler::next_runs();
		$schedules = Scheduler::details();
		foreach ( array( 'daily_next', 'weekly_next', 'retention_next' ) as $key ) {
			$schedules[ $key ] = $next[ $key ] ? gmdate( 'c', (int) $next[ $key ] ) : null;
		}
		$recipients = NotificationManager::recipients();

		return array(
			'enabled'       => (bool) Settings::get( 'monitoring_enabled' ),
			'settings'      => array(
				'schedule_daily'       => (bool) Settings::get( 'schedule_daily' ),
				'schedule_weekly'      => (bool) Settings::get( 'schedule_weekly' ),
				'alert_min_severity'   => (string) Settings::get( 'alert_min_severity' ),
				'alert_throttle_hours' => (int) Settings::get( 'alert_throttle_hours' ),
				'disk_threshold_mb'    => (int) Settings::get( 'disk_threshold_mb' ),
				'db_growth_percent'    => (int) Settings::get( 'db_growth_percent' ),
				'retention_days'       => (int) Settings::get( 'retention_days' ),
				'max_snapshots'        => (int) Settings::get( 'max_snapshots' ),
				'recipients'           => $recipients,
				'recipients_default'   => '' === trim( (string) Settings::get( 'alert_emails' ) ),
			),
			'schedules'     => $schedules,
			'daily_modules' => Monitor::DAILY_MODULES,
			'last_runs'     => Monitor::last_runs(),
			'events'        => $this->events( (int) $request['events_page'], (int) $request['events_per_page'], (string) $request['event_type'] ),
			'notifications' => $this->notifications( (int) $request['notifications_page'], (int) $request['notifications_per_page'], (string) $request['notification_status'] ),
			'limitations'   => array(
				__( 'Monitoring uses WP-Cron, which runs only when the site receives visits (or a server cron calls wp-cron.php). Scheduled times are approximate, never real time.', 'helix' ),
				__( 'Alerts are emailed with wp_mail(); delivery depends on the site\'s mail configuration.', 'helix' ),
				__( 'WordPress.org update data does not flag plugin or theme security releases; only core updates raise an update alert.', 'helix' ),
			),
		);
	}

	/**
	 * Paginated events (all types: monitor, php_error, js_error …), newest first.
	 *
	 * @param int    $page     Page.
	 * @param int    $per_page Per page.
	 * @param string $type     Optional type.
	 * @return array List shape.
	 */
	private function events( $page, $per_page, $type ) {
		global $wpdb;
		$page     = max( 1, $page );
		$per_page = max( 1, min( 100, $per_page ) );
		$table    = Schema::table( 'events' );
		$where    = '' !== $type ? $wpdb->prepare( 'WHERE type = %s', $type ) : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where}" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY last_at DESC, id DESC LIMIT %d OFFSET %d", $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
		$items = array();
		foreach ( (array) $rows as $row ) {
			if ( class_exists( ErrorsController::class ) && is_callable( array( ErrorsController::class, 'prepare_event' ) ) ) {
				$item = ErrorsController::prepare_event( $row );
			} else {
				$context = Json::decode_array( isset( $row['context'] ) ? $row['context'] : '' );
				unset( $context['key'], $context['user_id'] );
				$item = array(
					'id'          => (int) $row['id'],
					'type'        => (string) $row['type'],
					'severity'    => (string) $row['severity'],
					'fingerprint' => (string) $row['fingerprint'],
					'message'     => (string) $row['message'],
					'context'     => $context,
					'count'       => (int) $row['count'],
					'first_at'    => Monitor::iso( $row['first_at'] ),
					'last_at'     => Monitor::iso( $row['last_at'] ),
				);
			}
			$item['message'] = Redactor::redact_string( (string) $item['message'] );
			$item['context'] = Redactor::redact( is_array( $item['context'] ) ? $item['context'] : array() );
			$items[]         = $item;
		}
		return $this->list_shape( $items, $total, $page, $per_page );
	}

	/**
	 * Paginated notifications.
	 *
	 * @param int    $page     Page.
	 * @param int    $per_page Per page.
	 * @param string $status   Optional status.
	 * @return array List shape.
	 */
	private function notifications( $page, $per_page, $status ) {
		$page     = max( 1, $page );
		$per_page = max( 1, min( 100, $per_page ) );
		$data     = NotificationManager::query(
			array(
				'page'     => $page,
				'per_page' => $per_page,
				'status'   => $status,
			)
		);
		return $this->list_shape( $data['items'], $data['total'], $page, $per_page );
	}

	/**
	 * { items, total, page, per_page, pages }.
	 *
	 * @param array $items    Items.
	 * @param int   $total    Total.
	 * @param int   $page     Page.
	 * @param int   $per_page Per page.
	 * @return array
	 */
	private function list_shape( array $items, $total, $page, $per_page ) {
		return array(
			'items'    => array_values( $items ),
			'total'    => (int) $total,
			'page'     => (int) $page,
			'per_page' => (int) $per_page,
			'pages'    => (int) ceil( (int) $total / max( 1, (int) $per_page ) ),
		);
	}
}
