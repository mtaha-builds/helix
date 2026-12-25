<?php
/**
 * Media and storage diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Core\Settings;
use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;

/**
 * Read-only inspection of the uploads directory and the media library. Never deletes,
 * moves or regenerates media.
 */
class MediaModule extends Module {

	/**
	 * Attachments per batch.
	 */
	const BATCH = 200;

	/**
	 * Seconds one pass of a batched check may use.
	 */
	const PASS_SECONDS = 2.0;

	/**
	 * Files above this size count as large (filterable: helix_media_large_file_bytes).
	 */
	const LARGE_FILE_BYTES = 2097152;

	/**
	 * Maximum files counted when estimating the uploads size.
	 */
	const DISK_FILE_CAP = 200000;

	/**
	 * Maximum passes for the uploads size estimate.
	 */
	const DISK_MAX_PASSES = 30;

	/**
	 * Files sampled when looking for possibly orphaned files.
	 */
	const ORPHAN_SAMPLE = 400;

	/**
	 * Items kept in evidence lists.
	 */
	const SAMPLE = 25;

	/**
	 * Plugin directory fragments of media offload / CDN storage plugins.
	 *
	 * @var string[]
	 */
	const OFFLOAD_PLUGINS = array( 'amazon-s3-and-cloudfront', 'wp-offload-media', 'ilab-media-tools', 'media-cloud', 'wp-stateless', 'cloudinary', 'offload-media', 'wp-cloud-storage', 'bunnycdn-offload', 'next3-offload' );

	/**
	 * Plugin directory fragments of SVG sanitising plugins.
	 *
	 * @var string[]
	 */
	const SVG_SANITIZERS = array( 'safe-svg', 'svg-support', 'wp-svg-images', 'enable-svg' );

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'media';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Media & storage', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Uploads directory, missing files, large media and disk usage.', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function checks(): array {
		return array(
			'uploads_dir'   => __( 'Uploads directory', 'helix' ),
			'missing_files' => __( 'Attachments with missing files', 'helix' ),
			'large_files'   => __( 'Large media files', 'helix' ),
			'file_types'    => __( 'Unusual or risky file types', 'helix' ),
			'metadata'      => __( 'Image dimensions and metadata', 'helix' ),
			'orphan_files'  => __( 'Possibly orphaned files (sampled)', 'helix' ),
			'disk_usage'    => __( 'Uploads disk usage (estimate)', 'helix' ),
			'disk_space'    => __( 'Free disk space', 'helix' ),
		);
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Scan context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'uploads_dir':
				return $this->check_uploads_dir( $check );
			case 'missing_files':
				return $this->check_missing_files( $check, $ctx );
			case 'large_files':
				return $this->check_large_files( $check, $ctx );
			case 'file_types':
				return $this->check_file_types( $check );
			case 'metadata':
				return $this->check_metadata( $check, $ctx );
			case 'orphan_files':
				return $this->check_orphan_files( $check, $ctx );
			case 'disk_usage':
				return $this->check_disk_usage( $check, $ctx );
			case 'disk_space':
				return $this->check_disk_space( $check );
		}
		return $this->unknown_check( $check );
	}

	// Helpers.

	/**
	 * Upload dir info without creating any directory.
	 *
	 * @return array
	 */
	private function uploads() {
		$dir = wp_upload_dir( null, false );
		return is_array( $dir ) ? $dir : array( 'error' => __( 'Unknown upload directory.', 'helix' ) );
	}

	/**
	 * Recommendation array with defaults.
	 *
	 * @param array $r Values.
	 * @return array
	 */
	private function rec( array $r ) {
		return array_merge(
			array(
				'developer_required' => false,
				'hosting_access'     => false,
			),
			$r
		);
	}

	/**
	 * Large file threshold in bytes.
	 *
	 * @return int
	 */
	private function large_threshold() {
		$bytes = (int) apply_filters( 'helix_media_large_file_bytes', self::LARGE_FILE_BYTES );
		return $bytes > 0 ? $bytes : self::LARGE_FILE_BYTES;
	}

	/**
	 * Active plugin basenames (site and network).
	 *
	 * @return string[]
	 */
	private function active_plugins() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_map( 'strval', $active );
	}

	/**
	 * Active plugins matching directory fragments.
	 *
	 * @param string[] $fragments Fragments.
	 * @return string[] Plugin directory slugs.
	 */
	private function active_matching( array $fragments ) {
		$out = array();
		foreach ( $this->active_plugins() as $basename ) {
			$dir = strtolower( strtok( $basename, '/' ) );
			foreach ( $fragments as $fragment ) {
				if ( false !== strpos( $dir, $fragment ) ) {
					$out[] = $dir;
					break;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Absolute path of an attachment file from its _wp_attached_file value (unfiltered).
	 *
	 * @param string $meta    Meta value.
	 * @param array  $uploads Upload dir.
	 * @return string '' when there is no reference.
	 */
	private function attached_path( $meta, array $uploads ) {
		$meta = (string) $meta;
		if ( '' === $meta ) {
			return '';
		}
		if ( path_is_absolute( $meta ) || false !== strpos( $meta, '://' ) ) {
			return $meta;
		}
		return trailingslashit( (string) $uploads['basedir'] ) . ltrim( $meta, '/' );
	}

	/**
	 * Fetch one batch of attachments with their attached file (and optionally metadata).
	 *
	 * @param int    $after     Last ID handled.
	 * @param bool   $with_meta Include _wp_attachment_metadata.
	 * @param string $mime_like Restrict to MIME types LIKE this (e.g. image/%).
	 * @return array
	 */
	private function batch( $after, $with_meta = false, $mime_like = '' ) {
		global $wpdb;
		// Correlated sub-selects use the post_id index and never duplicate rows.
		$select = "p.ID, p.post_mime_type, ( SELECT f.meta_value FROM {$wpdb->postmeta} f WHERE f.post_id = p.ID AND f.meta_key = '_wp_attached_file' LIMIT 1 ) AS attached";
		if ( $with_meta ) {
			$select .= ", ( SELECT m.meta_value FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_wp_attachment_metadata' LIMIT 1 ) AS metadata";
		}
		$where = "p.post_type = 'attachment' AND p.ID > %d";
		$args  = array( (int) $after );
		if ( '' !== $mime_like ) {
			$where .= ' AND p.post_mime_type LIKE %s';
			$args[] = $mime_like;
		}
		$args[] = self::BATCH;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql  = $wpdb->prepare( "SELECT {$select} FROM {$wpdb->posts} p WHERE {$where} ORDER BY p.ID ASC LIMIT %d", $args );
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Total attachments (optionally by MIME LIKE).
	 *
	 * @param string $mime_like MIME LIKE pattern.
	 * @return int
	 */
	private function attachment_total( $mime_like = '' ) {
		global $wpdb;
		if ( '' === $mime_like ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s", $mime_like ) );
	}

	/**
	 * Run batches until the pass budget is used. Calls $fn( $row, &$acc ) per attachment.
	 *
	 * @param string      $check     Check slug.
	 * @param ScanContext $ctx       Context.
	 * @param array       $acc       Accumulator (by ref).
	 * @param callable    $fn        Per-row callback.
	 * @param bool        $with_meta Fetch metadata.
	 * @param string      $mime_like MIME LIKE.
	 * @return bool True when all attachments were handled.
	 */
	private function walk_batches( $check, ScanContext $ctx, array &$acc, callable $fn, $with_meta = false, $mime_like = '' ) {
		$start  = microtime( true );
		$budget = min( self::PASS_SECONDS, max( 0.5, $ctx->time_left() - 0.3 ) );
		$cursor = $ctx->cursor( $check );
		while ( true ) {
			$rows = $this->batch( $cursor, $with_meta, $mime_like );
			if ( empty( $rows ) ) {
				$ctx->set_cursor( $check, $cursor );
				return true;
			}
			foreach ( $rows as $i => $row ) {
				call_user_func_array( $fn, array( $row, &$acc ) );
				$cursor = (int) $row['ID'];
				++$acc['checked'];
				// Slow (cold or network) file systems: stop inside a batch, the cursor keeps the position.
				if ( 0 === ( $i + 1 ) % 25 && microtime( true ) - $start > $budget ) {
					$ctx->set_cursor( $check, $cursor );
					return false;
				}
			}
			if ( count( $rows ) < self::BATCH ) {
				$ctx->set_cursor( $check, $cursor );
				return true;
			}
			if ( microtime( true ) - $start > $budget ) {
				$ctx->set_cursor( $check, $cursor );
				return false;
			}
		}
	}

	/**
	 * Partial "still working" result for a batched check.
	 *
	 * @param CheckResult $result Result.
	 * @param int         $done   Done.
	 * @param int         $total  Total.
	 * @return CheckResult
	 */
	private function partial( CheckResult $result, $done, $total ) {
		return $result->status( 'info' )->message(
			/* translators: 1: attachments checked, 2: total */
			sprintf( __( 'Checked %1$d of %2$d attachments…', 'helix' ), $done, $total )
		);
	}

	/**
	 * Relative path for display.
	 *
	 * @param string $abs Absolute path.
	 * @return string
	 */
	private function rel( $abs ) {
		return Environment::relative_path( (string) $abs );
	}

	// Checks.

	/**
	 * Upload directory availability and writability.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_uploads_dir( $check ) {
		$result  = $this->result( $check );
		$uploads = $this->uploads();
		$error   = isset( $uploads['error'] ) ? $uploads['error'] : false;
		$basedir = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
		$exists  = '' !== $basedir && is_dir( $basedir );
		$write   = $exists && wp_is_writable( $basedir );
		$month   = isset( $uploads['path'] ) ? (string) $uploads['path'] : '';

		$data = array(
			'basedir'           => '' !== $basedir ? $this->rel( $basedir ) : '',
			'baseurl'           => isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '',
			'current_subdir'    => isset( $uploads['subdir'] ) ? (string) $uploads['subdir'] : '',
			'exists'            => $exists,
			'writable'          => $write,
			'month_dir_exists'  => '' !== $month && is_dir( $month ),
			'year_month'        => (bool) get_option( 'uploads_use_yearmonth_folders' ),
			'upload_path'       => (string) get_option( 'upload_path' ),
			'upload_url_path'   => (string) get_option( 'upload_url_path' ),
			'uploads_constant'  => defined( 'UPLOADS' ),
			'max_upload_size'   => (int) wp_max_upload_size(),
			'max_upload_size_h' => Environment::format_bytes( (int) wp_max_upload_size() ),
		);
		$result->data( $data );

		if ( $error || ! $exists ) {
			$message = $error ? wp_strip_all_tags( (string) $error ) : __( 'The uploads directory does not exist.', 'helix' );
			return $result->status( 'fail' )
				->message( $message )
				->finding(
					$this->finding( $check, 'high', __( 'Uploads directory is not available', 'helix' ) )
						->confidence( 'confirmed' )
						->description( $message )
						->evidence(
							array(
								'basedir' => $data['basedir'],
								'error'   => $error ? (string) $error : '',
							)
						)
						->source( 'config' )
						->fingerprint_parts( array( 'media', 'uploads_dir', 'unavailable' ) )
						->recommendation(
							$this->rec(
								array(
									'what'           => __( 'WordPress cannot use its uploads directory.', 'helix' ),
									'why'            => __( 'Media uploads, generated images and many plugin files are stored there.', 'helix' ),
									'impact'         => __( 'Uploads fail and images can be missing on the site.', 'helix' ),
									'how'            => __( 'Create wp-content/uploads (or the configured folder) and give the web server user write access; check the "upload_path" option and the UPLOADS constant.', 'helix' ),
									'where'          => __( 'File system, Settings › Media (upload_path) or wp-config.php (UPLOADS)', 'helix' ),
									'priority'       => 'high',
									'hosting_access' => true,
								)
							)
						)
				);
		}

		$status = 'pass';
		if ( ! $write ) {
			$status = 'fail';
			$result->finding(
				$this->finding( $check, 'high', __( 'Uploads directory is not writable', 'helix' ) )
					->confidence( 'confirmed' )
					->description( __( 'PHP cannot write to the uploads directory.', 'helix' ) )
					->evidence( array( 'basedir' => $data['basedir'] ) )
					->source( 'server' )
					->fingerprint_parts( array( 'media', 'uploads_dir', 'not_writable' ) )
					->recommendation(
						$this->rec(
							array(
								'what'           => __( 'The uploads folder is read-only for WordPress.', 'helix' ),
								'why'            => __( 'New media and generated image sizes are written there.', 'helix' ),
								'impact'         => __( 'Media uploads and image editing fail; some plugins cannot save files.', 'helix' ),
								'how'            => __( 'Give the web server user write permission on the folder (typically 755 for directories, owned by the PHP user).', 'helix' ),
								'current'        => __( 'not writable', 'helix' ),
								'suggested'      => __( 'writable by the web server user', 'helix' ),
								'where'          => $data['basedir'],
								'priority'       => 'high',
								'hosting_access' => true,
							)
						)
					)
			);
		}

		$home_https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
		$base_http  = 'http' === wp_parse_url( $data['baseurl'], PHP_URL_SCHEME );
		if ( $home_https && $base_http ) {
			$status = 'fail' === $status ? 'fail' : 'warn';
			$result->finding(
				$this->finding( $check, 'medium', __( 'Uploads URL uses http on an https site', 'helix' ) )
					->confidence( 'likely' )
					->description( __( 'The site is served over https but media URLs are generated with http.', 'helix' ) )
					->evidence(
						array(
							'baseurl' => $data['baseurl'],
							'home'    => home_url(),
						)
					)
					->source( 'config' )
					->fingerprint_parts( array( 'media', 'uploads_dir', 'http_baseurl' ) )
					->recommendation(
						$this->rec(
							array(
								'what'      => __( 'Media URLs are insecure.', 'helix' ),
								'why'       => __( 'Browsers block or warn about http content on https pages (mixed content).', 'helix' ),
								'impact'    => __( 'Images may not load and the padlock can disappear.', 'helix' ),
								'how'       => __( 'Set the "upload_url_path" option (or the code that filters upload_dir) to an https URL, or clear it so WordPress derives the URL from the site address.', 'helix' ),
								'current'   => $data['baseurl'],
								'suggested' => set_url_scheme( $data['baseurl'], 'https' ),
								'where'     => __( 'upload_url_path option or an upload_dir filter', 'helix' ),
								'priority'  => 'medium',
							)
						)
					)
			);
		}

		$message = $write
			/* translators: 1: relative path, 2: max upload size */
			? sprintf( __( 'Uploads directory %1$s exists and is writable (max upload %2$s).', 'helix' ), $data['basedir'], $data['max_upload_size_h'] )
			/* translators: %s: relative path */
			: sprintf( __( 'Uploads directory %s is not writable.', 'helix' ), $data['basedir'] );
		return $result->status( $status )->message( $message );
	}

	/**
	 * Attachments whose files are missing (batched).
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_missing_files( $check, ScanContext $ctx ) {
		$result  = $this->result( $check );
		$uploads = $this->uploads();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return $result->status( 'skip' )
				->message( __( 'The uploads directory is not available.', 'helix' ) )
				->limitation( __( 'Attachment files cannot be checked without a usable uploads directory.', 'helix' ) );
		}
		$key = 'media_missing';
		$acc = $ctx->state( $key );
		if ( ! is_array( $acc ) ) {
			$acc = array(
				'total'   => $this->attachment_total(),
				'checked' => 0,
				'missing' => 0,
				'no_ref'  => 0,
				'remote'  => 0,
				'sample'  => array(),
			);
			$ctx->set_cursor( $check, 0 );
		}

		$done = $this->walk_batches(
			$check,
			$ctx,
			$acc,
			function ( $row, &$acc ) use ( $uploads ) {
				$path = $this->attached_path( $row['attached'], $uploads );
				if ( '' === $path ) {
					++$acc['no_ref'];
					return;
				}
				if ( false !== strpos( $path, '://' ) ) {
					++$acc['remote'];
					return;
				}
				if ( ! file_exists( $path ) ) {
					++$acc['missing'];
					if ( count( $acc['sample'] ) < self::SAMPLE ) {
						$acc['sample'][] = array(
							'id'   => (int) $row['ID'],
							'file' => $this->rel( $path ),
							'mime' => (string) $row['post_mime_type'],
						);
					}
				}
			}
		);
		if ( ! $done ) {
			$ctx->set_state( $key, $acc );
			$ctx->again( $check );
			return $this->partial( $result, $acc['checked'], $acc['total'] );
		}
		$ctx->set_state( $key, null );

		$offload = $this->active_matching( self::OFFLOAD_PLUGINS );
		$result->data(
			array(
				'attachments'     => $acc['checked'],
				'missing'         => $acc['missing'],
				'no_reference'    => $acc['no_ref'],
				'remote'          => $acc['remote'],
				'offload_plugins' => $offload,
				'sample'          => $acc['sample'],
			)
		);
		if ( $acc['remote'] > 0 ) {
			$result->limitation( __( 'Attachments stored on a remote stream (such as s3://) were not checked.', 'helix' ) );
		}
		if ( ! empty( $offload ) ) {
			$result->limitation( __( 'A media offload plugin is active; files it moved to cloud storage can be missing locally on purpose.', 'helix' ) );
		}

		if ( 0 === $acc['missing'] ) {
			return $result->status( 'pass' )->message(
				/* translators: %d: number of attachments */
				sprintf( __( 'All %d attachment files exist.', 'helix' ), $acc['checked'] - $acc['no_ref'] - $acc['remote'] )
			);
		}

		$share    = $acc['checked'] > 0 ? $acc['missing'] / $acc['checked'] : 0;
		$severity = ( $acc['missing'] >= 20 || $share >= 0.1 ) ? 'medium' : 'low';
		return $result->status( 'warn' )
			->message(
				/* translators: 1: missing, 2: checked */
				sprintf( __( '%1$d of %2$d attachments point to files that do not exist.', 'helix' ), $acc['missing'], $acc['checked'] )
			)
			->finding(
				$this->finding( $check, $severity, __( 'Media library files are missing', 'helix' ) )
					->confidence( empty( $offload ) ? 'confirmed' : 'possible' )
					/* translators: %d: number of attachments */
					->description( sprintf( _n( '%d attachment exists in the media library but its file is not on disk.', '%d attachments exist in the media library but their files are not on disk.', $acc['missing'], 'helix' ), $acc['missing'] ) )
					->evidence(
						array(
							'missing' => $acc['missing'],
							'checked' => $acc['checked'],
							'sample'  => $acc['sample'],
							'offload' => $offload,
						)
					)
					->source( 'other', 'uploads' )
					->fingerprint_parts( array( 'media', 'missing_files' ) )
					->recommendation(
						$this->rec(
							array(
								'what'           => __( 'Attachment records point to files that were deleted or never copied.', 'helix' ),
								'why'            => __( 'This often happens after a migration that copied the database but not all of wp-content/uploads, or after files were removed by FTP.', 'helix' ),
								'impact'         => __( 'Broken images and download links wherever these attachments are used.', 'helix' ),
								'how'            => __( 'Restore the missing files from a backup or the original server into the listed paths. Delete attachments that are no longer needed from the Media Library yourself; Helix never deletes media.', 'helix' ),
								'where'          => $this->rel( (string) $uploads['basedir'] ),
								'priority'       => $severity,
								'hosting_access' => true,
							)
						)
					)
			);
	}

	/**
	 * Large media files (batched).
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_large_files( $check, ScanContext $ctx ) {
		$result  = $this->result( $check );
		$uploads = $this->uploads();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return $result->status( 'skip' )
				->message( __( 'The uploads directory is not available.', 'helix' ) )
				->limitation( __( 'File sizes cannot be read without a usable uploads directory.', 'helix' ) );
		}
		$limit = $this->large_threshold();
		$key   = 'media_large';
		$acc   = $ctx->state( $key );
		if ( ! is_array( $acc ) ) {
			$acc = array(
				'total'        => $this->attachment_total(),
				'checked'      => 0,
				'bytes'        => 0,
				'images'       => 0,
				'images_bytes' => 0,
				'others'       => 0,
				'others_bytes' => 0,
				'top_images'   => array(),
				'top_others'   => array(),
			);
			$ctx->set_cursor( $check, 0 );
		}

		$keep = static function ( array $list, array $item ) {
			$list[] = $item;
			usort(
				$list,
				static function ( $a, $b ) {
					return $b['bytes'] - $a['bytes'];
				}
			);
			return array_slice( $list, 0, 15 );
		};

		$done = $this->walk_batches(
			$check,
			$ctx,
			$acc,
			function ( $row, &$acc ) use ( $uploads, $limit, $keep ) {
				$path = $this->attached_path( $row['attached'], $uploads );
				if ( '' === $path || false !== strpos( $path, '://' ) || ! is_file( $path ) ) {
					return;
				}
				$size          = (int) filesize( $path );
				$acc['bytes'] += $size;
				if ( $size < $limit ) {
					return;
				}
				$mime  = (string) $row['post_mime_type'];
				$item  = array(
					'id'     => (int) $row['ID'],
					'file'   => $this->rel( $path ),
					'mime'   => $mime,
					'bytes'  => $size,
					'size_h' => Environment::format_bytes( $size ),
				);
				$image = 0 === strpos( $mime, 'image/' ) && 'image/svg+xml' !== $mime;
				if ( $image ) {
					++$acc['images'];
					$acc['images_bytes'] += $size;
					$acc['top_images']    = $keep( $acc['top_images'], $item );
				} else {
					++$acc['others'];
					$acc['others_bytes'] += $size;
					$acc['top_others']    = $keep( $acc['top_others'], $item );
				}
			}
		);
		if ( ! $done ) {
			$ctx->set_state( $key, $acc );
			$ctx->again( $check );
			return $this->partial( $result, $acc['checked'], $acc['total'] );
		}
		$ctx->set_state( $key, null );

		$result->data(
			array(
				'threshold'      => $limit,
				'threshold_h'    => Environment::format_bytes( $limit ),
				'attachments'    => $acc['checked'],
				'library_bytes'  => $acc['bytes'],
				'library_size_h' => Environment::format_bytes( $acc['bytes'] ),
				'large_images'   => $acc['images'],
				'large_others'   => $acc['others'],
				'top_images'     => $acc['top_images'],
				'top_others'     => $acc['top_others'],
			)
		);
		$result->limitation( __( 'Only the main file of each attachment is measured (for scaled images, the scaled copy WordPress serves). Large videos, PDFs and archives are listed for information only.', 'helix' ) );

		$message = sprintf(
			/* translators: 1: large images, 2: other large files, 3: threshold */
			__( '%1$d images and %2$d other files are larger than %3$s.', 'helix' ),
			$acc['images'],
			$acc['others'],
			Environment::format_bytes( $limit )
		);
		if ( 0 === $acc['images'] ) {
			return $result->status( $acc['others'] > 0 ? 'info' : 'pass' )->message( $message );
		}

		$severity = $acc['images'] >= 20 ? 'medium' : 'low';
		return $result->status( 'warn' )
			->message( $message )
			->finding(
				$this->finding( $check, $severity, __( 'Large image files in the media library', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'confirmed' )
					/* translators: 1: number of images, 2: threshold, 3: total size */
					->description( sprintf( _n( '%1$d image is larger than %2$s (%3$s in total).', '%1$d images are larger than %2$s (%3$s in total).', $acc['images'], 'helix' ), $acc['images'], Environment::format_bytes( $limit ), Environment::format_bytes( $acc['images_bytes'] ) ) )
					->evidence(
						array(
							'count'     => $acc['images'],
							'threshold' => $limit,
							'largest'   => $acc['top_images'],
						)
					)
					->source( 'other', 'uploads' )
					->fingerprint_parts( array( 'media', 'large_files', 'images' ) )
					->recommendation(
						$this->rec(
							array(
								'what'      => __( 'Image files are heavier than needed for the web.', 'helix' ),
								'why'       => __( 'Large originals are slow to download where they are used at full size, and inflate backups and disk use.', 'helix' ),
								'impact'    => __( 'Slower pages on mobile connections, especially for hero and background images.', 'helix' ),
								'how'       => __( 'Re-export the images at the size they are displayed, compress them (WebP or AVIF where possible) and replace them in the Media Library, or use an image optimisation plugin.', 'helix' ),
								/* translators: %s: size */
								'suggested' => sprintf( __( 'under %s per image; most content images need well under 500 KB', 'helix' ), Environment::format_bytes( $limit ) ),
								'where'     => __( 'Media Library', 'helix' ),
								'priority'  => $severity,
							)
						)
					)
			);
	}

	/**
	 * Unusual or risky file types (aggregate queries, no batching needed).
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_file_types( $check ) {
		global $wpdb;
		$result = $this->result( $check );

		$rows    = $wpdb->get_results( "SELECT post_mime_type AS mime, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = 'attachment' GROUP BY post_mime_type ORDER BY n DESC", ARRAY_A );
		$known   = array_values( wp_get_mime_types() );
		$allowed = array_values( get_allowed_mime_types() );
		$types   = array();
		$unknown = array();
		$custom  = array();
		foreach ( (array) $rows as $row ) {
			$mime           = (string) $row['mime'];
			$types[ $mime ] = (int) $row['n'];
			if ( in_array( $mime, $known, true ) ) {
				continue;
			}
			if ( in_array( $mime, $allowed, true ) ) {
				$custom[ $mime ] = (int) $row['n'];
			} else {
				$unknown[ $mime ] = (int) $row['n'];
			}
		}

		$danger_re = '\\.(php[0-9]?|phtml|phar|pht|phps|cgi|pl|py|sh|bash|exe|bat|cmd|com|dll|msi|jsp|asp|aspx|htaccess)$';
		$active_re = '\\.(html?|shtml|xhtml|js|mjs|swf)$';
		$svg_re    = '\\.(svg|svgz)$';
		$patterns  = array(
			'danger' => $danger_re,
			'active' => $active_re,
			'svg'    => $svg_re,
		);
		$lists     = array();
		foreach ( $patterns as $kind => $re ) {
			$lists[ $kind ] = array(
				'count'  => 0,
				'sample' => array(),
			);
		}
		// One query for all risky extensions, classified in PHP.
		$any   = '\\.(php[0-9]?|phtml|phar|pht|phps|cgi|pl|py|sh|bash|exe|bat|cmd|com|dll|msi|jsp|asp|aspx|htaccess|html?|shtml|xhtml|js|mjs|swf|svgz?)$';
		$cap   = 5000;
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value REGEXP %s ORDER BY post_id ASC LIMIT %d", $any, $cap ), ARRAY_A );
		foreach ( (array) $found as $f ) {
			$file = (string) $f['meta_value'];
			foreach ( $patterns as $kind => $re ) {
				if ( preg_match( '#' . $re . '#i', $file ) ) {
					++$lists[ $kind ]['count'];
					if ( count( $lists[ $kind ]['sample'] ) < self::SAMPLE ) {
						$lists[ $kind ]['sample'][] = array(
							'id'   => (int) $f['post_id'],
							'file' => $file,
						);
					}
					break;
				}
			}
		}
		if ( is_array( $found ) && count( $found ) >= $cap ) {
			/* translators: %d: cap */
			$result->limitation( sprintf( __( 'Only the first %d files with risky extensions were classified.', 'helix' ), $cap ) );
		}

		$sanitizers = $this->active_matching( self::SVG_SANITIZERS );
		$result->data(
			array(
				'mime_types'      => $types,
				'not_wp_standard' => $unknown,
				'custom_allowed'  => $custom,
				'executable'      => $lists['danger'],
				'active_content'  => $lists['active'],
				'svg'             => $lists['svg'],
				'svg_sanitizers'  => $sanitizers,
			)
		);
		if ( ! empty( $custom ) ) {
			$result->limitation( __( 'Some file types are not part of the WordPress default list but are currently allowed by a plugin or theme (upload_mimes filter); they are listed for information only.', 'helix' ) );
		}

		$status = 'pass';
		if ( $lists['danger']['count'] > 0 ) {
			$status = 'fail';
			$result->finding(
				$this->finding( $check, 'high', __( 'Executable files registered in the media library', 'helix' ) )
					->type( 'SEC' )
					->confidence( 'likely' )
					/* translators: %d: number of files */
					->description( sprintf( _n( '%d attachment has a server-executable or script extension (such as .php).', '%d attachments have server-executable or script extensions (such as .php).', $lists['danger']['count'], 'helix' ), $lists['danger']['count'] ) )
					->evidence( $lists['danger'] )
					->source( 'other', 'uploads' )
					->fingerprint_parts( array( 'media', 'file_types', 'executable' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Script files were uploaded as media.', 'helix' ),
								'why'                => __( 'WordPress never allows these types by default. If the web server executes them from the uploads folder, anyone can run code on the site.', 'helix' ),
								'impact'             => __( 'Possible site takeover if one of the files is a web shell.', 'helix' ),
								'how'                => __( 'Inspect each listed file. Remove unknown ones after taking a copy for analysis, find the upload route that allowed them, and block PHP execution in wp-content/uploads at the web server.', 'helix' ),
								'where'              => __( 'Media Library and the web server configuration for wp-content/uploads', 'helix' ),
								'priority'           => 'high',
								'developer_required' => true,
								'hosting_access'     => true,
							)
						)
					)
			);
		}
		if ( $lists['active']['count'] > 0 ) {
			$status = 'fail' === $status ? 'fail' : 'warn';
			$result->finding(
				$this->finding( $check, 'medium', __( 'HTML or JavaScript files in the media library', 'helix' ) )
					->type( 'SEC' )
					->confidence( 'possible' )
					/* translators: %d: number of files */
					->description( sprintf( _n( '%d attachment is an HTML, JavaScript or Flash file served from the site domain.', '%d attachments are HTML, JavaScript or Flash files served from the site domain.', $lists['active']['count'], 'helix' ), $lists['active']['count'] ) )
					->evidence( $lists['active'] )
					->source( 'other', 'uploads' )
					->fingerprint_parts( array( 'media', 'file_types', 'active_content' ) )
					->recommendation(
						$this->rec(
							array(
								'what'     => __( 'Active content files are stored in uploads.', 'helix' ),
								'why'      => __( 'A browser runs scripts in these files with the site\'s origin, which can be abused for phishing or cross-site scripting.', 'helix' ),
								'impact'   => __( 'Visitors or logged-in users could be targeted through a link to such a file.', 'helix' ),
								'how'      => __( 'Check that each file is expected. Only trusted roles should have the unfiltered_upload / unfiltered_html capabilities.', 'helix' ),
								'where'    => __( 'Media Library', 'helix' ),
								'priority' => 'medium',
							)
						)
					)
			);
		}
		if ( $lists['svg']['count'] > 0 ) {
			$sanitized = ! empty( $sanitizers );
			$status    = 'pass' === $status ? ( $sanitized ? 'info' : 'warn' ) : $status;
			$result->finding(
				$this->finding( $check, $sanitized ? 'info' : 'low', __( 'SVG files in the media library', 'helix' ) )
					->type( 'SEC' )
					->confidence( 'possible' )
					/* translators: %d: number of files */
					->description( sprintf( _n( '%d SVG file is stored in the media library. SVG can contain scripts unless it is sanitised on upload.', '%d SVG files are stored in the media library. SVG can contain scripts unless it is sanitised on upload.', $lists['svg']['count'], 'helix' ), $lists['svg']['count'] ) )
					->evidence( array_merge( $lists['svg'], array( 'sanitizer_plugins' => $sanitizers ) ) )
					->source( 'other', 'uploads' )
					->fingerprint_parts( array( 'media', 'file_types', 'svg' ) )
					->recommendation(
						$this->rec(
							array(
								'what'     => __( 'SVG images are allowed and present.', 'helix' ),
								'why'      => __( 'An SVG opened directly in the browser can run embedded JavaScript with the site\'s origin.', 'helix' ),
								'impact'   => __( 'Low when only trusted administrators can upload SVG; higher if editors, authors or customers can.', 'helix' ),
								'how'      => $sanitized
									? __( 'A sanitising plugin is active; keep it updated and make sure all SVG uploads go through it.', 'helix' )
									: __( 'Limit SVG uploads to trusted roles and sanitise files on upload (for example with the Safe SVG plugin).', 'helix' ),
								'where'    => __( 'upload_mimes filter (plugin or theme) and the Media Library', 'helix' ),
								'priority' => $sanitized ? 'info' : 'low',
							)
						)
					)
			);
		}
		if ( ! empty( $unknown ) ) {
			$status = 'pass' === $status ? 'warn' : $status;
			$result->finding(
				$this->finding( $check, 'low', __( 'Unusual file types in the media library', 'helix' ) )
					->confidence( 'possible' )
					->description( __( 'Some attachments have MIME types that WordPress does not know and that are not allowed for uploads at the moment.', 'helix' ) )
					->evidence( array( 'mime_types' => $unknown ) )
					->source( 'other', 'uploads' )
					->fingerprint_parts( array( 'media', 'file_types', 'unknown_mime' ) )
					->recommendation(
						$this->rec(
							array(
								'what'     => __( 'Attachments use unrecognised file types.', 'helix' ),
								'why'      => __( 'They were uploaded through a plugin that has since been removed, imported, or registered by hand; browsers may not display them correctly.', 'helix' ),
								'impact'   => __( 'Broken downloads or previews; possible leftovers of an old plugin.', 'helix' ),
								'how'      => __( 'Check what the files are and whether they are still used; re-allow the type with an upload_mimes filter if needed.', 'helix' ),
								'where'    => __( 'Media Library', 'helix' ),
								'priority' => 'low',
							)
						)
					)
			);
		}

		return $result->status( $status )->message(
			sprintf(
				/* translators: 1: number of MIME types, 2: unknown types, 3: executable, 4: SVG */
				__( '%1$d file types in use; %2$d unknown, %3$d executable files, %4$d SVG files.', 'helix' ),
				count( $types ),
				count( $unknown ),
				$lists['danger']['count'],
				$lists['svg']['count']
			)
		);
	}

	/**
	 * Images without metadata or dimensions (batched).
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_metadata( $check, ScanContext $ctx ) {
		$result  = $this->result( $check );
		$uploads = $this->uploads();
		$key     = 'media_meta';
		$acc     = $ctx->state( $key );
		if ( ! is_array( $acc ) ) {
			$acc = array(
				'total'        => $this->attachment_total( 'image/%' ),
				'checked'      => 0,
				'images'       => 0,
				'no_meta'      => 0,
				'no_dims'      => 0,
				'no_sizes'     => 0,
				'file_missing' => 0,
				'sample'       => array(),
			);
			$ctx->set_cursor( $check, 0 );
		}
		$thumb_w = (int) get_option( 'thumbnail_size_w', 150 );

		$done = $this->walk_batches(
			$check,
			$ctx,
			$acc,
			function ( $row, &$acc ) use ( $uploads, $thumb_w ) {
				$mime = strtolower( (string) $row['post_mime_type'] );
				if ( in_array( $mime, array( 'image/svg+xml', 'image/x-icon', 'image/vnd.microsoft.icon' ), true ) ) {
					return;
				}
				++$acc['images'];
				$meta    = isset( $row['metadata'] ) ? maybe_unserialize( $row['metadata'] ) : null;
				$problem = '';
				if ( ! is_array( $meta ) ) {
					++$acc['no_meta'];
					$problem = 'no_metadata';
				} elseif ( empty( $meta['width'] ) || empty( $meta['height'] ) ) {
					++$acc['no_dims'];
					$problem = 'no_dimensions';
				} elseif ( empty( $meta['sizes'] ) && (int) $meta['width'] > $thumb_w ) {
					++$acc['no_sizes'];
				}
				if ( '' === $problem ) {
					return;
				}
				$path    = $this->attached_path( (string) $row['attached'], $uploads );
				$missing = '' === $path || ( false === strpos( $path, '://' ) && ! file_exists( $path ) );
				if ( $missing ) {
					++$acc['file_missing'];
				}
				if ( count( $acc['sample'] ) < self::SAMPLE ) {
					$acc['sample'][] = array(
						'id'           => (int) $row['ID'],
						'file'         => '' !== $path ? $this->rel( $path ) : '',
						'problem'      => $problem,
						'file_missing' => $missing,
					);
				}
			},
			true,
			'image/%'
		);
		if ( ! $done ) {
			$ctx->set_state( $key, $acc );
			$ctx->again( $check );
			return $this->partial( $result, $acc['checked'], $acc['total'] );
		}
		$ctx->set_state( $key, null );

		$bad = $acc['no_meta'] + $acc['no_dims'];
		$result->data(
			array(
				'images'        => $acc['images'],
				'no_metadata'   => $acc['no_meta'],
				'no_dimensions' => $acc['no_dims'],
				'no_thumbnails' => $acc['no_sizes'],
				'file_missing'  => $acc['file_missing'],
				'sample'        => $acc['sample'],
			)
		);
		if ( $acc['no_sizes'] > 0 ) {
			$result->limitation( __( 'Images without generated sizes are listed for information only: a plugin or theme may disable intermediate sizes on purpose.', 'helix' ) );
		}
		if ( 0 === $bad ) {
			return $result->status( 'pass' )->message(
				/* translators: %d: number of images */
				sprintf( __( 'All %d images have metadata with width and height.', 'helix' ), $acc['images'] )
			);
		}

		return $result->status( 'warn' )
			->message(
				/* translators: 1: images with problems, 2: images checked */
				sprintf( __( '%1$d of %2$d images have missing metadata or dimensions.', 'helix' ), $bad, $acc['images'] )
			)
			->finding(
				$this->finding( $check, 'low', __( 'Images with missing metadata or dimensions', 'helix' ) )
					->confidence( 'confirmed' )
					/* translators: 1: no metadata, 2: no dimensions */
					->description( sprintf( __( '%1$d images have no attachment metadata and %2$d have no width or height recorded.', 'helix' ), $acc['no_meta'], $acc['no_dims'] ) )
					->evidence(
						array(
							'no_metadata'   => $acc['no_meta'],
							'no_dimensions' => $acc['no_dims'],
							'file_missing'  => $acc['file_missing'],
							'sample'        => $acc['sample'],
						)
					)
					->source( 'other', 'uploads' )
					->fingerprint_parts( array( 'media', 'metadata' ) )
					->recommendation(
						$this->rec(
							array(
								'what'     => __( 'WordPress has no size information for some images.', 'helix' ),
								'why'      => __( 'Without metadata WordPress cannot output width/height attributes, srcset or thumbnails.', 'helix' ),
								'impact'   => __( 'Layout shifts while pages load, full-size images where thumbnails were expected, and broken image blocks.', 'helix' ),
								'how'      => __( 'Regenerate the metadata with "wp media regenerate" or a thumbnail regeneration plugin. Restore missing files first where the evidence shows file_missing.', 'helix' ),
								'where'    => __( 'Media Library', 'helix' ),
								'priority' => 'low',
							)
						)
					)
			);
	}

	/**
	 * Whether a file name is a generated variant, not an original upload.
	 *
	 * @param string $name Basename.
	 * @return bool
	 */
	private function is_variant( $name ) {
		if ( '' === $name || '.' === $name[0] || 'index.php' === strtolower( $name ) || 'index.html' === strtolower( $name ) ) {
			return true;
		}
		if ( preg_match( '/-\d+x\d+\.[a-z0-9]+$/i', $name ) ) {
			return true; // Intermediate size.
		}
		if ( preg_match( '/-e\d{10,}(-\d+x\d+)?\.[a-z0-9]+$/i', $name ) ) {
			return true; // Edited copy.
		}
		if ( preg_match( '/\.(jpe?g|png|gif|tiff?)\.(webp|avif)$/i', $name ) ) {
			return true; // Converted copy written by optimisation plugins.
		}
		return false;
	}

	/**
	 * Possibly orphaned files in year/month folders (sampled).
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_orphan_files( $check, ScanContext $ctx ) {
		global $wpdb;
		$result  = $this->result( $check );
		$uploads = $this->uploads();
		$base    = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
		if ( ! empty( $uploads['error'] ) || '' === $base || ! is_dir( $base ) ) {
			return $result->status( 'skip' )
				->message( __( 'The uploads directory is not available.', 'helix' ) )
				->limitation( __( 'Files cannot be sampled without a usable uploads directory.', 'helix' ) );
		}
		$start = microtime( true );
		$box   = min( self::PASS_SECONDS, max( 0.5, $ctx->time_left() - 0.5 ) );

		$dirs    = array();
		$globbed = glob( trailingslashit( $base ) . '[0-9][0-9][0-9][0-9]/[0-9][0-9]', GLOB_ONLYDIR );
		if ( is_array( $globbed ) ) {
			$dirs = $globbed;
		}
		if ( empty( $dirs ) ) {
			return $result->status( 'na' )
				->message( __( 'No year/month media folders were found to sample.', 'helix' ) )
				->limitation( __( 'Only the standard year/month folders are sampled; folders created by plugins (such as elementor) are not media library files.', 'helix' ) );
		}

		// Collect candidate originals per folder.
		$per_dir   = array();
		$total     = 0;
		$timed_out = false;
		foreach ( $dirs as $dir ) {
			$names = scandir( $dir );
			$list  = array();
			foreach ( is_array( $names ) ? $names : array() as $name ) {
				if ( $this->is_variant( (string) $name ) || ! is_file( $dir . '/' . $name ) ) {
					continue;
				}
				$list[] = (string) $name;
			}
			$total          += count( $list );
			$per_dir[ $dir ] = $list;
			if ( microtime( true ) - $start > $box * 0.5 ) {
				$timed_out = true;
				break;
			}
		}
		$quota  = max( 5, (int) ceil( self::ORPHAN_SAMPLE / max( 1, count( $per_dir ) ) ) );
		$sample = array();
		foreach ( $per_dir as $dir => $list ) {
			$step = max( 1, (int) floor( count( $list ) / $quota ) );
			$list_count = count( $list );
			for ( $i = 0, $taken = 0; $i < $list_count && $taken < $quota; $i += $step, ++$taken ) {
				$rel      = ltrim( str_replace( '\\', '/', substr( $dir, strlen( $base ) ) ), '/' ) . '/' . $list[ $i ];
				$sample[] = $rel;
			}
			if ( count( $sample ) >= self::ORPHAN_SAMPLE ) {
				break;
			}
		}
		$sample = array_slice( $sample, 0, self::ORPHAN_SAMPLE );

		// Names that count as referenced for each candidate.
		$lookup = array();
		foreach ( $sample as $rel ) {
			$dot  = strrpos( $rel, '.' );
			$stem = false === $dot ? $rel : substr( $rel, 0, $dot );
			$ext  = false === $dot ? '' : substr( $rel, $dot );
			$alts = array( $rel, $stem . '-scaled' . $ext, $stem . '-rotated' . $ext );
			if ( preg_match( '/^(.*)-pdf\.jpe?g$/i', $rel, $m ) ) {
				$alts[] = $m[1] . '.pdf';
			}
			$lookup[ $rel ] = $alts;
		}
		$names = array();
		foreach ( $lookup as $alts ) {
			foreach ( $alts as $a ) {
				$names[ $a ] = true;
			}
		}
		$found = array();
		foreach ( array_chunk( array_keys( $names ), 200 ) as $chunk ) {
			$in = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$hits = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ( {$in} )", $chunk ) );
			foreach ( (array) $hits as $hit ) {
				$found[ (string) $hit ] = true;
			}
		}

		// Originals kept after image editing live in _wp_attachment_backup_sizes.
		$backup_names = array();
		$backup_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_backup_sizes'" );
		if ( $backup_count > 0 && $backup_count <= 5000 ) {
			$values = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_backup_sizes'" );
			foreach ( (array) $values as $value ) {
				$value = maybe_unserialize( $value );
				if ( is_array( $value ) ) {
					foreach ( $value as $size ) {
						if ( is_array( $size ) && ! empty( $size['file'] ) ) {
							$backup_names[ (string) $size['file'] ] = true;
						}
					}
				}
			}
		} elseif ( $backup_count > 5000 ) {
			$result->limitation( __( 'Too many edited images to check their kept originals; some edited originals may be counted as candidates.', 'helix' ) );
		}

		$orphans = array();
		foreach ( $lookup as $rel => $alts ) {
			$hit = false;
			foreach ( $alts as $a ) {
				if ( isset( $found[ $a ] ) ) {
					$hit = true;
					break;
				}
			}
			if ( ! $hit && isset( $backup_names[ basename( $rel ) ] ) ) {
				$hit = true;
			}
			if ( ! $hit ) {
				$orphans[] = $rel;
			}
		}

		$sampled  = count( $sample );
		$rate     = $sampled > 0 ? count( $orphans ) / $sampled : 0;
		$estimate = (int) round( $rate * $total );
		$result->data(
			array(
				'folders'           => count( $dirs ),
				'folders_scanned'   => count( $per_dir ),
				'candidate_files'   => $total,
				'sampled'           => $sampled,
				'orphans_in_sample' => count( $orphans ),
				'estimated_orphans' => $estimate,
				'sample'            => array_slice( $orphans, 0, self::SAMPLE ),
				'elapsed_ms'        => round( ( microtime( true ) - $start ) * 1000 ),
			)
		);
		$result->limitation( __( 'Files are sampled from the year/month folders and compared with attachment records only. A file can still be used directly in content, by a theme or by a plugin without being an attachment, so every result is a candidate to review, never something to delete blindly.', 'helix' ) );
		if ( $timed_out ) {
			$result->limitation( __( 'Listing the folders took too long; only part of the folders were sampled.', 'helix' ) );
		}

		if ( empty( $orphans ) ) {
			return $result->status( 'pass' )->message(
				/* translators: %d: sampled files */
				sprintf( __( 'All %d sampled files belong to media library attachments.', 'helix' ), $sampled )
			);
		}
		$severity = $estimate >= 100 ? 'low' : 'info';
		return $result->status( 'info' )
			->message(
				/* translators: 1: orphans in sample, 2: sampled, 3: estimate */
				sprintf( __( '%1$d of %2$d sampled files are not media library attachments (about %3$d in total).', 'helix' ), count( $orphans ), $sampled, $estimate )
			)
			->finding(
				$this->finding( $check, $severity, __( 'Possibly orphaned files in uploads', 'helix' ) )
					->confidence( 'possible' )
					/* translators: 1: estimate, 2: sampled */
					->description( sprintf( __( 'About %1$d files in the year/month folders have no matching attachment record (estimated from %2$d sampled files).', 'helix' ), $estimate, $sampled ) )
					->evidence(
						array(
							'estimated' => $estimate,
							'sampled'   => $sampled,
							'in_sample' => count( $orphans ),
							'examples'  => array_slice( $orphans, 0, self::SAMPLE ),
						)
					)
					->source( 'other', 'uploads' )
					->fingerprint_parts( array( 'media', 'orphan_files' ) )
					->recommendation(
						$this->rec(
							array(
								'what'           => __( 'Files exist in uploads without a Media Library entry.', 'helix' ),
								'why'            => __( 'They are often left over from deleted attachments, failed imports or files copied by FTP.', 'helix' ),
								'impact'         => __( 'Wasted disk space and larger backups; no effect on visitors.', 'helix' ),
								'how'            => __( 'Check whether the examples are linked anywhere (search the content for the file name). Files that are really unused can be archived and removed after a backup. Helix does not delete files.', 'helix' ),
								'where'          => $this->rel( $base ),
								'priority'       => $severity,
								'hosting_access' => true,
							)
						)
					)
			);
	}

	/**
	 * Uploads size estimate, resumable per top-level folder and time-boxed.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_disk_usage( $check, ScanContext $ctx ) {
		$result  = $this->result( $check );
		$uploads = $this->uploads();
		$base    = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
		if ( ! empty( $uploads['error'] ) || '' === $base || ! is_dir( $base ) ) {
			return $result->status( 'skip' )
				->message( __( 'The uploads directory is not available.', 'helix' ) )
				->limitation( __( 'Disk usage cannot be measured without a usable uploads directory.', 'helix' ) );
		}
		if ( ! class_exists( 'RecursiveDirectoryIterator' ) ) {
			return $result->status( 'skip' )
				->message( __( 'Directory iteration is not available in this PHP build.', 'helix' ) )
				->limitation( __( 'The SPL RecursiveDirectoryIterator class is missing.', 'helix' ) );
		}

		$key = 'media_disk';
		$acc = $ctx->state( $key );
		if ( ! is_array( $acc ) ) {
			$entries = array();
			$listing = scandir( $base );
			foreach ( is_array( $listing ) ? $listing : array() as $name ) {
				if ( '.' !== $name && '..' !== $name ) {
					$entries[] = (string) $name;
				}
			}
			sort( $entries );
			$acc = array(
				'entries' => $entries,
				'pos'     => 0,
				'bytes'   => 0,
				'files'   => 0,
				'root'    => array(
					'bytes' => 0,
					'files' => 0,
				),
				'folders' => array(),
				'partial' => array(),
				'capped'  => false,
				'passes'  => 0,
				'ms'      => 0,
			);
		}

		$start  = microtime( true );
		$budget = min( self::PASS_SECONDS, max( 0.5, $ctx->time_left() - 0.3 ) );
		$count  = count( $acc['entries'] );
		while ( $acc['pos'] < $count && ! $acc['capped'] ) {
			if ( $acc['files'] >= self::DISK_FILE_CAP ) {
				$acc['capped'] = true;
				break;
			}
			$name = $acc['entries'][ $acc['pos'] ];
			$path = trailingslashit( $base ) . $name;
			if ( is_link( $path ) ) {
				++$acc['pos'];
				continue;
			}
			if ( is_file( $path ) ) {
				$size                  = (int) filesize( $path );
				$acc['root']['bytes'] += $size;
				$acc['root']['files'] += 1;
				$acc['bytes']         += $size;
				$acc['files']         += 1;
				++$acc['pos'];
				continue;
			}
			$bytes    = 0;
			$files    = 0;
			$complete = true;
			try {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
					\RecursiveIteratorIterator::LEAVES_ONLY,
					\RecursiveIteratorIterator::CATCH_GET_CHILD
				);
				foreach ( $it as $file ) {
					if ( $file->isFile() ) {
						$bytes += (int) $file->getSize();
						++$files;
					}
					if ( 0 === $files % 500 ) {
						if ( microtime( true ) - $start > $budget ) {
							$complete = false;
							break;
						}
						if ( $acc['files'] + $files >= self::DISK_FILE_CAP ) {
							$complete      = false;
							$acc['capped'] = true;
							break;
						}
					}
				}
			} catch ( \Exception $e ) {
				$complete = false;
			}
			$acc['bytes']           += $bytes;
			$acc['files']           += $files;
			$acc['folders'][ $name ] = array( $bytes, $files );
			if ( ! $complete ) {
				$acc['partial'][] = $name;
			}
			++$acc['pos'];
			if ( microtime( true ) - $start > $budget ) {
				break;
			}
		}
		++$acc['passes'];
		$acc['ms'] += (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( $acc['pos'] < $count && ! $acc['capped'] && $acc['passes'] < self::DISK_MAX_PASSES ) {
			$ctx->set_state( $key, $acc );
			$ctx->again( $check );
			return $result->status( 'info' )->message(
				/* translators: 1: files counted, 2: size */
				sprintf( __( 'Counted %1$d files (%2$s) so far…', 'helix' ), $acc['files'], Environment::format_bytes( $acc['bytes'] ) )
			);
		}
		$ctx->set_state( $key, null );

		$folders = array();
		foreach ( $acc['folders'] as $name => $pair ) {
			$folders[] = array(
				'folder'  => (string) $name,
				'bytes'   => (int) $pair[0],
				'size_h'  => Environment::format_bytes( (int) $pair[0] ),
				'files'   => (int) $pair[1],
				'partial' => in_array( $name, $acc['partial'], true ),
			);
		}
		usort(
			$folders,
			static function ( $a, $b ) {
				return $b['bytes'] - $a['bytes'];
			}
		);
		$complete = empty( $acc['partial'] ) && ! $acc['capped'] && $acc['pos'] >= $count;
		$result->data(
			array(
				'path'       => $this->rel( $base ),
				'bytes'      => $acc['bytes'],
				'size_h'     => Environment::format_bytes( $acc['bytes'] ),
				'files'      => $acc['files'],
				'complete'   => $complete,
				'root_files' => $acc['root']['files'],
				'folders'    => array_slice( $folders, 0, 15 ),
				'elapsed_ms' => $acc['ms'],
			)
		);
		if ( ! $complete ) {
			$result->limitation(
				sprintf(
					/* translators: %s: file cap */
					__( 'Counting was time-boxed (and stops at %s files), so the real size is larger than shown.', 'helix' ),
					number_format_i18n( self::DISK_FILE_CAP )
				)
			);
		}
		$result->limitation( __( 'Symbolic links are not followed.', 'helix' ) );

		return $result->status( 'info' )->message(
			sprintf(
				/* translators: 1: prefix "about"/"at least", 2: size, 3: number of files */
				__( 'Uploads use %1$s %2$s in %3$d files.', 'helix' ),
				$complete ? __( 'about', 'helix' ) : __( 'at least', 'helix' ),
				Environment::format_bytes( $acc['bytes'] ),
				$acc['files']
			)
		);
	}

	/**
	 * Free disk space on the volume holding the uploads directory.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_disk_space( $check ) {
		$result  = $this->result( $check );
		$uploads = $this->uploads();
		$path    = ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) && is_dir( $uploads['basedir'] ) ) ? (string) $uploads['basedir'] : WP_CONTENT_DIR;

		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		if ( ! function_exists( 'disk_free_space' ) || in_array( 'disk_free_space', $disabled, true ) ) {
			return $result->status( 'skip' )
				->message( __( 'The server does not expose free disk space to PHP.', 'helix' ) )
				->limitation( __( 'disk_free_space() is disabled on this server; ask your host for the disk quota.', 'helix' ) );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$free = @disk_free_space( $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$total = function_exists( 'disk_total_space' ) && ! in_array( 'disk_total_space', $disabled, true ) ? @disk_total_space( $path ) : false;
		if ( false === $free ) {
			return $result->status( 'skip' )
				->message( __( 'Free disk space could not be read.', 'helix' ) )
				->limitation( __( 'The server refused to report free space for the uploads volume.', 'helix' ) );
		}
		$free      = (float) $free;
		$total     = false === $total ? 0.0 : (float) $total;
		$used_pct  = $total > 0 ? round( ( 1 - $free / $total ) * 100, 1 ) : null;
		$threshold = max( 0, (int) Settings::get( 'disk_threshold_mb' ) ) * 1048576;
		$local     = Environment::is_local();

		$result->data(
			array(
				'path'         => $this->rel( $path ),
				'free'         => $free,
				'free_h'       => Environment::format_bytes( (int) $free ),
				'total'        => $total,
				'total_h'      => $total > 0 ? Environment::format_bytes( (int) $total ) : '',
				'used_percent' => $used_pct,
				'threshold'    => $threshold,
				'threshold_h'  => Environment::format_bytes( $threshold ),
				'local'        => $local,
			)
		);
		$result->limitation( __( 'On shared hosting PHP often sees the whole server disk, not your account quota; the hosting panel shows the real limit.', 'helix' ) );

		$message = $total > 0
			/* translators: 1: free space, 2: total space, 3: percent used */
			? sprintf( __( '%1$s free of %2$s (%3$s%% used).', 'helix' ), Environment::format_bytes( (int) $free ), Environment::format_bytes( (int) $total ), number_format_i18n( (float) $used_pct, 1 ) )
			/* translators: %s: free space */
			: sprintf( __( '%s free.', 'helix' ), Environment::format_bytes( (int) $free ) );

		if ( $threshold <= 0 || $free >= $threshold ) {
			return $result->status( 'pass' )->message( $message );
		}

		$severity = $free < $threshold / 4 ? 'high' : 'medium';
		if ( $local ) {
			$severity = 'low';
			$result->limitation( __( 'This is a local development site, so low disk space affects the development machine rather than a live site.', 'helix' ) );
		}
		return $result->status( 'warn' )
			->message( $message )
			->finding(
				$this->finding( $check, $severity, __( 'Low free disk space', 'helix' ) )
					->confidence( 'likely' )
					/* translators: 1: free space, 2: threshold */
					->description( sprintf( __( 'Only %1$s is free on the volume that holds the uploads folder (alert threshold %2$s).', 'helix' ), Environment::format_bytes( (int) $free ), Environment::format_bytes( $threshold ) ) )
					->evidence(
						array(
							'free'         => (int) $free,
							'total'        => (int) $total,
							'used_percent' => $used_pct,
							'threshold'    => $threshold,
						)
					)
					->source( 'server' )
					->fingerprint_parts( array( 'media', 'disk_space', 'low' ) )
					->recommendation(
						$this->rec(
							array(
								'what'           => __( 'The disk is nearly full.', 'helix' ),
								'why'            => __( 'Uploads, caches, logs, backups and database writes all need free space.', 'helix' ),
								'impact'         => __( 'Failed uploads and updates, broken caches and, when the disk is full, database errors and downtime.', 'helix' ),
								'how'            => __( 'Remove old backups and logs, move large archives off the server, or increase the hosting disk quota.', 'helix' ),
								'current'        => Environment::format_bytes( (int) $free ),
								/* translators: %s: threshold */
								'suggested'      => sprintf( __( 'more than %s free', 'helix' ), Environment::format_bytes( $threshold ) ),
								'where'          => __( 'Hosting account / server disk', 'helix' ),
								'priority'       => $severity,
								'hosting_access' => true,
							)
						)
					)
			);
	}
}
