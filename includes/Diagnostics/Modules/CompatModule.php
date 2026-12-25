<?php
/**
 * Compatibility & dependencies diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Core\Settings;
use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;
use Helix\Diagnostics\Modules\Compat\DeprecationScanner;
use Helix\Diagnostics\Modules\Server\Lifecycle;
use Helix\Diagnostics\Modules\Server\ModuleHelpers;

/**
 * PHP / database / WordPress requirements of core, plugins and themes, tested-up-to,
 * plugin dependencies, PHP extensions needed by detected plugins and deprecations in the log.
 * Uses only data already on the site (headers, readme files, core's update transients).
 */
class CompatModule extends Module {

	use ModuleHelpers;

	/**
	 * Plugins handled per pass in batched checks.
	 */
	const BATCH = 25;

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'compat';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Compatibility & dependencies', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'PHP and WordPress requirements, tested-up-to and dependencies.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'php_recommendation'       => __( 'PHP version vs WordPress recommendation', 'helix' ),
			'db_recommendation'        => __( 'Database version vs WordPress recommendation', 'helix' ),
			'core_update_requirements' => __( 'Requirements of available WordPress updates', 'helix' ),
			'plugin_requirements'      => __( 'Plugin PHP and WordPress requirements', 'helix' ),
			'plugin_tested'            => __( 'Plugins "Tested up to" vs current WordPress', 'helix' ),
			'theme_requirements'       => __( 'Theme PHP and WordPress requirements', 'helix' ),
			'plugin_dependencies'      => __( 'Plugin dependencies (Requires Plugins)', 'helix' ),
			'plugin_extensions'        => __( 'PHP extensions needed by active plugins', 'helix' ),
			'deprecated_in_log'        => __( 'Deprecated PHP features hit in the error log', 'helix' ),
		);
	}

	/**
	 * Run a check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'php_recommendation':
				return $this->check_php_recommendation( $check );
			case 'db_recommendation':
				return $this->check_db_recommendation( $check );
			case 'core_update_requirements':
				return $this->check_core_update( $check );
			case 'plugin_requirements':
				return $this->check_plugin_requirements( $check, $ctx );
			case 'plugin_tested':
				return $this->check_plugin_tested( $check, $ctx );
			case 'theme_requirements':
				return $this->check_theme_requirements( $check );
			case 'plugin_dependencies':
				return $this->check_dependencies( $check, $ctx );
			case 'plugin_extensions':
				return $this->check_plugin_extensions( $check, $ctx );
			case 'deprecated_in_log':
				return $this->check_deprecations( $check, $ctx );
		}
		return $this->unknown_check( $check );
	}

	/*
	 * ---------------------------------------------------------------------------------------
	 * Helpers
	 * ---------------------------------------------------------------------------------------
	 */

	/**
	 * Running WordPress version.
	 *
	 * @return string
	 */
	protected function wp_version() {
		return (string) get_bloginfo( 'version' );
	}

	/**
	 * WordPress "major" ordinal (6.9 → 69, 7.0 → 70) for comparing tested-up-to.
	 *
	 * @param string $version Version.
	 * @return int|null
	 */
	protected function major_ordinal( $version ) {
		if ( preg_match( '/^(\d+)\.(\d+)/', trim( (string) $version ), $m ) ) {
			return (int) $m[1] * 10 + min( 9, (int) $m[2] );
		}
		if ( preg_match( '/^(\d+)$/', trim( (string) $version ), $m ) ) {
			return (int) $m[1] * 10;
		}
		return null;
	}

	/**
	 * All installed plugins (memoised per step).
	 *
	 * @param ScanContext $ctx Context.
	 * @return array
	 */
	protected function plugins( ScanContext $ctx ) {
		return $ctx->cache(
			'get_plugins',
			static function () {
				if ( ! function_exists( 'get_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				return get_plugins();
			}
		);
	}

	/**
	 * Whether a plugin file is active (site or network).
	 *
	 * @param string $file Plugin file.
	 * @return bool
	 */
	protected function plugin_active( $file ) {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( $file );
	}

	/**
	 * Slug of a plugin file (directory name, or file name for single-file plugins).
	 *
	 * @param string $file Plugin file.
	 * @return string
	 */
	protected function plugin_slug( $file ) {
		$dir = dirname( (string) $file );
		return '.' === $dir ? basename( (string) $file, '.php' ) : $dir;
	}

	/**
	 * Core's plugin update data (no request is made).
	 *
	 * @return array [ 'response' => [file => obj], 'no_update' => [file => obj], 'checked' => bool ]
	 */
	protected function plugin_updates() {
		$t = get_site_transient( 'update_plugins' );
		return array(
			'response'  => is_object( $t ) && isset( $t->response ) ? (array) $t->response : array(),
			'no_update' => is_object( $t ) && isset( $t->no_update ) ? (array) $t->no_update : array(),
			'checked'   => is_object( $t ) && ! empty( $t->last_checked ),
		);
	}

	/**
	 * Read a field from an update object/array.
	 *
	 * @param mixed  $item Item.
	 * @param string $key  Key.
	 * @return string
	 */
	protected function field( $item, $key ) {
		if ( is_object( $item ) && isset( $item->$key ) && is_scalar( $item->$key ) ) {
			return (string) $item->$key;
		}
		if ( is_array( $item ) && isset( $item[ $key ] ) && is_scalar( $item[ $key ] ) ) {
			return (string) $item[ $key ];
		}
		return '';
	}

	/**
	 * "Tested up to" from a readme.txt / readme.md (first 8 KB).
	 *
	 * @param string $dir Directory.
	 * @return string
	 */
	protected function readme_tested( $dir ) {
		foreach ( array( 'readme.txt', 'README.txt', 'readme.md', 'README.md' ) as $name ) {
			$file = trailingslashit( $dir ) . $name;
			if ( ! @is_file( $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				continue;
			}
			$head = (string) @file_get_contents( $file, false, null, 0, 8192 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( preg_match( '/^[\s\*#>]*Tested up to:\s*([0-9][0-9.]*)/mi', $head, $m ) ) {
				return $m[1];
			}
			return '';
		}
		return '';
	}

	/*
	 * ---------------------------------------------------------------------------------------
	 * Checks
	 * ---------------------------------------------------------------------------------------
	 */

	/**
	 * PHP vs WordPress recommendation / minimum.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_php_recommendation( $check ) {
		global $required_php_version;
		$r       = $this->result( $check );
		$rec     = Lifecycle::wp_recommended_php();
		$minimum = is_string( $required_php_version ) && '' !== $required_php_version ? $required_php_version : '7.4';
		$branch  = Lifecycle::branch( PHP_VERSION );
		$r->data(
			array(
				'php_version'        => PHP_VERSION,
				'wp_minimum'         => $minimum,
				'wp_recommended'     => $rec['version'],
				'recommended_source' => $rec['source'],
			)
		);
		$findings = array();
		if ( version_compare( PHP_VERSION, $minimum, '<' ) ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'critical' ),
				/* translators: 1: PHP version, 2: minimum */
				sprintf( __( 'PHP %1$s is below the WordPress minimum (%2$s)', 'helix' ), PHP_VERSION, $minimum )
			)
				->type( 'CMP' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description( __( 'WordPress no longer supports this PHP version. Core and plugin updates are blocked and parts of the site may fail.', 'helix' ) . $this->local_note() )
				->evidence(
					array(
						'php_version' => PHP_VERSION,
						'wp_minimum'  => $minimum,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The running PHP version is older than WordPress requires.', 'helix' ),
						'why'                => __( 'WordPress will not install updates and newer code paths may fail.', 'helix' ),
						'impact'             => __( 'The whole site and its security updates.', 'helix' ),
						'how'                => __( 'Upgrade PHP in the hosting panel after testing on staging.', 'helix' ),
						'current'            => PHP_VERSION,
						/* translators: %s: version */
						'suggested'          => sprintf( __( 'PHP %s or newer', 'helix' ), $rec['version'] ),
						'where'              => __( 'Hosting control panel (PHP version selector).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => true,
						'priority'           => $this->env_severity( 'critical' ),
					)
				)
				->source( 'server', 'php' )
				->fingerprint_parts( $this->fpp( array( 'compat', 'php_below_wp_minimum' ) ) );
		} elseif ( version_compare( $branch, $rec['version'], '<' ) ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'low' ),
				/* translators: 1: PHP version, 2: recommended */
				sprintf( __( 'PHP %1$s is older than the version WordPress recommends (%2$s+)', 'helix' ), $branch, $rec['version'] )
			)
				->type( 'CMP' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description( __( 'WordPress recommends a current PHP release for performance and security. Newer PHP versions are noticeably faster and receive security fixes longer.', 'helix' ) . $this->local_note() )
				->evidence(
					array(
						'php_version'    => PHP_VERSION,
						'wp_recommended' => $rec['version'],
						'source'         => $rec['source'],
					)
				)
				->recommendation(
					array(
						'what'               => __( 'PHP is older than the WordPress recommendation.', 'helix' ),
						'why'                => __( 'Newer PHP is faster and supported longer; plugins increasingly require it.', 'helix' ),
						'impact'             => __( 'Performance and future plugin compatibility.', 'helix' ),
						'how'                => __( 'Test the site with the recommended PHP version on staging, then switch PHP in the hosting panel.', 'helix' ),
						'current'            => PHP_VERSION,
						/* translators: %s: version */
						'suggested'          => sprintf( __( 'PHP %s or newer', 'helix' ), $rec['version'] ),
						'where'              => __( 'Hosting control panel (PHP version selector).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => true,
						'priority'           => $this->env_severity( 'low' ),
					)
				)
				->source( 'server', 'php' )
				->fingerprint_parts( $this->fpp( array( 'compat', 'php_below_recommended', $branch ) ) );
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: PHP version, 2: minimum, 3: recommended */
				__( 'PHP %1$s (WordPress minimum %2$s, recommended %3$s+).', 'helix' ),
				PHP_VERSION,
				$minimum,
				$rec['version']
			)
		);
	}

	/**
	 * Database server vs WordPress recommendation / minimum.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_db_recommendation( $check ) {
		global $wpdb, $required_mysql_version;
		$r   = $this->result( $check );
		$raw = method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : (string) $wpdb->get_var( 'SELECT VERSION()' );
		if ( '' === $raw ) {
			return $r->status( 'skip' )->message( __( 'The database server version could not be read.', 'helix' ) )
				->limitation( __( 'The database did not report its version.', 'helix' ) );
		}
		$db          = Lifecycle::parse_db_version( $raw );
		$is_maria    = 'mariadb' === $db['product'];
		$recommended = $is_maria ? Lifecycle::WP_RECOMMENDED_MARIADB : Lifecycle::WP_RECOMMENDED_MYSQL;
		$minimum     = is_string( $required_mysql_version ) && '' !== $required_mysql_version ? $required_mysql_version : '5.5.5';
		// WordPress compares $wpdb->db_version() (MySQL-compatible number) with the minimum.
		$compat_ver = method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : $db['version'];
		$r->data(
			array(
				'server'         => $db['label'],
				'wp_minimum'     => ( $is_maria ? 'MySQL-compatible ' : 'MySQL ' ) . $minimum,
				'wp_recommended' => ( $is_maria ? 'MariaDB ' : 'MySQL ' ) . $recommended,
			)
		);
		$findings = array();
		if ( '' !== $compat_ver && version_compare( $compat_ver, $minimum, '<' ) ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'critical' ),
				/* translators: 1: server, 2: minimum */
				sprintf( __( '%1$s is below the WordPress minimum (%2$s)', 'helix' ), $db['label'], $minimum )
			)
				->type( 'CMP' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description( __( 'WordPress requires a newer database server; updates are blocked and queries may fail.', 'helix' ) . $this->local_note() )
				->evidence(
					array(
						'server'     => $db['label'],
						'wp_minimum' => $minimum,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The database server is older than WordPress supports.', 'helix' ),
						'why'                => __( 'Core relies on features of newer servers (utf8mb4, JSON, indexes).', 'helix' ),
						'impact'             => __( 'The whole site and its updates.', 'helix' ),
						'how'                => __( 'Ask the host to upgrade the database server after a full backup.', 'helix' ),
						'current'            => $db['label'],
						'suggested'          => ( $is_maria ? 'MariaDB ' : 'MySQL ' ) . $recommended . '+',
						'where'              => __( 'Hosting provider / database server.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'critical' ),
					)
				)
				->source( 'database', $db['product'] )
				->fingerprint_parts( $this->fpp( array( 'compat', 'db_below_wp_minimum', $db['product'] ) ) );
		} elseif ( '' !== $db['branch'] && version_compare( $db['branch'], $recommended, '<' ) ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'low' ),
				/* translators: 1: server, 2: recommended */
				sprintf( __( '%1$s is older than the version WordPress recommends (%2$s+)', 'helix' ), $db['label'], ( $is_maria ? 'MariaDB ' : 'MySQL ' ) . $recommended )
			)
				->type( 'CMP' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description( __( 'WordPress recommends a current database server for performance, security and full utf8mb4 support.', 'helix' ) . $this->local_note() )
				->evidence(
					array(
						'server'         => $db['label'],
						'wp_recommended' => $recommended,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The database server is older than recommended.', 'helix' ),
						'why'                => __( 'Older servers are slower and closer to (or past) end of support.', 'helix' ),
						'impact'             => __( 'Database performance and long-term support.', 'helix' ),
						'how'                => __( 'Ask the host for a newer database server version.', 'helix' ),
						'current'            => $db['label'],
						'suggested'          => ( $is_maria ? 'MariaDB ' : 'MySQL ' ) . $recommended . '+',
						'where'              => __( 'Hosting provider / database server.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'low' ),
					)
				)
				->source( 'database', $db['product'] )
				->fingerprint_parts( $this->fpp( array( 'compat', 'db_below_recommended', $db['product'], $db['branch'] ) ) );
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: server, 2: recommended */
				__( '%1$s (WordPress recommends %2$s+).', 'helix' ),
				$db['label'],
				( $is_maria ? 'MariaDB ' : 'MySQL ' ) . $recommended
			)
		);
	}

	/**
	 * Requirements of the WordPress updates offered (from core's update_core transient).
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_core_update( $check ) {
		global $wpdb;
		$r       = $this->result( $check );
		$t       = get_site_transient( 'update_core' );
		$current = $this->wp_version();
		if ( ! is_object( $t ) || empty( $t->updates ) || ! is_array( $t->updates ) ) {
			return $r->status( 'skip' )->message( __( 'WordPress has not checked for core updates yet.', 'helix' ) )
				->limitation( __( 'No core update data is cached on this site (Dashboard › Updates fills it).', 'helix' ) );
		}
		$db_ver  = method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '';
		$offers  = array();
		$blocked = array();
		foreach ( $t->updates as $offer ) {
			$version = $this->field( $offer, 'current' );
			$resp    = $this->field( $offer, 'response' );
			if ( '' === $version || ! in_array( $resp, array( 'upgrade', 'autoupdate', 'latest' ), true ) ) {
				continue;
			}
			$php_req = $this->field( $offer, 'php_version' );
			$db_req  = $this->field( $offer, 'mysql_version' );
			$newer   = version_compare( $version, $current, '>' );
			$php_ok  = '' === $php_req || version_compare( PHP_VERSION, $php_req, '>=' );
			$db_ok   = '' === $db_req || '' === $db_ver || version_compare( $db_ver, $db_req, '>=' );
			$key     = $version;
			if ( isset( $offers[ $key ] ) ) {
				continue;
			}
			$offers[ $key ] = array(
				'version'      => $version,
				'response'     => $resp,
				'requires_php' => $php_req,
				'requires_db'  => $db_req,
				'php_ok'       => $php_ok,
				'db_ok'        => $db_ok,
			);
			if ( $newer && ( ! $php_ok || ! $db_ok ) ) {
				$blocked[] = $offers[ $key ];
			}
		}
		$r->data(
			array(
				'current'      => $current,
				'offers'       => array_values( $offers ),
				'last_checked' => ! empty( $t->last_checked ) ? gmdate( 'c', (int) $t->last_checked ) : '',
			)
		);
		$findings = array();
		foreach ( $blocked as $b ) {
			$needs = array();
			if ( ! $b['php_ok'] ) {
				/* translators: %s: version */
				$needs[] = sprintf( __( 'PHP %s', 'helix' ), $b['requires_php'] );
			}
			if ( ! $b['db_ok'] ) {
				/* translators: %s: version */
				$needs[] = sprintf( __( 'MySQL %s', 'helix' ), $b['requires_db'] );
			}
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'high' ),
				/* translators: 1: WordPress version, 2: requirements */
				sprintf( __( 'WordPress %1$s cannot be installed: it requires %2$s', 'helix' ), $b['version'], implode( ' + ', $needs ) )
			)
				->type( 'CMP' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description( __( 'An update to WordPress is available, but this server does not meet its requirements, so the site stays on an older release and misses its security fixes.', 'helix' ) . $this->local_note() )
				->evidence(
					array(
						'offer'        => $b['version'],
						'requires_php' => $b['requires_php'],
						'requires_db'  => $b['requires_db'],
						'php_version'  => PHP_VERSION,
						'db_version'   => $db_ver,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'A WordPress update is blocked by server requirements.', 'helix' ),
						'why'                => __( 'Core updates carry security and bug fixes.', 'helix' ),
						'impact'             => __( 'Site security and compatibility with current plugins.', 'helix' ),
						'how'                => __( 'Upgrade PHP and/or the database server, then run the WordPress update.', 'helix' ),
						'current'            => 'PHP ' . PHP_VERSION . ( '' !== $db_ver ? ', DB ' . $db_ver : '' ),
						'suggested'          => implode( ' + ', $needs ),
						'where'              => __( 'Hosting control panel / hosting provider.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'high' ),
					)
				)
				->source( 'core', 'WordPress' )
				->fingerprint_parts( $this->fpp( array( 'compat', 'core_update_blocked', Lifecycle::branch( $b['version'] ) ) ) );
		}
		$r = $this->attach( $r, $findings );
		if ( ! empty( $blocked ) ) {
			return $r->message( __( 'A WordPress update is blocked by server requirements.', 'helix' ) );
		}
		$newest = '';
		foreach ( $offers as $o ) {
			if ( '' === $newest || version_compare( $o['version'], $newest, '>' ) ) {
				$newest = $o['version'];
			}
		}
		if ( '' !== $newest && version_compare( $newest, $current, '>' ) ) {
			/* translators: %s: version */
			return $r->message( sprintf( __( 'This server meets the requirements of WordPress %s.', 'helix' ), $newest ) );
		}
		return $r->message( __( 'WordPress is up to date; no update requirements to check.', 'helix' ) );
	}

	/**
	 * Plugin Requires PHP / Requires at least vs the running versions, and update requirements.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_plugin_requirements( $check, ScanContext $ctx ) {
		$r        = $this->result( $check );
		$plugins  = $this->plugins( $ctx );
		$updates  = $this->plugin_updates();
		$wp       = $this->wp_version();
		$rows     = array();
		$findings = array();
		foreach ( $plugins as $file => $p ) {
			$name    = isset( $p['Name'] ) && '' !== $p['Name'] ? wp_strip_all_tags( $p['Name'] ) : $file;
			$slug    = $this->plugin_slug( $file );
			$active  = $this->plugin_active( $file );
			$req_php = isset( $p['RequiresPHP'] ) ? trim( (string) $p['RequiresPHP'] ) : '';
			$req_wp  = isset( $p['RequiresWP'] ) ? trim( (string) $p['RequiresWP'] ) : '';
			$php_bad = '' !== $req_php && version_compare( PHP_VERSION, $req_php, '<' );
			$wp_bad  = '' !== $req_wp && version_compare( $wp, $req_wp, '<' );
			$upd     = isset( $updates['response'][ $file ] ) ? $updates['response'][ $file ] : null;
			$u_php   = $upd ? $this->field( $upd, 'requires_php' ) : '';
			$u_wp    = $upd ? $this->field( $upd, 'requires' ) : '';
			$u_ver   = $upd ? $this->field( $upd, 'new_version' ) : '';
			$u_block = $upd && ( ( '' !== $u_php && version_compare( PHP_VERSION, $u_php, '<' ) ) || ( '' !== $u_wp && version_compare( $wp, $u_wp, '<' ) ) );
			$rows[]  = array(
				'plugin'         => $name,
				'slug'           => $slug,
				'version'        => isset( $p['Version'] ) ? (string) $p['Version'] : '',
				'active'         => $active,
				'requires_php'   => $req_php,
				'requires_wp'    => $req_wp,
				'php_ok'         => ! $php_bad,
				'wp_ok'          => ! $wp_bad,
				'update'         => $u_ver,
				'update_blocked' => (bool) $u_block,
			);

			foreach ( array(
				'php' => array( $php_bad, $req_php, PHP_VERSION, 'PHP' ),
				'wp'  => array( $wp_bad, $req_wp, $wp, 'WordPress' ),
			) as $kind => $info ) {
				list( $bad, $required, $running, $label ) = $info;
				if ( ! $bad ) {
					continue;
				}
				$severity   = $active ? 'high' : 'info';
				$findings[] = $this->finding(
					$check,
					$severity,
					/* translators: 1: plugin, 2: PHP/WordPress, 3: version */
					sprintf( __( '%1$s requires %2$s %3$s', 'helix' ), $name, $label, $required )
				)
					->type( 'CMP' )
					->confidence( $active ? 'confirmed' : 'informational' )
					->description(
						$active
							/* translators: 1: plugin, 2: label, 3: required, 4: running */
							? sprintf( __( '%1$s declares that it needs %2$s %3$s, but this site runs %2$s %4$s. It is active anyway (for example updated outside the dashboard), so parts of it may fail with fatal errors.', 'helix' ), $name, $label, $required, $running )
							/* translators: 1: plugin, 2: label, 3: required, 4: running */
							: sprintf( __( '%1$s (inactive) needs %2$s %3$s; this site runs %2$s %4$s, so WordPress will refuse to activate it.', 'helix' ), $name, $label, $required, $running )
					)
					->evidence(
						array(
							'plugin'   => $slug,
							'requires' => $label . ' ' . $required,
							'running'  => $label . ' ' . $running,
							'active'   => $active ? 'yes' : 'no',
						)
					)
					->recommendation(
						array(
							/* translators: 1: plugin, 2: label */
							'what'               => sprintf( __( '%1$s needs a newer %2$s than this site runs.', 'helix' ), $name, $label ),
							'why'                => __( 'Plugins use language features or APIs that do not exist in older versions.', 'helix' ),
							'impact'             => $active ? __( 'The plugin\'s features and possibly the whole site (fatal errors).', 'helix' ) : __( 'The plugin cannot be activated.', 'helix' ),
							'how'                => 'php' === $kind ? __( 'Upgrade PHP, or install an older plugin release that supports this PHP version.', 'helix' ) : __( 'Update WordPress, or install an older plugin release that supports this WordPress version.', 'helix' ),
							'current'            => $label . ' ' . $running,
							'suggested'          => $label . ' ' . $required . '+',
							'where'              => 'php' === $kind ? __( 'Hosting control panel (PHP version).', 'helix' ) : __( 'Dashboard › Updates.', 'helix' ),
							'hosting_access'     => 'php' === $kind,
							'developer_required' => false,
							'priority'           => $severity,
						)
					)
					->source( 'plugin', $slug, WP_PLUGIN_DIR . '/' . $file )
					->fingerprint_parts( $this->fpp( array( 'compat', 'plugin_requires_' . $kind, $slug ) ) );
			}

			if ( $u_block && $active ) {
				$needs = array();
				if ( '' !== $u_php && version_compare( PHP_VERSION, $u_php, '<' ) ) {
					$needs[] = 'PHP ' . $u_php;
				}
				if ( '' !== $u_wp && version_compare( $wp, $u_wp, '<' ) ) {
					$needs[] = 'WordPress ' . $u_wp;
				}
				$php_only   = 1 === count( $needs ) && 0 === strpos( $needs[0], 'PHP' );
				$severity   = $php_only ? $this->env_severity( 'medium' ) : 'medium';
				$findings[] = $this->finding(
					$check,
					$severity,
					/* translators: 1: plugin, 2: version, 3: requirements */
					sprintf( __( 'Update to %1$s %2$s is blocked: it requires %3$s', 'helix' ), $name, $u_ver, implode( ' + ', $needs ) )
				)
					->type( 'CMP' )
					->confidence( $php_only ? $this->env_confidence( 'confirmed' ) : 'confirmed' )
					->description( __( 'A newer version of this active plugin is available, but WordPress will not install it on this server, so the site stays on the older release and its fixes.', 'helix' ) . ( $php_only ? $this->local_note() : '' ) )
					->evidence(
						array(
							'plugin'      => $slug,
							'installed'   => isset( $p['Version'] ) ? (string) $p['Version'] : '',
							'new_version' => $u_ver,
							'requires'    => implode( ' + ', $needs ),
						)
					)
					->recommendation(
						array(
							'what'               => __( 'A plugin update cannot be installed because of server or WordPress requirements.', 'helix' ),
							'why'                => __( 'Plugin updates often include security fixes.', 'helix' ),
							'impact'             => __( 'This plugin\'s security and compatibility.', 'helix' ),
							'how'                => __( 'Upgrade PHP and/or WordPress first, then update the plugin.', 'helix' ),
							'current'            => 'PHP ' . PHP_VERSION . ', WordPress ' . $wp,
							'suggested'          => implode( ' + ', $needs ),
							'where'              => __( 'Hosting control panel / Dashboard › Updates.', 'helix' ),
							'hosting_access'     => $php_only,
							'developer_required' => false,
							'priority'           => $severity,
						)
					)
					->source( 'plugin', $slug, WP_PLUGIN_DIR . '/' . $file )
					->fingerprint_parts( $this->fpp( array( 'compat', 'plugin_update_blocked', $slug ) ) );
			}
		}
		$r->data(
			array(
				'plugins'     => $rows,
				'total'       => count( $rows ),
				'update_data' => $updates['checked'],
				'php_version' => PHP_VERSION,
				'wp_version'  => $wp,
			)
		);
		if ( ! $updates['checked'] ) {
			$r->limitation( __( 'WordPress has no cached plugin update data, so requirements of available updates were not checked.', 'helix' ) );
		}
		$r        = $this->attach( $r, $findings );
		$problems = count(
			array_filter(
				$rows,
				static function ( $row ) {
					return ! $row['php_ok'] || ! $row['wp_ok'];
				}
			)
		);
		return $r->message(
			sprintf(
				/* translators: 1: plugins, 2: count with unmet requirements */
				__( '%1$d plugins checked; %2$d with unmet PHP/WordPress requirements.', 'helix' ),
				count( $rows ),
				$problems
			)
		);
	}

	/**
	 * Tested up to (batched: readme files are read).
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_plugin_tested( $check, ScanContext $ctx ) {
		$r       = $this->result( $check );
		$plugins = $this->plugins( $ctx );
		$files   = array_keys( $plugins );
		sort( $files );
		$updates = $this->plugin_updates();
		$wp      = $this->wp_version();
		$cur_ord = $this->major_ordinal( $wp );
		$start   = $ctx->cursor( $check );
		$rows    = (array) $ctx->state( 'compat_tested_rows', array() );
		$slice   = array_slice( $files, $start, self::BATCH );

		foreach ( $slice as $file ) {
			$p         = $plugins[ $file ];
			$name      = isset( $p['Name'] ) && '' !== $p['Name'] ? wp_strip_all_tags( $p['Name'] ) : $file;
			$slug      = $this->plugin_slug( $file );
			$active    = $this->plugin_active( $file );
			$tested    = '';
			$source    = '';
			$installed = isset( $p['Version'] ) ? (string) $p['Version'] : '';
			// wp.org data applies to the installed version only when no update is pending.
			if ( isset( $updates['no_update'][ $file ] ) ) {
				$tested = $this->field( $updates['no_update'][ $file ], 'tested' );
				$source = '' !== $tested ? 'wordpress.org' : '';
			}
			if ( '' === $tested ) {
				$dir = '.' === dirname( $file ) ? '' : WP_PLUGIN_DIR . '/' . dirname( $file );
				if ( '' !== $dir ) {
					$tested = $this->readme_tested( $dir );
					$source = '' !== $tested ? 'readme' : '';
				}
			}
			$ord    = '' !== $tested ? $this->major_ordinal( $tested ) : null;
			$behind = ( null !== $ord && null !== $cur_ord ) ? max( 0, $cur_ord - $ord ) : null;
			$rows[] = array(
				'plugin'  => $name,
				'slug'    => $slug,
				'file'    => $file,
				'version' => $installed,
				'active'  => $active,
				'tested'  => $tested,
				'source'  => $source,
				'behind'  => $behind,
			);
		}
		$next = $start + count( $slice );
		if ( $next < count( $files ) ) {
			$ctx->set_cursor( $check, $next );
			$ctx->set_state( 'compat_tested_rows', $rows );
			$ctx->again( $check );
			/* translators: 1: done, 2: total */
			return $r->status( 'info' )->message( sprintf( __( 'Checked %1$d of %2$d plugins…', 'helix' ), $next, count( $files ) ) );
		}
		$ctx->set_state( 'compat_tested_rows', null );
		$ctx->set_cursor( $check, 0 );

		$findings = array();
		$unknown  = 0;
		$behind_n = 0;
		foreach ( $rows as $row ) {
			if ( '' === $row['tested'] ) {
				++$unknown;
				continue;
			}
			if ( null === $row['behind'] || $row['behind'] < 1 ) {
				continue;
			}
			++$behind_n;
			if ( ! $row['active'] ) {
				continue;
			}
			// One major behind is normal right after a release: informational only.
			if ( $row['behind'] >= 4 ) {
				$severity   = 'low';
				$confidence = 'likely';
			} elseif ( $row['behind'] >= 2 ) {
				$severity   = 'low';
				$confidence = 'possible';
			} else {
				$severity   = 'info';
				$confidence = 'informational';
			}
			$findings[] = $this->finding(
				$check,
				$severity,
				/* translators: 1: plugin, 2: tested version, 3: WP version */
				sprintf( __( '%1$s is tested up to WordPress %2$s (site runs %3$s)', 'helix' ), $row['plugin'], $row['tested'], $wp )
			)
				->type( 'CMP' )
				->confidence( $confidence )
				->description(
					sprintf(
						/* translators: 1: plugin, 2: count */
						_n(
							'The author of %1$s has not confirmed compatibility with the current WordPress release (%2$d major release behind). This does not mean it is broken, but it has not been tested here by its author.',
							'The author of %1$s has not confirmed compatibility with the current WordPress release (%2$d major releases behind). This does not mean it is broken, but long gaps can indicate a plugin that is no longer maintained.',
							(int) $row['behind'],
							'helix'
						),
						$row['plugin'],
						(int) $row['behind']
					)
				)
				->evidence(
					array(
						'plugin'        => $row['slug'],
						'version'       => $row['version'],
						'tested_up_to'  => $row['tested'],
						'wp_version'    => $wp,
						'majors_behind' => (int) $row['behind'],
						'source'        => $row['source'],
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The plugin\'s "Tested up to" is older than the running WordPress version.', 'helix' ),
						'why'                => __( 'Untested combinations are more likely to show deprecation notices or broken features.', 'helix' ),
						'impact'             => __( 'This plugin\'s features.', 'helix' ),
						'how'                => __( 'Update the plugin if a newer version exists; otherwise check its support forum or changelog for activity and test its key features.', 'helix' ),
						'current'            => $row['tested'],
						'suggested'          => Lifecycle::branch( $wp ),
						'where'              => __( 'Plugins › Installed Plugins.', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => $severity,
					)
				)
				->source( 'plugin', $row['slug'], WP_PLUGIN_DIR . '/' . $row['file'] )
				->fingerprint_parts( $this->fpp( array( 'compat', 'plugin_tested_old', $row['slug'] ) ) );
		}
		$r->data(
			array(
				'plugins'    => $rows,
				'wp_version' => $wp,
				'behind'     => $behind_n,
				'unknown'    => $unknown,
			)
		);
		if ( $unknown > 0 ) {
			$r->limitation(
				sprintf(
					/* translators: %d: count */
					_n( '%d plugin has no "Tested up to" information (custom or premium plugin without a readme).', '%d plugins have no "Tested up to" information (custom or premium plugins without a readme).', $unknown, 'helix' ),
					$unknown
				)
			);
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: total, 2: behind, 3: WP version */
				__( '%1$d plugins checked; %2$d not yet tested with WordPress %3$s.', 'helix' ),
				count( $rows ),
				$behind_n,
				Lifecycle::branch( $wp )
			)
		);
	}

	/**
	 * Theme requirements (active theme and parent).
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_theme_requirements( $check ) {
		$r       = $this->result( $check );
		$wp      = $this->wp_version();
		$cur_ord = $this->major_ordinal( $wp );
		$active  = wp_get_theme();
		$themes  = array( $active );
		if ( $active->parent() ) {
			$themes[] = $active->parent();
		}
		$t_upd    = get_site_transient( 'update_themes' );
		$t_resp   = is_object( $t_upd ) && isset( $t_upd->response ) ? (array) $t_upd->response : array();
		$t_none   = is_object( $t_upd ) && isset( $t_upd->no_update ) ? (array) $t_upd->no_update : array();
		$rows     = array();
		$findings = array();
		foreach ( $themes as $i => $theme ) {
			if ( ! $theme->exists() ) {
				continue;
			}
			$stylesheet = $theme->get_stylesheet();
			$name       = wp_strip_all_tags( (string) $theme->get( 'Name' ) );
			$role       = 0 === $i ? 'active' : 'parent';
			$req_php    = trim( (string) $theme->get( 'RequiresPHP' ) );
			$req_wp     = trim( (string) $theme->get( 'RequiresWP' ) );
			$headers    = get_file_data( $theme->get_stylesheet_directory() . '/style.css', array( 'tested' => 'Tested up to' ) );
			$tested     = trim( (string) $headers['tested'] );
			if ( '' === $tested && isset( $t_none[ $stylesheet ] ) ) {
				$tested = $this->field( $t_none[ $stylesheet ], 'tested' );
			}
			if ( '' === $tested ) {
				$tested = $this->readme_tested( $theme->get_stylesheet_directory() );
			}
			$ord    = '' !== $tested ? $this->major_ordinal( $tested ) : null;
			$behind = ( null !== $ord && null !== $cur_ord ) ? max( 0, $cur_ord - $ord ) : null;
			$upd    = isset( $t_resp[ $stylesheet ] ) ? $t_resp[ $stylesheet ] : null;
			$u_php  = $upd ? $this->field( $upd, 'requires_php' ) : '';
			$u_ver  = $upd ? $this->field( $upd, 'new_version' ) : '';
			$rows[] = array(
				'theme'        => $name,
				'stylesheet'   => $stylesheet,
				'role'         => $role,
				'version'      => (string) $theme->get( 'Version' ),
				'requires_php' => $req_php,
				'requires_wp'  => $req_wp,
				'tested'       => $tested,
				'behind'       => $behind,
				'update'       => $u_ver,
			);
			$file   = $theme->get_stylesheet_directory() . '/style.css';
			foreach ( array(
				'php' => array( '' !== $req_php && version_compare( PHP_VERSION, $req_php, '<' ), $req_php, PHP_VERSION, 'PHP' ),
				'wp'  => array( '' !== $req_wp && version_compare( $wp, $req_wp, '<' ), $req_wp, $wp, 'WordPress' ),
			) as $kind => $info ) {
				list( $bad, $required, $running, $label ) = $info;
				if ( ! $bad ) {
					continue;
				}
				$findings[] = $this->finding(
					$check,
					'high',
					/* translators: 1: theme, 2: label, 3: version */
					sprintf( __( 'Theme %1$s requires %2$s %3$s', 'helix' ), $name, $label, $required )
				)
					->type( 'CMP' )
					->confidence( 'confirmed' )
					/* translators: 1: theme, 2: role, 3: label, 4: required, 5: running */
					->description( sprintf( __( 'The %2$s theme %1$s declares that it needs %3$s %4$s, but this site runs %3$s %5$s. Templates may fail with fatal errors.', 'helix' ), $name, 'active' === $role ? __( 'active', 'helix' ) : __( 'parent', 'helix' ), $label, $required, $running ) )
					->evidence(
						array(
							'theme'    => $stylesheet,
							'requires' => $label . ' ' . $required,
							'running'  => $label . ' ' . $running,
						)
					)
					->recommendation(
						array(
							/* translators: 1: theme, 2: label */
							'what'               => sprintf( __( '%1$s needs a newer %2$s.', 'helix' ), $name, $label ),
							'why'                => __( 'The theme may use features missing from the running version.', 'helix' ),
							'impact'             => __( 'The front end of the whole site.', 'helix' ),
							'how'                => 'php' === $kind ? __( 'Upgrade PHP in the hosting panel.', 'helix' ) : __( 'Update WordPress.', 'helix' ),
							'current'            => $label . ' ' . $running,
							'suggested'          => $label . ' ' . $required . '+',
							'where'              => 'php' === $kind ? __( 'Hosting control panel (PHP version).', 'helix' ) : __( 'Dashboard › Updates.', 'helix' ),
							'hosting_access'     => 'php' === $kind,
							'developer_required' => false,
							'priority'           => 'high',
						)
					)
					->source( 'theme', $stylesheet, $file )
					->fingerprint_parts( $this->fpp( array( 'compat', 'theme_requires_' . $kind, $stylesheet ) ) );
			}
			if ( $upd && '' !== $u_php && version_compare( PHP_VERSION, $u_php, '<' ) ) {
				$findings[] = $this->finding(
					$check,
					$this->env_severity( 'medium' ),
					/* translators: 1: theme, 2: version, 3: PHP version */
					sprintf( __( 'Update to theme %1$s %2$s is blocked: it requires PHP %3$s', 'helix' ), $name, $u_ver, $u_php )
				)
					->type( 'CMP' )
					->confidence( $this->env_confidence( 'confirmed' ) )
					->description( __( 'A theme update is available but WordPress will not install it on this PHP version.', 'helix' ) . $this->local_note() )
					->evidence(
						array(
							'theme'        => $stylesheet,
							'new_version'  => $u_ver,
							'requires_php' => $u_php,
						)
					)
					->recommendation(
						array(
							'what'               => __( 'A theme update is blocked by the PHP version.', 'helix' ),
							'why'                => __( 'Theme updates can include security fixes.', 'helix' ),
							'impact'             => __( 'The theme\'s security and compatibility.', 'helix' ),
							'how'                => __( 'Upgrade PHP, then update the theme.', 'helix' ),
							'current'            => 'PHP ' . PHP_VERSION,
							'suggested'          => 'PHP ' . $u_php . '+',
							'where'              => __( 'Hosting control panel (PHP version).', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => $this->env_severity( 'medium' ),
						)
					)
					->source( 'theme', $stylesheet, $file )
					->fingerprint_parts( $this->fpp( array( 'compat', 'theme_update_blocked', $stylesheet ) ) );
			}
			if ( null !== $behind && $behind >= 2 ) {
				$findings[] = $this->finding(
					$check,
					'low',
					/* translators: 1: theme, 2: tested, 3: WP version */
					sprintf( __( 'Theme %1$s is tested up to WordPress %2$s (site runs %3$s)', 'helix' ), $name, $tested, $wp )
				)
					->type( 'CMP' )
					->confidence( $behind >= 4 ? 'likely' : 'possible' )
					->description( __( 'The theme author has not confirmed compatibility with the current WordPress release. Test the templates and the editor after WordPress updates.', 'helix' ) )
					->evidence(
						array(
							'theme'         => $stylesheet,
							'tested_up_to'  => $tested,
							'majors_behind' => $behind,
						)
					)
					->recommendation(
						array(
							'what'               => __( 'The theme\'s "Tested up to" is older than the running WordPress.', 'helix' ),
							'why'                => __( 'Untested themes are more likely to break with new editor and template features.', 'helix' ),
							'impact'             => __( 'Front-end rendering and the site editor.', 'helix' ),
							'how'                => __( 'Update the theme, or ask its developer to test and update the header.', 'helix' ),
							'current'            => $tested,
							'suggested'          => Lifecycle::branch( $wp ),
							'where'              => __( 'Appearance › Themes.', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => 'low',
						)
					)
					->source( 'theme', $stylesheet, $file )
					->fingerprint_parts( $this->fpp( array( 'compat', 'theme_tested_old', $stylesheet ) ) );
			}
		}
		$r->data(
			array(
				'themes'     => $rows,
				'wp_version' => $wp,
			)
		);
		$no_tested = array_filter(
			$rows,
			static function ( $row ) {
				return '' === $row['tested'];
			}
		);
		if ( ! empty( $no_tested ) ) {
			$r->limitation( __( 'Some themes declare no "Tested up to" (common for custom themes), so WordPress compatibility is not rated for them.', 'helix' ) );
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: theme, 2: PHP requirement, 3: WP requirement */
				__( '%1$s: requires PHP %2$s, WordPress %3$s.', 'helix' ),
				isset( $rows[0]['theme'] ) ? $rows[0]['theme'] : get_stylesheet(),
				isset( $rows[0]['requires_php'] ) && '' !== $rows[0]['requires_php'] ? $rows[0]['requires_php'] : '–',
				isset( $rows[0]['requires_wp'] ) && '' !== $rows[0]['requires_wp'] ? $rows[0]['requires_wp'] : '–'
			)
		);
	}

	/**
	 * Unmet "Requires Plugins".
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_dependencies( $check, ScanContext $ctx ) {
		$r       = $this->result( $check );
		$plugins = $this->plugins( $ctx );
		$by_slug = array();
		foreach ( $plugins as $file => $p ) {
			$by_slug[ $this->plugin_slug( $file ) ] = $file;
		}
		$rows     = array();
		$findings = array();
		$declared = 0;
		foreach ( $plugins as $file => $p ) {
			$raw = isset( $p['RequiresPlugins'] ) ? trim( (string) $p['RequiresPlugins'] ) : '';
			if ( '' === $raw ) {
				continue;
			}
			++$declared;
			$name   = isset( $p['Name'] ) && '' !== $p['Name'] ? wp_strip_all_tags( $p['Name'] ) : $file;
			$slug   = $this->plugin_slug( $file );
			$active = $this->plugin_active( $file );
			$deps   = array_values( array_filter( array_map( 'sanitize_title', array_map( 'trim', explode( ',', $raw ) ) ) ) );
			$status = array();
			foreach ( $deps as $dep ) {
				if ( ! isset( $by_slug[ $dep ] ) ) {
					$status[ $dep ] = 'missing';
				} elseif ( ! $this->plugin_active( $by_slug[ $dep ] ) ) {
					$status[ $dep ] = 'inactive';
				} else {
					$status[ $dep ] = 'active';
				}
			}
			$unmet  = array_keys( array_diff( $status, array( 'active' ) ) );
			$rows[] = array(
				'plugin'   => $name,
				'slug'     => $slug,
				'active'   => $active,
				'requires' => $status,
			);
			if ( empty( $unmet ) ) {
				continue;
			}
			$labels = array();
			foreach ( $unmet as $dep ) {
				$labels[] = $dep . ' (' . ( 'missing' === $status[ $dep ] ? __( 'not installed', 'helix' ) : __( 'inactive', 'helix' ) ) . ')';
			}
			$severity   = $active ? 'high' : 'info';
			$findings[] = $this->finding(
				$check,
				$severity,
				/* translators: 1: plugin, 2: dependency list */
				sprintf( __( '%1$s is missing required plugins: %2$s', 'helix' ), $name, implode( ', ', $unmet ) )
			)
				->type( 'CMP' )
				->confidence( $active ? 'confirmed' : 'informational' )
				->description(
					$active
						/* translators: 1: plugin, 2: list */
						? sprintf( __( '%1$s is active, but plugins it declares in "Requires Plugins" are not active: %2$s. Its features that depend on them can fail with fatal errors.', 'helix' ), $name, implode( ', ', $labels ) )
						/* translators: 1: plugin, 2: list */
						: sprintf( __( '%1$s (inactive) cannot be activated until these plugins are installed and active: %2$s.', 'helix' ), $name, implode( ', ', $labels ) )
				)
				->evidence(
					array(
						'plugin'           => $slug,
						'requires_plugins' => $deps,
						'unmet'            => $labels,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'A plugin dependency is not satisfied.', 'helix' ),
						'why'                => __( 'The plugin is built on top of the missing plugin and calls its code.', 'helix' ),
						'impact'             => $active ? __( 'The dependent plugin and the pages using it.', 'helix' ) : __( 'The plugin cannot be activated.', 'helix' ),
						'how'                => __( 'Install and activate the required plugins (Plugins › Add New), or deactivate the dependent plugin if it is no longer needed.', 'helix' ),
						'current'            => implode( ', ', $labels ),
						'suggested'          => __( 'All required plugins active', 'helix' ),
						'where'              => __( 'Plugins › Installed Plugins.', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => $severity,
					)
				)
				->source( 'plugin', $slug, WP_PLUGIN_DIR . '/' . $file )
				->fingerprint_parts( $this->fpp( array( 'compat', 'plugin_unmet_dependency', $slug ) ) );
		}
		$r->data(
			array(
				'plugins_with_dependencies' => $rows,
				'declared'                  => $declared,
			)
		);
		$r->limitation( __( 'Only dependencies declared with the "Requires Plugins" header are known; plugins that check for other plugins in code are not covered.', 'helix' ) );
		$r = $this->attach( $r, $findings );
		if ( 0 === $declared ) {
			return $r->message( __( 'No installed plugin declares plugin dependencies.', 'helix' ) );
		}
		return $r->message(
			sprintf(
				/* translators: 1: declared, 2: unmet */
				_n( '%1$d plugin declares dependencies; %2$d with unmet ones.', '%1$d plugins declare dependencies; %2$d with unmet ones.', $declared, 'helix' ),
				$declared,
				count( $findings )
			)
		);
	}

	/**
	 * PHP extensions needed by detected (active) plugins.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_plugin_extensions( $check, ScanContext $ctx ) {
		$r = $this->result( $check );
		// Documented requirements of well-known plugins: slug => [ extension => severity ].
		$map     = array(
			'woocommerce'                => array(
				'curl'     => 'high',
				'mbstring' => 'medium',
				'dom'      => 'medium',
				'zlib'     => 'low',
				'json'     => 'high',
				'openssl'  => 'high',
			),
			'woocommerce-payments'       => array(
				'openssl' => 'high',
				'curl'    => 'high',
			),
			'elementor'                  => array(
				'zip' => 'low',
				'dom' => 'medium',
			),
			'elementor-pro'              => array(
				'zip'  => 'low',
				'curl' => 'medium',
			),
			'wordfence'                  => array(
				'openssl' => 'medium',
				'curl'    => 'medium',
			),
			'updraftplus'                => array(
				'zip'  => 'medium',
				'curl' => 'medium',
			),
			'duplicator'                 => array(
				'zip' => 'medium',
			),
			'wp-mail-smtp'               => array(
				'openssl' => 'high',
			),
			'jetpack'                    => array(
				'openssl' => 'high',
				'xml'     => 'medium',
			),
			'sitepress-multilingual-cms' => array(
				'mbstring' => 'high',
				'xml'      => 'medium',
			),
			'polylang'                   => array(
				'mbstring' => 'medium',
			),
			'wordpress-seo'              => array(
				'mbstring' => 'low',
				'dom'      => 'low',
			),
			'imagify'                    => array(
				'curl' => 'medium',
			),
			'ewww-image-optimizer'       => array(
				'gd' => 'low',
			),
			'regenerate-thumbnails'      => array(
				'gd' => 'low',
			),
		);
		$active  = $this->active_plugin_slugs();
		$plugins = $this->plugins( $ctx );
		$names   = array();
		foreach ( $plugins as $file => $p ) {
			$names[ $this->plugin_slug( $file ) ] = isset( $p['Name'] ) && '' !== $p['Name'] ? wp_strip_all_tags( $p['Name'] ) : $file;
		}
		$rows     = array();
		$findings = array();
		foreach ( $active as $slug ) {
			if ( ! isset( $map[ $slug ] ) ) {
				continue;
			}
			$missing = array();
			foreach ( $map[ $slug ] as $ext => $severity ) {
				$loaded = 'gd' === $ext ? ( extension_loaded( 'gd' ) || extension_loaded( 'imagick' ) ) : extension_loaded( $ext );
				if ( ! $loaded ) {
					$missing[ $ext ] = $severity;
				}
			}
			$name   = isset( $names[ $slug ] ) ? $names[ $slug ] : $slug;
			$rows[] = array(
				'plugin'     => $name,
				'slug'       => $slug,
				'extensions' => array_keys( $map[ $slug ] ),
				'missing'    => array_keys( $missing ),
			);
			foreach ( $missing as $ext => $severity ) {
				$findings[] = $this->finding(
					$check,
					$severity,
					/* translators: 1: plugin, 2: extension */
					sprintf( __( '%1$s needs the PHP extension "%2$s", which is missing', 'helix' ), $name, $ext )
				)
					->type( 'CMP' )
					->confidence( 'likely' )
					/* translators: 1: plugin, 2: extension */
					->description( sprintf( __( '%1$s lists the %2$s extension in its documented server requirements, and it is not loaded on this server. Related features may fail or fall back to slower code.', 'helix' ), $name, $ext ) )
					->evidence(
						array(
							'plugin'    => $slug,
							'extension' => $ext,
						)
					)
					->recommendation(
						array(
							/* translators: 1: extension, 2: plugin */
							'what'               => sprintf( __( 'The %1$s extension required by %2$s is not available.', 'helix' ), $ext, $name ),
							'why'                => __( 'The plugin calls functions provided by that extension.', 'helix' ),
							'impact'             => __( 'This plugin\'s features (payments, imports, image or ZIP handling, depending on the extension).', 'helix' ),
							/* translators: %s: extension */
							'how'                => sprintf( __( 'Enable the %s extension in the hosting panel or ask the host.', 'helix' ), $ext ),
							'current'            => __( 'Not loaded', 'helix' ),
							'suggested'          => __( 'Loaded', 'helix' ),
							'where'              => __( 'Hosting control panel (PHP extensions).', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => $severity,
						)
					)
					->source( 'plugin', $slug )
					->fingerprint_parts( $this->fpp( array( 'compat', 'plugin_missing_extension', $slug, $ext ) ) );
			}
		}
		$r->data(
			array(
				'checked_plugins' => $rows,
				'known_plugins'   => count( $map ),
			)
		);
		$r->limitation( __( 'Extension requirements are known only for a list of widely used plugins; other plugins do not declare them in a standard way.', 'helix' ) );
		$r = $this->attach( $r, $findings );
		if ( empty( $rows ) ) {
			return $r->status( 'pass' )->message( __( 'No active plugin with known PHP extension requirements.', 'helix' ) );
		}
		return $r->message(
			sprintf(
				/* translators: 1: plugins, 2: missing */
				_n( '%1$d active plugin with known requirements; %2$d missing extensions.', '%1$d active plugins with known requirements; %2$d missing extensions.', count( $rows ), 'helix' ),
				count( $rows ),
				count( $findings )
			)
		);
	}

	/**
	 * Deprecated PHP features in the error logs (batched by 1 MB chunks).
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_deprecations( $check, ScanContext $ctx ) {
		$r     = $this->result( $check );
		$files = DeprecationScanner::log_files();
		if ( empty( $files ) ) {
			return $r->status( 'skip' )
				->message( __( 'No readable PHP or WordPress error log was found.', 'helix' ) )
				->limitation( __( 'Without a log, deprecated PHP usage cannot be detected. Enable WP_DEBUG_LOG (with WP_DEBUG_DISPLAY off) for a while to collect it. An empty result is not proof that no deprecated code runs.', 'helix' ) );
		}
		$max    = max( 1, (int) Settings::get( 'log_max_mb' ) ) * MB_IN_BYTES;
		$cursor = (array) $ctx->state( 'compat_dep_cursor', array() );
		$acc    = (array) $ctx->state( 'compat_dep_acc', DeprecationScanner::empty_acc() );
		// About 1.5 s of reading per pass, never past the step deadline.
		$until = min( $ctx->deadline() - 0.25, microtime( true ) + 1.5 );
		do {
			$out    = DeprecationScanner::scan_chunk( $files, $cursor, $max, $acc );
			$cursor = $out['cursor'];
			$acc    = $out['acc'];
		} while ( ! $out['done'] && microtime( true ) < $until );

		if ( ! $out['done'] ) {
			$ctx->set_state( 'compat_dep_cursor', $cursor );
			$ctx->set_state( 'compat_dep_acc', $acc );
			$ctx->again( $check );
			return $r->status( 'info' )->message( __( 'Reading error logs…', 'helix' ) );
		}
		$ctx->set_state( 'compat_dep_cursor', null );
		$ctx->set_state( 'compat_dep_acc', null );

		$findings = array();
		$plugins  = $this->plugins( $ctx );
		$names    = array();
		foreach ( $plugins as $file => $p ) {
			$names[ $this->plugin_slug( $file ) ] = isset( $p['Name'] ) && '' !== $p['Name'] ? wp_strip_all_tags( $p['Name'] ) : $file;
		}
		$components = $acc['components'];
		uasort(
			$components,
			static function ( $a, $b ) {
				return $b['count'] - $a['count'];
			}
		);
		foreach ( $components as $c ) {
			$type = $c['type'];
			$slug = $c['slug'];
			if ( 'plugin' === $type ) {
				$label = isset( $names[ $slug ] ) ? $names[ $slug ] : $slug;
			} elseif ( 'theme' === $type ) {
				$theme = wp_get_theme( $slug );
				$label = $theme->exists() ? wp_strip_all_tags( (string) $theme->get( 'Name' ) ) : $slug;
			} elseif ( 'core' === $type ) {
				$label = __( 'WordPress core', 'helix' );
			} else {
				$label = '' !== $slug ? $slug : __( 'Other code', 'helix' );
			}
			$is_ext     = in_array( $type, array( 'plugin', 'theme', 'mu-plugin', 'dropin' ), true );
			$severity   = $is_ext ? 'low' : 'info';
			$findings[] = $this->finding(
				$check,
				$severity,
				/* translators: %s: component */
				sprintf( __( '%s uses deprecated PHP features', 'helix' ), $label )
			)
				->occurrences( max( 1, (int) $c['count'] ) )
				->type( 'CMP' )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: %s: component */
						__( 'The error log contains PHP "Deprecated" notices raised in %s. Deprecated features keep working for now but are removed in a future PHP version; the code will then stop with fatal errors after a PHP upgrade.', 'helix' ),
						$label
					)
				)
				->evidence(
					array(
						'component' => $type . ( '' !== $slug ? ':' . $slug : '' ),
						'notices'   => (int) $c['count'],
						'examples'  => $c['samples'],
					)
				)
				->recommendation(
					array(
						'what'               => __( 'Code that will break in a future PHP version is running.', 'helix' ),
						'why'                => __( 'PHP removes deprecated features in later major versions.', 'helix' ),
						'impact'             => $is_ext ? __( 'This component after the next PHP upgrade.', 'helix' ) : __( 'Compatibility of the affected code after PHP upgrades.', 'helix' ),
						'how'                => $is_ext ? __( 'Update the plugin or theme; if the notices remain in the latest version, report them to its author with the examples shown.', 'helix' ) : __( 'Update WordPress and the code that raises the notices.', 'helix' ),
						/* translators: %d: count */
						'current'            => sprintf( __( '%d deprecation notices in the log', 'helix' ), (int) $c['count'] ),
						'suggested'          => __( 'No deprecation notices', 'helix' ),
						'where'              => 'plugin' === $type ? __( 'Plugins › Installed Plugins (update), or the plugin author.', 'helix' ) : ( 'theme' === $type ? __( 'Appearance › Themes (update), or the theme developer.', 'helix' ) : __( 'Dashboard › Updates.', 'helix' ) ),
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => $severity,
					)
				)
				->source( in_array( $type, \Helix\Diagnostics\Finding::SOURCE_TYPES, true ) ? $type : 'other', $slug, '' )
				->fingerprint_parts( $this->fpp( array( 'compat', 'php_deprecated', $type, $slug ) ) );
		}
		if ( $acc['wp_api']['count'] > 0 ) {
			$findings[] = $this->finding(
				$check,
				'info',
				__( 'Deprecated WordPress functions are being called', 'helix' )
			)
				->occurrences( max( 1, (int) $acc['wp_api']['count'] ) )
				->type( 'CMP' )
				->confidence( 'informational' )
				->description( __( 'Plugins or themes call WordPress functions that are deprecated. The log records where WordPress raised the notice, not the caller, so the responsible component is not identified here; the function names in the examples usually point to it.', 'helix' ) )
				->evidence(
					array(
						'notices'  => (int) $acc['wp_api']['count'],
						'examples' => $acc['wp_api']['samples'],
					)
				)
				->recommendation(
					array(
						'what'               => __( 'Deprecated WordPress APIs are in use.', 'helix' ),
						'why'                => __( 'Deprecated functions can be removed or change behaviour in future releases.', 'helix' ),
						'impact'             => __( 'The calling plugin or theme in future WordPress versions.', 'helix' ),
						'how'                => __( 'Search the plugin and theme code for the function names shown, update those components, and report remaining calls to their authors.', 'helix' ),
						'current'            => (string) $acc['wp_api']['count'],
						'suggested'          => '0',
						'where'              => __( 'Plugin or theme code.', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => 'info',
					)
				)
				->source( 'other' )
				->fingerprint_parts( $this->fpp( array( 'compat', 'wp_deprecated_api' ) ) );
		}
		$truncated = false;
		foreach ( $acc['files'] as $f ) {
			if ( ! empty( $f['truncated'] ) ) {
				$truncated = true;
			}
		}
		$r->data(
			array(
				'logs'          => $acc['files'],
				'total_notices' => (int) $acc['total'],
				'components'    => count( $components ),
				'wp_api'        => (int) $acc['wp_api']['count'],
				'max_mb'        => (int) ( $max / MB_IN_BYTES ),
			)
		);
		$r->limitation( __( 'Only deprecations that were logged are visible; code paths that did not run while logging was on are not covered.', 'helix' ) );
		if ( $truncated ) {
			$r->limitation(
				sprintf(
					/* translators: %d: MB */
					__( 'Only the last %d MB of each log were read (Settings › log size limit).', 'helix' ),
					(int) ( $max / MB_IN_BYTES )
				)
			);
		}
		$r = $this->attach( $r, $findings );
		if ( 0 === (int) $acc['total'] ) {
			return $r->message(
				sprintf(
					/* translators: %d: number of logs */
					_n( 'No deprecation notices in %d log.', 'No deprecation notices in %d logs.', count( $acc['files'] ), 'helix' ),
					count( $acc['files'] )
				)
			);
		}
		return $r->message(
			sprintf(
				/* translators: 1: notices, 2: components */
				__( '%1$d deprecation notices from %2$d components.', 'helix' ),
				(int) $acc['total'],
				count( $components )
			)
		);
	}
}
