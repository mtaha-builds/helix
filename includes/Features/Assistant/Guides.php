<?php
/**
 * Built-in fix guides for every core diagnostics check.
 *
 * @package Helix
 */

namespace Helix\Features\Assistant;

use Helix\Helpers\Http;
use Helix\Knowledge\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the guide data files and converts them to Knowledge registry entries.
 */
final class Guides {

	/**
	 * Raw guides (code => compact entry), loaded once.
	 *
	 * @var array|null
	 */
	private static $raw = null;

	/**
	 * Official documentation links (WordPress.org, developer.wordpress.org, php.net, WordPress.com).
	 *
	 * @return array key => [ label, url ]
	 */
	public static function docs() {
		return array(
			'hardening'         => array( __( 'Hardening WordPress', 'helix' ), 'https://developer.wordpress.org/advanced-administration/security/hardening/' ),
			'bruteforce'        => array( __( 'Brute force attacks', 'helix' ), 'https://developer.wordpress.org/advanced-administration/security/brute-force/' ),
			'hacked'            => array( __( 'FAQ: my site was hacked', 'helix' ), 'https://wordpress.org/documentation/article/faq-my-site-was-hacked/' ),
			'https'             => array( __( 'HTTPS for WordPress', 'helix' ), 'https://developer.wordpress.org/advanced-administration/security/https/' ),
			'backup'            => array( __( 'WordPress backups', 'helix' ), 'https://developer.wordpress.org/advanced-administration/security/backup/' ),
			'debug'             => array( __( 'Debugging in WordPress', 'helix' ), 'https://developer.wordpress.org/advanced-administration/debug/debug-wordpress/' ),
			'wpconfig'          => array( __( 'Editing wp-config.php', 'helix' ), 'https://developer.wordpress.org/advanced-administration/wordpress/wp-config/' ),
			'changeurl'         => array( __( 'Changing the site URL', 'helix' ), 'https://developer.wordpress.org/advanced-administration/upgrade/migrating/' ),
			'multisite'         => array( __( 'Multisite networks', 'helix' ), 'https://developer.wordpress.org/advanced-administration/multisite/' ),
			'filepermissions'   => array( __( 'Changing file permissions', 'helix' ), 'https://developer.wordpress.org/advanced-administration/server/file-permissions/' ),
			'htaccess'          => array( __( 'Apache HTTPD / .htaccess', 'helix' ), 'https://developer.wordpress.org/advanced-administration/server/web-server/httpd/' ),
			'optimization'      => array( __( 'Optimization', 'helix' ), 'https://developer.wordpress.org/advanced-administration/performance/optimization/' ),
			'cache'             => array( __( 'Caching', 'helix' ), 'https://developer.wordpress.org/advanced-administration/performance/cache/' ),
			'objectcache'       => array( __( 'WP_Object_Cache', 'helix' ), 'https://developer.wordpress.org/reference/classes/wp_object_cache/' ),
			'updates'           => array( __( 'Updating WordPress', 'helix' ), 'https://wordpress.org/documentation/article/updating-wordpress/' ),
			'autoupdates'       => array( __( 'Plugin and theme auto-updates', 'helix' ), 'https://wordpress.org/documentation/article/plugins-themes-auto-updates/' ),
			'sitehealth'        => array( __( 'Site Health screen', 'helix' ), 'https://wordpress.org/documentation/article/site-health-screen/' ),
			'requirements'      => array( __( 'WordPress requirements', 'helix' ), 'https://wordpress.org/about/requirements/' ),
			'general'           => array( __( 'General Settings screen', 'helix' ), 'https://wordpress.org/documentation/article/settings-general-screen/' ),
			'reading'           => array( __( 'Reading Settings screen', 'helix' ), 'https://wordpress.org/documentation/article/settings-reading-screen/' ),
			'writing'           => array( __( 'Writing Settings screen', 'helix' ), 'https://wordpress.org/documentation/article/settings-writing-screen/' ),
			'discussion'        => array( __( 'Discussion Settings screen', 'helix' ), 'https://wordpress.org/documentation/article/settings-discussion-screen/' ),
			'permalinks'        => array( __( 'Permalinks Settings screen', 'helix' ), 'https://wordpress.org/documentation/article/settings-permalinks-screen/' ),
			'media_settings'    => array( __( 'Media Settings screen', 'helix' ), 'https://wordpress.org/documentation/article/settings-media-screen/' ),
			'medialibrary'      => array( __( 'Media Library screen', 'helix' ), 'https://wordpress.org/documentation/article/media-library-screen/' ),
			'roles'             => array( __( 'Roles and capabilities', 'helix' ), 'https://wordpress.org/documentation/article/roles-and-capabilities/' ),
			'users'             => array( __( 'Users screen', 'helix' ), 'https://wordpress.org/documentation/article/users-screen/' ),
			'apppasswords'      => array( __( 'Application passwords', 'helix' ), 'https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/#basic-authentication-with-application-passwords' ),
			'plugins_manage'    => array( __( 'Managing plugins', 'helix' ), 'https://wordpress.org/documentation/article/manage-plugins/' ),
			'mustuse'           => array( __( 'Must-use plugins', 'helix' ), 'https://developer.wordpress.org/advanced-administration/plugins/mu-plugins/' ),
			'pluginheaders'     => array( __( 'Plugin header requirements', 'helix' ), 'https://developer.wordpress.org/plugins/plugin-basics/header-requirements/' ),
			'plugindeps'        => array( __( 'Plugin dependencies', 'helix' ), 'https://make.wordpress.org/core/2024/03/05/introducing-plugin-dependencies-in-wordpress-6-5/' ),
			'recovery'          => array( __( 'Fatal error recovery mode', 'helix' ), 'https://make.wordpress.org/core/2019/04/16/fatal-error-recovery-mode-in-5-2/' ),
			'themes_manage'     => array( __( 'Themes screen', 'helix' ), 'https://wordpress.org/documentation/article/appearance-themes-screen/' ),
			'childthemes'       => array( __( 'Child themes', 'helix' ), 'https://developer.wordpress.org/themes/advanced-topics/child-themes/' ),
			'templatehierarchy' => array( __( 'Template hierarchy', 'helix' ), 'https://developer.wordpress.org/themes/basics/template-hierarchy/' ),
			'themejson'         => array( __( 'Global settings and styles (theme.json)', 'helix' ), 'https://developer.wordpress.org/block-editor/how-to-guides/themes/global-settings-and-styles/' ),
			'fontlibrary'       => array( __( 'Font Library', 'helix' ), 'https://wordpress.org/documentation/article/site-editor-styles/' ),
			'enqueue'           => array( __( 'wp_enqueue_script()', 'helix' ), 'https://developer.wordpress.org/reference/functions/wp_enqueue_script/' ),
			'i18n'              => array( __( 'Internationalization', 'helix' ), 'https://developer.wordpress.org/apis/internationalization/' ),
			'cron'              => array( __( 'WP-Cron', 'helix' ), 'https://developer.wordpress.org/plugins/cron/' ),
			'cronhook'          => array( __( 'Hooking WP-Cron into the system task scheduler', 'helix' ), 'https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/' ),
			'options'           => array( __( 'Options API', 'helix' ), 'https://developer.wordpress.org/apis/options/' ),
			'transients'        => array( __( 'Transients API', 'helix' ), 'https://developer.wordpress.org/apis/transients/' ),
			'dbschema'          => array( __( 'Database description', 'helix' ), 'https://codex.wordpress.org/Database_Description' ),
			'restfaq'           => array( __( 'REST API FAQ', 'helix' ), 'https://developer.wordpress.org/rest-api/frequently-asked-questions/' ),
			'restauth'          => array( __( 'REST API authentication', 'helix' ), 'https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/' ),
			'restroutes'        => array( __( 'Adding custom REST endpoints', 'helix' ), 'https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/' ),
			'restusers'         => array( __( 'REST API: users', 'helix' ), 'https://developer.wordpress.org/rest-api/reference/users/' ),
			'ajax'              => array( __( 'AJAX in plugins', 'helix' ), 'https://developer.wordpress.org/plugins/javascript/ajax/' ),
			'xmlrpc'            => array( __( 'XML-RPC support', 'helix' ), 'https://codex.wordpress.org/XML-RPC_Support' ),
			'wpmail'            => array( __( 'wp_mail()', 'helix' ), 'https://developer.wordpress.org/reference/functions/wp_mail/' ),
			'checksums'         => array( __( 'wp core verify-checksums', 'helix' ), 'https://developer.wordpress.org/cli/commands/core/verify-checksums/' ),
			'cli'               => array( __( 'WP-CLI commands', 'helix' ), 'https://developer.wordpress.org/cli/commands/' ),
			'webp'              => array( __( 'WebP support in WordPress', 'helix' ), 'https://make.wordpress.org/core/2021/06/07/wordpress-5-8-adds-webp-support/' ),
			'woo'               => array( __( 'WooCommerce REST API docs', 'helix' ), 'https://woocommerce.github.io/woocommerce-rest-api-docs/' ),
			'hosting'           => array( __( 'Hosting handbook', 'helix' ), 'https://make.wordpress.org/hosting/handbook/' ),
			'phpext'            => array( __( 'Server environment: PHP extensions', 'helix' ), 'https://make.wordpress.org/hosting/handbook/server-environment/#php-extensions' ),
			'phpsupport'        => array( __( 'PHP supported versions', 'helix' ), 'https://www.php.net/supported-versions.php' ),
			'phpmigration'      => array( __( 'PHP migration guides', 'helix' ), 'https://www.php.net/manual/en/appendices.php' ),
			'phpini'            => array( __( 'PHP core php.ini directives', 'helix' ), 'https://www.php.net/manual/en/ini.core.php' ),
			'uploadlimits'      => array( __( 'upload_max_filesize', 'helix' ), 'https://www.php.net/manual/en/ini.core.php#ini.upload-max-filesize' ),
			'timelimits'        => array( __( 'max_execution_time', 'helix' ), 'https://www.php.net/manual/en/info.configuration.php#ini.max-execution-time' ),
			'inputvars'         => array( __( 'max_input_vars', 'helix' ), 'https://www.php.net/manual/en/info.configuration.php#ini.max-input-vars' ),
			'disabledfunctions' => array( __( 'disable_functions', 'helix' ), 'https://www.php.net/manual/en/ini.core.php#ini.disable-functions' ),
			'errorlog'          => array( __( 'PHP error handling configuration', 'helix' ), 'https://www.php.net/manual/en/errorfunc.configuration.php' ),
			'timezone_php'      => array( __( 'PHP date.timezone', 'helix' ), 'https://www.php.net/manual/en/datetime.configuration.php' ),
			'opcache'           => array( __( 'PHP OPcache', 'helix' ), 'https://www.php.net/manual/en/book.opcache.php' ),
			'openssl'           => array( __( 'PHP OpenSSL', 'helix' ), 'https://www.php.net/manual/en/book.openssl.php' ),
			'curl'              => array( __( 'PHP cURL', 'helix' ), 'https://www.php.net/manual/en/book.curl.php' ),
			'wpcom'             => array( __( 'WordPress.com support', 'helix' ), 'https://wordpress.com/support/' ),
		);
	}

	/**
	 * Raw compact guide data.
	 *
	 * @return array
	 */
	public static function raw() {
		if ( null === self::$raw ) {
			self::$raw = array();
			foreach ( array( 'core', 'server', 'performance', 'extensions' ) as $file ) {
				$path = __DIR__ . '/data/guides-' . $file . '.php';
				if ( is_readable( $path ) ) {
					$data = include $path;
					if ( is_array( $data ) ) {
						self::$raw = array_merge( self::$raw, $data );
					}
				}
			}
		}
		return self::$raw;
	}

	/**
	 * Host-specific note for a code ('' when none or not on WordPress.com).
	 *
	 * @param string $code   Code.
	 * @param bool   $always Return it even when not on WordPress.com.
	 * @return string
	 */
	public static function host_note( $code, $always = false ) {
		$raw = self::raw();
		if ( empty( $raw[ $code ]['wp'] ) ) {
			return '';
		}
		return ( $always || Http::is_wpcom() ) ? (string) $raw[ $code ]['wp'] : '';
	}

	/**
	 * Registry-format entries for every guide.
	 *
	 * @return array code => entry
	 */
	public static function entries() {
		$docs = self::docs();
		$out  = array();
		foreach ( self::raw() as $code => $g ) {
			$links = array();
			foreach ( isset( $g['d'] ) ? (array) $g['d'] : array() as $key ) {
				if ( isset( $docs[ $key ] ) ) {
					$links[] = $docs[ $key ];
				}
			}
			$steps = isset( $g['st'] ) ? (array) $g['st'] : array();
			if ( ! empty( $g['wp'] ) ) {
				// The host step is only part of the steps on WordPress.com; elsewhere it is a note.
				if ( Http::is_wpcom() ) {
					$steps[] = 0 === strpos( $g['wp'], 'On WordPress.com' )
						? $g['wp']
						/* translators: %s: note about WordPress.com hosting. */
						: sprintf( __( 'On WordPress.com: %s', 'helix' ), $g['wp'] );
				}
				$links[] = $docs['wpcom'];
			}
			$out[ $code ] = array(
				'title'        => isset( $g['t'] ) ? $g['t'] : $code,
				'summary'      => isset( $g['s'] ) ? $g['s'] : '',
				'why'          => isset( $g['w'] ) ? $g['w'] : '',
				'steps'        => $steps,
				'snippet'      => isset( $g['c'] ) ? $g['c'] : '',
				'snippet_lang' => isset( $g['l'] ) ? $g['l'] : '',
				'docs'         => $links,
				'effort'       => isset( $g['e'] ) ? $g['e'] : 'minutes',
				'impact'       => isset( $g['i'] ) ? $g['i'] : 'medium',
				'pillar'       => isset( $g['p'] ) ? $g['p'] : 'reliability',
			);
		}
		return $out;
	}

	/**
	 * Register all guides that are not already provided by someone else.
	 *
	 * @return void
	 */
	public static function register() {
		foreach ( self::entries() as $code => $entry ) {
			Registry::add( $code, $entry );
		}
	}
}
