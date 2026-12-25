<?php
/**
 * Can this site host a Helix staging copy? Host detection and pre-checks.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Availability (hard stops) and checks (shown to the admin before anything is created).
 */
final class Preflight {

	/**
	 * Folder (inside the WordPress root) that holds staging copies.
	 */
	const ROOT_DIR = 'helix-staging';

	/**
	 * Managed hosts with their own staging tool: constant/class => label.
	 *
	 * @return array
	 */
	public static function managed_host() {
		$hosts = array(
			array( 'WPE_APIKEY', 'const', 'WP Engine' ),
			array( 'KINSTAMU_VERSION', 'const', 'Kinsta' ),
			array( 'FLYWHEEL_CONFIG_DIR', 'const', 'Flywheel' ),
			array( 'PANTHEON_ENVIRONMENT', 'const', 'Pantheon' ),
			array( 'IS_PRESSABLE', 'const', 'Pressable' ),
			array( 'WPaaS\\Plugin', 'class', 'GoDaddy Managed WordPress' ),
			array( 'SiteGround_Optimizer\\Loader\\Loader', 'class', 'SiteGround' ),
			array( 'CLOUDWAYS_API', 'const', 'Cloudways' ),
		);
		foreach ( $hosts as $h ) {
			if ( ( 'const' === $h[1] && defined( $h[0] ) ) || ( 'class' === $h[1] && class_exists( $h[0], false ) ) ) {
				return $h[2];
			}
		}
		return '';
	}

	/**
	 * Path of wp-config.php (WordPress also looks one folder up).
	 *
	 * @return string '' when not found.
	 */
	public static function config_path() {
		$here = wp_normalize_path( ABSPATH . 'wp-config.php' );
		if ( file_exists( $here ) ) {
			return $here;
		}
		$up = wp_normalize_path( dirname( ABSPATH ) . '/wp-config.php' );
		if ( file_exists( $up ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
			return $up;
		}
		return '';
	}

	/**
	 * Absolute root folder for staging copies (no trailing slash).
	 *
	 * @return string
	 */
	public static function root() {
		return wp_normalize_path( untrailingslashit( ABSPATH ) . '/' . self::ROOT_DIR );
	}

	/**
	 * Hard stops: reasons this site cannot create a staging copy at all.
	 *
	 * @return array[] [ code, title, body ]
	 */
	public static function blockers() {
		$out = array();
		if ( defined( 'HELIX_STAGING' ) ) {
			$out[] = array(
				'code'  => 'inside_staging',
				'title' => __( 'This is a staging copy', 'helix' ),
				'body'  => __( 'Staging copies cannot make staging copies of their own. Open Helix on the live site to push these changes or delete this copy.', 'helix' ),
			);
			return $out;
		}
		if ( Http::is_wpcom() ) {
			$out[] = array(
				'code'  => 'wpcom',
				'title' => __( 'WordPress.com already does this', 'helix' ),
				'body'  => __( 'WordPress.com Business and Commerce plans include a staging site built for its platform, with a safe database sync. Helix keeps its own staging off here because WordPress.com manages the files and caching layers.', 'helix' ),
			);
		}
		if ( is_multisite() ) {
			$out[] = array(
				'code'  => 'multisite',
				'title' => __( 'Not available on multisite', 'helix' ),
				'body'  => __( 'A network shares tables and domains between sites, so a sub-folder copy cannot be made safely. Use your host\'s staging tool for the whole network.', 'helix' ),
			);
		}
		if ( ! function_exists( 'wp_is_file_mod_allowed' ) || ! wp_is_file_mod_allowed( 'helix_staging' ) ) {
			$out[] = array(
				'code'  => 'file_mods',
				'title' => __( 'File changes are turned off', 'helix' ),
				'body'  => __( 'DISALLOW_FILE_MODS is set in wp-config.php, so Helix will not write the staging files.', 'helix' ),
			);
		}
		$root = self::root();
		if ( ! ( is_dir( $root ) ? wp_is_writable( $root ) : wp_is_writable( ABSPATH ) ) ) {
			$out[] = array(
				'code'  => 'not_writable',
				'title' => __( 'Files are not writable', 'helix' ),
				'body'  => __( 'PHP cannot create folders in the WordPress root, so the staging files cannot be copied. Your host may offer its own staging tool instead.', 'helix' ),
			);
		}
		$config = self::config_path();
		if ( '' === $config || ! is_readable( $config ) ) {
			$out[] = array(
				'code'  => 'config',
				'title' => __( 'wp-config.php not readable', 'helix' ),
				'body'  => __( 'Helix needs to read wp-config.php to give the copy its own settings. It is never changed.', 'helix' ),
			);
		} else {
			$info = SiteWriter::inspect( (string) file_get_contents( $config ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			global $wpdb;
			if ( '' === $info['prefix'] || $info['prefix'] !== $wpdb->prefix ) {
				$out[] = array(
					'code'  => 'prefix',
					'title' => __( 'Table prefix not found', 'helix' ),
					'body'  => __( 'wp-config.php does not set the table prefix with a plain "$table_prefix = \'...\';" line, so Helix cannot point the copy at its own tables.', 'helix' ),
				);
			}
			if ( $info['blocking'] ) {
				$out[] = array(
					'code'  => 'custom_dirs',
					'title' => __( 'Custom content folders', 'helix' ),
					/* translators: %s: constant names */
					'body'  => sprintf( __( 'wp-config.php sets %s. A copy would keep reading and writing the live folders, so Helix will not create one.', 'helix' ), implode( ', ', $info['blocking'] ) ),
				);
			}
		}
		if ( wp_normalize_path( WP_CONTENT_DIR ) !== wp_normalize_path( untrailingslashit( ABSPATH ) . '/wp-content' ) ) {
			$out[] = array(
				'code'  => 'content_dir',
				'title' => __( 'wp-content is outside the WordPress folder', 'helix' ),
				'body'  => __( 'Helix can only copy sites that keep wp-content inside the WordPress folder.', 'helix' ),
			);
		}
		$home = preg_replace( '#^https?://#i', '', untrailingslashit( (string) get_option( 'home' ) ) );
		$site = preg_replace( '#^https?://#i', '', untrailingslashit( (string) get_option( 'siteurl' ) ) );
		if ( strtolower( $home ) !== strtolower( $site ) ) {
			$out[] = array(
				'code'  => 'own_directory',
				'title' => __( 'WordPress lives in its own folder', 'helix' ),
				'body'  => __( 'The site address and the WordPress address are different, so a single-folder copy would not load the same site. Use your host\'s staging tool.', 'helix' ),
			);
		}
		if ( ! function_exists( 'copy' ) || ! function_exists( 'scandir' ) ) {
			$out[] = array(
				'code'  => 'functions',
				'title' => __( 'PHP file functions are disabled', 'helix' ),
				'body'  => __( 'copy() or scandir() is disabled on this server.', 'helix' ),
			);
		}
		return $out;
	}

	/**
	 * Soft checks shown before creating (do not stop the build).
	 *
	 * @return array[] [ code, status pass|warn|info, title, body ]
	 */
	public static function checks() {
		global $wpdb;
		$out     = array();
		$managed = self::managed_host();
		if ( $managed ) {
			$out[] = array(
				'code'   => 'managed',
				'status' => 'warn',
				/* translators: %s: host name */
				'title'  => sprintf( __( '%s has its own staging', 'helix' ), $managed ),
				'body'   => __( 'Your host\'s staging tool knows its caching and server setup. Prefer it when it is part of your plan; Helix staging still works as a lighter option.', 'helix' ),
			);
		}
		$db    = Database::live_size();
		$free  = self::free_bytes();
		$out[] = array(
			'code'   => 'database',
			'status' => 'info',
			'title'  => __( 'Database', 'helix' ),
			/* translators: 1: size, 2: table count */
			'body'   => sprintf( __( '%1$s in %2$d tables will be copied to new tables in the same database.', 'helix' ), size_format( $db['bytes'] ), $db['tables'] ),
		);
		$out[] = array(
			'code'   => 'disk',
			'status' => null === $free ? 'warn' : 'info',
			'title'  => __( 'Disk space', 'helix' ),
			'body'   => null === $free
				? __( 'The server does not report free disk space. Helix measures the files first and stops if a copy looks too big, but it cannot confirm the space is there.', 'helix' )
				/* translators: %s: size */
				: sprintf( __( '%s free. Helix measures the files before copying and stops if there is not room for the copy plus a 10%% margin.', 'helix' ), size_format( $free ) ),
		);
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		if ( false !== strpos( $server, 'nginx' ) && get_option( 'permalink_structure' ) ) {
			$out[] = array(
				'code'   => 'nginx',
				'status' => 'warn',
				'title'  => __( 'Nginx needs one rule for pretty links', 'helix' ),
				'body'   => __( 'Nginx does not read .htaccess. The staging home page works, but other pages need a location rule from your host. Helix shows the exact rule after the copy is made.', 'helix' ),
			);
		}
		$out[] = array(
			'code'   => 'safety',
			'status' => 'pass',
			'title'  => __( 'Live site untouched', 'helix' ),
			'body'   => __( 'Creating a copy only reads the live site. The live wp-config.php and .htaccess are never changed.', 'helix' ),
		);
		unset( $wpdb );
		return $out;
	}

	/**
	 * Free disk bytes at the WordPress root (null when unknown).
	 *
	 * @return int|null
	 */
	public static function free_bytes() {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}
		$free = @disk_free_space( ABSPATH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return false === $free ? null : (int) $free;
	}
}
