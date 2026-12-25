<?php
/**
 * Pre-cleanup SQL exports in uploads/helix-backups/<random>/.
 *
 * @package Helix
 */

namespace Helix\Features\Maintenance\Cleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Writes gzip-compressed INSERT IGNORE statements for every row a cleanup removes.
 *
 * Protection: each backup lives in its own unguessable directory with deny rules for Apache
 * (.htaccess) and IIS (web.config) plus an empty index.php. Downloads go through an
 * authenticated, nonce-checked admin-post handler; the file URL is never exposed.
 */
final class Backups {

	/**
	 * Base folder name inside uploads.
	 */
	const DIR = 'helix-backups';

	/**
	 * Backups kept.
	 */
	const KEEP = 5;

	/**
	 * Option holding the backup index (not autoloaded).
	 */
	const OPTION = 'helix_maintenance_backups';

	/**
	 * Download action.
	 */
	const ACTION = 'helix_maintenance_backup';

	/**
	 * Base directory (no trailing slash) or '' when uploads are unavailable.
	 *
	 * @return string
	 */
	public static function base_dir() {
		$up = wp_upload_dir( null, false );
		if ( ! empty( $up['error'] ) || empty( $up['basedir'] ) ) {
			return '';
		}
		return wp_normalize_path( untrailingslashit( $up['basedir'] ) . '/' . self::DIR );
	}

	/**
	 * Write deny files into a directory.
	 *
	 * @param string $dir Directory.
	 * @return void
	 */
	private static function protect( $dir ) {
		$files = array(
			'.htaccess'  => "# Helix backups: no direct access.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $body ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * Create a new backup file for a run.
	 *
	 * @param string $run_id   Run id.
	 * @param string $category Category.
	 * @return array|\WP_Error { id, dir, file, path }
	 */
	public static function create( $run_id, $category ) {
		$base = self::base_dir();
		if ( '' === $base ) {
			return new \WP_Error( 'helix_backup_uploads', __( 'The uploads folder is not available, so no backup can be written. Nothing was deleted.', 'helix' ) );
		}
		if ( ! wp_mkdir_p( $base ) ) {
			return new \WP_Error( 'helix_backup_mkdir', __( 'Could not create the Helix backup folder in uploads. Nothing was deleted.', 'helix' ) );
		}
		self::protect( $base );
		$dir_name = strtolower( wp_generate_password( 24, false, false ) );
		$dir      = $base . '/' . $dir_name;
		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'helix_backup_mkdir', __( 'Could not create the backup folder. Nothing was deleted.', 'helix' ) );
		}
		self::protect( $dir );
		$gz   = function_exists( 'gzopen' );
		$file = sanitize_file_name( 'cleanup-' . $category . '-' . gmdate( 'Ymd-His' ) . '.sql' ) . ( $gz ? '.gz' : '' );
		$path = $dir . '/' . $file;
		$head = "-- Helix database cleanup backup\n"
			. '-- Site: ' . home_url( '/' ) . "\n"
			. '-- Category: ' . $category . "\n"
			. '-- Created (UTC): ' . gmdate( 'Y-m-d H:i:s' ) . "\n"
			. "-- Restore: import this file into the same database (phpMyAdmin, WP-CLI \"wp db import\", or your host's tools).\n"
			. "-- Rows use INSERT IGNORE, so rows that still exist are left as they are.\n\n"
			. "SET NAMES utf8mb4;\n\n";
		if ( ! self::write( $path, $head, $gz ) ) {
			return new \WP_Error( 'helix_backup_write', __( 'Could not write the backup file. Nothing was deleted.', 'helix' ) );
		}
		$id    = strtolower( wp_generate_password( 12, false, false ) );
		$index = self::index();
		array_unshift(
			$index,
			array(
				'id'       => $id,
				'run'      => (string) $run_id,
				'category' => (string) $category,
				'dir'      => $dir_name,
				'file'     => $file,
				'created'  => time(),
				'rows'     => 0,
			)
		);
		self::save_index( $index );
		return array(
			'id'   => $id,
			'dir'  => $dir_name,
			'file' => $file,
			'path' => $path,
		);
	}

	/**
	 * Append text to a (gz) file.
	 *
	 * @param string $path Path.
	 * @param string $text Text.
	 * @param bool   $gz   Gzip.
	 * @return bool
	 */
	private static function write( $path, $text, $gz ) {
		if ( $gz ) {
			$h = gzopen( $path, 'ab6' );
			if ( ! $h ) {
				return false;
			}
			$ok = false !== gzwrite( $h, $text );
			gzclose( $h );
			return $ok;
		}
		return false !== file_put_contents( $path, $text, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Export rows matching a plan (see Categories::export_plan()) to a backup.
	 *
	 * @param string $backup_id Backup id.
	 * @param array  $plan      List of [ table, where ].
	 * @return int|\WP_Error Rows written.
	 */
	public static function export( $backup_id, array $plan ) {
		global $wpdb;
		$entry = self::get( $backup_id );
		$path  = $entry ? self::path( $entry ) : '';
		if ( '' === $path || ! file_exists( $path ) ) {
			return new \WP_Error( 'helix_backup_missing', __( 'The backup file for this cleanup is missing, so the cleanup stopped before deleting anything else.', 'helix' ) );
		}
		$gz    = '.gz' === substr( $path, -3 );
		$total = 0;
		foreach ( $plan as $step ) {
			list( $table, $where ) = $step;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table from $wpdb, where built from escaped ids.
			$rows = $wpdb->get_results( "SELECT * FROM `{$table}` WHERE {$where}", ARRAY_A );
			if ( empty( $rows ) ) {
				continue;
			}
			$sql = '';
			foreach ( $rows as $row ) {
				$cols = array();
				$vals = array();
				foreach ( $row as $col => $val ) {
					$cols[] = '`' . str_replace( '`', '', $col ) . '`';
					$vals[] = null === $val ? 'NULL' : "'" . $wpdb->remove_placeholder_escape( esc_sql( (string) $val ) ) . "'";
				}
				$sql .= 'INSERT IGNORE INTO `' . $table . '` (' . implode( ',', $cols ) . ') VALUES (' . implode( ',', $vals ) . ");\n";
				++$total;
			}
			if ( ! self::write( $path, $sql, $gz ) ) {
				return new \WP_Error( 'helix_backup_write', __( 'Writing to the backup file failed, so the cleanup stopped before deleting this batch.', 'helix' ) );
			}
		}
		self::bump_rows( $backup_id, $total );
		return $total;
	}

	/**
	 * Index (newest first).
	 *
	 * @return array
	 */
	public static function index() {
		$index = get_option( self::OPTION, array() );
		return is_array( $index ) ? array_values( $index ) : array();
	}

	/**
	 * Save index.
	 *
	 * @param array $index Index.
	 * @return void
	 */
	private static function save_index( array $index ) {
		update_option( self::OPTION, array_values( $index ), false );
	}

	/**
	 * One entry.
	 *
	 * @param string $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		foreach ( self::index() as $entry ) {
			if ( isset( $entry['id'] ) && hash_equals( (string) $entry['id'], (string) $id ) ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Absolute path of an entry, validated to stay inside the base folder.
	 *
	 * @param array $entry Entry.
	 * @return string
	 */
	public static function path( array $entry ) {
		$base = self::base_dir();
		$dir  = isset( $entry['dir'] ) ? (string) $entry['dir'] : '';
		$file = isset( $entry['file'] ) ? (string) $entry['file'] : '';
		if ( '' === $base || ! preg_match( '/^[a-z0-9]{24}$/', $dir ) || ! preg_match( '/^[A-Za-z0-9._\-]+$/', $file ) ) {
			return '';
		}
		return $base . '/' . $dir . '/' . $file;
	}

	/**
	 * Add to an entry's row count.
	 *
	 * @param string $id   Id.
	 * @param int    $rows Rows.
	 * @return void
	 */
	private static function bump_rows( $id, $rows ) {
		$index = self::index();
		foreach ( $index as $i => $entry ) {
			if ( isset( $entry['id'] ) && $entry['id'] === $id ) {
				$index[ $i ]['rows'] = (int) $entry['rows'] + (int) $rows;
			}
		}
		self::save_index( $index );
	}

	/**
	 * Public list (no paths).
	 *
	 * @return array
	 */
	public static function listing() {
		$out = array();
		foreach ( self::index() as $entry ) {
			$path  = self::path( $entry );
			$out[] = array(
				'id'           => (string) $entry['id'],
				'run'          => (string) $entry['run'],
				'category'     => (string) $entry['category'],
				'file'         => (string) $entry['file'],
				'created'      => gmdate( 'c', (int) $entry['created'] ),
				'rows'         => (int) $entry['rows'],
				'bytes'        => ( '' !== $path && file_exists( $path ) ) ? (int) filesize( $path ) : 0,
				'exists'       => '' !== $path && file_exists( $path ),
				'download_url' => self::download_url( $entry['id'] ),
			);
		}
		return $out;
	}

	/**
	 * Keep the newest KEEP backups; delete older files (only inside the Helix backup folder).
	 *
	 * @return int Removed.
	 */
	public static function prune() {
		$index   = self::index();
		$keep    = array_slice( $index, 0, self::KEEP );
		$removed = 0;
		foreach ( array_slice( $index, self::KEEP ) as $entry ) {
			if ( self::remove_files( $entry ) ) {
				++$removed;
			}
		}
		self::save_index( $keep );
		return $removed;
	}

	/**
	 * Delete one backup.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public static function delete( $id ) {
		$index = self::index();
		$found = false;
		foreach ( $index as $i => $entry ) {
			if ( isset( $entry['id'] ) && hash_equals( (string) $entry['id'], (string) $id ) ) {
				self::remove_files( $entry );
				unset( $index[ $i ] );
				$found = true;
			}
		}
		self::save_index( $index );
		return $found;
	}

	/**
	 * Remove a backup's file and its folder.
	 *
	 * @param array $entry Entry.
	 * @return bool
	 */
	private static function remove_files( array $entry ) {
		$path = self::path( $entry );
		if ( '' === $path ) {
			return false;
		}
		$dir = dirname( $path );
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
		foreach ( array( '.htaccess', 'web.config', 'index.php' ) as $name ) {
			if ( file_exists( $dir . '/' . $name ) ) {
				wp_delete_file( $dir . '/' . $name );
			}
		}
		if ( is_dir( $dir ) ) {
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- may hold unknown files; leave it then.
		}
		return true;
	}

	/**
	 * Authenticated download URL.
	 *
	 * @param string $id Id.
	 * @return string
	 */
	public static function download_url( $id ) {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'backup'   => rawurlencode( (string) $id ),
				'_wpnonce' => wp_create_nonce( self::ACTION . '_' . $id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Register the download handler.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_download' ) );
	}

	/**
	 * Stream a backup to an authorised user.
	 *
	 * @return void
	 */
	public static function handle_download() {
		$id = isset( $_GET['backup'] ) ? sanitize_key( wp_unslash( $_GET['backup'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		if ( ! current_user_can( 'helix_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to download Helix backups.', 'helix' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION . '_' . $id );
		$entry = self::get( $id );
		$path  = $entry ? self::path( $entry ) : '';
		if ( '' === $path || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'This backup no longer exists.', 'helix' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: ' . ( '.gz' === substr( $path, -3 ) ? 'application/gzip' : 'application/sql' ) );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}
}
