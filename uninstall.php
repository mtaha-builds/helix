<?php
/**
 * Uninstall: removes Helix data only when "Delete data on uninstall" is enabled.
 *
 * @package Helix
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove data of the current site if its setting allows it.
 *
 * @return void
 */
function helix_uninstall_site() {
	global $wpdb;

	$settings = get_option( 'helix_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		// Data is kept; only scheduled events are cleared.
		helix_uninstall_clear_cron();
		return;
	}

	// Let components remove their own files (e.g. generated reports).
	foreach ( array( '\Helix\Reports\ReportManager', '\Helix\Monitoring\Monitor' ) as $class ) {
		if ( class_exists( $class ) && method_exists( $class, 'uninstall' ) ) {
			try {
				$method = new ReflectionMethod( $class, 'uninstall' );
				if ( $method->isStatic() ) {
					call_user_func( array( $class, 'uninstall' ) );
				}
			} catch ( Throwable $e ) {
				// Continue removing the remaining data.
				unset( $e );
			}
		}
	}

	// Core tables plus every feature table: all of them are {prefix}hlx_*.
	$tables = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'hlx_' ) . '%' ) );
	foreach ( $tables as $table ) {
		if ( 0 !== strpos( (string) $table, $wpdb->prefix . 'hlx_' ) || ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table ) ) {
			continue;
		}
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	$like_options = array(
		$wpdb->esc_like( 'helix_' ) . '%',
		$wpdb->esc_like( '_transient_helix_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_helix_' ) . '%',
	);
	foreach ( $like_options as $like ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	helix_uninstall_remove_upload_dirs();
	helix_uninstall_clear_cron();
	wp_cache_flush();
}

/**
 * Remove Helix's own folders in uploads (helix-backups, helix-update-backups, helix-agency).
 * Only fixed folder names directly inside uploads; links are never followed.
 *
 * @return void
 */
function helix_uninstall_remove_upload_dirs() {
	$up = wp_upload_dir( null, false );
	if ( ! empty( $up['error'] ) || empty( $up['basedir'] ) ) {
		return;
	}
	$root = realpath( $up['basedir'] );
	if ( ! $root ) {
		return;
	}
	foreach ( array( 'helix-backups', 'helix-update-backups', 'helix-agency' ) as $name ) {
		$dir = $root . DIRECTORY_SEPARATOR . $name;
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			continue;
		}
		$real = realpath( $dir );
		if ( ! $real || 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) {
			continue;
		}
		try {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $real, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $f ) {
				if ( $f->isLink() ) {
					@unlink( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				} elseif ( $f->isDir() ) {
					@rmdir( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				} else {
					@unlink( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
			@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		} catch ( Exception $e ) {
			unset( $e );
		}
	}
}

/**
 * Unschedule every helix_* cron hook.
 *
 * @return void
 */
function helix_uninstall_clear_cron() {
	$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
	$hooks = array();
	foreach ( (array) $crons as $events ) {
		foreach ( (array) $events as $hook => $unused ) {
			if ( 0 === strpos( (string) $hook, 'helix_' ) ) {
				$hooks[ $hook ] = true;
			}
		}
	}
	foreach ( array_keys( $hooks ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
}

$helix_autoloader = __DIR__ . '/includes/Autoloader.php';
if ( is_readable( $helix_autoloader ) ) {
	foreach ( array(
		'HELIX_VERSION'    => '2.0.0',
		'HELIX_DB_VERSION' => '3',
		'HELIX_FILE'       => __DIR__ . '/helix.php',
		'HELIX_DIR'        => plugin_dir_path( __FILE__ ),
		'HELIX_URL'        => plugin_dir_url( __FILE__ ),
		'HELIX_PREFIX'     => 'HLX',
	) as $helix_const => $helix_value ) {
		if ( ! defined( $helix_const ) ) {
			define( $helix_const, $helix_value );
		}
	}
	require_once $helix_autoloader;
	\Helix\Autoloader::register();
}

global $wpdb;

if ( is_multisite() ) {
	// Read the main site's choice first: the loop below deletes the per-site options.
	switch_to_blog( (int) get_main_site_id() );
	$helix_main = get_option( 'helix_settings', array() );
	restore_current_blog();
	$helix_delete_network = is_array( $helix_main ) && ! empty( $helix_main['delete_data_on_uninstall'] );

	$helix_offset = 0;
	do {
		$helix_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $helix_offset,
			)
		);
		foreach ( $helix_ids as $helix_id ) {
			switch_to_blog( (int) $helix_id );
			helix_uninstall_site();
			restore_current_blog();
		}
		$helix_offset += 100;
		$helix_batch   = count( $helix_ids );
	} while ( 100 === $helix_batch );

	// Network-level data goes only when the main site opted in.
	if ( $helix_delete_network ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( 'helix_' ) . '%', $wpdb->esc_like( '_site_transient_helix_' ) . '%', $wpdb->esc_like( '_site_transient_timeout_helix_' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
} else {
	helix_uninstall_site();
}
