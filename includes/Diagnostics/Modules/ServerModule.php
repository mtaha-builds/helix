<?php
/**
 * PHP & server diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Core\Settings;
use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;
use Helix\Diagnostics\Modules\Server\Lifecycle;
use Helix\Diagnostics\Modules\Server\ModuleHelpers;
use Helix\Helpers\Environment;

/**
 * PHP version and lifecycle, limits, extensions, OPcache, error settings, web and database
 * server, disk, temp and writable directories, SSL certificate. Read-only.
 */
class ServerModule extends Module {

	use ModuleHelpers;

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'server';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Server & PHP', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'PHP version, limits, extensions, OPcache, database server and disk.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'php_version'        => __( 'PHP version and support status', 'helix' ),
			'php_memory'         => __( 'PHP memory limit', 'helix' ),
			'php_time_limits'    => __( 'PHP execution and input time limits', 'helix' ),
			'php_input_vars'     => __( 'PHP max_input_vars', 'helix' ),
			'php_upload_limits'  => __( 'Upload and POST size limits', 'helix' ),
			'opcache'            => __( 'OPcache', 'helix' ),
			'php_extensions'     => __( 'Required and recommended PHP extensions', 'helix' ),
			'disabled_functions' => __( 'Disabled PHP functions', 'helix' ),
			'php_error_config'   => __( 'PHP error display and logging', 'helix' ),
			'php_timezone'       => __( 'PHP default timezone', 'helix' ),
			'php_ini'            => __( 'PHP configuration files', 'helix' ),
			'server_software'    => __( 'Web server and operating system', 'helix' ),
			'database_server'    => __( 'Database server', 'helix' ),
			'crypto_libraries'   => __( 'OpenSSL, cURL and HTTPS transports', 'helix' ),
			'disk_space'         => __( 'Free disk space', 'helix' ),
			'temp_dir'           => __( 'Temporary directory', 'helix' ),
			'writable_dirs'      => __( 'Directories WordPress needs to write to', 'helix' ),
			'ssl_certificate'    => __( 'SSL certificate', 'helix' ),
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
			case 'php_version':
				return $this->check_php_version( $check );
			case 'php_memory':
				return $this->check_php_memory( $check );
			case 'php_time_limits':
				return $this->check_time_limits( $check );
			case 'php_input_vars':
				return $this->check_input_vars( $check );
			case 'php_upload_limits':
				return $this->check_upload_limits( $check );
			case 'opcache':
				return $this->check_opcache( $check );
			case 'php_extensions':
				return $this->check_extensions( $check );
			case 'disabled_functions':
				return $this->check_disabled_functions( $check );
			case 'php_error_config':
				return $this->check_error_config( $check );
			case 'php_timezone':
				return $this->check_timezone( $check );
			case 'php_ini':
				return $this->check_php_ini( $check );
			case 'server_software':
				return $this->check_server_software( $check, $ctx );
			case 'database_server':
				return $this->check_database_server( $check );
			case 'crypto_libraries':
				return $this->check_crypto( $check );
			case 'disk_space':
				return $this->check_disk_space( $check );
			case 'temp_dir':
				return $this->check_temp_dir( $check );
			case 'writable_dirs':
				return $this->check_writable_dirs( $check );
			case 'ssl_certificate':
				return $this->check_ssl( $check );
		}
		return $this->unknown_check( $check );
	}

	/*
	 * ---------------------------------------------------------------------------------------
	 * Checks
	 * ---------------------------------------------------------------------------------------
	 */

	/**
	 * PHP version against the dated support table.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_php_version( $check ) {
		$r      = $this->result( $check );
		$now    = time();
		$status = Lifecycle::php_status( PHP_VERSION, $now );
		$branch = $status['branch'];
		$rec    = Lifecycle::wp_recommended_php();
		$phases = array(
			'active'        => __( 'Active support', 'helix' ),
			'security'      => __( 'Security fixes only', 'helix' ),
			'eol'           => __( 'End of life', 'helix' ),
			'unknown_newer' => __( 'Newer than the support table', 'helix' ),
			'unknown'       => __( 'Unknown', 'helix' ),
		);
		$r->data(
			array(
				'version'        => PHP_VERSION,
				'branch'         => $branch,
				'sapi'           => PHP_SAPI,
				'phase'          => $status['phase'],
				'phase_label'    => $phases[ $status['phase'] ],
				'active_until'   => $status['active_until'],
				'eol'            => $status['eol'],
				'days_to_eol'    => $status['days_to_eol'],
				'wp_recommended' => $rec['version'],
				'support_table'  => Lifecycle::TABLE_DATE,
				'zend_version'   => function_exists( 'zend_version' ) ? zend_version() : '',
			)
		);

		$findings = array();
		$where    = __( 'Hosting control panel (PHP version selector) or the server PHP installation.', 'helix' );
		if ( 'eol' === $status['phase'] ) {
			$since      = '' !== $status['eol'] ? $status['eol'] : __( 'an unknown date', 'helix' );
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'high' ),
				sprintf(
				/* translators: 1: PHP branch, 2: date */
					__( 'PHP %1$s is end of life (since %2$s)', 'helix' ),
					$branch,
					$since
				)
			)
				->type( 'CMP' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description(
					sprintf(
						/* translators: %s: PHP version */
						__( 'This site runs PHP %s, which no longer receives security fixes from the PHP project. Known vulnerabilities in this branch will not be patched by PHP itself.', 'helix' ),
						PHP_VERSION
					) . $this->local_note()
				)
				->evidence(
					array(
						'php_version' => PHP_VERSION,
						'eol_date'    => $status['eol'],
						'table_date'  => Lifecycle::TABLE_DATE,
					)
				)
				->recommendation(
					array(
						'what'               => sprintf( /* translators: %s: PHP version */ __( 'PHP %s is past its end-of-life date.', 'helix' ), PHP_VERSION ),
						'why'                => __( 'Unsupported PHP versions receive no security patches, and current plugins and themes increasingly drop support for them.', 'helix' ),
						'impact'             => __( 'The whole site: security exposure, failed plugin updates and unexpected incompatibilities.', 'helix' ),
						'how'                => __( 'Test the site on a staging copy with a supported PHP version, update plugins and themes first, then switch PHP in the hosting panel.', 'helix' ),
						'current'            => PHP_VERSION,
						/* translators: %s: PHP branch */
						'suggested'          => sprintf( __( 'PHP %s or newer', 'helix' ), $rec['version'] ),
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => true,
						'priority'           => $this->env_severity( 'high' ),
					)
				)
				->source( 'server', 'php' )
				->fingerprint_parts( $this->fpp( array( 'server', 'php_eol', $branch ) ) );
		} elseif ( null !== $status['days_to_eol'] && $status['days_to_eol'] <= 180 ) {
			$days       = (int) $status['days_to_eol'];
			$severity   = $days <= 90 ? 'medium' : 'low';
			$findings[] = $this->finding(
				$check,
				$this->env_severity( $severity ),
				sprintf(
				/* translators: 1: PHP branch, 2: date */
					__( 'PHP %1$s reaches end of life on %2$s', 'helix' ),
					$branch,
					$status['eol']
				)
			)
				->type( 'CMP' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description(
					sprintf(
						/* translators: 1: PHP version, 2: date, 3: number of days */
						_n( 'PHP %1$s receives only security fixes, and those end on %2$s (in %3$d day). Plan the upgrade before that date.', 'PHP %1$s receives only security fixes, and those end on %2$s (in %3$d days). Plan the upgrade before that date.', $days, 'helix' ),
						PHP_VERSION,
						$status['eol'],
						$days
					) . $this->local_note()
				)
				->evidence(
					array(
						'php_version' => PHP_VERSION,
						'eol_date'    => $status['eol'],
						'days_left'   => $days,
						'table_date'  => Lifecycle::TABLE_DATE,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The running PHP branch is close to its end-of-life date.', 'helix' ),
						'why'                => __( 'After that date security issues in PHP itself are no longer fixed.', 'helix' ),
						'impact'             => __( 'The whole site once the date has passed.', 'helix' ),
						'how'                => __( 'Schedule a PHP upgrade: test on staging, update plugins and themes, then switch PHP in the hosting panel.', 'helix' ),
						'current'            => PHP_VERSION,
						/* translators: %s: PHP branch */
						'suggested'          => sprintf( __( 'PHP %s or newer', 'helix' ), $rec['version'] ),
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => true,
						'priority'           => $this->env_severity( $severity ),
					)
				)
				->source( 'server', 'php' )
				->fingerprint_parts( $this->fpp( array( 'server', 'php_eol_soon', $branch ) ) );
		}

		$findings_status = $this->status_for( $findings );
		$r               = $this->attach( $r, $findings );
		if ( 'unknown_newer' === $status['phase'] ) {
			$r->status( 'pass' )
				->limitation(
					sprintf(
						/* translators: %s: date */
						__( 'This PHP branch is newer than the support table shipped with the plugin (dated %s), so its end-of-life date is not known here.', 'helix' ),
						Lifecycle::TABLE_DATE
					)
				);
		} elseif ( 'unknown' === $status['phase'] ) {
			$r->status( 'info' )->limitation( __( 'The PHP version could not be matched to the support table.', 'helix' ) );
		}

		if ( 'eol' === $status['phase'] ) {
			/* translators: 1: PHP version, 2: date */
			$r->message( sprintf( __( 'PHP %1$s is end of life since %2$s.', 'helix' ), PHP_VERSION, '' !== $status['eol'] ? $status['eol'] : '?' ) );
		} elseif ( 'pass' !== $findings_status ) {
			/* translators: 1: PHP version, 2: date */
			$r->message( sprintf( __( 'PHP %1$s is supported until %2$s.', 'helix' ), PHP_VERSION, $status['eol'] ) );
		} elseif ( '' !== $status['eol'] ) {
			/* translators: 1: PHP version, 2: support phase, 3: date */
			$r->message( sprintf( __( 'PHP %1$s (%2$s, supported until %3$s).', 'helix' ), PHP_VERSION, $phases[ $status['phase'] ], $status['eol'] ) );
		} else {
			/* translators: %s: PHP version */
			$r->message( sprintf( __( 'PHP %s.', 'helix' ), PHP_VERSION ) );
		}
		return $r;
	}

	/**
	 * Check memory_limit.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_php_memory( $check ) {
		$r        = $this->result( $check );
		$runtime  = $this->ini( 'memory_limit' );
		$ini_file = get_cfg_var( 'memory_limit' );
		$bytes    = Environment::bytes( $runtime );
		$peak     = memory_get_peak_usage( true );
		$slugs    = $this->active_plugin_slugs();
		$heavy    = array_values( array_intersect( $slugs, array( 'woocommerce', 'elementor', 'elementor-pro', 'divi-builder', 'js_composer', 'beaver-builder-lite-version', 'bb-plugin', 'wpml-string-translation', 'sitepress-multilingual-cms', 'buddypress', 'bbpress', 'learnpress', 'sfwd-lms' ) ) );
		$theme    = get_template();
		if ( in_array( $theme, array( 'Divi', 'Avada', 'bricks', 'Extra' ), true ) ) {
			$heavy[] = $theme;
		}
		$r->data(
			array(
				'memory_limit'         => $runtime,
				'memory_limit_bytes'   => $bytes,
				'php_ini_memory_limit' => false === $ini_file ? '' : (string) $ini_file,
				'wp_memory_limit'      => defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : '',
				'wp_max_memory_limit'  => defined( 'WP_MAX_MEMORY_LIMIT' ) ? (string) WP_MAX_MEMORY_LIMIT : '',
				'peak_usage'           => Environment::format_bytes( $peak ),
				'peak_usage_bytes'     => $peak,
				'heavy_components'     => $heavy,
			)
		);

		if ( -1 === $bytes ) {
			$r->limitation( __( 'memory_limit is -1 (unlimited). A single runaway request can then use all server memory; most hosts set a limit.', 'helix' ) );
			return $r->status( 'pass' )->message( __( 'PHP memory_limit is unlimited (-1).', 'helix' ) );
		}

		$findings = array();
		$severity = '';
		$suggest  = '256M';
		if ( $bytes > 0 && $bytes < 64 * MB_IN_BYTES ) {
			$severity = 'high';
		} elseif ( $bytes > 0 && $bytes < 128 * MB_IN_BYTES ) {
			$severity = 'medium';
		} elseif ( $bytes > 0 && $bytes < 256 * MB_IN_BYTES && ! empty( $heavy ) ) {
			$severity = 'low';
		}
		if ( '' !== $severity ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( $severity ),
				/* translators: %s: memory limit */
				sprintf( __( 'PHP memory limit is low (%s)', 'helix' ), $runtime )
			)
				->type( 'PRF' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description(
					( empty( $heavy )
						? __( 'WordPress needs at least 128 MB for comfortable admin use; lower limits cause "Allowed memory size exhausted" fatal errors during updates, imports and image processing.', 'helix' )
						/* translators: %s: component list */
						: sprintf( __( 'Memory-heavy components are active (%s). Their authors recommend at least 256 MB; lower limits cause "Allowed memory size exhausted" fatal errors in the editor and during imports.', 'helix' ), implode( ', ', $heavy ) )
					) . $this->local_note()
				)
				->evidence(
					array(
						'memory_limit' => $runtime,
						'peak_usage'   => Environment::format_bytes( $peak ),
						'heavy'        => $heavy,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The PHP memory limit available to WordPress is below the recommended value.', 'helix' ),
						'why'                => __( 'When PHP runs out of memory the request stops with a fatal error.', 'helix' ),
						'impact'             => __( 'Admin pages, page builders, updates, imports and image uploads.', 'helix' ),
						'how'                => __( 'Raise memory_limit in php.ini or the hosting panel. WP_MEMORY_LIMIT in wp-config.php can only raise it up to what the server allows.', 'helix' ),
						'current'            => $runtime,
						'suggested'          => $suggest,
						'where'              => __( 'php.ini, .user.ini or the hosting panel (PHP settings); WP_MEMORY_LIMIT in wp-config.php.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( $severity ),
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'memory_limit_low' ) ) );
		}

		$r = $this->attach( $r, $findings );
		/* translators: 1: memory limit, 2: peak usage */
		return $r->message( sprintf( __( 'memory_limit %1$s; this request peaked at %2$s.', 'helix' ), $runtime, Environment::format_bytes( $peak ) ) );
	}

	/**
	 * Check max_execution_time / max_input_time.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_time_limits( $check ) {
		$r          = $this->result( $check );
		$exec       = (int) $this->ini( 'max_execution_time' );
		$input      = (int) $this->ini( 'max_input_time' );
		$cfg_exec   = get_cfg_var( 'max_execution_time' );
		$can_extend = $this->fn_ok( 'set_time_limit' );
		$r->data(
			array(
				'max_execution_time'         => $exec,
				'php_ini_max_execution_time' => false === $cfg_exec ? '' : (string) $cfg_exec,
				'max_input_time'             => $input,
				'set_time_limit_available'   => $can_extend,
				'sapi'                       => PHP_SAPI,
			)
		);
		if ( 'cli' === PHP_SAPI ) {
			$r->limitation( __( 'Measured from the command line, where PHP has no execution time limit. Web requests may use a different value.', 'helix' ) );
		}

		$findings = array();
		if ( $exec > 0 && $exec < 30 ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( $can_extend ? 'low' : 'medium' ),
				/* translators: %d: seconds */
				sprintf( __( 'PHP max_execution_time is short (%d s)', 'helix' ), $exec )
			)
				->type( 'PRF' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description(
					( $can_extend
						? __( 'Long tasks such as updates, imports and backups may stop with "Maximum execution time exceeded". WordPress can extend the limit for some tasks because set_time_limit() is available.', 'helix' )
						: __( 'Long tasks such as updates, imports and backups may stop with "Maximum execution time exceeded", and set_time_limit() is disabled, so WordPress cannot extend the limit.', 'helix' )
					) . $this->local_note()
				)
				->evidence(
					array(
						'max_execution_time' => $exec,
						'set_time_limit'     => $can_extend ? 'available' : 'disabled',
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The maximum execution time of PHP requests is below 30 seconds.', 'helix' ),
						'why'                => __( 'Requests that run longer are stopped half way, which can leave updates or imports incomplete.', 'helix' ),
						'impact'             => __( 'Plugin/theme/core updates, imports, exports, backups and image processing.', 'helix' ),
						'how'                => __( 'Raise max_execution_time in php.ini or the hosting panel.', 'helix' ),
						'current'            => $exec . ' s',
						'suggested'          => '60–300 s',
						'where'              => __( 'php.ini, .user.ini or the hosting panel (PHP settings).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'low' ),
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'max_execution_time_low' ) ) );
		}
		if ( $input > 0 && $input < 30 ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'low' ),
				/* translators: %d: seconds */
				sprintf( __( 'PHP max_input_time is short (%d s)', 'helix' ), $input )
			)
				->type( 'PRF' )
				->confidence( $this->env_confidence( 'likely' ) )
				->description( __( 'max_input_time limits how long PHP spends receiving request data. Large uploads over slow connections can fail before WordPress receives the file.', 'helix' ) . $this->local_note() )
				->evidence( array( 'max_input_time' => $input ) )
				->recommendation(
					array(
						'what'               => __( 'The time PHP allows for receiving request input is short.', 'helix' ),
						'why'                => __( 'Uploads that take longer are cut off.', 'helix' ),
						'impact'             => __( 'Large media and import file uploads.', 'helix' ),
						'how'                => __( 'Raise max_input_time, or set it to -1 to use max_execution_time.', 'helix' ),
						'current'            => $input . ' s',
						'suggested'          => '60 s or -1',
						'where'              => __( 'php.ini, .user.ini or the hosting panel (PHP settings).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'low' ),
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'max_input_time_low' ) ) );
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: max_execution_time, 2: max_input_time */
				__( 'max_execution_time %1$s, max_input_time %2$s.', 'helix' ),
				0 === $exec ? __( 'unlimited', 'helix' ) : $exec . ' s',
				-1 === $input ? __( 'same as execution time', 'helix' ) : $input . ' s'
			)
		);
	}

	/**
	 * Check max_input_vars, compared against the largest navigation menu.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_input_vars( $check ) {
		global $wpdb;
		$r     = $this->result( $check );
		$limit = (int) $this->ini( 'max_input_vars' );
		$items = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(`count`) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", 'nav_menu' ) );
		// The menu editor submits about 12 fields per menu item plus some fixed fields.
		$needed = $items * 12 + 50;
		$r->data(
			array(
				'max_input_vars'        => $limit,
				'largest_menu_items'    => $items,
				'estimated_menu_fields' => $needed,
			)
		);
		if ( $limit <= 0 ) {
			return $r->status( 'info' )->message( __( 'max_input_vars is not reported by this server.', 'helix' ) )
				->limitation( __( 'The max_input_vars setting could not be read.', 'helix' ) );
		}

		$findings = array();
		$severity = '';
		$why      = '';
		if ( $needed > $limit * 0.9 ) {
			$severity = 'medium';
			$why      = sprintf(
				/* translators: 1: menu item count, 2: field estimate, 3: limit */
				__( 'The largest navigation menu has %1$d items, which the menu editor submits as roughly %2$d fields. With max_input_vars at %3$d, saving that menu can silently drop the last items.', 'helix' ),
				$items,
				$needed,
				$limit
			);
		} elseif ( $limit < 1000 ) {
			$severity = 'low';
			/* translators: %d: limit */
			$why = sprintf( __( 'max_input_vars is %d, below the PHP default of 1000. Large forms (menus, page builder settings, option pages) can lose fields when saved.', 'helix' ), $limit );
		}
		if ( '' !== $severity ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( $severity ),
				/* translators: %d: limit */
				sprintf( __( 'max_input_vars (%d) may truncate large forms', 'helix' ), $limit )
			)
				->type( 'BUG' )
				->confidence( $this->env_confidence( 'medium' === $severity ? 'likely' : 'possible' ) )
				->description( $why . $this->local_note() )
				->evidence(
					array(
						'max_input_vars'     => $limit,
						'largest_menu_items' => $items,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'PHP accepts fewer form fields per request than some admin screens send.', 'helix' ),
						'why'                => __( 'PHP silently discards fields above the limit, so settings are saved incompletely without an error.', 'helix' ),
						'impact'             => __( 'Navigation menus, page builder panels, WooCommerce variations and large option pages.', 'helix' ),
						'how'                => __( 'Raise max_input_vars in php.ini or the hosting panel.', 'helix' ),
						'current'            => (string) $limit,
						'suggested'          => (string) max( 3000, (int) ( ceil( $needed / 1000 ) * 1000 ) ),
						'where'              => __( 'php.ini, .user.ini or the hosting panel (PHP settings).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( $severity ),
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'max_input_vars_low' ) ) );
		}
		$r = $this->attach( $r, $findings );
		/* translators: 1: limit, 2: menu item count */
		return $r->message( sprintf( __( 'max_input_vars %1$d; largest menu has %2$d items.', 'helix' ), $limit, $items ) );
	}

	/**
	 * Check upload_max_filesize / post_max_size / file_uploads.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_upload_limits( $check ) {
		$r         = $this->result( $check );
		$upload    = $this->ini( 'upload_max_filesize' );
		$post      = $this->ini( 'post_max_size' );
		$up_b      = Environment::bytes( $upload );
		$post_b    = Environment::bytes( $post );
		$mem_b     = Environment::bytes( $this->ini( 'memory_limit' ) );
		$uploads   = $this->ini_bool( 'file_uploads' );
		$max_files = (int) $this->ini( 'max_file_uploads' );
		$effective = function_exists( 'wp_max_upload_size' ) ? (int) wp_max_upload_size() : min( $up_b, $post_b > 0 ? $post_b : PHP_INT_MAX );
		$r->data(
			array(
				'file_uploads'        => $uploads,
				'upload_max_filesize' => $upload,
				'post_max_size'       => $post,
				'max_file_uploads'    => $max_files,
				'effective_max'       => Environment::format_bytes( $effective ),
				'effective_max_bytes' => $effective,
			)
		);

		$where    = __( 'php.ini, .user.ini or the hosting panel (PHP settings).', 'helix' );
		$findings = array();
		if ( ! $uploads ) {
			$findings[] = $this->finding( $check, 'high', __( 'PHP file uploads are disabled', 'helix' ) )
				->type( 'BUG' )
				->confidence( 'confirmed' )
				->description( __( 'file_uploads is off, so no file can be uploaded: the Media Library, plugin/theme ZIP uploads and form attachments all fail.', 'helix' ) )
				->evidence( array( 'file_uploads' => 'off' ) )
				->recommendation(
					array(
						'what'               => __( 'PHP rejects all file uploads.', 'helix' ),
						'why'                => __( 'WordPress relies on PHP uploads for media and package uploads.', 'helix' ),
						'impact'             => __( 'Media Library, plugin and theme uploads, import tools and upload fields in forms.', 'helix' ),
						'how'                => __( 'Turn file_uploads on.', 'helix' ),
						'current'            => 'Off',
						'suggested'          => 'On',
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => 'high',
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'file_uploads_off' ) ) );
		}
		if ( $post_b > 0 && $up_b > $post_b ) {
			$findings[] = $this->finding( $check, $this->env_severity( 'medium' ), __( 'upload_max_filesize is larger than post_max_size', 'helix' ) )
				->type( 'BUG' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description(
					sprintf(
						/* translators: 1: upload_max_filesize, 2: post_max_size */
						__( 'upload_max_filesize is %1$s but post_max_size is %2$s. The whole request must fit in post_max_size, so the real limit is the smaller value, and an upload between the two fails with an empty request instead of a clear error.', 'helix' ),
						$upload,
						$post
					) . $this->local_note()
				)
				->evidence(
					array(
						'upload_max_filesize' => $upload,
						'post_max_size'       => $post,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The two upload limits contradict each other.', 'helix' ),
						'why'                => __( 'Requests larger than post_max_size arrive empty, which looks like a broken form or a "link expired" error.', 'helix' ),
						'impact'             => __( 'Media uploads, plugin/theme uploads and import tools.', 'helix' ),
						'how'                => __( 'Set post_max_size slightly larger than upload_max_filesize.', 'helix' ),
						/* translators: 1: upload_max_filesize, 2: post_max_size */
						'current'            => sprintf( __( 'upload_max_filesize %1$s, post_max_size %2$s', 'helix' ), $upload, $post ),
						/* translators: %s: upload_max_filesize */
						'suggested'          => sprintf( __( 'post_max_size above %s', 'helix' ), $upload ),
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'medium' ),
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'upload_post_mismatch' ) ) );
		}
		if ( $uploads && $effective > 0 && $effective < 8 * MB_IN_BYTES ) {
			$sev        = $effective < 2 * MB_IN_BYTES ? 'medium' : 'low';
			$findings[] = $this->finding(
				$check,
				$this->env_severity( $sev ),
				/* translators: %s: size */
				sprintf( __( 'Maximum upload size is small (%s)', 'helix' ), Environment::format_bytes( $effective ) )
			)
				->type( 'BUG' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description( __( 'High-resolution photos, PDFs, videos and plugin ZIP files are often larger than this and will be rejected.', 'helix' ) . $this->local_note() )
				->evidence(
					array(
						'upload_max_filesize' => $upload,
						'post_max_size'       => $post,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The largest file WordPress can accept is small.', 'helix' ),
						'why'                => __( 'Editors cannot upload common media and package files.', 'helix' ),
						'impact'             => __( 'Media Library and plugin/theme uploads.', 'helix' ),
						'how'                => __( 'Raise upload_max_filesize and post_max_size together.', 'helix' ),
						'current'            => Environment::format_bytes( $effective ),
						'suggested'          => '64M',
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( $sev ),
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'upload_size_small' ) ) );
		}
		if ( $mem_b > 0 && $post_b > $mem_b ) {
			$r->limitation(
				sprintf(
					/* translators: 1: post_max_size, 2: memory_limit */
					__( 'post_max_size (%1$s) is larger than memory_limit (%2$s). PHP does not hold uploads in memory, but plugins that read whole uploaded files can run out of memory.', 'helix' ),
					$post,
					$this->ini( 'memory_limit' )
				)
			);
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: effective size, 2: upload_max_filesize, 3: post_max_size */
				__( 'Maximum upload %1$s (upload_max_filesize %2$s, post_max_size %3$s).', 'helix' ),
				Environment::format_bytes( $effective ),
				$upload,
				$post
			)
		);
	}

	/**
	 * OPcache.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_opcache( $check ) {
		$r        = $this->result( $check );
		$loaded   = extension_loaded( 'Zend OPcache' );
		$ini_key  = 'cli' === PHP_SAPI ? 'opcache.enable_cli' : 'opcache.enable';
		$enabled  = $loaded && $this->ini_bool( $ini_key );
		$status   = null;
		$readable = false;
		if ( $enabled && $this->fn_ok( 'opcache_get_status' ) ) {
			// opcache.restrict_api can make this emit a warning and return false.
			$status   = @opcache_get_status( false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$readable = is_array( $status );
		}
		$data = array(
			'loaded'                => $loaded,
			'enabled'               => $enabled,
			'sapi'                  => PHP_SAPI,
			'validate_timestamps'   => $loaded ? $this->ini_bool( 'opcache.validate_timestamps' ) : null,
			'memory_consumption'    => $loaded ? $this->ini( 'opcache.memory_consumption' ) . 'M' : '',
			'max_accelerated_files' => $loaded ? (int) $this->ini( 'opcache.max_accelerated_files' ) : 0,
			'jit'                   => $loaded ? $this->ini( 'opcache.jit' ) : '',
		);
		if ( $readable ) {
			$mem  = isset( $status['memory_usage'] ) ? $status['memory_usage'] : array();
			$stat = isset( $status['opcache_statistics'] ) ? $status['opcache_statistics'] : array();
			$used = isset( $mem['used_memory'] ) ? (int) $mem['used_memory'] : 0;
			$free = isset( $mem['free_memory'] ) ? (int) $mem['free_memory'] : 0;
			$data = array_merge(
				$data,
				array(
					'cache_full'      => ! empty( $status['cache_full'] ),
					'used_memory'     => Environment::format_bytes( $used ),
					'free_memory'     => Environment::format_bytes( $free ),
					'memory_used_pct' => ( $used + $free ) > 0 ? round( $used / ( $used + $free ) * 100, 1 ) : null,
					'hit_rate'        => isset( $stat['opcache_hit_rate'] ) ? round( (float) $stat['opcache_hit_rate'], 1 ) : null,
					'cached_scripts'  => isset( $stat['num_cached_scripts'] ) ? (int) $stat['num_cached_scripts'] : null,
					'oom_restarts'    => isset( $stat['oom_restarts'] ) ? (int) $stat['oom_restarts'] : null,
				)
			);
		}
		$r->data( $data );
		if ( 'cli' === PHP_SAPI ) {
			$r->limitation( __( 'Measured from the command line. OPcache for web requests is configured separately (opcache.enable vs opcache.enable_cli).', 'helix' ) );
		}

		$findings = array();
		if ( ! $enabled ) {
			$findings[] = $this->finding( $check, $this->env_severity( 'medium' ), __( 'OPcache is not enabled', 'helix' ) )
				->type( 'PRF' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description(
					( $loaded
						? __( 'The OPcache extension is installed but switched off, so PHP compiles every WordPress file again on every request.', 'helix' )
						: __( 'The OPcache extension is not loaded, so PHP compiles every WordPress file again on every request.', 'helix' )
					) . $this->local_note()
				)
				->evidence(
					array(
						'extension_loaded' => $loaded ? 'yes' : 'no',
						$ini_key           => $loaded ? $this->ini( $ini_key ) : '',
					)
				)
				->recommendation(
					array(
						'what'               => __( 'PHP bytecode caching is off.', 'helix' ),
						'why'                => __( 'Without OPcache every request recompiles hundreds of PHP files, which typically adds tens to hundreds of milliseconds of server time.', 'helix' ),
						'impact'             => __( 'Every page view, admin screen, REST and AJAX request.', 'helix' ),
						'how'                => $loaded ? __( 'Set opcache.enable=1 (and a reasonable opcache.memory_consumption such as 128).', 'helix' ) : __( 'Ask the host to load the Zend OPcache extension and set opcache.enable=1.', 'helix' ),
						'current'            => $loaded ? __( 'Installed, disabled', 'helix' ) : __( 'Not loaded', 'helix' ),
						'suggested'          => __( 'Enabled', 'helix' ),
						'where'              => __( 'php.ini or the hosting panel (PHP extensions / settings).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'medium' ),
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'opcache_off' ) ) );
		} elseif ( $readable && ( ! empty( $status['cache_full'] ) || ( isset( $data['memory_used_pct'] ) && $data['memory_used_pct'] >= 95 ) ) ) {
			$findings[] = $this->finding( $check, $this->env_severity( 'low' ), __( 'OPcache memory is full', 'helix' ) )
				->type( 'PRF' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description( __( 'OPcache has no free memory left, so new or changed files are not cached and the cache may restart repeatedly.', 'helix' ) . $this->local_note() )
				->evidence(
					array(
						'cache_full'      => ! empty( $status['cache_full'] ) ? 'yes' : 'no',
						'memory_used_pct' => $data['memory_used_pct'],
						'oom_restarts'    => $data['oom_restarts'],
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The OPcache memory pool is exhausted.', 'helix' ),
						'why'                => __( 'Scripts that do not fit are compiled on every request.', 'helix' ),
						'impact'             => __( 'Server response time.', 'helix' ),
						'how'                => __( 'Increase opcache.memory_consumption (and opcache.max_accelerated_files if many files are cached).', 'helix' ),
						'current'            => $data['memory_consumption'],
						'suggested'          => __( 'About 50% more than now', 'helix' ),
						'where'              => __( 'php.ini or the hosting panel.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'low' ),
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'opcache_full' ) ) );
		}
		if ( $enabled && ! $readable ) {
			$r->limitation( __( 'OPcache is enabled, but its statistics are not readable (opcache.restrict_api or a disabled function), so memory use and hit rate are unknown.', 'helix' ) );
		}
		$r = $this->attach( $r, $findings );
		if ( ! $enabled ) {
			return $r->message( __( 'OPcache is not enabled.', 'helix' ) );
		}
		if ( $readable && null !== $data['hit_rate'] ) {
			/* translators: 1: hit rate, 2: used memory */
			return $r->message( sprintf( __( 'OPcache enabled, %1$s%% hit rate, %2$s used.', 'helix' ), $data['hit_rate'], $data['used_memory'] ) );
		}
		return $r->message( __( 'OPcache is enabled.', 'helix' ) );
	}

	/**
	 * Extensions.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_extensions( $check ) {
		$r = $this->result( $check );
		// ext => [ severity when missing, purpose ].
		$required    = array(
			'mysqli'   => array( 'critical', __( 'database connection (mysqli driver)', 'helix' ) ),
			'curl'     => array( 'medium', __( 'HTTP requests to WordPress.org and APIs (updates, licences, payments)', 'helix' ) ),
			'json'     => array( 'high', __( 'JSON encoding for REST API, block editor and AJAX', 'helix' ) ),
			'mbstring' => array( 'medium', __( 'multibyte (UTF-8) string handling', 'helix' ) ),
			'openssl'  => array( 'high', __( 'HTTPS connections and signature verification of updates', 'helix' ) ),
			'zip'      => array( 'low', __( 'unzipping plugin, theme and core updates (slower PclZip fallback otherwise)', 'helix' ) ),
			'xml'      => array( 'medium', __( 'XML parsing (feeds, importers, XML-RPC)', 'helix' ) ),
			'dom'      => array( 'medium', __( 'HTML/XML document handling used by core and many plugins', 'helix' ) ),
			'fileinfo' => array( 'low', __( 'detecting the real type of uploaded files', 'helix' ) ),
			'sodium'   => array( 'low', __( 'modern cryptography (a slower PHP fallback is used otherwise)', 'helix' ) ),
		);
		$recommended = array(
			'exif'      => __( 'reading photo orientation and metadata', 'helix' ),
			'intl'      => __( 'locale-aware formatting and IDN domains', 'helix' ),
			'iconv'     => __( 'character set conversion', 'helix' ),
			'zlib'      => __( 'gzip compression', 'helix' ),
			'simplexml' => __( 'simple XML parsing', 'helix' ),
			'xmlreader' => __( 'streaming XML parsing', 'helix' ),
			'filter'    => __( 'input validation', 'helix' ),
			'hash'      => __( 'hashing', 'helix' ),
			'pcre'      => __( 'regular expressions', 'helix' ),
		);
		$has_gd      = extension_loaded( 'gd' );
		$has_imagick = extension_loaded( 'imagick' );
		$loaded_list = array_map( 'strtolower', get_loaded_extensions() );
		sort( $loaded_list );

		$missing_required    = array();
		$missing_recommended = array();
		foreach ( $required as $ext => $info ) {
			if ( ! extension_loaded( $ext ) ) {
				$missing_required[ $ext ] = $info;
			}
		}
		foreach ( $recommended as $ext => $purpose ) {
			if ( ! extension_loaded( $ext ) ) {
				$missing_recommended[ $ext ] = $purpose;
			}
		}
		$r->data(
			array(
				'loaded'              => $loaded_list,
				'loaded_count'        => count( $loaded_list ),
				'image_editor'        => $has_imagick ? 'imagick' : ( $has_gd ? 'gd' : 'none' ),
				'gd'                  => $has_gd,
				'imagick'             => $has_imagick,
				'missing_required'    => array_keys( $missing_required ),
				'missing_recommended' => array_keys( $missing_recommended ),
			)
		);

		$findings = array();
		$where    = __( 'Hosting control panel (PHP extensions) or the server PHP installation.', 'helix' );
		foreach ( $missing_required as $ext => $info ) {
			list( $severity, $purpose ) = $info;
			$findings[]                 = $this->finding(
				$check,
				$severity,
				/* translators: %s: extension name */
				sprintf( __( 'Required PHP extension "%s" is missing', 'helix' ), $ext )
			)
				->type( 'CMP' )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: extension, 2: purpose */
						__( 'The PHP extension %1$s is not loaded. WordPress and plugins use it for %2$s.', 'helix' ),
						$ext,
						$purpose
					)
				)
				->evidence( array( 'extension' => $ext ) )
				->recommendation(
					array(
						/* translators: %s: extension */
						'what'               => sprintf( __( 'The %s extension is not available.', 'helix' ), $ext ),
						'why'                => __( 'Features depending on it fail or fall back to slower, less secure code.', 'helix' ),
						'impact'             => $purpose,
						/* translators: %s: extension */
						'how'                => sprintf( __( 'Enable the %s extension in the hosting panel or ask the host to install it.', 'helix' ), $ext ),
						'current'            => __( 'Not loaded', 'helix' ),
						'suggested'          => __( 'Loaded', 'helix' ),
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $severity,
					)
				)
				->source( 'server', 'php' )
				->fingerprint_parts( $this->fpp( array( 'server', 'missing_extension', $ext ) ) );
		}
		if ( ! $has_gd && ! $has_imagick ) {
			$findings[] = $this->finding( $check, 'medium', __( 'No image editing extension (GD or Imagick)', 'helix' ) )
				->type( 'CMP' )
				->confidence( 'confirmed' )
				->description( __( 'Neither GD nor Imagick is loaded, so WordPress cannot create thumbnails, crop, rotate or convert uploaded images. Every page then loads full-size originals.', 'helix' ) )
				->evidence(
					array(
						'gd'      => 'no',
						'imagick' => 'no',
					)
				)
				->recommendation(
					array(
						'what'               => __( 'No PHP image library is available.', 'helix' ),
						'why'                => __( 'Responsive image sizes and image editing depend on GD or Imagick.', 'helix' ),
						'impact'             => __( 'Media uploads, thumbnails, page weight and image editing.', 'helix' ),
						'how'                => __( 'Enable the gd or imagick extension.', 'helix' ),
						'current'            => __( 'None', 'helix' ),
						'suggested'          => 'imagick or gd',
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => 'medium',
					)
				)
				->source( 'server', 'php' )
				->fingerprint_parts( $this->fpp( array( 'server', 'missing_extension', 'gd_imagick' ) ) );
		}
		if ( ! empty( $missing_recommended ) ) {
			$list = array();
			foreach ( $missing_recommended as $ext => $purpose ) {
				$list[] = $ext . ' (' . $purpose . ')';
			}
			$findings[] = $this->finding( $check, 'info', __( 'Some recommended PHP extensions are not loaded', 'helix' ) )
				->type( 'CMP' )
				->confidence( 'informational' )
				/* translators: %s: extension list */
				->description( sprintf( __( 'WordPress Site Health recommends these extensions; they are optional but some plugins expect them: %s.', 'helix' ), implode( '; ', $list ) ) )
				->evidence( array( 'missing' => array_keys( $missing_recommended ) ) )
				->recommendation(
					array(
						'what'               => __( 'Optional PHP extensions are missing.', 'helix' ),
						'why'                => __( 'Missing optional extensions reduce features or performance in some plugins.', 'helix' ),
						'impact'             => __( 'Specific features only (see list).', 'helix' ),
						'how'                => __( 'Enable them in the hosting panel if a plugin you use needs them.', 'helix' ),
						'current'            => implode( ', ', array_keys( $missing_recommended ) ) . ' ' . __( 'missing', 'helix' ),
						'suggested'          => __( 'Loaded', 'helix' ),
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => 'info',
					)
				)
				->source( 'server', 'php' )
				->fingerprint_parts( $this->fpp( array( 'server', 'missing_recommended_extensions' ) ) );
		}
		$r = $this->attach( $r, $findings );
		if ( empty( $missing_required ) && ( $has_gd || $has_imagick ) ) {
			return $r->message(
				sprintf(
					/* translators: 1: number of extensions, 2: image library */
					__( 'All required extensions are loaded (%1$d extensions, image library: %2$s).', 'helix' ),
					count( $loaded_list ),
					$has_imagick ? 'Imagick' : 'GD'
				)
			);
		}
		/* translators: %s: list */
		return $r->message( sprintf( __( 'Missing required extensions: %s.', 'helix' ), implode( ', ', array_merge( array_keys( $missing_required ), ( $has_gd || $has_imagick ) ? array() : array( 'gd/imagick' ) ) ) ) );
	}

	/**
	 * Check disable_functions.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_disabled_functions( $check ) {
		$r        = $this->result( $check );
		$disabled = $this->disabled_list();
		// Functions whose absence breaks WordPress behaviour => [ severity, effect ].
		$important = array(
			'curl_exec'            => array( 'medium', __( 'HTTP requests through cURL (updates, APIs, payments)', 'helix' ) ),
			'curl_multi_exec'      => array( 'medium', __( 'parallel HTTP requests through cURL', 'helix' ) ),
			'fsockopen'            => array( 'low', __( 'socket connections (some SMTP and HTTP fallbacks)', 'helix' ) ),
			'stream_socket_client' => array( 'low', __( 'stream HTTP transport and SMTP connections', 'helix' ) ),
			'set_time_limit'       => array( 'low', __( 'extending the time limit during updates, imports and backups', 'helix' ) ),
			'ini_set'              => array( 'low', __( 'runtime configuration such as raising memory for admin screens', 'helix' ) ),
			'ignore_user_abort'    => array( 'low', __( 'finishing cron and update tasks after the browser disconnects', 'helix' ) ),
			'error_log'            => array( 'low', __( 'writing errors to the PHP or debug log', 'helix' ) ),
			'gzinflate'            => array( 'low', __( 'decompressing HTTP responses and update packages', 'helix' ) ),
			'parse_ini_file'       => array( 'info', __( 'reading configuration files in some plugins', 'helix' ) ),
			'mail'                 => array( 'info', __( 'sending email with PHP mail() (not needed when an SMTP plugin is used)', 'helix' ) ),
		);
		$hit       = array_intersect_key( $important, array_flip( $disabled ) );
		$r->data(
			array(
				'disabled'       => $disabled,
				'disabled_count' => count( $disabled ),
				'affecting_wp'   => array_keys( $hit ),
			)
		);

		$findings = array();
		foreach ( $hit as $fn => $info ) {
			list( $severity, $effect ) = $info;
			$findings[]                = $this->finding(
				$check,
				$this->env_severity( $severity ),
				/* translators: %s: function name */
				sprintf( __( 'PHP function %s() is disabled', 'helix' ), $fn )
			)
				->type( 'CMP' )
				->confidence( $this->env_confidence( 'mail' === $fn || 'parse_ini_file' === $fn ? 'informational' : 'confirmed' ) )
				/* translators: 1: function, 2: effect */
				->description( sprintf( __( '%1$s() is listed in disable_functions. WordPress or plugins use it for %2$s.', 'helix' ), $fn, $effect ) . $this->local_note() )
				->evidence( array( 'function' => $fn ) )
				->recommendation(
					array(
						/* translators: %s: function */
						'what'               => sprintf( __( '%s() is disabled by the server configuration.', 'helix' ), $fn ),
						'why'                => __( 'Hosts disable functions for security; some of them are needed for normal WordPress operation.', 'helix' ),
						'impact'             => $effect,
						/* translators: %s: function */
						'how'                => sprintf( __( 'If the affected feature is needed, ask the host to remove %s from disable_functions.', 'helix' ), $fn ),
						'current'            => __( 'Disabled', 'helix' ),
						'suggested'          => __( 'Enabled (if the feature is used)', 'helix' ),
						'where'              => __( 'php.ini (disable_functions) or the hosting panel.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( $severity ),
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'disabled_function', $fn ) ) );
		}
		$r = $this->attach( $r, $findings );
		if ( empty( $disabled ) ) {
			return $r->message( __( 'No PHP functions are disabled.', 'helix' ) );
		}
		return $r->message(
			sprintf(
				/* translators: 1: count, 2: count affecting WordPress */
				__( '%1$d functions disabled, %2$d of them used by WordPress features.', 'helix' ),
				count( $disabled ),
				count( $hit )
			)
		);
	}

	/**
	 * Check error_reporting / display_errors / log_errors.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_error_config( $check ) {
		$r          = $this->result( $check );
		$display    = $this->ini_bool( 'display_errors' );
		$startup    = $this->ini_bool( 'display_startup_errors' );
		$log        = $this->ini_bool( 'log_errors' );
		$log_target = $this->ini( 'error_log' );
		$level      = error_reporting();
		$names      = array();
		foreach ( array( 'E_ERROR', 'E_WARNING', 'E_PARSE', 'E_NOTICE', 'E_CORE_ERROR', 'E_CORE_WARNING', 'E_COMPILE_ERROR', 'E_COMPILE_WARNING', 'E_USER_ERROR', 'E_USER_WARNING', 'E_USER_NOTICE', 'E_RECOVERABLE_ERROR', 'E_DEPRECATED', 'E_USER_DEPRECATED' ) as $const ) {
			if ( defined( $const ) && ( $level & constant( $const ) ) ) {
				$names[] = $const;
			}
		}
		$production = Environment::is_production();
		$r->data(
			array(
				'display_errors'         => $display,
				'display_startup_errors' => $startup,
				'log_errors'             => $log,
				'error_log'              => '' === $log_target ? __( 'Server default (web server error log)', 'helix' ) : $this->display_path( $log_target ),
				'error_reporting'        => $level,
				'error_reporting_levels' => $names,
				'wp_debug'               => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'environment'            => Environment::type(),
			)
		);
		if ( 'cli' === PHP_SAPI ) {
			$r->limitation( __( 'Measured from the command line; web requests may use different display_errors settings.', 'helix' ) );
		}

		$findings = array();
		if ( $display && $production ) {
			$findings[] = $this->finding( $check, 'medium', __( 'PHP display_errors is on in production', 'helix' ) )
				->type( 'SEC' )
				->confidence( 'confirmed' )
				->description( __( 'PHP is configured to print errors into pages. Warnings and errors then appear to visitors, can break layouts and AJAX/JSON responses, and reveal file paths and code details.', 'helix' ) )
				->evidence(
					array(
						'display_errors' => $this->ini( 'display_errors' ),
						'environment'    => Environment::type(),
					)
				)
				->recommendation(
					array(
						'what'               => __( 'Errors are displayed in page output on a production site.', 'helix' ),
						'why'                => __( 'Error output discloses server paths and internals and corrupts JSON and REST responses.', 'helix' ),
						'impact'             => __( 'Every page and API response whenever a warning occurs.', 'helix' ),
						'how'                => __( 'Set display_errors=Off in php.ini (or the hosting panel) and keep log_errors=On. In wp-config.php set WP_DEBUG_DISPLAY to false.', 'helix' ),
						'current'            => 'On',
						'suggested'          => 'Off',
						'where'              => __( 'php.ini / hosting panel; WP_DEBUG_DISPLAY in wp-config.php.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => 'medium',
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'display_errors_production' ) ) );
		}
		if ( ! $log ) {
			$findings[] = $this->finding( $check, $this->env_severity( 'low' ), __( 'PHP error logging is off', 'helix' ) )
				->type( 'BUG' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description( __( 'log_errors is off, so PHP errors are not written to any log. Problems then leave no trace for diagnosis, and this plugin cannot report them.', 'helix' ) . $this->local_note() )
				->evidence( array( 'log_errors' => $this->ini( 'log_errors' ) ) )
				->recommendation(
					array(
						'what'               => __( 'PHP does not log errors.', 'helix' ),
						'why'                => __( 'Without a log, intermittent fatal errors and warnings cannot be investigated.', 'helix' ),
						'impact'             => __( 'Troubleshooting and error monitoring.', 'helix' ),
						'how'                => __( 'Set log_errors=On with an error_log path outside the web root, or enable WP_DEBUG_LOG with a private path.', 'helix' ),
						'current'            => 'Off',
						'suggested'          => 'On',
						'where'              => __( 'php.ini / hosting panel; WP_DEBUG_LOG in wp-config.php.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'low' ),
					)
				)
				->source( 'server', 'php', 'php.ini' )
				->fingerprint_parts( $this->fpp( array( 'server', 'log_errors_off' ) ) );
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: on/off, 2: on/off */
				__( 'display_errors %1$s, log_errors %2$s.', 'helix' ),
				$display ? 'On' : 'Off',
				$log ? 'On' : 'Off'
			)
		);
	}

	/**
	 * PHP default timezone.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_timezone( $check ) {
		$r       = $this->result( $check );
		$current = date_default_timezone_get();
		$ini_tz  = $this->ini( 'date.timezone' );
		$wp_tz   = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : (string) get_option( 'timezone_string' );
		$r->data(
			array(
				'php_default_timezone' => $current,
				'php_ini_timezone'     => $ini_tz,
				'wordpress_timezone'   => $wp_tz,
				'server_utc_time'      => gmdate( 'c' ),
			)
		);
		$findings = array();
		if ( 'UTC' !== $current ) {
			$findings[] = $this->finding(
				$check,
				'medium',
				/* translators: %s: timezone */
				sprintf( __( 'PHP default timezone was changed to %s after WordPress loaded', 'helix' ), $current )
			)
				->type( 'BUG' )
				->confidence( 'confirmed' )
				->description( __( 'WordPress sets the PHP default timezone to UTC while loading and relies on it for date calculations. A plugin or theme called date_default_timezone_set(), which shifts scheduled posts, cron events and date displays.', 'helix' ) )
				->evidence(
					array(
						'php_default_timezone' => $current,
						'wordpress_timezone'   => $wp_tz,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The PHP default timezone is not UTC during WordPress requests.', 'helix' ),
						'why'                => __( 'Core date functions assume UTC; a changed default produces wrong times.', 'helix' ),
						'impact'             => __( 'Scheduled posts, cron, WooCommerce orders and any date shown or stored.', 'helix' ),
						'how'                => __( 'Find the plugin or theme calling date_default_timezone_set() (deactivate on staging one by one) and ask its author to use wp_timezone() instead. Set the site timezone in Settings › General.', 'helix' ),
						'current'            => $current,
						'suggested'          => 'UTC',
						'where'              => __( 'Plugin or theme code; site timezone in Settings › General.', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => 'medium',
					)
				)
				->source( 'other' )
				->fingerprint_parts( $this->fpp( array( 'server', 'php_timezone_changed' ) ) );
		}
		$r = $this->attach( $r, $findings );
		if ( 'UTC' === $current ) {
			/* translators: %s: WordPress timezone */
			return $r->message( sprintf( __( 'PHP default timezone is UTC as WordPress expects (site timezone: %s).', 'helix' ), '' !== $wp_tz ? $wp_tz : 'UTC' ) );
		}
		/* translators: %s: timezone */
		return $r->message( sprintf( __( 'PHP default timezone is %s instead of UTC.', 'helix' ), $current ) );
	}

	/**
	 * Check the php.ini files.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_php_ini( $check ) {
		$r       = $this->result( $check );
		$loaded  = function_exists( 'php_ini_loaded_file' ) ? php_ini_loaded_file() : false;
		$scanned = function_exists( 'php_ini_scanned_files' ) ? php_ini_scanned_files() : false;
		$user    = $this->ini( 'user_ini.filename' );
		$local   = array();
		foreach ( array_unique( array_filter( array( $user, 'php.ini', '.user.ini' ) ) ) as $name ) {
			foreach ( array( ABSPATH, ABSPATH . 'wp-admin/' ) as $dir ) {
				if ( @is_file( $dir . $name ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$local[] = Environment::relative_path( $dir . $name );
				}
			}
		}
		$scanned_list = array();
		if ( is_string( $scanned ) && '' !== trim( $scanned ) ) {
			foreach ( explode( ',', $scanned ) as $f ) {
				$f = trim( $f );
				if ( '' !== $f ) {
					$scanned_list[] = basename( $f );
				}
			}
		}
		$open_basedir = $this->ini( 'open_basedir' );
		$r->data(
			array(
				'loaded_file'       => $loaded ? $this->display_path( $loaded ) : __( 'None (PHP defaults)', 'helix' ),
				'scanned_files'     => $scanned_list,
				'user_ini_filename' => $user,
				'user_ini_ttl'      => (int) $this->ini( 'user_ini.cache_ttl' ),
				'files_in_wp_root'  => $local,
				'open_basedir'      => '' !== $open_basedir,
				'allow_url_fopen'   => $this->ini_bool( 'allow_url_fopen' ),
			)
		);
		$r->limitation( __( 'Full php.ini paths are shown only as names relative to the WordPress root; files outside it are marked [outside-root].', 'helix' ) );
		if ( ! $loaded ) {
			return $r->status( 'info' )->message( __( 'No php.ini file is loaded; PHP runs on built-in defaults.', 'helix' ) );
		}
		return $r->status( 'info' )->message(
			sprintf(
				/* translators: 1: file name, 2: number of scanned files */
				__( 'Loaded %1$s plus %2$d additional .ini files.', 'helix' ),
				basename( (string) $loaded ),
				count( $scanned_list )
			)
		);
	}

	/**
	 * Web server, OS, architecture.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	protected function check_server_software( $check, ScanContext $ctx ) {
		$r      = $this->result( $check );
		$raw    = Environment::server_software();
		$source = 'server';
		if ( '' === $raw ) {
			// Cron / CLI: ask the web server itself with a tiny static file (fast, no PHP).
			$resp = $ctx->http()->loopback_request(
				includes_url( 'images/blank.gif' ),
				array(
					'method'  => 'HEAD',
					'timeout' => 3,
				)
			);
			if ( ! empty( $resp['headers']['server'] ) ) {
				$raw    = substr( sanitize_text_field( is_array( $resp['headers']['server'] ) ? implode( ' ', $resp['headers']['server'] ) : (string) $resp['headers']['server'] ), 0, 120 );
				$source = 'loopback_header';
			}
		}
		$family  = 'other';
		$version = '';
		$lower   = strtolower( $raw );
		$map     = array(
			'litespeed'     => 'LiteSpeed',
			'openresty'     => 'OpenResty',
			'nginx'         => 'Nginx',
			'apache'        => 'Apache',
			'microsoft-iis' => 'IIS',
			'caddy'         => 'Caddy',
			'cloudflare'    => 'Cloudflare (proxy)',
		);
		foreach ( $map as $needle => $label ) {
			if ( false !== strpos( $lower, $needle ) ) {
				$family = $label;
				if ( preg_match( '#' . preg_quote( $needle, '#' ) . '/([0-9][0-9.]*)#i', $raw, $m ) ) {
					$version = $m[1];
				}
				break;
			}
		}
		$os_details = '';
		if ( $this->fn_ok( 'php_uname' ) ) {
			$os_details = php_uname( 's' ) . ' ' . php_uname( 'r' ) . ' ' . php_uname( 'm' );
		}
		$bits = PHP_INT_SIZE * 8;
		$r->data(
			array(
				'server_software'  => '' !== $raw ? $raw : __( 'Unknown', 'helix' ),
				'detected_from'    => $source,
				'family'           => $family,
				'version'          => $version,
				'os_family'        => PHP_OS_FAMILY,
				'os'               => trim( $os_details ),
				'architecture'     => $bits . '-bit',
				'php_sapi'         => PHP_SAPI,
				'thread_safe'      => defined( 'ZEND_THREAD_SAFE' ) ? (bool) ZEND_THREAD_SAFE : null,
				'server_api_label' => $this->sapi_label( PHP_SAPI ),
			)
		);

		$findings = array();
		if ( 4 === PHP_INT_SIZE ) {
			$findings[] = $this->finding( $check, $this->env_severity( 'low' ), __( 'PHP is a 32-bit build', 'helix' ) )
				->type( 'CMP' )
				->confidence( $this->env_confidence( 'confirmed' ) )
				->description( __( '32-bit PHP cannot handle dates after January 2038 or files larger than 2 GB, and some plugins require 64-bit integers.', 'helix' ) . $this->local_note() )
				->evidence( array( 'php_int_size' => PHP_INT_SIZE ) )
				->recommendation(
					array(
						'what'               => __( 'PHP integers are 32-bit.', 'helix' ),
						'why'                => __( 'Timestamps after 2038 and large file sizes overflow.', 'helix' ),
						'impact'             => __( 'Scheduling far in the future, large backups and uploads.', 'helix' ),
						'how'                => __( 'Move to a 64-bit PHP build (most hosts provide one).', 'helix' ),
						'current'            => '32-bit',
						'suggested'          => '64-bit',
						'where'              => __( 'Server PHP installation (hosting provider).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'low' ),
					)
				)
				->source( 'server', 'php' )
				->fingerprint_parts( $this->fpp( array( 'server', 'php_32bit' ) ) );
		}
		if ( 'Apache' === $family && '' !== $version && version_compare( $version, '2.4', '<' ) ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'medium' ),
				/* translators: %s: version */
				sprintf( __( 'Apache %s is end of life', 'helix' ), $version )
			)
				->type( 'SEC' )
				->confidence( $this->env_confidence( 'likely' ) )
				->description( __( 'Apache 2.2 and older stopped receiving security updates in 2018. Some distributions backport fixes, so confirm with the host.', 'helix' ) . $this->local_note() )
				->evidence( array( 'server_software' => $raw ) )
				->recommendation(
					array(
						'what'               => __( 'The web server version reported is unsupported upstream.', 'helix' ),
						'why'                => __( 'Unpatched web servers are a common attack target.', 'helix' ),
						'impact'             => __( 'The whole server.', 'helix' ),
						'how'                => __( 'Ask the host to upgrade to Apache 2.4 or move to a maintained server.', 'helix' ),
						'current'            => 'Apache ' . $version,
						'suggested'          => 'Apache 2.4.x',
						'where'              => __( 'Hosting provider / server administration.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'medium' ),
					)
				)
				->source( 'server', 'apache' )
				->fingerprint_parts( $this->fpp( array( 'server', 'apache_eol' ) ) );
		}
		if ( '' === $raw ) {
			$r->limitation( __( 'The web server did not identify itself (SERVER_SOFTWARE is empty and no Server header was returned).', 'helix' ) );
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: server, 2: OS family, 3: architecture, 4: SAPI */
				__( '%1$s on %2$s, %3$s PHP (%4$s).', 'helix' ),
				'other' === $family ? ( '' !== $raw ? $raw : __( 'Unknown server', 'helix' ) ) : trim( $family . ' ' . $version ),
				PHP_OS_FAMILY,
				$bits . '-bit',
				$this->sapi_label( PHP_SAPI )
			)
		);
	}

	/**
	 * Readable SAPI label.
	 *
	 * @param string $sapi SAPI.
	 * @return string
	 */
	protected function sapi_label( $sapi ) {
		$labels = array(
			'apache2handler' => 'Apache module (mod_php)',
			'fpm-fcgi'       => 'PHP-FPM',
			'cgi-fcgi'       => 'FastCGI',
			'litespeed'      => 'LiteSpeed SAPI',
			'cli'            => 'CLI',
			'cli-server'     => 'PHP built-in server',
			'isapi'          => 'ISAPI',
			'frankenphp'     => 'FrankenPHP',
		);
		return isset( $labels[ $sapi ] ) ? $labels[ $sapi ] : $sapi;
	}

	/**
	 * Database server version, lifecycle and connection details.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_database_server( $check ) {
		global $wpdb;
		$r = $this->result( $check );
		if ( method_exists( $wpdb, 'db_server_info' ) ) {
			$raw = (string) $wpdb->db_server_info();
		} else {
			$raw = (string) $wpdb->get_var( 'SELECT VERSION()' );
		}
		if ( '' === $raw ) {
			return $r->status( 'error' )->message( __( 'The database server version could not be read.', 'helix' ) )
				->limitation( __( 'The database did not report its version.', 'helix' ) );
		}
		$parsed = Lifecycle::parse_db_version( $raw );
		$life   = Lifecycle::db_status( $parsed['product'], $parsed['branch'], time() );
		$client = '';
		if ( ! empty( $wpdb->dbh ) && $wpdb->dbh instanceof \mysqli ) {
			$client = (string) mysqli_get_client_info(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_get_client_info -- read-only client library version.
		}
		$host      = defined( 'DB_HOST' ) ? (string) DB_HOST : '';
		$host_only = strtolower( (string) preg_replace( '/:.*$/', '', $host ) );
		$location  = ( '' === $host_only || in_array( $host_only, array( 'localhost', '127.0.0.1', '::1', '[::1]' ), true ) ) ? 'local' : 'remote';
		$r->data(
			array(
				'server'        => $parsed['label'],
				'product'       => 'mariadb' === $parsed['product'] ? 'MariaDB' : 'MySQL',
				'version'       => $parsed['version'],
				'branch'        => $parsed['branch'],
				'lifecycle'     => $life['phase'],
				'eol'           => $life['eol'],
				'days_to_eol'   => $life['days_to_eol'],
				'support_table' => Lifecycle::TABLE_DATE,
				'client'        => $client,
				'connection'    => $location,
				'charset'       => (string) $wpdb->charset,
				'collate'       => (string) $wpdb->collate,
				'utf8mb4'       => method_exists( $wpdb, 'has_cap' ) ? (bool) $wpdb->has_cap( 'utf8mb4' ) : null,
			)
		);
		$r->limitation( __( 'The database host name is not shown; only whether it is local or remote.', 'helix' ) );

		$findings = array();
		if ( 'eol' === $life['phase'] ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'medium' ),
				/* translators: 1: product and branch, 2: date */
				sprintf( __( '%1$s is end of life (since %2$s)', 'helix' ), $parsed['label'], '' !== $life['eol'] ? $life['eol'] : '?' )
			)
				->type( 'DB' )
				->confidence( $this->env_confidence( 'likely' ) )
				->description(
					sprintf(
						/* translators: %s: product */
						__( 'This %s release series no longer receives upstream security or bug fixes. Some Linux distributions and managed hosts backport fixes, so confirm with the host.', 'helix' ),
						'mariadb' === $parsed['product'] ? 'MariaDB' : 'MySQL'
					) . $this->local_note()
				)
				->evidence(
					array(
						'server'     => $parsed['label'],
						'eol_date'   => $life['eol'],
						'table_date' => Lifecycle::TABLE_DATE,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The database server version is past its end-of-life date.', 'helix' ),
						'why'                => __( 'Unsupported database servers miss security and stability fixes.', 'helix' ),
						'impact'             => __( 'All site data and every request that reads it.', 'helix' ),
						'how'                => __( 'Ask the host to upgrade the database server (take a full backup first).', 'helix' ),
						'current'            => $parsed['label'],
						'suggested'          => 'mariadb' === $parsed['product'] ? 'MariaDB 10.11 / 11.4 LTS' : 'MySQL 8.4 LTS',
						'where'              => __( 'Hosting provider / database server.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'medium' ),
					)
				)
				->source( 'database', $parsed['product'] )
				->fingerprint_parts( $this->fpp( array( 'server', 'db_eol', $parsed['product'], $parsed['branch'] ) ) );
		} elseif ( 'supported' === $life['phase'] && null !== $life['days_to_eol'] && $life['days_to_eol'] <= 180 ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'low' ),
				/* translators: 1: product, 2: date */
				sprintf( __( '%1$s reaches end of life on %2$s', 'helix' ), $parsed['label'], $life['eol'] )
			)
				->type( 'DB' )
				->confidence( $this->env_confidence( 'likely' ) )
				->description( __( 'Plan a database server upgrade before upstream support ends.', 'helix' ) . $this->local_note() )
				->evidence(
					array(
						'server'    => $parsed['label'],
						'eol_date'  => $life['eol'],
						'days_left' => $life['days_to_eol'],
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The database server series is close to its end-of-life date.', 'helix' ),
						'why'                => __( 'After that date fixes stop.', 'helix' ),
						'impact'             => __( 'All site data.', 'helix' ),
						'how'                => __( 'Ask the host about the upgrade plan for the database server.', 'helix' ),
						'current'            => $parsed['label'],
						'suggested'          => 'mariadb' === $parsed['product'] ? 'MariaDB 10.11 / 11.4 LTS' : 'MySQL 8.4 LTS',
						'where'              => __( 'Hosting provider / database server.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'low' ),
					)
				)
				->source( 'database', $parsed['product'] )
				->fingerprint_parts( $this->fpp( array( 'server', 'db_eol_soon', $parsed['product'], $parsed['branch'] ) ) );
		}
		if ( 'unknown' === $life['phase'] || 'unknown_newer' === $life['phase'] ) {
			$r->limitation(
				sprintf(
					/* translators: %s: date */
					__( 'This database release series is not in the lifecycle table shipped with the plugin (dated %s), so its support status is not evaluated.', 'helix' ),
					Lifecycle::TABLE_DATE
				)
			);
		}
		$r = $this->attach( $r, $findings );
		if ( 'pass' === $r->get_status() && 'supported' !== $life['phase'] ) {
			$r->status( 'info' );
		}
		return $r->message(
			sprintf(
				/* translators: 1: server, 2: charset, 3: local/remote */
				__( '%1$s, charset %2$s, %3$s connection.', 'helix' ),
				$parsed['label'],
				(string) $wpdb->charset,
				'local' === $location ? __( 'local', 'helix' ) : __( 'remote', 'helix' )
			)
		);
	}

	/**
	 * OpenSSL / cURL / HTTPS transports.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_crypto( $check ) {
		$r             = $this->result( $check );
		$openssl       = defined( 'OPENSSL_VERSION_TEXT' ) ? OPENSSL_VERSION_TEXT : '';
		$curl          = function_exists( 'curl_version' ) ? curl_version() : array();
		$wrappers      = function_exists( 'stream_get_wrappers' ) ? stream_get_wrappers() : array();
		$https_streams = in_array( 'https', $wrappers, true );
		$curl_https    = ! empty( $curl['protocols'] ) && in_array( 'https', (array) $curl['protocols'], true );
		$curl_ok       = $curl_https && $this->fn_ok( 'curl_exec' );
		$ossl_version  = '';
		if ( preg_match( '/OpenSSL\s+(\d+\.\d+\.\d+)/i', $openssl, $m ) ) {
			$ossl_version = $m[1];
		}
		$r->data(
			array(
				'openssl'      => $openssl,
				'curl_version' => isset( $curl['version'] ) ? $curl['version'] : '',
				'curl_ssl'     => isset( $curl['ssl_version'] ) ? $curl['ssl_version'] : '',
				'curl_https'   => $curl_https,
				'stream_https' => $https_streams,
				'ca_bundle'    => file_exists( ABSPATH . WPINC . '/certificates/ca-bundle.crt' ),
			)
		);

		$findings = array();
		if ( ! $curl_ok && ! $https_streams ) {
			$findings[] = $this->finding( $check, 'high', __( 'PHP cannot make HTTPS requests', 'helix' ) )
				->type( 'BUG' )
				->confidence( 'confirmed' )
				->description( __( 'Neither cURL with HTTPS nor the https stream wrapper (OpenSSL) is available, so WordPress cannot reach WordPress.org for updates, or any HTTPS API.', 'helix' ) )
				->evidence(
					array(
						'curl_https'   => $curl_https ? 'yes' : 'no',
						'stream_https' => 'no',
					)
				)
				->recommendation(
					array(
						'what'               => __( 'No HTTPS transport is available to PHP.', 'helix' ),
						'why'                => __( 'Updates, licence checks, payment gateways and most APIs use HTTPS.', 'helix' ),
						'impact'             => __( 'Core, plugin and theme updates; external integrations.', 'helix' ),
						'how'                => __( 'Enable the openssl and curl extensions.', 'helix' ),
						'current'            => __( 'No HTTPS transport', 'helix' ),
						'suggested'          => 'curl + openssl',
						'where'              => __( 'Hosting panel (PHP extensions).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => 'high',
					)
				)
				->source( 'server', 'php' )
				->fingerprint_parts( $this->fpp( array( 'server', 'no_https_transport' ) ) );
		}
		if ( '' !== $ossl_version && version_compare( $ossl_version, '1.1.1', '<' ) ) {
			$findings[] = $this->finding(
				$check,
				$this->env_severity( 'medium' ),
				/* translators: %s: version */
				sprintf( __( 'OpenSSL %s is outdated', 'helix' ), $ossl_version )
			)
				->type( 'SEC' )
				->confidence( $this->env_confidence( 'likely' ) )
				->description( __( 'OpenSSL versions before 1.1.1 do not support TLS 1.3 and are no longer maintained upstream; connections to some APIs can fail as they drop old protocols.', 'helix' ) . $this->local_note() )
				->evidence( array( 'openssl' => $openssl ) )
				->recommendation(
					array(
						'what'               => __( 'The TLS library linked into PHP is old.', 'helix' ),
						'why'                => __( 'Old TLS libraries miss security fixes and modern ciphers.', 'helix' ),
						'impact'             => __( 'Outgoing HTTPS requests (updates, payment and email APIs).', 'helix' ),
						'how'                => __( 'Ask the host for a PHP build linked against a current OpenSSL (3.x).', 'helix' ),
						'current'            => $ossl_version,
						'suggested'          => 'OpenSSL 3.x',
						'where'              => __( 'Server PHP installation (hosting provider).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $this->env_severity( 'medium' ),
					)
				)
				->source( 'server', 'openssl' )
				->fingerprint_parts( $this->fpp( array( 'server', 'openssl_outdated' ) ) );
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: OpenSSL, 2: cURL */
				__( '%1$s; cURL %2$s.', 'helix' ),
				'' !== $openssl ? $openssl : __( 'OpenSSL not available', 'helix' ),
				isset( $curl['version'] ) ? $curl['version'] . ( ! empty( $curl['ssl_version'] ) ? ' (' . $curl['ssl_version'] . ')' : '' ) : __( 'not available', 'helix' )
			)
		);
	}

	/**
	 * Free disk space.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_disk_space( $check ) {
		$r = $this->result( $check );
		if ( ! $this->fn_ok( 'disk_free_space' ) ) {
			return $r->status( 'skip' )->message( __( 'Disk space is not exposed to PHP on this server.', 'helix' ) )
				->limitation( __( 'disk_free_space() is disabled, so free space cannot be measured.', 'helix' ) );
		}
		$free  = @disk_free_space( ABSPATH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$total = $this->fn_ok( 'disk_total_space' ) ? @disk_total_space( ABSPATH ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $free || $free <= 0 ) {
			return $r->status( 'skip' )->message( __( 'The server did not report free disk space.', 'helix' ) )
				->limitation( __( 'Free disk space is not available on this host (common with network storage and some shared hosting).', 'helix' ) );
		}
		$free      = (float) $free;
		$total     = false === $total ? 0.0 : (float) $total;
		$pct       = $total > 0 ? round( $free / $total * 100, 1 ) : null;
		$threshold = max( 0, (int) Settings::get( 'disk_threshold_mb' ) ) * MB_IN_BYTES;
		$r->data(
			array(
				'free'         => Environment::format_bytes( (int) $free ),
				'free_bytes'   => $free,
				'total'        => $total > 0 ? Environment::format_bytes( (int) $total ) : '',
				'total_bytes'  => $total,
				'free_percent' => $pct,
				'threshold'    => Environment::format_bytes( (int) $threshold ),
			)
		);
		$r->limitation( __( 'Measured for the partition that holds WordPress. Hosting quotas may be lower than the physical free space.', 'helix' ) );

		$severity = '';
		if ( $free < 256 * MB_IN_BYTES || ( null !== $pct && $pct < 2 ) ) {
			$severity = 'high';
		} elseif ( $threshold > 0 && $free < $threshold ) {
			$severity = 'medium';
		} elseif ( null !== $pct && $pct < 5 ) {
			$severity = 'low';
		}
		$findings = array();
		if ( '' !== $severity ) {
			$findings[] = $this->finding(
				$check,
				$severity,
				__( 'Low free disk space', 'helix' )
			)
				->type( 'BUG' )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: free, 2: percent */
						__( 'Only %1$s (%2$s%%) is free on the disk that holds WordPress. When it fills up, uploads, updates, caches and database writes fail, and the database can be corrupted.', 'helix' ),
						Environment::format_bytes( (int) $free ),
						null === $pct ? '?' : $pct
					)
				)
				->evidence(
					array(
						'free'         => Environment::format_bytes( (int) $free ),
						'free_percent' => $pct,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The disk is nearly full.', 'helix' ),
						'why'                => __( 'A full disk stops the database and file writes.', 'helix' ),
						'impact'             => __( 'The whole site, including the database.', 'helix' ),
						'how'                => __( 'Remove old backups, logs and unused files from the account, or increase the storage plan. Check large folders in wp-content first.', 'helix' ),
						'current'            => Environment::format_bytes( (int) $free ) . ' ' . __( 'free', 'helix' ),
						/* translators: %s: threshold */
						'suggested'          => sprintf( __( 'More than %s free', 'helix' ), Environment::format_bytes( (int) max( $threshold, GB_IN_BYTES ) ) ),
						'where'              => __( 'Hosting file manager / storage plan.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $severity,
					)
				)
				->source( 'server', 'disk' )
				->fingerprint_parts( $this->fpp( array( 'server', 'disk_space_low' ) ) );
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: free, 2: total */
				__( '%1$s free of %2$s.', 'helix' ),
				Environment::format_bytes( (int) $free ),
				$total > 0 ? Environment::format_bytes( (int) $total ) : '?'
			)
		);
	}

	/**
	 * Temporary directory.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_temp_dir( $check ) {
		$r          = $this->result( $check );
		$wp_temp    = get_temp_dir();
		$wp_ok      = @is_dir( $wp_temp ) && wp_is_writable( $wp_temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$upload_tmp = $this->ini( 'upload_tmp_dir' );
		$sys_tmp    = function_exists( 'sys_get_temp_dir' ) ? sys_get_temp_dir() : '';
		$up_exists  = '' === $upload_tmp ? null : @is_dir( $upload_tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$up_ok      = '' === $upload_tmp ? null : ( $up_exists && wp_is_writable( $upload_tmp ) );
		$r->data(
			array(
				'wp_temp_dir'          => $this->display_path( $wp_temp ),
				'wp_temp_dir_constant' => defined( 'WP_TEMP_DIR' ),
				'wp_temp_writable'     => $wp_ok,
				'upload_tmp_dir'       => '' === $upload_tmp ? __( 'System default', 'helix' ) : $this->display_path( $upload_tmp ),
				'upload_tmp_writable'  => $up_ok,
				'sys_temp_dir'         => $this->display_path( $sys_tmp ),
				'open_basedir'         => '' !== $this->ini( 'open_basedir' ),
			)
		);
		$r->limitation( __( 'Checked with is_writable(); no test file is created.', 'helix' ) );

		$findings = array();
		if ( ! $wp_ok ) {
			$findings[] = $this->finding( $check, 'high', __( 'WordPress temporary directory is not writable', 'helix' ) )
				->type( 'BUG' )
				->confidence( 'likely' )
				->description( __( 'WordPress downloads update packages and processes uploads in its temporary directory. If it is not writable, plugin, theme and core updates fail with "Could not create temporary file".', 'helix' ) )
				->evidence(
					array(
						'temp_dir'     => $this->display_path( $wp_temp ),
						'open_basedir' => '' !== $this->ini( 'open_basedir' ) ? 'set' : 'not set',
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The temporary directory WordPress uses cannot be written.', 'helix' ),
						'why'                => __( 'Updates and some uploads need temporary files.', 'helix' ),
						'impact'             => __( 'Core, plugin and theme updates; media and import uploads.', 'helix' ),
						'how'                => __( 'Ask the host to fix the temp directory permissions, or define WP_TEMP_DIR in wp-config.php to a writable folder outside the web root.', 'helix' ),
						'current'            => __( 'Not writable', 'helix' ),
						'suggested'          => __( 'Writable', 'helix' ),
						'where'              => __( 'Server temp directory permissions or WP_TEMP_DIR in wp-config.php.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => 'high',
					)
				)
				->source( 'server', 'temp' )
				->fingerprint_parts( $this->fpp( array( 'server', 'temp_dir_unwritable' ) ) );
		}
		if ( false === $up_ok ) {
			$findings[] = $this->finding( $check, 'high', __( 'PHP upload_tmp_dir is missing or not writable', 'helix' ) )
				->type( 'BUG' )
				->confidence( 'likely' )
				->description( __( 'PHP stores incoming uploads in upload_tmp_dir before WordPress moves them. If that folder does not exist or is not writable, every upload fails with "Missing a temporary folder".', 'helix' ) )
				->evidence(
					array(
						'upload_tmp_dir' => $this->display_path( $upload_tmp ),
						'exists'         => $up_exists ? 'yes' : 'no',
					)
				)
				->recommendation(
					array(
						'what'               => __( 'The PHP upload temporary folder is unusable.', 'helix' ),
						'why'                => __( 'PHP cannot receive uploaded files.', 'helix' ),
						'impact'             => __( 'All uploads.', 'helix' ),
						'how'                => __( 'Create the folder with write permission for PHP, or point upload_tmp_dir to an existing writable folder.', 'helix' ),
						'current'            => $up_exists ? __( 'Not writable', 'helix' ) : __( 'Does not exist', 'helix' ),
						'suggested'          => __( 'Existing, writable folder', 'helix' ),
						'where'              => __( 'php.ini (upload_tmp_dir) or the hosting panel.', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => 'high',
					)
				)
				->source( 'server', 'temp' )
				->fingerprint_parts( $this->fpp( array( 'server', 'upload_tmp_dir_unusable' ) ) );
		}
		$r = $this->attach( $r, $findings );
		if ( empty( $findings ) ) {
			return $r->message( __( 'Temporary directories are writable.', 'helix' ) );
		}
		return $r->message( __( 'A temporary directory is not writable.', 'helix' ) );
	}

	/**
	 * Directories WordPress writes to.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_writable_dirs( $check ) {
		$r         = $this->result( $check );
		$uploads   = wp_get_upload_dir();
		$dirs      = array(
			'wp-content' => array( WP_CONTENT_DIR, 'medium', __( 'caches, logs, upgrade files and drop-ins', 'helix' ) ),
			'uploads'    => array( isset( $uploads['basedir'] ) ? $uploads['basedir'] : '', 'high', __( 'media uploads and generated image sizes', 'helix' ) ),
			'plugins'    => array( WP_PLUGIN_DIR, 'low', __( 'installing and updating plugins from the dashboard', 'helix' ) ),
			'themes'     => array( get_theme_root(), 'low', __( 'installing and updating themes from the dashboard', 'helix' ) ),
			'upgrade'    => array( WP_CONTENT_DIR . '/upgrade', 'low', __( 'unpacking updates', 'helix' ) ),
			'languages'  => array( WP_LANG_DIR, 'info', __( 'installing translation updates', 'helix' ) ),
		);
		$file_mods = defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS;
		$fs_method = function_exists( 'get_filesystem_method' ) ? get_filesystem_method() : '';
		$rows      = array();
		$findings  = array();
		foreach ( $dirs as $key => $info ) {
			list( $path, $severity, $purpose ) = $info;
			$exists                            = '' !== $path && @is_dir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$writable                          = null;
			if ( $exists ) {
				$writable = wp_is_writable( $path );
			} elseif ( '' !== $path ) {
				// Not created yet: WordPress creates it on demand inside its parent.
				$parent   = dirname( $path );
				$writable = @is_dir( $parent ) && wp_is_writable( $parent ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			$rows[] = array(
				'dir'      => $key,
				'path'     => $this->display_path( $path ),
				'exists'   => $exists,
				'writable' => $writable,
			);
			if ( false !== $writable ) {
				continue;
			}
			$dash_only = in_array( $key, array( 'plugins', 'themes', 'upgrade', 'languages' ), true );
			if ( $dash_only && ( $file_mods || 'direct' !== $fs_method ) ) {
				// Intentionally locked down or using FTP/SSH credentials: not a problem.
				continue;
			}
			$findings[] = $this->finding(
				$check,
				$severity,
				/* translators: %s: directory */
				sprintf( __( 'The %s directory is not writable by PHP', 'helix' ), $key )
			)
				->type( 'BUG' )
				->confidence( 'likely' )
				->description(
					sprintf(
						/* translators: 1: directory, 2: purpose */
						__( 'PHP cannot write to %1$s, which WordPress uses for %2$s.', 'helix' ),
						$this->display_path( $path ),
						$purpose
					)
				)
				->evidence(
					array(
						'path'      => $this->display_path( $path ),
						'exists'    => $exists ? 'yes' : 'no',
						'fs_method' => $fs_method,
					)
				)
				->recommendation(
					array(
						'what'               => __( 'A folder WordPress writes to has no write permission for PHP.', 'helix' ),
						'why'                => __( 'Writes fail with permission errors.', 'helix' ),
						'impact'             => $purpose,
						'how'                => __( 'Give the PHP user write permission on the folder (typically 755 for folders owned by the PHP user). Avoid 777.', 'helix' ),
						'current'            => __( 'Not writable', 'helix' ),
						'suggested'          => __( 'Writable by the PHP user', 'helix' ),
						'where'              => __( 'Hosting file manager, SFTP or SSH (file ownership and permissions).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => $severity,
					)
				)
				->source( 'config', $key, $path )
				->fingerprint_parts( $this->fpp( array( 'server', 'dir_not_writable', $key ) ) );
		}
		$r->data(
			array(
				'directories'        => $rows,
				'filesystem_method'  => $fs_method,
				'disallow_file_mods' => $file_mods,
			)
		);
		$r->limitation( __( 'Writable here means PHP may write; whether a folder is too open is reported by the Files & permissions module.', 'helix' ) );
		$r = $this->attach( $r, $findings );
		if ( empty( $findings ) ) {
			/* translators: %s: filesystem method */
			return $r->message( sprintf( __( 'WordPress can write where it needs to (filesystem method: %s).', 'helix' ), '' !== $fs_method ? $fs_method : '?' ) );
		}
		/* translators: %d: count */
		return $r->message( sprintf( _n( '%d directory is not writable.', '%d directories are not writable.', count( $findings ), 'helix' ), count( $findings ) ) );
	}

	/**
	 * SSL certificate of the site (https, non-local only).
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	protected function check_ssl( $check ) {
		$r      = $this->result( $check );
		$url    = home_url( '/' );
		$parts  = wp_parse_url( $url );
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 443;
		if ( 'https' !== $scheme && 0 === strpos( strtolower( site_url() ), 'https://' ) ) {
			$scheme = 'https';
			$host   = strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) );
			$sport  = wp_parse_url( site_url(), PHP_URL_PORT );
			$port   = $sport ? (int) $sport : 443;
		}
		if ( 'https' !== $scheme ) {
			return $r->status( 'na' )->message( __( 'The site does not use HTTPS, so there is no certificate to check.', 'helix' ) )
				->limitation( __( 'HTTPS itself is evaluated by the WordPress core and Security modules.', 'helix' ) );
		}
		if ( $this->is_local() || Environment::is_local_host( $host ) ) {
			return $r->status( 'skip' )->message( __( 'Certificate check skipped on a local installation.', 'helix' ) )
				->limitation( __( 'Local development certificates are usually self-signed, so their expiry and trust are not meaningful.', 'helix' ) );
		}
		if ( ! extension_loaded( 'openssl' ) || ! function_exists( 'openssl_x509_parse' ) || ! $this->fn_ok( 'stream_socket_client' ) ) {
			return $r->status( 'skip' )->message( __( 'The certificate cannot be read on this server.', 'helix' ) )
				->limitation( __( 'OpenSSL or stream_socket_client() is not available to PHP.', 'helix' ) );
		}

		$context = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					'verify_peer'       => false,
					'verify_peer_name'  => false,
					'SNI_enabled'       => true,
					'peer_name'         => $host,
				),
			)
		);
		$errno   = 0;
		$errstr  = '';
		$t0      = microtime( true );
		$client  = @stream_socket_client( 'ssl://' . $host . ':' . $port, $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$ms      = round( ( microtime( true ) - $t0 ) * 1000 );
		if ( ! $client ) {
			return $r->status( 'skip' )
				/* translators: %s: error */
				->message( sprintf( __( 'Could not connect to the site over TLS: %s', 'helix' ), '' !== $errstr ? sanitize_text_field( $errstr ) : __( 'connection failed', 'helix' ) ) )
				->data(
					array(
						'host'       => $host,
						'port'       => $port,
						'connect_ms' => $ms,
					)
				)
				->limitation( __( 'The server could not open a TLS connection to its own host name (firewall, NAT or a proxy such as a CDN). Check the certificate from outside, for example with an SSL test service.', 'helix' ) );
		}
		$params = stream_context_get_params( $client );
		fclose( $client ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$cert = isset( $params['options']['ssl']['peer_certificate'] ) ? $params['options']['ssl']['peer_certificate'] : null;
		$info = $cert ? openssl_x509_parse( $cert ) : false;
		if ( ! is_array( $info ) ) {
			return $r->status( 'skip' )->message( __( 'The certificate could not be parsed.', 'helix' ) )
				->limitation( __( 'The TLS connection worked but the peer certificate was not readable.', 'helix' ) );
		}

		$valid_to   = isset( $info['validTo_time_t'] ) ? (int) $info['validTo_time_t'] : 0;
		$valid_from = isset( $info['validFrom_time_t'] ) ? (int) $info['validFrom_time_t'] : 0;
		$days_left  = $valid_to > 0 ? (int) floor( ( $valid_to - time() ) / DAY_IN_SECONDS ) : null;
		$subject_cn = isset( $info['subject']['CN'] ) ? (string) ( is_array( $info['subject']['CN'] ) ? reset( $info['subject']['CN'] ) : $info['subject']['CN'] ) : '';
		$issuer     = '';
		if ( isset( $info['issuer']['O'] ) ) {
			$issuer = is_array( $info['issuer']['O'] ) ? (string) reset( $info['issuer']['O'] ) : (string) $info['issuer']['O'];
		} elseif ( isset( $info['issuer']['CN'] ) ) {
			$issuer = is_array( $info['issuer']['CN'] ) ? (string) reset( $info['issuer']['CN'] ) : (string) $info['issuer']['CN'];
		}
		$names = array();
		if ( ! empty( $info['extensions']['subjectAltName'] ) ) {
			foreach ( explode( ',', (string) $info['extensions']['subjectAltName'] ) as $san ) {
				$san = trim( $san );
				if ( 0 === stripos( $san, 'DNS:' ) ) {
					$names[] = strtolower( trim( substr( $san, 4 ) ) );
				}
			}
		}
		if ( empty( $names ) && '' !== $subject_cn ) {
			$names[] = strtolower( $subject_cn );
		}
		$matches     = $this->cert_matches_host( $host, $names );
		$self_signed = isset( $info['issuer'], $info['subject'] ) && $info['issuer'] == $info['subject']; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual

		// Chain trust against the CA bundle WordPress ships (only if the first connection was quick).
		$trusted = null;
		$bundle  = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		if ( $ms < 2000 && file_exists( $bundle ) ) {
			$verify  = stream_context_create(
				array(
					'ssl' => array(
						'verify_peer'      => true,
						'verify_peer_name' => true,
						'cafile'           => $bundle,
						'SNI_enabled'      => true,
						'peer_name'        => $host,
					),
				)
			);
			$c2      = @stream_socket_client( 'ssl://' . $host . ':' . $port, $errno, $errstr, 3, STREAM_CLIENT_CONNECT, $verify ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$trusted = (bool) $c2;
			if ( $c2 ) {
				fclose( $c2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}

		$r->data(
			array(
				'host'        => $host,
				'port'        => $port,
				'subject'     => $subject_cn,
				'names'       => array_slice( $names, 0, 50 ),
				'issuer'      => $issuer,
				'valid_from'  => $valid_from ? gmdate( 'c', $valid_from ) : '',
				'valid_to'    => $valid_to ? gmdate( 'c', $valid_to ) : '',
				'days_left'   => $days_left,
				'matches'     => $matches,
				'self_signed' => $self_signed,
				'trusted'     => $trusted,
				'connect_ms'  => $ms,
			)
		);
		if ( null === $trusted ) {
			$r->limitation( __( 'The certificate chain was not verified (slow connection or CA bundle missing).', 'helix' ) );
		}

		$findings = array();
		$rec_base = array(
			'where'              => __( 'Hosting control panel (SSL/TLS) or the CDN / certificate provider.', 'helix' ),
			'hosting_access'     => true,
			'developer_required' => false,
		);
		if ( null !== $days_left && $days_left < 0 ) {
			$findings[] = $this->finding( $check, 'critical', __( 'SSL certificate has expired', 'helix' ) )
				->type( 'SEC' )
				->confidence( 'confirmed' )
				/* translators: %s: date */
				->description( sprintf( __( 'The certificate served for this site expired on %s. Browsers show a full-page security warning and most visitors cannot reach the site.', 'helix' ), gmdate( 'Y-m-d', $valid_to ) ) )
				->evidence(
					array(
						'host'     => $host,
						'valid_to' => gmdate( 'c', $valid_to ),
						'issuer'   => $issuer,
					)
				)
				->recommendation(
					array_merge(
						$rec_base,
						array(
							'what'      => __( 'The site certificate is expired.', 'helix' ),
							'why'       => __( 'Browsers block access to sites with expired certificates.', 'helix' ),
							'impact'    => __( 'All visitors, search engines, payment gateways and API clients.', 'helix' ),
							'how'       => __( 'Renew or reissue the certificate now and check why automatic renewal failed.', 'helix' ),
							'current'   => gmdate( 'Y-m-d', $valid_to ),
							'suggested' => __( 'A valid certificate with automatic renewal', 'helix' ),
							'priority'  => 'critical',
						)
					)
				)
				->source( 'server', 'ssl' )
				->fingerprint_parts( $this->fpp( array( 'server', 'ssl_expired', $host ) ) );
		} elseif ( null !== $days_left && $days_left <= 30 ) {
			$sev        = $days_left <= 7 ? 'high' : ( $days_left <= 14 ? 'medium' : 'low' );
			$findings[] = $this->finding(
				$check,
				$sev,
				/* translators: %s: date */
				sprintf( __( 'SSL certificate expires on %s', 'helix' ), gmdate( 'Y-m-d', $valid_to ) )
			)
				->type( 'SEC' )
				->confidence( 'confirmed' )
				/* translators: %d: days */
				->description( sprintf( _n( 'The certificate expires in %d day.', 'The certificate expires in %d days.', $days_left, 'helix' ), $days_left ) . ' ' . __( 'Short-lived certificates (for example Let\'s Encrypt, 90 days) normally renew about 30 days before expiry. A certificate this close to expiry may mean automatic renewal is failing.', 'helix' ) )
				->evidence(
					array(
						'host'      => $host,
						'valid_to'  => gmdate( 'c', $valid_to ),
						'days_left' => $days_left,
						'issuer'    => $issuer,
					)
				)
				->recommendation(
					array_merge(
						$rec_base,
						array(
							'what'      => __( 'The site certificate expires soon.', 'helix' ),
							'why'       => __( 'Once expired, browsers block the site.', 'helix' ),
							'impact'    => __( 'All visitors and integrations after the expiry date.', 'helix' ),
							'how'       => __( 'Confirm automatic renewal is working, or renew the certificate manually.', 'helix' ),
							'current'   => gmdate( 'Y-m-d', $valid_to ),
							'suggested' => __( 'Renewed certificate', 'helix' ),
							'priority'  => $sev,
						)
					)
				)
				->source( 'server', 'ssl' )
				->fingerprint_parts( $this->fpp( array( 'server', 'ssl_expiring', $host ) ) );
		}
		if ( ! $matches ) {
			$findings[] = $this->finding( $check, 'high', __( 'SSL certificate does not match the site domain', 'helix' ) )
				->type( 'SEC' )
				->confidence( 'confirmed' )
				/* translators: %s: host */
				->description( sprintf( __( 'The certificate presented for %s does not list that host name. Browsers show a "certificate name mismatch" warning.', 'helix' ), $host ) )
				->evidence(
					array(
						'host'  => $host,
						'names' => array_slice( $names, 0, 10 ),
					)
				)
				->recommendation(
					array_merge(
						$rec_base,
						array(
							'what'      => __( 'The certificate is issued for other domain names.', 'helix' ),
							'why'       => __( 'Browsers only trust certificates that name the visited host.', 'helix' ),
							'impact'    => __( 'All visitors on HTTPS.', 'helix' ),
							'how'       => __( 'Issue a certificate that includes this host name (and the www / non-www variant).', 'helix' ),
							'current'   => implode( ', ', array_slice( $names, 0, 5 ) ),
							'suggested' => $host,
							'priority'  => 'high',
						)
					)
				)
				->source( 'server', 'ssl' )
				->fingerprint_parts( $this->fpp( array( 'server', 'ssl_name_mismatch', $host ) ) );
		}
		if ( $self_signed || false === $trusted ) {
			$findings[] = $this->finding( $check, $self_signed ? 'high' : 'medium', $self_signed ? __( 'SSL certificate is self-signed', 'helix' ) : __( 'SSL certificate chain is not trusted', 'helix' ) )
				->type( 'SEC' )
				->confidence( $self_signed ? 'confirmed' : 'likely' )
				->description( $self_signed ? __( 'The certificate is signed by itself, not by a certificate authority, so browsers do not trust it.', 'helix' ) : __( 'The certificate could not be verified against the CA bundle WordPress ships. A missing intermediate certificate is the usual cause; some browsers recover, but API clients and other servers fail.', 'helix' ) )
				->evidence(
					array(
						'host'   => $host,
						'issuer' => $issuer,
					)
				)
				->recommendation(
					array_merge(
						$rec_base,
						array(
							'what'      => __( 'The certificate is not trusted.', 'helix' ),
							'why'       => __( 'Untrusted certificates trigger browser warnings and break server-to-server requests.', 'helix' ),
							'impact'    => __( 'Visitors, payment gateways, webhooks and loopback requests.', 'helix' ),
							'how'       => $self_signed ? __( 'Install a certificate from a public CA (for example Let\'s Encrypt via the hosting panel).', 'helix' ) : __( 'Install the full chain (certificate plus intermediate certificates) on the server.', 'helix' ),
							'current'   => $issuer,
							'suggested' => __( 'Publicly trusted certificate with full chain', 'helix' ),
							'priority'  => $self_signed ? 'high' : 'medium',
						)
					)
				)
				->source( 'server', 'ssl' )
				->fingerprint_parts( $this->fpp( array( 'server', $self_signed ? 'ssl_self_signed' : 'ssl_untrusted', $host ) ) );
		}
		$r = $this->attach( $r, $findings );
		return $r->message(
			sprintf(
				/* translators: 1: issuer, 2: date, 3: days */
				__( 'Certificate by %1$s valid until %2$s (%3$s days left).', 'helix' ),
				'' !== $issuer ? $issuer : '?',
				$valid_to ? gmdate( 'Y-m-d', $valid_to ) : '?',
				null === $days_left ? '?' : $days_left
			)
		);
	}

	/**
	 * Whether a host matches certificate names (with single-label wildcards).
	 *
	 * @param string   $host  Host.
	 * @param string[] $names Names.
	 * @return bool
	 */
	protected function cert_matches_host( $host, array $names ) {
		foreach ( $names as $name ) {
			if ( $name === $host ) {
				return true;
			}
			if ( 0 === strpos( $name, '*.' ) ) {
				$suffix = substr( $name, 1 );
				$len    = strlen( $suffix );
				if ( strlen( $host ) > $len && substr( $host, -$len ) === $suffix && false === strpos( substr( $host, 0, -$len ), '.' ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
