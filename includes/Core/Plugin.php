<?php
/**
 * Plugin bootstrap.
 *
 * @package Helix
 */

namespace Helix\Core;

use Helix\Admin\Admin;
use Helix\Diagnostics\ScanManager;
use Helix\Features\FeatureRegistry;
use Helix\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Wires hooks, modules, REST controllers and optional components.
 */
final class Plugin {

	/**
	 * Singleton.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether boot() ran.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Module classes (one per category).
	 *
	 * @var string[]
	 */
	const MODULES = array(
		'Helix\\Diagnostics\\Modules\\CoreModule',
		'Helix\\Diagnostics\\Modules\\ServerModule',
		'Helix\\Diagnostics\\Modules\\PluginsModule',
		'Helix\\Diagnostics\\Modules\\ThemesModule',
		'Helix\\Diagnostics\\Modules\\DatabaseModule',
		'Helix\\Diagnostics\\Modules\\SecurityModule',
		'Helix\\Diagnostics\\Modules\\PerformanceModule',
		'Helix\\Diagnostics\\Modules\\ErrorsModule',
		'Helix\\Diagnostics\\Modules\\FilesModule',
		'Helix\\Diagnostics\\Modules\\CronModule',
		'Helix\\Diagnostics\\Modules\\RestModule',
		'Helix\\Diagnostics\\Modules\\MediaModule',
		'Helix\\Diagnostics\\Modules\\EmailModule',
		'Helix\\Diagnostics\\Modules\\ConfigModule',
		'Helix\\Diagnostics\\Modules\\CompatModule',
	);

	/**
	 * Module classes that override Module::boot() (registered hooks such as AJAX actions).
	 * Listed explicitly so normal requests do not load every module class.
	 *
	 * @var string[]
	 */
	const BOOT_MODULES = array(
		'Helix\\Diagnostics\\Modules\\RestModule',
	);

	/**
	 * REST controller classes.
	 *
	 * @var string[]
	 */
	const CONTROLLERS = array(
		'Helix\\Rest\\OverviewController',
		'Helix\\Rest\\ScansController',
		'Helix\\Rest\\ModulesController',
		'Helix\\Rest\\IssuesController',
		'Helix\\Rest\\SettingsController',
		'Helix\\Rest\\SnapshotsController',
		'Helix\\Rest\\ReportsController',
		'Helix\\Rest\\MonitoringController',
		'Helix\\Rest\\ErrorsController',
		'Helix\\Rest\\ToolsController',
		'Helix\\Rest\\PlatformController',
	);

	/**
	 * Optional components with a boot() method.
	 *
	 * @var string[]
	 */
	const COMPONENTS = array(
		'Helix\\Errors\\ErrorCatcher',
		'Helix\\Monitoring\\Monitor',
		'Helix\\Security\\SecureDownload',
		'Helix\\Security\\ShareTokens',
		'Helix\\Reports\\ReportManager',
	);

	/**
	 * Singleton accessor.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Module class list.
	 *
	 * @return string[]
	 */
	public static function module_classes() {
		return self::MODULES;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		Capabilities::register();

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'admin_init', array( Schema::class, 'maybe_upgrade' ) );
		add_action( 'wp_initialize_site', array( Schema::class, 'on_initialize_site' ), 900 );
		add_filter( 'wpmu_drop_tables', array( Schema::class, 'drop_tables_for_site' ), 10, 2 );
		add_action( 'switch_blog', array( Settings::class, 'flush' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( ScanManager::CRON_HOOK, array( $this, 'continue_scan' ) );

		if ( is_admin() ) {
			( new Admin() )->register();
		}

		foreach ( self::COMPONENTS as $class ) {
			$this->boot_component( $class );
		}

		Jobs::boot();
		Events::boot();
		FeatureRegistry::boot();

		// Module hooks (e.g. AJAX actions used by checks) are only needed on admin and admin-ajax
		// requests; admin-ajax.php fires admin_init before dispatching the action.
		add_action( 'admin_init', array( $this, 'boot_modules' ), 0 );

		/**
		 * Fires after Helix registered its hooks.
		 *
		 * @param Plugin $plugin Plugin.
		 */
		do_action( 'helix_loaded', $this );
	}

	/**
	 * Boot an optional component if it exists.
	 *
	 * @param string $class_name Class name.
	 * @return void
	 */
	private function boot_component( $class_name ) {
		$class = $class_name;
		if ( ! class_exists( $class ) || ! method_exists( $class, 'boot' ) ) {
			return;
		}
		try {
			$method = new \ReflectionMethod( $class, 'boot' );
			if ( $method->isStatic() ) {
				call_user_func( array( $class, 'boot' ) );
			} else {
				( new $class() )->boot();
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'Helix: could not boot ' . $class . ': ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Call boot() on the module classes listed in BOOT_MODULES.
	 *
	 * @return void
	 */
	public function boot_modules() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		foreach ( self::BOOT_MODULES as $class ) {
			$this->boot_module( $class );
		}
	}

	/**
	 * Call boot() on a module class that overrides Module::boot() (registers its hooks).
	 *
	 * @param string $class_name Class name.
	 * @return void
	 */
	private function boot_module( $class_name ) {
		if ( ! class_exists( $class_name ) || ! is_subclass_of( $class_name, \Helix\Diagnostics\Module::class ) ) {
			return;
		}
		try {
			$method = new \ReflectionMethod( $class_name, 'boot' );
			if ( \Helix\Diagnostics\Module::class === $method->getDeclaringClass()->getName() ) {
				return;
			}
			( new $class_name() )->boot();
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'Helix: could not boot module ' . $class_name . ': ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Load translations.
	 *
	 * @return void
	 */
	public function load_textdomain() {
		// WordPress 4.6+ auto-loads plugin translations for plugins hosted on
		// WordPress.org using the plugin slug. Calling load_plugin_textdomain()
		// here is unnecessary and can trigger "translation loaded too early"
		// warnings in recent WordPress versions, so we no longer invoke it.
	}

	/**
	 * Register REST controllers that exist.
	 *
	 * @return void
	 */
	public function register_rest_routes() {
		foreach ( self::CONTROLLERS as $class ) {
			if ( ! class_exists( $class ) ) {
				continue;
			}
			$controller = new $class();
			if ( method_exists( $controller, 'register_routes' ) ) {
				$controller->register_routes();
			}
		}
	}

	/**
	 * Cron: continue an unfinished background scan.
	 *
	 * @param int $scan_id Scan id.
	 * @return void
	 */
	public function continue_scan( $scan_id ) {
		ScanManager::continue_scan( (int) $scan_id, 20.0 );
	}
}
