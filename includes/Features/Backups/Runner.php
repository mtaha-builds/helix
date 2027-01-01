<?php
/**
 * Backup job: database → file list → ZIP parts → checksums + manifest → upload → verify → retention.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

use Helix\Core\Events;
use Helix\Core\Jobs;
use Helix\Core\Notifications;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Every phase is resumable: the cursor lives in hlx_jobs, which is never part of a backup.
 */
final class Runner {

	const JOB = 'backups_run';

	/**
	 * Kinds allowed on this host.
	 *
	 * @return string[]
	 */
	public static function allowed_kinds() {
		return Http::is_wpcom() ? array( 'db', 'uploads' ) : array( 'full', 'db', 'files', 'uploads' );
	}

	/**
	 * Roots for a kind.
	 *
	 * @param string $kind     Kind.
	 * @param array  $settings Settings.
	 * @return string[]
	 */
	public static function roots_for( $kind, array $settings ) {
		if ( 'uploads' === $kind ) {
			return array( 'uploads' );
		}
		if ( 'full' !== $kind && 'files' !== $kind ) {
			return array();
		}
		$roots = array();
		foreach ( FileZip::ROOTS as $r ) {
			if ( ! empty( $settings[ 'include_' . str_replace( '-', '_', $r ) ] ) ) {
				$roots[] = $r;
			}
		}
		return $roots;
	}

	/**
	 * Active backup or restore job id, '' when none.
	 *
	 * @return string
	 */
	public static function active_job() {
		global $wpdb;
		$t = Jobs::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$id = $wpdb->get_var( "SELECT id FROM {$t} WHERE ( id LIKE 'backups\\_run-%' OR id LIKE 'backups\\_restore-%' ) AND status IN ('queued','running') ORDER BY started_at DESC LIMIT 1" );
		return $id ? (string) $id : '';
	}

	/**
	 * Start a backup.
	 *
	 * @param string $kind        Kind.
	 * @param string $destination Destination id ('' = local only).
	 * @param string $trigger     manual | schedule.
	 * @param string $note        Note.
	 * @return array|\WP_Error { job, archive }
	 */
	public static function start( $kind, $destination = '', $trigger = 'manual', $note = '' ) {
		if ( ! in_array( $kind, self::allowed_kinds(), true ) ) {
			return new \WP_Error(
				'helix_backups_kind',
				Http::is_wpcom()
					? __( 'On WordPress.com, Helix makes database and uploads backups only. WordPress.com already backs up the whole site every day (Jetpack VaultPress Backup), including plugins and themes.', 'helix' )
					: __( 'Unknown backup type.', 'helix' ),
				array( 'status' => 400 )
			);
		}
		if ( self::active_job() ) {
			return new \WP_Error( 'helix_backups_busy', __( 'A backup or restore is already running. Wait for it to finish.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( '' !== $destination && ! Destinations::get( $destination ) ) {
			return new \WP_Error( 'helix_backups_dest_missing', __( 'That destination no longer exists.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( ! function_exists( 'gzopen' ) && in_array( $kind, array( 'full', 'db' ), true ) ) {
			// Plain SQL still works; just slower and bigger.
			$note = trim( $note . ' ' . __( '(no gzip on this server)', 'helix' ) );
		}
		$roots = self::roots_for( $kind, Feature::instance()->settings() );
		if ( in_array( $kind, array( 'full', 'files', 'uploads' ), true ) && ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'helix_backups_zip', __( 'The PHP zip extension is not installed, so files cannot be backed up. Choose "Database only" or ask your host to enable zip.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( 'files' === $kind && empty( $roots ) ) {
			return new \WP_Error( 'helix_backups_roots', __( 'No folders are selected for file backups in the settings.', 'helix' ), array( 'status' => 400 ) );
		}
		$archive = Archives::create(
			array(
				'kind'        => $kind,
				'trigger'     => $trigger,
				'destination' => $destination,
				'note'        => $note,
			)
		);
		if ( ! $archive ) {
			return new \WP_Error( 'helix_backups_record', __( 'Could not create the backup record. Open Helix once as an administrator so its tables are installed.', 'helix' ), array( 'status' => 500 ) );
		}
		if ( '' === Storage::archive_dir( $archive['uid'] ) ) {
			Archives::update(
				$archive['id'],
				array(
					'status' => 'failed',
					'error' => __( 'The uploads folder is not writable, so no backup folder could be created.', 'helix' ),
					'finished_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			return new \WP_Error( 'helix_backups_storage', __( 'The uploads folder is not writable, so no backup folder could be created.', 'helix' ), array( 'status' => 500 ) );
		}
		$job = Jobs::start(
			self::JOB,
			array(
				'archive' => $archive['id'],
				'kind'    => $kind,
				'dest'    => $destination,
				'roots'   => $roots,
			)
		);
		if ( is_wp_error( $job ) ) {
			Archives::update(
				$archive['id'],
				array(
					'status' => 'failed',
					'error' => $job->get_error_message(),
					'finished_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			return $job;
		}
		Archives::update( $archive['id'], array( 'job_id' => $job ) );
		Events::emit(
			'backups.started',
			'info',
			sprintf( /* translators: %s: backup number */ __( 'Backup %s started', 'helix' ), Archives::number( $archive['id'] ) ),
			array(
				'kind' => $kind,
				'trigger' => $trigger,
			)
		);
		return array(
			'job'     => Jobs::status( $job ),
			'archive' => Archives::to_api( Archives::get( $archive['id'] ) ),
		);
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	public static function handle( $cursor, array $args, $deadline ) {
		$archive = Archives::get( isset( $args['archive'] ) ? (int) $args['archive'] : 0 );
		if ( ! $archive ) {
			return array(
				'done' => true,
				'message' => __( 'The backup record was removed.', 'helix' ),
			);
		}
		if ( 'running' !== $archive['status'] ) {
			return array(
				'done' => true,
				'message' => __( 'Backup stopped.', 'helix' ),
			);
		}
		$dir = Storage::archive_dir( $archive['uid'] );
		$c   = is_array( $cursor ) ? $cursor : array( 'phase' => 'db' );
		$kind = (string) $args['kind'];
		if ( empty( $c['init'] ) ) {
			$c['init']  = 1;
			$c['phase'] = in_array( $kind, array( 'full', 'db', 'safety' ), true ) ? 'db' : 'scan';
			$c['db']    = 'db' === $c['phase'] ? DbDump::cursor() : null;
			$c['fz']    = FileZip::cursor( (array) $args['roots'], (string) Feature::instance()->setting( 'exclude', '' ) );
		}
		$part_size = max( 10, min( 500, (int) Feature::instance()->setting( 'part_size_mb', 50 ) ) ) * 1048576;
		try {
			$r = self::advance( $c, $archive, $dir, $args, $deadline, $part_size );
		} catch ( \Throwable $e ) {
			$r = new \WP_Error( 'helix_backups_exception', $e->getMessage() );
		}
		if ( is_wp_error( $r ) ) {
			if ( 'upload' === $c['phase'] ) {
				return self::upload_failed( $archive, (string) $args['dest'], $r->get_error_message() );
			}
			return self::fail( $archive, $r->get_error_message() );
		}
		return $r;
	}

	/**
	 * Run phases until the deadline.
	 *
	 * @param array  $c         Cursor (by reference).
	 * @param array  $archive   Archive.
	 * @param string $dir       Dir.
	 * @param array  $args      Args.
	 * @param float  $deadline  Deadline.
	 * @param int    $part_size Part size.
	 * @return array|\WP_Error
	 */
	private static function advance( array &$c, array $archive, $dir, array $args, $deadline, $part_size ) {
		while ( microtime( true ) < $deadline ) {
			switch ( $c['phase'] ) {
				case 'db':
					$done = DbDump::step( $c['db'], $dir, $deadline );
					if ( is_wp_error( $done ) ) {
						return $done;
					}
					if ( $done ) {
						$c['phase'] = empty( $c['fz']['queue'] ) ? 'hash' : 'scan';
					}
					break;
				case 'scan':
					if ( FileZip::scan_step( $c['fz'], $dir, $deadline ) ) {
						$c['phase'] = 'zip';
					}
					break;
				case 'zip':
					$done = FileZip::zip_step( $c['fz'], $dir, $part_size, $deadline );
					if ( is_wp_error( $done ) ) {
						return $done;
					}
					if ( $done ) {
						$c['phase'] = 'hash';
					}
					break;
				case 'hash':
					if ( ! isset( $c['hash'] ) ) {
						$c['hash'] = array();
					}
					foreach ( self::data_files( $dir ) as $name => $role ) {
						if ( isset( $c['hash'][ $name ] ) ) {
							continue;
						}
						if ( microtime( true ) >= $deadline ) {
							break 2;
						}
						$c['hash'][ $name ] = array( $role, (int) filesize( $dir . '/' . $name ), hash_file( 'sha256', $dir . '/' . $name ) );
					}
					self::write_manifest( $c, $archive, $dir, $args );
					$c['phase'] = '' !== (string) $args['dest'] ? 'upload' : 'finish';
					$c['up']    = array(
						'i' => 0,
						'st' => array(),
						'results' => array(),
					);
					break;
				case 'upload':
					$r = self::upload_step( $c, $archive, $dir, (string) $args['dest'], $deadline );
					if ( is_wp_error( $r ) ) {
						return $r;
					}
					if ( true === $r ) {
						$c['phase'] = 'finish';
					}
					break;
				case 'finish':
					return self::finish( $c, $archive, $dir, $args );
			}
		}
		return self::progress( $c );
	}

	/**
	 * Data files in an archive folder: name => role.
	 *
	 * @param string $dir Dir.
	 * @return array
	 */
	public static function data_files( $dir ) {
		$out = array();
		foreach ( (array) scandir( $dir ) as $f ) {
			if ( preg_match( '/^database-\d{3}\.sql(\.gz)?$/', $f ) ) {
				$out[ $f ] = 'database';
			} elseif ( preg_match( '/^files-\d{3}\.zip$/', $f ) ) {
				$out[ $f ] = 'files';
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Progress shape for the job row.
	 *
	 * @param array $c Cursor.
	 * @return array
	 */
	private static function progress( array $c ) {
		$labels = array(
			'db'     => __( 'Exporting the database', 'helix' ),
			'scan'   => __( 'Listing files', 'helix' ),
			'zip'    => __( 'Packing files', 'helix' ),
			'hash'   => __( 'Calculating checksums', 'helix' ),
			'upload' => __( 'Uploading to the destination', 'helix' ),
			'finish' => __( 'Finishing', 'helix' ),
		);
		$order    = array( 'db', 'scan', 'zip', 'hash', 'upload', 'finish' );
		$progress = (int) array_search( $c['phase'], $order, true ) * 100;
		$detail   = '';
		if ( 'db' === $c['phase'] && $c['db'] ) {
			$n         = max( 1, count( $c['db']['tables'] ) );
			$progress += (int) floor( 100 * $c['db']['t'] / $n );
			$detail    = sprintf( /* translators: 1: table number, 2: tables, 3: rows */ __( 'table %1$d of %2$d, %3$s rows', 'helix' ), min( $n, $c['db']['t'] + 1 ), $n, number_format_i18n( $c['db']['rows'] ) );
		} elseif ( 'scan' === $c['phase'] ) {
			$detail = sprintf( /* translators: %s: files */ __( '%s files found', 'helix' ), number_format_i18n( $c['fz']['count'] ) );
		} elseif ( 'zip' === $c['phase'] ) {
			$n         = max( 1, (int) $c['fz']['count'] );
			$progress += (int) floor( 100 * $c['fz']['zipped'] / $n );
			$detail    = sprintf( /* translators: 1: packed, 2: total */ __( '%1$s of %2$s files', 'helix' ), number_format_i18n( $c['fz']['zipped'] ), number_format_i18n( $n ) );
		} elseif ( 'upload' === $c['phase'] && isset( $c['up']['files'] ) ) {
			$n         = max( 1, count( $c['up']['files'] ) );
			$progress += (int) floor( 100 * $c['up']['i'] / $n );
			$detail    = sprintf( /* translators: 1: file number, 2: files */ __( 'file %1$d of %2$d', 'helix' ), min( $n, $c['up']['i'] + 1 ), $n );
		}
		return array(
			'cursor'   => $c,
			'done'     => false,
			'progress' => $progress,
			'total'    => 600,
			'message'  => $labels[ $c['phase'] ] . ( '' !== $detail ? ' · ' . $detail : '' ),
		);
	}

	/**
	 * Write manifest.json.
	 *
	 * @param array  $c       Cursor.
	 * @param array  $archive Archive.
	 * @param string $dir     Dir.
	 * @param array  $args    Args.
	 * @return void
	 */
	private static function write_manifest( array $c, array $archive, $dir, array $args ) {
		global $wpdb, $wp_version;
		$files = array();
		$size  = 0;
		foreach ( $c['hash'] as $name => $h ) {
			$files[] = array(
				'name'    => $name,
				'role'    => $h[0],
				'size'    => $h[1],
				'sha256'  => $h[2],
				'entries' => 'files' === $h[0] && preg_match( '/(\d{3})/', $name, $m ) && isset( $c['fz']['entries'][ (int) $m[1] ] ) ? (int) $c['fz']['entries'][ (int) $m[1] ] : null,
			);
			$size   += $h[1];
		}
		$tables = array();
		if ( $c['db'] ) {
			foreach ( $c['db']['tables'] as $t ) {
				$tables[] = array(
					'name' => $t[0],
					'rows' => isset( $c['db']['counts'][ $t[0] ] ) ? (int) $c['db']['counts'][ $t[0] ] : 0,
				);
			}
		}
		$manifest = array(
			'format'       => 'helix-backup',
			'version'      => 1,
			'uid'          => $archive['uid'],
			'kind'         => (string) $args['kind'],
			'created'      => gmdate( 'c', strtotime( $archive['created_at'] . ' UTC' ) ),
			'site_url'     => site_url(),
			'home_url'     => home_url(),
			'site_name'    => get_bloginfo( 'name' ),
			'wp_version'   => $wp_version,
			'php_version'  => PHP_VERSION,
			'db_prefix'    => $wpdb->prefix,
			'charset'      => $wpdb->charset,
			'multisite'    => is_multisite(),
			'helix'        => defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '',
			'tables'       => $tables,
			'rows'         => $c['db'] ? (int) $c['db']['rows'] : 0,
			'roots'        => array_values( (array) $args['roots'] ),
			'file_count'   => (int) $c['fz']['zipped'],
			'excluded'     => $c['fz']['patterns'],
			'skipped'      => array_slice( $c['fz']['skipped'], 0, 200 ),
			'files'        => $files,
			'size'         => $size,
		);
		file_put_contents( $dir . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		wp_delete_file( $dir . '/files.list' );
		Archives::update(
			$archive['id'],
			array(
				'manifest' => $manifest,
				'size'     => $size,
			)
		);
	}

	/**
	 * Upload + verify every file (manifest last, so a remote manifest means a complete copy).
	 *
	 * @param array  $c        Cursor.
	 * @param array  $archive  Archive.
	 * @param string $dir      Dir.
	 * @param string $dest     Destination.
	 * @param float  $deadline Deadline.
	 * @return bool|\WP_Error
	 */
	private static function upload_step( array &$c, array $archive, $dir, $dest, $deadline ) {
		$driver = Destinations::driver( $dest );
		if ( is_wp_error( $driver ) ) {
			Destinations::record( $dest, false, $driver->get_error_message() );
			return $driver;
		}
		if ( ! isset( $c['up']['files'] ) ) {
			$c['up']['files'] = array_merge( array_keys( $c['hash'] ), array( 'manifest.json' ) );
		}
		$files = $c['up']['files'];
		while ( $c['up']['i'] < count( $files ) && microtime( true ) < $deadline ) {
			$name  = $files[ $c['up']['i'] ];
			$local = $dir . '/' . $name;
			$key   = $driver->key( $archive['uid'], $name );
			$st    = $c['up']['st'];
			$done  = $driver->upload_step( $local, $key, $st, $deadline );
			$c['up']['st'] = $st;
			if ( is_wp_error( $done ) ) {
				Destinations::record( $dest, false, $done->get_error_message() );
				return new \WP_Error( 'helix_backups_upload', sprintf( /* translators: 1: file, 2: error */ __( 'Uploading %1$s failed: %2$s', 'helix' ), $name, $done->get_error_message() ) );
			}
			if ( ! $done ) {
				return false;
			}
			$level = $driver->verify( $key, (int) filesize( $local ), $st );
			if ( is_wp_error( $level ) ) {
				Destinations::record( $dest, false, $level->get_error_message() );
				return new \WP_Error( 'helix_backups_verify', sprintf( /* translators: 1: file, 2: error */ __( 'Checking the uploaded %1$s failed: %2$s', 'helix' ), $name, $level->get_error_message() ) );
			}
			$c['up']['results'][ $name ] = $level;
			$c['up']['st']               = array();
			++$c['up']['i'];
		}
		if ( $c['up']['i'] < count( $files ) ) {
			return false;
		}
		Destinations::record( $dest, true, __( 'Last upload verified.', 'helix' ) );
		return true;
	}

	/**
	 * Finish: mark complete, retention, notify.
	 *
	 * @param array  $c       Cursor.
	 * @param array  $archive Archive.
	 * @param string $dir     Dir.
	 * @param array  $args    Args.
	 * @return array
	 */
	private static function finish( array $c, array $archive, $dir, array $args ) {
		$remote = array();
		$dest   = (string) $args['dest'];
		if ( '' !== $dest ) {
			$levels           = isset( $c['up']['results'] ) ? array_values( $c['up']['results'] ) : array();
			$remote[ $dest ]  = array(
				'status'   => 'uploaded',
				'verified' => in_array( 'size', $levels, true ) ? 'size' : 'checksum',
				'at'       => time(),
				'site'     => Driver::site_folder(),
			);
		}
		Archives::update(
			$archive['id'],
			array(
				'status'      => 'complete',
				'remote'      => $remote,
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
				'error'       => '',
			)
		);
		$feature = Feature::instance();
		if ( '' !== $dest && ! $feature->setting( 'keep_local_copy', true ) && 'safety' !== $args['kind'] ) {
			foreach ( array_keys( self::data_files( $dir ) ) as $f ) {
				wp_delete_file( $dir . '/' . $f );
			}
		}
		Retention::apply( $feature->settings() );
		$size = isset( $c['hash'] ) ? array_sum( wp_list_pluck( array_values( $c['hash'] ), 1 ) ) : 0;
		$msg  = sprintf( /* translators: 1: number, 2: size */ __( 'Backup %1$s finished (%2$s).', 'helix' ), Archives::number( $archive['id'] ), size_format( $size, 1 ) );
		Events::emit(
			'backups.completed',
			'info',
			$msg,
			array(
				'kind' => $args['kind'],
				'size' => $size,
				'destination' => $dest,
			)
		);
		return array(
			'cursor'   => $c,
			'done'     => true,
			'progress' => 600,
			'total'    => 600,
			'message'  => $msg,
			'result'   => array( 'archive' => $archive['id'] ),
		);
	}

	/**
	 * The backup itself is complete on this server but the off-site copy failed: keep the local
	 * files (they are a good backup), record the failed upload and alert.
	 *
	 * @param array  $archive Archive.
	 * @param string $dest    Destination.
	 * @param string $message Message.
	 * @return array
	 */
	private static function upload_failed( array $archive, $dest, $message ) {
		$remote          = $archive['remote'];
		$remote[ $dest ] = array(
			'status' => 'failed',
			'at'     => time(),
			'error'  => substr( (string) $message, 0, 300 ),
			'site'   => Driver::site_folder(),
		);
		$text            = sprintf( /* translators: %s: error */ __( 'Saved on this server, but the off-site copy failed: %s', 'helix' ), $message );
		Archives::update(
			$archive['id'],
			array(
				'status'      => 'complete',
				'remote'      => $remote,
				'error'       => substr( $text, 0, 500 ),
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$title = sprintf( /* translators: %s: number */ __( 'Backup %s could not be copied off-site', 'helix' ), Archives::number( $archive['id'] ) );
		Events::emit(
			'backups.upload_failed',
			'high',
			$title,
			array(
				'error' => $message,
				'destination' => $dest,
			)
		);
		Notifications::add(
			array(
				'type'     => 'backups.failed',
				'severity' => 'high',
				'title'    => $title,
				'body'     => esc_html( $text ),
				'link'     => 'admin.php?page=helix&p=/backups',
				'dedupe'   => 'backups.upload.' . $archive['id'],
			)
		);
		self::maybe_email( $title, $text );
		Retention::apply( Feature::instance()->settings() );
		return array(
			'done'    => true,
			'message' => $title . ': ' . $message,
			'result'  => array(
				'archive' => $archive['id'],
				'error'   => $message,
			),
		);
	}

	/**
	 * Mark failed, notify (bell always, email only when opted in), clean partial upload.
	 *
	 * @param array  $archive Archive.
	 * @param string $message Message.
	 * @return array
	 */
	public static function fail( array $archive, $message ) {
		Archives::update(
			$archive['id'],
			array(
				'status'      => 'failed',
				'error'       => substr( (string) $message, 0, 500 ),
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		if ( 'safety' !== $archive['kind'] ) {
			// Free the disk: a failed backup cannot be restored anyway.
			Storage::delete_archive( $archive['uid'] );
		}
		$title = sprintf( /* translators: %s: number */ __( 'Backup %s failed', 'helix' ), Archives::number( $archive['id'] ) );
		Events::emit( 'backups.failed', 'high', $title, array( 'error' => $message ) );
		Notifications::add(
			array(
				'type'     => 'backups.failed',
				'severity' => 'high',
				'title'    => $title,
				'body'     => esc_html( $message ),
				'link'     => 'admin.php?page=helix&p=/backups',
				'dedupe'   => 'backups.failed.' . $archive['id'],
			)
		);
		self::maybe_email( $title, $message );
		return array(
			'done'    => true,
			'message' => $title . ': ' . $message,
			'result'  => array(
				'archive' => $archive['id'],
				'error'   => $message,
			),
		);
	}

	/**
	 * Failure email, only when the owner switched it on.
	 *
	 * @param string $title   Title.
	 * @param string $message Message.
	 * @return void
	 */
	public static function maybe_email( $title, $message ) {
		if ( ! Feature::instance()->setting( 'email_on_failure', false ) ) {
			return;
		}
		$to = class_exists( '\Helix\Monitoring\NotificationManager' ) ? \Helix\Monitoring\NotificationManager::recipients() : array( get_option( 'admin_email' ) );
		if ( empty( $to ) ) {
			return;
		}
		$body = $title . "\n\n" . $message . "\n\n" . __( 'Open Helix › Backups to see the details and start a new backup:', 'helix' ) . "\n" . admin_url( 'admin.php?page=helix&p=/backups' ) . "\n";
		wp_mail( $to, '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $title, $body );
	}
}
