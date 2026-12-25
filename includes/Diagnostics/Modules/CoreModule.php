<?php
/**
 * WordPress core diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ModuleRegistry;
use Helix\Diagnostics\ScanContext;
use Helix\Diagnostics\Modules\Core\SiteHealthRunner;
use Helix\Helpers\Environment;

/**
 * Module "core": WordPress version, updates, URLs, debug, constants and Site Health direct tests.
 *
 * Read-only: never changes a setting.
 */
class CoreModule extends Module {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'core';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'WordPress core', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Version and updates, URLs, HTTPS, debug mode, memory, permalinks, REST API, XML-RPC, WP-Cron, important constants and WordPress Site Health tests.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'version'      => __( 'WordPress version and core updates', 'helix' ),
			'paths'        => __( 'Installation paths', 'helix' ),
			'urls'         => __( 'Site URL and Home URL consistency', 'helix' ),
			'https'        => __( 'HTTPS configuration', 'helix' ),
			'multisite'    => __( 'Multisite', 'helix' ),
			'debug'        => __( 'Debug constants', 'helix' ),
			'auto_updates' => __( 'Automatic update configuration', 'helix' ),
			'memory'       => __( 'WordPress memory limits', 'helix' ),
			'limits'       => __( 'Execution time and upload size', 'helix' ),
			'permalinks'   => __( 'Permalinks and rewrite rules', 'helix' ),
			'rest_api'     => __( 'REST API availability', 'helix' ),
			'xmlrpc'       => __( 'XML-RPC', 'helix' ),
			'wp_cron'      => __( 'WP-Cron configuration', 'helix' ),
			'constants'    => __( 'Important constants', 'helix' ),
			'site_health'  => __( 'WordPress Site Health tests', 'helix' ),
		);
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'version':
				return $this->check_version( $ctx );
			case 'paths':
				return $this->check_paths();
			case 'urls':
				return $this->check_urls();
			case 'https':
				return $this->check_https();
			case 'multisite':
				return $this->check_multisite();
			case 'debug':
				return $this->check_debug();
			case 'auto_updates':
				return $this->check_auto_updates();
			case 'memory':
				return $this->check_memory();
			case 'limits':
				return $this->check_limits();
			case 'permalinks':
				return $this->check_permalinks( $ctx );
			case 'rest_api':
				return $this->check_rest_api( $ctx );
			case 'xmlrpc':
				return $this->check_xmlrpc();
			case 'wp_cron':
				return $this->check_wp_cron();
			case 'constants':
				return $this->check_constants();
			case 'site_health':
				$runner = new SiteHealthRunner( $this );
				return $runner->run( $this->result( 'site_health' ), $ctx );
		}
		return $this->unknown_check( $check );
	}

	/**
	 * Whether another registered module reports this topic (avoids duplicate issues).
	 *
	 * @param string $slug Module slug.
	 * @return bool
	 */
	public static function covered_by( $slug ) {
		return 'core' !== $slug && null !== ModuleRegistry::get( $slug );
	}

	/**
	 * Build a finding with stable identity.
	 *
	 * @param string $check       Check slug.
	 * @param string $key         Stable key inside the check.
	 * @param string $severity    Severity.
	 * @param string $confidence  Confidence.
	 * @param string $title       Title.
	 * @param string $description Description.
	 * @param array  $rec         Recommendation.
	 * @param array  $evidence    Evidence.
	 * @param string $source_type Source type.
	 * @return Finding
	 */
	public function make_finding( $check, $key, $severity, $confidence, $title, $description, array $rec, array $evidence = array(), $source_type = 'config' ) {
		if ( ! isset( $rec['priority'] ) ) {
			$rec['priority'] = $severity;
		}
		return $this->finding( $check, $severity, $title )
			->confidence( $confidence )
			->description( $description )
			->evidence( $evidence )
			->recommendation( $rec )
			->source( $source_type, 'core' === $source_type ? 'WordPress' : '' )
			->fingerprint_parts( array( 'core', $check, $key ) );
	}

	/**
	 * Result helper for the runner.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	public function new_result( $check ) {
		return $this->result( $check );
	}

	/**
	 * Read a constant as a display value.
	 *
	 * @param string $name Constant.
	 * @return mixed
	 */
	private function constant_value( $name ) {
		if ( ! defined( $name ) ) {
			return null;
		}
		$value = constant( $name );
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return substr( $value, 0, 200 );
		}
		return is_array( $value ) ? 'array(' . count( $value ) . ')' : gettype( $value );
	}

	/**
	 * Human label for a constant value.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private function display( $value ) {
		if ( null === $value ) {
			return __( 'not defined', 'helix' );
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		return (string) $value;
	}

	/**
	 * Major branch "x.y" of a version.
	 *
	 * @param string $version Version.
	 * @return string
	 */
	private static function branch( $version ) {
		$parts = explode( '.', preg_replace( '/[^0-9.].*$/', '', (string) $version ) );
		return ( isset( $parts[0] ) ? (int) $parts[0] : 0 ) . '.' . ( isset( $parts[1] ) ? (int) $parts[1] : 0 );
	}

	/**
	 * Check: version and updates.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_version( ScanContext $ctx ) {
		global $wp_version;
		$r       = $this->result( 'version' );
		$current = (string) $wp_version;
		$is_dev  = false !== strpos( $current, '-' );

		$transient    = get_site_transient( 'update_core' );
		$offers       = array();
		$last_checked = 0;
		$source       = 'transient';
		if ( is_object( $transient ) && isset( $transient->updates ) && is_array( $transient->updates ) ) {
			$last_checked = isset( $transient->last_checked ) ? (int) $transient->last_checked : 0;
			foreach ( $transient->updates as $offer ) {
				if ( is_object( $offer ) && isset( $offer->response, $offer->version ) ) {
					$offers[] = array(
						'response' => (string) $offer->response,
						'version'  => (string) $offer->version,
					);
				}
			}
		}

		$stale = ( time() - $last_checked ) > 3 * DAY_IN_SECONDS;
		if ( ( empty( $offers ) || $stale ) && $ctx->external_allowed() ) {
			$url = add_query_arg(
				array(
					'version' => $current,
					'php'     => PHP_VERSION,
					'locale'  => get_locale(),
				),
				'https://api.wordpress.org/core/version-check/1.7/'
			);
			$res = $ctx->http()->remote( $url, array( 'timeout' => 5 ) );
			if ( $res['ok'] ) {
				$json = json_decode( $res['body'], true );
				if ( is_array( $json ) && isset( $json['offers'] ) && is_array( $json['offers'] ) ) {
					$offers = array();
					foreach ( $json['offers'] as $offer ) {
						if ( isset( $offer['response'], $offer['version'] ) ) {
							$offers[] = array(
								'response' => (string) $offer['response'],
								'version'  => (string) $offer['version'],
							);
						}
					}
					$source       = 'api.wordpress.org';
					$last_checked = time();
					$stale        = false;
				}
			}
		}

		$latest = '';
		foreach ( $offers as $offer ) {
			if ( in_array( $offer['response'], array( 'upgrade', 'latest' ), true ) && ( '' === $latest || version_compare( $offer['version'], $latest, '>' ) ) ) {
				$latest = $offer['version'];
			}
		}
		$latest_same_branch = '';
		foreach ( $offers as $offer ) {
			if ( self::branch( $offer['version'] ) === self::branch( $current ) && version_compare( $offer['version'], $current, '>' ) && ( '' === $latest_same_branch || version_compare( $offer['version'], $latest_same_branch, '>' ) ) ) {
				$latest_same_branch = $offer['version'];
			}
		}

		$r->data(
			array(
				'version'            => $current,
				'db_version'         => (int) get_option( 'db_version' ),
				'latest'             => $latest,
				'latest_same_branch' => $latest_same_branch,
				'development'        => $is_dev,
				'update_source'      => $source,
				'last_checked'       => $last_checked ? gmdate( 'c', $last_checked ) : null,
			)
		);

		if ( '' === $latest ) {
			$r->status( 'info' )
				/* translators: %s: WordPress version */
				->message( sprintf( __( 'WordPress %s is installed. Update information is not available.', 'helix' ), $current ) )
				->limitation( __( 'No core update data was found (the site has not checked WordPress.org recently and external reference checks are off or failed), so it is unknown whether an update is available.', 'helix' ) );
			return $r;
		}
		if ( $stale ) {
			$r->limitation( __( 'Core update data is older than three days; a newer release may exist.', 'helix' ) );
		}

		$where = __( 'Dashboard › Updates', 'helix' );
		if ( '' !== $latest_same_branch ) {
			$r->status( 'fail' )
				/* translators: 1: installed version, 2: available version */
				->message( sprintf( __( 'WordPress %1$s is installed; maintenance/security release %2$s is available.', 'helix' ), $current, $latest_same_branch ) )
				->finding(
					$this->make_finding(
						'version',
						'minor_update',
						'high',
						'confirmed',
						__( 'A WordPress security and maintenance release is available', 'helix' ),
						/* translators: 1: installed version, 2: available version */
						sprintf( __( 'This site runs WordPress %1$s, but %2$s has been released for the same branch. Minor releases usually contain security fixes.', 'helix' ), $current, $latest_same_branch ),
						array(
							'what'               => __( 'An update within the installed WordPress branch is available.', 'helix' ),
							'why'                => __( 'Minor releases fix security vulnerabilities and bugs; known vulnerabilities in older releases are publicly documented.', 'helix' ),
							'impact'             => __( 'The whole site may be exposed to known, already-fixed vulnerabilities.', 'helix' ),
							'how'                => __( 'Back up the site, then update WordPress from Dashboard › Updates (or with WP-CLI: wp core update). Consider enabling automatic minor updates.', 'helix' ),
							'current'            => $current,
							'suggested'          => $latest_same_branch,
							'where'              => $where,
							'hosting_access'     => false,
							'developer_required' => false,
						),
						array(
							'installed' => $current,
							'available' => $latest_same_branch,
							'latest'    => $latest,
						),
						'core'
					)
				);
			return $r;
		}

		if ( version_compare( $latest, $current, '>' ) ) {
			$r->status( 'warn' )
				/* translators: 1: installed version, 2: latest version */
				->message( sprintf( __( 'WordPress %1$s is installed; version %2$s is available.', 'helix' ), $current, $latest ) )
				->finding(
					$this->make_finding(
						'version',
						'major_update',
						'medium',
						'confirmed',
						__( 'A newer major version of WordPress is available', 'helix' ),
						/* translators: 1: installed version, 2: latest version */
						sprintf( __( 'This site runs WordPress %1$s and %2$s is available. Only the latest branch is guaranteed to receive security fixes.', 'helix' ), $current, $latest ),
						array(
							'what'               => __( 'The installed WordPress version is not the latest major release.', 'helix' ),
							'why'                => __( 'Security fixes are only guaranteed for the newest branch; older branches may stop receiving them.', 'helix' ),
							'impact'             => __( 'Missing features, fixes and eventually security support.', 'helix' ),
							'how'                => __( 'Test the update on a staging copy (plugins and theme compatibility), back up, then update from Dashboard › Updates.', 'helix' ),
							'current'            => $current,
							'suggested'          => $latest,
							'where'              => $where,
							'hosting_access'     => false,
							'developer_required' => false,
						),
						array(
							'installed' => $current,
							'latest'    => $latest,
						),
						'core'
					)
				);
			return $r;
		}

		if ( $is_dev && Environment::is_production() ) {
			$r->status( 'warn' )
				/* translators: %s: version */
				->message( sprintf( __( 'A development or pre-release version of WordPress (%s) is running on production.', 'helix' ), $current ) )
				->finding(
					$this->make_finding(
						'version',
						'development_version',
						'medium',
						'confirmed',
						__( 'Pre-release WordPress version on a production site', 'helix' ),
						__( 'Alpha, beta and release-candidate builds can contain unfinished features and bugs.', 'helix' ),
						array(
							'what'               => __( 'A development build of WordPress is running on production.', 'helix' ),
							'why'                => __( 'Pre-release builds are meant for testing and may break plugins or the theme.', 'helix' ),
							'impact'             => __( 'Unexpected errors for visitors and editors.', 'helix' ),
							'how'                => __( 'Switch to the stable release once available, or test pre-releases on a staging copy only.', 'helix' ),
							'current'            => $current,
							'suggested'          => __( 'Latest stable release', 'helix' ),
							'where'              => $where,
							'hosting_access'     => false,
							'developer_required' => false,
						),
						array( 'installed' => $current ),
						'core'
					)
				);
			return $r;
		}

		$r->status( 'pass' )
			/* translators: %s: WordPress version */
			->message( sprintf( __( 'WordPress %s is the latest version.', 'helix' ), $current ) );
		return $r;
	}

	/**
	 * Check: installation paths (relative only).
	 *
	 * @return CheckResult
	 */
	private function check_paths() {
		$r       = $this->result( 'paths' );
		$uploads = wp_get_upload_dir();
		$home    = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$site    = untrailingslashit( (string) wp_parse_url( site_url(), PHP_URL_PATH ) );

		$content_inside = 0 === strpos( strtolower( Environment::normalize( WP_CONTENT_DIR ) ), strtolower( Environment::normalize( ABSPATH ) ) );
		$data           = array(
			'abspath'          => '.',
			'wp_content_dir'   => Environment::relative_path( WP_CONTENT_DIR ),
			'plugins_dir'      => Environment::relative_path( WP_PLUGIN_DIR ),
			'mu_plugins_dir'   => Environment::relative_path( WPMU_PLUGIN_DIR ),
			'themes_dir'       => Environment::relative_path( get_theme_root() ),
			'uploads_dir'      => empty( $uploads['basedir'] ) ? '' : Environment::relative_path( $uploads['basedir'] ),
			'languages_dir'    => defined( 'WP_LANG_DIR' ) ? Environment::relative_path( WP_LANG_DIR ) : '',
			'custom_content'   => ! $content_inside || 'wp-content' !== basename( Environment::normalize( WP_CONTENT_DIR ) ),
			'home_path'        => '' === $home ? '/' : $home,
			'site_path'        => '' === $site ? '/' : $site,
			'own_directory'    => $home !== $site,
			'wp_content_url'   => content_url(),
			'core_files_found' => file_exists( ABSPATH . 'wp-includes/version.php' ) && file_exists( ABSPATH . 'wp-admin/includes/admin.php' ),
		);
		$r->data( $data );

		if ( ! $data['core_files_found'] ) {
			$r->status( 'fail' )
				->message( __( 'Core directories wp-admin or wp-includes could not be found where expected.', 'helix' ) )
				->finding(
					$this->make_finding(
						'paths',
						'core_dirs_missing',
						'high',
						'likely',
						__( 'WordPress core directories are missing or unreadable', 'helix' ),
						__( 'Expected core files in wp-includes or wp-admin could not be read.', 'helix' ),
						array(
							'what'               => __( 'Core files are missing from the installation directory.', 'helix' ),
							'why'                => __( 'WordPress cannot run reliably without its core files.', 'helix' ),
							'impact'             => __( 'Admin screens and features may fail.', 'helix' ),
							'how'                => __( 'Reinstall the core files of the same version (Dashboard › Updates › Re-install, or WP-CLI: wp core download --force --skip-content).', 'helix' ),
							'where'              => __( 'Installation directory', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => true,
						),
						array(),
						'core'
					)
				);
			return $r;
		}

		$parts = array();
		if ( $data['custom_content'] ) {
			$parts[] = __( 'a custom content directory', 'helix' );
		}
		if ( $data['own_directory'] ) {
			$parts[] = __( 'WordPress in its own directory', 'helix' );
		}
		$r->status( 'info' )->message(
			empty( $parts )
				? __( 'Standard directory layout (paths shown relative to the WordPress root).', 'helix' )
				/* translators: %s: list of layout features */
				: sprintf( __( 'Directory layout uses %s (paths shown relative to the WordPress root).', 'helix' ), implode( ', ', $parts ) )
		);
		return $r;
	}

	/**
	 * Check: Site URL vs Home URL.
	 *
	 * @return CheckResult
	 */
	private function check_urls() {
		$r    = $this->result( 'urls' );
		$home = (string) get_option( 'home' );
		$site = (string) get_option( 'siteurl' );
		$h    = wp_parse_url( $home );
		$s    = wp_parse_url( $site );
		$h    = is_array( $h ) ? $h : array();
		$s    = is_array( $s ) ? $s : array();

		$h_scheme = isset( $h['scheme'] ) ? strtolower( $h['scheme'] ) : '';
		$s_scheme = isset( $s['scheme'] ) ? strtolower( $s['scheme'] ) : '';
		$h_host   = isset( $h['host'] ) ? strtolower( $h['host'] ) : '';
		$s_host   = isset( $s['host'] ) ? strtolower( $s['host'] ) : '';
		$h_path   = isset( $h['path'] ) ? untrailingslashit( $h['path'] ) : '';
		$s_path   = isset( $s['path'] ) ? untrailingslashit( $s['path'] ) : '';
		$h_port   = isset( $h['port'] ) ? (int) $h['port'] : 0;
		$s_port   = isset( $s['port'] ) ? (int) $s['port'] : 0;

		$r->data(
			array(
				'home'             => $home,
				'siteurl'          => $site,
				'wp_home_const'    => defined( 'WP_HOME' ),
				'wp_siteurl_const' => defined( 'WP_SITEURL' ),
				'trailing_slash'   => '/' === substr( $home, -1 ) || '/' === substr( $site, -1 ),
			)
		);

		$problems = array();
		$rec_base = array(
			'where'              => __( 'Settings › General (WordPress Address and Site Address), or WP_HOME / WP_SITEURL in wp-config.php', 'helix' ),
			'hosting_access'     => defined( 'WP_HOME' ) || defined( 'WP_SITEURL' ),
			'developer_required' => false,
		);

		if ( '' === $h_host || '' === $s_host || ! in_array( $h_scheme, array( 'http', 'https' ), true ) || ! in_array( $s_scheme, array( 'http', 'https' ), true ) ) {
			$r->status( 'fail' )
				->message( __( 'The Site URL or Home URL is not a valid absolute URL.', 'helix' ) )
				->finding(
					$this->make_finding(
						'urls',
						'invalid_url',
						'high',
						'confirmed',
						__( 'Site URL or Home URL is invalid', 'helix' ),
						__( 'WordPress needs absolute http(s) URLs for both the WordPress Address and the Site Address.', 'helix' ),
						array_merge(
							$rec_base,
							array(
								'what'      => __( 'An address setting is not an absolute http(s) URL.', 'helix' ),
								'why'       => __( 'Links, redirects, cookies and the REST API are built from these values.', 'helix' ),
								'impact'    => __( 'Broken links, login loops and failing admin requests.', 'helix' ),
								'how'       => __( 'Set both addresses to full URLs such as https://example.com.', 'helix' ),
								'current'   => $home . ' / ' . $site,
								'suggested' => 'https://example.com',
							)
						)
					)
				);
			return $r;
		}

		if ( $h_scheme !== $s_scheme ) {
			$problems[] = 'scheme';
			$r->finding(
				$this->make_finding(
					'urls',
					'scheme_mismatch',
					'medium',
					'confirmed',
					__( 'Site URL and Home URL use different protocols', 'helix' ),
					/* translators: 1: home scheme, 2: siteurl scheme */
					sprintf( __( 'The Site Address uses %1$s while the WordPress Address uses %2$s.', 'helix' ), $h_scheme, $s_scheme ),
					array_merge(
						$rec_base,
						array(
							'what'      => __( 'Mixed http/https between the two address settings.', 'helix' ),
							'why'       => __( 'Mixed protocols cause redirect loops, mixed-content warnings and cookies that do not match.', 'helix' ),
							'impact'    => __( 'Login problems, insecure admin traffic and blocked assets.', 'helix' ),
							'how'       => __( 'Use https for both addresses once a valid certificate is installed.', 'helix' ),
							'current'   => $h_scheme . ' / ' . $s_scheme,
							'suggested' => 'https / https',
						)
					),
					array(
						'home_scheme'    => $h_scheme,
						'siteurl_scheme' => $s_scheme,
					)
				)
			);
		}

		$strip_www = static function ( $host ) {
			return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		};
		if ( $h_host !== $s_host || $h_port !== $s_port ) {
			$problems[] = 'host';
			$www_only   = $strip_www( $h_host ) === $strip_www( $s_host ) && $h_port === $s_port;
			$r->finding(
				$this->make_finding(
					'urls',
					'host_mismatch',
					'medium',
					$www_only ? 'confirmed' : 'likely',
					__( 'Site URL and Home URL use different host names', 'helix' ),
					/* translators: 1: home host, 2: siteurl host */
					sprintf( __( 'The Site Address host is %1$s but the WordPress Address host is %2$s.', 'helix' ), $h_host . ( $h_port ? ':' . $h_port : '' ), $s_host . ( $s_port ? ':' . $s_port : '' ) ),
					array_merge(
						$rec_base,
						array(
							'what'      => __( 'The two address settings point to different hosts.', 'helix' ),
							'why'       => __( 'Authentication cookies are set per host, so the admin and the front end may not share a login; assets may load cross-origin.', 'helix' ),
							'impact'    => __( 'Login loops, CORS errors and inconsistent canonical URLs.', 'helix' ),
							'how'       => __( 'Use the same host name for both addresses unless this is an intentional split setup.', 'helix' ),
							'current'   => $h_host . ' / ' . $s_host,
							'suggested' => $h_host . ' / ' . $h_host,
						)
					),
					array(
						'home_host'    => $h_host,
						'siteurl_host' => $s_host,
					)
				)
			);
		}

		if ( empty( $problems ) && '' !== $s_path && $s_path !== $h_path && 0 !== strpos( $s_path . '/', ( '' === $h_path ? '' : $h_path ) . '/' ) ) {
			$problems[] = 'path';
			$r->finding(
				$this->make_finding(
					'urls',
					'path_mismatch',
					'low',
					'possible',
					__( 'WordPress Address is not inside the Site Address path', 'helix' ),
					__( 'When WordPress lives in its own directory, its address is normally a sub-path of the Site Address.', 'helix' ),
					array_merge(
						$rec_base,
						array(
							'what'      => __( 'The address paths do not nest.', 'helix' ),
							'why'       => __( 'Cookies are scoped to paths; non-nested paths can break logins.', 'helix' ),
							'impact'    => __( 'Possible login or admin access problems.', 'helix' ),
							'how'       => __( 'Verify the setup follows "Giving WordPress its own directory" in the WordPress documentation.', 'helix' ),
							'current'   => ( '' === $h_path ? '/' : $h_path ) . ' / ' . $s_path,
							'suggested' => __( 'WordPress Address path inside the Site Address path', 'helix' ),
						)
					)
				)
			);
		}

		if ( empty( $problems ) ) {
			$r->status( 'pass' )->message(
				$s_path !== $h_path
					? __( 'Site URL and Home URL are consistent (WordPress is installed in its own subdirectory).', 'helix' )
					: __( 'Site URL and Home URL are consistent.', 'helix' )
			);
		} else {
			$r->status( 'warn' )->message( __( 'Site URL and Home URL are inconsistent.', 'helix' ) );
		}
		return $r;
	}

	/**
	 * Check: HTTPS.
	 *
	 * @return CheckResult
	 */
	private function check_https() {
		$r          = $this->result( 'https' );
		$home_https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
		$site_https = 'https' === wp_parse_url( site_url(), PHP_URL_SCHEME );
		$force      = defined( 'FORCE_SSL_ADMIN' ) && FORCE_SSL_ADMIN;
		$local      = Environment::is_local();

		$r->data(
			array(
				'home_https'      => $home_https,
				'siteurl_https'   => $site_https,
				'force_ssl_admin' => $force,
				'request_is_ssl'  => is_ssl(),
				'environment'     => Environment::type(),
			)
		);

		if ( $home_https && $site_https ) {
			$r->status( 'pass' )->message(
				$force
					? __( 'The site uses HTTPS and FORCE_SSL_ADMIN is enabled.', 'helix' )
					: __( 'The site is configured to use HTTPS.', 'helix' )
			);
			return $r;
		}

		if ( $local ) {
			$r->status( 'info' )
				->message( __( 'The site uses plain HTTP. This is normal for a local development site.', 'helix' ) )
				->limitation( __( 'HTTPS is not assessed on local development sites.', 'helix' ) );
			return $r;
		}

		$severity = Environment::is_production() ? 'high' : 'medium';
		$r->status( 'production' === Environment::type() ? 'fail' : 'warn' )
			->message( __( 'The site address does not use HTTPS.', 'helix' ) )
			->finding(
				$this->make_finding(
					'https',
					'no_https',
					$severity,
					'confirmed',
					__( 'The site is not configured to use HTTPS', 'helix' ),
					__( 'The Site Address and/or WordPress Address start with http://, so logins and form data travel unencrypted.', 'helix' ),
					array(
						'what'               => __( 'HTTPS is not used for the site addresses.', 'helix' ),
						'why'                => __( 'Without HTTPS, passwords, cookies and personal data can be intercepted; browsers mark the site "Not secure".', 'helix' ),
						'impact'             => __( 'Account takeover risk, lower visitor trust and search ranking.', 'helix' ),
						'how'                => __( 'Install a TLS certificate (most hosts offer free Let’s Encrypt certificates), then change both addresses to https:// and redirect http to https.', 'helix' ),
						'current'            => home_url(),
						'suggested'          => set_url_scheme( home_url(), 'https' ),
						'where'              => __( 'Hosting control panel (certificate) and Settings › General', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array(
						'home_https'    => $home_https,
						'siteurl_https' => $site_https,
					)
				)
			);
		return $r;
	}

	/**
	 * Check: multisite.
	 *
	 * @return CheckResult
	 */
	private function check_multisite() {
		$r = $this->result( 'multisite' );
		if ( ! is_multisite() ) {
			$r->status( 'info' )
				->message( __( 'Single-site installation (multisite is not enabled).', 'helix' ) )
				->data( array( 'multisite' => false ) );
			return $r;
		}
		$r->status( 'info' )
			->data(
				array(
					'multisite'         => true,
					'subdomain_install' => is_subdomain_install(),
					'sites'             => function_exists( 'get_blog_count' ) ? (int) get_blog_count() : null,
					'network_id'        => get_current_network_id(),
					'current_site'      => get_current_blog_id(),
					'main_site'         => is_main_site(),
				)
			)
			/* translators: 1: number of sites, 2: subdomain or subdirectory */
			->message( sprintf( __( 'Multisite network with %1$d sites (%2$s).', 'helix' ), function_exists( 'get_blog_count' ) ? (int) get_blog_count() : 0, is_subdomain_install() ? __( 'subdomains', 'helix' ) : __( 'subdirectories', 'helix' ) ) );
		return $r;
	}

	/**
	 * Check: debug constants.
	 *
	 * @return CheckResult
	 */
	private function check_debug() {
		$r       = $this->result( 'debug' );
		$debug   = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$display = $debug && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY );
		$log     = defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : false;
		$script  = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG;
		$queries = defined( 'SAVEQUERIES' ) && SAVEQUERIES;
		$type    = Environment::type();
		$prod    = Environment::is_production();
		$public  = ! Environment::is_local();

		$log_path   = '';
		$log_public = false;
		if ( $debug && $log ) {
			if ( is_string( $log ) && ! in_array( strtolower( $log ), array( '1', 'true' ), true ) ) {
				$log_path = $log;
			} else {
				$log_path = WP_CONTENT_DIR . '/debug.log';
			}
			$norm_log   = strtolower( Environment::normalize( $log_path ) );
			$norm_root  = strtolower( untrailingslashit( Environment::normalize( ABSPATH ) ) ) . '/';
			$log_public = 0 === strpos( $norm_log, $norm_root );
		}

		$r->data(
			array(
				'WP_DEBUG'              => $debug,
				'WP_DEBUG_DISPLAY'      => defined( 'WP_DEBUG_DISPLAY' ) ? (bool) WP_DEBUG_DISPLAY : null,
				'WP_DEBUG_LOG'          => $debug && $log ? true : ( defined( 'WP_DEBUG_LOG' ) ? (bool) WP_DEBUG_LOG : null ),
				'debug_log_path'        => '' === $log_path ? '' : Environment::relative_path( $log_path ),
				'debug_log_in_web_root' => $log_public,
				'SCRIPT_DEBUG'          => $script,
				'SAVEQUERIES'           => $queries,
				'display_errors'        => (string) ini_get( 'display_errors' ),
				'environment'           => $type,
			)
		);

		$where = __( 'wp-config.php', 'helix' );
		$found = 0;

		if ( $display && $public ) {
			++$found;
			$r->finding(
				$this->make_finding(
					'debug',
					'debug_display',
					$prod ? 'high' : 'low',
					'confirmed',
					$prod ? __( 'Debug output is shown to visitors on a production site', 'helix' ) : __( 'Debug output is shown on a publicly reachable site', 'helix' ),
					__( 'WP_DEBUG is on and WP_DEBUG_DISPLAY is not false, so PHP notices and errors are printed into pages.', 'helix' ),
					array(
						'what'               => __( 'PHP errors are displayed in the page output.', 'helix' ),
						'why'                => __( 'Error messages reveal file paths, plugin names and code details to anyone, and can break page layout or AJAX/JSON responses.', 'helix' ),
						'impact'             => __( 'Information disclosure and broken pages for visitors.', 'helix' ),
						'how'                => __( 'Set WP_DEBUG_DISPLAY to false (and ini display_errors off) on public sites; log errors to a private file instead.', 'helix' ),
						'current'            => 'WP_DEBUG = true, WP_DEBUG_DISPLAY = true',
						'suggested'          => "define( 'WP_DEBUG_DISPLAY', false );",
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $prod ? 'high' : 'low',
					),
					array(
						'WP_DEBUG'         => true,
						'WP_DEBUG_DISPLAY' => true,
						'environment'      => $type,
					)
				)
			);
		}

		if ( $debug && $log && $log_public && $public ) {
			++$found;
			$r->finding(
				$this->make_finding(
					'debug',
					'debug_log_public_path',
					'medium',
					'possible',
					__( 'Debug log is written inside the web root', 'helix' ),
					/* translators: %s: relative path */
					sprintf( __( 'WP_DEBUG_LOG writes to %s, which is inside the publicly served directory unless the server blocks it.', 'helix' ), Environment::relative_path( $log_path ) ),
					array(
						'what'               => __( 'The debug log file location is inside the web root.', 'helix' ),
						'why'                => __( 'Log files can contain paths, SQL fragments and personal data; if the file is downloadable anyone can read it.', 'helix' ),
						'impact'             => __( 'Information disclosure.', 'helix' ),
						'how'                => __( 'Point WP_DEBUG_LOG to a path outside the web root, or block access to *.log files in the server configuration. The Files & permissions module tests whether the file is actually reachable.', 'helix' ),
						'current'            => Environment::relative_path( $log_path ),
						'suggested'          => "define( 'WP_DEBUG_LOG', '/path/outside/webroot/debug.log' );",
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array( 'path' => Environment::relative_path( $log_path ) )
				)
			);
		}

		if ( $queries && $prod ) {
			++$found;
			$r->finding(
				$this->make_finding(
					'debug',
					'savequeries',
					'medium',
					'confirmed',
					__( 'SAVEQUERIES is enabled on production', 'helix' ),
					__( 'SAVEQUERIES stores every database query with a stack trace in memory on every request.', 'helix' ),
					array(
						'what'               => __( 'Query logging is enabled.', 'helix' ),
						'why'                => __( 'It increases memory use and slows down every request.', 'helix' ),
						'impact'             => __( 'Slower pages and higher memory usage.', 'helix' ),
						'how'                => __( 'Remove SAVEQUERIES or set it to false outside debugging sessions.', 'helix' ),
						'current'            => 'true',
						'suggested'          => "define( 'SAVEQUERIES', false );",
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array( 'SAVEQUERIES' => true )
				)
			);
		}

		if ( $script && $prod ) {
			++$found;
			$r->finding(
				$this->make_finding(
					'debug',
					'script_debug',
					'low',
					'confirmed',
					__( 'SCRIPT_DEBUG is enabled on production', 'helix' ),
					__( 'SCRIPT_DEBUG makes WordPress load unminified development versions of its scripts and styles.', 'helix' ),
					array(
						'what'               => __( 'Unminified core assets are served.', 'helix' ),
						'why'                => __( 'Larger files mean slower page loads.', 'helix' ),
						'impact'             => __( 'Slightly slower admin and front end.', 'helix' ),
						'how'                => __( 'Set SCRIPT_DEBUG to false on production.', 'helix' ),
						'current'            => 'true',
						'suggested'          => "define( 'SCRIPT_DEBUG', false );",
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array( 'SCRIPT_DEBUG' => true )
				)
			);
		}

		if ( $found ) {
			$r->status( $display && $prod ? 'fail' : 'warn' )
				/* translators: %d: number of problems */
				->message( sprintf( _n( '%d debug setting needs attention.', '%d debug settings need attention.', $found, 'helix' ), $found ) );
		} elseif ( $debug && ! $public ) {
			$r->status( 'info' )->message( __( 'Debug mode is enabled; this is fine on a local development site.', 'helix' ) );
		} elseif ( $debug ) {
			$r->status( 'pass' )->message( __( 'Debug mode is enabled without displaying errors to visitors.', 'helix' ) );
		} else {
			$r->status( 'pass' )->message( __( 'Debug mode is off.', 'helix' ) );
		}
		return $r;
	}

	/**
	 * Check: automatic updates.
	 *
	 * @return CheckResult
	 */
	private function check_auto_updates() {
		$r = $this->result( 'auto_updates' );

		if ( ! class_exists( '\WP_Automatic_Updater' ) && file_exists( ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
		}

		$file_mods = defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS;
		$disabled  = $file_mods || ( defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED );
		/** This filter is documented in wp-admin/includes/class-wp-automatic-updater.php */
		$disabled = (bool) apply_filters( 'automatic_updater_disabled', $disabled ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.

		$vcs = false;
		if ( class_exists( '\WP_Automatic_Updater' ) ) {
			$updater = new \WP_Automatic_Updater();
			if ( method_exists( $updater, 'is_vcs_checkout' ) ) {
				$vcs = (bool) $updater->is_vcs_checkout( ABSPATH );
			}
		}

		$constant = defined( 'WP_AUTO_UPDATE_CORE' ) ? WP_AUTO_UPDATE_CORE : null;
		$minor    = true;
		$major    = 'enabled' === get_site_option( 'auto_update_core_major', 'unset' );
		$dev      = false;
		if ( null !== $constant ) {
			if ( false === $constant ) {
				$minor = false;
				$major = false;
			} elseif ( true === $constant || in_array( $constant, array( 'beta', 'rc', 'development', 'branch-development' ), true ) ) {
				$major = true;
				$dev   = true !== $constant;
			} elseif ( 'minor' === $constant ) {
				$major = false;
			}
		}
		/** This filter is documented in wp-admin/includes/class-core-upgrader.php */
		$minor = (bool) apply_filters( 'allow_minor_auto_core_updates', $minor ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		/** This filter is documented in wp-admin/includes/class-core-upgrader.php */
		$major = (bool) apply_filters( 'allow_major_auto_core_updates', $major ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.

		$plugin_auto = (array) get_site_option( 'auto_update_plugins', array() );
		$theme_auto  = (array) get_site_option( 'auto_update_themes', array() );

		$r->data(
			array(
				'updater_disabled'           => $disabled,
				'DISALLOW_FILE_MODS'         => $file_mods,
				'AUTOMATIC_UPDATER_DISABLED' => defined( 'AUTOMATIC_UPDATER_DISABLED' ) ? (bool) AUTOMATIC_UPDATER_DISABLED : null,
				'WP_AUTO_UPDATE_CORE'        => $this->display( $constant ),
				'core_minor'                 => $minor && ! $disabled,
				'core_major'                 => $major && ! $disabled,
				'core_development'           => $dev,
				'vcs_checkout'               => $vcs,
				'plugins_auto_update'        => count( $plugin_auto ),
				'themes_auto_update'         => count( $theme_auto ),
				'plugins_auto_update_ui'     => function_exists( 'wp_is_auto_update_enabled_for_type' ) ? wp_is_auto_update_enabled_for_type( 'plugin' ) : null,
			)
		);

		$summary = $disabled
			? __( 'Automatic updates are disabled.', 'helix' )
			: ( $major
				? __( 'Automatic updates are enabled for all core releases.', 'helix' )
				: ( $minor
					? __( 'Automatic updates are enabled for minor (security) core releases.', 'helix' )
					: __( 'Automatic core updates are disabled.', 'helix' ) ) );

		if ( Environment::is_local() ) {
			$r->status( 'info' )->message( $summary . ' ' . __( 'Update policy is not assessed on local development sites.', 'helix' ) );
			return $r;
		}

		if ( $vcs ) {
			$r->status( 'info' )
				->message( $summary . ' ' . __( 'The installation is under version control, so WordPress skips automatic core updates; updates are expected to be deployed through the repository.', 'helix' ) );
			return $r;
		}

		if ( $disabled || ! $minor ) {
			$why_disabled = $file_mods ? 'DISALLOW_FILE_MODS' : ( $disabled ? ( defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED ? 'AUTOMATIC_UPDATER_DISABLED' : 'automatic_updater_disabled filter' ) : ( false === $constant ? 'WP_AUTO_UPDATE_CORE = false' : 'allow_minor_auto_core_updates filter' ) );
			$r->status( 'warn' )
				->message( $summary )
				->finding(
					$this->make_finding(
						'auto_updates',
						'minor_auto_updates_off',
						'medium',
						'likely',
						__( 'Automatic security updates for WordPress core are disabled', 'helix' ),
						/* translators: %s: setting that disables updates */
						sprintf( __( 'Minor WordPress releases (security fixes) will not be installed automatically. Disabled by: %s.', 'helix' ), $why_disabled ),
						array(
							'what'               => __( 'Core minor auto-updates are off.', 'helix' ),
							'why'                => __( 'Security releases then depend on someone updating manually and quickly.', 'helix' ),
							'impact'             => __( 'Longer exposure to publicly known vulnerabilities.', 'helix' ),
							'how'                => __( 'Allow minor core updates (remove the constant/filter, or define WP_AUTO_UPDATE_CORE as \'minor\'), or make sure a managed host or deployment process applies updates promptly.', 'helix' ),
							'current'            => $why_disabled,
							'suggested'          => "define( 'WP_AUTO_UPDATE_CORE', 'minor' );",
							'where'              => __( 'wp-config.php or a plugin/mu-plugin that adds the filter', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
						),
						array( 'disabled_by' => $why_disabled )
					)
				);
			return $r;
		}

		$r->status( 'pass' )->message( $summary );
		return $r;
	}

	/**
	 * Check: WordPress memory limits.
	 *
	 * @return CheckResult
	 */
	private function check_memory() {
		$r         = $this->result( 'memory' );
		$wp_limit  = defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : '';
		$max_limit = defined( 'WP_MAX_MEMORY_LIMIT' ) ? (string) WP_MAX_MEMORY_LIMIT : '';
		$ini       = (string) ini_get( 'memory_limit' );
		$wp_b      = Environment::bytes( $wp_limit );
		$max_b     = Environment::bytes( $max_limit );
		$ini_b     = Environment::bytes( $ini );
		$peak      = memory_get_peak_usage( true );

		$r->data(
			array(
				'WP_MEMORY_LIMIT'     => $wp_limit,
				'WP_MAX_MEMORY_LIMIT' => $max_limit,
				'php_memory_limit'    => $ini,
				'peak_usage'          => Environment::format_bytes( $peak ),
				'peak_usage_bytes'    => $peak,
			)
		);

		$findings = 0;
		$where    = __( 'wp-config.php (WP_MEMORY_LIMIT / WP_MAX_MEMORY_LIMIT) and php.ini (memory_limit)', 'helix' );

		// Front-end limit WordPress could not apply: PHP limit stays below WP_MEMORY_LIMIT.
		if ( $wp_b > 0 && $ini_b > 0 && $ini_b < $wp_b ) {
			++$findings;
			$r->finding(
				$this->make_finding(
					'memory',
					'limit_not_applied',
					'medium',
					'likely',
					__( 'WP_MEMORY_LIMIT is higher than the memory PHP allows', 'helix' ),
					/* translators: 1: WP_MEMORY_LIMIT, 2: PHP memory_limit */
					sprintf( __( 'WordPress asks for %1$s but PHP\'s memory_limit is %2$s and could not be raised.', 'helix' ), $wp_limit, $ini ),
					array(
						'what'               => __( 'The configured WordPress memory limit is not in effect.', 'helix' ),
						'why'                => __( 'The host prevents scripts from raising memory_limit, so the lower PHP value applies.', 'helix' ),
						'impact'             => __( '"Allowed memory size exhausted" fatal errors on heavier pages, imports or builders.', 'helix' ),
						'how'                => __( 'Raise memory_limit in php.ini / the hosting panel to at least WP_MEMORY_LIMIT, or lower WP_MEMORY_LIMIT to what the host allows.', 'helix' ),
						'current'            => $ini,
						'suggested'          => $wp_limit,
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array(
						'WP_MEMORY_LIMIT'  => $wp_limit,
						'php_memory_limit' => $ini,
					)
				)
			);
		}

		if ( $wp_b > 0 && $max_b > 0 && $max_b < $wp_b ) {
			++$findings;
			$r->finding(
				$this->make_finding(
					'memory',
					'max_below_limit',
					'low',
					'confirmed',
					__( 'WP_MAX_MEMORY_LIMIT is lower than WP_MEMORY_LIMIT', 'helix' ),
					__( 'The admin memory limit is lower than the front-end limit, which is the reverse of the intended configuration.', 'helix' ),
					array(
						'what'               => __( 'Admin memory limit below front-end limit.', 'helix' ),
						'why'                => __( 'Admin tasks (updates, image editing, imports) normally need more memory than front-end pages.', 'helix' ),
						'impact'             => __( 'Admin operations may run out of memory.', 'helix' ),
						'how'                => __( 'Set WP_MAX_MEMORY_LIMIT to a value equal to or higher than WP_MEMORY_LIMIT, e.g. 256M.', 'helix' ),
						'current'            => $max_limit . ' < ' . $wp_limit,
						'suggested'          => "define( 'WP_MAX_MEMORY_LIMIT', '256M' );",
						'where'              => __( 'wp-config.php', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		$effective = ( -1 === $ini_b ) ? -1 : max( $ini_b, 0 );
		if ( $effective > 0 && $effective < 64 * MB_IN_BYTES && ! self::covered_by( 'server' ) ) {
			++$findings;
			$r->finding(
				$this->make_finding(
					'memory',
					'low_memory',
					'medium',
					'confirmed',
					__( 'PHP memory limit is low for WordPress', 'helix' ),
					/* translators: %s: memory limit */
					sprintf( __( 'The effective PHP memory limit is %s; WordPress recommends at least 64M, and page builders often need 256M.', 'helix' ), $ini ),
					array(
						'what'               => __( 'Low PHP memory limit.', 'helix' ),
						'why'                => __( 'Plugins, themes and page builders need memory to render pages and run updates.', 'helix' ),
						'impact'             => __( 'Fatal "memory exhausted" errors and white screens.', 'helix' ),
						'how'                => __( 'Increase memory_limit in php.ini or the hosting panel.', 'helix' ),
						'current'            => $ini,
						'suggested'          => '256M',
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		if ( $findings ) {
			$r->status( 'warn' )->message( __( 'The memory configuration needs attention.', 'helix' ) );
		} else {
			$r->status( 'pass' )
				/* translators: 1: WP_MEMORY_LIMIT, 2: WP_MAX_MEMORY_LIMIT, 3: PHP memory_limit */
				->message( sprintf( __( 'WP_MEMORY_LIMIT %1$s, WP_MAX_MEMORY_LIMIT %2$s, PHP memory_limit %3$s.', 'helix' ), $wp_limit, $max_limit, $ini ) );
		}
		return $r;
	}

	/**
	 * Check: execution time and upload size.
	 *
	 * @return CheckResult
	 */
	private function check_limits() {
		$r       = $this->result( 'limits' );
		$exec    = (int) ini_get( 'max_execution_time' );
		$upload  = (int) wp_max_upload_size();
		$input   = (int) ini_get( 'max_input_time' );
		$cli     = 'cli' === PHP_SAPI;
		$covered = self::covered_by( 'server' );

		$r->data(
			array(
				'max_execution_time'        => $exec,
				'max_input_time'            => $input,
				'max_upload_size'           => Environment::format_bytes( $upload ),
				'max_upload_bytes'          => $upload,
				'upload_max_filesize'       => (string) ini_get( 'upload_max_filesize' ),
				'post_max_size'             => (string) ini_get( 'post_max_size' ),
				'sapi'                      => PHP_SAPI,
				'reported_by_server_module' => $covered,
			)
		);
		if ( $cli ) {
			$r->limitation( __( 'This check ran from the command line, where max_execution_time is usually unlimited; web requests may have a lower limit.', 'helix' ) );
		}

		$warn = false;
		if ( ! $covered && $exec > 0 && $exec < 30 ) {
			$warn = true;
			$r->finding(
				$this->make_finding(
					'limits',
					'low_execution_time',
					'low',
					'confirmed',
					__( 'PHP maximum execution time is short', 'helix' ),
					/* translators: %d: seconds */
					sprintf( __( 'PHP stops scripts after %d seconds.', 'helix' ), $exec ),
					array(
						'what'               => __( 'Short max_execution_time.', 'helix' ),
						'why'                => __( 'Updates, imports, backups and image processing can take longer than this.', 'helix' ),
						'impact'             => __( 'Timeouts and half-finished operations.', 'helix' ),
						'how'                => __( 'Raise max_execution_time to 60–120 seconds in php.ini or the hosting panel.', 'helix' ),
						'current'            => $exec . 's',
						'suggested'          => '60s',
						'where'              => __( 'php.ini / hosting panel', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}
		if ( ! $covered && $upload > 0 && $upload < 8 * MB_IN_BYTES ) {
			$warn = true;
			$r->finding(
				$this->make_finding(
					'limits',
					'low_upload_size',
					'low',
					'confirmed',
					__( 'Maximum upload size is small', 'helix' ),
					/* translators: %s: size */
					sprintf( __( 'Files larger than %s cannot be uploaded to the Media Library.', 'helix' ), Environment::format_bytes( $upload ) ),
					array(
						'what'               => __( 'Small upload limit.', 'helix' ),
						'why'                => __( 'Images, PDFs and plugin/theme ZIP files often exceed small limits.', 'helix' ),
						'impact'             => __( 'Uploads fail with "exceeds the maximum upload size".', 'helix' ),
						'how'                => __( 'Raise upload_max_filesize and post_max_size (post_max_size equal or larger) in php.ini or the hosting panel.', 'helix' ),
						'current'            => Environment::format_bytes( $upload ),
						'suggested'          => '64 MB',
						'where'              => __( 'php.ini / hosting panel', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		$message = sprintf(
			/* translators: 1: execution time, 2: upload size */
			__( 'Max execution time: %1$s. Max upload size: %2$s.', 'helix' ),
			0 === $exec ? __( 'unlimited', 'helix' ) : $exec . 's',
			Environment::format_bytes( $upload )
		);
		$r->status( $warn ? 'warn' : 'pass' )->message( $message );
		return $r;
	}

	/**
	 * Check: permalinks and rewrites.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_permalinks( ScanContext $ctx ) {
		$r         = $this->result( 'permalinks' );
		$structure = (string) get_option( 'permalink_structure' );
		$server    = strtolower( Environment::server_software() );
		$apache    = false !== strpos( $server, 'apache' ) || false !== strpos( $server, 'litespeed' );

		$r->data(
			array(
				'structure' => '' === $structure ? __( 'Plain', 'helix' ) : $structure,
				'pathinfo'  => 0 === strpos( $structure, '/index.php' ),
				'server'    => $server,
			)
		);

		if ( '' === $structure ) {
			$r->status( 'info' )->message( __( 'Plain permalinks are used, so no rewrite rules are needed. The structure itself is reviewed under Site configuration.', 'helix' ) );
			return $r;
		}
		if ( 0 === strpos( $structure, '/index.php' ) ) {
			$r->status( 'info' )->message( __( 'PATHINFO permalinks (/index.php/...) are used, so no rewrite rules are needed.', 'helix' ) );
			return $r;
		}

		// .htaccess on Apache / LiteSpeed.
		$htaccess_state = 'unknown';
		if ( $apache ) {
			if ( ! function_exists( 'get_home_path' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			if ( ! function_exists( 'extract_from_markers' ) ) {
				require_once ABSPATH . 'wp-admin/includes/misc.php';
			}
			$htaccess = get_home_path() . '.htaccess';
			if ( ! file_exists( $htaccess ) ) {
				$htaccess_state = 'missing';
			} else {
				$lines          = extract_from_markers( $htaccess, 'WordPress' );
				$joined         = implode( "\n", $lines );
				$htaccess_state = false !== stripos( $joined, 'RewriteRule' ) ? 'ok' : 'no_rules';
				if ( 'no_rules' === $htaccess_state ) {
					// Rules may exist outside the WordPress markers.
					$raw = (string) file_get_contents( $htaccess, false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					if ( false !== stripos( $raw, 'index.php' ) && false !== stripos( $raw, 'RewriteRule' ) ) {
						$htaccess_state = 'custom';
					}
				}
			}
		}
		$r->data( array( 'htaccess' => $htaccess_state ) );

		// Live test: request a published page/post permalink.
		$posts   = get_posts(
			array(
				'post_type'        => array( 'post', 'page' ),
				'post_status'      => 'publish',
				'numberposts'      => 1,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'has_password'     => false,
				'suppress_filters' => true,
				'fields'           => 'ids',
			)
		);
		$tested  = false;
		$code    = 0;
		$url_rel = '';
		if ( ! empty( $posts ) ) {
			$permalink = get_permalink( (int) $posts[0] );
			if ( $permalink && ( (int) get_option( 'page_on_front' ) !== (int) $posts[0] || 'page' !== get_option( 'show_on_front' ) ) ) {
				$res     = $ctx->http()->loopback_request(
					$permalink,
					array(
						'redirection' => 0,
						'timeout'     => 8,
					)
				);
				$tested  = '' === $res['error'];
				$code    = (int) $res['code'];
				$url_rel = (string) wp_parse_url( $permalink, PHP_URL_PATH );
			}
		}
		$r->data(
			array(
				'live_test_url'  => $url_rel,
				'live_test_code' => $code,
			)
		);

		$rec = array(
			'where'              => __( 'Settings › Permalinks (saving regenerates the rules) and the server configuration (.htaccess or Nginx try_files)', 'helix' ),
			'hosting_access'     => true,
			'developer_required' => false,
		);

		if ( $tested && 404 === $code ) {
			$r->status( 'fail' )
				->message( __( 'Pretty permalinks return "404 Not Found" for a published post.', 'helix' ) )
				->finding(
					$this->make_finding(
						'permalinks',
						'rewrite_404',
						'high',
						'confirmed',
						__( 'Pretty permalinks are not working', 'helix' ),
						/* translators: %s: URL path */
						sprintf( __( 'A published post at %s returned HTTP 404 through a loopback request, so the server is not passing pretty URLs to WordPress.', 'helix' ), $url_rel ),
						array_merge(
							$rec,
							array(
								'what'      => __( 'URL rewriting does not reach WordPress.', 'helix' ),
								'why'       => __( 'Without rewrites every page except the home page returns 404.', 'helix' ),
								'impact'    => __( 'Visitors and search engines cannot reach posts and pages.', 'helix' ),
								'how'       => __( 'On Apache enable mod_rewrite and AllowOverride, then re-save Settings › Permalinks; on Nginx add "try_files $uri $uri/ /index.php?$args;".', 'helix' ),
								'current'   => 'HTTP 404',
								'suggested' => 'HTTP 200',
							)
						),
						array(
							'url'      => $url_rel,
							'code'     => $code,
							'htaccess' => $htaccess_state,
						)
					)
				);
			return $r;
		}

		if ( $apache && in_array( $htaccess_state, array( 'missing', 'no_rules' ), true ) && ! ( $tested && $code >= 200 && $code < 400 ) ) {
			$r->status( 'warn' )
				->message( __( 'The WordPress rewrite rules are missing from .htaccess.', 'helix' ) )
				->finding(
					$this->make_finding(
						'permalinks',
						'htaccess_rules_missing',
						'medium',
						'likely',
						__( 'WordPress rewrite rules are missing from .htaccess', 'helix' ),
						__( 'Pretty permalinks are enabled on an Apache-compatible server but .htaccess has no WordPress rewrite rules.', 'helix' ),
						array_merge(
							$rec,
							array(
								'what'      => __( 'Missing rewrite rules.', 'helix' ),
								'why'       => __( 'Apache needs the rules to route pretty URLs to index.php.', 'helix' ),
								'impact'    => __( 'Pages other than the home page may return 404.', 'helix' ),
								'how'       => __( 'Re-save Settings › Permalinks (WordPress writes the rules if .htaccess is writable) or add the standard WordPress block manually.', 'helix' ),
								'current'   => 'missing' === $htaccess_state ? __( '.htaccess not found', 'helix' ) : __( 'no RewriteRule in the WordPress block', 'helix' ),
								'suggested' => __( 'Standard "# BEGIN WordPress" rewrite block', 'helix' ),
							)
						),
						array( 'htaccess' => $htaccess_state )
					)
				);
			return $r;
		}

		if ( ! $tested ) {
			$r->limitation( __( 'The permalink could not be tested with a loopback request (no published post or the request failed).', 'helix' ) );
		}
		if ( ! $apache ) {
			$r->limitation( __( 'Rewrite configuration on this web server type cannot be read; only the live request result is used.', 'helix' ) );
		}
		$r->status( 'pass' )
			/* translators: %s: permalink structure */
			->message( sprintf( __( 'Pretty permalinks (%s) are configured and working.', 'helix' ), $structure ) );
		if ( ! $tested ) {
			/* translators: %s: permalink structure */
			$r->status( 'info' )->message( sprintf( __( 'Pretty permalinks (%s) are configured; they could not be verified with a live request.', 'helix' ), $structure ) );
		}
		return $r;
	}

	/**
	 * Check: REST API.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_rest_api( ScanContext $ctx ) {
		$r       = $this->result( 'rest_api' );
		$url     = get_rest_url();
		$res     = $ctx->http()->loopback_request( $url, array( 'timeout' => 8 ) );
		$json    = json_decode( (string) $res['body'], true );
		$valid   = is_array( $json ) && isset( $json['namespaces'] );
		$covered = self::covered_by( 'rest' );

		$restricted_filters = has_filter( 'rest_authentication_errors' );
		$r->data(
			array(
				'url'                     => (string) wp_parse_url( $url, PHP_URL_PATH ) . ( wp_parse_url( $url, PHP_URL_QUERY ) ? '?' . wp_parse_url( $url, PHP_URL_QUERY ) : '' ),
				'code'                    => (int) $res['code'],
				'time_ms'                 => $res['time_ms'],
				'valid_json'              => $valid,
				'namespaces'              => $valid ? count( (array) $json['namespaces'] ) : 0,
				'auth_filter_present'     => (bool) $restricted_filters,
				'error'                   => (string) $res['error'],
				'detailed_in_rest_module' => $covered,
			)
		);

		if ( $valid && 200 === (int) $res['code'] ) {
			$r->status( 'pass' )
				/* translators: 1: number of namespaces, 2: response time in ms */
				->message( sprintf( __( 'The REST API responds (%1$d namespaces, %2$s ms).', 'helix' ), count( (array) $json['namespaces'] ), number_format_i18n( (float) $res['time_ms'] ) ) );
			return $r;
		}

		$code = (int) $res['code'];
		if ( '' !== $res['error'] ) {
			$title = __( 'The REST API could not be reached by a loopback request', 'helix' );
			/* translators: %s: error */
			$desc     = sprintf( __( 'The request to the site\'s own REST API failed: %s', 'helix' ), $res['error'] );
			$severity = 'medium';
			$conf     = 'possible';
			$key      = 'loopback_failed';
		} elseif ( 401 === $code || 403 === $code ) {
			$title = __( 'The REST API is blocked for unauthenticated requests', 'helix' );
			/* translators: %d: HTTP status */
			$desc     = sprintf( __( 'The REST API index returned HTTP %d to an anonymous request. A security plugin or server rule may be restricting it; the block editor and many plugins need the REST API.', 'helix' ), $code );
			$severity = 'low';
			$conf     = 'likely';
			$key      = 'restricted';
		} else {
			$title = __( 'The REST API is not responding correctly', 'helix' );
			/* translators: %d: HTTP status */
			$desc     = sprintf( __( 'The REST API index returned HTTP %d or a response that is not valid JSON.', 'helix' ), $code );
			$severity = 'high';
			$conf     = $code >= 500 || 404 === $code ? 'confirmed' : 'likely';
			$key      = 'broken';
		}

		$r->status( 'restricted' === $key ? 'warn' : 'fail' )->message( $title );
		if ( $covered ) {
			$r->message( $title . ' ' . __( 'Details and the related issue are reported under REST API & integrations.', 'helix' ) );
			return $r;
		}
		$r->finding(
			$this->make_finding(
				'rest_api',
				$key,
				$severity,
				$conf,
				$title,
				$desc,
				array(
					'what'               => __( 'The WordPress REST API is unavailable or restricted.', 'helix' ),
					'why'                => __( 'The block editor, Site Health, many plugins and integrations rely on the REST API.', 'helix' ),
					'impact'             => __( 'Editor errors ("Updating failed"), broken plugin features and integrations.', 'helix' ),
					'how'                => __( 'Check security plugins and server/firewall rules that block /wp-json/, re-save permalinks, and review PHP errors returned by the endpoint.', 'helix' ),
					'current'            => '' !== $res['error'] ? $res['error'] : 'HTTP ' . $code,
					'suggested'          => 'HTTP 200 + JSON',
					'where'              => __( 'Security plugin settings, server configuration or the plugin causing the error', 'helix' ),
					'hosting_access'     => 'loopback_failed' === $key,
					'developer_required' => 'broken' === $key,
				),
				array(
					'code'  => $code,
					'error' => (string) $res['error'],
				),
				'core'
			)
		);
		return $r;
	}

	/**
	 * Check: XML-RPC.
	 *
	 * @return CheckResult
	 */
	private function check_xmlrpc() {
		$r = $this->result( 'xmlrpc' );
		/** This filter is documented in wp-includes/class-wp-xmlrpc-server.php */
		$enabled  = (bool) apply_filters( 'xmlrpc_enabled', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		$file     = file_exists( ABSPATH . 'xmlrpc.php' );
		$methods  = has_filter( 'xmlrpc_methods' );
		$pingback = 'open' === get_option( 'default_ping_status' );

		$r->data(
			array(
				'file_present'        => $file,
				'xmlrpc_enabled'      => $enabled,
				'methods_filtered'    => (bool) $methods,
				'default_ping_status' => (string) get_option( 'default_ping_status' ),
				'jetpack_active'      => class_exists( 'Jetpack' ),
			)
		);

		if ( ! $file ) {
			$r->status( 'pass' )->message( __( 'xmlrpc.php is not present; XML-RPC is unavailable.', 'helix' ) );
			return $r;
		}
		if ( ! $enabled ) {
			$r->status( 'pass' )->message( __( 'XML-RPC authenticated methods are disabled by a filter (pingback methods may still respond unless removed).', 'helix' ) );
			return $r;
		}

		$message = __( 'XML-RPC is enabled.', 'helix' );
		if ( Environment::is_local() ) {
			$r->status( 'info' )->message( $message . ' ' . __( 'Exposure is not assessed on local development sites.', 'helix' ) );
			return $r;
		}
		if ( self::covered_by( 'security' ) ) {
			$r->status( 'info' )->message( $message . ' ' . __( 'Its exposure is assessed in the Security audit.', 'helix' ) );
			return $r;
		}
		$r->status( 'warn' )
			->message( $message )
			->finding(
				$this->make_finding(
					'xmlrpc',
					'enabled',
					'low',
					'possible',
					__( 'XML-RPC is enabled', 'helix' ),
					__( 'xmlrpc.php accepts requests. It is rarely needed today (the REST API replaced it) and is a frequent target of password-guessing and pingback abuse.', 'helix' ),
					array(
						'what'               => __( 'The legacy XML-RPC API is active.', 'helix' ),
						'why'                => __( 'It allows many login attempts per request and pingback DDoS amplification.', 'helix' ),
						'impact'             => __( 'Brute-force load and abuse of the site against others.', 'helix' ),
						'how'                => __( 'If no app (old mobile apps, Jetpack, some publishing tools) needs it, disable it with a security plugin or block xmlrpc.php at the server.', 'helix' ),
						'current'            => __( 'enabled', 'helix' ),
						'suggested'          => __( 'disabled (unless required)', 'helix' ),
						'where'              => __( 'Security plugin or server configuration', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
					),
					array( 'pingbacks_open' => $pingback ),
					'core'
				)
			);
		return $r;
	}

	/**
	 * Check: WP-Cron configuration (events are analysed by the Cron module).
	 *
	 * @return CheckResult
	 */
	private function check_wp_cron() {
		$r         = $this->result( 'wp_cron' );
		$disabled  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$alternate = defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON;
		$lock      = defined( 'WP_CRON_LOCK_TIMEOUT' ) ? (int) WP_CRON_LOCK_TIMEOUT : 60;
		$crons     = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$events    = 0;
		$overdue   = 0;
		$oldest    = 0;
		$now       = time();
		foreach ( (array) $crons as $ts => $hooks ) {
			foreach ( (array) $hooks as $hook => $instances ) {
				$events += count( (array) $instances );
				if ( (int) $ts < $now - HOUR_IN_SECONDS ) {
					$overdue += count( (array) $instances );
					if ( 0 === $oldest || (int) $ts < $oldest ) {
						$oldest = (int) $ts;
					}
				}
			}
		}
		$doing = get_transient( 'doing_cron' );

		$r->data(
			array(
				'DISABLE_WP_CRON'      => $disabled,
				'ALTERNATE_WP_CRON'    => $alternate,
				'WP_CRON_LOCK_TIMEOUT' => $lock,
				'events'               => $events,
				'overdue_1h'           => $overdue,
				'oldest_overdue'       => $oldest ? gmdate( 'c', $oldest ) : null,
				'lock_active'          => false !== $doing,
			)
		);

		if ( $disabled ) {
			$r->status( 'info' )
				->message( __( 'WP-Cron is disabled on page loads (DISABLE_WP_CRON). Scheduled tasks rely on a real server cron job calling wp-cron.php.', 'helix' ) )
				->limitation( __( 'Whether a server cron job exists cannot be detected from inside WordPress; overdue events (Cron module) are the best indicator.', 'helix' ) );
			return $r;
		}
		if ( $alternate ) {
			$r->status( 'info' )->message( __( 'ALTERNATE_WP_CRON is enabled: cron runs through a redirect on page loads, which can add a redirect for visitors.', 'helix' ) );
			return $r;
		}
		$r->status( 'pass' )
			/* translators: %d: number of events */
			->message( sprintf( _n( 'WP-Cron runs on page loads (default); %d scheduled event.', 'WP-Cron runs on page loads (default); %d scheduled events.', $events, 'helix' ), $events ) );
		if ( Environment::is_local() && $overdue > 0 ) {
			$r->limitation( __( 'On a local site WP-Cron only runs while pages are being visited, so overdue events are expected.', 'helix' ) );
		}
		return $r;
	}

	/**
	 * Check: important constants.
	 *
	 * @return CheckResult
	 */
	private function check_constants() {
		$r      = $this->result( 'constants' );
		$names  = array(
			'WP_ENVIRONMENT_TYPE',
			'DISALLOW_FILE_EDIT',
			'DISALLOW_FILE_MODS',
			'FORCE_SSL_ADMIN',
			'WP_CACHE',
			'WP_POST_REVISIONS',
			'AUTOSAVE_INTERVAL',
			'EMPTY_TRASH_DAYS',
			'MEDIA_TRASH',
			'CONCATENATE_SCRIPTS',
			'COMPRESS_SCRIPTS',
			'COMPRESS_CSS',
			'ENFORCE_GZIP',
			'WP_HTTP_BLOCK_EXTERNAL',
			'WP_ACCESSIBLE_HOSTS',
			'WP_DISABLE_FATAL_ERROR_HANDLER',
			'WP_DEFAULT_THEME',
			'IMAGE_EDIT_OVERWRITE',
			'WP_ALLOW_REPAIR',
			'WP_ALLOW_MULTISITE',
			'DISABLE_WP_CRON',
			'WP_LANG_DIR',
			'UPLOADS',
			'COOKIE_DOMAIN',
			'WP_DEVELOPMENT_MODE',
		);
		$values = array();
		foreach ( $names as $name ) {
			$v = $this->constant_value( $name );
			if ( in_array( $name, array( 'WP_LANG_DIR' ), true ) && is_string( $v ) ) {
				$v = Environment::relative_path( $v );
			}
			$values[ $name ] = $v;
		}
		$r->data( array( 'constants' => $values ) );

		$local   = Environment::is_local();
		$prod    = Environment::is_production();
		$count   = 0;
		$wp_conf = __( 'wp-config.php', 'helix' );

		// WP_ALLOW_REPAIR exposes an unauthenticated repair page.
		if ( defined( 'WP_ALLOW_REPAIR' ) && WP_ALLOW_REPAIR ) {
			++$count;
			$r->finding(
				$this->make_finding(
					'constants',
					'allow_repair',
					$local ? 'low' : 'high',
					'confirmed',
					__( 'WP_ALLOW_REPAIR is enabled', 'helix' ),
					__( 'With WP_ALLOW_REPAIR, wp-admin/maint/repair.php can be opened by anyone without logging in and can start database repair/optimisation.', 'helix' ),
					array(
						'what'               => __( 'The database repair page is publicly accessible.', 'helix' ),
						'why'                => __( 'Anyone can trigger heavy database operations.', 'helix' ),
						'impact'             => __( 'Resource exhaustion and possible downtime.', 'helix' ),
						'how'                => __( 'Remove the WP_ALLOW_REPAIR line after the repair is done.', 'helix' ),
						'current'            => 'true',
						'suggested'          => __( 'not defined', 'helix' ),
						'where'              => $wp_conf,
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		// WP_CACHE vs advanced-cache.php drop-in.
		$wp_cache = defined( 'WP_CACHE' ) && WP_CACHE;
		$dropin   = file_exists( WP_CONTENT_DIR . '/advanced-cache.php' );
		if ( $wp_cache && ! $dropin ) {
			++$count;
			$r->finding(
				$this->make_finding(
					'constants',
					'wp_cache_without_dropin',
					'medium',
					'confirmed',
					__( 'WP_CACHE is enabled but advanced-cache.php is missing', 'helix' ),
					__( 'WP_CACHE tells WordPress to load the page-cache drop-in wp-content/advanced-cache.php, but the file does not exist — usually left over from a removed cache plugin.', 'helix' ),
					array(
						'what'               => __( 'Page cache constant without its drop-in.', 'helix' ),
						'why'                => __( 'No page cache is active although the configuration suggests one.', 'helix' ),
						'impact'             => __( 'Slower pages than expected; confusing cache behaviour.', 'helix' ),
						'how'                => __( 'Reconfigure the cache plugin so it recreates the drop-in, or set WP_CACHE to false if no page cache is used.', 'helix' ),
						'current'            => 'WP_CACHE = true, advanced-cache.php missing',
						'suggested'          => __( 'Drop-in present, or WP_CACHE false', 'helix' ),
						'where'              => $wp_conf,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array(),
					'dropin'
				)
			);
		} elseif ( ! $wp_cache && $dropin ) {
			++$count;
			$r->finding(
				$this->make_finding(
					'constants',
					'dropin_without_wp_cache',
					'low',
					'confirmed',
					__( 'advanced-cache.php exists but WP_CACHE is off', 'helix' ),
					__( 'A page-cache drop-in is installed but WordPress ignores it because WP_CACHE is not true.', 'helix' ),
					array(
						'what'               => __( 'Inactive page-cache drop-in.', 'helix' ),
						'why'                => __( 'The cache plugin may believe caching is active while it is not.', 'helix' ),
						'impact'             => __( 'No page caching; possibly a leftover file.', 'helix' ),
						'how'                => __( 'Set define( \'WP_CACHE\', true ); if the cache plugin is in use, otherwise remove the leftover drop-in manually.', 'helix' ),
						'current'            => 'WP_CACHE = false',
						'suggested'          => "define( 'WP_CACHE', true );",
						'where'              => $wp_conf,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array(),
					'dropin'
				)
			);
		}

		if ( defined( 'EMPTY_TRASH_DAYS' ) && 0 === (int) EMPTY_TRASH_DAYS ) {
			++$count;
			$r->finding(
				$this->make_finding(
					'constants',
					'trash_disabled',
					'low',
					'confirmed',
					__( 'The trash is disabled (EMPTY_TRASH_DAYS = 0)', 'helix' ),
					__( 'Deleting posts, pages and comments removes them permanently without a trash step.', 'helix' ),
					array(
						'what'               => __( 'No trash for content.', 'helix' ),
						'why'                => __( 'Accidental deletions cannot be undone without a backup.', 'helix' ),
						'impact'             => __( 'Permanent content loss by mistake.', 'helix' ),
						'how'                => __( 'Remove EMPTY_TRASH_DAYS or set it to a number of days such as 30.', 'helix' ),
						'current'            => '0',
						'suggested'          => '30',
						'where'              => $wp_conf,
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		if ( defined( 'WP_DISABLE_FATAL_ERROR_HANDLER' ) && WP_DISABLE_FATAL_ERROR_HANDLER && ! $local ) {
			++$count;
			$r->finding(
				$this->make_finding(
					'constants',
					'fatal_handler_disabled',
					'low',
					'confirmed',
					__( 'The fatal error handler (recovery mode) is disabled', 'helix' ),
					__( 'WP_DISABLE_FATAL_ERROR_HANDLER turns off recovery mode, so a fatal error in a plugin or theme cannot be recovered from the admin.', 'helix' ),
					array(
						'what'               => __( 'Recovery mode is off.', 'helix' ),
						'why'                => __( 'Recovery mode lets administrators log in and pause a broken plugin after a fatal error.', 'helix' ),
						'impact'             => __( 'A broken plugin can lock everyone out until files are edited over FTP.', 'helix' ),
						'how'                => __( 'Remove WP_DISABLE_FATAL_ERROR_HANDLER unless another error handler is in place.', 'helix' ),
						'current'            => 'true',
						'suggested'          => __( 'not defined', 'helix' ),
						'where'              => $wp_conf,
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		if ( ! $local && ! defined( 'WP_ENVIRONMENT_TYPE' ) && ! ( function_exists( 'getenv' ) && getenv( 'WP_ENVIRONMENT_TYPE' ) ) ) {
			++$count;
			$r->finding(
				$this->make_finding(
					'constants',
					'environment_type_unset',
					'low',
					'informational',
					__( 'WP_ENVIRONMENT_TYPE is not set', 'helix' ),
					__( 'WordPress assumes "production" when the environment type is not set. Setting it explicitly lets WordPress, plugins and Helix tell production, staging and development apart.', 'helix' ),
					array(
						'what'               => __( 'Environment type is implicit.', 'helix' ),
						'why'                => __( 'Staging copies otherwise behave like production (e.g. send emails, get indexed).', 'helix' ),
						'impact'             => __( 'Environment-specific safeguards cannot apply.', 'helix' ),
						'how'                => __( 'Add define( \'WP_ENVIRONMENT_TYPE\', \'production\' ); (or staging/development) to wp-config.php.', 'helix' ),
						'current'            => __( 'not defined', 'helix' ),
						'suggested'          => "define( 'WP_ENVIRONMENT_TYPE', 'production' );",
						'where'              => $wp_conf,
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => 'low',
					)
				)
			);
		}

		if ( $prod && ! self::covered_by( 'security' ) && ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) && ! ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) ) {
			++$count;
			$r->finding(
				$this->make_finding(
					'constants',
					'file_edit_enabled',
					'low',
					'confirmed',
					__( 'The built-in plugin and theme file editor is enabled', 'helix' ),
					__( 'Administrators can edit PHP files from the dashboard; a stolen admin account can then run arbitrary code.', 'helix' ),
					array(
						'what'               => __( 'File editor enabled.', 'helix' ),
						'why'                => __( 'It turns an admin account compromise into code execution and makes typos fatal.', 'helix' ),
						'impact'             => __( 'Site takeover after account compromise; accidental white screens.', 'helix' ),
						'how'                => __( 'Add define( \'DISALLOW_FILE_EDIT\', true ); to wp-config.php.', 'helix' ),
						'current'            => __( 'not defined', 'helix' ),
						'suggested'          => "define( 'DISALLOW_FILE_EDIT', true );",
						'where'              => $wp_conf,
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		if ( $prod && 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) && 'https' !== wp_parse_url( site_url(), PHP_URL_SCHEME ) && ! ( defined( 'FORCE_SSL_ADMIN' ) && FORCE_SSL_ADMIN ) ) {
			++$count;
			$r->finding(
				$this->make_finding(
					'constants',
					'force_ssl_admin_off',
					'low',
					'likely',
					__( 'Admin is not forced to HTTPS', 'helix' ),
					__( 'The site uses HTTPS but the WordPress Address is http and FORCE_SSL_ADMIN is not set, so admin logins may travel over plain HTTP.', 'helix' ),
					array(
						'what'               => __( 'Admin area not forced to HTTPS.', 'helix' ),
						'why'                => __( 'Login cookies could be sent unencrypted.', 'helix' ),
						'impact'             => __( 'Account hijacking on untrusted networks.', 'helix' ),
						'how'                => __( 'Set the WordPress Address to https and/or define FORCE_SSL_ADMIN as true.', 'helix' ),
						'current'            => __( 'not defined', 'helix' ),
						'suggested'          => "define( 'FORCE_SSL_ADMIN', true );",
						'where'              => $wp_conf,
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		// Unlimited revisions are an observation (info) — they only grow the database.
		$revisions = defined( 'WP_POST_REVISIONS' ) ? WP_POST_REVISIONS : true;
		$r->data(
			array(
				'revisions_limit'       => true === $revisions || -1 === $revisions ? __( 'unlimited', 'helix' ) : ( false === $revisions ? 0 : (int) $revisions ),
				'advanced_cache_dropin' => $dropin,
			)
		);

		$set = 0;
		foreach ( $values as $v ) {
			if ( null !== $v ) {
				++$set;
			}
		}
		if ( $count ) {
			$r->status( 'warn' )
				/* translators: %d: number */
				->message( sprintf( _n( '%d constant needs attention.', '%d constants need attention.', $count, 'helix' ), $count ) );
		} else {
			$r->status( 'pass' )
				/* translators: 1: number of defined constants, 2: number of reviewed constants */
				->message( sprintf( __( '%1$d of %2$d reviewed constants are defined; none needs attention.', 'helix' ), $set, count( $names ) ) );
		}
		return $r;
	}
}
