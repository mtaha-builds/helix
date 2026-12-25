<?php
/**
 * Local image compression and WebP copies (GD or Imagick through WordPress's image editor).
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

use Helix\Core\Events;
use Helix\Core\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Originals are copied to uploads/helix-speed/originals/ before anything is changed, and every
 * compression starts again from that untouched copy, so running it twice never degrades an
 * image. A compressed file only replaces the original when it is at least 2% smaller. WebP
 * copies are written to uploads/helix-speed/webp/ and never replace anything. Restore copies
 * the originals back and deletes the WebP copies.
 */
final class Images {

	/**
	 * Job type.
	 */
	const JOB = 'speed_images';

	/**
	 * Minimum saving to keep a compressed file.
	 */
	const MIN_GAIN = 0.02;

	/**
	 * Mimes handled.
	 */
	const MIMES = array( 'image/jpeg', 'image/png' );

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_speed_images';
	}

	/**
	 * Whether the table exists (feature schema installed).
	 *
	 * @return bool
	 */
	public static function ready() {
		global $wpdb;
		static $ready = null;
		if ( null === $ready ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ready = self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) );
		}
		return $ready;
	}

	/**
	 * Engine support.
	 *
	 * @return array { engine, jpeg, png, webp }
	 */
	public static function support() {
		require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
		$engine = '';
		if ( extension_loaded( 'imagick' ) && class_exists( '\Imagick', false ) ) {
			$engine = 'Imagick';
		} elseif ( function_exists( 'imagecreatetruecolor' ) ) {
			$engine = 'GD';
		}
		return array(
			'engine' => $engine,
			'jpeg'   => wp_image_editor_supports( array( 'mime_type' => 'image/jpeg' ) ),
			'png'    => wp_image_editor_supports( array( 'mime_type' => 'image/png' ) ),
			'webp'   => wp_image_editor_supports(
				array(
					'mime_type' => 'image/webp',
					'methods'   => array( 'save' ),
				)
			),
		);
	}

	/**
	 * Uploads base dir.
	 *
	 * @return array { basedir, baseurl }
	 */
	private static function uploads() {
		$u = wp_get_upload_dir();
		return array(
			'basedir' => wp_normalize_path( untrailingslashit( $u['basedir'] ) ),
			'baseurl' => set_url_scheme( untrailingslashit( $u['baseurl'] ) ),
		);
	}

	/**
	 * Path relative to uploads, or '' when outside.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function rel( $path ) {
		$u    = self::uploads();
		$path = wp_normalize_path( (string) $path );
		if ( 0 !== strpos( $path, $u['basedir'] . '/' ) || false !== strpos( $path, '/helix-speed/' ) ) {
			return '';
		}
		return substr( $path, strlen( $u['basedir'] ) + 1 );
	}

	/**
	 * WebP copy path for an uploads file.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function webp_path( $path ) {
		$rel = self::rel( $path );
		return '' === $rel ? '' : self::uploads()['basedir'] . '/helix-speed/webp/' . $rel . '.webp';
	}

	/**
	 * URL for a WebP path.
	 *
	 * @param string $webp Path.
	 * @return string
	 */
	public static function webp_url( $webp ) {
		$u   = self::uploads();
		$rel = substr( wp_normalize_path( $webp ), strlen( $u['basedir'] ) + 1 );
		return $u['baseurl'] . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $rel ) ) );
	}

	/**
	 * Backup path for an uploads file.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function backup_path( $path ) {
		$rel = self::rel( $path );
		return '' === $rel ? '' : self::uploads()['basedir'] . '/helix-speed/originals/' . $rel;
	}

	/**
	 * All files of an attachment (full size, scaled original, every generated size).
	 *
	 * @param int $id Attachment id.
	 * @return string[]
	 */
	public static function files( $id ) {
		$file = get_attached_file( $id, true );
		if ( ! $file || ! file_exists( $file ) ) {
			return array();
		}
		$files = array( wp_normalize_path( $file ) );
		$meta  = wp_get_attachment_metadata( $id );
		$dir   = dirname( $file );
		if ( is_array( $meta ) ) {
			if ( ! empty( $meta['original_image'] ) ) {
				$files[] = wp_normalize_path( $dir . '/' . $meta['original_image'] );
			}
			if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $size ) {
					if ( ! empty( $size['file'] ) ) {
						$files[] = wp_normalize_path( $dir . '/' . $size['file'] );
					}
				}
			}
		}
		$out = array();
		foreach ( array_unique( $files ) as $f ) {
			if ( file_exists( $f ) && '' !== self::rel( $f ) ) {
				$out[] = $f;
			}
		}
		return $out;
	}

	/**
	 * Optimise one attachment.
	 *
	 * @param int $id Attachment id.
	 * @return array Row.
	 */
	public static function optimize( $id ) {
		$id      = (int) $id;
		$mime    = (string) get_post_mime_type( $id );
		$quality = max( 40, min( 95, (int) Opt::get( 'image_quality' ) ) );
		$blocked = Opt::blocked();
		$webp_on = Opt::get( 'webp_generate' ) && ! isset( $blocked['webp_generate'] );
		$row     = array(
			'attachment_id' => $id,
			'status'        => 'skipped',
			'mime'          => $mime,
			'files'         => 0,
			'orig_bytes'    => 0,
			'opt_bytes'     => 0,
			'webp_bytes'    => 0,
			'webp_files'    => 0,
			'quality'       => $quality,
			'engine'        => '',
			'message'       => '',
		);
		if ( ! in_array( $mime, self::MIMES, true ) ) {
			$row['message'] = __( 'Only JPEG and PNG images are compressed.', 'helix' );
			return self::save( $row );
		}
		$support       = self::support();
		$row['engine'] = $support['engine'];
		if ( '' === $support['engine'] || ( 'image/jpeg' === $mime && ! $support['jpeg'] ) || ( 'image/png' === $mime && ! $support['png'] ) ) {
			$row['status']  = 'failed';
			$row['message'] = __( 'This server has neither Imagick nor GD with support for this image type.', 'helix' );
			return self::save( $row );
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$changed = 0;
		foreach ( self::files( $id ) as $file ) {
			$backup = self::backup_path( $file );
			if ( '' === $backup ) {
				continue;
			}
			if ( ! file_exists( $backup ) ) {
				if ( ! wp_mkdir_p( dirname( $backup ) ) || ! @copy( $file, $backup ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$row['status']  = 'failed';
					$row['message'] = __( 'Could not save a backup of the original, so nothing was changed.', 'helix' );
					return self::save( $row );
				}
			}
			$orig = (int) filesize( $backup );
			++$row['files'];
			$row['orig_bytes'] += $orig;
			$final              = (int) filesize( $file );

			$tmp = self::encode( $backup, $mime, $quality );
			if ( '' !== $tmp ) {
				$new = (int) filesize( $tmp );
				if ( $new > 0 && $new < $orig * ( 1 - self::MIN_GAIN ) ) {
					if ( @copy( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						$final = $new;
						++$changed;
					}
				} elseif ( $final !== $orig ) {
					// A previous run at another quality left a smaller file; go back to the original.
					@copy( $backup, $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$final = $orig;
				}
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			$row['opt_bytes'] += $final;

			$webp_path = self::webp_path( $file );
			if ( $webp_on && $support['webp'] && '' !== $webp_path ) {
				$w = self::encode( $backup, 'image/webp', $quality );
				if ( '' !== $w ) {
					$wb = (int) filesize( $w );
					if ( $wb > 0 && $wb < $final && wp_mkdir_p( dirname( $webp_path ) ) && @rename( $w, $webp_path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
						$row['webp_bytes'] += $wb;
						++$row['webp_files'];
					} else {
						@unlink( $w ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
						if ( file_exists( $webp_path ) ) {
							@unlink( $webp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
						}
					}
				}
			} elseif ( '' !== $webp_path && file_exists( $webp_path ) && ! $webp_on ) {
				@unlink( $webp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		if ( ! $row['files'] ) {
			$row['status']  = 'failed';
			$row['message'] = __( 'The image file is missing on disk.', 'helix' );
		} elseif ( $changed || $row['webp_files'] ) {
			$row['status'] = 'optimized';
		} else {
			$row['message'] = __( 'Already well compressed: re-encoding would not make it smaller.', 'helix' );
		}
		return self::save( $row );
	}

	/**
	 * Re-encode $src as $mime at $quality into a temp file. Returns '' on failure.
	 *
	 * @param string $src     Source.
	 * @param string $mime    Target mime.
	 * @param int    $quality Quality.
	 * @return string
	 */
	private static function encode( $src, $mime, $quality ) {
		$editor = wp_get_image_editor( $src );
		if ( is_wp_error( $editor ) ) {
			return '';
		}
		$editor->set_quality( $quality );
		$ext  = 'image/webp' === $mime ? 'webp' : ( 'image/png' === $mime ? 'png' : 'jpg' );
		$dir  = self::uploads()['basedir'] . '/helix-speed/tmp';
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		$dest  = $dir . '/' . wp_generate_password( 12, false ) . '.' . $ext;
		$saved = $editor->save( $dest, $mime );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
			return '';
		}
		if ( ! empty( $saved['mime-type'] ) && $saved['mime-type'] !== $mime ) {
			@unlink( $saved['path'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			return ''; // Another plugin changed the output format: do not use it.
		}
		return (string) $saved['path'];
	}

	/**
	 * Restore one attachment from its backups and remove its WebP copies.
	 *
	 * @param int $id Attachment id.
	 * @return bool
	 */
	public static function restore( $id ) {
		$ok = true;
		foreach ( self::files( $id ) as $file ) {
			$backup = self::backup_path( $file );
			if ( '' !== $backup && file_exists( $backup ) ) {
				if ( @copy( $backup, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					@unlink( $backup ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				} else {
					$ok = false;
				}
			}
			$webp = self::webp_path( $file );
			if ( '' !== $webp && file_exists( $webp ) ) {
				@unlink( $webp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		if ( $ok && self::ready() ) {
			global $wpdb;
			$wpdb->delete( self::table(), array( 'attachment_id' => (int) $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $ok;
	}

	/**
	 * Attachment deleted: remove our copies too (WordPress deletes the files themselves).
	 *
	 * @param int $id Attachment id.
	 * @return void
	 */
	public static function on_delete( $id ) {
		foreach ( self::files( $id ) as $file ) {
			foreach ( array( self::backup_path( $file ), self::webp_path( $file ) ) as $copy ) {
				if ( '' !== $copy && file_exists( $copy ) ) {
					@unlink( $copy ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
		}
		if ( self::ready() ) {
			global $wpdb;
			$wpdb->delete( self::table(), array( 'attachment_id' => (int) $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Save a row.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function save( array $row ) {
		global $wpdb;
		$row['message']    = substr( (string) $row['message'], 0, 250 );
		$row['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		if ( self::ready() ) {
			$wpdb->replace( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $row;
	}

	/**
	 * Start a bulk job.
	 *
	 * @param string $mode optimize|restore.
	 * @return string|\WP_Error
	 */
	public static function start( $mode ) {
		$mode = 'restore' === $mode ? 'restore' : 'optimize';
		if ( 'optimize' === $mode && '' === self::support()['engine'] ) {
			return new \WP_Error( 'helix_speed_no_engine', __( 'This server has neither Imagick nor GD, so images cannot be compressed here.', 'helix' ), array( 'status' => 409 ) );
		}
		Events::emit( 'speed.images', 'info', 'restore' === $mode ? __( 'Image restore started', 'helix' ) : __( 'Image compression started', 'helix' ), array( 'mode' => $mode ) );
		return Jobs::start( self::JOB, array( 'mode' => $mode ) );
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor (last attachment id).
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	public static function handle( $cursor, array $args, $deadline ) {
		global $wpdb;
		$mode  = isset( $args['mode'] ) && 'restore' === $args['mode'] ? 'restore' : 'optimize';
		$state = is_array( $cursor ) ? $cursor : array(
			'last'  => 0,
			'done'  => 0,
			'saved' => 0,
			'total' => self::count_candidates( $mode ),
		);
		$posts = $wpdb->posts;
		$table = self::table();
		while ( microtime( true ) < $deadline - 3 ) {
			if ( 'restore' === $mode ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM {$table} WHERE attachment_id > %d ORDER BY attachment_id ASC LIMIT 5", (int) $state['last'] ) );
			} else {
				$quality = max( 40, min( 95, (int) Opt::get( 'image_quality' ) ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$posts} p LEFT JOIN {$table} i ON i.attachment_id = p.ID AND i.quality = %d AND i.status IN ('optimized','skipped') WHERE p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg','image/png') AND p.ID > %d AND i.attachment_id IS NULL ORDER BY p.ID ASC LIMIT 5", $quality, (int) $state['last'] ) );
			}
			if ( ! $ids ) {
				return array(
					'cursor'   => null,
					'done'     => true,
					'progress' => $state['total'],
					'total'    => $state['total'],
					'message'  => 'restore' === $mode
						/* translators: %d: count */
						? sprintf( _n( 'Restored %d image.', 'Restored %d images.', $state['done'], 'helix' ), $state['done'] )
						/* translators: 1: count, 2: size */
						: sprintf( __( 'Processed %1$d images, saved %2$s.', 'helix' ), $state['done'], size_format( $state['saved'] ) ),
					'result'   => $state,
				);
			}
			foreach ( $ids as $id ) {
				if ( microtime( true ) >= $deadline - 2 ) {
					break;
				}
				$state['last'] = (int) $id;
				++$state['done'];
				if ( 'restore' === $mode ) {
					self::restore( (int) $id );
				} else {
					$row             = self::optimize( (int) $id );
					$state['saved'] += max( 0, (int) $row['orig_bytes'] - (int) $row['opt_bytes'] );
				}
			}
		}
		return array(
			'cursor'   => $state,
			'done'     => false,
			'progress' => min( $state['done'], max( 1, $state['total'] ) ),
			'total'    => max( 1, $state['total'] ),
			/* translators: 1: done, 2: total */
			'message'  => sprintf( __( '%1$d of %2$d images', 'helix' ), $state['done'], $state['total'] ),
			'result'   => null,
		);
	}

	/**
	 * Images left to process.
	 *
	 * @param string $mode Mode.
	 * @return int
	 */
	public static function count_candidates( $mode ) {
		global $wpdb;
		$table = self::table();
		if ( 'restore' === $mode ) {
			return self::ready() ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}
		$quality = max( 40, min( 95, (int) Opt::get( 'image_quality' ) ) );
		$posts   = $wpdb->posts;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$posts} p LEFT JOIN {$table} i ON i.attachment_id = p.ID AND i.quality = %d AND i.status IN ('optimized','skipped') WHERE p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg','image/png') AND i.attachment_id IS NULL", $quality ) );
	}

	/**
	 * Mark every processed image for a fresh pass (used when the WebP option changes, so the next
	 * "Compress library" adds or removes WebP copies). Files are untouched until then.
	 *
	 * @return void
	 */
	public static function invalidate() {
		global $wpdb;
		if ( self::ready() ) {
			$table = self::table();
			$wpdb->query( "UPDATE {$table} SET quality = 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Library stats.
	 *
	 * @return array
	 */
	public static function stats() {
		global $wpdb;
		$posts = $wpdb->posts;
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/jpeg','image/png')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$out   = array(
			'total'      => $total,
			'optimized'  => 0,
			'skipped'    => 0,
			'failed'     => 0,
			'orig_bytes' => 0,
			'opt_bytes'  => 0,
			'saved'      => 0,
			'webp'       => 0,
			'webp_bytes' => 0,
			'pending'    => $total,
		);
		if ( ! self::ready() ) {
			return $out;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) n, SUM(orig_bytes) o, SUM(opt_bytes) b, SUM(webp_files) w, SUM(webp_bytes) wb FROM {$table} GROUP BY status", ARRAY_A );
		foreach ( (array) $rows as $r ) {
			if ( isset( $out[ $r['status'] ] ) ) {
				$out[ $r['status'] ] = (int) $r['n'];
			}
			$out['orig_bytes'] += (int) $r['o'];
			$out['opt_bytes']  += (int) $r['b'];
			$out['webp']       += (int) $r['w'];
			$out['webp_bytes'] += (int) $r['wb'];
		}
		$out['saved']   = max( 0, $out['orig_bytes'] - $out['opt_bytes'] );
		$out['pending'] = self::count_candidates( 'optimize' );
		return $out;
	}

	/**
	 * Paged list for the UI.
	 *
	 * @param int    $page     Page.
	 * @param int    $per_page Per page.
	 * @param string $status   Status filter.
	 * @return array
	 */
	public static function items( $page, $per_page, $status ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}
		$table = self::table();
		$where = '' !== $status ? $wpdb->prepare( 'WHERE status = %s', $status ) : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where}" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY updated_at DESC LIMIT %d OFFSET %d", $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
		$items = array();
		foreach ( (array) $rows as $r ) {
			$id      = (int) $r['attachment_id'];
			$thumb   = wp_get_attachment_image_src( $id, 'thumbnail' );
			$items[] = array(
				'id'         => $id,
				'title'      => get_the_title( $id ),
				'thumb'      => $thumb ? $thumb[0] : '',
				'edit'       => get_edit_post_link( $id, 'raw' ),
				'status'     => $r['status'],
				'files'      => (int) $r['files'],
				'orig_bytes' => (int) $r['orig_bytes'],
				'opt_bytes'  => (int) $r['opt_bytes'],
				'webp_bytes' => (int) $r['webp_bytes'],
				'webp_files' => (int) $r['webp_files'],
				'quality'    => (int) $r['quality'],
				'engine'     => $r['engine'],
				'message'    => $r['message'],
				'updated_at' => mysql_to_rfc3339( $r['updated_at'] ),
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Large JPEG/PNG originals not processed by Helix (for the scan finding). Reads attachment
	 * metadata filesize (WordPress 6.0+), so no files are opened.
	 *
	 * @param int $min_bytes Threshold.
	 * @return array { count, bytes, examples[] }
	 */
	public static function heavy_unprocessed( $min_bytes = 307200 ) {
		global $wpdb;
		$posts = $wpdb->posts;
		$meta  = $wpdb->postmeta;
		$join  = self::ready() ? 'LEFT JOIN ' . self::table() . " i ON i.attachment_id = p.ID AND i.status = 'optimized'" : '';
		$cond  = self::ready() ? 'AND i.attachment_id IS NULL' : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT p.ID, p.post_title, m.meta_value FROM {$posts} p INNER JOIN {$meta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_metadata' {$join} WHERE p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg','image/png') {$cond} ORDER BY p.ID DESC LIMIT 1500", ARRAY_A );
		$out = array(
			'count'    => 0,
			'bytes'    => 0,
			'examples' => array(),
		);
		foreach ( (array) $rows as $r ) {
			$m    = maybe_unserialize( $r['meta_value'] );
			$size = is_array( $m ) && isset( $m['filesize'] ) ? (int) $m['filesize'] : 0;
			if ( $size >= $min_bytes ) {
				++$out['count'];
				$out['bytes'] += $size;
				if ( count( $out['examples'] ) < 10 ) {
					$out['examples'][] = ( '' !== $r['post_title'] ? $r['post_title'] : '#' . $r['ID'] ) . ' (' . size_format( $size ) . ')';
				}
			}
		}
		return $out;
	}
}
