<?php
/**
 * Resumable file listing and ZIP packing (parts of ~50 MB).
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Entries are stored as "<root>/<relative path>" where root is uploads, themes, plugins or
 * mu-plugins, so a restore maps them onto the current site's folders even when they moved.
 */
final class FileZip {

	const ROOTS = array( 'uploads', 'themes', 'plugins', 'mu-plugins' );

	/**
	 * Files bigger than this are skipped (listed in the manifest).
	 */
	const MAX_FILE = 2147483648;

	/**
	 * Extensions stored without compression (already compressed).
	 */
	const STORE_EXT = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp4', 'm4v', 'mov', 'webm', 'mp3', 'm4a', 'ogg', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'woff', 'woff2', 'pdf' );

	/**
	 * Absolute directory of a root on this site ('' when unknown).
	 *
	 * @param string $root Root.
	 * @return string
	 */
	public static function root_dir( $root ) {
		switch ( $root ) {
			case 'uploads':
				return Storage::uploads_dir();
			case 'themes':
				return wp_normalize_path( untrailingslashit( get_theme_root() ) );
			case 'plugins':
				return wp_normalize_path( untrailingslashit( WP_PLUGIN_DIR ) );
			case 'mu-plugins':
				return defined( 'WPMU_PLUGIN_DIR' ) ? wp_normalize_path( untrailingslashit( WPMU_PLUGIN_DIR ) ) : '';
		}
		return '';
	}

	/**
	 * Built-in exclusions (always applied): Helix's own working folders.
	 *
	 * @return string[]
	 */
	public static function builtin_excludes() {
		return array( 'uploads/helix-backups*', 'uploads/helix-*' );
	}

	/**
	 * Default user exclusions (other backup plugins, caches, VCS).
	 *
	 * @return string
	 */
	public static function default_excludes() {
		return implode(
			"\n",
			array(
				'uploads/cache',
				'uploads/backup*',
				'uploads/updraft',
				'uploads/ai1wm-backups',
				'uploads/wpvivid*',
				'uploads/backwpup-*',
				'uploads/backups-dup-*',
				'uploads/wp-migrate-db',
				'*/node_modules',
				'*/.git',
				'*.log',
			)
		);
	}

	/**
	 * Parse an exclusions text into patterns.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function patterns( $text ) {
		$out = self::builtin_excludes();
		foreach ( preg_split( '/[\r\n,]+/', (string) $text ) as $line ) {
			$line = trim( str_replace( '\\', '/', $line ), " \t/" );
			if ( '' !== $line && false === strpos( $line, '..' ) ) {
				$out[] = $line;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Whether a "root/rel" path is excluded.
	 *
	 * @param string   $path     Path.
	 * @param string[] $patterns Patterns.
	 * @return bool
	 */
	public static function excluded( $path, array $patterns ) {
		foreach ( $patterns as $p ) {
			if ( $path === $p || 0 === strpos( $path, $p . '/' ) || fnmatch( $p, $path ) || fnmatch( $p, basename( $path ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * New scan cursor.
	 *
	 * @param string[] $roots    Roots.
	 * @param string   $excludes Exclusions text.
	 * @return array
	 */
	public static function cursor( array $roots, $excludes ) {
		$queue = array();
		foreach ( $roots as $r ) {
			if ( in_array( $r, self::ROOTS, true ) && '' !== self::root_dir( $r ) && is_dir( self::root_dir( $r ) ) ) {
				$queue[] = $r;
			}
		}
		return array(
			'queue'    => $queue,
			'patterns' => self::patterns( $excludes ),
			'count'    => 0,
			'bytes'    => 0,
			'skipped'  => array(),
			// Zip phase.
			'loff'     => 0,
			'part'     => 1,
			'pbytes'   => 0,
			'pstart'   => 0,
			'retry'    => 0,
			'zipped'   => 0,
			'entries'  => array(),
		);
	}

	/**
	 * Absolute path of a "root/rel" entry.
	 *
	 * @param string $entry Entry.
	 * @return string
	 */
	public static function abs( $entry ) {
		$slash = strpos( $entry, '/' );
		$root  = false === $slash ? $entry : substr( $entry, 0, $slash );
		$rel   = false === $slash ? '' : substr( $entry, $slash + 1 );
		$base  = self::root_dir( $root );
		return '' === $base ? '' : ( '' === $rel ? $base : $base . '/' . $rel );
	}

	/**
	 * List files into files.list (breadth first, resumable).
	 *
	 * @param array  $c        Cursor (by reference).
	 * @param string $dir      Archive dir.
	 * @param float  $deadline Deadline.
	 * @return bool Done.
	 */
	public static function scan_step( array &$c, $dir, $deadline ) {
		$list  = $dir . '/files.list';
		$lines = '';
		while ( ! empty( $c['queue'] ) && microtime( true ) < $deadline ) {
			$entry = array_shift( $c['queue'] );
			$abs   = self::abs( $entry );
			$items = '' !== $abs ? @scandir( $abs ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $items ) {
				$c['skipped'][] = array( $entry, 'unreadable folder' );
				continue;
			}
			foreach ( $items as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$child = $entry . '/' . $name;
				if ( self::excluded( $child, $c['patterns'] ) ) {
					continue;
				}
				$path = $abs . '/' . $name;
				if ( is_link( $path ) ) {
					continue; // No symlinks: avoids loops and files outside the site.
				}
				if ( is_dir( $path ) ) {
					$c['queue'][] = $child;
					continue;
				}
				$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( ! is_readable( $path ) ) {
					if ( count( $c['skipped'] ) < 200 ) {
						$c['skipped'][] = array( $child, 'unreadable' );
					}
					continue;
				}
				if ( $size > self::MAX_FILE ) {
					if ( count( $c['skipped'] ) < 200 ) {
						$c['skipped'][] = array( $child, 'larger than 2 GB' );
					}
					continue;
				}
				$lines .= str_replace( array( "\n", "\t" ), '', $child ) . "\t" . $size . "\n";
				++$c['count'];
				$c['bytes'] += $size;
			}
			if ( strlen( $lines ) > 262144 ) {
				file_put_contents( $list, $lines, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$lines = '';
			}
		}
		if ( '' !== $lines ) {
			file_put_contents( $list, $lines, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( empty( $c['queue'] ) && ! file_exists( $list ) ) {
			file_put_contents( $list, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return empty( $c['queue'] );
	}

	/**
	 * Part file name.
	 *
	 * @param int $n Part.
	 * @return string
	 */
	public static function part_name( $n ) {
		return sprintf( 'files-%03d.zip', (int) $n );
	}

	/**
	 * Pack listed files into ZIP parts until the deadline. Returns true when all are packed.
	 *
	 * @param array  $c         Cursor (by reference).
	 * @param string $dir       Archive dir.
	 * @param int    $part_size Part size (bytes).
	 * @param float  $deadline  Deadline.
	 * @return bool|\WP_Error
	 */
	public static function zip_step( array &$c, $dir, $part_size, $deadline ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'helix_backup_zip', __( 'The PHP zip extension is not installed, so files cannot be backed up. The database can still be backed up.', 'helix' ) );
		}
		$list = $dir . '/files.list';
		$fh   = fopen( $list, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return new \WP_Error( 'helix_backup_list', __( 'The file list of this backup is missing.', 'helix' ) );
		}
		fseek( $fh, (int) $c['loff'] );
		$path  = $dir . '/' . self::part_name( $c['part'] );
		$zip   = new \ZipArchive();
		$fresh = ! file_exists( $path );
		if ( true !== $zip->open( $path, \ZipArchive::CREATE ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new \WP_Error( 'helix_backup_zip', __( 'Could not create the ZIP file. Check free disk space.', 'helix' ) );
		}
		if ( $fresh ) {
			$c['pstart'] = (int) $c['loff'];
			$c['entries'][ $c['part'] ] = 0;
		}
		$tick_bytes = 0;
		// Leave time for close(), which compresses and writes the archive; always make some progress.
		$remaining  = max( 0.0, $deadline - microtime( true ) );
		$stop_at    = microtime( true ) + max( 1.0, min( $remaining - 5.0, $remaining * 0.6 ) );
		$eof        = false;
		while ( microtime( true ) < $stop_at ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				$eof = true;
				break;
			}
			$c['loff'] = ftell( $fh );
			$parts     = explode( "\t", rtrim( $line, "\n" ) );
			$entry     = $parts[0];
			$size      = isset( $parts[1] ) ? (int) $parts[1] : 0;
			$abs       = self::abs( $entry );
			if ( '' === $abs || ! is_file( $abs ) || ! is_readable( $abs ) ) {
				continue; // Deleted since the scan.
			}
			if ( $size < 1048576 ) {
				$data = @file_get_contents( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( false === $data ) {
					continue;
				}
				$zip->addFromString( $entry, $data );
			} else {
				$zip->addFile( $abs, $entry );
			}
			$ext = strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) );
			if ( in_array( $ext, self::STORE_EXT, true ) && method_exists( $zip, 'setCompressionName' ) ) {
				$zip->setCompressionName( $entry, \ZipArchive::CM_STORE );
			}
			++$c['entries'][ $c['part'] ];
			++$c['zipped'];
			$c['pbytes'] += $size;
			$tick_bytes  += $size;
			if ( $c['pbytes'] >= $part_size || $tick_bytes >= 67108864 ) {
				break;
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! $zip->close() ) {
			// A file changed while it was packed: rebuild this part once from its first file.
			wp_delete_file( $path );
			$c['loff']    = (int) $c['pstart'];
			$c['zipped'] -= (int) $c['entries'][ $c['part'] ];
			$c['pbytes']  = 0;
			++$c['retry'];
			if ( $c['retry'] > 3 ) {
				return new \WP_Error( 'helix_backup_zip', __( 'Writing the ZIP file failed several times. Files may be changing while the backup runs, or the disk is full.', 'helix' ) );
			}
			return false;
		}
		if ( $c['pbytes'] >= $part_size && ! $eof ) {
			++$c['part'];
			$c['pbytes'] = 0;
			$c['retry']  = 0;
		}
		if ( $eof && 0 === (int) $c['entries'][ $c['part'] ] && file_exists( $path ) && 0 === (int) filesize( $path ) ) {
			wp_delete_file( $path );
		}
		return $eof;
	}
}
