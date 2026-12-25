<?php
/**
 * Files and permissions diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\Modules\Files\CoreChecksums;
use Helix\Diagnostics\Modules\Security\CodeScanner;
use Helix\Diagnostics\Modules\Security\ExposureProbe;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;

/**
 * File permissions, missing critical files, publicly reachable sensitive files (tested with
 * loopback requests to the site itself) and core file integrity against the official
 * checksums. Read-only: never changes permissions or files.
 */
class FilesModule extends Module {

	/**
	 * Core files verified per pass.
	 */
	const CORE_BATCH = 400;

	/**
	 * Seconds a batched pass may use.
	 */
	const PASS_SECONDS = 2.0;

	/**
	 * Most per-file findings per kind.
	 */
	const MAX_FILE_FINDINGS = 30;

	/**
	 * Core files that site owners commonly delete on purpose.
	 *
	 * @var string[]
	 */
	const OPTIONAL_CORE_FILES = array( 'readme.html', 'license.txt', 'wp-config-sample.php', 'wp-admin/install.php', 'wp-admin/setup-config.php', 'xmlrpc.php', 'wp-links-opml.php', 'wp-trackback.php' );

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'files';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Files & permissions', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Writable paths, exposed sensitive files and core file integrity.', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function checks(): array {
		return array(
			'permissions'     => __( 'File and directory permissions', 'helix' ),
			'critical_files'  => __( 'Critical files present', 'helix' ),
			'sensitive_files' => __( 'Publicly accessible sensitive files', 'helix' ),
			'core_integrity'  => __( 'Core file integrity (official checksums)', 'helix' ),
			'core_unexpected' => __( 'Unexpected files in WordPress core folders', 'helix' ),
		);
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Scan context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'permissions':
				return $this->check_permissions( $check );
			case 'critical_files':
				return $this->check_critical_files( $check );
			case 'sensitive_files':
				return $this->check_sensitive_files( $check, $ctx );
			case 'core_integrity':
				return $this->check_core_integrity( $check, $ctx );
			case 'core_unexpected':
				return $this->check_core_unexpected( $check, $ctx );
		}
		return $this->unknown_check( $check );
	}

	/**
	 * Status for a list of findings.
	 *
	 * @param Finding[] $findings Findings.
	 * @return string
	 */
	private function status_for( array $findings ) {
		$status = 'pass';
		foreach ( $findings as $finding ) {
			$sev = $finding->get_severity();
			if ( in_array( $sev, array( 'critical', 'high' ), true ) ) {
				return 'fail';
			}
			if ( in_array( $sev, array( 'medium', 'low' ), true ) ) {
				$status = 'warn';
			} elseif ( 'pass' === $status ) {
				$status = 'info';
			}
		}
		return $status;
	}

	/**
	 * Location of wp-config.php (ABSPATH or one level up), or ''.
	 *
	 * @return string
	 */
	private function wp_config_path() {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname( ABSPATH ) . '/wp-config.php';
		if ( @file_exists( $up ) && ! @file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return $up;
		}
		return '';
	}

	/*
	 * ---------------------------------------------------------------------
	 * Permissions
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Permissions of key paths.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_permissions( $check ) {
		$result  = $this->result( $check );
		$uploads = wp_get_upload_dir();
		$targets = array(
			'wp-config.php' => $this->wp_config_path(),
			'.htaccess'     => file_exists( ABSPATH . '.htaccess' ) ? ABSPATH . '.htaccess' : '',
			'wp-content'    => WP_CONTENT_DIR,
			'uploads'       => isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '',
			'plugins'       => WP_PLUGIN_DIR,
			'themes'        => get_theme_root(),
		);
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$targets['mu-plugins'] = WPMU_PLUGIN_DIR;
		}
		$windows = 'Windows' === PHP_OS_FAMILY;
		$rows    = array();
		$world   = array();
		foreach ( $targets as $label => $path ) {
			if ( '' === $path || ! @file_exists( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$rows[] = array(
					'item'   => $label,
					'path'   => '' === $path ? '' : Environment::relative_path( $path ),
					'exists' => false,
				);
				continue;
			}
			$perms  = @fileperms( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$mode   = false === $perms ? null : substr( sprintf( '%o', $perms ), -4 );
			$ww     = ! $windows && false !== $perms && ( $perms & 0002 );
			$row    = array(
				'item'            => $label,
				'path'            => Environment::relative_path( $path ),
				'exists'          => true,
				'type'            => is_dir( $path ) ? 'directory' : 'file',
				'writable_by_php' => wp_is_writable( $path ),
				'mode'            => $windows ? null : $mode,
				'world_writable'  => $windows ? null : (bool) $ww,
			);
			$rows[] = $row;
			if ( $ww ) {
				$world[ $label ] = $row;
			}
		}
		$result->data(
			array(
				'items' => $rows,
				'os'    => PHP_OS_FAMILY,
			)
		);

		if ( $windows ) {
			return $result->status( 'skip' )
				->message( __( 'Permission bits are not meaningful on Windows; writability by PHP is listed for information.', 'helix' ) )
				->limitation( __( 'On Windows, PHP reports synthetic Unix permission bits, so world-writable checks are skipped. Windows uses access control lists (ACLs) instead; review them in the folder\'s Security properties if needed.', 'helix' ) );
		}
		$result->limitation( __( 'Being writable by PHP is normal for wp-content and uploads and is not reported as a vulnerability. Only world-writable paths are reported.', 'helix' ) );
		if ( empty( $world ) ) {
			return $result->status( 'pass' )->message( __( 'No key file or directory is world-writable.', 'helix' ) );
		}
		foreach ( $world as $label => $row ) {
			$is_dir    = 'directory' === $row['type'];
			$suggested = $is_dir ? '0755' : ( 'wp-config.php' === $label ? '0640 / 0600' : '0644' );
			$result->finding(
				$this->finding( $check, 'medium', __( 'A key file or directory is world-writable', 'helix' ) )
					->confidence( 'likely' )
					/* translators: 1: path, 2: mode */
					->description( sprintf( __( '%1$s has permissions %2$s: every user account on the server can modify it. On shared hosting another compromised account could inject code.', 'helix' ), $row['path'], (string) $row['mode'] ) )
					->evidence(
						array(
							'path' => $row['path'],
							'mode' => $row['mode'],
						)
					)
					->source( 'server', 'permissions', $row['path'] )
					->recommendation(
						array(
							'what'               => __( 'World-writable permission bit set.', 'helix' ),
							'why'                => __( 'Anyone with any access to the server can change the file or add files to the directory.', 'helix' ),
							'impact'             => 'wp-config.php' === $label ? __( 'Database credentials and the whole site.', 'helix' ) : __( 'Code and files stored in this location.', 'helix' ),
							'how'                => $is_dir
								? __( 'Set the directory to 755 (chmod 755) with your file manager, SFTP client or SSH. Ask the host if PHP then cannot write; it should run as the file owner.', 'helix' )
								: __( 'Set the file to 644 (wp-config.php: 640 or 600) with your file manager, SFTP client or SSH.', 'helix' ),
							'current'            => (string) $row['mode'],
							'suggested'          => $suggested,
							'where'              => $row['path'],
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => 'medium',
						)
					)
					->fingerprint_parts( array( 'files', 'permissions', 'world_writable', $label ) )
			);
		}
		/* translators: %d: number of paths */
		return $result->status( 'warn' )->message( sprintf( _n( '%d key path is world-writable.', '%d key paths are world-writable.', count( $world ), 'helix' ), count( $world ) ) );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Critical files
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Critical files present.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_critical_files( $check ) {
		global $is_apache;
		$result   = $this->result( $check );
		$findings = array();
		$items    = array();

		foreach ( array( 'index.php', 'wp-load.php', 'wp-settings.php', 'wp-blog-header.php', 'wp-login.php' ) as $file ) {
			$exists  = file_exists( ABSPATH . $file );
			$items[] = array(
				'file'   => $file,
				'exists' => $exists,
			);
			if ( ! $exists ) {
				$findings[] = $this->finding( $check, 'high', __( 'A WordPress bootstrap file is missing', 'helix' ) )
					->confidence( 'confirmed' )
					/* translators: %s: file */
					->description( sprintf( __( '%s is missing from the WordPress folder. Requests that rely on it fail.', 'helix' ), $file ) )
					->evidence( array( 'file' => $file ) )
					->source( 'core', 'WordPress', $file )
					->recommendation(
						array(
							'what'               => __( 'Missing core file.', 'helix' ),
							'why'                => __( 'WordPress cannot serve pages or logins without it.', 'helix' ),
							'impact'             => __( 'Front end or login, depending on the file.', 'helix' ),
							'how'                => __( 'Re-upload the file from a fresh download of the same WordPress version, or use Dashboard → Updates → Re-install.', 'helix' ),
							'current'            => __( 'Missing', 'helix' ),
							'suggested'          => __( 'Present (official copy)', 'helix' ),
							'where'              => $file,
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => 'high',
						)
					)
					->fingerprint_parts( array( 'files', 'critical_files', 'missing', $file ) );
			}
		}

		$config  = $this->wp_config_path();
		$items[] = array(
			'file'     => 'wp-config.php',
			'exists'   => '' !== $config,
			'location' => '' === $config ? null : ( ABSPATH . 'wp-config.php' === $config ? 'wordpress-root' : 'parent-directory' ),
		);

		// .htaccess on Apache/LiteSpeed with pretty permalinks.
		$permalinks = (string) get_option( 'permalink_structure' );
		$htaccess   = ABSPATH . '.htaccess';
		if ( $is_apache && '' !== $permalinks ) {
			$exists  = file_exists( $htaccess );
			$content = $exists ? (string) @file_get_contents( $htaccess, false, null, 0, 65536 ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$has_wp  = false !== stripos( $content, 'RewriteRule' ) && false !== stripos( $content, 'index.php' );
			$items[] = array(
				'file'          => '.htaccess',
				'exists'        => $exists,
				'rewrite_rules' => $has_wp,
			);
			if ( ! $exists || ! $has_wp ) {
				$findings[] = $this->finding( $check, ! $exists ? 'medium' : 'low', ! $exists ? __( '.htaccess is missing while pretty permalinks are used', 'helix' ) : __( '.htaccess has no WordPress rewrite rules', 'helix' ) )
					->confidence( 'possible' )
					->description( __( 'On Apache and LiteSpeed, pretty permalinks need rewrite rules (normally in .htaccess). Without them every page except the home page can return 404 — unless the rules live in the server configuration instead.', 'helix' ) )
					->evidence(
						array(
							'permalink_structure' => $permalinks,
							'htaccess_exists'     => $exists,
						)
					)
					->source( 'server', 'htaccess', '.htaccess' )
					->recommendation(
						array(
							'what'               => __( 'WordPress rewrite rules not found in .htaccess.', 'helix' ),
							'why'                => __( 'Pretty permalinks depend on them.', 'helix' ),
							'impact'             => __( 'All posts and pages except the home page.', 'helix' ),
							'how'                => __( 'Visit Settings → Permalinks and click Save Changes; WordPress writes the rules if .htaccess is writable. Otherwise add the standard "# BEGIN WordPress" block manually.', 'helix' ),
							'current'            => $exists ? __( 'No rewrite rules', 'helix' ) : __( 'Missing', 'helix' ),
							'suggested'          => __( 'Standard WordPress rewrite block', 'helix' ),
							'where'              => '.htaccess',
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => ! $exists ? 'medium' : 'low',
						)
					)
					->fingerprint_parts( array( 'files', 'critical_files', 'htaccess', $exists ? 'no_rules' : 'missing' ) );
			}
		}

		// "Silence is golden" index files that WordPress ships.
		$silence = array(
			'wp-content/index.php'         => WP_CONTENT_DIR . '/index.php',
			'wp-content/plugins/index.php' => WP_PLUGIN_DIR . '/index.php',
			'wp-content/themes/index.php'  => get_theme_root() . '/index.php',
		);
		foreach ( $silence as $label => $path ) {
			$exists  = file_exists( $path );
			$items[] = array(
				'file'   => Environment::relative_path( $path ),
				'exists' => $exists,
			);
			if ( ! $exists ) {
				$rel        = Environment::relative_path( $path );
				$findings[] = $this->finding( $check, 'low', __( 'A protective index.php file is missing', 'helix' ) )
					->confidence( 'confirmed' )
					/* translators: %s: file */
					->description( sprintf( __( '%s is missing. WordPress ships these empty files so that the folder contents are not listed when the server has directory listing enabled.', 'helix' ), $rel ) )
					->evidence( array( 'file' => $rel ) )
					->source( 'core', 'WordPress', $rel )
					->recommendation(
						array(
							'what'               => __( 'Missing "Silence is golden" index file.', 'helix' ),
							'why'                => __( 'Without it, a server with directory listing on shows every plugin or theme folder name and version.', 'helix' ),
							'impact'             => __( 'Information disclosure only.', 'helix' ),
							'how'                => __( 'Create the file with the content "<?php // Silence is golden." and disable directory listing on the server.', 'helix' ),
							'current'            => __( 'Missing', 'helix' ),
							'suggested'          => __( 'Present', 'helix' ),
							'where'              => $rel,
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => 'low',
						)
					)
					->fingerprint_parts( array( 'files', 'critical_files', 'silence', $label ) );
			}
		}

		$result->data( array( 'files' => $items ) );
		if ( '' === $config ) {
			$result->limitation( __( 'wp-config.php was not found in the WordPress folder or its parent; the site may load its configuration in a custom way.', 'helix' ) );
		}
		foreach ( $findings as $finding ) {
			$result->finding( $finding );
		}
		if ( empty( $findings ) ) {
			return $result->status( 'pass' )->message( __( 'All critical files are present.', 'helix' ) );
		}
		/* translators: %d: number of problems */
		return $result->status( $this->status_for( $findings ) )->message( sprintf( _n( '%d critical file problem.', '%d critical file problems.', count( $findings ), 'helix' ), count( $findings ) ) );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Sensitive files (loopback, batched)
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Probe definitions: id => [ url, title, severity ].
	 *
	 * @return array
	 */
	private function sensitive_probes() {
		$debug_url = content_url( '/debug.log' );
		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== WP_DEBUG_LOG ) {
			$debug_url = $this->url_for_file( WP_DEBUG_LOG );
		}
		$probes = array(
			'debug_log'       => array( $debug_url, __( 'The debug log is publicly accessible', 'helix' ), 'high' ),
			'env'             => array( site_url( '/.env' ), __( 'A .env file is publicly accessible', 'helix' ), 'critical' ),
			'git'             => array( site_url( '/.git/HEAD' ), __( 'The .git repository is publicly accessible', 'helix' ), 'high' ),
			'wp_config_bak'   => array( site_url( '/wp-config.php.bak' ), __( 'A wp-config.php backup is publicly downloadable', 'helix' ), 'critical' ),
			'wp_config_tilde' => array( site_url( '/wp-config.php~' ), __( 'A wp-config.php backup is publicly downloadable', 'helix' ), 'critical' ),
			'wp_config_old'   => array( site_url( '/wp-config.old' ), __( 'A wp-config.php backup is publicly downloadable', 'helix' ), 'critical' ),
			'wp_config_save'  => array( site_url( '/wp-config.php.save' ), __( 'A wp-config.php backup is publicly downloadable', 'helix' ), 'critical' ),
			'wp_config_orig'  => array( site_url( '/wp-config.php.orig' ), __( 'A wp-config.php backup is publicly downloadable', 'helix' ), 'critical' ),
			'wp_config_src'   => array( site_url( '/wp-config.php' ), __( 'wp-config.php is served as source code', 'helix' ), 'critical' ),
			'readme'          => array( site_url( '/readme.html' ), __( 'readme.html is publicly accessible', 'helix' ), 'low' ),
			'install'         => array( site_url( '/wp-admin/install.php' ), __( 'The WordPress installer is reachable', 'helix' ), 'critical' ),
		);
		return array_filter(
			$probes,
			static function ( $p ) {
				return '' !== $p[0];
			}
		);
	}

	/**
	 * Public URL of a file inside the install, or ''.
	 *
	 * @param string $abs Absolute path.
	 * @return string
	 */
	private function url_for_file( $abs ) {
		$abs     = str_replace( '\\', '/', (string) $abs );
		$content = rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ) . '/';
		$cmp     = 'Windows' === PHP_OS_FAMILY ? 'strtolower' : 'strval';
		if ( 0 === strpos( $cmp( $abs ), $cmp( $content ) ) ) {
			return content_url( '/' . substr( $abs, strlen( $content ) ) );
		}
		$path = ExposureProbe::url_path_for_file( $abs );
		if ( '' === $path ) {
			return '';
		}
		return home_url( $path );
	}

	/**
	 * Evaluate one probe response. Returns [ exposed(bool), evidence(array) ].
	 *
	 * @param string $id Probe id.
	 * @param array  $r  ExposureProbe::fetch() result.
	 * @return array
	 */
	private function evaluate_probe( $id, array $r ) {
		if ( ! ExposureProbe::has_content( $r['code'] ) ) {
			return array( false, array() );
		}
		$body = (string) $r['body'];
		$html = ExposureProbe::looks_like_html( $body );
		switch ( $id ) {
			case 'debug_log':
				$n = preg_match_all( '/\bPHP (?:Fatal error|Warning|Notice|Deprecated|Parse error|Stack trace)\b|^\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}[^\]]*\]/m', $body );
				return array( ! $html && $n > 0, array( 'log_lines_seen' => (int) $n ) );
			case 'env':
				$n = preg_match_all( '/^\s*(?:export\s+)?[A-Z][A-Z0-9_]{1,60}\s*=/m', $body );
				$s = preg_match_all( '/^\s*(?:export\s+)?[A-Z0-9_]*(?:PASS|SECRET|KEY|TOKEN|DB_|DATABASE|AUTH|SALT)[A-Z0-9_]*\s*=/m', $body );
				return array(
					! $html && $n > 0,
					array(
						'variables'           => (int) $n,
						'sensitive_variables' => (int) $s,
					),
				);
			case 'git':
				$t = trim( $body );
				return array( (bool) preg_match( '#^ref:\s*refs/|^[0-9a-f]{40}$#', $t ), array() );
			case 'wp_config_bak':
			case 'wp_config_tilde':
			case 'wp_config_old':
			case 'wp_config_save':
			case 'wp_config_orig':
			case 'wp_config_src':
				$hit = (bool) preg_match( '/define\s*\(\s*[\'"]DB_(?:NAME|USER|PASSWORD|HOST)[\'"]/', $body );
				return array( $hit, array( 'database_constants_visible' => $hit ) );
			case 'readme':
				return array( (bool) preg_match( '/WordPress.{0,40}ReadMe|Semantic Personal Publishing Platform/is', substr( $body, 0, 4096 ) ), array() );
			case 'install':
				if ( false !== stripos( $body, 'Already Installed' ) || preg_match( '/<h1>[^<]*already installed/i', $body ) ) {
					return array( false, array( 'already_installed_page' => true ) );
				}
				$hit = (bool) preg_match( '/id=["\']setup["\']|name=["\']weblog_title["\']|id=["\']language-chooser["\']/i', $body );
				return array( $hit, array( 'install_form_visible' => $hit ) );
		}
		return array( false, array() );
	}

	/**
	 * Publicly accessible sensitive files.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_sensitive_files( $check, ScanContext $ctx ) {
		$result = $this->result( $check );
		$probes = $this->sensitive_probes();
		$key    = 'files.sensitive';
		$done   = $ctx->state( $key );
		$done   = is_array( $done ) ? $done : array();
		$start  = microtime( true );
		$ran    = false;
		foreach ( $probes as $id => $probe ) {
			if ( isset( $done[ $id ] ) ) {
				continue;
			}
			if ( $ran && ( microtime( true ) - $start > self::PASS_SECONDS || $ctx->time_left() < 1.0 ) ) {
				$ctx->set_state( $key, $done );
				$ctx->again( $check );
				/* translators: 1: done, 2: total */
				return $result->status( 'info' )->message( sprintf( __( 'Testing sensitive URLs: %1$d of %2$d…', 'helix' ), count( $done ), count( $probes ) ) );
			}
			// Static files: HEAD first, then a ranged GET. PHP endpoints cost the same either way, so GET directly.
			$static                     = in_array( $id, array( 'debug_log', 'env', 'git', 'wp_config_bak', 'wp_config_tilde', 'wp_config_old', 'wp_config_save', 'wp_config_orig' ), true );
			$r                          = ExposureProbe::fetch(
				$ctx,
				$probe[0],
				array(
					'range'    => $static,
					'get_only' => in_array( $id, array( 'wp_config_src', 'install' ), true ),
				)
			);
			list( $exposed, $evidence ) = $r['tested'] ? $this->evaluate_probe( $id, $r ) : array( false, array() );
			$done[ $id ]                = array(
				'probe'    => ExposureProbe::summary( $this->url_path( $probe[0] ), $r ),
				'tested'   => (bool) $r['tested'],
				'exposed'  => (bool) $exposed,
				'evidence' => $evidence,
			);
			$ran                        = true;
		}
		$ctx->set_state( $key, null );

		$rows     = array();
		$exposed  = array();
		$untested = array();
		foreach ( $probes as $id => $probe ) {
			$entry = isset( $done[ $id ] ) ? $done[ $id ] : null;
			if ( null === $entry ) {
				continue;
			}
			$rows[] = array_merge(
				$entry['probe'],
				array(
					'id'      => $id,
					'exposed' => $entry['exposed'],
				)
			);
			if ( ! $entry['tested'] ) {
				$untested[] = $entry['probe']['path'];
			} elseif ( $entry['exposed'] ) {
				$exposed[ $id ] = $entry;
			}
		}
		$result->data(
			array(
				'probes'   => $rows,
				'exposed'  => array_keys( $exposed ),
				'untested' => $untested,
			)
		)->limitation( __( 'Each URL is requested once from the server itself, without your login cookies. A file is only reported when the response actually contains the file\'s content, so custom 404 pages never count. A CDN or firewall may answer real visitors differently.', 'helix' ) );
		if ( $untested ) {
			/* translators: %s: paths */
			$result->limitation( sprintf( __( 'These URLs could not be tested (loopback request failed): %s', 'helix' ), implode( ', ', $untested ) ) );
		}
		if ( count( $untested ) === count( $rows ) && $rows ) {
			return $result->status( 'skip' )->message( __( 'The site could not request itself, so sensitive files were not tested.', 'helix' ) );
		}
		if ( empty( $exposed ) ) {
			/* translators: %d: number of URLs */
			return $result->status( 'pass' )->message( sprintf( __( 'None of the %d sensitive URLs tested is publicly readable.', 'helix' ), count( $rows ) - count( $untested ) ) );
		}

		$names = array();
		foreach ( $exposed as $id => $entry ) {
			$names[] = $entry['probe']['path'];
		}
		/* translators: %s: paths */
		$message = sprintf( __( 'Publicly readable: %s.', 'helix' ), implode( ', ', $names ) );
		if ( Environment::is_local() ) {
			return $result->status( 'info' )
				->message( $message . ' ' . __( 'This is a local development site, so this is shown as information only. On a public site it would be reported as an issue.', 'helix' ) )
				->data( array( 'held_back_on_local' => true ) );
		}
		$findings = array();
		foreach ( $exposed as $id => $entry ) {
			$findings[] = $this->sensitive_finding( $check, $id, $probes[ $id ], $entry );
		}
		foreach ( $findings as $finding ) {
			$result->finding( $finding );
		}
		return $result->status( $this->status_for( $findings ) )->message( $message );
	}

	/**
	 * Path (with query) of a URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function url_path( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		return ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Finding for an exposed sensitive file.
	 *
	 * @param string $check Check.
	 * @param string $id    Probe id.
	 * @param array  $probe Probe definition.
	 * @param array  $entry Probe result.
	 * @return Finding
	 */
	private function sensitive_finding( $check, $id, array $probe, array $entry ) {
		list( , $title, $severity ) = $probe;
		$path                       = $entry['probe']['path'];
		$deny                       = __( 'Block access at the web server: Apache "<FilesMatch> Require all denied" (or RedirectMatch 404) in .htaccess, nginx "location ~ /\\. { deny all; }" for dot-files.', 'helix' );
		switch ( $id ) {
			case 'debug_log':
				$desc = __( 'The PHP/WordPress debug log can be downloaded by anyone. Logs contain server paths, plugin names, database errors and sometimes personal data from requests.', 'helix' );
				$how  = __( 'Move the log outside the web root: define( \'WP_DEBUG_LOG\', \'/path/outside/public_html/debug.log\' ); or set WP_DEBUG_LOG to false on production. Then delete or block the public file.', 'helix' ) . ' ' . $deny;
				$imp  = __( 'Information disclosure that helps targeted attacks; possible personal data leak.', 'helix' );
				break;
			case 'env':
				$desc = __( 'An environment file is publicly downloadable. .env files usually hold database passwords, API keys and other secrets.', 'helix' );
				if ( empty( $entry['evidence']['sensitive_variables'] ) ) {
					$severity = 'high';
				}
				$how = __( 'Block the file immediately, move it outside the web root, and rotate every secret it contains (database password, API keys, salts).', 'helix' ) . ' ' . $deny;
				$imp = __( 'Credentials for the database and connected services.', 'helix' );
				break;
			case 'git':
				$desc = __( 'The .git folder can be downloaded. Tools can rebuild the full source code and history, including any credentials ever committed.', 'helix' );
				$how  = __( 'Deny access to /.git at the server, or deploy without the .git folder. Rotate any secrets that were ever committed.', 'helix' ) . ' ' . $deny;
				$imp  = __( 'Source code, history and possibly credentials.', 'helix' );
				break;
			case 'wp_config_src':
				$desc = __( 'Requesting wp-config.php returns its PHP source instead of executing it, so the database credentials and salts are public. PHP is probably not handling .php files for this path.', 'helix' );
				$how  = __( 'Fix the PHP handler for the site immediately (contact the host), then change the database password and generate new salts.', 'helix' );
				$imp  = __( 'Database credentials, salts and the whole site.', 'helix' );
				break;
			case 'readme':
				$desc = __( 'readme.html confirms that the site runs WordPress and links to version-specific documentation. On its own this is minor information disclosure.', 'helix' );
				$how  = __( 'Delete readme.html after each update or block it at the server. It is recreated by core updates.', 'helix' );
				$imp  = __( 'Fingerprinting only.', 'helix' );
				break;
			case 'install':
				$desc = __( 'wp-admin/install.php shows the installation form. Someone could install a new site on your domain or overwrite the configuration. This usually means WordPress cannot see its database tables.', 'helix' );
				$how  = __( 'Check the database connection and table prefix in wp-config.php right away; block wp-admin/install.php until the cause is fixed.', 'helix' );
				$imp  = __( 'The whole site.', 'helix' );
				break;
			default:
				$desc = __( 'A backup copy of wp-config.php can be downloaded as plain text. It contains the database name, user, password and the security salts.', 'helix' );
				$how  = __( 'Delete the backup file from the web root (keep backups outside public_html), then change the database password and regenerate the salts.', 'helix' ) . ' ' . $deny;
				$imp  = __( 'Database credentials, salts and the whole site.', 'helix' );
		}
		return $this->finding( $check, $severity, $title )
			->confidence( 'confirmed' )
			->description( $desc )
			->evidence(
				array_merge(
					array(
						'url'    => $path,
						'status' => $entry['probe']['code'],
					),
					$entry['evidence']
				)
			)
			->source( 'server', 'public-files', ltrim( $path, '/' ) )
			->recommendation(
				array(
					/* translators: %s: URL path */
					'what'               => sprintf( __( '%s returns its contents to anyone.', 'helix' ), $path ),
					'why'                => $desc,
					'impact'             => $imp,
					'how'                => $how,
					'current'            => __( 'Publicly readable', 'helix' ),
					'suggested'          => __( 'Not reachable (403/404)', 'helix' ),
					'where'              => __( 'Web server configuration and the file system', 'helix' ),
					'hosting_access'     => true,
					'developer_required' => in_array( $id, array( 'wp_config_src', 'install' ), true ),
					'priority'           => $severity,
				)
			)
			->fingerprint_parts( array( 'files', 'sensitive_files', $id ) );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Core integrity (batched)
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Skip result when checksums are unavailable.
	 *
	 * @param CheckResult $result Result.
	 * @param array       $sums   CoreChecksums::get() result.
	 * @return CheckResult
	 */
	private function checksums_unavailable( CheckResult $result, array $sums ) {
		$result->data(
			array(
				'version' => $sums['version'],
				'locale'  => $sums['locale'],
			)
		);
		if ( 'external_disabled' === $sums['error'] ) {
			return $result->status( 'skip' )
				->message( __( 'External reference checks are switched off, so core files were not compared with the official checksums.', 'helix' ) )
				->limitation( __( 'Enable "External reference checks" in Helix → Settings to fetch the public checksums from api.wordpress.org.', 'helix' ) );
		}
		if ( 'not_published' === $sums['error'] ) {
			return $result->status( 'skip' )
				/* translators: %s: version */
				->message( sprintf( __( 'WordPress.org publishes no checksums for version %s.', 'helix' ), $sums['version'] ) )
				->limitation( __( 'Development, beta and nightly versions, and some localised builds, have no official checksums.', 'helix' ) );
		}
		return $result->status( 'skip' )
			->message( __( 'The official checksums could not be downloaded.', 'helix' ) )
			->data( array( 'error' => ExposureProbe::short_error( $sums['error'] ) ) )
			/* translators: %s: error */
			->limitation( sprintf( __( 'api.wordpress.org could not be reached (%s). The check runs again with the next scan.', 'helix' ), ExposureProbe::short_error( $sums['error'] ) ) );
	}

	/**
	 * Core files against official checksums.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_core_integrity( $check, ScanContext $ctx ) {
		$result = $this->result( $check );
		$sums   = CoreChecksums::get( $ctx );
		if ( ! $sums['ok'] ) {
			$ctx->set_state( 'files.core', null );
			return $this->checksums_unavailable( $result, $sums );
		}
		$files = array_keys( $sums['checksums'] );
		$total = count( $files );
		$key   = 'files.core';
		$state = $ctx->state( $key );
		if ( ! is_array( $state ) || ! isset( $state['pos'] ) ) {
			$state = array(
				'pos'      => 0,
				'modified' => array(),
				'missing'  => array(),
				'more_mod' => 0,
				'more_mis' => 0,
			);
		}
		$start  = microtime( true );
		$end    = min( $total, (int) $state['pos'] + self::CORE_BATCH );
		$budget = max( 0.5, min( self::PASS_SECONDS, $ctx->time_left() ) );
		for ( $i = (int) $state['pos']; $i < $end; $i++ ) {
			$rel  = $files[ $i ];
			$path = ABSPATH . $rel;
			if ( ! file_exists( $path ) ) {
				if ( count( $state['missing'] ) < 300 ) {
					$state['missing'][] = $rel;
				} else {
					++$state['more_mis'];
				}
			} elseif ( md5_file( $path ) !== $sums['checksums'][ $rel ] ) {
				if ( count( $state['modified'] ) < 300 ) {
					$state['modified'][] = $rel;
				} else {
					++$state['more_mod'];
				}
			}
			if ( microtime( true ) - $start > $budget ) {
				++$i;
				break;
			}
		}
		$state['pos'] = $i;
		if ( $state['pos'] < $total ) {
			$ctx->set_state( $key, $state );
			$ctx->again( $check );
			/* translators: 1: done, 2: total */
			return $result->status( 'info' )->message( sprintf( __( 'Verifying core files: %1$d of %2$d…', 'helix' ), $state['pos'], $total ) );
		}
		$ctx->set_state( $key, null );

		$fallback = (bool) $sums['fallback'];
		$mod_php  = array();
		$mod_low  = array();
		$mod_info = array();
		foreach ( $state['modified'] as $rel ) {
			$ext = CodeScanner::ext( $rel );
			if ( in_array( $rel, array( 'readme.html', 'license.txt' ), true ) || ( $fallback && 'php' !== $ext ) ) {
				$mod_info[] = $rel;
			} elseif ( 'php' === $ext && 'wp-config-sample.php' !== $rel ) {
				$mod_php[] = $rel;
			} else {
				$mod_low[] = $rel;
			}
		}
		$mis_php  = array();
		$mis_low  = array();
		$mis_info = array();
		foreach ( $state['missing'] as $rel ) {
			if ( in_array( $rel, self::OPTIONAL_CORE_FILES, true ) ) {
				$mis_info[] = $rel;
			} elseif ( 'php' === CodeScanner::ext( $rel ) ) {
				$mis_php[] = $rel;
			} else {
				$mis_low[] = $rel;
			}
		}
		$result->data(
			array(
				'version'          => $sums['version'],
				'locale'           => $sums['locale'],
				'locale_fallback'  => $fallback,
				'files_checked'    => $total,
				'modified'         => count( $state['modified'] ) + (int) $state['more_mod'],
				'missing'          => count( $state['missing'] ) + (int) $state['more_mis'],
				'modified_files'   => array_slice( $state['modified'], 0, 200 ),
				'missing_files'    => array_slice( $state['missing'], 0, 200 ),
				'ignored_optional' => array_merge( $mis_info, $mod_info ),
			)
		)->limitation( __( 'Files inside wp-content (bundled themes and plugins) are not compared, because they are updated separately.', 'helix' ) );
		if ( $fallback ) {
			/* translators: %s: locale */
			$result->limitation( sprintf( __( 'No checksums are published for the "%s" build, so the en_US checksums were used and changes to non-PHP files were ignored.', 'helix' ), get_locale() ) );
		}

		$findings = array();
		$this->core_file_findings( $findings, $check, $mod_php, 'modified_php', 'high', 'likely' );
		$this->core_file_findings( $findings, $check, $mod_low, 'modified_other', 'low', 'likely' );
		$this->core_file_findings( $findings, $check, $mis_php, 'missing_php', 'medium', 'confirmed' );
		$this->core_file_findings( $findings, $check, $mis_low, 'missing_other', 'low', 'confirmed' );
		foreach ( $findings as $finding ) {
			$result->finding( $finding );
		}
		if ( empty( $findings ) ) {
			/* translators: 1: files, 2: version */
			return $result->status( 'pass' )->message( sprintf( __( 'All %1$d core files match the official WordPress %2$s checksums.', 'helix' ), $total, $sums['version'] ) );
		}
		/* translators: 1: modified, 2: missing */
		return $result->status( $this->status_for( $findings ) )->message( sprintf( __( '%1$d modified and %2$d missing core files.', 'helix' ), count( $mod_php ) + count( $mod_low ), count( $mis_php ) + count( $mis_low ) ) );
	}

	/**
	 * Per-file findings for one kind of core integrity problem (capped, overflow summarised).
	 *
	 * @param Finding[] $findings   Findings (by ref).
	 * @param string    $check      Check.
	 * @param string[]  $files      Relative files.
	 * @param string    $kind       Kind.
	 * @param string    $severity   Severity.
	 * @param string    $confidence Confidence.
	 * @return void
	 */
	private function core_file_findings( array &$findings, $check, array $files, $kind, $severity, $confidence ) {
		if ( empty( $files ) ) {
			return;
		}
		$titles   = array(
			'modified_php'   => __( 'Modified WordPress core file', 'helix' ),
			'modified_other' => __( 'Modified WordPress core asset', 'helix' ),
			'missing_php'    => __( 'Missing WordPress core file', 'helix' ),
			'missing_other'  => __( 'Missing WordPress core asset', 'helix' ),
		);
		$modified = 0 === strpos( $kind, 'modified' );
		$desc     = $modified
			? ( 'modified_php' === $kind
				? __( 'This core PHP file differs from the official release. Core files should never be edited: changes are lost on update, and modified core files are a common hiding place for malware.', 'helix' )
				: __( 'This core file (stylesheet, script or text) differs from the official release. Usually a manual edit or an incomplete update; occasionally injected code.', 'helix' ) )
			: __( 'This file belongs to the official WordPress release but is missing. Features that load it fail, typically after an interrupted update.', 'helix' );
		$how      = $modified
			? __( 'Re-install the same WordPress version (Dashboard → Updates → Re-install version) to restore the original files. If you did not change the file yourself, also review the site for malware and change passwords.', 'helix' )
			: __( 'Re-install the same WordPress version (Dashboard → Updates → Re-install version) or upload the file from a fresh download.', 'helix' );
		$shown    = array_slice( $files, 0, self::MAX_FILE_FINDINGS );
		foreach ( $shown as $rel ) {
			if ( 'wp-config-sample.php' === $rel ) {
				$sev = 'low';
			} else {
				$sev = $severity;
			}
			$findings[] = $this->finding( $check, $sev, $titles[ $kind ] )
				->confidence( $confidence )
				->description( $rel . ' — ' . $desc )
				->evidence(
					array(
						'file' => $rel,
						'kind' => $kind,
					)
				)
				->source( 'core', 'WordPress', $rel )
				->recommendation(
					array(
						/* translators: %s: file */
						'what'               => sprintf( $modified ? __( '%s does not match the official checksum.', 'helix' ) : __( '%s is missing.', 'helix' ), $rel ),
						'why'                => $desc,
						'impact'             => 'modified_php' === $kind ? __( 'Possibly the whole site, if the change is malicious.', 'helix' ) : __( 'Features that use this file.', 'helix' ),
						'how'                => $how,
						'current'            => $modified ? __( 'Modified', 'helix' ) : __( 'Missing', 'helix' ),
						'suggested'          => __( 'Official file', 'helix' ),
						'where'              => $rel,
						'hosting_access'     => false,
						'developer_required' => 'modified_php' === $kind,
						'priority'           => $sev,
					)
				)
				->fingerprint_parts( array( 'files', 'core_integrity', $kind, $rel ) );
		}
		$rest = count( $files ) - count( $shown );
		if ( $rest > 0 ) {
			$findings[] = $this->finding( $check, $severity, $titles[ $kind ] . ' ' . __( '(more files)', 'helix' ) )
				->confidence( $confidence )
				/* translators: %d: number of files */
				->description( sprintf( __( '%d more core files have the same problem. A large number usually means a failed update or a mismatched version; re-installing WordPress fixes it.', 'helix' ), $rest ) )
				->evidence( array( 'files' => array_slice( $files, self::MAX_FILE_FINDINGS, 100 ) ) )
				->source( 'core', 'WordPress' )
				->recommendation(
					array(
						/* translators: %d: number of files */
						'what'               => sprintf( __( '%d additional core files affected.', 'helix' ), $rest ),
						'why'                => $desc,
						'impact'             => __( 'Core features and possibly site security.', 'helix' ),
						'how'                => $how,
						'current'            => (string) $rest,
						'suggested'          => '0',
						'where'              => __( 'WordPress core folders', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => $severity,
					)
				)
				->fingerprint_parts( array( 'files', 'core_integrity', $kind, 'more' ) );
		}
	}

	/**
	 * Unexpected PHP files in the WordPress root, wp-admin and wp-includes.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_core_unexpected( $check, ScanContext $ctx ) {
		$result = $this->result( $check );
		$sums   = CoreChecksums::get( $ctx );
		if ( ! $sums['ok'] ) {
			$ctx->set_state( 'files.unexpected', null );
			return $this->checksums_unavailable( $result, $sums );
		}
		$known = $sums['checksums'];
		$key   = 'files.unexpected';
		$state = $ctx->state( $key );
		if ( ! is_array( $state ) || ! isset( $state['part'] ) ) {
			$state = array(
				'part'    => 0,
				'scanned' => 0,
				'hits'    => array(),
				'more'    => 0,
			);
		}
		$parts = array(
			array( ABSPATH, false ),
			array( ABSPATH . 'wp-admin', true ),
			array( ABSPATH . WPINC, true ),
		);
		$old   = $this->old_core_files();
		$start = microtime( true );
		$part_count = count( $parts );
		while ( $state['part'] < $part_count ) {
			if ( $state['part'] > 0 && microtime( true ) - $start > 1.0 ) {
				break;
			}
			list( $dir, $recursive ) = $parts[ $state['part'] ];
			$files                   = CodeScanner::list_files( $dir, $recursive, CodeScanner::PHP_EXTENSIONS );
			foreach ( $files as $file ) {
				++$state['scanned'];
				$rel = Environment::relative_path( $file );
				if ( isset( $known[ $rel ] ) || 'wp-config.php' === $rel ) {
					continue;
				}
				$scan = CodeScanner::scan_file( $file );
				$hit  = array(
					'file'     => $rel,
					'root'     => 0 === $state['part'],
					'old'      => isset( $old[ $rel ] ),
					'patterns' => array(),
				);
				foreach ( $scan['matches'] as $m ) {
					$hit['patterns'][] = array(
						'pattern'    => $m['pattern'],
						'line'       => (int) $m['line'],
						'confidence' => $m['confidence'],
					);
				}
				if ( count( $state['hits'] ) < 200 ) {
					$state['hits'][] = $hit;
				} else {
					++$state['more'];
				}
			}
			++$state['part'];
		}
		if ( $state['part'] < count( $parts ) ) {
			$ctx->set_state( $key, $state );
			$ctx->again( $check );
			/* translators: 1: done, 2: total */
			return $result->status( 'info' )->message( sprintf( __( 'Listing core folders: %1$d of %2$d…', 'helix' ), $state['part'], count( $parts ) ) );
		}
		$ctx->set_state( $key, null );

		$items = array();
		foreach ( $state['hits'] as $hit ) {
			$items[] = array(
				'file'               => $hit['file'],
				'old_wordpress_file' => $hit['old'],
				'patterns'           => count( $hit['patterns'] ),
			);
		}
		$result->data(
			array(
				'php_files_listed' => (int) $state['scanned'],
				'unexpected'       => count( $state['hits'] ) + (int) $state['more'],
				'files'            => array_slice( $items, 0, 100 ),
				'version'          => $sums['version'],
			)
		)->limitation( __( 'Only PHP-type files in the WordPress root, wp-admin and wp-includes are compared with the official file list; wp-content is covered by the code pattern check.', 'helix' ) );

		if ( empty( $state['hits'] ) ) {
			/* translators: %d: files */
			return $result->status( 'pass' )->message( sprintf( __( 'No unexpected PHP files among %d files in the core folders.', 'helix' ), (int) $state['scanned'] ) );
		}
		$findings = array();
		foreach ( array_slice( $state['hits'], 0, self::MAX_FILE_FINDINGS ) as $hit ) {
			$findings[] = $this->unexpected_finding( $check, $hit );
		}
		foreach ( $findings as $finding ) {
			$result->finding( $finding );
		}
		$total = count( $state['hits'] ) + (int) $state['more'];
		if ( $total > self::MAX_FILE_FINDINGS ) {
			/* translators: %d: number of files */
			$result->limitation( sprintf( __( 'Only the first %d files are reported as separate issues; see the data list for the rest.', 'helix' ), self::MAX_FILE_FINDINGS ) );
		}
		/* translators: %d: number of files */
		return $result->status( $this->status_for( $findings ) )->message( sprintf( _n( '%d PHP file in the core folders is not part of WordPress.', '%d PHP files in the core folders are not part of WordPress.', $total, 'helix' ), $total ) );
	}

	/**
	 * Files that WordPress removed in past versions (from wp-admin/includes/update-core.php).
	 *
	 * @return array rel => true
	 */
	private function old_core_files() {
		global $_old_files;
		$file = ABSPATH . 'wp-admin/includes/update-core.php';
		if ( ! isset( $_old_files ) && ! function_exists( 'update_core' ) && is_readable( $file ) ) {
			require_once $file;
		}
		$out = array();
		foreach ( (array) $_old_files as $rel ) {
			$out[ (string) $rel ] = true;
		}
		return $out;
	}

	/**
	 * Finding for an unexpected PHP file.
	 *
	 * @param string $check Check.
	 * @param array  $hit   Hit.
	 * @return Finding
	 */
	private function unexpected_finding( $check, array $hit ) {
		$rel    = (string) $hit['file'];
		$likely = false;
		$labels = array();
		foreach ( $hit['patterns'] as $m ) {
			$labels[] = CodeScanner::label( $m['pattern'] );
			if ( 'likely' === $m['confidence'] ) {
				$likely = true;
			}
		}
		$risky_name = (bool) preg_match( '/^(?:phpinfo|info|test|adminer[^\/]*|phpmyadmin|shell|wso|c99|r57|cmd|upload|up|x)\.php$/i', basename( $rel ) );
		if ( $likely ) {
			$severity   = 'high';
			$confidence = 'likely';
			$title      = __( 'Unexpected PHP file with suspicious code in a core folder', 'helix' );
		} elseif ( $hit['old'] ) {
			$severity   = 'low';
			$confidence = 'likely';
			$title      = __( 'Leftover file from an older WordPress version', 'helix' );
		} elseif ( $hit['root'] ) {
			$severity   = $risky_name || $labels ? 'medium' : 'low';
			$confidence = 'possible';
			$title      = __( 'Unexpected PHP file in the WordPress root folder', 'helix' );
		} else {
			$severity   = 'medium';
			$confidence = 'possible';
			$title      = __( 'Unexpected PHP file in wp-admin or wp-includes', 'helix' );
		}
		if ( $hit['old'] && ! $likely ) {
			$desc = __( 'WordPress listed this file for deletion in a past update, but it is still on disk. Usually harmless, but old files may contain fixed vulnerabilities.', 'helix' );
		} elseif ( $hit['root'] ) {
			$desc = $risky_name
				? __( 'A PHP tool or test script sits in the public WordPress folder. Tools like phpinfo, database managers or upload scripts give attackers information or direct access.', 'helix' )
				: __( 'This PHP file in the WordPress root is not part of WordPress. It may be a legitimate verification or tool file, or something an attacker left behind.', 'helix' );
		} else {
			$desc = __( 'wp-admin and wp-includes should only contain official WordPress files. Extra PHP files there are a common hiding place for back doors.', 'helix' );
		}
		if ( $labels ) {
			/* translators: %s: pattern names */
			$desc .= ' ' . sprintf( __( 'Matched patterns: %s.', 'helix' ), implode( '; ', $labels ) );
		}
		$evidence = array( 'file' => $rel );
		if ( $hit['patterns'] ) {
			$evidence['patterns'] = array();
			foreach ( $hit['patterns'] as $m ) {
				$evidence['patterns'][] = array(
					'pattern' => CodeScanner::label( $m['pattern'] ),
					'line'    => (int) $m['line'],
				);
			}
		}
		$line = $hit['patterns'] ? (int) $hit['patterns'][0]['line'] : 0;
		return $this->finding( $check, $severity, $title )
			->confidence( $confidence )
			->description( $rel . ' — ' . $desc )
			->evidence( $evidence )
			->source( 'core', 'WordPress', $rel, $line )
			->recommendation(
				array(
					/* translators: %s: file */
					'what'               => sprintf( __( '%s is not in the official file list for this WordPress version.', 'helix' ), $rel ),
					'why'                => $desc,
					'impact'             => $likely ? __( 'If malicious: full control of the site.', 'helix' ) : __( 'Depends on what the file does; needs a manual look.', 'helix' ),
					'how'                => $hit['old'] && ! $likely
						? __( 'Delete the file (keep a copy first) or re-install WordPress, which removes known old files.', 'helix' )
						: __( 'Find out who added the file and why (date, contents). If nobody can explain it, keep a copy for analysis, remove it, re-install WordPress core, change all passwords and salts, and check administrator accounts.', 'helix' ),
					'current'            => __( 'Present', 'helix' ),
					'suggested'          => __( 'Only official core files', 'helix' ),
					'where'              => $rel,
					'hosting_access'     => true,
					'developer_required' => ! $hit['old'] || $likely,
					'priority'           => $severity,
				)
			)
			->fingerprint_parts( array( 'files', 'core_unexpected', $rel ) );
	}
}
