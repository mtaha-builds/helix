<?php
/**
 * File walking, copying, comparing and deleting in time-boxed steps.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- direct, resumable file work in folders Helix owns or was asked to copy.

/**
 * Paths are relative to a site root ("wp-content/themes/x/style.css"), always with "/".
 */
final class Files {

	/**
	 * Push areas => folder relative to the site root.
	 */
	const AREAS = array(
		'themes'     => 'wp-content/themes',
		'plugins'    => 'wp-content/plugins',
		'mu-plugins' => 'wp-content/mu-plugins',
		'uploads'    => 'wp-content/uploads',
		'languages'  => 'wp-content/languages',
	);

	/**
	 * Deepest folder level followed (guards against link loops).
	 */
	const MAX_DEPTH = 40;

	/**
	 * Write deny files into a directory (Apache, IIS, plus an empty index.php).
	 *
	 * @param string $dir Directory.
	 * @return void
	 */
	public static function protect( $dir ) {
		$files = array(
			'.htaccess'  => "# Helix staging data: no direct access.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $body ) {
			if ( is_dir( $dir ) && ! file_exists( $dir . '/' . $name ) ) {
				@file_put_contents( $dir . '/' . $name, $body );
			}
		}
	}

	/**
	 * Whether a relative path is left out of a staging copy.
	 *
	 * @param string $rel             Relative path.
	 * @param bool   $is_dir          Directory.
	 * @param bool   $include_uploads Copy uploads.
	 * @return bool
	 */
	public static function skip_for_copy( $rel, $is_dir, $include_uploads = true ) {
		$rel   = ltrim( (string) $rel, '/' );
		$lower = strtolower( $rel );
		$base  = basename( $lower );
		if ( substr_count( $rel, '/' ) > self::MAX_DEPTH || false !== strpos( $rel, "\n" ) || false !== strpos( $rel, "\t" ) ) {
			return true;
		}
		if ( $is_dir ) {
			if ( in_array( $base, array( '.git', '.svn', '.hg', 'node_modules', '.idea', '.vscode' ), true ) ) {
				return true;
			}
			if ( false === strpos( $lower, '/' ) ) {
				// Only WordPress itself is copied from the root; other apps in sub-folders are not.
				return ! in_array( $lower, array( 'wp-admin', 'wp-includes', 'wp-content' ), true );
			}
			$never = array(
				'wp-content/cache',
				'wp-content/upgrade',
				'wp-content/upgrade-temp-backup',
				'wp-content/updraft',
				'wp-content/ai1wm-backups',
				'wp-content/backups-dup-lite',
				'wp-content/backups-dup-pro',
				'wp-content/backup-db',
				'wp-content/backupwordpress',
				'wp-content/wpvividbackups',
				'wp-content/litespeed',
				'wp-content/et-cache',
				'wp-content/wflogs',
			);
			if ( in_array( $lower, $never, true ) ) {
				return true;
			}
			if ( ! $include_uploads && 'wp-content/uploads' === $lower ) {
				return true;
			}
			if ( 0 === strpos( $lower, 'wp-content/uploads/helix-' ) || 0 === strpos( $lower, 'wp-content/uploads/backwpup' ) || 0 === strpos( $lower, 'wp-content/uploads/cache' ) ) {
				return true;
			}
			return false;
		}
		if ( false === strpos( $lower, '/' ) ) {
			return in_array( $base, array( 'wp-config.php', '.htaccess', '.user.ini', 'php.ini', 'wordfence-waf.php', 'error_log', 'debug.log', '.maintenance', 'index.php' ), true );
		}
		if ( in_array( $lower, array( 'wp-content/advanced-cache.php', 'wp-content/object-cache.php', 'wp-content/debug.log', 'wp-content/mu-plugins/helix-staging.php' ), true ) ) {
			return true;
		}
		return 'error_log' === $base;
	}

	/**
	 * Whether a relative path is left out of a push (in addition to the copy rules).
	 *
	 * @param string $rel    Relative path.
	 * @param bool   $is_dir Directory.
	 * @return bool
	 */
	public static function skip_for_push( $rel, $is_dir ) {
		if ( self::skip_for_copy( $rel, $is_dir, true ) ) {
			return true;
		}
		$lower = strtolower( ltrim( (string) $rel, '/' ) );
		// Helix never overwrites itself while it is running the push.
		$self = 'wp-content/plugins/' . strtolower( basename( dirname( HELIX_FILE ) ) );
		return $lower === $self || 0 === strpos( $lower, $self . '/' );
	}

	/**
	 * Walk folders depth-first until the deadline. Calls $on_file( rel, size, mtime ).
	 *
	 * @param string   $root     Site root (no trailing slash).
	 * @param array    $c        Cursor { stack: rel dirs, files, bytes, errors }.
	 * @param float    $deadline Deadline.
	 * @param callable $on_file  File callback.
	 * @param callable $skip     function( rel, is_dir ): bool.
	 * @return array Cursor (done=true when finished).
	 */
	public static function walk( $root, array $c, $deadline, $on_file, $skip ) {
		$c += array(
			'stack'  => array( '' ),
			'files'  => 0,
			'bytes'  => 0,
			'errors' => 0,
		);
		while ( $c['stack'] && microtime( true ) < $deadline ) {
			$rel   = array_pop( $c['stack'] );
			$abs   = '' === $rel ? $root : $root . '/' . $rel;
			$items = @scandir( $abs );
			if ( false === $items ) {
				++$c['errors'];
				continue;
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$r = '' === $rel ? $item : $rel . '/' . $item;
				$a = $abs . '/' . $item;
				if ( is_dir( $a ) ) {
					if ( ! call_user_func( $skip, $r, true ) ) {
						$c['stack'][] = $r;
					}
				} elseif ( is_file( $a ) && ! call_user_func( $skip, $r, false ) ) {
					$size = (int) @filesize( $a );
					call_user_func( $on_file, $r, $size, (int) @filemtime( $a ) );
					++$c['files'];
					$c['bytes'] += $size;
				}
			}
		}
		$c['done'] = empty( $c['stack'] );
		return $c;
	}

	/**
	 * Copy files listed in a manifest ("rel<TAB>size<TAB>mtime" per line) until the deadline.
	 *
	 * @param string $manifest Manifest path.
	 * @param string $src      Source root.
	 * @param string $dst      Destination root.
	 * @param array  $c        Cursor { offset, files, bytes, failed[], skipped[] }.
	 * @param float  $deadline Deadline.
	 * @param int    $max      Largest file copied (bytes).
	 * @return array Cursor.
	 * @throws \RuntimeException When the manifest is missing.
	 */
	public static function copy_manifest( $manifest, $src, $dst, array $c, $deadline, $max ) {
		$c += array(
			'offset'  => 0,
			'files'   => 0,
			'bytes'   => 0,
			'failed'  => array(),
			'skipped'  => array(),
			'nfailed'  => 0,
			'nskipped' => 0,
		);
		$h = @fopen( $manifest, 'rb' );
		if ( ! $h ) {
			throw new \RuntimeException( 'The file list for this copy is missing.' );
		}
		fseek( $h, (int) $c['offset'] );
		while ( microtime( true ) < $deadline ) {
			$line = fgets( $h );
			if ( false === $line ) {
				$c['done'] = true;
				break;
			}
			$parts = explode( "\t", rtrim( $line, "\r\n" ) );
			$rel   = $parts[0];
			$size  = isset( $parts[1] ) ? (int) $parts[1] : 0;
			$mtime = isset( $parts[2] ) ? (int) $parts[2] : 0;
			if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
				continue;
			}
			if ( $size > $max ) {
				++$c['nskipped'];
				if ( count( $c['skipped'] ) < 20 ) {
					$c['skipped'][] = $rel;
				}
				continue;
			}
			if ( self::copy_one( $src . '/' . $rel, $dst . '/' . $rel, $mtime ) ) {
				++$c['files'];
				$c['bytes'] += $size;
			} else {
				++$c['nfailed'];
				if ( count( $c['failed'] ) < 20 ) {
					$c['failed'][] = $rel;
				}
			}
		}
		$c['offset'] = ftell( $h );
		fclose( $h );
		return $c;
	}

	/**
	 * Copy one file, creating folders and keeping its modified time.
	 *
	 * @param string $from  From.
	 * @param string $to    To.
	 * @param int    $mtime Modified time (0 = from the source).
	 * @return bool
	 */
	public static function copy_one( $from, $to, $mtime = 0 ) {
		$dir = dirname( $to );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! @copy( $from, $to ) ) {
			return false;
		}
		$mtime = $mtime ? $mtime : (int) @filemtime( $from );
		if ( $mtime ) {
			@touch( $to, $mtime );
		}
		return true;
	}

	/**
	 * Whether two files differ (size, then modified time, then content for small files).
	 *
	 * @param string $a     Path A.
	 * @param string $b     Path B.
	 * @param int    $size  Size of A.
	 * @param int    $mtime Modified time of A.
	 * @return bool
	 */
	public static function differs( $a, $b, $size, $mtime ) {
		$bs = @filesize( $b );
		if ( false === $bs || (int) $bs !== (int) $size ) {
			return true;
		}
		if ( (int) @filemtime( $b ) === (int) $mtime ) {
			return false;
		}
		if ( $size <= 4 * MB_IN_BYTES ) {
			return @md5_file( $a ) !== @md5_file( $b );
		}
		return true;
	}

	/**
	 * Delete a folder tree in steps. Never follows links: a link (or junction) is removed itself,
	 * and rmdir() is used for anything that resolves outside $root, so a non-empty folder outside
	 * the staging copy can never be emptied.
	 *
	 * @param string $root     Root folder being deleted (validated by the caller).
	 * @param array  $c        Cursor { stack: [ [ path, expanded ] ], removed }.
	 * @param float  $deadline Deadline.
	 * @return array Cursor.
	 */
	public static function delete_tree( $root, array $c, $deadline ) {
		$real = realpath( $root );
		$real = $real ? wp_normalize_path( $real ) : '';
		$c   += array(
			'stack'   => array( array( $root, false ) ),
			'removed' => 0,
		);
		if ( '' === $real ) {
			$c['done'] = true;
			return $c;
		}
		while ( $c['stack'] && microtime( true ) < $deadline ) {
			$top = count( $c['stack'] ) - 1;
			list( $path, $expanded ) = $c['stack'][ $top ];
			if ( $expanded ) {
				array_pop( $c['stack'] );
				@rmdir( $path );
				continue;
			}
			$items = @scandir( $path );
			if ( false === $items ) {
				array_pop( $c['stack'] );
				continue;
			}
			$complete = true;
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				if ( microtime( true ) >= $deadline ) {
					$complete = false;
					break;
				}
				$p = $path . '/' . $item;
				if ( is_link( $p ) ) {
					if ( ! @unlink( $p ) ) {
						@rmdir( $p );
					}
					++$c['removed'];
					continue;
				}
				if ( is_dir( $p ) ) {
					$rp = realpath( $p );
					$rp = $rp ? wp_normalize_path( $rp ) : '';
					if ( '' === $rp || 0 !== strpos( $rp . '/', $real . '/' ) ) {
						@rmdir( $p ); // Junction or mount pointing elsewhere: only the entry goes.
						continue;
					}
					$c['stack'][] = array( $p, false );
					continue;
				}
				// A dangling Windows junction is neither a file nor a folder to PHP: rmdir() removes
				// the junction entry only (it can never remove a non-empty folder).
				if ( @unlink( $p ) || @rmdir( $p ) ) {
					++$c['removed'];
				}
			}
			if ( $complete ) {
				// Children (pushed after it) are handled first; then this folder is removed.
				$c['stack'][ $top ][1] = true;
			}
		}
		$c['done'] = empty( $c['stack'] );
		return $c;
	}
}
