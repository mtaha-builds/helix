<?php
/**
 * Pre-update zip backups in uploads/helix-update-backups/<random>/ (web access denied).
 *
 * @package Helix
 */

namespace Helix\Features\SafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Zip a plugin/theme folder, restore it, prune old backups.
 */
final class Backups {

	/**
	 * Base folder name inside uploads.
	 */
	const DIR = 'helix-update-backups';

	/**
	 * Refuse to back up folders larger than this (bytes).
	 */
	const MAX_BYTES = 262144000; // 250 MB.

	/**
	 * Base path (created + protected on demand).
	 *
	 * @return string|\WP_Error
	 */
	public static function base() {
		$up = wp_upload_dir( null, false );
		if ( ! empty( $up['error'] ) ) {
			return new \WP_Error( 'helix_uploads', (string) $up['error'] );
		}
		$base = trailingslashit( $up['basedir'] ) . self::DIR;
		if ( ! is_dir( $base ) && ! wp_mkdir_p( $base ) ) {
			return new \WP_Error( 'helix_backup_dir', __( 'Could not create the backup folder in uploads.', 'helix' ) );
		}
		self::protect( $base );
		return $base;
	}

	/**
	 * Deny web access (Apache, IIS) + empty index.
	 *
	 * @param string $dir Dir.
	 * @return void
	 */
	private static function protect( $dir ) {
		$files = array(
			'.htaccess'  => "# Helix update backups: no direct access.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $body ) {
			$path = trailingslashit( $dir ) . $name;
			if ( ! file_exists( $path ) ) {
				file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * Source path for a component.
	 *
	 * @param string $kind   plugin|theme.
	 * @param string $target Plugin file or stylesheet.
	 * @return string Absolute path (folder, or file for single-file plugins).
	 */
	public static function source( $kind, $target ) {
		if ( 'theme' === $kind ) {
			return trailingslashit( get_theme_root( $target ) ) . $target;
		}
		$dir = dirname( $target );
		return '.' === $dir ? WP_PLUGIN_DIR . '/' . $target : WP_PLUGIN_DIR . '/' . $dir;
	}

	/**
	 * Create a zip of a component.
	 *
	 * @param string $kind   plugin|theme.
	 * @param string $target Target.
	 * @param string $label  File label (slug-version).
	 * @return array|\WP_Error dir, file, bytes, files.
	 */
	public static function create( $kind, $target, $label ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'helix_no_zip', __( 'The ZipArchive PHP extension is missing, so no backup can be made. Helix will not update without a backup.', 'helix' ) );
		}
		$src = self::source( $kind, $target );
		if ( ! file_exists( $src ) ) {
			return new \WP_Error( 'helix_backup_source', __( 'The component folder was not found.', 'helix' ) );
		}
		$base = self::base();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$id  = strtolower( wp_generate_password( 16, false, false ) );
		$dir = $base . '/' . $id;
		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'helix_backup_dir', __( 'Could not create the backup folder.', 'helix' ) );
		}
		self::protect( $dir );
		$file  = $dir . '/' . sanitize_file_name( $label ) . '.zip';
		$zip   = new \ZipArchive();
		$open  = $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		$bytes = 0;
		$count = 0;
		if ( true !== $open ) {
			return new \WP_Error( 'helix_backup_zip', __( 'Could not create the zip file.', 'helix' ) );
		}
		$root = basename( $src );
		if ( is_file( $src ) ) {
			$zip->addFile( $src, $root );
			$bytes = (int) filesize( $src );
			$count = 1;
		} else {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
			foreach ( $it as $f ) {
				$rel = $root . '/' . str_replace( '\\', '/', substr( $f->getPathname(), strlen( $src ) + 1 ) );
				if ( $f->isLink() ) {
					continue;
				}
				if ( $f->isDir() ) {
					$zip->addEmptyDir( $rel );
					continue;
				}
				$bytes += (int) $f->getSize();
				++$count;
				if ( $bytes > self::MAX_BYTES ) {
					$zip->close();
					self::remove( $id );
					return new \WP_Error( 'helix_backup_size', __( 'The component is larger than 250 MB; Helix does not back up folders that large. Use your host backup instead.', 'helix' ) );
				}
				$zip->addFile( $f->getPathname(), $rel );
			}
		}
		if ( ! $zip->close() || ! file_exists( $file ) ) {
			self::remove( $id );
			return new \WP_Error( 'helix_backup_zip', __( 'Writing the zip file failed (disk full or no permission?).', 'helix' ) );
		}
		$meta = array(
			'kind'       => $kind,
			'target'     => $target,
			'label'      => $label,
			'file'       => basename( $file ),
			'bytes'      => $bytes,
			'files'      => $count,
			'zip_bytes'  => (int) filesize( $file ),
			'single'     => is_file( $src ),
			'created_at' => gmdate( 'c' ),
		);
		file_put_contents( $dir . '/backup.json', wp_json_encode( $meta ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return array_merge( $meta, array( 'id' => $id ) );
	}

	/**
	 * Restore a component from a backup (staged extract, swap, put the old copy back on failure).
	 *
	 * @param string $id Backup id.
	 * @return true|\WP_Error
	 */
	public static function restore( $id ) {
		$id   = preg_replace( '/[^a-z0-9]/', '', (string) $id );
		$base = self::base();
		if ( is_wp_error( $base ) || '' === $id ) {
			return new \WP_Error( 'helix_backup_missing', __( 'Backup not found.', 'helix' ) );
		}
		$dir  = $base . '/' . $id;
		$meta = json_decode( (string) @file_get_contents( $dir . '/backup.json' ), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $meta ) || empty( $meta['file'] ) || ! file_exists( $dir . '/' . $meta['file'] ) ) {
			return new \WP_Error( 'helix_backup_missing', __( 'The backup zip is missing.', 'helix' ) );
		}
		// The metadata file lives in uploads: never trust it to point outside plugins/themes.
		$kind   = isset( $meta['kind'] ) ? (string) $meta['kind'] : '';
		$target = isset( $meta['target'] ) ? (string) $meta['target'] : '';
		if ( basename( (string) $meta['file'] ) !== (string) $meta['file'] || ! in_array( $kind, array( 'plugin', 'theme' ), true ) || '' === $target || false !== strpos( $target, '..' ) || false !== strpos( $target, '\\' ) || '/' === $target[0] || preg_match( '/^[a-z]:/i', $target ) ) {
			return new \WP_Error( 'helix_backup_zip', __( 'The backup metadata is not valid.', 'helix' ) );
		}
		if ( 'theme' === $kind && false !== strpos( $target, '/' ) ) {
			return new \WP_Error( 'helix_backup_zip', __( 'The backup metadata is not valid.', 'helix' ) );
		}
		$stage = $dir . '/restore-' . time();
		$zip   = new \ZipArchive();
		if ( true !== $zip->open( $dir . '/' . $meta['file'] ) ) {
			return new \WP_Error( 'helix_backup_zip', __( 'The backup zip could not be opened.', 'helix' ) );
		}
		// Reject path traversal.
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( false !== strpos( $name, '..' ) || '/' === substr( $name, 0, 1 ) || preg_match( '/^[a-z]:/i', $name ) ) {
				$zip->close();
				return new \WP_Error( 'helix_backup_zip', __( 'The backup zip contains unsafe paths.', 'helix' ) );
			}
		}
		wp_mkdir_p( $stage );
		$ok = $zip->extractTo( $stage );
		$zip->close();
		$src = self::source( $meta['kind'], $meta['target'] );
		$new = $stage . '/' . basename( $src );
		if ( ! $ok || ! file_exists( $new ) ) {
			self::rrmdir( $stage );
			return new \WP_Error( 'helix_restore_extract', __( 'Extracting the backup failed.', 'helix' ) );
		}
		$old = $stage . '/replaced-' . basename( $src );
		if ( file_exists( $src ) && ! @rename( $src, $old ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			self::rrmdir( $stage );
			return new \WP_Error( 'helix_restore_move', __( 'Could not move the current version aside. Nothing was changed.', 'helix' ) );
		}
		if ( ! @rename( $new, $src ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( file_exists( $old ) ) {
				@rename( $old, $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			self::rrmdir( $stage );
			return new \WP_Error( 'helix_restore_move', __( 'Could not put the backup in place; the current version was kept.', 'helix' ) );
		}
		self::rrmdir( $stage );
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( 'plugin' === $meta['kind'] ) {
			wp_clean_plugins_cache( true );
		} else {
			wp_clean_themes_cache( true );
		}
		return true;
	}

	/**
	 * Whether a backup still exists.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public static function exists( $id ) {
		$id   = preg_replace( '/[^a-z0-9]/', '', (string) $id );
		$base = self::base();
		return ! is_wp_error( $base ) && '' !== $id && file_exists( $base . '/' . $id . '/backup.json' );
	}

	/**
	 * Delete one backup folder (own folders only).
	 *
	 * @param string $id Id.
	 * @return void
	 */
	public static function remove( $id ) {
		$id   = preg_replace( '/[^a-z0-9]/', '', (string) $id );
		$base = self::base();
		if ( is_wp_error( $base ) || '' === $id || ! is_dir( $base . '/' . $id ) ) {
			return;
		}
		self::rrmdir( $base . '/' . $id );
	}

	/**
	 * Keep the newest N backups.
	 *
	 * @param int $keep Keep.
	 * @return void
	 */
	public static function prune( $keep ) {
		$base = self::base();
		if ( is_wp_error( $base ) ) {
			return;
		}
		$dirs = glob( $base . '/*/backup.json' );
		if ( ! $dirs || count( $dirs ) <= $keep ) {
			return;
		}
		usort(
			$dirs,
			static function ( $a, $b ) {
				return filemtime( $b ) - filemtime( $a );
			}
		);
		foreach ( array_slice( $dirs, $keep ) as $json ) {
			self::remove( basename( dirname( $json ) ) );
		}
	}

	/**
	 * Recursive delete limited to the backup base folder.
	 *
	 * @param string $dir Dir.
	 * @return void
	 */
	private static function rrmdir( $dir ) {
		$base = self::base();
		if ( is_wp_error( $base ) ) {
			return;
		}
		$real = realpath( $dir );
		$root = realpath( $base );
		if ( ! $real || ! $root || 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) {
			return;
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $real, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			if ( $f->isDir() && ! $f->isLink() ) {
				@rmdir( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				@unlink( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
