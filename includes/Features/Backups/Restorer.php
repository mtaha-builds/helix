<?php
/**
 * Restore job: fetch → verify → safety backup → import into shadow tables → search-replace →
 * atomic swap → files.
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
 * The live tables are untouched until every table of the backup has been imported into a
 * shadow table ({prefix}hlxr_<hash>). One RENAME TABLE statement then swaps them in, so the site
 * never runs on half a database. Progress lives in the job cursor (hlx_jobs, never restored) and
 * a restore-state.json file in the archive folder.
 */
final class Restorer {

	const JOB = 'backups_restore';

	/**
	 * Restore preview: what will be replaced and what will not.
	 *
	 * @param array $archive Archive.
	 * @return array
	 */
	public static function preview( array $archive ) {
		$m       = $archive['manifest'];
		$wpcom   = Http::is_wpcom();
		$local   = Archives::local_files( $archive );
		$missing = array();
		foreach ( isset( $m['files'] ) ? (array) $m['files'] : array() as $f ) {
			if ( ! isset( $local[ $f['name'] ] ) ) {
				$missing[] = $f['name'];
			}
		}
		$source = null;
		foreach ( $archive['remote'] as $dest => $info ) {
			if ( isset( $info['status'] ) && 'uploaded' === $info['status'] && Destinations::get( $dest ) ) {
				$source = $dest;
				break;
			}
		}
		$roots = array();
		foreach ( isset( $m['roots'] ) ? (array) $m['roots'] : array() as $r ) {
			$allowed = ! $wpcom || 'uploads' === $r;
			$roots[] = array(
				'root'    => $r,
				'allowed' => $allowed,
				'reason'  => $allowed ? '' : __( 'On WordPress.com, plugins and themes are restored from the WordPress.com dashboard (Jetpack VaultPress Backup), not by Helix.', 'helix' ),
				'target'  => str_replace( wp_normalize_path( ABSPATH ), '', FileZip::root_dir( $r ) ),
			);
		}
		$from = isset( $m['home_url'] ) ? untrailingslashit( (string) $m['home_url'] ) : '';
		$to   = untrailingslashit( home_url() );
		global $wpdb;
		$prefix_ok = ! isset( $m['db_prefix'] ) || $m['db_prefix'] === $wpdb->prefix;
		return array(
			'archive'        => Archives::to_api( $archive ),
			'has_db'         => ! empty( $m['tables'] ),
			'tables'         => isset( $m['tables'] ) ? array_values( (array) $m['tables'] ) : array(),
			'roots'          => $roots,
			'missing'        => $missing,
			'fetch_from'     => $missing ? $source : null,
			'fetch_label'    => $missing && $source ? Destinations::label( $source ) : '',
			// WordPress.com: restores go through WordPress.com / Jetpack Backup, never through Helix.
			'restorable'     => ( empty( $missing ) || null !== $source ) && $prefix_ok && ! is_multisite() && ! $wpcom,
			'blocked_reason' => $wpcom ? __( 'On WordPress.com, restore from your WordPress.com dashboard (Jetpack Backup). Helix backups can still be downloaded.', 'helix' ) : ( is_multisite()
				? __( 'Restoring on multisite networks is not supported yet. Use the backup files with your host’s tools.', 'helix' )
				: ( ! $prefix_ok ? sprintf( /* translators: 1: backup prefix, 2: site prefix */ __( 'This backup uses the table prefix %1$s but this site uses %2$s. Import the SQL file with your host’s tools instead.', 'helix' ), $m['db_prefix'], $wpdb->prefix ) : ( $missing && ! $source ? __( 'Some backup files are missing here and no destination holds a copy.', 'helix' ) : '' ) ) ),
			'replace'        => array(
				'needed' => '' !== $from && $from !== $to,
				'from'   => $from,
				'to'     => $to,
			),
			'not_restored'   => array(
				__( 'Helix itself (its plugin folder, its jobs and this backup list) is never overwritten, so Helix keeps working during the restore.', 'helix' ),
				__( 'Files added after the backup are kept; restoring files overwrites, it does not delete.', 'helix' ),
				__( 'Tables that exist now but are not in the backup are left as they are.', 'helix' ),
				__( 'Your Helix settings and the login of the person restoring are kept.', 'helix' ),
			),
			'wpcom'          => $wpcom,
			'wp_version'     => isset( $m['wp_version'] ) ? (string) $m['wp_version'] : '',
			'current_wp'     => get_bloginfo( 'version' ),
		);
	}

	/**
	 * Start a restore.
	 *
	 * @param array $archive Archive.
	 * @param array $opts    db (bool), roots (string[]), replace (bool).
	 * @return array|\WP_Error Job status.
	 */
	public static function start( array $archive, array $opts ) {
		if ( Runner::active_job() ) {
			return new \WP_Error( 'helix_backups_busy', __( 'A backup or restore is already running. Wait for it to finish.', 'helix' ), array( 'status' => 409 ) );
		}
		$p = self::preview( $archive );
		if ( ! $p['restorable'] ) {
			return new \WP_Error( 'helix_backups_not_restorable', $p['blocked_reason'], array( 'status' => 400 ) );
		}
		$allowed = array();
		foreach ( $p['roots'] as $r ) {
			if ( $r['allowed'] ) {
				$allowed[] = $r['root'];
			}
		}
		$roots = array_values( array_intersect( array_map( 'sanitize_key', (array) $opts['roots'] ), $allowed ) );
		$db    = ! empty( $opts['db'] ) && $p['has_db'];
		if ( ! $db && empty( $roots ) ) {
			return new \WP_Error( 'helix_backups_nothing', __( 'Choose the database, a folder, or both.', 'helix' ), array( 'status' => 400 ) );
		}
		$job = Jobs::start(
			self::JOB,
			array(
				'archive' => $archive['id'],
				'db'      => $db,
				'roots'   => $roots,
				'from'    => ! empty( $opts['replace'] ) && $p['replace']['needed'] ? $p['replace']['from'] : '',
				'to'      => $p['replace']['to'],
				'fetch'   => $p['fetch_from'],
				'user'    => get_current_user_id(),
			)
		);
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		Events::emit(
			'backups.restore_started',
			'high',
			sprintf( /* translators: %s: number */ __( 'Restore of %s started', 'helix' ), Archives::number( $archive['id'] ) ),
			array(
				'db' => $db,
				'roots' => $roots,
			)
		);
		return Jobs::status( $job );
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
		$archive = Archives::get( (int) $args['archive'] );
		if ( ! $archive ) {
			return array(
				'done' => true,
				'message' => __( 'The backup record was removed.', 'helix' ),
			);
		}
		$dir = Storage::archive_dir( $archive['uid'] );
		$c   = is_array( $cursor ) ? $cursor : array(
			'phase' => ! empty( $args['fetch'] ) ? 'fetch' : 'verify',
			'i'     => 0,
		);
		try {
			$r = self::advance( $c, $archive, $dir, $args, $deadline );
		} catch ( \Throwable $e ) {
			$r = new \WP_Error( 'helix_restore_exception', $e->getMessage() );
		}
		if ( is_wp_error( $r ) ) {
			self::drop_shadow( isset( $c['map'] ) ? $c['map'] : array() );
			if ( ! empty( $c['safety'] ) ) {
				$s = Archives::get( (int) $c['safety'] );
				if ( $s && 'running' === $s['status'] ) {
					Archives::update(
						$s['id'],
						array(
							'status' => 'failed',
							'error' => __( 'The restore stopped before the safety backup was finished.', 'helix' ),
							'finished_at' => gmdate( 'Y-m-d H:i:s' ),
						)
					);
				}
			}
			$title = sprintf( /* translators: %s: number */ __( 'Restore of %s failed', 'helix' ), Archives::number( $archive['id'] ) );
			$live  = empty( $c['swapped'] ) ? __( 'The live database was not changed.', 'helix' ) : '';
			Events::emit(
				'backups.restore_failed',
				'high',
				$title,
				array(
					'error' => $r->get_error_message(),
					'phase' => $c['phase'],
				)
			);
			Notifications::add(
				array(
					'type'     => 'backups.restore_failed',
					'severity' => 'high',
					'title'    => $title,
					'body'     => esc_html( $r->get_error_message() . ' ' . $live ),
					'link'     => 'admin.php?page=helix&p=/backups',
				)
			);
			Runner::maybe_email( $title, $r->get_error_message() . ' ' . $live );
			self::state(
				$dir,
				array(
					'phase' => 'failed',
					'error' => $r->get_error_message(),
				)
			);
			return array(
				'done'    => true,
				'message' => $title . ': ' . $r->get_error_message() . ' ' . $live,
				'result'  => array(
					'error' => $r->get_error_message(),
					'swapped' => ! empty( $c['swapped'] ),
				),
			);
		}
		return $r;
	}

	/**
	 * Write restore-state.json (outside every table being restored).
	 *
	 * @param string $dir   Dir.
	 * @param array  $state State.
	 * @return void
	 */
	private static function state( $dir, array $state ) {
		if ( '' !== $dir ) {
			$state['updated'] = gmdate( 'c' );
			file_put_contents( $dir . '/restore-state.json', wp_json_encode( $state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Phases.
	 *
	 * @param array  $c        Cursor.
	 * @param array  $archive  Archive.
	 * @param string $dir      Dir.
	 * @param array  $args     Args.
	 * @param float  $deadline Deadline.
	 * @return array|\WP_Error
	 */
	private static function advance( array &$c, array $archive, $dir, array $args, $deadline ) {
		$files = array();
		foreach ( isset( $archive['manifest']['files'] ) ? (array) $archive['manifest']['files'] : array() as $f ) {
			// Names come from a manifest that may have been read from remote storage: allow only Helix file names.
			if ( is_array( $f ) && isset( $f['name'], $f['role'] ) && Storage::valid_name( $f['name'] ) && 'manifest.json' !== $f['name'] ) {
				$files[] = $f;
			}
		}
		while ( microtime( true ) < $deadline ) {
			self::state( $dir, array( 'phase' => $c['phase'] ) );
			switch ( $c['phase'] ) {
				case 'fetch':
					$driver = Destinations::driver( (string) $args['fetch'] );
					if ( is_wp_error( $driver ) ) {
						return $driver;
					}
					$site = isset( $archive['remote'][ $args['fetch'] ]['site'] ) ? (string) $archive['remote'][ $args['fetch'] ]['site'] : '';
					while ( $c['i'] < count( $files ) && microtime( true ) < $deadline ) {
						$f     = $files[ $c['i'] ];
						$local = $dir . '/' . $f['name'];
						if ( file_exists( $local ) && (int) filesize( $local ) === (int) $f['size'] ) {
							++$c['i'];
							continue;
						}
						$done = $driver->download_step( $driver->key( $archive['uid'], $f['name'], $site ), (int) $f['size'], $local, $deadline );
						if ( is_wp_error( $done ) ) {
							return new \WP_Error( 'helix_restore_fetch', sprintf( /* translators: 1: file, 2: error */ __( 'Downloading %1$s failed: %2$s', 'helix' ), $f['name'], $done->get_error_message() ) );
						}
						if ( $done ) {
							++$c['i'];
						}
					}
					if ( $c['i'] >= count( $files ) ) {
						$c['phase'] = 'verify';
						$c['i']     = 0;
					}
					break;
				case 'verify':
					while ( $c['i'] < count( $files ) && microtime( true ) < $deadline ) {
						$f    = $files[ $c['i'] ];
						$need = 'database' === $f['role'] ? ! empty( $args['db'] ) : ! empty( $args['roots'] );
						if ( $need ) {
							$path = $dir . '/' . $f['name'];
							if ( ! file_exists( $path ) || hash_file( 'sha256', $path ) !== $f['sha256'] ) {
								return new \WP_Error( 'helix_restore_checksum', sprintf( /* translators: %s: file */ __( '%s is missing or damaged (its checksum does not match the manifest). Nothing was restored.', 'helix' ), $f['name'] ) );
							}
						}
						++$c['i'];
					}
					if ( $c['i'] >= count( $files ) ) {
						$c['phase'] = ! empty( $args['db'] ) ? 'safety' : 'files';
						$c['i']     = 0;
					}
					break;
				case 'safety':
					if ( empty( $c['safety'] ) ) {
						$safety = Archives::create(
							array(
								'kind'    => 'safety',
								'trigger' => 'safety',
								'note'    => sprintf( /* translators: %s: number */ __( 'Taken automatically before restoring %s', 'helix' ), Archives::number( $archive['id'] ) ),
							)
						);
						if ( ! $safety || '' === Storage::archive_dir( $safety['uid'] ) ) {
							return new \WP_Error( 'helix_restore_safety', __( 'Could not create the safety backup, so the restore did not start.', 'helix' ) );
						}
						$c['safety'] = $safety['id'];
						$c['sdb']    = DbDump::cursor();
					}
					$safety = Archives::get( (int) $c['safety'] );
					$sdir   = Storage::archive_dir( $safety['uid'] );
					$done   = DbDump::step( $c['sdb'], $sdir, $deadline );
					if ( is_wp_error( $done ) ) {
						return $done;
					}
					if ( $done ) {
						self::finish_safety( $safety, $sdir, $c['sdb'] );
						unset( $c['sdb'] );
						$c['phase'] = 'import';
						$c['imp']   = array(
							'part' => 0,
							'offset' => 0,
						);
						$c['map']   = array();
					}
					break;
				case 'import':
					$done = self::import_step( $c, $files, $dir, $deadline );
					if ( is_wp_error( $done ) ) {
						return $done;
					}
					if ( $done ) {
						$c['phase'] = '' !== (string) $args['from'] ? 'replace' : 'swap';
						$c['rep']   = array(
							't' => 0,
							'col' => 0,
							'last' => null,
							'changed' => 0,
						);
					}
					break;
				case 'replace':
					$done = self::replace_step( $c, (string) $args['from'], (string) $args['to'], $deadline );
					if ( $done ) {
						$c['phase'] = 'swap';
					}
					break;
				case 'swap':
					$r = self::swap( $c, (int) $args['user'] );
					if ( is_wp_error( $r ) ) {
						return $r;
					}
					$c['swapped'] = true;
					$c['phase']   = ! empty( $args['roots'] ) ? 'files' : 'done';
					$c['i']       = 0;
					$c['entry']   = 0;
					break;
				case 'files':
					$done = self::files_step( $c, $files, $dir, (array) $args['roots'], $deadline );
					if ( is_wp_error( $done ) ) {
						return $done;
					}
					if ( $done ) {
						$c['phase'] = 'done';
					}
					break;
				case 'done':
					wp_cache_flush();
					$msg = sprintf( /* translators: %s: number */ __( 'Restored %s.', 'helix' ), Archives::number( $archive['id'] ) );
					if ( ! empty( $c['rep']['changed'] ) ) {
						$msg .= ' ' . sprintf( /* translators: %s: count */ __( '%s values updated to this site’s address.', 'helix' ), number_format_i18n( $c['rep']['changed'] ) );
					}
					Events::emit(
						'backups.restored',
						'high',
						$msg,
						array(
							'archive' => $archive['id'],
							'safety' => isset( $c['safety'] ) ? $c['safety'] : 0,
						)
					);
					self::state( $dir, array( 'phase' => 'done' ) );
					return array(
						'cursor'   => $c,
						'done'     => true,
						'progress' => 700,
						'total'    => 700,
						'message'  => $msg,
						'result'   => array(
							'archive'      => $archive['id'],
							'safety'       => isset( $c['safety'] ) ? (int) $c['safety'] : 0,
							'files'        => isset( $c['written'] ) ? (int) $c['written'] : 0,
							'replaced'     => isset( $c['rep']['changed'] ) ? (int) $c['rep']['changed'] : 0,
							'relogin'      => ! empty( $c['swapped'] ),
						),
					);
			}
		}
		$order  = array( 'fetch', 'verify', 'safety', 'import', 'replace', 'swap', 'files', 'done' );
		$labels = array(
			'fetch'   => __( 'Downloading the backup', 'helix' ),
			'verify'  => __( 'Checking the backup files', 'helix' ),
			'safety'  => __( 'Taking a safety backup of the current database', 'helix' ),
			'import'  => __( 'Importing tables (the live site is not touched yet)', 'helix' ),
			'replace' => __( 'Updating the site address in the restored data', 'helix' ),
			'swap'    => __( 'Switching to the restored tables', 'helix' ),
			'files'   => __( 'Restoring files', 'helix' ),
			'done'    => __( 'Finishing', 'helix' ),
		);
		return array(
			'cursor'   => $c,
			'done'     => false,
			'progress' => (int) array_search( $c['phase'], $order, true ) * 100,
			'total'    => 700,
			'message'  => $labels[ $c['phase'] ],
		);
	}

	/**
	 * Close the safety archive (checksums + manifest).
	 *
	 * @param array  $safety Archive.
	 * @param string $sdir   Dir.
	 * @param array  $db     DbDump cursor.
	 * @return void
	 */
	private static function finish_safety( array $safety, $sdir, array $db ) {
		global $wpdb, $wp_version;
		$files = array();
		$size  = 0;
		foreach ( Runner::data_files( $sdir ) as $name => $role ) {
			$s       = (int) filesize( $sdir . '/' . $name );
			$files[] = array(
				'name' => $name,
				'role' => $role,
				'size' => $s,
				'sha256' => hash_file( 'sha256', $sdir . '/' . $name ),
				'entries' => null,
			);
			$size   += $s;
		}
		$tables = array();
		foreach ( $db['tables'] as $t ) {
			$tables[] = array(
				'name' => $t[0],
				'rows' => isset( $db['counts'][ $t[0] ] ) ? (int) $db['counts'][ $t[0] ] : 0,
			);
		}
		$manifest = array(
			'format'     => 'helix-backup',
			'version'    => 1,
			'uid'        => $safety['uid'],
			'kind'       => 'safety',
			'created'    => gmdate( 'c' ),
			'site_url'   => site_url(),
			'home_url'   => home_url(),
			'wp_version' => $wp_version,
			'db_prefix'  => $wpdb->prefix,
			'tables'     => $tables,
			'rows'       => (int) $db['rows'],
			'roots'      => array(),
			'file_count' => 0,
			'files'      => $files,
			'size'       => $size,
		);
		file_put_contents( $sdir . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		Archives::update(
			$safety['id'],
			array(
				'status' => 'complete',
				'manifest' => $manifest,
				'size' => $size,
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Shadow table name for a live table.
	 *
	 * @param string $table Table.
	 * @return string
	 */
	public static function shadow( $table ) {
		global $wpdb;
		return $wpdb->prefix . 'hlxr_' . substr( md5( $table ), 0, 12 );
	}

	/**
	 * Rewrite one statement to target the shadow table. Returns '' to skip.
	 *
	 * @param string $line Statement.
	 * @param array  $map  Map (by reference) live => shadow.
	 * @return string
	 */
	public static function rewrite( $line, array &$map ) {
		foreach ( array( 'INSERT INTO `', 'DROP TABLE IF EXISTS `', 'CREATE TABLE `' ) as $head ) {
			if ( 0 !== strpos( $line, $head ) ) {
				continue;
			}
			$end = strpos( $line, '`', strlen( $head ) );
			if ( false === $end ) {
				return '';
			}
			$table = substr( $line, strlen( $head ), $end - strlen( $head ) );
			// Helix only exports this site's own prefixed tables; anything else in a file is ignored.
			global $wpdb;
			if ( '' === $table || 0 !== strpos( $table, $wpdb->prefix ) || ! preg_match( '/^[A-Za-z0-9_$]+$/', $table ) || DbDump::skip_table( $table ) ) {
				return '';
			}
			$shadow = self::shadow( $table );
			if ( 'CREATE TABLE `' === $head ) {
				$map[ $table ] = $shadow;
			}
			return $head . $shadow . substr( $line, $end );
		}
		// Only the session settings Helix writes at the top of each part (never SET GLOBAL, SET PASSWORD...).
		if ( preg_match( "/^SET (NAMES [a-z0-9_]+( COLLATE [a-z0-9_]+)?|FOREIGN_KEY_CHECKS ?= ?[01]|UNIQUE_CHECKS ?= ?[01]|SQL_MODE ?= ?'[A-Z_,]*'|time_zone ?= ?'[+\-0-9:]+');?$/i", $line ) ) {
			return $line;
		}
		return ''; // Comments and anything unexpected.
	}

	/**
	 * Import database parts into shadow tables.
	 *
	 * @param array  $c        Cursor.
	 * @param array  $files    Manifest files.
	 * @param string $dir      Dir.
	 * @param float  $deadline Deadline.
	 * @return bool|\WP_Error
	 */
	private static function import_step( array &$c, array $files, $dir, $deadline ) {
		global $wpdb;
		$parts = array();
		foreach ( $files as $f ) {
			if ( 'database' === $f['role'] ) {
				$parts[] = $f['name'];
			}
		}
		sort( $parts );
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		while ( $c['imp']['part'] < count( $parts ) && microtime( true ) < $deadline ) {
			$path = $dir . '/' . $parts[ $c['imp']['part'] ];
			$gz   = '.gz' === substr( $path, -3 );
			$h    = $gz ? gzopen( $path, 'rb' ) : fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( ! $h ) {
				return new \WP_Error( 'helix_restore_read', __( 'Could not open the database file of the backup.', 'helix' ) );
			}
			if ( $c['imp']['offset'] > 0 ) {
				$gz ? gzseek( $h, (int) $c['imp']['offset'] ) : fseek( $h, (int) $c['imp']['offset'] );
			}
			$buf    = '';
			$offset = (int) $c['imp']['offset'];
			$eof    = false;
			while ( microtime( true ) < $deadline ) {
				$nl = strpos( $buf, "\n" );
				if ( false === $nl ) {
					$chunk = $gz ? gzread( $h, 1048576 ) : fread( $h, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					if ( false === $chunk || '' === $chunk ) {
						$eof = true;
						if ( '' === trim( $buf ) ) {
							break;
						}
						$nl  = strlen( $buf );
						$buf .= "\n";
					} else {
						$buf .= $chunk;
						continue;
					}
				}
				$line    = substr( $buf, 0, $nl );
				$buf     = (string) substr( $buf, $nl + 1 );
				$offset += $nl + 1;
				$line    = rtrim( $line, "\r" );
				if ( '' === $line || 0 === strpos( $line, '--' ) ) {
					continue;
				}
				$sql = self::rewrite( $line, $c['map'] );
				if ( '' === $sql ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- statements from Helix's own verified backup file, table names rewritten.
				if ( false === $wpdb->query( $sql ) ) {
					$gz ? gzclose( $h ) : fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					return new \WP_Error( 'helix_restore_sql', sprintf( /* translators: %s: error */ __( 'A statement in the backup could not be imported: %s', 'helix' ), substr( $wpdb->last_error, 0, 200 ) ) );
				}
			}
			$gz ? gzclose( $h ) : fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( $eof ) {
				++$c['imp']['part'];
				$c['imp']['offset'] = 0;
			} else {
				$c['imp']['offset'] = $offset;
			}
		}
		return $c['imp']['part'] >= count( $parts );
	}

	/**
	 * Serialization-safe search-replace inside the shadow tables, batched by primary key.
	 *
	 * @param array  $c        Cursor.
	 * @param string $from     Old URL.
	 * @param string $to       New URL.
	 * @param float  $deadline Deadline.
	 * @return bool Done.
	 */
	private static function replace_step( array &$c, $from, $to, $deadline ) {
		global $wpdb;
		$pairs  = Replacer::url_pairs( $from, $to );
		$tables = array_keys( $c['map'] );
		$host   = (string) wp_parse_url( $from, PHP_URL_HOST );
		while ( $c['rep']['t'] < count( $tables ) && microtime( true ) < $deadline ) {
			$live   = $tables[ $c['rep']['t'] ];
			$shadow = $c['map'][ $live ];
			list( $pk, $pks ) = DbDump::primary_key( $shadow );
			$pk     = '' !== $pk ? $pk : ( 1 === count( $pks ) ? $pks[0] : '' );
			$cols   = array();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			foreach ( (array) $wpdb->get_results( 'SHOW COLUMNS FROM `' . esc_sql( $shadow ) . '`', ARRAY_A ) as $col ) {
				if ( preg_match( '/char|text/i', $col['Type'] ) && $col['Field'] !== $pk && ! ( 'guid' === $col['Field'] && $live === $wpdb->posts ) ) {
					$cols[] = $col['Field'];
				}
			}
			if ( '' === $pk || ! isset( $cols[ $c['rep']['col'] ] ) ) {
				++$c['rep']['t'];
				$c['rep']['col']  = 0;
				$c['rep']['last'] = null;
				continue;
			}
			$col  = $cols[ $c['rep']['col'] ];
			$s    = esc_sql( $shadow );
			$p    = esc_sql( $pk );
			$q    = esc_sql( $col );
			$like = '%' . $wpdb->esc_like( $host ) . '%';
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$rows = null === $c['rep']['last']
				? $wpdb->get_results( $wpdb->prepare( "SELECT `{$p}` AS k, `{$q}` AS v FROM `{$s}` WHERE `{$q}` LIKE %s ORDER BY `{$p}` ASC LIMIT 200", $like ), ARRAY_A )
				: $wpdb->get_results( $wpdb->prepare( "SELECT `{$p}` AS k, `{$q}` AS v FROM `{$s}` WHERE `{$q}` LIKE %s AND `{$p}` > %s ORDER BY `{$p}` ASC LIMIT 200", $like, $c['rep']['last'] ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$new = Replacer::replace( (string) $row['v'], $pairs );
				if ( $new !== $row['v'] ) {
					$wpdb->query( $wpdb->prepare( "UPDATE `{$s}` SET `{$q}` = %s WHERE `{$p}` = %s", $new, $row['k'] ) );
					++$c['rep']['changed'];
				}
				$c['rep']['last'] = $row['k'];
			}
			// phpcs:enable
			if ( count( (array) $rows ) < 200 ) {
				++$c['rep']['col'];
				$c['rep']['last'] = null;
			}
		}
		return $c['rep']['t'] >= count( $tables );
	}

	/**
	 * Atomic swap. Keeps Helix settings, keeps Helix active and keeps the restoring user's
	 * login sessions so they are not locked out.
	 *
	 * @param array $c       Cursor.
	 * @param int   $user_id User.
	 * @return true|\WP_Error
	 */
	private static function swap( array &$c, $user_id ) {
		global $wpdb;
		$map = $c['map'];
		if ( empty( $map ) ) {
			return new \WP_Error( 'helix_restore_empty', __( 'The backup contains no tables.', 'helix' ) );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$opt_live = $wpdb->options;
		if ( isset( $map[ $opt_live ] ) ) {
			$so = esc_sql( $map[ $opt_live ] );
			$wpdb->query( "DELETE FROM `{$so}` WHERE option_name LIKE 'helix\\_%'" );
			$wpdb->query( "INSERT INTO `{$so}` SELECT * FROM `" . esc_sql( $opt_live ) . "` WHERE option_name LIKE 'helix\\_%'" );
			$active = $wpdb->get_var( "SELECT option_value FROM `{$so}` WHERE option_name = 'active_plugins'" );
			$list   = is_string( $active ) ? @unserialize( $active, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			$list   = is_array( $list ) ? $list : array();
			$self   = defined( 'HELIX_FILE' ) ? plugin_basename( HELIX_FILE ) : '';
			if ( '' !== $self && ! in_array( $self, $list, true ) && ! is_multisite() ) {
				$list[] = $self;
				$wpdb->query( $wpdb->prepare( "UPDATE `{$so}` SET option_value = %s WHERE option_name = 'active_plugins'", serialize( array_values( $list ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			}
		}
		if ( $user_id && isset( $map[ $wpdb->usermeta ] ) ) {
			$sm     = esc_sql( $map[ $wpdb->usermeta ] );
			$tokens = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM `{$wpdb->usermeta}` WHERE user_id = %d AND meta_key = 'session_tokens'", $user_id ) );
			if ( null !== $tokens ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM `{$sm}` WHERE user_id = %d AND meta_key = 'session_tokens'", $user_id ) );
				$wpdb->query( $wpdb->prepare( "INSERT INTO `{$sm}` (user_id, meta_key, meta_value) VALUES (%d, 'session_tokens', %s)", $user_id, $tokens ) );
			}
		}
		$renames = array();
		$old     = array();
		foreach ( $map as $live => $shadow ) {
			$exists = $live === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $live ) ) );
			if ( $exists ) {
				$o         = $wpdb->prefix . 'hlxo_' . substr( md5( $live ), 0, 12 );
				$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $o ) . '`' );
				$renames[] = '`' . esc_sql( $live ) . '` TO `' . esc_sql( $o ) . '`';
				$old[]     = $o;
			}
			$renames[] = '`' . esc_sql( $shadow ) . '` TO `' . esc_sql( $live ) . '`';
		}
		if ( false === $wpdb->query( 'RENAME TABLE ' . implode( ', ', $renames ) ) ) {
			return new \WP_Error( 'helix_restore_swap', sprintf( /* translators: %s: error */ __( 'Switching to the restored tables failed: %s', 'helix' ), substr( $wpdb->last_error, 0, 200 ) ) );
		}
		$c['map'] = array();
		foreach ( $old as $o ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $o ) . '`' );
		}
		// phpcs:enable
		wp_cache_flush();
		return true;
	}

	/**
	 * Drop leftover shadow tables after a failure (live tables untouched).
	 *
	 * @param array $map Map.
	 * @return void
	 */
	public static function drop_shadow( array $map ) {
		global $wpdb;
		foreach ( $map as $shadow ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $shadow ) . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Whether a ZIP entry may be written on this site.
	 *
	 * @param string   $entry Entry.
	 * @param string[] $roots Chosen roots.
	 * @return bool
	 */
	public static function entry_allowed( $entry, array $roots ) {
		if ( '' === $entry || false !== strpos( $entry, '..' ) || false !== strpos( $entry, "\0" ) || false !== strpos( $entry, ':' ) || '/' === $entry[0] || '\\' === $entry[0] ) {
			return false;
		}
		$root = strtok( $entry, '/' );
		if ( ! in_array( $root, $roots, true ) ) {
			return false;
		}
		if ( FileZip::excluded( $entry, FileZip::builtin_excludes() ) ) {
			return false;
		}
		// Never overwrite Helix itself mid-restore.
		$self = defined( 'HELIX_FILE' ) ? dirname( plugin_basename( HELIX_FILE ) ) : 'helix';
		if ( 'plugins' === $root && ( 0 === strpos( $entry, 'plugins/' . $self . '/' ) ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Extract ZIP parts entry by entry.
	 *
	 * @param array    $c        Cursor.
	 * @param array    $files    Manifest files.
	 * @param string   $dir      Dir.
	 * @param string[] $roots    Roots.
	 * @param float    $deadline Deadline.
	 * @return bool|\WP_Error
	 */
	private static function files_step( array &$c, array $files, $dir, array $roots, $deadline ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'helix_restore_zip', __( 'The PHP zip extension is not installed, so files cannot be restored.', 'helix' ) );
		}
		$parts = array();
		foreach ( $files as $f ) {
			if ( 'files' === $f['role'] ) {
				$parts[] = $f['name'];
			}
		}
		sort( $parts );
		if ( ! isset( $c['written'] ) ) {
			$c['written'] = 0;
		}
		while ( $c['i'] < count( $parts ) && microtime( true ) < $deadline ) {
			$zip = new \ZipArchive();
			if ( true !== $zip->open( $dir . '/' . $parts[ $c['i'] ] ) ) {
				return new \WP_Error( 'helix_restore_zip', sprintf( /* translators: %s: file */ __( 'Could not open %s.', 'helix' ), $parts[ $c['i'] ] ) );
			}
			$n = $zip->numFiles;
			while ( $c['entry'] < $n && microtime( true ) < $deadline ) {
				$name = (string) $zip->getNameIndex( (int) $c['entry'] );
				++$c['entry'];
				$name = str_replace( '\\', '/', $name );
				if ( '/' === substr( $name, -1 ) || ! self::entry_allowed( $name, $roots ) ) {
					continue;
				}
				$target = FileZip::abs( $name );
				if ( '' === $target ) {
					continue;
				}
				wp_mkdir_p( dirname( $target ) );
				$in = $zip->getStream( $name );
				if ( ! $in ) {
					continue;
				}
				$tmp = dirname( $target ) . '/.hlx-tmp-' . wp_generate_password( 6, false, false );
				$out = fopen( $tmp, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				if ( ! $out ) {
					fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					$zip->close();
					return new \WP_Error( 'helix_restore_write', sprintf( /* translators: %s: path */ __( 'Could not write %s. Check folder permissions.', 'helix' ), $name ) );
				}
				stream_copy_to_stream( $in, $out );
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				if ( ! @rename( $tmp, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
					wp_delete_file( $tmp );
					$zip->close();
					return new \WP_Error( 'helix_restore_write', sprintf( /* translators: %s: path */ __( 'Could not replace %s. Check folder permissions.', 'helix' ), $name ) );
				}
				++$c['written'];
			}
			$zip->close();
			if ( $c['entry'] >= $n ) {
				++$c['i'];
				$c['entry'] = 0;
			}
		}
		return $c['i'] >= count( $parts );
	}
}
