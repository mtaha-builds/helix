<?php
/**
 * Plugin settings (option helix_settings).
 *
 * @package Helix
 */

namespace Helix\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Typed settings with defaults, sanitisation and validation.
 */
final class Settings {

	/**
	 * Option name.
	 */
	const OPTION = 'helix_settings';

	/**
	 * Request-level cache.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Schema: key => [ type, default, extra ].
	 *
	 * @return array
	 */
	public static function schema() {
		return array(
			'external_checks'          => array( 'bool', false ),
			'capture_php_errors'       => array( 'bool', false ),
			'capture_js_errors'        => array( 'bool', false ),
			'log_max_mb'               => array( 'int', 5, array( 1, 100 ) ),
			'retention_days'           => array( 'int', 90, array( 1, 3650 ) ),
			'max_snapshots'            => array( 'int', 50, array( 1, 1000 ) ),
			'share_links_enabled'      => array( 'bool', false ),
			'share_link_hours'         => array( 'int', 24, array( 1, 720 ) ),
			'redact_emails'            => array( 'bool', true ),
			'monitoring_enabled'       => array( 'bool', false ),
			'schedule_daily'           => array( 'bool', true ),
			'schedule_weekly'          => array( 'bool', true ),
			'alert_emails'             => array( 'emails', '' ),
			'alert_min_severity'       => array( 'enum', 'high', array( 'critical', 'high', 'medium', 'low', 'info' ) ),
			'alert_throttle_hours'     => array( 'int', 24, array( 1, 720 ) ),
			'disk_threshold_mb'        => array( 'int', 1024, array( 0, 10485760 ) ),
			'db_growth_percent'        => array( 'int', 25, array( 1, 1000 ) ),
			'delete_data_on_uninstall' => array( 'bool', false ),
			'appearance'               => array( 'enum', 'auto', array( 'auto', 'light', 'dark' ) ),
		);
	}

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		$out = array();
		foreach ( self::schema() as $key => $def ) {
			$out[ $key ] = $def[1];
		}
		return $out;
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();
			$out    = array();
			foreach ( self::schema() as $key => $def ) {
				$out[ $key ] = array_key_exists( $key, $stored ) ? self::sanitize_value( $key, $stored[ $key ], $def[1] ) : $def[1];
			}
			self::$cache = $out;
		}
		return self::$cache;
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key Key.
	 * @return mixed|null
	 */
	public static function get( $key ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * Update settings. Unknown keys are dropped; values sanitised per type.
	 *
	 * @param array $values Partial values.
	 * @return array New settings.
	 */
	public static function update( array $values ) {
		$current = self::all();
		$schema  = self::schema();
		foreach ( $values as $key => $value ) {
			if ( ! isset( $schema[ $key ] ) ) {
				continue;
			}
			$current[ $key ] = self::sanitize_value( $key, $value, $current[ $key ] );
		}
		update_option( self::OPTION, $current, false );
		self::$cache = null;
		$new         = self::all();
		/**
		 * Fires after Helix settings were saved.
		 *
		 * @param array $new New settings.
		 */
		do_action( 'helix_settings_updated', $new );
		return $new;
	}

	/**
	 * Reset the request cache (e.g. after switch_to_blog()).
	 *
	 * @return void
	 */
	public static function flush() {
		self::$cache    = null;
		self::$features = null;
	}

	/**
	 * Option holding per-feature settings: id => array.
	 */
	const FEATURES_OPTION = 'helix_features';

	/**
	 * Request cache of the features option.
	 *
	 * @var array|null
	 */
	private static $features = null;

	/**
	 * Set one core setting.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return array New settings.
	 */
	public static function set( $key, $value ) {
		return self::update( array( (string) $key => $value ) );
	}

	/**
	 * Settings of one feature merged with defaults. Stored values are coerced to the default's type.
	 *
	 * @param string $id       Feature id.
	 * @param array  $defaults Defaults (should include 'enabled').
	 * @return array
	 */
	public static function feature( $id, array $defaults = array() ) {
		if ( null === self::$features ) {
			$stored         = get_option( self::FEATURES_OPTION, array() );
			self::$features = is_array( $stored ) ? $stored : array();
		}
		$id     = sanitize_key( $id );
		$stored = isset( self::$features[ $id ] ) && is_array( self::$features[ $id ] ) ? self::$features[ $id ] : array();
		if ( ! isset( $defaults['enabled'] ) ) {
			$defaults = array( 'enabled' => true ) + $defaults;
		}
		$out = array();
		foreach ( $defaults as $key => $default ) {
			$out[ $key ] = array_key_exists( $key, $stored ) ? self::coerce( $stored[ $key ], $default ) : $default;
		}
		return $out;
	}

	/**
	 * Update one feature's settings (only keys present in $defaults are kept).
	 *
	 * @param string $id       Feature id.
	 * @param array  $values   Partial values.
	 * @param array  $defaults Defaults (should include 'enabled').
	 * @return array New feature settings.
	 */
	public static function update_feature( $id, array $values, array $defaults = array() ) {
		$id      = sanitize_key( $id );
		$current = self::feature( $id, $defaults );
		foreach ( $values as $key => $value ) {
			if ( array_key_exists( $key, $current ) ) {
				$current[ $key ] = self::coerce( $value, $current[ $key ] );
			}
		}
		$all        = get_option( self::FEATURES_OPTION, array() );
		$all        = is_array( $all ) ? $all : array();
		$all[ $id ] = $current;
		update_option( self::FEATURES_OPTION, $all, true ); // Small; read on every request by FeatureRegistry.
		self::$features = null;
		/**
		 * Fires after a feature's settings were saved.
		 *
		 * @param string $id      Feature id.
		 * @param array  $current New settings.
		 */
		do_action( 'helix_feature_settings_updated', $id, $current );
		return $current;
	}

	/**
	 * Coerce a value to the type of its default.
	 *
	 * @param mixed $value   Value.
	 * @param mixed $default Default.
	 * @return mixed
	 */
	private static function coerce( $value, $default ) {
		if ( is_bool( $default ) ) {
			return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
		}
		if ( is_int( $default ) ) {
			// Feature settings are counts, limits and durations: never negative.
			return is_numeric( $value ) ? max( 0, (int) $value ) : $default;
		}
		if ( is_float( $default ) ) {
			return is_numeric( $value ) ? (float) $value : $default;
		}
		if ( is_array( $default ) ) {
			return is_array( $value ) ? map_deep( $value, 'sanitize_text_field' ) : $default;
		}
		return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : $default;
	}

	/**
	 * Sanitise a value by schema type.
	 *
	 * @param string $key      Key.
	 * @param mixed  $value    Raw value.
	 * @param mixed  $fallback Value used when invalid.
	 * @return mixed
	 */
	public static function sanitize_value( $key, $value, $fallback ) {
		$schema = self::schema();
		if ( ! isset( $schema[ $key ] ) ) {
			return $fallback;
		}
		$def  = $schema[ $key ];
		$type = $def[0];
		switch ( $type ) {
			case 'bool':
				if ( is_string( $value ) ) {
					$value = strtolower( trim( $value ) );
					return in_array( $value, array( '1', 'true', 'yes', 'on' ), true );
				}
				return (bool) $value;
			case 'int':
				if ( ! is_numeric( $value ) ) {
					return $fallback;
				}
				$value = (int) $value;
				if ( isset( $def[2] ) ) {
					$value = max( $def[2][0], min( $def[2][1], $value ) );
				}
				return $value;
			case 'enum':
				$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
				return in_array( $value, $def[2], true ) ? $value : $fallback;
			case 'emails':
				if ( is_array( $value ) ) {
					$value = implode( ',', $value );
				}
				$parts = preg_split( '/[\s,;]+/', (string) $value );
				$valid = array();
				foreach ( (array) $parts as $part ) {
					$email = sanitize_email( $part );
					if ( '' !== $email && is_email( $email ) ) {
						$valid[] = $email;
					}
				}
				return implode( ', ', array_slice( array_unique( $valid ), 0, 20 ) );
		}
		return $fallback;
	}
}
