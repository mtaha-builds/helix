<?php
/**
 * Uninstall clean-up for the speed toolkit (called from uninstall.php).
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

defined( 'ABSPATH' ) || exit;

/**
 * The drop-in and cached pages are always removed (they would otherwise keep serving pages).
 * Generated files in uploads/helix-speed are removed only when the owner chose to delete data;
 * image originals are part of that folder, so "Restore all" should be used first if wanted.
 */
final class Uninstall {

	/**
	 * Run.
	 *
	 * @param bool $delete_data Whether "Delete data on uninstall" is on.
	 * @return void
	 */
	public static function run( $delete_data ) {
		$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( is_readable( $dropin ) && false !== strpos( (string) file_get_contents( $dropin, false, null, 0, 400 ), PageCache::DROPIN_MARK ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			@unlink( $dropin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		self::rm( WP_CONTENT_DIR . '/cache/helix' );
		if ( $delete_data ) {
			$up = wp_get_upload_dir();
			self::rm( $up['basedir'] . '/helix-speed' );
		}
	}

	/**
	 * Recursive delete (no symlinks followed).
	 *
	 * @param string $dir Dir.
	 * @return void
	 */
	private static function rm( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item || ! is_string( $item ) ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::rm( $path );
			} else {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
