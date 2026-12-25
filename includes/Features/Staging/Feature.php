<?php
/**
 * Staging site: one-click copy of the site in a sub-folder, push to live, undo, delete.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

use Helix\Core\Jobs;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Nothing is created until an administrator turns on "Allow Helix to create staging copies"
 * and starts a copy. Disabled on WordPress.com (built-in staging), on multisite, when files are
 * not writable, and inside a staging copy itself.
 */
class Feature extends BaseFeature {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'staging';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Staging site', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Make a private copy of the site to test changes, then push what you choose back to live, with a backup and undo.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return Ops::defaults();
	}

	/**
	 * Hooks: jobs and REST only. Nothing runs on public pages.
	 *
	 * @return void
	 */
	public function register(): void {
		Jobs::register( Ops::JOB_BUILD, array( Builder::class, 'handle' ) );
		Jobs::register( Ops::JOB_PLAN, array( Pusher::class, 'plan' ) );
		Jobs::register( Ops::JOB_PUSH, array( Pusher::class, 'push' ) );
		Jobs::register( Ops::JOB_UNDO, array( Pusher::class, 'undo' ) );
		Jobs::register( Ops::JOB_REMOVE, array( Remover::class, 'handle' ) );
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
	}

	/**
	 * Modules joining the main scan.
	 *
	 * @return array
	 */
	public function modules(): array {
		return defined( 'HELIX_STAGING' ) ? array() : array( new Module() );
	}

	/**
	 * Uninstall with "Delete data on uninstall" on: remove every staging copy Helix made (its
	 * hlxstg tables and marked folder), push backups and leftover temp tables. Time-boxed; a
	 * folder too big to finish is reported in the PHP error log and left for manual removal.
	 *
	 * @return void
	 */
	public static function uninstall() {
		global $wpdb;
		$deadline = microtime( true ) + 20;
		foreach ( Registry::sites() as $site ) {
			if ( ! empty( $site['prefix'] ) ) {
				Database::drop_prefix( $site['prefix'] );
			}
			if ( ! empty( $site['dir'] ) && is_dir( $site['dir'] ) && Remover::owns_folder( $site ) ) {
				$r = Files::delete_tree( $site['dir'], array(), $deadline );
				if ( empty( $r['done'] ) && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
					error_log( 'Helix uninstall: staging folder not fully removed: ' . $site['dir'] ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
			}
		}
		$tables = (array) $wpdb->get_col( "SHOW TABLES LIKE 'hlx%'" );
		foreach ( $tables as $t ) {
			if ( preg_match( '/^(hlx(?:stg|tmp|bak|old)\d{1,2}_)/', (string) $t, $m ) ) {
				Database::drop_prefix( $m[1] );
			}
		}
		$root = Preflight::root();
		if ( is_dir( $root ) && array( 'index.php' ) === array_values( array_diff( (array) scandir( $root ), array( '.', '..' ) ) ) ) {
			wp_delete_file( $root . '/index.php' );
			@rmdir( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/**
	 * Knowledge entries.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return Knowledge::entries();
	}
}
