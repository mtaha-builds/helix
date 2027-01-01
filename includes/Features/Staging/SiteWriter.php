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
		$live = \Helix\Features\Staging\Ops::live_url();
		$lines = array(
			'',
			'// ---- Helix staging copy "' . $name . '" (generated ' . gmdate( 'Y-m-d H:i' ) . ' UTC). Not used by the live site. ----',
			"define( 'HELIX_STAGING', " . var_export( (string) $name, true ) . ' );',
			// HELIX_STAGING_LIVE is read by the packaged mu-plugins/helix-staging.php
			// guard (shipped as a static file; never generated at runtime) so it can
			// link the admin bar back to the live site.
			"define( 'HELIX_STAGING_LIVE', " . var_export( (string) $live, true ) . ' );',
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
	 * Absolute path to the packaged staging-guard mu-plugin file.
	 *
	 * The mu-plugin is shipped verbatim inside the plugin package and copied
	 * (never generated at runtime) into each staging copy. The two per-copy
	 * values it needs — HELIX_STAGING (name) and HELIX_STAGING_LIVE (live URL) —
	 * come from constants the staging builder writes into the staging copy's
	 * wp-config.php via {@see self::wp_config()}. Because no PHP is synthesized
	 * at install time this complies with WordPress.org's "do not create
	 * executable PHP" guideline for generated drop-ins.
	 *
	 * @return string
	 */
	public static function mu_plugin_source_file() {
		return wp_normalize_path( __DIR__ . '/staging-guard.dropin.php' );
	}

	/**
	 * Back-compatible shim: returns the contents of the packaged mu-plugin
	 * file so the existing admin "view loader" UI and older callers still
	 * work. No generation occurs; the file is read verbatim.
	 *
	 * The $name and $live arguments are ignored — those values travel via
	 * wp-config.php constants, not the file body.
	 *
	 * @param string $name Staging name (ignored, kept for signature compat).
	 * @param string $live Live site URL (ignored, kept for signature compat).
	 * @return string
	 */
	public static function mu_plugin( $name = '', $live = '' ) {
		unset( $name, $live );
		$file = self::mu_plugin_source_file();
		if ( ! is_readable( $file ) ) {
			return '';
		}
		return (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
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
