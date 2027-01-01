<?php
/**
 * Visual check storage: captures (a set of screenshots), shots (one image) and diffs.
 *
 * @package Helix
 */

namespace Helix\Features\SpeedTests;

use Helix\Core\Events;
use Helix\Core\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Screenshots are rendered in the admin's browser (html2canvas) and uploaded here as
 * compressed WebP/JPEG. Files go to uploads/helix-labs/ with unguessable names, a deny-all
 * .htaccess / web.config, and are only ever served through an authenticated REST route.
 */
final class Visual {

	/**
	 * Folder in uploads.
	 */
	const DIR = 'helix-labs';

	/**
	 * Max decoded upload size per image.
	 */
	const MAX_BYTES = 8388608; // 8 MB.

	/**
	 * Allowed upload types.
	 */
	const MIMES = array(
		'image/webp' => 'webp',
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
	);

	/**
	 * Table name.
	 *
	 * @param string $name captures|shots|diffs.
	 * @return string
	 */
	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_labs_' . $name;
	}

	/**
	 * Base folder (created and protected on demand).
	 *
	 * @return string|\WP_Error
	 */
	public static function base() {
		$up = wp_upload_dir( null, false );
		if ( ! empty( $up['error'] ) ) {
			return new \WP_Error( 'helix_uploads', (string) $up['error'], array( 'status' => 500 ) );
		}
		$base = trailingslashit( $up['basedir'] ) . self::DIR;
		if ( ! is_dir( $base ) && ! wp_mkdir_p( $base ) ) {
			return new \WP_Error( 'helix_labs_dir', __( 'Could not create the screenshot folder in uploads.', 'helix' ), array( 'status' => 500 ) );
		}
		$files = array(
			'.htaccess'  => "# Helix visual check: no direct access.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $body ) {
			$path = trailingslashit( $base ) . $name;
			if ( ! file_exists( $path ) ) {
				file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
		return $base;
	}

	/**
	 * Decode and store a data URL image.
	 *
	 * @param string $data_url data:image/...;base64,...
	 * @return array|\WP_Error { file, mime, bytes, w, h }.
	 */
	public static function store_image( $data_url ) {
		if ( ! preg_match( '#^data:(image/(?:webp|jpeg|png));base64,#', (string) $data_url, $m ) ) {
			return new \WP_Error( 'helix_labs_image', __( 'The screenshot must be a WebP, JPEG or PNG image.', 'helix' ), array( 'status' => 400 ) );
		}
		$raw = base64_decode( substr( (string) $data_url, strlen( $m[0] ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || '' === $raw ) {
			return new \WP_Error( 'helix_labs_image', __( 'The screenshot could not be read.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( strlen( $raw ) > self::MAX_BYTES ) {
			return new \WP_Error( 'helix_labs_image_size', __( 'The screenshot is larger than 8 MB. Lower the maximum page height in Visual check settings.', 'helix' ), array( 'status' => 413 ) );
		}
		$info = function_exists( 'getimagesizefromstring' ) ? @getimagesizefromstring( $raw ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $info || empty( $info['mime'] ) || $info['mime'] !== $m[1] ) {
			return new \WP_Error( 'helix_labs_image', __( 'The uploaded file is not a valid image.', 'helix' ), array( 'status' => 400 ) );
		}
		$base = self::base();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$name = gmdate( 'Ymd' ) . '-' . bin2hex( random_bytes( 16 ) ) . '.' . self::MIMES[ $m[1] ];
		if ( false === file_put_contents( trailingslashit( $base ) . $name, $raw ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new \WP_Error( 'helix_labs_write', __( 'Could not save the screenshot. Check that the uploads folder is writable.', 'helix' ), array( 'status' => 500 ) );
		}
		return array(
			'file'  => $name,
			'mime'  => $m[1],
			'bytes' => strlen( $raw ),
			'w'     => (int) $info[0],
			'h'     => (int) $info[1],
		);
	}

	/**
	 * Absolute path of a stored file ('' when missing or invalid).
	 *
	 * @param string $file File name.
	 * @return string
	 */
	public static function path( $file ) {
		$file = (string) $file;
		if ( ! preg_match( '/^\d{8}-[a-f0-9]{32}\.(webp|jpg|png)$/', $file ) ) {
			return '';
		}
		$base = self::base();
		if ( is_wp_error( $base ) ) {
			return '';
		}
		$path = trailingslashit( $base ) . $file;
		return is_file( $path ) ? $path : '';
	}

	/**
	 * Delete a stored file.
	 *
	 * @param string $file File name.
	 * @return void
	 */
	private static function unlink( $file ) {
		$path = self::path( $file );
		if ( '' !== $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Create a capture.
	 *
	 * @param string $label   Label.
	 * @param string $context manual|safe-updates.
	 * @param string $ref     Reference (e.g. Safe Updates run id).
	 * @param string $role    baseline|capture.
	 * @return int
	 */
	public static function create_capture( $label, $context, $ref, $role ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::t( 'captures' ),
			array(
				'label'      => substr( sanitize_text_field( (string) $label ), 0, 190 ),
				'context'    => in_array( $context, array( 'manual', 'safe-updates' ), true ) ? $context : 'manual',
				'ref'        => substr( sanitize_text_field( (string) $ref ), 0, 64 ),
				'role'       => 'baseline' === $role ? 'baseline' : 'capture',
				'created_by' => get_current_user_id(),
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Raw capture row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function capture_row( $id ) {
		global $wpdb;
		$t = self::t( 'captures' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Add a shot to a capture.
	 *
	 * @param int    $capture_id Capture.
	 * @param string $url        Page URL.
	 * @param int    $viewport   Viewport width.
	 * @param int    $page_h     Full page height in CSS px.
	 * @param string $data_url   Image.
	 * @param string $note       Note (e.g. "cut at 8000 px").
	 * @return array|\WP_Error Shot.
	 */
	public static function add_shot( $capture_id, $url, $viewport, $page_h, $data_url, $note ) {
		global $wpdb;
		$img = self::store_image( $data_url );
		if ( is_wp_error( $img ) ) {
			return $img;
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::t( 'shots' ),
			array(
				'capture_id' => (int) $capture_id,
				'url'        => $url,
				'url_hash'   => md5( $url ),
				'viewport'   => (int) $viewport,
				'img_w'      => $img['w'],
				'img_h'      => $img['h'],
				'page_h'     => max( 0, (int) $page_h ),
				'file'       => $img['file'],
				'mime'       => $img['mime'],
				'bytes'      => $img['bytes'],
				'note'       => substr( sanitize_text_field( (string) $note ), 0, 255 ),
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$id = (int) $wpdb->insert_id;
		$c  = self::t( 'captures' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$c} SET shots = shots + 1, bytes = bytes + %d WHERE id = %d", $img['bytes'], (int) $capture_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return self::shot( $id );
	}

	/**
	 * Shot by id.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function shot( $id ) {
		global $wpdb;
		$t   = self::t( 'shots' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return $row ? self::shape_shot( $row ) : null;
	}

	/**
	 * Raw shot file for streaming.
	 *
	 * @param string $kind shot|diff.
	 * @param int    $id   Id.
	 * @return array|null { path, mime }.
	 */
	public static function file_for( $kind, $id ) {
		global $wpdb;
		$t   = self::t( 'diff' === $kind ? 'diffs' : 'shots' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT file FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! $row ) {
			return null;
		}
		$path = self::path( $row['file'] );
		if ( '' === $path ) {
			return null;
		}
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$mime = array_search( $ext, self::MIMES, true );
		return array(
			'path' => $path,
			'mime' => $mime ? $mime : 'application/octet-stream',
		);
	}

	/**
	 * Captures list (newest first) with their shots.
	 *
	 * @param array $args context, ref, role, page, per_page.
	 * @return array [ items, total ].
	 */
	public static function captures( array $args ) {
		global $wpdb;
		$c     = self::t( 'captures' );
		$where = array( 'shots > 0' );
		$vals  = array();
		foreach ( array( 'context', 'ref', 'role' ) as $k ) {
			if ( ! empty( $args[ $k ] ) ) {
				$where[] = "{$k} = %s";
				$vals[]  = (string) $args[ $k ];
			}
		}
		$per  = max( 1, min( 100, isset( $args['per_page'] ) ? (int) $args['per_page'] : 20 ) );
		$page = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		$sql  = 'FROM ' . $c . ' WHERE ' . implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$total = (int) ( $vals ? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$sql}", $vals ) ) : $wpdb->get_var( "SELECT COUNT(*) {$sql}" ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * {$sql} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $vals, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A );
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::shape_capture( $row, true );
		}
		return array( $items, $total );
	}

	/**
	 * One capture, shaped, with shots.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function capture( $id ) {
		$row = self::capture_row( $id );
		return $row ? self::shape_capture( $row, true ) : null;
	}

	/**
	 * Shape a capture.
	 *
	 * @param array $row        Row.
	 * @param bool  $with_shots Include shots.
	 * @return array
	 */
	private static function shape_capture( array $row, $with_shots ) {
		global $wpdb;
		$out = array(
			'id'         => (int) $row['id'],
			'label'      => (string) $row['label'],
			'context'    => (string) $row['context'],
			'ref'        => (string) $row['ref'],
			'role'       => (string) $row['role'],
			'shots'      => array(),
			'shot_count' => (int) $row['shots'],
			'bytes'      => (int) $row['bytes'],
			'created_by' => (int) $row['created_by'],
			'created_at' => mysql2date( 'c', $row['created_at'] . '+00:00', false ),
		);
		if ( $with_shots ) {
			$t    = self::t( 'shots' );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE capture_id = %d ORDER BY url ASC, viewport DESC", (int) $row['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$out['shots'] = array_map( array( __CLASS__, 'shape_shot' ), (array) $rows );
		}
		return $out;
	}

	/**
	 * Shape a shot.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function shape_shot( array $r ) {
		return array(
			'id'         => (int) $r['id'],
			'capture_id' => (int) $r['capture_id'],
			'url'        => (string) $r['url'],
			'path'       => Psi::path( (string) $r['url'] ),
			'viewport'   => (int) $r['viewport'],
			'width'      => (int) $r['img_w'],
			'height'     => (int) $r['img_h'],
			'page_height' => (int) $r['page_h'],
			'bytes'      => (int) $r['bytes'],
			'note'       => (string) $r['note'],
			'image'      => self::image_url( 'shot', (int) $r['id'] ),
			'created_at' => mysql2date( 'c', $r['created_at'] . '+00:00', false ),
		);
	}

	/**
	 * Authenticated image URL (REST + wp_rest nonce in the query, as <img> cannot send headers).
	 *
	 * @param string $kind shot|diff.
	 * @param int    $id   Id.
	 * @return string
	 */
	public static function image_url( $kind, $id ) {
		return add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( 'helix/v1/labs/visual/' . ( 'diff' === $kind ? 'diffs' : 'shots' ) . '/' . (int) $id . '/image' ) );
	}

	/**
	 * Store a diff result computed in the browser.
	 *
	 * @param array   $d       base_shot, new_shot, diff_percent, diff_pixels, total_pixels, height_change, threshold, regions, image.
	 * @param Feature $feature Feature (alert threshold).
	 * @return array|\WP_Error
	 */
	public static function add_diff( array $d, $feature ) {
		global $wpdb;
		$base = self::shot( (int) $d['base_shot'] );
		$new  = self::shot( (int) $d['new_shot'] );
		if ( ! $base || ! $new ) {
			return new \WP_Error( 'helix_labs_shot', __( 'One of the screenshots no longer exists.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( $base['url'] !== $new['url'] || $base['viewport'] !== $new['viewport'] ) {
			return new \WP_Error( 'helix_labs_mismatch', __( 'Only screenshots of the same page at the same width can be compared.', 'helix' ), array( 'status' => 400 ) );
		}
		$file = '';
		if ( ! empty( $d['image'] ) ) {
			$img = self::store_image( (string) $d['image'] );
			if ( is_wp_error( $img ) ) {
				return $img;
			}
			$file = $img['file'];
		}
		$new_cap = self::capture_row( $new['capture_id'] );
		$regions = array();
		foreach ( array_slice( (array) $d['regions'], 0, 30 ) as $r ) {
			if ( is_array( $r ) ) {
				$regions[] = array_map( 'intval', array_slice( array_values( $r ), 0, 4 ) );
			}
		}
		$pct = max( 0, min( 100, (float) $d['diff_percent'] ) );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::t( 'diffs' ),
			array(
				'base_capture'  => $base['capture_id'],
				'new_capture'   => $new['capture_id'],
				'base_shot'     => $base['id'],
				'new_shot'      => $new['id'],
				'url'           => $new['url'],
				'url_hash'      => md5( $new['url'] ),
				'viewport'      => $new['viewport'],
				'diff_percent'  => round( $pct, 3 ),
				'diff_pixels'   => max( 0, (int) $d['diff_pixels'] ),
				'total_pixels'  => max( 0, (int) $d['total_pixels'] ),
				'height_change' => (int) $d['height_change'],
				'threshold'     => max( 0, min( 1, (float) $d['threshold'] ) ),
				'regions'       => wp_json_encode( $regions ),
				'file'          => $file,
				'context'       => $new_cap ? $new_cap['context'] : 'manual',
				'ref'           => $new_cap ? $new_cap['ref'] : '',
				'created_at'    => current_time( 'mysql', true ),
			)
		);
		$diff  = self::diff( (int) $wpdb->insert_id );
		$alert = (float) $feature->setting( 'visual_alert_percent', 1.0 );
		if ( $diff && $diff['diff_percent'] >= $alert ) {
			Events::emit(
				'labs.visual_changed',
				'safe-updates' === $diff['context'] ? 'medium' : 'low',
				/* translators: 1: percent, 2: path, 3: width */
				sprintf( __( '%1$s%% of %2$s changed at %3$d px', 'helix' ), number_format_i18n( $diff['diff_percent'], 1 ), $diff['path'], $diff['viewport'] ),
				array(
					'diff_id' => $diff['id'],
					'context' => $diff['context'],
					'ref' => $diff['ref'],
				)
			);
			if ( 'safe-updates' === $diff['context'] ) {
				Notifications::add(
					array(
						'type'     => 'labs.visual_changed',
						'severity' => 'medium',
						/* translators: %s: path */
						'title'    => sprintf( __( 'A page looks different after the update: %s', 'helix' ), $diff['path'] ),
						'body'     => __( 'Compare the screenshots in Visual check to see whether the change is expected.', 'helix' ),
						'link'     => admin_url( 'admin.php?page=helix&p=/visual-check&capture=' . (int) $diff['new_capture'] ),
						'dedupe'   => 'labs-visual-' . (int) $diff['new_capture'] . '-' . md5( $diff['url'] . $diff['viewport'] ),
					)
				);
			}
		}
		return $diff;
	}

	/**
	 * One diff.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function diff( $id ) {
		global $wpdb;
		$t   = self::t( 'diffs' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return $row ? self::shape_diff( $row ) : null;
	}

	/**
	 * Diffs list (newest first).
	 *
	 * @param array $args new_capture, context, ref, limit.
	 * @return array[]
	 */
	public static function diffs( array $args ) {
		global $wpdb;
		$t     = self::t( 'diffs' );
		$where = array( '1=1' );
		$vals  = array();
		if ( ! empty( $args['new_capture'] ) ) {
			$where[] = 'new_capture = %d';
			$vals[]  = (int) $args['new_capture'];
		}
		foreach ( array( 'context', 'ref' ) as $k ) {
			if ( ! empty( $args[ $k ] ) ) {
				$where[] = "{$k} = %s";
				$vals[]  = (string) $args[ $k ];
			}
		}
		$vals[] = max( 1, min( 200, isset( $args['limit'] ) ? (int) $args['limit'] : 50 ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d', $vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_map( array( __CLASS__, 'shape_diff' ), (array) $rows );
	}

	/**
	 * Biggest change from the most recent Safe Updates comparison (for the scan module).
	 *
	 * @param int $days Look-back window.
	 * @return array[] Diffs at or over 0 %, newest capture only.
	 */
	public static function latest_update_diffs( $days = 14 ) {
		global $wpdb;
		$t   = self::t( 'diffs' );
		$cap = $wpdb->get_var( $wpdb->prepare( "SELECT new_capture FROM {$t} WHERE context = 'safe-updates' AND created_at >= %s ORDER BY id DESC LIMIT 1", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return $cap ? self::diffs( array( 'new_capture' => (int) $cap ) ) : array();
	}

	/**
	 * Shape a diff.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function shape_diff( array $r ) {
		$regions = $r['regions'] ? json_decode( (string) $r['regions'], true ) : array();
		return array(
			'id'            => (int) $r['id'],
			'base_capture'  => (int) $r['base_capture'],
			'new_capture'   => (int) $r['new_capture'],
			'base_shot'     => (int) $r['base_shot'],
			'new_shot'      => (int) $r['new_shot'],
			'url'           => (string) $r['url'],
			'path'          => Psi::path( (string) $r['url'] ),
			'viewport'      => (int) $r['viewport'],
			'diff_percent'  => (float) $r['diff_percent'],
			'diff_pixels'   => (int) $r['diff_pixels'],
			'total_pixels'  => (int) $r['total_pixels'],
			'height_change' => (int) $r['height_change'],
			'threshold'     => (float) $r['threshold'],
			'regions'       => is_array( $regions ) ? $regions : array(),
			'image'         => '' !== $r['file'] ? self::image_url( 'diff', (int) $r['id'] ) : '',
			'context'       => (string) $r['context'],
			'ref'           => (string) $r['ref'],
			'created_at'    => mysql2date( 'c', $r['created_at'] . '+00:00', false ),
		);
	}

	/**
	 * Delete a capture with its shots, files and diffs.
	 *
	 * @param int $id Capture id.
	 * @return bool
	 */
	public static function delete_capture( $id ) {
		global $wpdb;
		$id = (int) $id;
		$s  = self::t( 'shots' );
		$d  = self::t( 'diffs' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT file FROM {$s} WHERE capture_id = %d", $id ) ) as $f ) {
			self::unlink( $f );
		}
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT file FROM {$d} WHERE base_capture = %d OR new_capture = %d", $id, $id ) ) as $f ) {
			self::unlink( $f );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$d} WHERE base_capture = %d OR new_capture = %d", $id, $id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$s} WHERE capture_id = %d", $id ) );
		$ok = (bool) $wpdb->delete( self::t( 'captures' ), array( 'id' => $id ) );
		// phpcs:enable
		return $ok;
	}

	/**
	 * Keep the newest N captures (and drop empty captures older than a day).
	 *
	 * @param int $keep Keep.
	 * @return int Deleted.
	 */
	public static function prune( $keep ) {
		global $wpdb;
		$c = self::t( 'captures' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		// The newest manual baseline is never pruned: Safe Updates runs add two captures each and
		// would otherwise push the owner's own reference screenshots out.
		$keep_base = (int) $wpdb->get_var( "SELECT id FROM {$c} WHERE shots > 0 AND role = 'baseline' AND context = 'manual' ORDER BY id DESC LIMIT 1" );
		$old       = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$c} WHERE shots > 0 AND id <> %d ORDER BY id DESC LIMIT 1000 OFFSET %d", $keep_base, max( 4, (int) $keep ) ) );
		$empty = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$c} WHERE shots = 0 AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		// phpcs:enable
		$n = 0;
		foreach ( array_merge( $old, $empty ) as $id ) {
			$n += self::delete_capture( (int) $id ) ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Storage used.
	 *
	 * @return array { captures, shots, bytes }.
	 */
	public static function usage() {
		global $wpdb;
		$c   = self::t( 'captures' );
		$row = $wpdb->get_row( "SELECT COUNT(*) AS captures, COALESCE(SUM(shots),0) AS shots, COALESCE(SUM(bytes),0) AS bytes FROM {$c} WHERE shots > 0", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return array(
			'captures' => $row ? (int) $row['captures'] : 0,
			'shots'    => $row ? (int) $row['shots'] : 0,
			'bytes'    => $row ? (int) $row['bytes'] : 0,
		);
	}

	/**
	 * Whether the tables exist.
	 *
	 * @return bool
	 */
	public static function ready() {
		global $wpdb;
		$t = self::t( 'captures' );
		return $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
