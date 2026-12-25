<?php
/**
 * Generates the staging copy's own wp-config.php, .htaccess and must-use plugin.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Pure text builders. Nothing here touches the live wp-config.php or .htaccess: the live
 * wp-config.php is only read, and the new files are written inside the staging folder.
 */
final class SiteWriter {

	/**
	 * Constants the staging copy sets itself. Matching define() lines in the copied config are
	 * commented out so PHP never sees them twice.
	 */
	const OWN_CONSTANTS = array(
		'WP_HOME',
		'WP_SITEURL',
		'WP_ENVIRONMENT_TYPE',
		'WP_CACHE',
		'WP_CACHE_KEY_SALT',
		'DISABLE_WP_CRON',
		'COOKIEPATH',
		'SITECOOKIEPATH',
		'ADMIN_COOKIE_PATH',
		'PLUGINS_COOKIE_PATH',
		'WP_REDIS_DISABLED',
		'HELIX_STAGING',
	);

	/**
	 * Constants that move wp-content or uploads to a fixed place: a copy would keep writing to
	 * the live folders, so Helix refuses to clone such a site.
	 */
	const BLOCKING_CONSTANTS = array( 'WP_CONTENT_DIR', 'WP_CONTENT_URL', 'WP_PLUGIN_DIR', 'WP_PLUGIN_URL', 'WPMU_PLUGIN_DIR', 'WPMU_PLUGIN_URL', 'UPLOADS', 'WP_TEMP_DIR' );

	/**
	 * Pattern for the $table_prefix assignment.
	 */
	const PREFIX_RE = '/^(\s*)\$table_prefix\s*=\s*([\'"])([A-Za-z0-9_]*)\2\s*;/m';

	/**
	 * Inspect a wp-config.php source.
	 *
	 * @param string $source Source.
	 * @return array { prefix: string|'', blocking: string[], multisite: bool }
	 */
	public static function inspect( $source ) {
		$source   = (string) $source;
		$prefix   = '';
		$blocking = array();
		if ( preg_match( self::PREFIX_RE, $source, $m ) ) {
			$prefix = $m[3];
		}
		foreach ( self::BLOCKING_CONSTANTS as $c ) {
			if ( preg_match( '/^\s*define\s*\(\s*[\'"]' . preg_quote( $c, '/' ) . '[\'"]/mi', $source ) ) {
				$blocking[] = $c;
			}
		}
		return array(
			'prefix'    => $prefix,
			'blocking'  => $blocking,
			'multisite' => (bool) preg_match( '/^\s*define\s*\(\s*[\'"](MULTISITE|WP_ALLOW_MULTISITE)[\'"]\s*,\s*true/mi', $source ),
		);
	}

	/**
	 * Build the staging wp-config.php from the live one.
	 *
	 * Only two things change: the $table_prefix line, and a constants block added right after
	 * the opening tag (site address, staging flags, caches and cron off). Every other line of
	 * the original is kept as it is.
	 *
	 * @param string $source Live wp-config.php source.
	 * @param string $prefix New table prefix (e.g. hlxstg1_).
	 * @param string $url    Staging address (no trailing slash).
	 * @param string $name   Staging name.
	 * @return string|\WP_Error
	 */
	public static function wp_config( $source, $prefix, $url, $name ) {
		$source = (string) $source;
		if ( ! preg_match( '/^[a-z0-9_]+$/i', (string) $prefix ) ) {
			return new \WP_Error( 'helix_staging_prefix', __( 'The staging table prefix is not valid.', 'helix' ) );
		}
		if ( 0 !== strpos( ltrim( $source ), '<?php' ) ) {
			return new \WP_Error( 'helix_staging_config', __( 'wp-config.php does not start with "<?php", so Helix cannot make a safe copy of it.', 'helix' ) );
		}
		$count  = 0;
		$source = preg_replace( self::PREFIX_RE, '$1$table_prefix = \'' . $prefix . '\'; // Helix staging (live value kept out of this copy).', $source, 1, $count );
		if ( 1 !== $count ) {
			return new \WP_Error( 'helix_staging_config', __( 'Helix could not find a plain "$table_prefix = \'...\';" line in wp-config.php, so it cannot point the copy at its own tables.', 'helix' ) );
		}
		$names = implode( '|', array_map( 'preg_quote', self::OWN_CONSTANTS ) );
		// Only one-line define() calls can be commented out safely. A define() of one of these
		// constants spread over several lines would leave a broken file, so stop instead.
		if ( preg_match_all( '/^\s*define\s*\(\s*[\'"](?:' . $names . ')[\'"].*$/mi', $source, $found ) ) {
			foreach ( $found[0] as $line ) {
				if ( ! preg_match( '/\)\s*;\s*(?:(?:\/\/|#).*)?$/', rtrim( $line ) ) ) {
					return new \WP_Error( 'helix_staging_config', __( 'wp-config.php sets the site address or cache constants over several lines, so Helix cannot make a safe copy of it.', 'helix' ) );
				}
			}
		}
		$source = preg_replace( '/^(\s*)(define\s*\(\s*[\'"](?:' . $names . ')[\'"].*)$/mi', '$1// Helix staging: replaced below. $2', $source );

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = '/' . trim( $path, '/' ) . '/';
		$lines = array(
			'',
			'// ---- Helix staging copy "' . $name . '" (generated ' . gmdate( 'Y-m-d H:i' ) . ' UTC). Not used by the live site. ----',
			"define( 'HELIX_STAGING', " . var_export( (string) $name, true ) . ' );',
			"define( 'WP_HOME', " . var_export( (string) $url, true ) . ' );',
			"define( 'WP_SITEURL', " . var_export( (string) $url, true ) . ' );',
			"define( 'WP_ENVIRONMENT_TYPE', 'staging' );",
			"define( 'WP_CACHE', false );",
			"define( 'WP_CACHE_KEY_SALT', " . var_export( (string) $prefix, true ) . ' );',
			"define( 'WP_REDIS_DISABLED', true );",
			"define( 'DISABLE_WP_CRON', true );",
			"define( 'COOKIEPATH', " . var_export( $path, true ) . ' );',
			"define( 'SITECOOKIEPATH', " . var_export( $path, true ) . ' );',
			"define( 'ADMIN_COOKIE_PATH', " . var_export( $path . 'wp-admin', true ) . ' );',
			"define( 'PLUGINS_COOKIE_PATH', " . var_export( $path . 'wp-content/plugins', true ) . ' );',
			'// ---- End of Helix staging block. ----',
			'',
		);
		$pos = strpos( $source, '<?php' ) + 5;
		// declare() must stay the first statement of the file: put the block after it.
		if ( preg_match( '/\s*declare\s*\([^)]*\)\s*;/A', $source, $dm, 0, $pos ) ) {
			$pos += strlen( $dm[0] );
		}
		return substr( $source, 0, $pos ) . "\n" . implode( "\n", $lines ) . substr( $source, $pos );
	}

	/**
	 * Apache rules for the staging folder (pretty permalinks inside the sub-folder).
	 *
	 * @param string $url Staging address.
	 * @return string
	 */
	public static function htaccess( $url ) {
		$path = '/' . trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) . '/';
		return "# Helix staging copy: pretty permalinks inside this folder.\n"
			. "<IfModule mod_rewrite.c>\n"
			. "RewriteEngine On\n"
			. 'RewriteBase ' . $path . "\n"
			. "RewriteRule ^index\\.php$ - [L]\n"
			. "RewriteCond %{REQUEST_FILENAME} !-f\n"
			. "RewriteCond %{REQUEST_FILENAME} !-d\n"
			. 'RewriteRule . ' . $path . "index.php [L]\n"
			. "</IfModule>\n"
			. "<IfModule mod_headers.c>\n"
			. "Header set X-Robots-Tag \"noindex, nofollow\"\n"
			. "</IfModule>\n";
	}

	/**
	 * Nginx rule to show (never written): pretty permalinks for the staging folder.
	 *
	 * @param string $url Staging address.
	 * @return string
	 */
	public static function nginx( $url ) {
		$path = '/' . trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) . '/';
		return "location {$path} {\n\ttry_files \$uri \$uri/ {$path}index.php?\$args;\n\tadd_header X-Robots-Tag \"noindex, nofollow\";\n}\n";
	}

	/**
	 * The must-use plugin that runs only inside the staging copy.
	 *
	 * Login required for every page, search engines told to stay away, a coloured STAGING
	 * badge in the admin bar, no outgoing email, and the staging copy can never create staging
	 * copies of its own.
	 *
	 * @param string $name Staging name.
	 * @param string $live Live site address.
	 * @return string
	 */
	public static function mu_plugin( $name, $live ) {
		$name = preg_replace( '/[^a-z0-9\-]/', '', strtolower( (string) $name ) );
		// A PHP literal, so a quote in the address can never break out of the string.
		$live = var_export( esc_url_raw( (string) $live ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		return <<<PHP
<?php
/**
 * Plugin Name: Helix staging guard
 * Description: Added by Helix to this staging copy only. Requires login, blocks search engines and outgoing email, and marks the admin bar. Deleting the staging copy removes it.
 * Author: Muhammad Taha
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'HELIX_STAGING' ) ) {
	return; // Never active outside the staging copy.
}

const HELIX_STAGING_GUARD_LIVE = {$live};

// Search engines: noindex everywhere, robots.txt disallows everything, "Discourage" stays on.
add_filter( 'pre_option_blog_public', function () { return '0'; } );
add_filter( 'wp_robots', function ( \$robots ) { \$robots['noindex'] = true; \$robots['nofollow'] = true; return \$robots; } );
add_filter( 'robots_txt', function () { return "User-agent: *\\nDisallow: /\\n"; }, 999 );
add_action( 'send_headers', function () { header( 'X-Robots-Tag: noindex, nofollow', true ); } );

// Login required for everything except the login screen itself.
add_action( 'template_redirect', function () {
	if ( ! is_user_logged_in() && ! is_robots() && ! is_favicon() ) {
		auth_redirect();
	}
}, 0 );
add_filter( 'rest_authentication_errors', function ( \$result ) {
	if ( null === \$result && ! is_user_logged_in() ) {
		return new WP_Error( 'helix_staging_login', 'Log in to use this staging copy.', array( 'status' => 401 ) );
	}
	return \$result;
} );
add_filter( 'xmlrpc_enabled', '__return_false' );

// No email leaves a staging copy (orders, forms and password emails would reach real people).
add_filter( 'pre_wp_mail', function () { return false; }, 999 );

// A clear STAGING badge in the admin bar, front end and admin.
add_action( 'admin_bar_menu', function ( \$bar ) {
	\$bar->add_node( array(
		'id'    => 'helix-staging',
		'title' => 'STAGING — {$name}',
		'href'  => HELIX_STAGING_GUARD_LIVE,
		'meta'  => array( 'title' => 'This is a staging copy. Changes here do not affect the live site until you push them from Helix on the live site.' ),
	) );
}, 1 );
\$helix_staging_css = function () {
	echo '<style id="helix-staging-guard">#wpadminbar{background:#b32d2e}#wpadminbar #wp-admin-bar-helix-staging>.ab-item{background:#8a1f1f;color:#fff;font-weight:600;letter-spacing:.04em}</style>';
};
add_action( 'wp_head', \$helix_staging_css );
add_action( 'admin_head', \$helix_staging_css );
add_action( 'login_head', \$helix_staging_css );
add_filter( 'login_message', function ( \$m ) { return '<p class="message"><strong>Staging copy.</strong> Log in with your live-site account.</p>' . \$m; } );

PHP;
	}

	/**
	 * Marker written to the staging root; deletion refuses folders without a matching marker.
	 *
	 * @param array $site Site record.
	 * @return string
	 */
	public static function marker( array $site ) {
		return wp_json_encode(
			array(
				'helix_staging' => true,
				'name'          => $site['name'],
				'token'         => $site['token'],
				'prefix'        => $site['prefix'],
				'created'       => gmdate( 'c' ),
			)
		);
	}
}
