<?php
/**
 * Settings routes.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * GET /settings, POST /settings.
 */
class SettingsController extends RestController {

	/**
	 * Scheduler class (built by the monitoring component; optional).
	 */
	const SCHEDULER = 'Helix\\Monitoring\\Scheduler';

	/**
	 * Read-only keys the UI may echo back; ignored on save.
	 *
	 * @var string[]
	 */
	const READ_ONLY = array( 'schedules' );

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => $this->setting_args(),
				),
			)
		);
	}

	/**
	 * REST arg schema for every setting, derived from Core\Settings::schema().
	 *
	 * No defaults: only keys present in the request are saved.
	 *
	 * @return array
	 */
	public function setting_args() {
		$args = array();
		foreach ( Settings::schema() as $key => $def ) {
			$type = $def[0];
			$arg  = array(
				'required'          => false,
				'validate_callback' => array( $this, 'validate_setting' ),
				'sanitize_callback' => array( $this, 'sanitize_setting' ),
			);
			switch ( $type ) {
				case 'bool':
					$arg['type'] = 'boolean';
					break;
				case 'int':
					$arg['type'] = 'integer';
					if ( isset( $def[2] ) ) {
						$arg['minimum'] = (int) $def[2][0];
						$arg['maximum'] = (int) $def[2][1];
					}
					break;
				case 'enum':
					$arg['type'] = 'string';
					$arg['enum'] = $def[2];
					break;
				case 'emails':
					$arg['type']      = array( 'string', 'array' );
					$arg['items']     = array( 'type' => 'string' );
					$arg['maxLength'] = 2000;
					break;
				default:
					$arg['type'] = 'string';
			}
			$arg['description'] = $this->describe( $key );
			$args[ $key ]       = $arg;
		}
		return $args;
	}

	/**
	 * Short description per setting (REST schema).
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private function describe( $key ) {
		$map = array(
			'external_checks'          => __( 'Allow external reference checks (core checksums, wordpress.org info, DNS).', 'helix' ),
			'capture_php_errors'       => __( 'Capture future PHP errors into the events table.', 'helix' ),
			'capture_js_errors'        => __( 'Capture browser JavaScript errors for administrators.', 'helix' ),
			'log_max_mb'               => __( 'Maximum megabytes read from the end of each log.', 'helix' ),
			'retention_days'           => __( 'Days to keep snapshots and events.', 'helix' ),
			'max_snapshots'            => __( 'Maximum number of snapshots kept.', 'helix' ),
			'share_links_enabled'      => __( 'Allow expiring share links for reports.', 'helix' ),
			'share_link_hours'         => __( 'Share link lifetime in hours.', 'helix' ),
			'redact_emails'            => __( 'Mask email addresses in exports.', 'helix' ),
			'monitoring_enabled'       => __( 'Enable scheduled monitoring.', 'helix' ),
			'schedule_daily'           => __( 'Run the daily light scan.', 'helix' ),
			'schedule_weekly'          => __( 'Run the weekly full scan.', 'helix' ),
			'alert_emails'             => __( 'Alert recipients (comma list; empty = admin email).', 'helix' ),
			'alert_min_severity'       => __( 'Minimum severity that triggers an alert.', 'helix' ),
			'alert_throttle_hours'     => __( 'Hours before the same alert can be sent again.', 'helix' ),
			'disk_threshold_mb'        => __( 'Free disk space threshold in MB.', 'helix' ),
			'db_growth_percent'        => __( 'Database growth percentage that triggers an alert.', 'helix' ),
			'delete_data_on_uninstall' => __( 'Delete all Helix data when the plugin is uninstalled.', 'helix' ),
		);
		return isset( $map[ $key ] ) ? $map[ $key ] : $key;
	}

	/**
	 * Strict validation of one setting value. Invalid values are rejected (400), never clamped.
	 *
	 * @param mixed            $value   Value.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Setting key.
	 * @return true|\WP_Error
	 */
	public function validate_setting( $value, $request, $param ) {
		$schema = Settings::schema();
		if ( ! isset( $schema[ $param ] ) ) {
			return true;
		}
		$def = $schema[ $param ];
		switch ( $def[0] ) {
			case 'bool':
				if ( is_bool( $value ) || 0 === $value || 1 === $value ) {
					return true;
				}
				if ( is_string( $value ) && in_array( strtolower( trim( $value ) ), array( '0', '1', 'true', 'false', 'yes', 'no', 'on', 'off', '' ), true ) ) {
					return true;
				}
				/* translators: %s: setting key */
				return $this->invalid( $param, sprintf( __( '%s must be true or false.', 'helix' ), $param ) );
			case 'int':
				if ( is_bool( $value ) || is_array( $value ) || ! is_numeric( $value ) || trim( (string) $value ) !== (string) (int) $value ) {
					/* translators: %s: setting key */
					return $this->invalid( $param, sprintf( __( '%s must be a whole number.', 'helix' ), $param ) );
				}
				if ( isset( $def[2] ) && ( (int) $value < $def[2][0] || (int) $value > $def[2][1] ) ) {
					/* translators: 1: setting key, 2: minimum, 3: maximum */
					return $this->invalid( $param, sprintf( __( '%1$s must be between %2$d and %3$d.', 'helix' ), $param, $def[2][0], $def[2][1] ) );
				}
				return true;
			case 'enum':
				if ( is_string( $value ) && in_array( strtolower( trim( $value ) ), $def[2], true ) ) {
					return true;
				}
				/* translators: 1: setting key, 2: allowed values */
				return $this->invalid( $param, sprintf( __( '%1$s must be one of: %2$s.', 'helix' ), $param, implode( ', ', $def[2] ) ) );
			case 'emails':
				if ( is_array( $value ) ) {
					foreach ( $value as $item ) {
						if ( ! is_string( $item ) ) {
							return $this->invalid( $param, __( 'Alert recipients must be email addresses.', 'helix' ) );
						}
					}
					$value = implode( ',', $value );
				}
				if ( ! is_string( $value ) || strlen( $value ) > 2000 ) {
					return $this->invalid( $param, __( 'Alert recipients must be a comma-separated list of email addresses.', 'helix' ) );
				}
				$parts   = array_filter( array_map( 'trim', (array) preg_split( '/[\s,;]+/', $value ) ), 'strlen' );
				$invalid = array();
				foreach ( $parts as $part ) {
					if ( ! is_email( $part ) ) {
						$invalid[] = sanitize_text_field( $part );
					}
				}
				if ( $invalid ) {
					/* translators: %s: invalid addresses */
					return $this->invalid( $param, sprintf( __( 'Invalid email address: %s', 'helix' ), implode( ', ', array_slice( $invalid, 0, 5 ) ) ) );
				}
				if ( count( array_unique( $parts ) ) > 20 ) {
					return $this->invalid( $param, __( 'At most 20 alert recipients are allowed.', 'helix' ) );
				}
				return true;
		}
		return true;
	}

	/**
	 * Sanitise one setting via Core\Settings.
	 *
	 * @param mixed            $value   Value.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Setting key.
	 * @return mixed
	 */
	public function sanitize_setting( $value, $request, $param ) {
		return Settings::sanitize_value( $param, $value, Settings::get( $param ) );
	}

	/**
	 * Validation error.
	 *
	 * @param string $param   Key.
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private function invalid( $param, $message ) {
		return new \WP_Error(
			'rest_invalid_param',
			$message,
			array(
				'status' => 400,
				'params' => array( $param => $message ),
			)
		);
	}

	/**
	 * GET /settings.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_settings() {
		return $this->respond( $this->payload() );
	}

	/**
	 * POST /settings — partial update; unknown keys are ignored.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_settings( $request ) {
		$json = $request->get_json_params();
		$body = $request->get_body_params();
		$sent = array_merge( is_array( $body ) ? $body : array(), is_array( $json ) ? $json : array() );

		$values = array();
		foreach ( array_keys( Settings::schema() ) as $key ) {
			if ( array_key_exists( $key, $sent ) ) {
				$values[ $key ] = $request->get_param( $key );
			}
		}
		if ( empty( $values ) ) {
			$unknown = array_diff( array_keys( $sent ), self::READ_ONLY );
			if ( $unknown ) {
				return new \WP_Error( 'rest_invalid_param', __( 'No known settings were provided.', 'helix' ), array( 'status' => 400 ) );
			}
			return $this->respond( $this->payload() );
		}
		Settings::update( $values );
		return $this->respond( $this->payload() );
	}

	/**
	 * Settings object + schedules.
	 *
	 * @return array
	 */
	private function payload() {
		Settings::flush();
		$out              = Settings::all();
		$out['schedules'] = $this->schedules();
		return $out;
	}

	/**
	 * Next run times of the monitoring schedules (ISO 8601 UTC or null).
	 *
	 * Uses Monitoring\Scheduler when it is available; otherwise looks for the plugin's own
	 * daily/weekly cron hooks. Null means not scheduled.
	 *
	 * @return array { daily_next, weekly_next }
	 */
	private function schedules() {
		$out   = array(
			'daily_next'  => null,
			'weekly_next' => null,
		);
		$class = self::SCHEDULER;
		if ( class_exists( $class ) ) {
			foreach ( array( 'next_runs', 'schedules', 'next' ) as $method ) {
				if ( is_callable( array( $class, $method ) ) ) {
					try {
						$ref = new \ReflectionMethod( $class, $method );
						if ( $ref->isStatic() && 0 === $ref->getNumberOfRequiredParameters() ) {
							$data = call_user_func( array( $class, $method ) );
							if ( is_array( $data ) && ( array_key_exists( 'daily_next', $data ) || array_key_exists( 'weekly_next', $data ) ) ) {
								foreach ( array( 'daily_next', 'weekly_next' ) as $k ) {
									$out[ $k ] = isset( $data[ $k ] ) ? $this->to_iso( $data[ $k ] ) : null;
								}
								return $out;
							}
						}
					} catch ( \Throwable $e ) {
						break;
					}
				}
			}
			$hooks = array();
			if ( defined( $class . '::DAILY_HOOK' ) ) {
				$hooks['daily_next'] = constant( $class . '::DAILY_HOOK' );
			}
			if ( defined( $class . '::WEEKLY_HOOK' ) ) {
				$hooks['weekly_next'] = constant( $class . '::WEEKLY_HOOK' );
			}
			foreach ( $hooks as $k => $hook ) {
				$ts        = is_string( $hook ) ? wp_next_scheduled( $hook ) : false;
				$out[ $k ] = $ts ? gmdate( 'c', (int) $ts ) : null;
			}
			if ( $hooks ) {
				return $out;
			}
		}
		// Fallback: the plugin's own helix_* daily/weekly events.
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		foreach ( (array) $crons as $ts => $events ) {
			foreach ( (array) $events as $hook => $unused ) {
				if ( 0 !== strpos( (string) $hook, 'helix_' ) ) {
					continue;
				}
				if ( false !== strpos( $hook, 'daily' ) && null === $out['daily_next'] ) {
					$out['daily_next'] = gmdate( 'c', (int) $ts );
				} elseif ( false !== strpos( $hook, 'weekly' ) && null === $out['weekly_next'] ) {
					$out['weekly_next'] = gmdate( 'c', (int) $ts );
				}
			}
		}
		return $out;
	}

	/**
	 * Normalise a timestamp / datetime to ISO 8601 UTC.
	 *
	 * @param mixed $value Unix timestamp, ISO string or UTC 'Y-m-d H:i:s'.
	 * @return string|null
	 */
	private function to_iso( $value ) {
		if ( empty( $value ) ) {
			return null;
		}
		if ( is_numeric( $value ) ) {
			return gmdate( 'c', (int) $value );
		}
		$ts = strtotime( (string) $value . ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $value ) ? ' UTC' : '' ) );
		return false === $ts ? null : gmdate( 'c', $ts );
	}
}
