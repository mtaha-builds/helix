<?php
/**
 * Attribute hook callbacks and REST handlers to the plugin, theme or core file that defines them.
 *
 * Shared by the Cron, REST and Email modules.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Cron;

defined( 'ABSPATH' ) || exit;

use Helix\Helpers\Environment;

/**
 * Read-only inspection of $wp_filter callbacks with Reflection.
 */
class CallbackInspector {

	/**
	 * Memo: plugin directory/file slug => plugin name.
	 *
	 * @var array|null
	 */
	private static $plugin_names = null;

	/**
	 * Memo: callback id => component.
	 *
	 * @var array
	 */
	private static $memo = array();

	/**
	 * Human-readable name of a callback (no arguments, no object dumps).
	 *
	 * @param mixed $callback Callback.
	 * @return string
	 */
	public static function name( $callback ) {
		if ( is_string( $callback ) ) {
			return $callback;
		}
		if ( $callback instanceof \Closure ) {
			return '{closure}';
		}
		if ( is_array( $callback ) && 2 === count( $callback ) ) {
			$target = reset( $callback );
			$method = end( $callback );
			$class  = is_object( $target ) ? get_class( $target ) : (string) $target;
			return $class . ( is_object( $target ) ? '->' : '::' ) . (string) $method;
		}
		if ( is_object( $callback ) ) {
			return get_class( $callback ) . '->__invoke';
		}
		return '';
	}

	/**
	 * Absolute file defining a callback, or ''.
	 *
	 * @param mixed $callback Callback.
	 * @return string
	 */
	public static function file( $callback ) {
		try {
			if ( is_string( $callback ) ) {
				if ( false !== strpos( $callback, '::' ) ) {
					list( $class, $method ) = explode( '::', $callback, 2 );
					if ( class_exists( $class, false ) && method_exists( $class, $method ) ) {
						$ref = new \ReflectionMethod( $class, $method );
						return (string) $ref->getFileName();
					}
					return '';
				}
				if ( function_exists( $callback ) ) {
					$ref = new \ReflectionFunction( $callback );
					return (string) $ref->getFileName();
				}
				return '';
			}
			if ( $callback instanceof \Closure ) {
				$ref = new \ReflectionFunction( $callback );
				return (string) $ref->getFileName();
			}
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$target = reset( $callback );
				$method = (string) end( $callback );
				if ( is_string( $target ) && 0 === strpos( $method, 'parent::' ) ) {
					$method = substr( $method, 8 );
				}
				if ( ( is_object( $target ) || ( is_string( $target ) && class_exists( $target, false ) ) ) ) {
					// The concrete class file identifies the owner better than the declaring file of an
					// inherited method (e.g. a plugin controller extending a core REST controller).
					$ref  = new \ReflectionClass( $target );
					$file = (string) $ref->getFileName();
					if ( '' === $file && method_exists( $target, $method ) ) {
						$mref = new \ReflectionMethod( $target, $method );
						$file = (string) $mref->getFileName();
					}
					return $file;
				}
				return '';
			}
			if ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$ref = new \ReflectionMethod( $callback, '__invoke' );
				return (string) $ref->getFileName();
			}
		} catch ( \Throwable $e ) {
			return '';
		}
		return '';
	}

	/**
	 * Component (type, slug, name, file) of a callback.
	 *
	 * @param mixed $callback Callback.
	 * @return array{type:string,slug:string,name:string,file:string}
	 */
	public static function component( $callback ) {
		$file = self::file( $callback );
		$key  = $file . '|' . self::name( $callback );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		if ( '' === $file ) {
			$out = array(
				'type' => 'unknown',
				'slug' => '',
				'name' => __( 'Unknown', 'helix' ),
				'file' => '',
			);
		} else {
			$comp = Environment::component_for_path( $file );
			if ( 'other' === $comp['type'] ) {
				$linked = self::linked_plugin( $file );
				if ( null !== $linked ) {
					$comp = $linked;
				}
			}
			$out = array(
				'type' => (string) $comp['type'],
				'slug' => (string) $comp['slug'],
				'name' => self::component_name( (string) $comp['type'], (string) $comp['slug'] ),
				'file' => Environment::relative_path( $file ),
			);
		}
		self::$memo[ $key ] = $out;
		return $out;
	}

	/**
	 * Plugin of a file that lives outside the plugins directory because the plugin folder is a
	 * symlink or junction (common in development setups).
	 *
	 * @param string $file Absolute file.
	 * @return array{type:string,slug:string}|null
	 */
	private static function linked_plugin( $file ) {
		static $map = null;
		if ( null === $map ) {
			$map = array();
			if ( defined( 'WP_PLUGIN_DIR' ) && is_dir( WP_PLUGIN_DIR ) ) {
				foreach ( (array) glob( trailingslashit( WP_PLUGIN_DIR ) . '*', GLOB_ONLYDIR ) as $dir ) {
					$real = realpath( $dir );
					if ( false === $real ) {
						continue;
					}
					$real = Environment::normalize( $real );
					if ( strtolower( $real ) !== strtolower( Environment::normalize( $dir ) ) ) {
						$map[ trailingslashit( $real ) ] = basename( $dir );
					}
				}
			}
		}
		$norm = Environment::normalize( $file );
		foreach ( $map as $prefix => $slug ) {
			if ( 0 === stripos( $norm, $prefix ) ) {
				return array(
					'type' => 'plugin',
					'slug' => (string) $slug,
				);
			}
		}
		return null;
	}

	/**
	 * Display name of a component.
	 *
	 * @param string $type Type.
	 * @param string $slug Slug.
	 * @return string
	 */
	public static function component_name( $type, $slug ) {
		switch ( $type ) {
			case 'core':
				return __( 'WordPress core', 'helix' );
			case 'plugin':
			case 'mu-plugin':
				$names = self::plugin_names();
				return isset( $names[ $slug ] ) ? $names[ $slug ] : $slug;
			case 'theme':
				$theme = wp_get_theme( $slug );
				return $theme->exists() ? (string) $theme->get( 'Name' ) : $slug;
			case 'dropin':
				/* translators: %s: drop-in file name */
				return sprintf( __( 'Drop-in %s', 'helix' ), $slug );
			case 'uploads':
				return __( 'File in uploads', 'helix' );
		}
		return __( 'Other', 'helix' );
	}

	/**
	 * Plugin slug => name, for regular and must-use plugins.
	 *
	 * @return array
	 */
	public static function plugin_names() {
		if ( null !== self::$plugin_names ) {
			return self::$plugin_names;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$names = array();
		foreach ( (array) get_plugins() as $file => $data ) {
			$slug           = false !== strpos( $file, '/' ) ? strtok( $file, '/' ) : preg_replace( '/\.php$/', '', $file );
			$names[ $slug ] = isset( $data['Name'] ) && '' !== $data['Name'] ? (string) $data['Name'] : (string) $slug;
		}
		foreach ( (array) get_mu_plugins() as $file => $data ) {
			$slug = preg_replace( '/\.php$/', '', $file );
			if ( ! isset( $names[ $slug ] ) ) {
				$names[ $slug ] = isset( $data['Name'] ) && '' !== $data['Name'] ? (string) $data['Name'] : (string) $slug;
			}
		}
		self::$plugin_names = $names;
		return $names;
	}

	/**
	 * All callbacks attached to a hook, with component attribution.
	 *
	 * @param string $hook Hook name.
	 * @return array[] [ {callback, priority, component:{type,slug,name,file}} ]
	 */
	public static function hook_callbacks( $hook ) {
		global $wp_filter;
		$out = array();
		if ( empty( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) || empty( $wp_filter[ $hook ]->callbacks ) ) {
			return $out;
		}
		foreach ( (array) $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( (array) $callbacks as $cb ) {
				if ( ! isset( $cb['function'] ) ) {
					continue;
				}
				$out[] = array(
					'callback'  => self::name( $cb['function'] ),
					'priority'  => (int) $priority,
					'component' => self::component( $cb['function'] ),
				);
			}
		}
		return $out;
	}

	/**
	 * Distinct components of the callbacks of a hook (core excluded when $skip_core).
	 *
	 * @param string $hook      Hook.
	 * @param bool   $skip_core Skip WordPress core callbacks.
	 * @return array[] keyed "type:slug"
	 */
	public static function hook_components( $hook, $skip_core = true ) {
		$out = array();
		foreach ( self::hook_callbacks( $hook ) as $row ) {
			$comp = $row['component'];
			if ( $skip_core && 'core' === $comp['type'] ) {
				continue;
			}
			$key = $comp['type'] . ':' . $comp['slug'];
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'type' => $comp['type'],
					'slug' => $comp['slug'],
					'name' => $comp['name'],
				);
			}
		}
		return $out;
	}

	/**
	 * Guess the owner of a hook name from installed plugin slugs (for hooks with no callback).
	 *
	 * @param string $hook Hook name.
	 * @return array{type:string,slug:string,name:string}|null
	 */
	public static function guess_owner( $hook ) {
		$hook_norm = strtolower( str_replace( array( '-', '/' ), '_', (string) $hook ) );
		$best      = null;
		$best_len  = 0;
		foreach ( self::plugin_names() as $slug => $name ) {
			$slug_norm = strtolower( str_replace( '-', '_', (string) $slug ) );
			if ( strlen( $slug_norm ) < 4 ) {
				continue;
			}
			if ( 0 === strpos( $hook_norm, $slug_norm ) && strlen( $slug_norm ) > $best_len ) {
				$best     = array(
					'type' => 'plugin',
					'slug' => (string) $slug,
					'name' => (string) $name,
				);
				$best_len = strlen( $slug_norm );
			}
		}
		return $best;
	}
}
