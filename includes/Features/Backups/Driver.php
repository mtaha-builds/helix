<?php
/**
 * One transfer interface over S3-compatible storage and FTP/FTPS.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Resumable uploads and downloads in steps that fit a job pass. State arrays are stored in the
 * job cursor between passes (never the credentials).
 */
class Driver {

	/**
	 * Destination record.
	 *
	 * @var array
	 */
	private $d;

	/**
	 * Decrypted secret.
	 *
	 * @var string
	 */
	private $secret;

	/**
	 * FTP connection.
	 *
	 * @var resource|\FTP\Connection|null
	 */
	private $ftp = null;

	/**
	 * Constructor.
	 *
	 * @param array  $d      Record.
	 * @param string $secret Secret.
	 */
	public function __construct( array $d, $secret ) {
		$this->d      = $d;
		$this->secret = (string) $secret;
	}

	/**
	 * Close FTP.
	 */
	public function __destruct() {
		if ( $this->ftp ) {
			@ftp_close( $this->ftp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Type.
	 *
	 * @return string
	 */
	public function type() {
		return (string) $this->d['type'];
	}

	/**
	 * S3 client.
	 *
	 * @return S3Client
	 */
	private function s3() {
		$c = $this->d['config'];
		return new S3Client(
			array(
				'endpoint'   => $c['endpoint'],
				'region'     => $c['region'],
				'bucket'     => $c['bucket'],
				'access_key' => $c['access_key'],
				'secret_key' => $this->secret,
				'path_style' => ! empty( $c['path_style'] ),
			)
		);
	}

	/**
	 * Remote folder for this site (no trailing slash).
	 *
	 * @return string
	 */
	public function root() {
		$c      = $this->d['config'];
		$prefix = 's3' === $this->type() ? (string) $c['prefix'] : trim( (string) $c['path'], '/' );
		return trim( $prefix, '/' );
	}

	/**
	 * Remote key for a file of an archive.
	 *
	 * @param string $uid  Uid.
	 * @param string $name File.
	 * @param string $site Site folder (host); defaults to this site.
	 * @return string
	 */
	public function key( $uid, $name, $site = '' ) {
		if ( '' === $site ) {
			$site = self::site_folder();
		}
		return ltrim( $this->root() . '/' . $site . '/' . $uid . '/' . $name, '/' );
	}

	/**
	 * Folder name for this site: host + path, filesystem-safe.
	 *
	 * @return string
	 */
	public static function site_folder() {
		$url  = wp_parse_url( home_url() );
		$host = isset( $url['host'] ) ? $url['host'] : 'site';
		$path = isset( $url['path'] ) ? trim( $url['path'], '/' ) : '';
		return preg_replace( '/[^a-z0-9.\-]/', '-', strtolower( $host . ( '' !== $path ? '-' . $path : '' ) ) );
	}

	/**
	 * FTP connection (lazy).
	 *
	 * @return resource|\FTP\Connection|\WP_Error
	 */
	private function ftp() {
		if ( $this->ftp ) {
			return $this->ftp;
		}
		if ( ! function_exists( 'ftp_connect' ) ) {
			return new \WP_Error( 'helix_ftp_missing', __( 'The PHP FTP extension is not installed on this server.', 'helix' ) );
		}
		$c = $this->d['config'];
		if ( ! empty( $c['ssl'] ) && ! function_exists( 'ftp_ssl_connect' ) ) {
			return new \WP_Error( 'helix_ftps_missing', __( 'This server cannot open FTPS (FTP over TLS) connections.', 'helix' ) );
		}
		$host = preg_replace( '#^[a-z]+://#i', '', (string) $c['host'] );
		$conn = ! empty( $c['ssl'] ) ? @ftp_ssl_connect( $host, (int) $c['port'], 20 ) : @ftp_connect( $host, (int) $c['port'], 20 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $conn ) {
			return new \WP_Error( 'helix_ftp_connect', sprintf( /* translators: %s: host */ __( 'Could not connect to %s. Check the host, port and that the server allows connections from this site.', 'helix' ), $host ) );
		}
		if ( ! @ftp_login( $conn, (string) $c['user'], $this->secret ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@ftp_close( $conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new \WP_Error( 'helix_ftp_login', __( 'The FTP server rejected the user name or password.', 'helix' ) );
		}
		ftp_pasv( $conn, ! empty( $c['passive'] ) );
		$this->ftp = $conn;
		return $conn;
	}

	/**
	 * Create FTP folders for a path (a/b/c/file → a, a/b, a/b/c).
	 *
	 * @param string $key Remote file path.
	 * @return void
	 */
	private function ftp_mkdirs( $key ) {
		$conn = $this->ftp();
		if ( is_wp_error( $conn ) ) {
			return;
		}
		$parts = explode( '/', trim( dirname( '/' . $key ), '/' ) );
		$path  = '';
		foreach ( $parts as $p ) {
			if ( '' === $p ) {
				continue;
			}
			$path .= '/' . $p;
			@ftp_mkdir( $conn, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- exists already is fine.
		}
	}

	/**
	 * Test: write a small file, read its size, delete it.
	 *
	 * @return true|\WP_Error
	 */
	public function test() {
		$name = '.helix-connection-test-' . strtolower( wp_generate_password( 6, false, false ) ) . '.txt';
		$key  = ltrim( $this->root() . '/' . $name, '/' );
		$body = 'Helix backups connection test ' . gmdate( 'c' ) . "\n";
		if ( 's3' === $this->type() ) {
			$s3 = $this->s3();
			$r  = $s3->put( $key, $body );
			if ( ! $r['ok'] ) {
				return new \WP_Error( 'helix_dest_write', $r['error'] ? $r['error'] : __( 'Could not write a test file.', 'helix' ) );
			}
			$s3->delete( $key );
			return true;
		}
		$conn = $this->ftp();
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}
		$this->ftp_mkdirs( $key );
		$fh = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $fh, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $fh );
		$ok = @ftp_fput( $conn, '/' . $key, $fh, FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! $ok ) {
			return new \WP_Error( 'helix_dest_write', __( 'Connected, but the folder is not writable. Check the remote folder and permissions.', 'helix' ) );
		}
		@ftp_delete( $conn, '/' . $key ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return true;
	}

	/**
	 * Upload a local file in steps. Returns true when finished.
	 *
	 * @param string $local    Local path.
	 * @param string $key      Remote key.
	 * @param array  $st       State (by reference): upload_id, parts, offset, md5s.
	 * @param float  $deadline Deadline.
	 * @return bool|\WP_Error
	 */
	public function upload_step( $local, $key, array &$st, $deadline ) {
		$size = (int) filesize( $local );
		if ( 's3' === $this->type() ) {
			$s3 = $this->s3();
			if ( $size <= S3Client::PART_SIZE ) {
				$r = $s3->put( $key, (string) file_get_contents( $local ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( ! $r['ok'] ) {
					return new \WP_Error( 'helix_dest_upload', $r['error'] );
				}
				$st['etag'] = isset( $r['headers']['etag'] ) ? trim( (string) ( is_array( $r['headers']['etag'] ) ? reset( $r['headers']['etag'] ) : $r['headers']['etag'] ), '"' ) : '';
				$st['md5s'] = array( md5_file( $local ) );
				return true;
			}
			if ( empty( $st['upload_id'] ) ) {
				$id = $s3->multipart_start( $key );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				$st['upload_id'] = $id;
				$st['parts']     = array();
				$st['md5s']      = array();
				$st['offset']    = 0;
			}
			$fh = fopen( $local, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( ! $fh ) {
				return new \WP_Error( 'helix_dest_read', __( 'Could not read the backup file.', 'helix' ) );
			}
			while ( (int) $st['offset'] < $size && microtime( true ) < $deadline ) {
				fseek( $fh, (int) $st['offset'] );
				$chunk  = (string) fread( $fh, S3Client::PART_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$number = count( $st['parts'] ) + 1;
				$etag   = $s3->multipart_part( $key, $st['upload_id'], $number, $chunk );
				if ( is_wp_error( $etag ) ) {
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					return $etag;
				}
				$st['parts'][ $number ] = $etag;
				$st['md5s'][]           = md5( $chunk );
				$st['offset']           = (int) $st['offset'] + strlen( $chunk );
				unset( $chunk );
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( (int) $st['offset'] < $size ) {
				return false;
			}
			$done = $s3->multipart_complete( $key, $st['upload_id'], $st['parts'] );
			if ( is_wp_error( $done ) ) {
				$s3->multipart_abort( $key, $st['upload_id'] );
				$st = array();
				return $done;
			}
			$st['etag'] = '';
			return true;
		}

		// FTP: non-blocking transfer, resumed with REST from the remote size on the next pass.
		$conn = $this->ftp();
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}
		if ( empty( $st['started'] ) ) {
			$this->ftp_mkdirs( $key );
			$st['started'] = 1;
			$start         = 0;
		} else {
			$start = max( 0, (int) @ftp_size( $conn, '/' . $key ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( $start >= $size && $size > 0 ) {
			return true;
		}
		$fh = fopen( $local, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return new \WP_Error( 'helix_dest_read', __( 'Could not read the backup file.', 'helix' ) );
		}
		fseek( $fh, $start );
		$ret = @ftp_nb_fput( $conn, '/' . $key, $fh, FTP_BINARY, $start ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		while ( FTP_MOREDATA === $ret && microtime( true ) < $deadline ) {
			$ret = @ftp_nb_continue( $conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( FTP_FINISHED === $ret ) {
			return true;
		}
		if ( FTP_MOREDATA === $ret ) {
			// Out of time: drop the connection; the next pass resumes from the remote size.
			@ftp_close( $this->ftp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->ftp = null;
			return false;
		}
		return new \WP_Error( 'helix_dest_upload', __( 'The FTP server stopped the upload. Check free space and permissions on the server.', 'helix' ) );
	}

	/**
	 * Verify an uploaded file. 'checksum' when the storage confirmed the content hash, 'size'
	 * when only the size could be compared.
	 *
	 * @param string $key  Key.
	 * @param int    $size Expected size.
	 * @param array  $st   Upload state (md5s, etag).
	 * @return string|\WP_Error
	 */
	public function verify( $key, $size, array $st = array() ) {
		if ( 's3' === $this->type() ) {
			$r = $this->s3()->head( $key );
			if ( ! $r['ok'] ) {
				return new \WP_Error( 'helix_dest_verify', $r['error'] ? $r['error'] : __( 'The uploaded file could not be found on the storage.', 'helix' ) );
			}
			$len = isset( $r['headers']['content-length'] ) ? (int) ( is_array( $r['headers']['content-length'] ) ? reset( $r['headers']['content-length'] ) : $r['headers']['content-length'] ) : -1;
			if ( $len !== (int) $size ) {
				return new \WP_Error( 'helix_dest_verify', sprintf( /* translators: 1: remote bytes, 2: local bytes */ __( 'The stored copy has %1$d bytes but the backup file has %2$d.', 'helix' ), $len, (int) $size ) );
			}
			$etag = isset( $r['headers']['etag'] ) ? trim( (string) ( is_array( $r['headers']['etag'] ) ? reset( $r['headers']['etag'] ) : $r['headers']['etag'] ), '"' ) : '';
			if ( ! empty( $st['md5s'] ) ) {
				$expect = 1 === count( $st['md5s'] ) && empty( $st['upload_id'] ) ? $st['md5s'][0] : S3Client::multipart_etag( $st['md5s'] );
				if ( '' !== $etag && strtolower( $etag ) === strtolower( $expect ) ) {
					return 'checksum';
				}
			}
			return 'size';
		}
		$conn = $this->ftp();
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}
		$len = (int) @ftp_size( $conn, '/' . $key ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $len !== (int) $size ) {
			return new \WP_Error( 'helix_dest_verify', sprintf( /* translators: 1: remote bytes, 2: local bytes */ __( 'The stored copy has %1$d bytes but the backup file has %2$d.', 'helix' ), $len, (int) $size ) );
		}
		return 'size';
	}

	/**
	 * Delete remote files (best effort).
	 *
	 * @param string[] $keys Keys.
	 * @return int Deleted.
	 */
	public function delete( array $keys ) {
		$n = 0;
		foreach ( $keys as $key ) {
			if ( 's3' === $this->type() ) {
				$r = $this->s3()->delete( $key );
				$n += $r['ok'] ? 1 : 0;
			} else {
				$conn = $this->ftp();
				if ( is_wp_error( $conn ) ) {
					return $n;
				}
				$n += @ftp_delete( $conn, '/' . $key ) ? 1 : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		if ( 'ftp' === $this->type() && ! empty( $keys ) ) {
			$conn = $this->ftp();
			if ( ! is_wp_error( $conn ) ) {
				@ftp_rmdir( $conn, '/' . dirname( $keys[0] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		return $n;
	}

	/**
	 * Download in steps to a local file. Returns true when finished.
	 *
	 * @param string $key      Key.
	 * @param int    $size     Expected size.
	 * @param string $local    Local path.
	 * @param float  $deadline Deadline.
	 * @return bool|\WP_Error
	 */
	public function download_step( $key, $size, $local, $deadline ) {
		clearstatcache( true, $local );
		$have = file_exists( $local ) ? (int) filesize( $local ) : 0;
		if ( $have > $size ) {
			wp_delete_file( $local );
			$have = 0;
		}
		if ( 's3' === $this->type() ) {
			$s3 = $this->s3();
			while ( $have < $size && microtime( true ) < $deadline ) {
				$to = min( $size - 1, $have + S3Client::PART_SIZE - 1 );
				$n  = $s3->get_range( $key, $have, $to, $local );
				if ( is_wp_error( $n ) ) {
					return $n;
				}
				$have += $n;
				if ( 0 === $n ) {
					break;
				}
			}
			return $have >= $size;
		}
		$conn = $this->ftp();
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}
		$fh = fopen( $local, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return new \WP_Error( 'helix_dest_write', __( 'Could not write the downloaded file.', 'helix' ) );
		}
		$ret = @ftp_nb_fget( $conn, $fh, '/' . $key, FTP_BINARY, $have ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		while ( FTP_MOREDATA === $ret && microtime( true ) < $deadline ) {
			$ret = @ftp_nb_continue( $conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( FTP_FINISHED === $ret ) {
			return true;
		}
		if ( FTP_MOREDATA === $ret ) {
			@ftp_close( $this->ftp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->ftp = null;
			return false;
		}
		return new \WP_Error( 'helix_dest_download', __( 'The FTP server stopped the download.', 'helix' ) );
	}

	/**
	 * Read a small remote file (manifest).
	 *
	 * @param string $key Key.
	 * @return string|\WP_Error
	 */
	public function read_small( $key ) {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp = wp_tempnam( 'helix-manifest' );
		wp_delete_file( $tmp ); // Start from an empty file: download_step appends.
		$ok  = $this->download_step( $key, 4194304, $tmp, microtime( true ) + 15 );
		if ( is_wp_error( $ok ) && ! file_exists( $tmp ) ) {
			return $ok;
		}
		$body = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		wp_delete_file( $tmp );
		return '' === $body && is_wp_error( $ok ) ? $ok : $body;
	}

	/**
	 * Find manifests of any site under the root: [ [ key, site, uid ] ].
	 *
	 * @return array|\WP_Error
	 */
	public function find_manifests() {
		$root  = $this->root();
		$found = array();
		if ( 's3' === $this->type() ) {
			$keys = $this->s3()->list_keys( '' === $root ? '' : $root . '/', 5000 );
			if ( is_wp_error( $keys ) ) {
				return $keys;
			}
			foreach ( $keys as $k ) {
				$rel = '' === $root ? $k[0] : substr( $k[0], strlen( $root ) + 1 );
				if ( preg_match( '#^([^/]+)/([a-z0-9]{16})/manifest\.json$#', $rel, $m ) ) {
					$found[] = array( $k[0], $m[1], $m[2] );
				}
			}
			return $found;
		}
		$conn = $this->ftp();
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}
		$sites = @ftp_nlist( $conn, '/' . $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		foreach ( (array) $sites as $site ) {
			$site = basename( (string) $site );
			if ( '' === $site || '.' === $site[0] ) {
				continue;
			}
			foreach ( (array) @ftp_nlist( $conn, '/' . $root . '/' . $site ) as $uid ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$uid = basename( (string) $uid );
				if ( preg_match( '/^[a-z0-9]{16}$/', $uid ) ) {
					$found[] = array( ltrim( $root . '/' . $site . '/' . $uid . '/manifest.json', '/' ), $site, $uid );
				}
			}
		}
		return $found;
	}
}
