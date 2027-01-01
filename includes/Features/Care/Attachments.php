<?php
/**
 * Ticket attachments in a protected uploads folder.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

defined( 'ABSPATH' ) || exit;

/**
 * Files are stored as wp-content/uploads/helix-care/<32 hex>.bin (never executable, unguessable),
 * Name/mime/size live in the database (option helix_care_attachments, not autoloaded), never in
 * a file next to the upload. Downloads go through an authenticated REST route.
 * On WordPress.com attachments are off: uploads cannot be protected there (nginx ignores
 * .htaccess), so a stored file could be fetched by its URL.
 */
class Attachments {

	const DIR = 'helix-care';

	const META_OPTION = 'helix_care_attachments';

	/**
	 * Whether attachments can be used on this host.
	 *
	 * @return bool
	 */
	public static function enabled() {
		/**
		 * Filters whether ticket attachments are available (off on WordPress.com).
		 *
		 * @param bool $enabled Enabled.
		 */
		return (bool) apply_filters( 'helix_care_attachments_enabled', ! \Helix\Helpers\Http::is_wpcom() );
	}

	/**
	 * All stored metadata (id => meta).
	 *
	 * @return array
	 */
	private static function all_meta() {
		$all = get_option( self::META_OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Allowed extensions => mime.
	 *
	 * @return array
	 */
	public static function allowed() {
		return array(
			'png'  => 'image/png',
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'pdf'  => 'application/pdf',
			'txt'  => 'text/plain',
			'log'  => 'text/plain',
			'csv'  => 'text/csv',
			'json' => 'application/json',
			'zip'  => 'application/zip',
			'mp4'  => 'video/mp4',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		);
	}

	/**
	 * Base directory (created on first use with deny files).
	 *
	 * @return string|false
	 */
	public static function dir() {
		$up = wp_upload_dir( null, false );
		if ( ! empty( $up['error'] ) ) {
			return false;
		}
		$dir = trailingslashit( $up['basedir'] ) . self::DIR;
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir;
	}

	/**
	 * Valid id.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public static function valid_id( $id ) {
		return (bool) preg_match( '/^[a-f0-9]{32}$/', (string) $id );
	}

	/**
	 * Whether a stored file exists.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public static function exists( $id ) {
		$dir = self::dir();
		return $dir && self::valid_id( $id ) && file_exists( $dir . '/' . $id . '.bin' );
	}

	/**
	 * Metadata.
	 *
	 * @param string $id Id.
	 * @return array|null
	 */
	public static function meta( $id ) {
		$dir = self::dir();
		if ( ! $dir || ! self::valid_id( $id ) ) {
			return null;
		}
		$all = self::all_meta();
		$m   = isset( $all[ $id ] ) ? $all[ $id ] : null;
		return is_array( $m ) ? array(
			'id'   => $id,
			'name' => isset( $m['name'] ) ? (string) $m['name'] : 'file',
			'mime' => isset( $m['mime'] ) ? (string) $m['mime'] : 'application/octet-stream',
			'size' => isset( $m['size'] ) ? (int) $m['size'] : 0,
		) : null;
	}

	/**
	 * Store an uploaded file ($_FILES entry from the REST request).
	 *
	 * @param array $file   File array.
	 * @param int   $max_mb Max size in MB.
	 * @return array|\WP_Error meta.
	 */
	public static function store( array $file, $max_mb ) {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'care_upload_disabled', __( 'Attachments are not available on this host. Paste a link to the file instead.', 'helix' ), array( 'status' => 403 ) );
		}
		if ( empty( $file['tmp_name'] ) || ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new \WP_Error( 'care_upload', __( 'The file did not upload. Try again.', 'helix' ), array( 'status' => 400 ) );
		}
		$size = (int) $file['size'];
		if ( $size <= 0 || $size > max( 1, (int) $max_mb ) * MB_IN_BYTES ) {
			/* translators: %d: megabytes */
			return new \WP_Error( 'care_upload_size', sprintf( __( 'Files can be up to %d MB.', 'helix' ), (int) $max_mb ), array( 'status' => 400 ) );
		}
		$name  = sanitize_file_name( wp_basename( (string) $file['name'] ) );
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $name, self::allowed() );
		$ext   = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		$map   = self::allowed();
		if ( ! isset( $map[ $ext ] ) || ( ! empty( $check['ext'] ) && $check['ext'] !== $ext && ! ( 'jpeg' === $check['ext'] && 'jpg' === $ext ) ) ) {
			return new \WP_Error( 'care_upload_type', __( 'That file type is not allowed. Use an image, PDF, text, CSV, JSON, ZIP, MP4 or Office file.', 'helix' ), array( 'status' => 400 ) );
		}
		$dir = self::dir();
		if ( ! $dir ) {
			return new \WP_Error( 'care_upload_dir', __( 'The uploads folder is not writable.', 'helix' ), array( 'status' => 500 ) );
		}
		$id     = bin2hex( random_bytes( 16 ) );
		$target = $dir . '/' . $id . '.bin';

		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		// Route the upload to our private Care folder instead of the media library,
		// but use the WordPress upload helper (with MIME validation) rather than
		// raw move_uploaded_file(). The upload_dir filter scopes the rewrite to
		// this single call.
		$filter = static function ( $dirs ) use ( $dir ) {
			$dirs['path']   = $dir;
			$dirs['url']    = '';
			$dirs['subdir'] = '';
			$dirs['basedir'] = $dir;
			$dirs['baseurl'] = '';
			return $dirs;
		};
		add_filter( 'upload_dir', $filter, 100 );

		// Rename to our deterministic .bin name via the unique-filename filter.
		$rename_filter = static function ( $unique, $ext_ignored, $dir_ignored ) use ( $id ) {
			return $id . '.bin';
		};
		add_filter( 'wp_unique_filename', $rename_filter, 100, 3 );

		$result = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'mimes'     => self::allowed(),
			)
		);

		remove_filter( 'upload_dir', $filter, 100 );
		remove_filter( 'wp_unique_filename', $rename_filter, 100 );

		if ( ! is_array( $result ) || ! empty( $result['error'] ) || empty( $result['file'] ) ) {
			return new \WP_Error( 'care_upload_move', isset( $result['error'] ) ? (string) $result['error'] : __( 'The file could not be saved.', 'helix' ), array( 'status' => 500 ) );
		}

		// Confirm the handler wrote to our target; if it placed the file elsewhere
		// (e.g. a collision suffix), relocate it so later reads find it.
		$saved = (string) $result['file'];
		if ( wp_normalize_path( $saved ) !== wp_normalize_path( $target ) ) {
			if ( ! @rename( $saved, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				@unlink( $saved ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				return new \WP_Error( 'care_upload_move', __( 'The file could not be saved.', 'helix' ), array( 'status' => 500 ) );
			}
		}
		$meta = array(
			'name'     => $name,
			'mime'     => $map[ $ext ],
			'size'     => $size,
			'uploaded' => gmdate( 'c' ),
			'user'     => get_current_user_id(),
		);
		$all        = self::all_meta();
		$all[ $id ] = $meta;
		update_option( self::META_OPTION, $all, false );
		return self::meta( $id );
	}

	/**
	 * Stream a file (caller checks permission). Exits.
	 *
	 * @param string $id Id.
	 * @return \WP_Error|void
	 */
	public static function stream( $id ) {
		$meta = self::meta( $id );
		if ( ! $meta || ! self::exists( $id ) ) {
			return new \WP_Error( 'care_file_missing', __( 'That file is no longer available.', 'helix' ), array( 'status' => 404 ) );
		}
		$path = self::dir() . '/' . $id . '.bin';
		nocache_headers();
		header( 'Content-Type: ' . $meta['mime'] );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $meta['name'] ) . '"' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}
}
