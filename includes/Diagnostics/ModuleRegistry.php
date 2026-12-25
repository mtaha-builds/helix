<?php
/**
 * Module registry and category table.
 *
 * @package Helix
 */

namespace Helix\Diagnostics;

use Helix\Core\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the 15 categories and the instantiated modules.
 */
final class ModuleRegistry {

	/**
	 * Category slug => default issue type.
	 *
	 * @var array
	 */
	const TYPES = array(
		'core'        => 'CMP',
		'server'      => 'CMP',
		'plugins'     => 'CMP',
		'themes'      => 'CMP',
		'database'    => 'DB',
		'security'    => 'SEC',
		'performance' => 'PRF',
		'errors'      => 'ERR',
		'files'       => 'SEC',
		'cron'        => 'BUG',
		'rest'        => 'BUG',
		'media'       => 'BUG',
		'email'       => 'BUG',
		'config'      => 'REC',
		'compat'      => 'CMP',
	);

	/**
	 * Instantiated modules keyed by slug.
	 *
	 * @var Module[]|null
	 */
	private static $modules = null;

	/**
	 * Categories: slug => [ label, description, type ].
	 *
	 * @return array
	 */
	public static function categories() {
		return array(
			'core'        => array( __( 'WordPress core', 'helix' ), __( 'Version, updates, URLs, debug settings, constants and Site Health tests.', 'helix' ) ),
			'server'      => array( __( 'Server & PHP', 'helix' ), __( 'PHP version, limits, extensions, OPcache, database server and disk.', 'helix' ) ),
			'plugins'     => array( __( 'Plugins', 'helix' ), __( 'Inventory, updates, requirements, missing files and conflicts with evidence.', 'helix' ) ),
			'themes'      => array( __( 'Themes', 'helix' ), __( 'Active and parent theme, templates, updates and theme errors.', 'helix' ) ),
			'database'    => array( __( 'Database', 'helix' ), __( 'Tables, sizes, autoloaded options, transients and orphaned data.', 'helix' ) ),
			'security'    => array( __( 'Security', 'helix' ), __( 'Configuration, users and roles, headers and malware indicators.', 'helix' ) ),
			'performance' => array( __( 'Performance', 'helix' ), __( 'Caching, response time, page weight and front-end assets.', 'helix' ) ),
			'errors'      => array( __( 'Errors & logs', 'helix' ), __( 'Debug log errors grouped by fingerprint, recovery mode and captured errors.', 'helix' ) ),
			'files'       => array( __( 'Files & permissions', 'helix' ), __( 'Writable paths, exposed sensitive files and core file integrity.', 'helix' ) ),
			'cron'        => array( __( 'Cron & scheduled tasks', 'helix' ), __( 'Overdue, duplicate and orphaned events and WP-Cron reachability.', 'helix' ) ),
			'rest'        => array( __( 'REST API & integrations', 'helix' ), __( 'REST and AJAX availability, routes and external connectivity.', 'helix' ) ),
			'media'       => array( __( 'Media & storage', 'helix' ), __( 'Uploads directory, missing files, large media and disk usage.', 'helix' ) ),
			'email'       => array( __( 'Email & communication', 'helix' ), __( 'Mail configuration, sender domain and DNS records.', 'helix' ) ),
			'config'      => array( __( 'Site configuration', 'helix' ), __( 'Visibility, permalinks, timezone, registration and comment settings.', 'helix' ) ),
			'compat'      => array( __( 'Compatibility & dependencies', 'helix' ), __( 'PHP and WordPress requirements, tested-up-to and dependencies.', 'helix' ) ),
		);
	}

	/**
	 * Category slugs.
	 *
	 * @return string[]
	 */
	public static function category_slugs() {
		return array_keys( self::TYPES );
	}

	/**
	 * Translated category label.
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	public static function category_label( $slug ) {
		$cats = self::categories();
		return isset( $cats[ $slug ] ) ? $cats[ $slug ][0] : (string) $slug;
	}

	/**
	 * Translated category description.
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	public static function category_description( $slug ) {
		$cats = self::categories();
		return isset( $cats[ $slug ] ) ? $cats[ $slug ][1] : '';
	}

	/**
	 * Default issue type for a category.
	 *
	 * @param string $category Category.
	 * @return string
	 */
	public static function default_type( $category ) {
		return isset( self::TYPES[ $category ] ) ? self::TYPES[ $category ] : 'BUG';
	}

	/**
	 * Module class names (filterable via helix_modules).
	 *
	 * @return string[]
	 */
	public static function classes() {
		$classes = Plugin::module_classes();
		/**
		 * Filters the module class list.
		 *
		 * @param string[] $classes Fully qualified class names.
		 */
		$classes = apply_filters( 'helix_modules', $classes );
		return array_values( array_unique( array_filter( (array) $classes, 'is_string' ) ) );
	}

	/**
	 * All available modules keyed by slug, in category order.
	 *
	 * @return Module[]
	 */
	public static function all() {
		if ( null !== self::$modules ) {
			return self::$modules;
		}
		$found = array();
		foreach ( self::classes() as $class ) {
			if ( ! class_exists( $class ) || ! is_subclass_of( $class, Module::class ) ) {
				continue;
			}
			try {
				$module = new $class();
				$slug   = sanitize_key( $module->slug() );
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( '' !== $slug && ! isset( $found[ $slug ] ) ) {
				$found[ $slug ] = $module;
			}
		}
		// Modules contributed by enabled features (instances).
		foreach ( \Helix\Features\FeatureRegistry::modules() as $module ) {
			try {
				$slug = sanitize_key( $module->slug() );
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( '' !== $slug && ! isset( $found[ $slug ] ) ) {
				$found[ $slug ] = $module;
			}
		}
		// Category order first, extra (filtered) modules afterwards.
		$ordered = array();
		foreach ( self::category_slugs() as $slug ) {
			if ( isset( $found[ $slug ] ) ) {
				$ordered[ $slug ] = $found[ $slug ];
				unset( $found[ $slug ] );
			}
		}
		self::$modules = $ordered + $found;
		return self::$modules;
	}

	/**
	 * Reset the instance cache (tests, filter changes).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$modules = null;
	}

	/**
	 * One module.
	 *
	 * @param string $slug Slug.
	 * @return Module|null
	 */
	public static function get( $slug ) {
		$all = self::all();
		return isset( $all[ $slug ] ) ? $all[ $slug ] : null;
	}

	/**
	 * Available module slugs.
	 *
	 * @return string[]
	 */
	public static function slugs() {
		return array_keys( self::all() );
	}

	/**
	 * Label of a module or category.
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	public static function label( $slug ) {
		$module = self::get( $slug );
		if ( $module ) {
			try {
				return $module->label();
			} catch ( \Throwable $e ) {
				return self::category_label( $slug );
			}
		}
		return self::category_label( $slug );
	}

	/**
	 * Checks of a module (safe).
	 *
	 * @param string $slug Slug.
	 * @return array check => title
	 */
	public static function checks( $slug ) {
		$module = self::get( $slug );
		if ( ! $module ) {
			return array();
		}
		try {
			$checks = $module->checks();
		} catch ( \Throwable $e ) {
			return array();
		}
		return is_array( $checks ) ? $checks : array();
	}

	/**
	 * Modules for the REST /modules shape.
	 *
	 * @return array
	 */
	public static function describe() {
		$out = array();
		foreach ( self::all() as $slug => $module ) {
			$checks = array();
			foreach ( self::checks( $slug ) as $check => $title ) {
				$checks[] = array(
					'slug'  => (string) $check,
					'title' => (string) $title,
				);
			}
			try {
				$label       = $module->label();
				$description = $module->description();
			} catch ( \Throwable $e ) {
				$label       = self::category_label( $slug );
				$description = self::category_description( $slug );
			}
			$out[] = array(
				'slug'        => $slug,
				'label'       => $label,
				'description' => $description,
				'checks'      => $checks,
			);
		}
		return $out;
	}
}
