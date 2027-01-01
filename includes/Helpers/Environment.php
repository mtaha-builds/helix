<?php
/**
 * Environment helpers.
 *
 * All methods are static; they can also be called on an instance ($ctx->env()->is_local()).
 *
 * @package Helix
 */

namespace Helix\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Environment detection, path and byte helpers.
 */
class Environment {

	/**
	 * Known drop-in file names.
	 *
	 * @var string[]
	 */
	const DROPINS = array(
		'advanced-cache.php',
		'db.php',
		'db-error.php',
		'install.php',
		'maintenance.php',
		'object-cache.php',
		'php-error.php',
		'fatal-error-handler.php',
		'sunrise.php',
		'blog-deleted.php',
		'blog-inactive.php',
		'blog-suspended.php',
	);

	/**
	 * Explicitly configured environment type, or ''.
	 *
	 * @return string
	 */
	private static function explicit_type() {
		if ( defined( 'WP_ENVIRONMENT_TYPE' ) ) {
			$const = constant( 'WP_ENVIRONMENT_TYPE' );
			if ( is_string( $const ) && '' !== $const ) {
				return strtolower( $const );
			}
		}
		if ( function_exists( 'getenv' ) ) {
			$env = getenv( 'WP_ENVIRONMENT_TYPE' );
			if ( is_string( $env ) && '' !== $env ) {
				return strtolower( $env );
			}
		}
		return '';
	}

	/**
	 * Whether a host name is a local one.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_local_host( $host ) {
		$host = strtolower( trim( (string) $host ) );
		$host = trim( $host, '[]' );
		$host = rtrim( $host, '.' );
		if ( '' === $host ) {
			return false;
		}
		if ( 'localhost' === $host || '::1' === $host || '0:0:0:0:0:0:0:1' === $host ) {
			return true;
		}
		if ( preg_match( '/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host ) ) {
			return true;
		}
		foreach ( array( '.localhost', '.local', '.test', '.ddev.site', '.lndo.site' ) as $suffix ) {
			$len = strlen( $suffix );
			if ( strlen( $host ) > $len && substr( $host, -$len ) === $suffix ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether this is a local development installation.
	 *
	 * @return bool
	 */
	public static function is_local() {
		$explicit = self::explicit_type();
		if ( '' !== $explicit ) {
			return 'local' === $explicit;
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return self::is_local_host( (string) $host );
	}

	/**
	 * Environment type: local | development | staging | production.
	 *
	 * @return string
	 */
	public static function type() {
		$explicit = self::explicit_type();
		if ( in_array( $explicit, array( 'local', 'development', 'staging', 'production' ), true ) ) {
			return $explicit;
		}
		if ( self::is_local() ) {
			return 'local';
		}
		return function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
	}

	/**
	 * Whether this is a production site.
	 *
	 * @return bool
	 */
	public static function is_production() {
		return 'production' === self::type() && ! self::is_local();
	}

	/**
	 * Normalise slashes of a path.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function normalize( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		$path = preg_replace( '#/{2,}#', '/', $path );
		return (string) $path;
	}

	/**
	 * Path relative to ABSPATH (or a marker when outside it).
	 *
	 * @param string $abs Absolute path.
	 * @return string
	 */
	public static function relative_path( $abs ) {
		$abs = (string) $abs;
		if ( '' === $abs ) {
			return '';
		}
		$path   = self::normalize( $abs );
		$is_win = (bool) preg_match( '#^[A-Za-z]:/#', $path );

		$roots = array();
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = array( untrailingslashit( self::normalize( WP_CONTENT_DIR ) ) . '/', 'wp-content/' );
		}
		$roots[] = array( untrailingslashit( self::normalize( ABSPATH ) ) . '/', '' );

		// Longest root first so WP_CONTENT_DIR outside ABSPATH still maps nicely.
		usort(
			$roots,
			static function ( $a, $b ) {
				return strlen( $b[0] ) - strlen( $a[0] );
			}
		);

		foreach ( $roots as $root ) {
			list( $prefix, $replacement ) = $root;
			$cmp_path                     = $is_win ? strtolower( $path ) : $path;
			$cmp_prefix                   = $is_win ? strtolower( $prefix ) : $prefix;
			if ( 0 === strpos( $cmp_path, $cmp_prefix ) ) {
				$rel = $replacement . substr( $path, strlen( $prefix ) );
				// Content dir inside ABSPATH: use the real relative path.
				if ( 'wp-content/' === $replacement ) {
					$abs_root = untrailingslashit( self::normalize( ABSPATH ) ) . '/';
					$cmp_abs  = $is_win ? strtolower( $abs_root ) : $abs_root;
					if ( 0 === strpos( $cmp_prefix, $cmp_abs ) ) {
						$rel = substr( $path, strlen( $abs_root ) );
					}
				}
				return '' === $rel ? '.' : ltrim( $rel, '/' );
			}
			if ( untrailingslashit( $cmp_path ) === untrailingslashit( $cmp_prefix ) ) {
				return '' === $replacement ? '.' : rtrim( $replacement, '/' );
			}
		}

		// Already relative.
		if ( ! $is_win && 0 !== strpos( $path, '/' ) ) {
			return $path;
		}
		return '[outside-root]/' . basename( $path );
	}

	/**
	 * Identify the component a path belongs to.
	 *
	 * @param string $abs_or_rel Absolute or relative path.
	 * @return array{type:string,slug:string}
	 */
	public static function component_for_path( $abs_or_rel ) {
		$rel = self::relative_path( $abs_or_rel );
		$rel = (string) preg_replace( '#^(\./)+#', '', $rel );

		$map = array();
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$map['mu-plugin'] = self::relative_path( WPMU_PLUGIN_DIR );
		}
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$map['plugin'] = self::relative_path( WP_PLUGIN_DIR );
		}
		if ( function_exists( 'get_theme_root' ) ) {
			$map['theme'] = self::relative_path( get_theme_root() );
		}
		$uploads = function_exists( 'wp_get_upload_dir' ) ? wp_get_upload_dir() : array();
		if ( ! empty( $uploads['basedir'] ) ) {
			$map['uploads'] = self::relative_path( $uploads['basedir'] );
		}

		foreach ( $map as $type => $base ) {
			$base = trim( $base, '/' );
			if ( '' === $base || '.' === $base ) {
				continue;
			}
			if ( 0 === strpos( $rel, $base . '/' ) ) {
				$rest = substr( $rel, strlen( $base ) + 1 );
				$slug = strtok( $rest, '/' );
				if ( 'mu-plugin' === $type || 'plugin' === $type ) {
					$slug = preg_replace( '/\.php$/', '', (string) $slug );
				}
				if ( 'uploads' === $type ) {
					$slug = '';
				}
				return array(
					'type' => $type,
					'slug' => (string) $slug,
				);
			}
		}

		// WP_CONTENT_DIR is always defined in core; derive the relative label from it
		// rather than falling back to a hard-coded "wp-content" string that may not
		// match a customised install.
		$content = trim( self::relative_path( WP_CONTENT_DIR ), '/' );
		if ( 0 === strpos( $rel, $content . '/' ) ) {
			$file = substr( $rel, strlen( $content ) + 1 );
			if ( in_array( $file, self::DROPINS, true ) ) {
				return array(
					'type' => 'dropin',
					'slug' => $file,
				);
			}
		}

		if ( 0 === strpos( $rel, 'wp-admin/' ) || 0 === strpos( $rel, 'wp-includes/' ) || preg_match( '#^(wp-[a-z\-]+|index|xmlrpc)\.php$#', $rel ) ) {
			return array(
				'type' => 'core',
				'slug' => 'wordpress',
			);
		}

		return array(
			'type' => 'other',
			'slug' => '',
		);
	}

	/**
	 * Convert php.ini shorthand to bytes. -1 stays -1.
	 *
	 * @param string $ini_value Value like 128M.
	 * @return int
	 */
	public static function bytes( $ini_value ) {
		$value = trim( (string) $ini_value );
		if ( '' === $value ) {
			return 0;
		}
		if ( '-1' === $value ) {
			return -1;
		}
		if ( function_exists( 'wp_convert_hr_to_bytes' ) ) {
			return (int) wp_convert_hr_to_bytes( $value );
		}
		$unit  = strtolower( substr( $value, -1 ) );
		$bytes = (int) $value;
		if ( 'g' === $unit ) {
			$bytes *= 1073741824;
		} elseif ( 'm' === $unit ) {
			$bytes *= 1048576;
		} elseif ( 'k' === $unit ) {
			$bytes *= 1024;
		}
		return $bytes;
	}

	/**
	 * Human readable bytes.
	 *
	 * @param int $b Bytes.
	 * @return string
	 */
	public static function format_bytes( $b ) {
		$b = (int) $b;
		if ( $b < 0 ) {
			return __( 'Unlimited', 'helix' );
		}
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$i     = 0;
		$v     = (float) $b;
		$last  = count( $units ) - 1;
		while ( $v >= 1024 && $i < $last ) {
			$v /= 1024;
			++$i;
		}
		return ( 0 === $i ? (string) $b : number_format_i18n( $v, $v >= 100 ? 0 : 1 ) ) . ' ' . $units[ $i ];
	}

	/**
	 * Server software family label (sanitised, no paths).
	 *
	 * @return string
	 */
	public static function server_software() {
		$raw = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		return substr( $raw, 0, 120 );
	}

	/**
	 * Basic site information.
	 *
	 * @return array
	 */
	public static function site_info() {
		global $wp_version;
		$theme   = wp_get_theme();
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_unique( array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
		}
		return array(
			'name'           => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'url'            => home_url( '/' ),
			'wp'             => (string) $wp_version,
			'php'            => PHP_VERSION,
			'theme'          => $theme->exists() ? $theme->get( 'Name' ) : get_stylesheet(),
			'theme_version'  => $theme->exists() ? (string) $theme->get( 'Version' ) : '',
			'active_plugins' => count( $plugins ),
			'server'         => self::server_software(),
			'multisite'      => is_multisite(),
			'environment'    => self::type(),
			'timezone'       => function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : (string) get_option( 'timezone_string' ),
		);
	}
}
