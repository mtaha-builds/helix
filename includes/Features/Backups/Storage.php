<?php
/**
 * Protected local storage for backup archives.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * uploads/helix-backups-<random>/<archive uid>/ with deny rules for Apache (.htaccess),
 * IIS (web.config) and an empty index.php in every folder. The random folder name is kept in a
 * non-autoloaded option; files are only ever served by the authenticated download handler.
 */
final class Storage {

	const OPTION = 'helix_backups_dir';

	/**
	 * Base directory (no trailing slash), created and protected on demand. '' when unavailable.
	 *
	 * @param bool $create Create when missing.
	 * @return string
	 */
	public static function base( $create = true ) {
		$up = wp_upload_dir( null, false );
		if ( ! empty( $up['error'] ) || empty( $up['basedir'] ) ) {
			return '';
		}
		$name = (string) get_option( self::OPTION, '' );
		if ( ! preg_match( '/^helix-backups-[a-z0-9]{20}$/', $name ) ) {
			if ( ! $create ) {
				return '';
			}
			$name = 'helix-backups-' . strtolower( wp_generate_password( 20, false, false ) );
			update_option( self::OPTION, $name, false );
		}
		$dir = wp_normalize_path( untrailingslashit( $up['basedir'] ) . '/' . $name );
		if ( $create && ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return '';
			}
		}
		if ( is_dir( $dir ) ) {
			self::protect( $dir );
		}
		return $dir;
	}

	/**
	 * Write deny files into a directory.
	 *
	 * @param string $dir Directory.
	 * @return void
	 */
	public static function protect( $dir ) {
		$files = array(
			'.htaccess'  => "# Helix backups: no direct access.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\nOptions -Indexes\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization><directoryBrowse enabled=\"false\" /></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'index.html' => '',
		);
		foreach ( $files as $name => $body ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * Directory for one archive (created + protected).
	 *
	 * @param string $uid    Archive uid.
	 * @param bool   $create Create.
	 * @return string '' on failure.
	 */
	public static function archive_dir( $uid, $create = true ) {
		$uid = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $uid ) );
		$base = self::base( $create );
		if ( '' === $base || '' === $uid ) {
			return '';
		}
		$dir = $base . '/' . $uid;
		if ( $create && ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		if ( is_dir( $dir ) ) {
			self::protect( $dir );
		}
		return $dir;
	}

	/**
	 * Safe file path inside an archive dir (rejects traversal and anything not a backup file).
	 *
	 * @param string $uid  Archive uid.
	 * @param string $name File name.
	 * @return string '' when invalid.
	 */
	public static function file( $uid, $name ) {
		$name = (string) $name;
		if ( ! self::valid_name( $name ) ) {
			return '';
		}
		$dir = self::archive_dir( $uid, false );
		return '' === $dir ? '' : $dir . '/' . $name;
	}

	/**
	 * Allowed archive file names.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function valid_name( $name ) {
		return (bool) preg_match( '/^(manifest\.json|database-\d{3}\.sql(\.gz)?|files-\d{3}\.zip|files\.list)$/', (string) $name );
	}

	/**
	 * Delete an archive folder (only files Helix wrote).
	 *
	 * @param string $uid Uid.
	 * @return void
	 */
	public static function delete_archive( $uid ) {
		$dir = self::archive_dir( $uid, false );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $f ) {
			if ( '.' === $f || '..' === $f ) {
				continue;
			}
			if ( self::valid_name( $f ) || in_array( $f, array( '.htaccess', 'web.config', 'index.php', 'index.html', 'restore-state.json' ), true ) || preg_match( '/^\.tmp-[a-z0-9]+$/', $f ) ) {
				wp_delete_file( $dir . '/' . $f );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Bytes used by all local archives.
	 *
	 * @return int
	 */
	public static function used_bytes() {
		$base = self::base( false );
		if ( '' === $base || ! is_dir( $base ) ) {
			return 0;
		}
		$total = 0;
		foreach ( (array) glob( $base . '/*/*' ) as $f ) {
			if ( is_file( $f ) ) {
				$total += (int) filesize( $f );
			}
		}
		return $total;
	}

	/**
	 * Free disk space in uploads, or null when the host hides it.
	 *
	 * @return int|null
	 */
	public static function free_bytes() {
		$up = wp_upload_dir( null, false );
		if ( empty( $up['basedir'] ) || ! function_exists( 'disk_free_space' ) ) {
			return null;
		}
		$free = @disk_free_space( $up['basedir'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return false === $free ? null : (int) $free;
	}

	/**
	 * Whether the web server honours the deny rules of the backup folder. Nginx (WordPress.com,
	 * many managed hosts) ignores .htaccess, so the files are then protected only by the random,
	 * unlinked folder names. One same-site request to the empty index.html, cached for 12 hours.
	 *
	 * @param bool $probe Send the request when nothing is cached (false: cached value or unknown).
	 * @return string denied | obscured | unknown
	 */
	public static function web_protection( $probe = true ) {
		$cached = get_transient( 'helix_backups_webprot' );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		if ( ! $probe ) {
			return 'unknown';
		}
		$base = self::base( false );
		$up   = wp_upload_dir( null, false );
		if ( '' === $base || ! is_file( $base . '/index.html' ) || empty( $up['baseurl'] ) || ! class_exists( '\Helix\Helpers\Http' ) ) {
			return 'unknown';
		}
		$url = trailingslashit( $up['baseurl'] ) . basename( $base ) . '/index.html';
		$res = \Helix\Helpers\Http::loopback( $url, array( 'timeout' => 5 ) );
		$out = 'unknown';
		if ( isset( $res['code'] ) ) {
			$code = (int) $res['code'];
			if ( in_array( $code, array( 401, 403, 404 ), true ) ) {
				$out = 'denied';
			} elseif ( $code >= 200 && $code < 300 ) {
				$out = 'obscured';
			}
		}
		set_transient( 'helix_backups_webprot', $out, 12 * HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Uploads base dir (normalised, no slash).
	 *
	 * @return string
	 */
	public static function uploads_dir() {
		$up = wp_upload_dir( null, false );
		return empty( $up['basedir'] ) ? '' : wp_normalize_path( untrailingslashit( $up['basedir'] ) );
	}
}
