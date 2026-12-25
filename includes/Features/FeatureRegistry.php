<?php
/**
 * Feature discovery, isolation and schema management.
 *
 * @package Helix
 */

namespace Helix\Features;

use Helix\Core\Settings;
use Helix\Knowledge\Registry as Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Discovers includes/Features/<Studly>/Feature.php (folders starting with "_" are skipped),
 * runs dbDelta when a feature schema changes, registers enabled features and merges their
 * modules() and knowledge(). A feature that throws is caught, logged and skipped.
 */
final class FeatureRegistry {

	/**
	 * Option holding the md5 of all feature schemas last applied.
	 */
	const SCHEMA_OPTION = 'helix_features_schema';

	/**
	 * Features keyed by id.
	 *
	 * @var Feature[]|null
	 */
	private static $features = null;

	/**
	 * Errors keyed by folder/id.
	 *
	 * @var string[]
	 */
	private static $errors = array();

	/**
	 * Whether boot() ran.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Extra directories to scan (tests). Filter: helix_feature_dirs.
	 *
	 * @return string[]
	 */
	private static function dirs() {
		$dirs = array( HELIX_DIR . 'includes/Features' );
		/**
		 * Filters directories scanned for <Studly>/Feature.php.
		 *
		 * @param string[] $dirs Absolute directories.
		 */
		return (array) apply_filters( 'helix_feature_dirs', $dirs );
	}

	/**
	 * Discover and instantiate every feature (enabled or not).
	 *
	 * @return Feature[]
	 */
	public static function all() {
		if ( null !== self::$features ) {
			return self::$features;
		}
		self::$features = array();
		foreach ( self::dirs() as $dir ) {
			$files = glob( trailingslashit( $dir ) . '*/Feature.php' );
			if ( ! is_array( $files ) ) {
				continue;
			}
			sort( $files );
			foreach ( $files as $file ) {
				$folder = basename( dirname( $file ) );
				if ( '' === $folder || '_' === $folder[0] || ! preg_match( '/^[A-Za-z][A-Za-z0-9]*$/', $folder ) ) {
					continue;
				}
				$class = 'Helix\\Features\\' . $folder . '\\Feature';
				try {
					if ( ! class_exists( $class, false ) ) {
						require_once $file;
					}
					if ( ! class_exists( $class, false ) || ! is_subclass_of( $class, Feature::class ) ) {
						continue;
					}
					$feature = new $class();
					$id      = sanitize_key( (string) $feature->id() );
					if ( '' === $id || isset( self::$features[ $id ] ) ) {
						continue;
					}
					self::$features[ $id ] = $feature;
				} catch ( \Throwable $e ) {
					self::fail( $folder, $e );
				}
			}
		}
		return self::$features;
	}

	/**
	 * One feature.
	 *
	 * @param string $id Id.
	 * @return Feature|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Whether a feature is enabled (features.<id>.enabled, default true; filter helix_feature_enabled).
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public static function is_enabled( $id ) {
		$settings = Settings::feature( $id, array( 'enabled' => true ) );
		/**
		 * Filters whether a Helix feature is enabled.
		 *
		 * @param bool   $enabled Enabled.
		 * @param string $id      Feature id.
		 */
		return (bool) apply_filters( 'helix_feature_enabled', ! empty( $settings['enabled'] ), $id );
	}

	/**
	 * Enabled features.
	 *
	 * @return Feature[]
	 */
	public static function enabled() {
		$out = array();
		foreach ( self::all() as $id => $feature ) {
			if ( self::is_enabled( $id ) && ! isset( self::$errors[ $id ] ) ) {
				$out[ $id ] = $feature;
			}
		}
		return $out;
	}

	/**
	 * Boot: register enabled features and their knowledge. Called on plugins_loaded.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		foreach ( self::enabled() as $id => $feature ) {
			try {
				$feature->register();
			} catch ( \Throwable $e ) {
				self::fail( $id, $e );
			}
		}
		add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
	}

	/**
	 * Knowledge entries of enabled features into the Knowledge registry (lazy, once).
	 *
	 * @return void
	 */
	public static function load_knowledge() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		foreach ( self::enabled() as $id => $feature ) {
			try {
				foreach ( (array) $feature->knowledge() as $code => $entry ) {
					if ( is_array( $entry ) ) {
						Knowledge::add( (string) $code, $entry );
					}
				}
			} catch ( \Throwable $e ) {
				self::fail( $id, $e );
			}
		}
	}

	/**
	 * Diagnostics modules contributed by enabled features.
	 *
	 * @return \Helix\Diagnostics\Module[]
	 */
	public static function modules() {
		$out = array();
		foreach ( self::enabled() as $id => $feature ) {
			try {
				foreach ( (array) $feature->modules() as $module ) {
					if ( $module instanceof \Helix\Diagnostics\Module ) {
						$out[] = $module;
					}
				}
			} catch ( \Throwable $e ) {
				self::fail( $id, $e );
			}
		}
		return $out;
	}

	/**
	 * CREATE TABLE statements of every feature with tokens replaced.
	 *
	 * @return string[]
	 */
	public static function schema_sql() {
		global $wpdb;
		$sql = array();
		foreach ( self::all() as $id => $feature ) {
			try {
				foreach ( (array) $feature->schema() as $statement ) {
					$sql[] = str_replace(
						array( '{prefix}', '{charset}' ),
						array( $wpdb->prefix . 'hlx_', $wpdb->get_charset_collate() ),
						(string) $statement
					);
				}
			} catch ( \Throwable $e ) {
				self::fail( $id, $e );
			}
		}
		return $sql;
	}

	/**
	 * Feature table names (parsed from CREATE TABLE statements), for uninstall/multisite drop.
	 *
	 * @return string[]
	 */
	public static function tables() {
		$out = array();
		foreach ( self::schema_sql() as $statement ) {
			if ( preg_match( '/CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $statement, $m ) ) {
				$out[] = $m[1];
			}
		}
		return $out;
	}

	/**
	 * dbDelta when the combined feature schema changed.
	 *
	 * @param bool $force Force.
	 * @return void
	 */
	public static function maybe_install( $force = false ) {
		$sql  = self::schema_sql();
		$hash = md5( HELIX_DB_VERSION . '|' . implode( "\n", $sql ) );
		if ( ! $force && get_option( self::SCHEMA_OPTION ) === $hash ) {
			return;
		}
		if ( $sql ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			foreach ( $sql as $statement ) {
				dbDelta( $statement );
			}
		}
		update_option( self::SCHEMA_OPTION, $hash, false );
	}

	/**
	 * Describe features for REST / window.helixData.
	 *
	 * @param bool $with_settings Include settings.
	 * @return array
	 */
	public static function describe( $with_settings = false ) {
		$out = array();
		foreach ( self::all() as $id => $feature ) {
			$tier = (string) $feature->tier();
			$row  = array(
				'id'          => $id,
				'title'       => (string) $feature->title(),
				'tier'        => in_array( $tier, array( 'core', 'early-access' ), true ) ? $tier : 'core',
				'description' => (string) $feature->description(),
				'enabled'     => self::is_enabled( $id ),
				'error'       => isset( self::$errors[ $id ] ) ? self::$errors[ $id ] : '',
			);
			if ( $with_settings ) {
				$row['settings'] = $feature instanceof BaseFeature ? $feature->settings() : Settings::feature( $id, array_merge( array( 'enabled' => true ), $feature->settings_defaults() ) );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Errors so far.
	 *
	 * @return string[]
	 */
	public static function errors() {
		return self::$errors;
	}

	/**
	 * Reset caches (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$features = null;
		self::$errors   = array();
		self::$booted   = false;
	}

	/**
	 * Record a failing feature.
	 *
	 * @param string     $id Id or folder.
	 * @param \Throwable $e  Error.
	 * @return void
	 */
	private static function fail( $id, $e ) {
		self::$errors[ sanitize_key( $id ) ] = $e->getMessage();
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Helix feature ' . $id . ' failed: ' . $e->getMessage() );
		}
	}
}
