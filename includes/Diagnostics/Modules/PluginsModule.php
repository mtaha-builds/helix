<?php
/**
 * Plugins diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;
use Helix\Diagnostics\Modules\Plugins\AssetScanner;
use Helix\Diagnostics\Modules\Plugins\LogEvidence;
use Helix\Diagnostics\Modules\Plugins\ResultHelpers;
use Helix\Helpers\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Inventory, updates, requirements, dependencies, load problems and evidence-based conflicts.
 * Read-only: never activates, deactivates or updates anything.
 */
class PluginsModule extends Module {

	use ResultHelpers;

	/**
	 * Transient caching WordPress.org plugin information (12 hours per entry).
	 */
	const WPORG_TRANSIENT = 'helix_wporg_plugins';

	/**
	 * Plugins queried on WordPress.org per batch.
	 */
	const WPORG_BATCH = 10;

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'plugins';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Plugins', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Inventory, updates, requirements, missing files and conflicts with evidence.', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function checks(): array {
		return array(
			'inventory'         => __( 'Plugin inventory', 'helix' ),
			'mu_dropins'        => __( 'Must-use plugins and drop-ins', 'helix' ),
			'inactive'          => __( 'Inactive plugins', 'helix' ),
			'updates'           => __( 'Plugin updates', 'helix' ),
			'missing_files'     => __( 'Active plugins that cannot be loaded', 'helix' ),
			'headers'           => __( 'Plugin header validity', 'helix' ),
			'requirements'      => __( 'PHP and WordPress requirements', 'helix' ),
			'dependencies'      => __( 'Required plugins (Requires Plugins)', 'helix' ),
			'paused'            => __( 'Plugins paused by recovery mode', 'helix' ),
			'php_errors'        => __( 'Plugins producing PHP errors', 'helix' ),
			'conflicts_log'     => __( 'Conflicts found in the error log', 'helix' ),
			'bundled_libraries' => __( 'Conflicting bundled library versions', 'helix' ),
			'duplicate_assets'  => __( 'Duplicate front-end libraries', 'helix' ),
			'wporg_status'      => __( 'WordPress.org status (closed or abandoned)', 'helix' ),
			'stray_files'       => __( 'Archives and backups in the plugins folder', 'helix' ),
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
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		switch ( $check ) {
			case 'inventory':
				return $this->check_inventory( $ctx );
			case 'mu_dropins':
				return $this->check_mu_dropins();
			case 'inactive':
				return $this->check_inactive( $ctx );
			case 'updates':
				return $this->check_updates( $ctx );
			case 'missing_files':
				return $this->check_missing_files();
			case 'headers':
				return $this->check_headers( $ctx );
			case 'requirements':
				return $this->check_requirements( $ctx );
			case 'dependencies':
				return $this->check_dependencies( $ctx );
			case 'paused':
				return $this->check_paused( $ctx );
			case 'php_errors':
				return $this->check_php_errors( $ctx );
			case 'conflicts_log':
				return $this->check_conflicts_log( $ctx );
			case 'bundled_libraries':
				return $this->check_bundled_libraries( $ctx );
			case 'duplicate_assets':
				return $this->check_duplicate_assets( $ctx );
			case 'wporg_status':
				return $this->check_wporg_status( $ctx );
			case 'stray_files':
				return $this->check_stray_files( $ctx );
		}
		return $this->unknown_check( $check );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Inventory helpers.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Slug of a plugin file (folder name, or file name for single-file plugins).
	 *
	 * @param string $file Plugin basename, e.g. akismet/akismet.php.
	 * @return string
	 */
	public static function plugin_slug( $file ) {
		$dir = dirname( (string) $file );
		return '.' === $dir ? (string) preg_replace( '/\.php$/', '', basename( (string) $file ) ) : $dir;
	}

	/**
	 * Installed plugins with status and update information (memoised per step).
	 *
	 * @param ScanContext $ctx Context.
	 * @return array file => row.
	 */
	protected function plugins( ScanContext $ctx ) {
		return $ctx->cache(
			'pt_plugin_inventory',
			static function () {
				$all     = get_plugins();
				$active  = (array) get_option( 'active_plugins', array() );
				$network = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
				$updates = get_site_transient( 'update_plugins' );
				$checked = is_object( $updates ) && isset( $updates->checked ) ? (array) $updates->checked : array();
				$resp    = is_object( $updates ) && isset( $updates->response ) ? (array) $updates->response : array();
				$noup    = is_object( $updates ) && isset( $updates->no_update ) ? (array) $updates->no_update : array();
				$rows    = array();
				foreach ( $all as $file => $h ) {
					$slug  = self::plugin_slug( $file );
					$dir   = '.' === dirname( $file ) ? WP_PLUGIN_DIR : WP_PLUGIN_DIR . '/' . dirname( $file );
					$upd   = isset( $resp[ $file ] ) ? (object) $resp[ $file ] : null;
					$known = isset( $resp[ $file ] ) ? (object) $resp[ $file ] : ( isset( $noup[ $file ] ) ? (object) $noup[ $file ] : null );
					$wporg = null;
					if ( $known ) {
						$wporg = isset( $known->id ) ? ( 0 === strpos( (string) $known->id, 'w.org/' ) ) : true;
					} elseif ( isset( $checked[ $file ] ) ) {
						$wporg = false;
					}
					$requires      = isset( $h['RequiresPlugins'] ) ? (string) $h['RequiresPlugins'] : '';
					$rows[ $file ] = array(
						'file'             => $file,
						'slug'             => $slug,
						'name'             => self::plain( $h['Name'] ),
						'version'          => (string) $h['Version'],
						'author'           => self::plain( $h['Author'] ),
						'active'           => in_array( $file, $active, true ) || in_array( $file, $network, true ),
						'network_active'   => in_array( $file, $network, true ),
						'network_only'     => ! empty( $h['Network'] ),
						'dir'              => Environment::relative_path( $dir ),
						'dir_abs'          => $dir,
						'single_file'      => '.' === dirname( $file ),
						'requires_php'     => isset( $h['RequiresPHP'] ) ? trim( (string) $h['RequiresPHP'] ) : '',
						'requires_wp'      => isset( $h['RequiresWP'] ) ? trim( (string) $h['RequiresWP'] ) : '',
						'requires_plugins' => '' === trim( $requires ) ? array() : array_values( array_filter( array_map( 'trim', explode( ',', $requires ) ) ) ),
						'update_uri'       => isset( $h['UpdateURI'] ) ? trim( (string) $h['UpdateURI'] ) : '',
						'text_domain'      => isset( $h['TextDomain'] ) ? (string) $h['TextDomain'] : '',
						'update'           => $upd ? array(
							'new_version'  => isset( $upd->new_version ) ? (string) $upd->new_version : '',
							'tested'       => isset( $upd->tested ) ? (string) $upd->tested : '',
							'requires_php' => isset( $upd->requires_php ) ? (string) $upd->requires_php : '',
							'requires'     => isset( $upd->requires ) ? (string) $upd->requires : '',
						) : null,
						'wporg'            => $wporg,
					);
				}
				return $rows;
			}
		);
	}

	/**
	 * Update transient meta: [ exists, last_checked ].
	 *
	 * @return array
	 */
	protected static function update_meta() {
		$updates = get_site_transient( 'update_plugins' );
		return array(
			'exists'       => is_object( $updates ) && isset( $updates->last_checked ),
			'last_checked' => is_object( $updates ) && isset( $updates->last_checked ) ? (int) $updates->last_checked : 0,
		);
	}

	/**
	 * Public row for data (no absolute paths).
	 *
	 * @param array $row Row.
	 * @return array
	 */
	protected static function public_row( array $row ) {
		unset( $row['dir_abs'] );
		return $row;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Checks.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Inventory.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_inventory( ScanContext $ctx ) {
		$result  = $this->result( 'inventory' );
		$plugins = $this->plugins( $ctx );
		$cache   = get_transient( self::WPORG_TRANSIENT );
		$cache   = is_array( $cache ) ? $cache : array();
		$rows    = array();
		$active  = 0;
		$updates = 0;
		foreach ( $plugins as $row ) {
			$row['tested_up_to'] = self::readme_tested( $row['single_file'] ? '' : $row['dir_abs'] );
			if ( '' === $row['tested_up_to'] && $row['update'] && '' !== $row['update']['tested'] ) {
				$row['tested_up_to'] = $row['update']['tested'];
			}
			$row['last_updated'] = isset( $cache[ $row['slug'] ]['last_updated'] ) ? (string) $cache[ $row['slug'] ]['last_updated'] : '';
			$rows[]              = self::public_row( $row );
			$active             += $row['active'] ? 1 : 0;
			$updates            += $row['update'] ? 1 : 0;
		}
		$meta = self::update_meta();
		if ( ! $meta['exists'] ) {
			$result->limitation( __( 'WordPress has not stored plugin update information yet, so update availability is unknown.', 'helix' ) );
		} elseif ( time() - $meta['last_checked'] > 3 * DAY_IN_SECONDS ) {
			/* translators: %s: date */
			$result->limitation( sprintf( __( 'Plugin update information was last refreshed by WordPress on %s and may be out of date.', 'helix' ), gmdate( 'Y-m-d H:i', $meta['last_checked'] ) . ' UTC' ) );
		}
		$total = count( $rows );
		return $result->status( 'info' )
			->message(
				sprintf(
					/* translators: 1: total plugins, 2: active, 3: inactive, 4: with updates */
					__( '%1$d plugins installed: %2$d active, %3$d inactive, %4$d with updates available.', 'helix' ),
					$total,
					$active,
					$total - $active,
					$updates
				)
			)
			->data(
				array(
					'total'        => $total,
					'active'       => $active,
					'inactive'     => $total - $active,
					'updates'      => $updates,
					'multisite'    => is_multisite(),
					'last_checked' => $meta['last_checked'] ? gmdate( 'c', $meta['last_checked'] ) : null,
					'plugins'      => $rows,
				)
			);
	}

	/**
	 * Must-use plugins and drop-ins.
	 *
	 * @return CheckResult
	 */
	protected function check_mu_dropins() {
		$result  = $this->result( 'mu_dropins' );
		$mu      = function_exists( 'get_mu_plugins' ) ? get_mu_plugins() : array();
		$dropins = function_exists( 'get_dropins' ) ? get_dropins() : array();
		$known   = function_exists( '_get_dropins' ) ? _get_dropins() : array();
		$mu_rows = array();
		foreach ( $mu as $file => $h ) {
			$mu_rows[] = array(
				'file'    => Environment::relative_path( WPMU_PLUGIN_DIR . '/' . $file ),
				'name'    => self::plain( $h['Name'] ),
				'version' => (string) $h['Version'],
				'author'  => self::plain( $h['Author'] ),
			);
		}
		$dropin_rows = array();
		foreach ( $dropins as $file => $h ) {
			$dropin_rows[] = array(
				'file'    => Environment::relative_path( WP_CONTENT_DIR . '/' . $file ),
				'name'    => self::plain( $h['Name'] ),
				'version' => (string) $h['Version'],
				'purpose' => isset( $known[ $file ][0] ) ? self::plain( $known[ $file ][0] ) : '',
			);
		}

		// Sub-folders of mu-plugins are not loaded automatically.
		$unloaded = array();
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$entries = scandir( WPMU_PLUGIN_DIR );
			foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
				if ( '.' === $entry[0] || ! is_dir( WPMU_PLUGIN_DIR . '/' . $entry ) ) {
					continue;
				}
				foreach ( (array) glob( WPMU_PLUGIN_DIR . '/' . $entry . '/*.php' ) as $php ) {
					$data = get_file_data( $php, array( 'Name' => 'Plugin Name' ) );
					if ( ! empty( $data['Name'] ) ) {
						$unloaded[ $entry ] = array(
							'folder' => Environment::relative_path( WPMU_PLUGIN_DIR . '/' . $entry ),
							'file'   => Environment::relative_path( $php ),
							'name'   => self::plain( $data['Name'] ),
						);
						break;
					}
				}
			}
		}
		foreach ( $unloaded as $entry => $row ) {
			// A top-level loader that references the folder means it is loaded.
			$loaded = false;
			foreach ( array_keys( $mu ) as $file ) {
				$head = self::read_head( WPMU_PLUGIN_DIR . '/' . $file, 65536 );
				if ( false !== strpos( $head, $entry . '/' ) ) {
					$loaded = true;
					break;
				}
			}
			if ( $loaded ) {
				unset( $unloaded[ $entry ] );
			}
		}

		foreach ( $unloaded as $entry => $row ) {
			$result->finding(
				$this->finding( 'mu_dropins', 'low', sprintf( /* translators: %s: plugin name */ __( 'Must-use plugin in a sub-folder may not be loaded: %s', 'helix' ), $row['name'] ) )
					->confidence( 'possible' )
					->description( __( 'WordPress only loads PHP files placed directly in the mu-plugins folder. A plugin inside a sub-folder needs a small loader file at the top level; none referencing this folder was found.', 'helix' ) )
					->evidence( $row )
					->source( 'mu-plugin', $entry, WPMU_PLUGIN_DIR . '/' . $entry )
					->fingerprint_parts( array( 'plugins', 'mu_dropins', 'unloaded', $entry ) )
					->recommendation(
						array(
							'what'               => __( 'A must-use plugin sits in a sub-folder without a loader.', 'helix' ),
							'why'                => __( 'Code you expect to run on every request may not run at all.', 'helix' ),
							'impact'             => __( 'Features or fixes provided by this must-use plugin are silently missing.', 'helix' ),
							'how'                => __( 'Check whether this plugin is meant to run. If so, add a loader file in wp-content/mu-plugins that requires the plugin\'s main file; otherwise remove the folder after confirming with the developer.', 'helix' ),
							'current'            => $row['file'],
							'suggested'          => __( 'A top-level loader file that requires the plugin file', 'helix' ),
							'where'              => 'wp-content/mu-plugins/',
							'hosting_access'     => true,
							'developer_required' => true,
							'priority'           => 'low',
						)
					)
			);
		}

		$result->data(
			array(
				'mu_plugins' => $mu_rows,
				'dropins'    => $dropin_rows,
				'unloaded'   => array_values( $unloaded ),
			)
		)->message(
			sprintf(
				/* translators: 1: must-use plugin count, 2: drop-in count */
				__( '%1$d must-use plugins and %2$d drop-ins found.', 'helix' ),
				count( $mu_rows ),
				count( $dropin_rows )
			)
		);
		if ( $unloaded ) {
			return $result->status( 'warn' );
		}
		return $result->status( ( $mu_rows || $dropin_rows ) ? 'info' : 'pass' );
	}

	/**
	 * Inactive plugins.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_inactive( ScanContext $ctx ) {
		$result   = $this->result( 'inactive' );
		$inactive = array();
		foreach ( $this->plugins( $ctx ) as $row ) {
			if ( ! $row['active'] ) {
				$inactive[] = array(
					'name'    => $row['name'],
					'slug'    => $row['slug'],
					'version' => $row['version'],
					'update'  => $row['update'] ? $row['update']['new_version'] : '',
				);
			}
		}
		if ( is_multisite() ) {
			$result->limitation( __( 'On multisite, a plugin inactive on this site may still be active on other sites of the network.', 'helix' ) );
		}
		$result->data( array( 'inactive' => $inactive ) );
		if ( ! $inactive ) {
			return $result->status( 'pass' )->message( __( 'Every installed plugin is active.', 'helix' ) );
		}
		$with_updates = count( array_filter( wp_list_pluck( $inactive, 'update' ) ) );
		$result->finding(
			$this->finding( 'inactive', 'low', __( 'Inactive plugins are installed', 'helix' ) )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: count, 2: names */
						_n( '%1$d plugin is installed but not active: %2$s.', '%1$d plugins are installed but not active: %2$s.', count( $inactive ), 'helix' ),
						count( $inactive ),
						implode( ', ', wp_list_pluck( $inactive, 'name' ) )
					)
				)
				->evidence(
					array(
						'count'        => count( $inactive ),
						'plugins'      => $inactive,
						'with_updates' => $with_updates,
					)
				)
				->source( 'plugin' )
				->fingerprint_parts( array( 'plugins', 'inactive' ) )
				->recommendation(
					array(
						'what'               => __( 'Plugins that are installed but switched off.', 'helix' ),
						'why'                => __( 'Inactive plugin files stay on the server. If a plugin has a vulnerability, its files can still be requested directly, and inactive plugins are easy to forget when updating.', 'helix' ),
						'impact'             => __( 'Larger attack surface and maintenance overhead; no effect on site speed.', 'helix' ),
						'how'                => __( 'Review each inactive plugin. Delete the ones you no longer need from Plugins › Installed Plugins (after a backup). Keep only plugins you plan to use, and keep them updated.', 'helix' ),
						/* translators: %d: count */
						'current'            => sprintf( _n( '%d inactive plugin', '%d inactive plugins', count( $inactive ), 'helix' ), count( $inactive ) ),
						'suggested'          => __( 'Only plugins that are in use', 'helix' ),
						'where'              => __( 'Plugins › Installed Plugins › Inactive', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => 'low',
					)
				)
		);
		return $result->status( 'warn' )->message(
			/* translators: %d: count */
			sprintf( _n( '%d inactive plugin installed.', '%d inactive plugins installed.', count( $inactive ), 'helix' ), count( $inactive ) )
		);
	}

	/**
	 * Updates available.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_updates( ScanContext $ctx ) {
		$result = $this->result( 'updates' );
		$meta   = self::update_meta();
		if ( ! $meta['exists'] ) {
			return $result->status( 'skip' )
				->message( __( 'WordPress has not checked for plugin updates yet.', 'helix' ) )
				->limitation( __( 'Update availability comes from WordPress\'s own update check (Dashboard › Updates). Helix does not trigger that check during a scan.', 'helix' ) );
		}
		if ( time() - $meta['last_checked'] > 3 * DAY_IN_SECONDS ) {
			/* translators: %s: date */
			$result->limitation( sprintf( __( 'Plugin update information was last refreshed by WordPress on %s and may be out of date.', 'helix' ), gmdate( 'Y-m-d H:i', $meta['last_checked'] ) . ' UTC' ) );
		}
		$findings = array();
		$list     = array();
		$php      = PHP_VERSION;
		$wp       = self::wp_version();
		foreach ( $this->plugins( $ctx ) as $row ) {
			if ( ! $row['update'] || '' === $row['update']['new_version'] ) {
				continue;
			}
			$new       = $row['update']['new_version'];
			$major_gap = (int) $new - (int) $row['version'];
			$blocked   = array();
			$needs_php = $row['update']['requires_php'];
			$needs_wp  = $row['update']['requires'];
			if ( '' !== $needs_php && version_compare( $php, $needs_php, '<' ) ) {
				/* translators: %s: PHP version */
				$blocked[] = sprintf( __( 'the new version requires PHP %s', 'helix' ), $needs_php );
			}
			if ( '' !== $needs_wp && version_compare( $wp, $needs_wp, '<' ) ) {
				/* translators: %s: WordPress version */
				$blocked[] = sprintf( __( 'the new version requires WordPress %s', 'helix' ), $needs_wp );
			}
			$severity = $row['active'] ? 'medium' : 'low';
			$list[]   = array(
				'name'      => $row['name'],
				'slug'      => $row['slug'],
				'current'   => $row['version'],
				'new'       => $new,
				'active'    => $row['active'],
				'major_gap' => max( 0, $major_gap ),
				'blocked'   => $blocked,
			);
			$how      = __( 'Back up the site, read the plugin\'s changelog, then update it from Dashboard › Updates (test on a staging copy first for major versions).', 'helix' );
			if ( $blocked ) {
				/* translators: %s: reasons */
				$how .= ' ' . sprintf( __( 'Note: %s, so the server or WordPress must be upgraded first.', 'helix' ), implode( '; ', $blocked ) );
			}
			$findings[] = $this->finding( 'updates', $severity, sprintf( /* translators: %s: plugin name */ __( 'Update available for %s', 'helix' ), $row['name'] ) )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: plugin, 2: installed version, 3: new version, 4: active or inactive */
						__( '%1$s %2$s is installed (%4$s); version %3$s is available.', 'helix' ),
						$row['name'],
						$row['version'],
						$new,
						$row['active'] ? __( 'active', 'helix' ) : __( 'inactive', 'helix' )
					) . ( $major_gap >= 1 ? ' ' . __( 'This is a new major version, so review the changelog for breaking changes.', 'helix' ) : '' )
				)
				->evidence(
					array(
						'plugin'            => $row['file'],
						'installed_version' => $row['version'],
						'new_version'       => $new,
						'active'            => $row['active'],
						'new_requires_php'  => $needs_php,
						'new_requires_wp'   => $needs_wp,
						'tested_up_to'      => $row['update']['tested'],
						'last_checked'      => gmdate( 'Y-m-d H:i:s', $meta['last_checked'] ),
					)
				)
				->source( 'plugin', $row['slug'], $row['dir_abs'] )
				->fingerprint_parts( array( 'plugins', 'updates', $row['slug'] ) )
				->recommendation(
					array(
						'what'               => __( 'A newer version of this plugin is available.', 'helix' ),
						'why'                => __( 'Plugin updates often contain security and bug fixes. Outdated plugins are the most common way WordPress sites are compromised.', 'helix' ),
						'impact'             => $row['active'] ? __( 'Known bugs or vulnerabilities in the installed version stay on the live site.', 'helix' ) : __( 'The plugin is inactive, but its files remain on the server.', 'helix' ),
						'how'                => $how,
						'current'            => $row['version'],
						'suggested'          => $new,
						'where'              => __( 'Dashboard › Updates', 'helix' ),
						'hosting_access'     => ! empty( $blocked ),
						'developer_required' => $major_gap >= 1,
						'priority'           => $severity,
					)
				);
		}
		$result->data(
			array(
				'updates'      => $list,
				'last_checked' => gmdate( 'c', $meta['last_checked'] ),
			)
		);
		if ( ! $findings ) {
			return $result->status( 'pass' )->message( __( 'All plugins are up to date according to WordPress\'s last update check.', 'helix' ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d plugin has an update available.', '%d plugins have updates available.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Active plugin entries whose files are missing or invalid.
	 *
	 * @return CheckResult
	 */
	protected function check_missing_files() {
		$result  = $this->result( 'missing_files' );
		$entries = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$entries[ (string) $file ] = 'site';
		}
		if ( is_multisite() ) {
			foreach ( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) as $file ) {
				$entries[ (string) $file ] = 'network';
			}
		}
		$findings = array();
		$bad      = array();
		foreach ( $entries as $file => $scope ) {
			$error = validate_plugin( $file );
			if ( ! is_wp_error( $error ) ) {
				continue;
			}
			$code  = $error->get_error_code();
			$bad[] = array(
				'plugin' => $file,
				'scope'  => $scope,
				'reason' => $code,
			);
			switch ( $code ) {
				case 'plugin_not_found':
					$desc = __( 'The plugin is listed as active, but its main file does not exist. WordPress skips it on every request, so none of its features run.', 'helix' );
					break;
				case 'no_plugin_header':
					$desc = __( 'The plugin file exists but has no valid "Plugin Name" header, so WordPress cannot treat it as a plugin.', 'helix' );
					break;
				default:
					$desc = __( 'The active plugin path is invalid, so WordPress cannot load it.', 'helix' );
			}
			$findings[] = $this->finding( 'missing_files', 'high', sprintf( /* translators: %s: plugin file */ __( 'Active plugin cannot be loaded: %s', 'helix' ), $file ) )
				->type( 'BUG' )
				->confidence( 'confirmed' )
				->description( $desc )
				->evidence(
					array(
						'plugin'        => $file,
						'activation'    => $scope,
						'reason'        => $code,
						'error_message' => $error->get_error_message(),
					)
				)
				->source( 'plugin', self::plugin_slug( $file ), WP_PLUGIN_DIR . '/' . $file )
				->fingerprint_parts( array( 'plugins', 'missing_files', $file ) )
				->recommendation(
					array(
						'what'               => __( 'An active plugin entry points to a missing or invalid file.', 'helix' ),
						'why'                => __( 'Functionality the site expects from this plugin is not running. This usually happens when a plugin folder was deleted or renamed by FTP or a failed update.', 'helix' ),
						'impact'             => __( 'Features, shortcodes or integrations provided by the plugin are missing; content may show raw shortcodes.', 'helix' ),
						'how'                => __( 'Reinstall the plugin (same version) if it is still needed, or open Plugins › Installed Plugins, which makes WordPress remove the broken entry from the active list.', 'helix' ),
						'current'            => $file,
						'suggested'          => __( 'Plugin files present, or entry removed', 'helix' ),
						'where'              => 'wp-content/plugins/',
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => 'high',
					)
				);
		}
		$result->data(
			array(
				'checked' => count( $entries ),
				'invalid' => $bad,
			)
		);
		if ( ! $findings ) {
			/* translators: %d: count */
			return $result->status( 'pass' )->message( sprintf( _n( '%d active plugin entry checked; its file loads correctly.', 'All %d active plugin entries point to valid plugin files.', count( $entries ), 'helix' ), count( $entries ) ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d active plugin cannot be loaded.', '%d active plugins cannot be loaded.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Header validity.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_headers( ScanContext $ctx ) {
		$result   = $this->result( 'headers' );
		$findings = array();
		$names    = array();
		$problems = array();
		foreach ( $this->plugins( $ctx ) as $row ) {
			$names[ strtolower( $row['name'] ) ][] = $row['file'];
			$issues                                = array();
			if ( '' === trim( $row['version'] ) ) {
				$issues[] = __( 'The "Version" header is empty, so updates and compatibility cannot be tracked.', 'helix' );
			}
			if ( '' !== $row['requires_php'] && ! self::valid_version_header( $row['requires_php'] ) ) {
				/* translators: %s: value */
				$issues[] = sprintf( __( 'The "Requires PHP" header has an invalid value "%s" (expected a version like 7.4).', 'helix' ), $row['requires_php'] );
			}
			if ( '' !== $row['requires_wp'] && ! self::valid_version_header( $row['requires_wp'] ) ) {
				/* translators: %s: value */
				$issues[] = sprintf( __( 'The "Requires at least" header has an invalid value "%s" (expected a version like 6.2).', 'helix' ), $row['requires_wp'] );
			}
			foreach ( $row['requires_plugins'] as $dep ) {
				if ( ! preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $dep ) ) {
					/* translators: %s: value */
					$issues[] = sprintf( __( 'The "Requires Plugins" header contains "%s", which is not a valid plugin slug (lowercase letters, digits and hyphens). WordPress ignores invalid entries.', 'helix' ), $dep );
				}
			}
			if ( is_multisite() && $row['network_only'] && $row['active'] && ! $row['network_active'] ) {
				$issues[] = __( 'The plugin declares "Network: true" (network-only) but is activated on a single site instead of network-wide.', 'helix' );
			}
			if ( ! $issues ) {
				continue;
			}
			$problems[] = array(
				'plugin' => $row['file'],
				'issues' => $issues,
			);
			$findings[] = $this->finding( 'headers', 'low', sprintf( /* translators: %s: plugin name */ __( 'Invalid plugin header in %s', 'helix' ), $row['name'] ) )
				->confidence( 'confirmed' )
				->description( implode( ' ', $issues ) )
				->evidence(
					array(
						'plugin'       => $row['file'],
						'version'      => $row['version'],
						'requires_php' => $row['requires_php'],
						'requires_wp'  => $row['requires_wp'],
						'problems'     => $issues,
					)
				)
				->source( 'plugin', $row['slug'], $row['dir_abs'] )
				->fingerprint_parts( array( 'plugins', 'headers', $row['slug'] ) )
				->recommendation(
					array(
						'what'               => __( 'The plugin\'s header comment has missing or malformed values.', 'helix' ),
						'why'                => __( 'WordPress uses these headers to check compatibility, dependencies and updates.', 'helix' ),
						'impact'             => __( 'Requirement checks and update notices for this plugin may be wrong or skipped.', 'helix' ),
						'how'                => __( 'Update the plugin to its latest version. If it is a custom plugin, correct the header comment at the top of its main file.', 'helix' ),
						'current'            => implode( ' ', $issues ),
						'suggested'          => __( 'Valid header values (e.g. "Requires PHP: 7.4")', 'helix' ),
						'where'              => $row['dir'],
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => 'low',
					)
				);
		}
		$dupes = array();
		foreach ( $names as $name => $files ) {
			if ( count( $files ) > 1 ) {
				$dupes[] = $files;
			}
		}
		foreach ( $dupes as $files ) {
			$findings[] = $this->finding( 'headers', 'info', __( 'Several installed plugins have the same name', 'helix' ) )
				->confidence( 'confirmed' )
				->description( sprintf( /* translators: %s: files */ __( 'These plugins share one name, which makes them easy to confuse (often an old copy next to a new one): %s.', 'helix' ), implode( ', ', $files ) ) )
				->evidence( array( 'plugins' => $files ) )
				->source( 'plugin', self::plugin_slug( $files[0] ) )
				->fingerprint_parts( array( 'plugins', 'headers', 'duplicate_name', implode( '|', $files ) ) )
				->recommendation(
					array(
						'what'               => __( 'Plugins with identical names.', 'helix' ),
						'why'                => __( 'It is easy to update or remove the wrong copy.', 'helix' ),
						'impact'             => __( 'Maintenance mistakes; an old copy may stay vulnerable.', 'helix' ),
						'how'                => __( 'Keep the copy you use and delete the other after a backup.', 'helix' ),
						'where'              => __( 'Plugins › Installed Plugins', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => 'info',
					)
				);
		}
		$result->data( array( 'problems' => $problems ) );
		if ( ! $findings ) {
			return $result->status( 'pass' )->message( __( 'All plugin headers are well formed.', 'helix' ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d header problem found.', '%d header problems found.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * PHP / WordPress requirements.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_requirements( ScanContext $ctx ) {
		$result   = $this->result( 'requirements' );
		$php      = PHP_VERSION;
		$wp       = self::wp_version();
		$findings = array();
		$rows     = array();
		foreach ( $this->plugins( $ctx ) as $row ) {
			$unmet = array();
			if ( '' !== $row['requires_php'] && self::valid_version_header( $row['requires_php'] ) && version_compare( $php, $row['requires_php'], '<' ) ) {
				$unmet['php'] = $row['requires_php'];
			}
			if ( '' !== $row['requires_wp'] && self::valid_version_header( $row['requires_wp'] ) && version_compare( $wp, $row['requires_wp'], '<' ) ) {
				$unmet['wp'] = $row['requires_wp'];
			}
			$rows[] = array(
				'plugin'       => $row['file'],
				'requires_php' => $row['requires_php'],
				'requires_wp'  => $row['requires_wp'],
				'met'          => ! $unmet,
			);
			if ( ! $unmet ) {
				continue;
			}
			$parts = array();
			if ( isset( $unmet['php'] ) ) {
				/* translators: 1: required PHP, 2: running PHP */
				$parts[] = sprintf( __( 'PHP %1$s or newer (running %2$s)', 'helix' ), $unmet['php'], $php );
			}
			if ( isset( $unmet['wp'] ) ) {
				/* translators: 1: required WP, 2: running WP */
				$parts[] = sprintf( __( 'WordPress %1$s or newer (running %2$s)', 'helix' ), $unmet['wp'], $wp );
			}
			$severity   = $row['active'] ? 'high' : 'low';
			$findings[] = $this->finding( 'requirements', $severity, sprintf( /* translators: %s: plugin name */ __( '%s requires a newer PHP or WordPress version', 'helix' ), $row['name'] ) )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: plugin, 2: requirements, 3: state */
						__( '%1$s declares that it needs %2$s. It is %3$s.', 'helix' ),
						$row['name'],
						implode( __( ' and ', 'helix' ), $parts ),
						$row['active'] ? __( 'active anyway, so it may malfunction or cause fatal errors', 'helix' ) : __( 'inactive, and WordPress will refuse to activate it', 'helix' )
					)
				)
				->evidence(
					array(
						'plugin'       => $row['file'],
						'active'       => $row['active'],
						'requires_php' => $row['requires_php'],
						'requires_wp'  => $row['requires_wp'],
						'running_php'  => $php,
						'running_wp'   => $wp,
					)
				)
				->source( 'plugin', $row['slug'], $row['dir_abs'] )
				->fingerprint_parts( array( 'plugins', 'requirements', $row['slug'] ) )
				->recommendation(
					array(
						'what'               => __( 'The installed plugin version needs a newer PHP or WordPress than this site runs.', 'helix' ),
						'why'                => __( 'Code written for newer versions can call functions that do not exist here.', 'helix' ),
						'impact'             => $row['active'] ? __( 'Fatal errors or broken features wherever the plugin runs.', 'helix' ) : __( 'The plugin cannot be activated.', 'helix' ),
						'how'                => isset( $unmet['php'] ) ? __( 'Ask your host to upgrade PHP (or switch it in the hosting control panel), or install an older plugin version that supports your PHP.', 'helix' ) : __( 'Update WordPress core first, then re-check the plugin.', 'helix' ),
						'current'            => isset( $unmet['php'] ) ? 'PHP ' . $php : 'WordPress ' . $wp,
						'suggested'          => isset( $unmet['php'] ) ? 'PHP ' . $unmet['php'] . '+' : 'WordPress ' . $unmet['wp'] . '+',
						'where'              => isset( $unmet['php'] ) ? __( 'Hosting control panel (PHP version)', 'helix' ) : __( 'Dashboard › Updates', 'helix' ),
						'hosting_access'     => isset( $unmet['php'] ),
						'developer_required' => false,
						'priority'           => $severity,
					)
				);
		}
		$result->data(
			array(
				'running_php' => $php,
				'running_wp'  => $wp,
				'plugins'     => $rows,
			)
		);
		if ( ! $findings ) {
			/* translators: 1: PHP version, 2: WP version */
			return $result->status( 'pass' )->message( sprintf( __( 'Every plugin supports PHP %1$s and WordPress %2$s according to its headers.', 'helix' ), $php, $wp ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d plugin has unmet requirements.', '%d plugins have unmet requirements.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Requires Plugins dependencies.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_dependencies( ScanContext $ctx ) {
		$result  = $this->result( 'dependencies' );
		$plugins = $this->plugins( $ctx );
		$by_slug = array();
		foreach ( $plugins as $row ) {
			$by_slug[ $row['slug'] ] = $row;
		}
		$graph    = array();
		$findings = array();
		foreach ( $plugins as $row ) {
			if ( ! $row['requires_plugins'] ) {
				continue;
			}
			$missing  = array();
			$inactive = array();
			foreach ( $row['requires_plugins'] as $dep ) {
				if ( ! preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $dep ) ) {
					continue;
				}
				$graph[ $row['slug'] ][] = $dep;
				if ( ! isset( $by_slug[ $dep ] ) ) {
					$missing[] = $dep;
				} elseif ( ! $by_slug[ $dep ]['active'] ) {
					$inactive[] = $dep;
				}
			}
			if ( ! $missing && ! $inactive ) {
				continue;
			}
			$severity = $row['active'] ? 'high' : 'info';
			$text     = array();
			if ( $missing ) {
				/* translators: %s: slugs */
				$text[] = sprintf( __( 'not installed: %s', 'helix' ), implode( ', ', $missing ) );
			}
			if ( $inactive ) {
				/* translators: %s: slugs */
				$text[] = sprintf( __( 'installed but inactive: %s', 'helix' ), implode( ', ', $inactive ) );
			}
			$findings[] = $this->finding( 'dependencies', $severity, sprintf( /* translators: %s: plugin name */ __( '%s is missing required plugins', 'helix' ), $row['name'] ) )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: plugin, 2: details */
						__( '%1$s declares required plugins in its "Requires Plugins" header that are %2$s.', 'helix' ),
						$row['name'],
						implode( '; ', $text )
					) . ( $row['active'] ? ' ' . __( 'The plugin is active, so features that rely on these plugins may fail.', 'helix' ) : ' ' . __( 'The plugin is inactive; WordPress will not activate it until its dependencies are active.', 'helix' ) )
				)
				->evidence(
					array(
						'plugin'           => $row['file'],
						'active'           => $row['active'],
						'requires_plugins' => $row['requires_plugins'],
						'missing'          => $missing,
						'inactive'         => $inactive,
					)
				)
				->source( 'plugin', $row['slug'], $row['dir_abs'] )
				->fingerprint_parts( array( 'plugins', 'dependencies', $row['slug'] ) )
				->recommendation(
					array(
						'what'               => __( 'A plugin\'s declared dependencies are not available.', 'helix' ),
						'why'                => __( 'The plugin was built to work together with these plugins.', 'helix' ),
						'impact'             => $row['active'] ? __( 'Errors or missing features in the dependent plugin.', 'helix' ) : __( 'The plugin cannot be activated.', 'helix' ),
						'how'                => __( 'Install and activate the required plugins (Plugins › Add New shows them on the dependent plugin\'s card), or remove the dependent plugin if it is no longer needed.', 'helix' ),
						'current'            => implode( '; ', $text ),
						'suggested'          => implode( ', ', $row['requires_plugins'] ) . ' ' . __( 'installed and active', 'helix' ),
						'where'              => __( 'Plugins › Installed Plugins', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => $severity,
					)
				);
		}

		// Circular dependencies.
		$cycles = self::find_cycles( $graph );
		foreach ( $cycles as $cycle ) {
			$findings[] = $this->finding( 'dependencies', 'medium', __( 'Circular plugin dependency', 'helix' ) )
				->confidence( 'confirmed' )
				->description( sprintf( /* translators: %s: chain */ __( 'These plugins require each other in a loop: %s. WordPress cannot activate plugins with circular dependencies.', 'helix' ), implode( ' → ', $cycle ) ) )
				->evidence( array( 'cycle' => $cycle ) )
				->source( 'plugin', $cycle[0] )
				->fingerprint_parts( array( 'plugins', 'dependencies', 'cycle', implode( '>', self::canonical_cycle( $cycle ) ) ) )
				->recommendation(
					array(
						'what'               => __( 'Plugins whose "Requires Plugins" headers form a loop.', 'helix' ),
						'why'                => __( 'WordPress blocks activation of plugins in a dependency loop.', 'helix' ),
						'impact'             => __( 'These plugins cannot be (re)activated normally.', 'helix' ),
						'how'                => __( 'Contact the plugin authors; one of the headers must be corrected.', 'helix' ),
						'where'              => __( 'Plugin header comments', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => 'medium',
					)
				);
		}

		$result->data( array( 'graph' => $graph ) );
		if ( ! $graph ) {
			return $result->status( 'pass' )->message( __( 'No plugin declares required plugins.', 'helix' ) );
		}
		if ( ! $findings ) {
			/* translators: %d: count */
			return $result->status( 'pass' )->message( sprintf( _n( '%d plugin declares dependencies; all are met.', '%d plugins declare dependencies; all are met.', count( $graph ), 'helix' ), count( $graph ) ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d dependency problem found.', '%d dependency problems found.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Find dependency cycles.
	 *
	 * @param array $graph slug => [dep slugs].
	 * @return array List of cycles (slug lists, first repeated at end).
	 */
	protected static function find_cycles( array $graph ) {
		$cycles = array();
		$seen   = array();
		foreach ( array_keys( $graph ) as $start ) {
			$stack = array( array( $start, array( $start ) ) );
			$steps = 0;
			while ( $stack && $steps < 2000 ) {
				++$steps;
				list( $node, $path ) = array_pop( $stack );
				foreach ( isset( $graph[ $node ] ) ? $graph[ $node ] : array() as $dep ) {
					if ( $dep === $start ) {
						$cycle = array_merge( $path, array( $start ) );
						$key   = implode( '>', self::canonical_cycle( $cycle ) );
						if ( ! isset( $seen[ $key ] ) ) {
							$seen[ $key ] = true;
							$cycles[]     = $cycle;
						}
					} elseif ( ! in_array( $dep, $path, true ) && count( $path ) < 20 ) {
						$stack[] = array( $dep, array_merge( $path, array( $dep ) ) );
					}
				}
			}
		}
		return $cycles;
	}

	/**
	 * Canonical rotation of a cycle (for stable fingerprints).
	 *
	 * @param array $cycle Cycle with the first node repeated at the end.
	 * @return array
	 */
	protected static function canonical_cycle( array $cycle ) {
		array_pop( $cycle );
		if ( ! $cycle ) {
			return array();
		}
		$min = array_keys( $cycle, min( $cycle ), true );
		$i   = $min ? (int) $min[0] : 0;
		return array_merge( array_slice( $cycle, $i ), array_slice( $cycle, 0, $i ) );
	}

	/**
	 * Paused extensions recorded by recovery mode (all sessions).
	 *
	 * @param string $type plugin|theme.
	 * @return array slug => error array.
	 */
	public static function paused_extensions( $type ) {
		global $wpdb;
		$out  = array();
		$like = '%' . $wpdb->esc_like( '_paused_extensions' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 50", $like ) );
		foreach ( (array) $rows as $name ) {
			$value = get_option( $name );
			if ( ! is_array( $value ) || empty( $value[ $type ] ) || ! is_array( $value[ $type ] ) ) {
				continue;
			}
			foreach ( $value[ $type ] as $slug => $error ) {
				$out[ (string) $slug ] = is_array( $error ) ? $error : array();
			}
		}
		if ( function_exists( 'wp_paused_plugins' ) && 'plugin' === $type ) {
			foreach ( (array) wp_paused_plugins()->get_all() as $slug => $error ) {
				$out[ (string) $slug ] = is_array( $error ) ? $error : array();
			}
		}
		if ( function_exists( 'wp_paused_themes' ) && 'theme' === $type ) {
			foreach ( (array) wp_paused_themes()->get_all() as $slug => $error ) {
				$out[ (string) $slug ] = is_array( $error ) ? $error : array();
			}
		}
		return $out;
	}

	/**
	 * Plugins paused by recovery mode.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_paused( ScanContext $ctx ) {
		$result = $this->result( 'paused' );
		$paused = self::paused_extensions( 'plugin' );
		$names  = array();
		foreach ( $this->plugins( $ctx ) as $row ) {
			$names[ $row['slug'] ] = $row;
		}
		$last_email = (int) get_option( 'recovery_mode_email_last_sent', 0 );
		$findings   = array();
		$list       = array();
		foreach ( $paused as $slug => $error ) {
			$name       = isset( $names[ $slug ] ) ? $names[ $slug ]['name'] : $slug;
			$message    = isset( $error['message'] ) ? LogEvidence::shorten( (string) $error['message'] ) : '';
			$file       = isset( $error['file'] ) ? Environment::relative_path( (string) $error['file'] ) : '';
			$line       = isset( $error['line'] ) ? (int) $error['line'] : 0;
			$list[]     = array(
				'slug'    => $slug,
				'name'    => $name,
				'message' => $message,
				'file'    => $file,
				'line'    => $line,
			);
			$findings[] = $this->finding( 'paused', 'high', sprintf( /* translators: %s: plugin name */ __( 'Plugin paused after a fatal error: %s', 'helix' ), $name ) )
				->type( 'ERR' )
				->confidence( 'confirmed' )
				->description( __( 'WordPress recovery mode caught a fatal error in this plugin and paused it for administrators in recovery mode. Visitors may still hit the same error.', 'helix' ) )
				->evidence(
					array(
						'plugin'  => $slug,
						'message' => $message,
						'file'    => $file,
						'line'    => $line,
					)
				)
				->source( 'plugin', $slug, $file, $line )
				->fingerprint_parts( array( 'plugins', 'paused', $slug ) )
				->recommendation(
					array(
						'what'               => __( 'A plugin caused a fatal PHP error and was paused by recovery mode.', 'helix' ),
						'why'                => __( 'A fatal error stops the page from rendering wherever the plugin\'s code runs.', 'helix' ),
						'impact'             => __( 'White screen or "There has been a critical error" for visitors on affected pages.', 'helix' ),
						'how'                => __( 'Update the plugin, or roll back the change that triggered the error. Use the recovery-mode link from the WordPress email to sign in, then fix or replace the plugin. Share the error message with the plugin developer.', 'helix' ),
						'current'            => $message,
						'where'              => '' !== $file ? $file . ( $line ? ':' . $line : '' ) : __( 'Plugins › Installed Plugins', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => 'high',
					)
				);
		}
		$result->data(
			array(
				'paused'                   => $list,
				'recovery_email_last_sent' => $last_email ? gmdate( 'c', $last_email ) : null,
			)
		)->limitation( __( 'Recovery mode records paused plugins per recovery session; older sessions that WordPress already cleaned up are not visible.', 'helix' ) );
		if ( ! $findings ) {
			$message = __( 'No plugin is paused by recovery mode.', 'helix' );
			if ( $last_email ) {
				/* translators: %s: date */
				$message .= ' ' . sprintf( __( 'WordPress last sent a recovery-mode email on %s, which means a fatal error happened then.', 'helix' ), gmdate( 'Y-m-d H:i', $last_email ) . ' UTC' );
			}
			return $result->status( 'pass' )->message( $message );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d plugin is paused by recovery mode.', '%d plugins are paused by recovery mode.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Plugins producing PHP errors (from the log).
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_php_errors( ScanContext $ctx ) {
		$result = $this->result( 'php_errors' );
		$read   = LogEvidence::read( $ctx );
		if ( null === $read ) {
			return $result->status( 'skip' )
				->message( __( 'The error log could not be read, so plugin errors are unknown.', 'helix' ) )
				->limitation( LogEvidence::unavailable() );
		}
		if ( ! $read['complete'] ) {
			$ctx->again( 'php_errors' );
			return $result->status( 'info' )->message( __( 'Reading the error log…', 'helix' ) );
		}
		$groups = $read['groups'];
		foreach ( $read['limitations'] as $note ) {
			$result->limitation( $note );
		}
		$result->limitation( LogEvidence::limitation() );
		$names = array();
		foreach ( $this->plugins( $ctx ) as $row ) {
			$names[ $row['slug'] ] = $row;
		}
		$findings = array();
		$summary  = array();
		foreach ( array( 'plugin', 'mu-plugin' ) as $type ) {
			foreach ( LogEvidence::rollup( $groups, $type ) as $slug => $roll ) {
				$installed  = 'mu-plugin' === $type || isset( $names[ $slug ] );
				$name       = isset( $names[ $slug ] ) ? $names[ $slug ]['name'] : $slug;
				$severity   = $installed ? LogEvidence::severity_for( $roll['worst'] ) : 'info';
				$summary[]  = array(
					'type'        => $type,
					'slug'        => $slug,
					'name'        => $name,
					'groups'      => $roll['groups'],
					'occurrences' => $roll['occurrences'],
					'worst'       => $roll['worst'],
					'last_seen'   => $roll['last_seen'],
				);
				$findings[] = $this->finding( 'php_errors', $severity, sprintf( /* translators: %s: plugin name */ __( 'PHP errors logged from %s', 'helix' ), $name ) )
					->type( 'ERR' )
					->confidence( 'confirmed' )
					->description(
						sprintf(
							/* translators: 1: plugin, 2: distinct errors, 3: total occurrences, 4: worst class */
							__( 'The error log contains %2$d distinct errors (%3$d occurrences in total) raised from files of %1$s. The most serious type is: %4$s.', 'helix' ),
							$name,
							$roll['groups'],
							$roll['occurrences'],
							$roll['worst']
						) . ( $installed ? '' : ' ' . __( 'This plugin is no longer installed, so the entries are historical.', 'helix' ) )
					)
					->evidence(
						array(
							'by_type'    => $roll['by_class'],
							'samples'    => $roll['samples'],
							'first_seen' => $roll['first_seen'],
							'last_seen'  => $roll['last_seen'],
							'installed'  => $installed,
						)
					)
					->occurrences( $roll['occurrences'], '' !== $roll['first_seen'] ? $roll['first_seen'] : null, '' !== $roll['last_seen'] ? $roll['last_seen'] : null )
					->source( $type, $slug, isset( $roll['samples'][0]['file'] ) ? $roll['samples'][0]['file'] : '', isset( $roll['samples'][0]['line'] ) ? (int) $roll['samples'][0]['line'] : 0 )
					->fingerprint_parts( array( 'plugins', 'php_errors', $type, $slug ) )
					->recommendation(
						array(
							'what'               => __( 'PHP errors originate from this plugin\'s code.', 'helix' ),
							'why'                => __( 'Fatal errors break pages; warnings and notices often signal bugs or incompatibilities with your PHP or WordPress version and fill up logs.', 'helix' ),
							'impact'             => 'fatal' === $roll['worst'] ? __( 'Pages or requests where this code runs can fail completely.', 'helix' ) : __( 'Possible incorrect behaviour and larger logs; usually no visible breakage.', 'helix' ),
							'how'                => __( 'Update the plugin first. If the errors continue, open the grouped errors in Issues & Errors for the exact file and line and send them to the plugin developer.', 'helix' ),
							'current'            => sprintf( /* translators: %d: count */ _n( '%d logged occurrence', '%d logged occurrences', $roll['occurrences'], 'helix' ), $roll['occurrences'] ),
							'suggested'          => __( 'No new errors after updating or fixing', 'helix' ),
							'where'              => isset( $roll['samples'][0]['file'] ) ? $roll['samples'][0]['file'] : '',
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => $severity,
						)
					);
			}
		}
		$result->data( array( 'plugins' => $summary ) );
		if ( ! $findings ) {
			return $result->status( 'pass' )->message( __( 'No logged PHP errors were traced to plugin files.', 'helix' ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d plugin has logged PHP errors.', '%d plugins have logged PHP errors.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Conflicts with evidence from the log.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_conflicts_log( ScanContext $ctx ) {
		$result = $this->result( 'conflicts_log' );
		$read   = LogEvidence::read( $ctx );
		if ( null === $read ) {
			return $result->status( 'skip' )
				->message( __( 'The error log could not be read, so conflict evidence is unknown.', 'helix' ) )
				->limitation( LogEvidence::unavailable() );
		}
		if ( ! $read['complete'] ) {
			$ctx->again( 'conflicts_log' );
			return $result->status( 'info' )->message( __( 'Reading the error log…', 'helix' ) );
		}
		$groups = $read['groups'];
		foreach ( $read['limitations'] as $note ) {
			$result->limitation( $note );
		}
		$result->limitation( LogEvidence::limitation() );
		$result->limitation( __( 'Only conflicts that leave evidence in the log are reported (duplicate declarations, incompatible declarations, fatal errors naming two extensions). Conflicts that only change behaviour cannot be detected automatically.', 'helix' ) );
		$findings = array();
		$list     = array();
		foreach ( LogEvidence::conflicts( $groups ) as $conflict ) {
			$labels = array();
			$keys   = array();
			foreach ( $conflict['components'] as $comp ) {
				$labels[] = ( 'core' === $comp['type'] ? 'WordPress core' : $comp['type'] . ' "' . $comp['slug'] . '"' );
				$keys[]   = LogEvidence::comp_key( $comp );
			}
			sort( $keys );
			$group = $conflict['group'];
			$two   = count( $conflict['components'] ) >= 2;
			switch ( $conflict['kind'] ) {
				case 'redeclare_function':
					$title = $two
						/* translators: 1: components, 2: symbol */
						? sprintf( __( 'Potential conflict: %1$s both declare %2$s()', 'helix' ), implode( __( ' and ', 'helix' ), $labels ), $conflict['symbol'] )
						/* translators: 1: component, 2: symbol */
						: sprintf( __( 'Potential conflict: %2$s() declared twice (%1$s)', 'helix' ), implode( ', ', $labels ), $conflict['symbol'] );
					$why = __( 'PHP stops with a fatal error when the same function is declared twice; usually two plugins (or a plugin and the theme) bundle the same helper code.', 'helix' );
					break;
				case 'incompatible_declaration':
					/* translators: 1: components, 2: symbol */
					$title = sprintf( __( 'Potential conflict: incompatible declaration of %2$s (%1$s)', 'helix' ), implode( ', ', $labels ), $conflict['symbol'] );
					$why   = __( 'A class does not match the parent class or interface it extends. This typically happens when two extensions bundle different versions of the same library.', 'helix' );
					break;
				case 'multi_component_fatal':
					/* translators: %s: components */
					$title = sprintf( __( 'Potential conflict: fatal error involving %s', 'helix' ), implode( __( ' and ', 'helix' ), $labels ) );
					$why   = __( 'The fatal error message references files of more than one extension, which suggests they interact badly.', 'helix' );
					break;
				default:
					$title = $two
						/* translators: 1: components, 2: symbol */
						? sprintf( __( 'Potential conflict: %1$s both declare %2$s', 'helix' ), implode( __( ' and ', 'helix' ), $labels ), $conflict['symbol'] )
						/* translators: 1: component, 2: symbol */
						: sprintf( __( 'Potential conflict: %2$s declared twice (%1$s)', 'helix' ), implode( ', ', $labels ), $conflict['symbol'] );
					$why = __( 'PHP stops with a fatal error when a class, interface or trait name is declared twice; usually two extensions bundle the same library.', 'helix' );
			}
			$severity   = ( 'fatal' === $group['class'] && 'multi_component_fatal' !== $conflict['kind'] ) ? 'high' : 'medium';
			$first      = $conflict['components'][0];
			$list[]     = array(
				'kind'       => $conflict['kind'],
				'symbol'     => $conflict['symbol'],
				'components' => $conflict['components'],
				'confidence' => $conflict['confidence'],
				'count'      => $group['count'],
			);
			$findings[] = $this->finding( 'conflicts_log', $severity, $title )
				->type( 'BUG' )
				->confidence( $conflict['confidence'] )
				->description( $why . ' ' . __( 'Evidence: the log entry below.', 'helix' ) )
				->evidence(
					array(
						'message'    => LogEvidence::shorten( $group['message'] ),
						'file'       => $group['file'],
						'line'       => $group['line'],
						'components' => $conflict['components'],
						'count'      => $group['count'],
						'first_seen' => $group['first_seen'],
						'last_seen'  => $group['last_seen'],
					)
				)
				->occurrences( $group['count'], '' !== $group['first_seen'] ? $group['first_seen'] : null, '' !== $group['last_seen'] ? $group['last_seen'] : null )
				->source( in_array( $first['type'], array( 'plugin', 'theme', 'mu-plugin', 'core' ), true ) ? $first['type'] : 'other', $first['slug'], $group['file'], $group['line'] )
				->fingerprint_parts( array( 'plugins', 'conflict', $conflict['kind'], strtolower( $conflict['symbol'] ), implode( '|', $keys ) ) )
				->recommendation(
					array(
						'what'               => __( 'Two pieces of code collide at runtime.', 'helix' ),
						'why'                => $why,
						'impact'             => 'fatal' === $group['class'] ? __( 'Pages fail with a critical error whenever both are loaded.', 'helix' ) : __( 'Unpredictable behaviour depending on load order.', 'helix' ),
						'how'                => __( 'Update all involved extensions. If the error persists, reproduce it on a staging copy by deactivating one of them at a time, then report it to both developers with the log message. Do not deactivate plugins on the live site without a backup.', 'helix' ),
						'current'            => LogEvidence::shorten( $group['message'] ),
						'where'              => $group['file'] . ( $group['line'] ? ':' . $group['line'] : '' ),
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => $severity,
					)
				);
		}
		$result->data(
			array(
				'groups_scanned' => count( $groups ),
				'conflicts'      => $list,
			)
		);
		if ( ! $findings ) {
			/* translators: %d: count */
			return $result->status( 'pass' )->message( sprintf( _n( 'No conflict evidence in %d grouped log entry.', 'No conflict evidence in %d grouped log entries.', count( $groups ), 'helix' ), count( $groups ) ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d potential conflict found in the error log.', '%d potential conflicts found in the error log.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Composer packages bundled by active extensions in different versions.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_bundled_libraries( ScanContext $ctx ) {
		$result     = $this->result( 'bundled_libraries' );
		$components = array();
		foreach ( $this->plugins( $ctx ) as $row ) {
			if ( $row['active'] && ! $row['single_file'] ) {
				$components[ 'plugin:' . $row['slug'] ] = array(
					'type' => 'plugin',
					'slug' => $row['slug'],
					'name' => $row['name'],
					'dir'  => $row['dir_abs'],
				);
			}
		}
		foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $dir ) {
			$components[ 'theme:' . basename( $dir ) ] = array(
				'type' => 'theme',
				'slug' => basename( $dir ),
				'name' => basename( $dir ),
				'dir'  => $dir,
			);
		}
		$packages = array();
		$scanned  = array();
		$skipped  = array();
		foreach ( $components as $key => $comp ) {
			if ( microtime( true ) > $ctx->deadline() ) {
				$skipped[] = $key;
				continue;
			}
			$file = $comp['dir'] . '/vendor/composer/installed.json';
			if ( ! is_file( $file ) || ! is_readable( $file ) ) {
				continue;
			}
			if ( filesize( $file ) > 4 * MB_IN_BYTES ) {
				$skipped[] = $key;
				continue;
			}
			$json = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! is_array( $json ) ) {
				continue;
			}
			$list      = isset( $json['packages'] ) && is_array( $json['packages'] ) ? $json['packages'] : $json;
			$jetpack   = false;
			$found     = 0;
			$pkg_names = array();
			foreach ( $list as $pkg ) {
				if ( ! is_array( $pkg ) || empty( $pkg['name'] ) || empty( $pkg['version'] ) ) {
					continue;
				}
				$name = strtolower( (string) $pkg['name'] );
				if ( 'automattic/jetpack-autoloader' === $name ) {
					$jetpack = true;
				}
				$type = isset( $pkg['type'] ) ? (string) $pkg['type'] : 'library';
				if ( 0 === strpos( $name, 'composer/' ) || in_array( $type, array( 'composer-plugin', 'metapackage', 'wordpress-plugin', 'wordpress-theme', 'wordpress-muplugin' ), true ) ) {
					continue;
				}
				$pkg_names[ $name ] = ltrim( (string) $pkg['version'], 'vV' );
				++$found;
			}
			foreach ( $pkg_names as $name => $version ) {
				$packages[ $name ][ $key ] = array(
					'version' => $version,
					'jetpack' => $jetpack,
				);
			}
			$scanned[] = array(
				'component' => $key,
				'packages'  => $found,
			);
		}
		$findings  = array();
		$conflicts = array();
		foreach ( $packages as $name => $by_comp ) {
			if ( count( $by_comp ) < 2 ) {
				continue;
			}
			$versions = array_unique( wp_list_pluck( $by_comp, 'version' ) );
			if ( count( $versions ) < 2 ) {
				continue;
			}
			$majors      = array_unique(
				array_map(
					static function ( $v ) {
						return (int) $v;
					},
					$versions
				)
			);
			$all_jetpack = ! in_array( false, wp_list_pluck( $by_comp, 'jetpack' ), true );
			$severity    = $all_jetpack ? 'info' : ( count( $majors ) > 1 ? 'medium' : 'low' );
			$keys        = array_keys( $by_comp );
			sort( $keys );
			$detail = array();
			foreach ( $by_comp as $key => $info ) {
				$detail[] = $components[ $key ]['name'] . ' (' . $info['version'] . ')';
			}
			$conflicts[] = array(
				'package'  => $name,
				'versions' => $by_comp,
			);
			$first       = $components[ $keys[0] ];
			$findings[]  = $this->finding( 'bundled_libraries', $severity, sprintf( /* translators: %s: package */ __( 'Potential conflict: different versions of %s bundled', 'helix' ), $name ) )
				->confidence( 'possible' )
				->description(
					sprintf(
						/* translators: 1: package, 2: list */
						__( 'Several active extensions ship their own copy of the Composer package %1$s in different versions: %2$s. PHP can load only one copy of a class; whichever extension loads first wins, and the other may receive a version it was not built for.', 'helix' ),
						$name,
						implode( ', ', $detail )
					) . ( $all_jetpack ? ' ' . __( 'All of them use the Jetpack Autoloader, which loads the newest version, so the risk is low.', 'helix' ) : '' )
				)
				->evidence(
					array(
						'package'  => $name,
						'versions' => $detail,
					)
				)
				->source( $first['type'], $first['slug'], $first['dir'] . '/vendor/composer/installed.json' )
				->fingerprint_parts( array( 'plugins', 'bundled_libraries', $name, implode( '|', $keys ) ) )
				->recommendation(
					array(
						'what'               => __( 'The same PHP library is bundled in different versions.', 'helix' ),
						'why'                => __( 'Version mismatches between shared libraries are a common cause of "must be compatible with" and "undefined method" fatal errors.', 'helix' ),
						'impact'             => __( 'Errors may appear only in certain requests or after one of the extensions updates.', 'helix' ),
						'how'                => __( 'Keep all involved extensions updated. If you see related errors, report the overlap to the developers (they can prefix their dependencies). No action is needed if no errors occur.', 'helix' ),
						'current'            => implode( ', ', $detail ),
						'where'              => 'vendor/composer/installed.json',
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => $severity,
					)
				);
		}
		$result->data(
			array(
				'scanned'   => $scanned,
				'conflicts' => $conflicts,
			)
		)->limitation( __( 'Only Composer metadata (vendor/composer/installed.json) of active plugins and the active theme is compared. Libraries copied in manually, or prefixed copies, are not compared.', 'helix' ) );
		if ( $skipped ) {
			/* translators: %s: list */
			$result->limitation( sprintf( __( 'Skipped (time or size limit): %s.', 'helix' ), implode( ', ', $skipped ) ) );
		}
		if ( ! $findings ) {
			/* translators: %d: count */
			return $result->status( 'pass' )->message( sprintf( _n( '%d extension with Composer packages checked; no version mismatches.', '%d extensions with Composer packages checked; no version mismatches.', count( $scanned ), 'helix' ), count( $scanned ) ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d library is bundled in different versions.', '%d libraries are bundled in different versions.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Duplicate libraries in the home page HTML.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_duplicate_assets( ScanContext $ctx ) {
		$result   = $this->result( 'duplicate_assets' );
		$response = $ctx->http()->loopback_request( '/' );
		if ( ! $response['ok'] || '' === $response['body'] ) {
			return $result->status( 'skip' )
				/* translators: 1: HTTP code, 2: error */
				->message( sprintf( __( 'The home page could not be fetched (HTTP %1$d %2$s).', 'helix' ), (int) $response['code'], (string) $response['error'] ) )
				->limitation( __( 'Front-end assets are inspected with a loopback request to the home page. The request failed, so duplicates could not be checked.', 'helix' ) );
		}
		$result->limitation( __( 'Only the home page HTML served to a logged-out visitor was inspected. Assets added later by JavaScript, on other pages or for logged-in users are not covered.', 'helix' ) );
		$assets = AssetScanner::parse( $response['body'] );
		$by_lib = array();
		$libs   = array();
		$counts = array(
			'script' => 0,
			'style'  => 0,
		);
		foreach ( $assets as $asset ) {
			++$counts[ $asset['kind'] ];
			$lib = AssetScanner::identify( $asset['url'], $asset['kind'] );
			if ( ! $lib ) {
				continue;
			}
			$source                        = AssetScanner::source_of( $asset['url'] );
			$entry                         = array(
				'kind'    => $asset['kind'],
				'url'     => self::display_url( $asset['url'] ),
				'norm'    => AssetScanner::normalise_url( $asset['url'] ),
				'version' => $lib['version'],
				'source'  => array(
					'type'  => $source['type'],
					'slug'  => $source['slug'],
					'label' => $source['label'],
				),
				'handle'  => preg_replace( '/-(js|css)$/', '', (string) $asset['id'] ),
			);
			$group                         = $lib['lib'] . ':' . $asset['kind'];
			$by_lib[ $group ]['lib']       = $lib;
			$by_lib[ $group ]['kind']      = $asset['kind'];
			$by_lib[ $group ]['entries'][] = $entry;
			$libs[]                        = array(
				'library' => $lib['label'],
				'kind'    => $asset['kind'],
				'version' => $lib['version'],
				'source'  => $source['label'],
				'url'     => $entry['url'],
			);
		}

		$findings = array();
		foreach ( $by_lib as $group => $info ) {
			$entries = $info['entries'];
			if ( count( $entries ) < 2 ) {
				continue;
			}
			$sources  = array();
			$urls     = array();
			$versions = array();
			$dup_url  = false;
			foreach ( $entries as $e ) {
				$sources[ $e['source']['type'] . ':' . $e['source']['slug'] ] = $e['source']['label'];
				if ( isset( $urls[ $e['norm'] ] ) ) {
					$dup_url = true;
				}
				$urls[ $e['norm'] ] = true;
				if ( '' !== $e['version'] ) {
					$versions[ $e['version'] ] = true;
				}
			}
			$multi_source = count( $sources ) >= 2;
			if ( ! $multi_source && ! $dup_url ) {
				// Several files of one library from the same extension (e.g. split builds) are normal.
				continue;
			}
			$lib       = $info['lib'];
			$diff_ver  = count( $versions ) >= 2;
			$kind_text = 'script' === $info['kind'] ? __( 'script', 'helix' ) : __( 'stylesheet', 'helix' );
			if ( $diff_ver || $lib['singleton'] ) {
				$severity = 'medium';
			} else {
				$severity = 'low';
			}
			$confidence = $multi_source ? 'likely' : 'confirmed';
			if ( $diff_ver ) {
				/* translators: 1: library, 2: script/stylesheet */
				$title = sprintf( __( 'Potential conflict: %1$s %2$s loaded in different versions', 'helix' ), $lib['label'], $kind_text );
			} elseif ( $multi_source ) {
				/* translators: 1: library, 2: script/stylesheet */
				$title = sprintf( __( 'Potential conflict: %1$s %2$s loaded by several extensions', 'helix' ), $lib['label'], $kind_text );
			} else {
				/* translators: 1: library, 2: script/stylesheet */
				$title = sprintf( __( '%1$s %2$s is included twice', 'helix' ), $lib['label'], $kind_text );
			}
			$primary = reset( $entries );
			$src     = $primary['source'];
			$src_t   = in_array( $src['type'], array( 'plugin', 'theme', 'mu-plugin', 'core' ), true ) ? $src['type'] : 'other';
			$keys    = array_keys( $sources );
			sort( $keys );
			$list = array();
			foreach ( $entries as $e ) {
				$list[] = array(
					'url'     => $e['url'],
					'version' => $e['version'],
					'source'  => $e['source']['label'],
					'handle'  => $e['handle'],
				);
			}
			$findings[] = $this->finding( 'duplicate_assets', $severity, $title )
				->type( 'PRF' )
				->confidence( $confidence )
				->description(
					sprintf(
						/* translators: 1: library, 2: count, 3: sources */
						__( 'The home page includes %1$s %2$d times, from: %3$s.', 'helix' ),
						$lib['label'],
						count( $entries ),
						implode( ', ', array_values( $sources ) )
					) . ' ' . ( $lib['singleton']
						? __( 'This library keeps global state, so a second copy can replace the first one and break code that was attached to the first copy (for example jQuery plugins or map instances).', 'helix' )
						: __( 'Loading it more than once wastes bandwidth and the copies can override each other\'s styles or behaviour.', 'helix' ) )
				)
				->evidence(
					array(
						'library' => $lib['label'],
						'kind'    => $info['kind'],
						'files'   => $list,
						'page'    => '/',
					)
				)
				->source( $src_t, 'core' === $src_t ? 'wordpress' : $src['slug'] ) // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- component slug.
				->fingerprint_parts( array( 'plugins', 'duplicate_assets', $group, implode( '|', $keys ) ) )
				->recommendation(
					array(
						'what'               => __( 'The same front-end library is loaded more than once.', 'helix' ),
						'why'                => __( 'Duplicate copies, especially in different versions, are a frequent cause of JavaScript errors, broken sliders, popups and forms, and they slow the page down.', 'helix' ),
						'impact'             => __( 'Front-end features may break depending on load order; extra download size for every visitor.', 'helix' ),
						'how'                => __( 'Check the browser console on the home page for errors. If an extension offers a setting to not load its own copy (for example "use the theme\'s version"), enable it; otherwise ask the developer to use the shared WordPress handle (wp_enqueue_script with the core handle) instead of bundling the library.', 'helix' ),
						'current'            => implode( ', ', wp_list_pluck( $list, 'url' ) ),
						'suggested'          => __( 'One copy of each library', 'helix' ),
						'where'              => __( 'Settings of the extensions listed above, or their enqueue code', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => $severity,
					)
				);
		}
		$result->data(
			array(
				'page'      => '/',
				'http_code' => (int) $response['code'],
				'scripts'   => $counts['script'],
				'styles'    => $counts['style'],
				'libraries' => $libs,
			)
		);
		if ( ! $findings ) {
			return $result->status( 'pass' )->message(
				sprintf(
					/* translators: 1: scripts, 2: styles, 3: known libraries */
					__( 'Home page checked (%1$d scripts, %2$d stylesheets, %3$d known library files); no library is loaded twice by different sources.', 'helix' ),
					$counts['script'],
					$counts['style'],
					count( $libs )
				)
			);
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d library is loaded more than once on the home page.', '%d libraries are loaded more than once on the home page.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * URL for display (path only for this site, no query).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	protected static function display_url( $url ) {
		$parts = wp_parse_url( $url );
		$host  = isset( $parts['host'] ) ? $parts['host'] : '';
		$path  = isset( $parts['path'] ) ? $parts['path'] : '';
		$query = array();
		if ( ! empty( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $query );
		}
		$ver = isset( $query['ver'] ) ? '?ver=' . rawurlencode( (string) $query['ver'] ) : '';
		if ( AssetScanner::is_own_host( $host ) ) {
			return $path . $ver;
		}
		return $host . $path . $ver;
	}

	/**
	 * WordPress.org closed / abandoned status, batched.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_wporg_status( ScanContext $ctx ) {
		$result = $this->result( 'wporg_status' );
		if ( ! $ctx->external_allowed() ) {
			return $result->status( 'skip' )
				->message( __( 'External reference checks are turned off.', 'helix' ) )
				->limitation( __( 'Enable "External reference checks" in Settings to compare plugins with WordPress.org (closed plugins, last update date). Only plugin slugs are sent.', 'helix' ) );
		}
		$plugins = $this->plugins( $ctx );
		$slugs   = $ctx->state( 'plugins.wporg_candidates' );
		if ( ! is_array( $slugs ) || 0 === $ctx->cursor( 'wporg_status' ) ) {
			$slugs = array();
			foreach ( $plugins as $row ) {
				// Known not to be on WordPress.org, custom update source, or explicitly opted out.
				if ( false === $row['wporg'] ) {
					continue;
				}
				if ( null === $row['wporg'] && '' !== $row['update_uri'] && false === stripos( $row['update_uri'], 'w.org' ) && false === stripos( $row['update_uri'], 'wordpress.org' ) ) {
					continue;
				}
				if ( $row['single_file'] && null === $row['wporg'] ) {
					continue;
				}
				$slugs[] = $row['slug'];
			}
			$slugs = array_values( array_unique( $slugs ) );
			$ctx->set_state( 'plugins.wporg_candidates', $slugs );
			$ctx->set_state( 'plugins.wporg_summary', array() );
		}
		$cursor  = $ctx->cursor( 'wporg_status' );
		$cache   = get_transient( self::WPORG_TRANSIENT );
		$cache   = is_array( $cache ) ? $cache : array();
		$fresh   = time() - 12 * HOUR_IN_SECONDS;
		$fetched = 0;
		$errors  = 0;
		$batch   = array();
		$total   = count( $slugs );
		while ( $cursor < $total ) {
			$slug = $slugs[ $cursor ];
			if ( ! isset( $cache[ $slug ] ) || (int) $cache[ $slug ]['fetched'] < $fresh ) {
				if ( $fetched >= self::WPORG_BATCH || ( $fetched > 0 && $ctx->time_left() < 1.0 ) ) {
					break;
				}
				$info = self::fetch_wporg( $slug );
				++$fetched;
				if ( null === $info ) {
					++$errors;
				} else {
					$cache[ $slug ] = $info;
				}
			}
			$batch[] = $slug;
			++$cursor;
		}
		$cache = array_slice( $cache, -300, null, true );
		set_transient( self::WPORG_TRANSIENT, $cache, 12 * HOUR_IN_SECONDS );
		$ctx->set_cursor( 'wporg_status', $cursor < $total ? $cursor : 0 );

		// Findings for this batch only (ScanManager merges batches).
		$by_slug = array();
		foreach ( $plugins as $row ) {
			$by_slug[ $row['slug'] ] = $row;
		}
		$summary = (array) $ctx->state( 'plugins.wporg_summary', array() );
		foreach ( $batch as $slug ) {
			if ( ! isset( $cache[ $slug ], $by_slug[ $slug ] ) ) {
				$summary[ $slug ] = array( 'status' => 'unknown' );
				continue;
			}
			$info             = $cache[ $slug ];
			$row              = $by_slug[ $slug ];
			$summary[ $slug ] = array(
				'status'       => ! $info['found'] ? 'not_listed' : ( $info['closed'] ? 'closed' : 'listed' ),
				'last_updated' => $info['last_updated'],
				'version'      => $info['version'],
			);
			if ( ! $info['found'] ) {
				continue;
			}
			if ( $info['closed'] ) {
				$severity = $row['active'] ? 'high' : 'medium';
				$reason   = '' !== $info['reason'] ? $info['reason'] : __( 'not stated', 'helix' );
				$result->finding(
					$this->finding( 'wporg_status', $severity, sprintf( /* translators: %s: plugin name */ __( '%s has been closed on WordPress.org', 'helix' ), $row['name'] ) )
						->type( 'SEC' )
						->confidence( 'likely' )
						->description(
							sprintf(
								/* translators: 1: plugin, 2: date, 3: reason */
								__( 'The WordPress.org plugin directory reports %1$s as closed (since %2$s, reason: %3$s). Closed plugins no longer receive updates through WordPress.org, and closures are often caused by unfixed security issues.', 'helix' ),
								$row['name'],
								'' !== $info['closed_date'] ? $info['closed_date'] : __( 'unknown date', 'helix' ),
								$reason
							)
						)
						->evidence(
							array(
								'slug'        => $slug,
								'active'      => $row['active'],
								'closed_date' => $info['closed_date'],
								'reason'      => $reason,
								'checked_at'  => gmdate( 'Y-m-d H:i:s', (int) $info['fetched'] ),
							)
						)
						->source( 'plugin', $slug, $row['dir_abs'] )
						->fingerprint_parts( array( 'plugins', 'wporg_status', 'closed', $slug ) )
						->recommendation(
							array(
								'what'               => __( 'The plugin was removed from the WordPress.org directory.', 'helix' ),
								'why'                => __( 'You will not get updates or security fixes for it.', 'helix' ),
								'impact'             => __( 'Any unpatched vulnerability stays on the site.', 'helix' ),
								'how'                => __( 'Read the closure notice on the plugin\'s WordPress.org page. Replace the plugin with a maintained alternative and remove it after migrating its settings or content.', 'helix' ),
								'current'            => $row['name'] . ' ' . $row['version'],
								'suggested'          => __( 'A maintained alternative', 'helix' ),
								'where'              => 'https://wordpress.org/plugins/' . rawurlencode( $slug ) . '/',
								'hosting_access'     => false,
								'developer_required' => false,
								'priority'           => $severity,
							)
						)
				);
				continue;
			}
			$ts = '' !== $info['last_updated'] ? strtotime( $info['last_updated'] ) : false;
			if ( $ts && $ts < time() - 2 * YEAR_IN_SECONDS ) {
				$years = floor( ( time() - $ts ) / YEAR_IN_SECONDS );
				$result->finding(
					$this->finding( 'wporg_status', $row['active'] ? 'medium' : 'low', sprintf( /* translators: %s: plugin name */ __( '%s has not been updated in over two years', 'helix' ), $row['name'] ) )
						->confidence( 'possible' )
						->description(
							sprintf(
								/* translators: 1: plugin, 2: date, 3: years */
								__( 'According to WordPress.org, %1$s was last updated on %2$s (about %3$d years ago). It may be abandoned and untested with current WordPress and PHP versions.', 'helix' ),
								$row['name'],
								gmdate( 'Y-m-d', $ts ),
								$years
							)
						)
						->evidence(
							array(
								'slug'         => $slug,
								'last_updated' => gmdate( 'Y-m-d', $ts ),
								'tested'       => $info['tested'],
								'active'       => $row['active'],
							)
						)
						->source( 'plugin', $slug, $row['dir_abs'] )
						->fingerprint_parts( array( 'plugins', 'wporg_status', 'abandoned', $slug ) )
						->recommendation(
							array(
								'what'               => __( 'The plugin shows no development activity for a long time.', 'helix' ),
								'why'                => __( 'Unmaintained plugins do not get security fixes and may break with new WordPress or PHP releases.', 'helix' ),
								'impact'             => __( 'Growing risk of incompatibility and unpatched vulnerabilities.', 'helix' ),
								'how'                => __( 'Check the plugin\'s support forum for activity. Plan to replace it with an actively maintained alternative.', 'helix' ),
								'current'            => gmdate( 'Y-m-d', $ts ),
								'suggested'          => __( 'Updated within the last 12 months', 'helix' ),
								'where'              => 'https://wordpress.org/plugins/' . rawurlencode( $slug ) . '/',
								'hosting_access'     => false,
								'developer_required' => false,
								'priority'           => $row['active'] ? 'medium' : 'low',
							)
						)
				);
			}
		}
		$ctx->set_state( 'plugins.wporg_summary', $summary );
		if ( $errors ) {
			$ctx->set_state( 'plugins.wporg_errors', (int) $ctx->state( 'plugins.wporg_errors', 0 ) + $errors );
		}

		if ( $cursor < $total ) {
			$ctx->again( 'wporg_status' );
			/* translators: 1: done, 2: total */
			return $result->status( 'info' )->message( sprintf( __( 'Checked %1$d of %2$d plugins on WordPress.org…', 'helix' ), $cursor, $total ) );
		}

		$total_errors = (int) $ctx->state( 'plugins.wporg_errors', 0 );
		$ctx->set_state( 'plugins.wporg_errors', null );
		$ctx->set_state( 'plugins.wporg_candidates', null );
		$ctx->set_state( 'plugins.wporg_summary', null );
		$result->data(
			array(
				'checked' => $total,
				'plugins' => $summary,
				'errors'  => $total_errors,
			)
		)->limitation( __( 'Plugins that are not hosted on WordPress.org (premium or custom plugins) cannot be checked this way. Results are cached for 12 hours.', 'helix' ) );
		if ( $total_errors ) {
			/* translators: %d: count */
			$result->limitation( sprintf( _n( '%d WordPress.org request failed; those plugins were not checked.', '%d WordPress.org requests failed; those plugins were not checked.', $total_errors, 'helix' ), $total_errors ) );
		}
		$all = $result->get_findings();
		if ( 0 === $total ) {
			return $result->status( 'na' )->message( __( 'No installed plugin comes from WordPress.org.', 'helix' ) );
		}
		$listed = count(
			array_filter(
				$summary,
				static function ( $s ) {
					return 'not_listed' !== $s['status'] && 'unknown' !== $s['status'];
				}
			)
		);
		// Findings from earlier batches are merged by ScanManager; derive status from all known results.
		$closed    = 0;
		$abandoned = 0;
		foreach ( $summary as $slug => $s ) {
			if ( 'closed' === $s['status'] ) {
				++$closed;
			} elseif ( ! empty( $s['last_updated'] ) && strtotime( $s['last_updated'] ) < time() - 2 * YEAR_IN_SECONDS ) {
				++$abandoned;
			}
		}
		$message = sprintf(
			/* translators: 1: listed count, 2: checked count, 3: closed, 4: abandoned */
			_n( '%1$d of %2$d checked plugin is listed on WordPress.org: %3$d closed, %4$d not updated in over two years.', '%1$d of %2$d checked plugins are listed on WordPress.org: %3$d closed, %4$d not updated in over two years.', $total, 'helix' ),
			$listed,
			$total,
			$closed,
			$abandoned
		);
		$result->message( $message );
		if ( $closed ) {
			return $result->status( 'fail' );
		}
		if ( $abandoned ) {
			return $result->status( 'warn' );
		}
		if ( $all ) {
			return $this->status_from( $result, $all );
		}
		return $result->status( $total_errors && ! $listed ? 'skip' : 'pass' );
	}

	/**
	 * Query WordPress.org for one plugin via plugins_api().
	 *
	 * @param string $slug Slug.
	 * @return array|null Null on network failure.
	 */
	protected static function fetch_wporg( $slug ) {
		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		$raw_body = null;
		$timeout  = static function ( $args, $url ) {
			if ( false !== strpos( (string) $url, 'api.wordpress.org/plugins/info' ) ) {
				$args['timeout'] = 4;
			}
			return $args;
		};
		$capture  = static function ( $response, $args, $url ) use ( &$raw_body ) {
			if ( false !== strpos( (string) $url, 'api.wordpress.org/plugins/info' ) && is_array( $response ) ) {
				$raw_body = wp_remote_retrieve_body( $response );
			}
			return $response;
		};
		add_filter( 'http_request_args', $timeout, 99, 2 );
		add_filter( 'http_response', $capture, 99, 3 );
		$res = plugins_api(
			'plugin_information',
			array(
				'slug'   => $slug,
				'fields' => array(
					'sections'          => false,
					'description'       => false,
					'short_description' => false,
					'tags'              => false,
					'banners'           => false,
					'icons'             => false,
					'screenshots'       => false,
					'contributors'      => false,
					'versions'          => false,
					'ratings'           => false,
					'reviews'           => false,
					'downloadlink'      => false,
					'donate_link'       => false,
					'compatibility'     => false,
					'active_installs'   => true,
					'last_updated'      => true,
					'tested'            => true,
					'requires'          => true,
					'requires_php'      => true,
				),
			)
		);
		remove_filter( 'http_request_args', $timeout, 99 );
		remove_filter( 'http_response', $capture, 99 );

		$info = array(
			'fetched'      => time(),
			'found'        => false,
			'closed'       => false,
			'closed_date'  => '',
			'reason'       => '',
			'last_updated' => '',
			'version'      => '',
			'tested'       => '',
		);
		if ( is_wp_error( $res ) ) {
			$body = is_string( $raw_body ) ? json_decode( $raw_body, true ) : null;
			if ( is_array( $body ) && isset( $body['error'] ) ) {
				if ( 'closed' === $body['error'] || ! empty( $body['closed'] ) ) {
					$info['found']       = true;
					$info['closed']      = true;
					$info['closed_date'] = isset( $body['closed_date'] ) ? sanitize_text_field( (string) $body['closed_date'] ) : '';
					$info['reason']      = isset( $body['reason_text'] ) ? sanitize_text_field( (string) $body['reason_text'] ) : ( isset( $body['reason'] ) ? sanitize_text_field( (string) $body['reason'] ) : '' );
				}
				return $info; // Not found or closed: a definite answer.
			}
			if ( 'closed' === strtolower( trim( $res->get_error_message() ) ) ) {
				$info['found']  = true;
				$info['closed'] = true;
				return $info;
			}
			if ( false !== stripos( $res->get_error_message(), 'not found' ) ) {
				return $info;
			}
			return null;
		}
		$res                  = (object) $res;
		$info['found']        = true;
		$info['last_updated'] = isset( $res->last_updated ) ? sanitize_text_field( (string) $res->last_updated ) : '';
		$info['version']      = isset( $res->version ) ? sanitize_text_field( (string) $res->version ) : '';
		$info['tested']       = isset( $res->tested ) ? sanitize_text_field( (string) $res->tested ) : '';
		return $info;
	}

	/**
	 * Archives and backup copies in the plugins folder.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_stray_files( ScanContext $ctx ) {
		$result  = $this->result( 'stray_files' );
		$entries = self::stray_entries( WP_PLUGIN_DIR );
		$result->data( array( 'entries' => $entries ) );
		if ( ! $entries ) {
			return $result->status( 'pass' )->message( __( 'No archives or backup copies were found in the plugins folder.', 'helix' ) );
		}
		$finding = self::stray_finding( $this, $ctx, 'stray_files', WP_PLUGIN_DIR, plugins_url( '/' ), $entries, 'plugin' );
		return $this->with_findings( $result, array( $finding ) )->message(
			/* translators: %d: count */
			sprintf( _n( '%d archive or backup found in the plugins folder.', '%d archives or backups found in the plugins folder.', count( $entries ), 'helix' ), count( $entries ) )
		);
	}

	/**
	 * Build the stray-files finding (shared with ThemesModule).
	 *
	 * @param Module      $module  Calling module.
	 * @param ScanContext $ctx     Context.
	 * @param string      $check   Check slug.
	 * @param string      $dir     Absolute directory.
	 * @param string      $url     Directory URL.
	 * @param array       $entries Entries.
	 * @param string      $type    plugin|theme.
	 * @return \Helix\Diagnostics\Finding
	 */
	public static function stray_finding( Module $module, ScanContext $ctx, $check, $dir, $url, array $entries, $type ) {
		$local      = Environment::is_local();
		$accessible = array();
		$tested     = 0;
		foreach ( $entries as $entry ) {
			if ( 'backup_dir' === $entry['kind'] || $tested >= 5 || $ctx->time_left() < 0.5 ) {
				continue;
			}
			++$tested;
			$response = $ctx->http()->loopback_request(
				trailingslashit( $url ) . rawurlencode( $entry['name'] ),
				array(
					'method'      => 'HEAD',
					'redirection' => 0,
					'timeout'     => 5,
				)
			);
			if ( 200 === (int) $response['code'] ) {
				$accessible[] = $entry['name'];
			}
		}
		$names    = wp_list_pluck( $entries, 'name' );
		$severity = $local ? 'info' : ( $accessible ? 'medium' : 'low' );
		$where    = Environment::relative_path( $dir ) . '/';
		$finding  = \Helix\Diagnostics\Finding::make( $module->slug(), $severity, 'plugin' === $type ? __( 'Archives or backup copies in the plugins folder', 'helix' ) : __( 'Archives or backup copies in the themes folder', 'helix' ) );
		return $finding
			->type( 'SEC' )
			->confidence( $accessible ? 'confirmed' : 'likely' )
			->description(
				sprintf(
					/* translators: 1: folder, 2: names */
					__( 'The folder %1$s contains archive files or backup copies: %2$s.', 'helix' ),
					$where,
					implode( ', ', $names )
				) . ' ' . ( $accessible
					/* translators: %s: names */
					? sprintf( $local ? __( 'This local server serves these files over HTTP, so a live server with the same files would too: %s.', 'helix' ) : __( 'These files can be downloaded over HTTP: %s.', 'helix' ), implode( ', ', $accessible ) )
					: __( 'Files in this folder are normally reachable from the web, so archives can expose source code and backup copies can keep old, vulnerable code online.', 'helix' ) )
				. ( $local ? ' ' . __( 'This is a local development site, so nothing is publicly reachable now; make sure these files are not deployed to the live site.', 'helix' ) : '' )
			)
			->evidence(
				array(
					'folder'     => $where,
					'entries'    => $entries,
					'accessible' => $accessible,
				)
			)
			->source( $type, '', $dir )
			->fingerprint_parts( array( 'plugin' === $type ? 'plugins' : 'themes', $check, 'stray' ) )
			->recommendation(
				array(
					'what'               => __( 'Archive files or backup copies stored inside a public code folder.', 'helix' ),
					'why'                => __( 'Anyone who guesses the file name can download archives, and backup copies of plugins or themes are never updated.', 'helix' ),
					'impact'             => __( 'Source code disclosure; outdated code with possible vulnerabilities stays reachable.', 'helix' ),
					'how'                => __( 'Move archives and backup folders outside the web root (or into your backup system) and remove them from this folder.', 'helix' ),
					'current'            => implode( ', ', $names ),
					'suggested'          => __( 'Only real, installed extensions in this folder', 'helix' ),
					'where'              => $where,
					'hosting_access'     => true,
					'developer_required' => false,
					'priority'           => $severity,
				)
			);
	}
}
