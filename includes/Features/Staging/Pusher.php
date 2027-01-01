<?php
/**
 * Push staging to live: a dry-run plan first, then a push that keeps everything it replaces,
 * and a one-click undo of the latest push.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

use Helix\Core\Events;
use Helix\Core\Notifications;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged

/**
 * Plan lines: "<A|M|D>\t<rel>\t<size>\t<mtime>" (Added on staging, Modified, Deleted on staging).
 *
 * Safety model:
 * - Tables are rebuilt from staging into temporary hlxtmp<N>_ tables while the live site keeps
 *   running, then swapped in with one atomic RENAME. The replaced live tables are kept as
 *   hlxbak<N>_ tables (that is the backup, and what "Undo push" puts back).
 * - Every live file that is overwritten or removed is copied to a protected backup folder first.
 * - Helix's own tables, its plugin folder and live-only options (search visibility, cron,
 *   Helix state, transients) and the admins' login sessions are never taken from staging.
 */
final class Pusher {

	/**
	 * A plan is valid this long.
	 */
	const PLAN_TTL = 7200;

	/**
	 * Samples kept per change type.
	 */
	const SAMPLES = 40;

	/**
	 * Tables of a staging copy that can be pushed: live name => info.
	 *
	 * @param array $site Site.
	 * @return array[]
	 */
	public static function tables( array $site ) {
		global $wpdb;
		$out = array();
		foreach ( Database::prefixed( $site['prefix'] ) as $t ) {
			$live = Database::swap_prefix( $t, $site['prefix'], $wpdb->prefix );
			if ( 0 === strpos( $live, $wpdb->prefix . 'hlx_' ) ) {
				continue;
			}
			$out[] = array(
				'table'   => $live,
				'staging' => $t,
				'is_new'  => ! Database::exists( $live ),
				'core'    => in_array( substr( $live, strlen( $wpdb->prefix ) ), array( 'posts', 'postmeta', 'options', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'comments', 'commentmeta', 'users', 'usermeta', 'links' ), true ),
			);
		}
		return $out;
	}

	/**
	 * Start a dry run.
	 *
	 * @param array $site  Site.
	 * @param array $scope { areas[], tables[], remove_deleted }.
	 * @return string|\WP_Error Job id.
	 */
	public static function start_plan( array $site, array $scope ) {
		if ( 'ready' !== $site['status'] ) {
			return new \WP_Error( 'helix_staging_not_ready', __( 'This staging copy is not ready.', 'helix' ), array( 'status' => 409 ) );
		}
		$areas = array_values( array_intersect( array_keys( Files::AREAS ), array_map( 'sanitize_key', (array) $scope['areas'] ) ) );
		$known = wp_list_pluck( self::tables( $site ), 'table' );
		$tabs  = array_values( array_intersect( $known, (array) $scope['tables'] ) );
		if ( ! $areas && ! $tabs ) {
			return new \WP_Error( 'helix_staging_scope', __( 'Choose at least one folder or table to push.', 'helix' ), array( 'status' => 400 ) );
		}
		// "Remove files deleted on staging" must never remove live files that are only missing
		// from the copy because they could not be copied or were too big. Those paths are listed
		// (up to 20 of each) and skipped; when there were more than the list holds, the option
		// is refused for this copy.
		if ( ! empty( $scope['remove_deleted'] ) ) {
			$failed  = isset( $site['failed_files'] ) ? count( (array) $site['failed_files'] ) : 0;
			$large   = isset( $site['large_files'] ) ? count( (array) $site['large_files'] ) : 0;
			$nfailed = isset( $site['nfailed'] ) ? (int) $site['nfailed'] : $failed;
			$nlarge  = isset( $site['nskipped'] ) ? (int) $site['nskipped'] : $large;
			if ( $nfailed > $failed || $nlarge > $large ) {
				return new \WP_Error( 'helix_staging_remove_deleted', __( 'Some files could not be copied into this staging copy, so Helix cannot tell which files were really deleted on staging. Turn off "Remove files deleted on staging" for this copy, or make a fresh copy.', 'helix' ), array( 'status' => 409 ) );
			}
		}
		Registry::set_plan( null );
		return Ops::start(
			Ops::JOB_PLAN,
			array(
				'site'           => $site['name'],
				'areas'          => $areas,
				'tables'         => $tabs,
				'remove_deleted' => ! empty( $scope['remove_deleted'] ),
			),
			array( 'site' => $site['name'] )
		);
	}

	/**
	 * Plan job.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 * @throws \RuntimeException On failure.
	 */
	public static function plan( $cursor, array $args, $deadline ) {
		$site = Registry::site( $args['site'] );
		if ( ! $site ) {
			throw new \RuntimeException( __( 'The staging copy is gone.', 'helix' ) );
		}
		$c = is_array( $cursor ) ? $cursor : null;
		if ( null === $c ) {
			$data = Registry::data_dir( $site['token'] );
			if ( is_wp_error( $data ) ) {
				throw new \RuntimeException( $data->get_error_message() );
			}
			$token = strtolower( wp_generate_password( 12, false, false ) );
			$file  = $data . '/plan-' . $token . '.txt';
			file_put_contents( $file, '' );
			$c = array(
				'file'    => $file,
				'token'   => $token,
				'ai'      => 0,
				'mode'    => 'staging',
				'walk'    => null,
				'counts'  => array(
					'A' => 0,
					'M' => 0,
					'D' => 0,
					'bytes' => 0,
				),
				'samples' => array(
					'A' => array(),
					'M' => array(),
					'D' => array(),
				),
				'areas'   => array(),
			);
		}
		$areas = (array) $args['areas'];
		$live  = Ops::live_root();
		$stg   = $site['dir'];
		while ( $c['ai'] < count( $areas ) && microtime( true ) < $deadline ) {
			$area = $areas[ $c['ai'] ];
			$rel0 = Files::AREAS[ $area ];
			if ( null === $c['walk'] ) {
				$c['walk'] = array( 'stack' => array( $rel0 ) );
				if ( ! isset( $c['areas'][ $area ] ) ) {
					$c['areas'][ $area ] = array(
						'A' => 0,
						'M' => 0,
						'D' => 0,
					);
				}
			}
			$lines = '';
			$skip  = function ( $rel, $is_dir ) {
				return Files::skip_for_push( $rel, $is_dir );
			};
			$add   = function ( $type, $rel, $size, $mtime ) use ( &$lines, &$c, $area ) {
				$lines .= $type . "\t" . $rel . "\t" . $size . "\t" . $mtime . "\n";
				++$c['counts'][ $type ];
				++$c['areas'][ $area ][ $type ];
				if ( 'D' !== $type ) {
					$c['counts']['bytes'] += $size;
				}
				if ( count( $c['samples'][ $type ] ) < self::SAMPLES ) {
					$c['samples'][ $type ][] = $rel;
				}
			};
			if ( 'staging' === $c['mode'] ) {
				if ( ! is_dir( $stg . '/' . $rel0 ) ) {
					$c['walk']['stack'] = array();
				}
				$c['walk'] = Files::walk(
					$stg,
					$c['walk'],
					$deadline,
					function ( $rel, $size, $mtime ) use ( $live, $stg, $add ) {
						if ( ! file_exists( $live . '/' . $rel ) ) {
							$add( 'A', $rel, $size, $mtime );
						} elseif ( Files::differs( $stg . '/' . $rel, $live . '/' . $rel, $size, $mtime ) ) {
							$add( 'M', $rel, $size, $mtime );
						}
					},
					$skip
				);
			} else {
				if ( ! is_dir( $live . '/' . $rel0 ) ) {
					$c['walk']['stack'] = array();
				}
				// Files never copied into the staging copy are not "deleted on staging": media
				// when the copy was made without it, and files that failed or were too big.
				$not_copied = array_flip(
					array_merge(
						isset( $site['failed_files'] ) ? (array) $site['failed_files'] : array(),
						isset( $site['large_files'] ) ? (array) $site['large_files'] : array()
					)
				);
				$no_media   = empty( $site['include_uploads'] );
				$c['walk']  = Files::walk(
					$live,
					$c['walk'],
					$deadline,
					function ( $rel, $size, $mtime ) use ( $stg, $add, $not_copied, $no_media ) {
						if ( isset( $not_copied[ $rel ] ) || ( $no_media && 0 === strpos( strtolower( $rel ), 'wp-content/uploads/' ) ) ) {
							return;
						}
						if ( ! file_exists( $stg . '/' . $rel ) ) {
							$add( 'D', $rel, $size, $mtime );
						}
					},
					function ( $rel, $is_dir ) use ( $skip, $site ) {
						// Folders left out of the copy on purpose are never "deleted on staging".
						return $skip( $rel, $is_dir ) || ( 'wp-content/uploads' === strtolower( $rel ) && empty( $site['include_uploads'] ) );
					}
				);
			}
			if ( '' !== $lines ) {
				file_put_contents( $c['file'], $lines, FILE_APPEND );
			}
			if ( ! empty( $c['walk']['done'] ) ) {
				$c['walk'] = null;
				if ( 'staging' === $c['mode'] && ! empty( $args['remove_deleted'] ) ) {
					$c['mode'] = 'live';
				} else {
					$c['mode'] = 'staging';
					++$c['ai'];
				}
			}
		}
		if ( $c['ai'] < count( $areas ) ) {
			return array(
				'cursor'   => $c,
				'done'     => false,
				'progress' => $c['ai'],
				'total'    => count( $areas ) + 1,
				/* translators: %s: folder */
				'message'  => sprintf( __( 'Comparing %s', 'helix' ), Files::AREAS[ $areas[ $c['ai'] ] ] ),
			);
		}

		// Tables: row counts now vs. when the copy was made.
		$tables = array();
		$info   = array();
		foreach ( self::tables( $site ) as $t ) {
			$info[ $t['table'] ] = $t;
		}
		foreach ( (array) $args['tables'] as $t ) {
			if ( ! isset( $info[ $t ] ) ) {
				continue;
			}
			$live_now  = $info[ $t ]['is_new'] ? 0 : Database::count( $t );
			$live_then = isset( $site['rows'][ $t ] ) ? (int) $site['rows'][ $t ] : null;
			$tables[]  = array(
				'table'        => $t,
				'is_new'       => $info[ $t ]['is_new'],
				'staging_rows' => Database::count( $info[ $t ]['staging'] ),
				'live_rows'    => $live_now,
				'live_then'    => $live_then,
				'live_changed' => null !== $live_then && $live_now !== $live_then,
			);
		}
		$plan = array(
			'site'           => $site['name'],
			'token'          => $c['token'],
			'file'           => $c['file'],
			'areas'          => $areas,
			'area_counts'    => $c['areas'],
			'tables'         => $tables,
			'remove_deleted' => ! empty( $args['remove_deleted'] ),
			'counts'         => $c['counts'],
			'samples'        => $c['samples'],
			'created_at'     => gmdate( 'Y-m-d H:i:s' ),
			'created_ts'     => time(),
		);
		Registry::set_plan( $plan );
		return array(
			'cursor'   => null,
			'done'     => true,
			'progress' => 1,
			'total'    => 1,
			'message'  => __( 'Preview ready', 'helix' ),
			'result'   => array( 'token' => $c['token'] ),
		);
	}

	/**
	 * Start the push for the current plan.
	 *
	 * @param array  $site  Site.
	 * @param string $token Plan token the admin reviewed.
	 * @return array|\WP_Error { job, push }
	 */
	public static function start_push( array $site, $token ) {
		$plan = Registry::plan();
		if ( ! $plan || $plan['site'] !== $site['name'] || ! hash_equals( (string) $plan['token'], (string) $token ) ) {
			return new \WP_Error( 'helix_staging_plan', __( 'Preview the changes again before pushing.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( time() - (int) $plan['created_ts'] > self::PLAN_TTL ) {
			return new \WP_Error( 'helix_staging_plan_old', __( 'The preview is more than two hours old. Preview again so you see what will really change.', 'helix' ), array( 'status' => 409 ) );
		}
		$id = Registry::next_push_id();
		$old = Registry::push( $id );
		if ( $old ) {
			self::drop_backup( $old );
		}
		$job = Ops::start(
			Ops::JOB_PUSH,
			array(
				'site'  => $site['name'],
				'push'  => $id,
				'token' => $plan['token'],
			),
			array(
				'site' => $site['name'],
				'push' => $id,
			)
		);
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$push = Registry::put_push(
			$id,
			array(
				'site'           => $site['name'],
				'status'         => 'running',
				'job'            => $job,
				'areas'          => $plan['areas'],
				'tables'         => wp_list_pluck( $plan['tables'], 'table' ),
				'counts'         => $plan['counts'],
				'remove_deleted' => $plan['remove_deleted'],
				'started_at'     => gmdate( 'Y-m-d H:i:s' ),
				'user'           => get_current_user_id(),
				'replaced'       => array(),
				'added'          => array(),
				'backup'         => '',
				'plan_file'      => $plan['file'],
				'error'          => '',
			)
		);
		do_action( 'helix_staging_before_push', $push, $site );
		Events::emit( 'staging.push_started', 'medium', sprintf( /* translators: %s: name */ __( 'Pushing staging copy "%s" to live', 'helix' ), $site['name'] ), array( 'push' => $id ) );
		return array(
			'job'  => $job,
			'push' => $push,
		);
	}

	/**
	 * Push job.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 * @throws \RuntimeException On failure.
	 */
	public static function push( $cursor, array $args, $deadline ) {
		global $wpdb;
		$site = Registry::site( $args['site'] );
		$push = Registry::push( (int) $args['push'] );
		if ( ! $site || ! $push ) {
			throw new \RuntimeException( __( 'The staging copy or push record is gone.', 'helix' ) );
		}
		$id = (int) $push['id'];
		$c  = is_array( $cursor ) ? $cursor : array( 'phase' => 'init' );

		if ( 'init' === $c['phase'] ) {
			$backup = Registry::data_dir( 'push-' . $id . '-' . strtolower( wp_generate_password( 10, false, false ) ) );
			if ( is_wp_error( $backup ) ) {
				throw new \RuntimeException( $backup->get_error_message() );
			}
			Database::drop_prefix( 'hlxtmp' . $id . '_' );
			Database::drop_prefix( 'hlxbak' . $id . '_' );
			copy( $push['plan_file'], $backup . '/plan.txt' );
			Registry::put_push( $id, array( 'backup' => $backup ) );
			$c = array(
				'phase'  => 'tables',
				'backup' => $backup,
				'ti'     => 0,
				'tc'     => array(),
				'files'  => array( 'offset' => 0 ),
			);
		}

		if ( 'tables' === $c['phase'] ) {
			$tables   = (array) $push['tables'];
			$replacer = Ops::reverse( $site );
			while ( $c['ti'] < count( $tables ) && microtime( true ) < $deadline ) {
				$live = $tables[ $c['ti'] ];
				$src  = Database::swap_prefix( $live, $wpdb->prefix, $site['prefix'] );
				$tmp  = Database::swap_prefix( $live, $wpdb->prefix, 'hlxtmp' . $id . '_' );
				if ( empty( $c['tc']['created'] ) ) {
					Database::create_like( $src, $tmp );
					$c['tc'] = array( 'created' => true );
				}
				$c['tc'] = Database::copy_batch( $src, $tmp, $c['tc'], $deadline, $replacer, self::reverse_filter( $live, $wpdb->prefix, $site['prefix'] ) );
				if ( ! empty( $c['tc']['done'] ) ) {
					self::keep_live_rows( $live, $tmp );
					++$c['ti'];
					$c['tc'] = array();
				}
			}
			if ( $c['ti'] >= count( $tables ) ) {
				$c['phase'] = 'backup';
			}
		}

		if ( 'backup' === $c['phase'] && microtime( true ) < $deadline ) {
			$c['files'] = self::each_line(
				$push['plan_file'],
				$c['files'],
				$deadline,
				function ( $type, $rel ) use ( $c ) {
					if ( 'A' !== $type && file_exists( Ops::live_root() . '/' . $rel ) ) {
						if ( ! Files::copy_one( Ops::live_root() . '/' . $rel, $c['backup'] . '/files/' . $rel ) ) {
							throw new \RuntimeException( sprintf( /* translators: %s: file */ __( 'Could not back up %s, so the push stopped before changing any live file.', 'helix' ), $rel ) );
						}
					}
				}
			);
			if ( ! empty( $c['files']['done'] ) ) {
				$c['phase'] = 'files';
				$c['files'] = array(
					'offset' => 0,
					'failed' => array(),
				);
			}
		}

		if ( 'files' === $c['phase'] && microtime( true ) < $deadline ) {
			$failed     = isset( $c['files']['failed'] ) ? $c['files']['failed'] : array();
			$c['files'] = self::each_line(
				$push['plan_file'],
				$c['files'],
				$deadline,
				function ( $type, $rel, $mtime ) use ( $site, &$failed ) {
					$to = Ops::live_root() . '/' . $rel;
					if ( 'D' === $type ) {
						if ( file_exists( $to ) && ! @unlink( $to ) && count( $failed ) < 20 ) {
							$failed[] = $rel;
						}
						return;
					}
					if ( ! Files::copy_one( $site['dir'] . '/' . $rel, $to, $mtime ) && count( $failed ) < 20 ) {
						$failed[] = $rel;
					}
				}
			);
			$c['files']['failed'] = $failed;
			if ( ! empty( $c['files']['done'] ) ) {
				$c['phase']        = 'swap';
				$c['failed_files'] = $failed;
			}
		}

		if ( 'swap' === $c['phase'] ) {
			return self::swap( $site, $push, $c );
		}

		$total = count( (array) $push['tables'] ) + 2;
		$done  = 'tables' === $c['phase'] ? $c['ti'] : ( 'backup' === $c['phase'] ? count( (array) $push['tables'] ) : $total - 1 );
		$msg   = 'tables' === $c['phase']
			? sprintf( /* translators: %s: table */ __( 'Preparing table %s (the live table is untouched until the end)', 'helix' ), isset( $push['tables'][ $c['ti'] ] ) ? $push['tables'][ $c['ti'] ] : '' )
			: ( 'backup' === $c['phase'] ? __( 'Backing up live files that will change', 'helix' ) : __( 'Copying files to live', 'helix' ) );
		return array(
			'cursor'   => $c,
			'done'     => false,
			'progress' => $done,
			'total'    => $total,
			'message'  => $msg,
		);
	}

	/**
	 * Row filter for staging → live.
	 *
	 * @param string $live_table Live table.
	 * @param string $live       Live prefix.
	 * @param string $stg        Staging prefix.
	 * @return callable|null
	 */
	private static function reverse_filter( $live_table, $live, $stg ) {
		if ( $live_table === $live . 'options' ) {
			return function ( $row ) use ( $live, $stg ) {
				$n = (string) $row['option_name'];
				if ( Ops::live_only_option( $n ) ) {
					return null;
				}
				if ( $stg . 'user_roles' === $n ) {
					$row['option_name'] = $live . 'user_roles';
				}
				return $row;
			};
		}
		if ( $live_table === $live . 'usermeta' ) {
			return function ( $row ) use ( $live, $stg ) {
				if ( 'session_tokens' === $row['meta_key'] ) {
					return null;
				}
				if ( 0 === strpos( (string) $row['meta_key'], $stg ) ) {
					$row['meta_key'] = $live . substr( $row['meta_key'], strlen( $stg ) );
				}
				return $row;
			};
		}
		return null;
	}

	/**
	 * Carry live-only rows into the rebuilt table: options that must not come from staging,
	 * and everyone's login sessions (so nobody is logged out by the push).
	 *
	 * @param string $live    Live table.
	 * @param string $tmp     Temp table.
	 * @param bool   $refresh Replace rows carried earlier with the current live values (used
	 *                        right before the swap, so Helix settings, push records, cron and
	 *                        sessions written while the push ran are not lost).
	 * @return void
	 */
	private static function keep_live_rows( $live, $tmp, $refresh = false ) {
		global $wpdb;
		if ( ! Database::exists( $live ) ) {
			return;
		}
		$l = Database::name( $live );
		if ( $live === $wpdb->prefix . 'options' ) {
			$where = $wpdb->prepare(
				'option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name IN (%s, %s)',
				$wpdb->esc_like( 'helix_' ) . '%',
				$wpdb->esc_like( '_transient_' ) . '%',
				$wpdb->esc_like( '_site_transient_' ) . '%',
				'blog_public',
				'cron'
			);
			if ( $refresh ) {
				Database::on_own( $tmp, "DELETE FROM {t} WHERE {$where}" );
			}
			Database::on_own( $tmp, "INSERT IGNORE INTO {t} (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM {$l} WHERE {$where}" );
		} elseif ( $live === $wpdb->prefix . 'usermeta' ) {
			if ( $refresh ) {
				Database::on_own( $tmp, "DELETE FROM {t} WHERE meta_key = 'session_tokens'" );
			}
			Database::on_own( $tmp, "INSERT INTO {t} (user_id, meta_key, meta_value) SELECT user_id, meta_key, meta_value FROM {$l} WHERE meta_key = 'session_tokens'" );
		}
	}

	/**
	 * Iterate plan lines until the deadline.
	 *
	 * @param string   $file     Plan file.
	 * @param array    $c        Cursor { offset }.
	 * @param float    $deadline Deadline.
	 * @param callable $fn       function( type, rel, mtime ).
	 * @return array
	 * @throws \RuntimeException When the plan file is missing.
	 */
	private static function each_line( $file, array $c, $deadline, $fn ) {
		$h = @fopen( $file, 'rb' );
		if ( ! $h ) {
			throw new \RuntimeException( __( 'The list of file changes is missing.', 'helix' ) );
		}
		fseek( $h, (int) $c['offset'] );
		while ( microtime( true ) < $deadline ) {
			$line = fgets( $h );
			if ( false === $line ) {
				$c['done'] = true;
				break;
			}
			$p = explode( "\t", rtrim( $line, "\r\n" ) );
			if ( count( $p ) < 2 || ! in_array( $p[0], array( 'A', 'M', 'D' ), true ) || false !== strpos( $p[1], '..' ) || 0 !== strpos( $p[1], 'wp-content/' ) ) {
				continue;
			}
			call_user_func( $fn, $p[0], $p[1], isset( $p[3] ) ? (int) $p[3] : 0 );
			$c['offset'] = ftell( $h );
		}
		fclose( $h );
		return $c;
	}

	/**
	 * Atomic table swap and wrap-up.
	 *
	 * @param array $site Site.
	 * @param array $push Push.
	 * @param array $c    Cursor.
	 * @return array
	 */
	private static function swap( array $site, array $push, array $c ) {
		global $wpdb;
		$id       = (int) $push['id'];
		$pairs    = array();
		$replaced = array();
		$added    = array();
		foreach ( (array) $push['tables'] as $live ) {
			$tmp = Database::swap_prefix( $live, $wpdb->prefix, 'hlxtmp' . $id . '_' );
			if ( Database::exists( $live ) ) {
				$pairs[]    = array( $live, Database::swap_prefix( $live, $wpdb->prefix, 'hlxbak' . $id . '_' ) );
				$replaced[] = $live;
			} else {
				$added[] = $live;
			}
			$pairs[] = array( $tmp, $live );
			// Live-only rows may have changed while the push ran (Helix's own records, cron,
			// sessions): take their current values just before the swap.
			self::keep_live_rows( $live, $tmp, true );
		}
		Database::rename( $pairs );
		wp_cache_flush();
		$cfg = Ops::settings();
		self::prune_backups( max( 1, (int) $cfg['keep_backups'] ), $id );
		$push = Registry::put_push(
			$id,
			array(
				'status'       => 'done',
				'finished_at'  => gmdate( 'Y-m-d H:i:s' ),
				'replaced'     => $replaced,
				'added'        => $added,
				'failed_files' => isset( $c['failed_files'] ) ? $c['failed_files'] : array(),
			)
		);
		Registry::put_site(
			$site['name'],
			array(
				'last_push' => $id,
				'last_push_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		Registry::set_plan( null );
		/* translators: %s: name */
		$title = sprintf( __( 'Staging copy "%s" was pushed to live', 'helix' ), $site['name'] );
		Events::emit(
			'staging.pushed',
			'medium',
			$title,
			array(
				'push' => $id,
				'tables' => count( $pairs ),
				'files' => $push['counts'],
			)
		);
		Notifications::add(
			array(
				'type'     => 'staging.pushed',
				'severity' => 'info',
				'title'    => $title,
				'body'     => __( 'Check the live site now. If something is wrong, use "Undo push" in Helix > Staging.', 'helix' ),
				'link'     => 'admin.php?page=helix&p=/staging',
				'dedupe'   => 'staging.pushed.' . $id . '.' . $push['started_at'],
			)
		);
		do_action( 'helix_staging_after_push', $push, $site );
		return array(
			'cursor'   => null,
			'done'     => true,
			'progress' => 1,
			'total'    => 1,
			'message'  => $title,
			'result'   => array( 'push' => $id ),
		);
	}

	/**
	 * Start an undo of the latest push.
	 *
	 * @param array $push Push.
	 * @return string|\WP_Error Job id.
	 */
	public static function start_undo( array $push ) {
		$latest = null;
		foreach ( Registry::pushes() as $p ) {
			if ( in_array( $p['status'], array( 'done', 'undone', 'failed' ), true ) ) {
				$latest = $p;
				break;
			}
		}
		// A failed push can be undone too: it puts back any live files that were already changed.
		if ( ! $latest || (int) $latest['id'] !== (int) $push['id'] || ! in_array( $push['status'], array( 'done', 'failed' ), true ) ) {
			return new \WP_Error( 'helix_staging_undo', __( 'Only the most recent push can be undone.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( empty( $push['backup'] ) || ! is_dir( $push['backup'] ) ) {
			return new \WP_Error( 'helix_staging_undo_backup', __( 'The backup for this push has been removed, so it cannot be undone.', 'helix' ), array( 'status' => 409 ) );
		}
		return Ops::start( Ops::JOB_UNDO, array( 'push' => (int) $push['id'] ), array( 'push' => (int) $push['id'] ) );
	}

	/**
	 * Undo job: put back files, then swap the kept tables back in.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 * @throws \RuntimeException On failure.
	 */
	public static function undo( $cursor, array $args, $deadline ) {
		global $wpdb;
		$push = Registry::push( (int) $args['push'] );
		if ( ! $push ) {
			throw new \RuntimeException( __( 'The push record is gone.', 'helix' ) );
		}
		$id = (int) $push['id'];
		$c  = is_array( $cursor ) ? $cursor : array( 'offset' => 0 );
		if ( empty( $c['done'] ) ) {
			$backup = $push['backup'];
			$site   = Registry::site( (string) $push['site'] );
			$c      = self::each_line(
				$backup . '/plan.txt',
				$c,
				$deadline,
				function ( $type, $rel ) use ( $backup, $site ) {
					$live = Ops::live_root() . '/' . $rel;
					if ( 'A' === $type ) {
						if ( ! file_exists( $live ) ) {
							return;
						}
						// Remove only the file the push put there: when the copy still exists,
						// a live file that differs from the staging one was made on live and stays.
						$stg = $site ? $site['dir'] . '/' . $rel : '';
						if ( '' !== $stg && is_file( $stg ) && Files::differs( $stg, $live, (int) @filesize( $stg ), (int) @filemtime( $stg ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							return;
						}
						@unlink( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						return;
					}
					if ( file_exists( $backup . '/files/' . $rel ) ) {
						Files::copy_one( $backup . '/files/' . $rel, $live );
					}
				}
			);
			if ( empty( $c['done'] ) ) {
				return array(
					'cursor'   => $c,
					'done'     => false,
					'progress' => 0,
					'total'    => 2,
					'message'  => __( 'Restoring live files', 'helix' ),
				);
			}
		}
		$pairs = array();
		$old   = 'hlxold' . $id . '_';
		foreach ( (array) $push['replaced'] as $live ) {
			$bak = Database::swap_prefix( $live, $wpdb->prefix, 'hlxbak' . $id . '_' );
			if ( Database::exists( $bak ) ) {
				// The kept table holds live-only rows as they were at push time. Bring in their
				// current values (Helix records and settings, cron, transients, login sessions) so
				// the undo does not roll those back or log people out.
				self::keep_live_rows( $live, $bak, true );
				$pairs[] = array( $live, Database::swap_prefix( $live, $wpdb->prefix, $old ) );
				$pairs[] = array( $bak, $live );
			}
		}
		foreach ( (array) $push['added'] as $live ) {
			if ( Database::exists( $live ) ) {
				$pairs[] = array( $live, Database::swap_prefix( $live, $wpdb->prefix, $old ) );
			}
		}
		Database::drop_prefix( $old );
		Database::rename( $pairs );
		Database::drop_prefix( $old );
		wp_cache_flush();
		Registry::put_push(
			$id,
			array(
				'status'    => 'undone',
				'undone_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		/* translators: %d: push number */
		$title = sprintf( __( 'Push #%d was undone', 'helix' ), $id );
		Events::emit( 'staging.push_undone', 'medium', $title, array( 'push' => $id ) );
		return array(
			'cursor'   => null,
			'done'     => true,
			'progress' => 2,
			'total'    => 2,
			'message'  => $title,
		);
	}

	/**
	 * Keep only the newest $keep push backups (the current push included).
	 *
	 * @param int $keep    Keep.
	 * @param int $current Current push id.
	 * @return void
	 */
	private static function prune_backups( $keep, $current ) {
		$n = 1;
		foreach ( Registry::pushes() as $p ) {
			if ( (int) $p['id'] === (int) $current || empty( $p['backup'] ) || ! empty( $p['backup_removed'] ) ) {
				continue;
			}
			if ( $n >= $keep ) {
				self::drop_backup( $p );
			} else {
				++$n;
			}
		}
	}

	/**
	 * Remove a push backup (tables now, folder in steps).
	 *
	 * @param array $push Push.
	 * @param float $deadline Deadline for the folder.
	 * @return bool Fully removed.
	 */
	public static function drop_backup( array $push, $deadline = 0.0 ) {
		Database::drop_prefix( 'hlxbak' . (int) $push['id'] . '_' );
		$done = true;
		if ( ! empty( $push['backup'] ) && self::inside_data( $push['backup'] ) && is_dir( $push['backup'] ) ) {
			$r    = Files::delete_tree( $push['backup'], array(), $deadline ? $deadline : microtime( true ) + 5 );
			$done = ! empty( $r['done'] );
		}
		Registry::put_push( (int) $push['id'], array( 'backup_removed' => $done ) );
		return $done;
	}

	/**
	 * Whether a path is inside the Helix staging data folder.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function inside_data( $path ) {
		$base = Registry::data_dir();
		if ( is_wp_error( $base ) ) {
			return false;
		}
		$real = realpath( $path );
		$rb   = realpath( $base );
		return $real && $rb && 0 === strpos( wp_normalize_path( $real ) . '/', wp_normalize_path( $rb ) . '/' ) && wp_normalize_path( $real ) !== wp_normalize_path( $rb );
	}
}
