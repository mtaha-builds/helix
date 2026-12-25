<?php
/**
 * Optional UptimeRobot integration with the owner's own API key (API v2).
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

defined( 'ABSPATH' ) || exit;

/**
 * Reads monitors, uptime ratios, response times and down/up logs; can create a monitor.
 * Only the API key and the monitored address are sent to UptimeRobot.
 */
final class Robot {

	/**
	 * API base.
	 */
	const API = 'https://api.uptimerobot.com/v2/';

	/**
	 * Sync state option.
	 */
	const STATE = 'helix_uptime_robot_state';

	/**
	 * Call the API.
	 *
	 * @param string $method Method (getMonitors, newMonitor, getAccountDetails).
	 * @param array  $params Params.
	 * @param string $key    API key (default: stored).
	 * @return array|\WP_Error Decoded body.
	 */
	public static function call( $method, array $params = array(), $key = '' ) {
		$key = '' !== $key ? $key : Vault::get( 'robot_key' );
		if ( '' === $key ) {
			return new \WP_Error( 'helix_uptime_robot_key', __( 'Add your UptimeRobot API key first.', 'helix' ), array( 'status' => 400 ) );
		}
		$res = wp_remote_post(
			self::API . rawurlencode( $method ),
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type'  => 'application/x-www-form-urlencoded',
					'Cache-Control' => 'no-cache',
				),
				'body'    => array_merge(
					$params,
					array(
						'api_key' => $key,
						'format'  => 'json',
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'helix_uptime_robot_http', __( 'UptimeRobot could not be reached from this server.', 'helix' ), array( 'status' => 502 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 429 === $code ) {
			return new \WP_Error( 'helix_uptime_robot_rate', __( 'UptimeRobot rate limit reached. Helix will try again in a few minutes.', 'helix' ), array( 'status' => 429 ) );
		}
		if ( ! is_array( $body ) || ! isset( $body['stat'] ) ) {
			return new \WP_Error( 'helix_uptime_robot_bad', __( 'UptimeRobot sent an answer Helix could not read.', 'helix' ), array( 'status' => 502 ) );
		}
		if ( 'ok' !== $body['stat'] ) {
			$msg = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : __( 'UptimeRobot refused the request.', 'helix' );
			return new \WP_Error( 'helix_uptime_robot_error', Logic::clip( wp_strip_all_tags( $msg ), 200 ), array( 'status' => 400 ) );
		}
		return $body;
	}

	/**
	 * Check a key without storing it.
	 *
	 * @param string $key Key.
	 * @return array|\WP_Error { email, monitor_limit, monitor_interval, up, down, paused }
	 */
	public static function verify( $key ) {
		$body = self::call( 'getAccountDetails', array(), $key );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$a = isset( $body['account'] ) && is_array( $body['account'] ) ? $body['account'] : array();
		return array(
			'monitor_limit'    => isset( $a['monitor_limit'] ) ? (int) $a['monitor_limit'] : null,
			'monitor_interval' => isset( $a['monitor_interval'] ) ? (int) $a['monitor_interval'] : null,
			'up'               => isset( $a['up_monitors'] ) ? (int) $a['up_monitors'] : null,
			'down'             => isset( $a['down_monitors'] ) ? (int) $a['down_monitors'] : null,
		);
	}

	/**
	 * Create an HTTP(s) monitor in the owner's UptimeRobot account.
	 *
	 * @param string $url      URL.
	 * @param string $name     Friendly name.
	 * @param int    $interval Seconds (free plans: 300 minimum).
	 * @return int|\WP_Error UptimeRobot monitor id.
	 */
	public static function create( $url, $name, $interval = 300 ) {
		$body = self::call(
			'newMonitor',
			array(
				'type'          => 1,
				'url'           => $url,
				'friendly_name' => Logic::clip( '' !== $name ? $name : (string) wp_parse_url( $url, PHP_URL_HOST ), 90 ),
				'interval'      => max( 60, (int) $interval ),
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return isset( $body['monitor']['id'] ) ? (int) $body['monitor']['id'] : new \WP_Error( 'helix_uptime_robot_bad', __( 'UptimeRobot did not return the new monitor.', 'helix' ), array( 'status' => 502 ) );
	}

	/**
	 * Sync every UptimeRobot monitor into Helix (status, ratios, response times, incidents).
	 *
	 * @param array $settings Feature settings.
	 * @return array|\WP_Error { monitors, incidents, changes: [ [ monitor, incident, kind ] ] }
	 */
	public static function sync( array $settings ) {
		$state = get_option( self::STATE, array() );
		$state = is_array( $state ) ? $state : array();
		$body  = self::call(
			'getMonitors',
			array(
				'logs'                  => 1,
				'logs_limit'            => 20,
				'response_times'        => 1,
				'response_times_limit'  => 24,
				'custom_uptime_ratios'  => '1-7-30-90',
				'ssl'                   => 1,
				'limit'                 => 50,
			)
		);
		$state['last_sync'] = time();
		if ( is_wp_error( $body ) ) {
			$state['error'] = $body->get_error_message();
			update_option( self::STATE, $state, false );
			return $body;
		}
		$state['error'] = '';
		$seen           = array();
		$changes        = array();
		$incidents      = 0;
		foreach ( (array) ( isset( $body['monitors'] ) ? $body['monitors'] : array() ) as $rm ) {
			if ( ! is_array( $rm ) || empty( $rm['id'] ) ) {
				continue;
			}
			$rid    = (int) $rm['id'];
			$seen[] = $rid;
			$status = Logic::robot_status( isset( $rm['status'] ) ? (int) $rm['status'] : 1 );
			$spark  = array();
			foreach ( array_reverse( (array) ( isset( $rm['response_times'] ) ? $rm['response_times'] : array() ) ) as $rt ) {
				if ( isset( $rt['value'] ) ) {
					$spark[] = (int) $rt['value'];
				}
			}
			$ssl_exp = 0;
			if ( isset( $rm['ssl']['expires'] ) && is_numeric( $rm['ssl']['expires'] ) ) {
				$ssl_exp = (int) $rm['ssl']['expires'];
			}
			$meta = array(
				'ratios'   => Logic::robot_ratios( isset( $rm['custom_uptime_ratio'] ) ? (string) $rm['custom_uptime_ratio'] : '' ),
				'spark'    => array_slice( $spark, -24 ),
				'interval' => isset( $rm['interval'] ) ? (int) $rm['interval'] : null,
				'type'     => isset( $rm['type'] ) ? (int) $rm['type'] : 1,
			);
			$data = array(
				'name'         => Logic::clip( isset( $rm['friendly_name'] ) ? sanitize_text_field( (string) $rm['friendly_name'] ) : '', 190 ),
				'url'          => esc_url_raw( isset( $rm['url'] ) ? (string) $rm['url'] : '' ),
				'last_ms'      => isset( $rm['average_response_time'] ) ? (int) round( (float) $rm['average_response_time'] ) : 0,
				'meta'         => wp_json_encode( $meta ),
				'last_check_at' => Repo::now(),
				'interval_min' => isset( $rm['interval'] ) ? max( 1, (int) round( (int) $rm['interval'] / 60 ) ) : 5,
			);
			if ( $ssl_exp > 0 ) {
				$data['ssl_expires_at'] = Repo::now( $ssl_exp );
				$data['ssl_checked_at'] = Repo::now();
			}
			$existing = Repo::find_by( 'robot_id', $rid );
			if ( ! $existing ) {
				$id = Repo::insert_monitor(
					array_merge(
						$data,
						array(
							'source'   => 'robot',
							'robot_id' => $rid,
							'status'   => $status,
						)
					)
				);
				if ( ! $id ) {
					continue;
				}
				$existing = Repo::monitor( $id );
				$prev     = 'new';
			} else {
				$prev = (string) $existing['status'];
				Repo::update_monitor( (int) $existing['id'], array_merge( $data, array( 'status' => $status ) ) );
				$existing = Repo::monitor( (int) $existing['id'] );
			}
			// Incidents from down logs.
			foreach ( Logic::robot_incidents( (array) ( isset( $rm['logs'] ) ? $rm['logs'] : array() ), $status, time() ) as $inc ) {
				$row = Repo::incident_by_ext( (int) $existing['id'], 'ur' . $inc['log_id'] );
				if ( ! $row ) {
					$iid = Repo::open_incident(
						array(
							'monitor_id'     => (int) $existing['id'],
							'started_at'     => Repo::now( $inc['start'] ),
							'ended_at'       => null === $inc['end'] ? null : Repo::now( $inc['end'] ),
							'duration_s'     => null === $inc['end'] ? 0 : max( 0, $inc['end'] - $inc['start'] ),
							'cause'          => $inc['code'] >= 500 ? 'http_5xx' : ( $inc['code'] >= 400 ? 'http_4xx' : 'error' ),
							'detail'         => $inc['detail'],
							'code'           => $inc['code'],
							'source'         => 'robot',
							'ext_id'         => 'ur' . $inc['log_id'],
							// History imported on first sync, and outages that already ended between
							// two syncs, are recorded but not alerted (UptimeRobot alerted on its own).
							'alert_state'    => ( 'new' === $prev || null !== $inc['end'] ) ? 'none' : 'pending',
							'recovery_state' => 'none',
						)
					);
					++$incidents;
					if ( $iid && 'new' !== $prev && null === $inc['end'] ) {
						$changes[] = array( (int) $existing['id'], $iid, 'down' );
					}
				} elseif ( empty( $row['ended_at'] ) && null !== $inc['end'] ) {
					Repo::update_incident(
						(int) $row['id'],
						array(
							'ended_at'   => Repo::now( $inc['end'] ),
							'duration_s' => max( 0, $inc['end'] - $inc['start'] ),
						)
					);
					$changes[] = array( (int) $existing['id'], (int) $row['id'], 'up' );
				}
			}
		}
		// Monitors removed in UptimeRobot are removed here too (with their history), but only
		// when the answer was complete (accounts with more than 50 monitors are paginated).
		$total    = isset( $body['pagination']['total'] ) ? (int) $body['pagination']['total'] : count( $seen );
		$complete = $total <= count( $seen );
		foreach ( $complete ? Repo::monitors( array( 'source' => 'robot' ) ) : array() as $m ) {
			if ( ! in_array( (int) $m['robot_id'], $seen, true ) ) {
				Repo::delete_monitor( (int) $m['id'] );
			}
		}
		$state['monitors'] = count( $seen );
		update_option( self::STATE, $state, false );
		return array(
			'monitors'  => count( $seen ),
			'incidents' => $incidents,
			'changes'   => $changes,
		);
	}

	/**
	 * Public state for the UI.
	 *
	 * @return array configured, last_sync (ISO|null), error, monitors
	 */
	public static function state() {
		$state = get_option( self::STATE, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'configured' => '' !== Vault::get( 'robot_key' ),
			'last_sync'  => ! empty( $state['last_sync'] ) ? gmdate( 'c', (int) $state['last_sync'] ) : null,
			'error'      => isset( $state['error'] ) ? (string) $state['error'] : '',
			'monitors'   => isset( $state['monitors'] ) ? (int) $state['monitors'] : 0,
		);
	}
}
