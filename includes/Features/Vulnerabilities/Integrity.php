<?php
/**
 * File integrity: official core / plugin checksums plus a local baseline of plugin, theme and
 * must-use plugin code, and PHP files found in uploads. Read-only: files are hashed, never changed.
 *
 * @package Helix
 */

namespace Helix\Features\Vulnerabilities;

use Helix\Core\Events;
use Helix\Core\Notifications;
use Helix\Core\Settings;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Resumable job. Cursor: { run, mode, phase core|walk|finalize, core_i, stack: [[root, rel, offset]], counts }.
 */
class Integrity {

	/**
	 * Job type.
	 */
	const JOB = 'vulns_integrity';

	/**
	 * Result option.
	 */
	const OPTION = 'helix_vulns_integrity';

	/**
	 * Largest file hashed (bytes). Bigger files are compared by size only.
	 */
	const MAX_HASH_BYTES = 5242880;

	/**
	 * Entries listed per core category.
	 */
	const CORE_LIST_MAX = 200;

	/**
	 * Code extensions tracked in plugins / themes / mu-plugins.
	 */
	const CODE_EXT = array( 'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'phar', 'inc', 'js', 'mjs', 'htaccess', 'html', 'htm', 'twig', 'svg', 'json' );

	/**
	 * Executable extensions flagged in uploads.
	 */
	const EXEC_EXT = array( 'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'phar', 'pht', 'inc', 'cgi', 'pl', 'py', 'sh', 'asp', 'aspx', 'jsp' );

	/**
	 * Directory names never descended into.
	 */
	const SKIP_DIRS = array( '.git', '.svn', '.hg', 'node_modules', '.cache' );

	/**
	 * Per-request cache of official plugin checksums.
	 *
	 * @var array
	 */
	private static $official = array();

	/**
	 * Roots (key => absolute dir).
	 *
	 * @return array
	 */
	public static function roots() {
		// WPMU_PLUGIN_DIR is always defined in core, so do not synthesize a
		// wp-content-relative fallback that may not match a non-default install.
		$roots = array(
			'plugins'    => WP_PLUGIN_DIR,
			'themes'     => get_theme_root(),
			'mu-plugins' => WPMU_PLUGIN_DIR,
		);
		if ( ! empty( Feature::config()['scan_uploads'] ) ) {
			$up = wp_upload_dir( null, false );
			if ( ! empty( $up['basedir'] ) ) {
				$roots['uploads'] = $up['basedir'];
			}
		}
		$out = array();
		foreach ( $roots as $k => $dir ) {
			$dir = wp_normalize_path( untrailingslashit( (string) $dir ) );
			if ( '' !== $dir && is_dir( $dir ) && is_readable( $dir ) ) {
				$out[ $k ] = $dir;
			}
		}
		return $out;
	}

	/**
	 * Whether a baseline exists.
	 *
	 * @return bool
	 */
	public static function has_baseline() {
		$s = self::summary_option();
		return ! empty( $s['baseline_at'] );
	}

	/**
	 * Stored summary.
	 *
	 * @return array
	 */
	public static function summary_option() {
		$s = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'baseline_at'  => null,
				'checked_at'   => null,
				'files'        => 0,
				'rebaselined'  => 0,
				'limit_hit'    => false,
				'skipped_dirs' => array(),
				'core'         => null,
			)
		);
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     mode baseline|compare.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	public static function run( $cursor, array $args, $deadline ) {
		if ( ! Store::ready() ) {
			return array(
				'done'    => true,
				'message' => __( 'Helix tables are not installed yet.', 'helix' ),
			);
		}
		if ( ! is_array( $cursor ) ) {
			$mode   = isset( $args['mode'] ) && 'baseline' === $args['mode'] ? 'baseline' : 'compare';
			$mode   = self::has_baseline() ? $mode : 'baseline';
			$roots  = self::roots();
			$stack  = array();
			foreach ( array_keys( $roots ) as $k ) {
				$stack[] = array( $k, '', 0 );
			}
			$cursor = array(
				'run'      => time(),
				'mode'     => $mode,
				'phase'    => self::core_enabled() ? 'core' : 'walk',
				'core_i'   => 0,
				'core'     => array(
					'modified' => array(),
					'missing'  => array(),
					'unknown'  => array(),
					'checked'  => 0,
					'error'    => '',
				),
				'stack'    => array_reverse( $stack ),
				'files'    => 0,
				'skipped'  => array(),
				'limit'    => false,
			);
			if ( self::core_enabled() ) {
				// Unknown PHP files inside wp-admin / wp-includes are found by the walker.
				$cursor['stack'][] = array( 'core-includes', '', 0 );
				$cursor['stack'][] = array( 'core-admin', '', 0 );
			}
		}

		if ( 'core' === $cursor['phase'] ) {
			$cursor = self::core_phase( $cursor, $deadline );
		}
		if ( 'walk' === $cursor['phase'] ) {
			$cursor = self::walk_phase( $cursor, $deadline );
		}
		if ( 'finalize' === $cursor['phase'] ) {
			return self::finalize( $cursor );
		}
		return array(
			'cursor'   => $cursor,
			'done'     => false,
			'progress' => (int) $cursor['files'],
			'total'    => 0,
			/* translators: %d: files */
			'message'  => 'core' === $cursor['phase'] ? __( 'Comparing WordPress core with official checksums', 'helix' ) : sprintf( __( 'Hashed %d files', 'helix' ), (int) $cursor['files'] ),
		);
	}

	/**
	 * Core comparison runs only off WordPress.com (core there is host-managed and read-only)
	 * and only when external checks are allowed.
	 *
	 * @return bool
	 */
	public static function core_enabled() {
		return ! Http::is_wpcom() && (bool) Settings::get( 'external_checks' );
	}

	/**
	 * Compare core files with the official list.
	 *
	 * @param array $cursor   Cursor.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	private static function core_phase( array $cursor, $deadline ) {
		$sums = Feed::core_checksums();
		if ( ! $sums['ok'] ) {
			$cursor['core']['error'] = $sums['error'] ? $sums['error'] : 'unavailable';
			// Without the list, unknown-file detection would flag everything: drop the core roots.
			$cursor['stack'] = array_values(
				array_filter(
					$cursor['stack'],
					static function ( $e ) {
						return 0 !== strpos( $e[0], 'core-' );
					}
				)
			);
			$cursor['phase'] = 'walk';
			return $cursor;
		}
		$paths = array_keys( $sums['sums'] );
		sort( $paths );
		$n    = count( $paths );
		$base = wp_normalize_path( untrailingslashit( ABSPATH ) );
		while ( $cursor['core_i'] < $n && microtime( true ) < $deadline ) {
			$rel  = $paths[ $cursor['core_i'] ];
			$abs  = $base . '/' . $rel;
			$want = (array) $sums['sums'][ $rel ];
			++$cursor['core_i'];
			++$cursor['core']['checked'];
			if ( ! file_exists( $abs ) ) {
				if ( 0 === strpos( $rel, 'wp-config-sample.php' ) || 'readme.html' === $rel || 'license.txt' === $rel ) {
					continue; // Commonly removed on purpose.
				}
				self::push( $cursor['core']['missing'], $rel );
				continue;
			}
			$md5 = @md5_file( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $md5 && ! in_array( $md5, $want, true ) ) {
				self::push( $cursor['core']['modified'], $rel );
			}
		}
		if ( $cursor['core_i'] >= $n ) {
			$cursor['phase'] = 'walk';
		}
		return $cursor;
	}

	/**
	 * Append to a capped list.
	 *
	 * @param array  $list List (by reference).
	 * @param string $item Item.
	 * @return void
	 */
	private static function push( array &$list, $item ) {
		if ( count( $list ) < self::CORE_LIST_MAX ) {
			$list[] = $item;
		}
	}

	/**
	 * Absolute directory of a root key.
	 *
	 * @param string $key Root key.
	 * @return string
	 */
	private static function root_dir( $key ) {
		if ( 'core-admin' === $key ) {
			return wp_normalize_path( ABSPATH . 'wp-admin' );
		}
		if ( 'core-includes' === $key ) {
			return wp_normalize_path( ABSPATH . WPINC );
		}
		$roots = self::roots();
		return isset( $roots[ $key ] ) ? $roots[ $key ] : '';
	}

	/**
	 * Walk directories, hashing tracked files.
	 *
	 * @param array $cursor   Cursor.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	private static function walk_phase( array $cursor, $deadline ) {
		$max       = max( 1000, (int) Feature::config()['max_files'] );
		$content   = wp_normalize_path( (string) realpath( WP_CONTENT_DIR ) );
		$abs_root  = wp_normalize_path( (string) realpath( ABSPATH ) );
		$helix_dir = defined( 'HELIX_DIR' ) ? wp_normalize_path( (string) realpath( HELIX_DIR ) ) : '';
		$versions  = array(
			'plugins' => Inventory::plugin_versions(),
			'themes'  => Inventory::theme_versions(),
		);

		while ( $cursor['stack'] && microtime( true ) < $deadline ) {
			$top              = array_pop( $cursor['stack'] );
			list( $root, $rel, $offset ) = $top;
			$base = self::root_dir( $root );
			if ( '' === $base ) {
				continue;
			}
			$dir  = '' === $rel ? $base : $base . '/' . $rel;
			$real = wp_normalize_path( (string) realpath( $dir ) );
			// Never leave wp-content / ABSPATH through links, and skip Helix itself.
			$inside = 0 === strpos( $root, 'core-' ) ? ( '' !== $abs_root && 0 === strpos( $real, $abs_root ) ) : ( '' !== $content && 0 === strpos( $real, $content ) );
			if ( '' === $real || ! $inside || ( '' !== $helix_dir && 0 === strpos( $real . '/', $helix_dir . '/' ) ) ) {
				if ( count( $cursor['skipped'] ) < 50 ) {
					$cursor['skipped'][] = $root . '/' . $rel;
				}
				continue;
			}
			$entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! is_array( $entries ) ) {
				continue;
			}
			$entries = array_values( array_diff( $entries, array( '.', '..' ) ) );
			$count   = count( $entries );
			$i       = (int) $offset;
			$subdirs = array();
			for ( ; $i < $count; $i++ ) {
				if ( microtime( true ) >= $deadline ) {
					break;
				}
				$name  = $entries[ $i ];
				$path  = $dir . '/' . $name;
				$child = '' === $rel ? $name : $rel . '/' . $name;
				if ( is_dir( $path ) ) {
					if ( ! in_array( strtolower( $name ), self::SKIP_DIRS, true ) && ! ( 'uploads' === $root && 0 === strpos( $name, 'helix-' ) && '' === $rel ) ) {
						$subdirs[] = array( $root, $child, 0 );
					}
					continue;
				}
				$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
				if ( '.htaccess' === $name ) {
					$ext = 'htaccess';
				}
				if ( 0 === strpos( $root, 'core-' ) ) {
					self::core_unknown( $cursor, $root, $child, $ext );
					continue;
				}
				if ( 'uploads' === $root ? ! in_array( $ext, self::EXEC_EXT, true ) : ! in_array( $ext, self::CODE_EXT, true ) ) {
					continue;
				}
				if ( $cursor['files'] >= $max ) {
					$cursor['limit'] = true;
					continue;
				}
				self::record( $cursor, $root, $child, $path, $versions );
				++$cursor['files'];
			}
			// Children first (depth-first); re-queue this dir if interrupted.
			if ( $i < $count ) {
				$cursor['stack'][] = array( $root, $rel, $i );
			}
			foreach ( array_reverse( $subdirs ) as $s ) {
				$cursor['stack'][] = $s;
			}
		}
		if ( ! $cursor['stack'] ) {
			$cursor['phase'] = 'finalize';
		}
		return $cursor;
	}

	/**
	 * Note a PHP file in wp-admin / wp-includes that is not in the official list.
	 *
	 * @param array  $cursor Cursor (by reference).
	 * @param string $root   Root.
	 * @param string $child  Relative path.
	 * @param string $ext    Extension.
	 * @return void
	 */
	private static function core_unknown( array &$cursor, $root, $child, $ext ) {
		if ( ! in_array( $ext, self::EXEC_EXT, true ) ) {
			return;
		}
		$sums = Feed::core_checksums();
		$rel  = ( 'core-admin' === $root ? 'wp-admin/' : WPINC . '/' ) . $child;
		if ( $sums['ok'] && ! isset( $sums['sums'][ $rel ] ) ) {
			self::push( $cursor['core']['unknown'], $rel );
		}
	}

	/**
	 * Hash and upsert one file.
	 *
	 * @param array  $cursor   Cursor.
	 * @param string $root     Root key.
	 * @param string $child    Path relative to the root.
	 * @param string $path     Absolute path.
	 * @param array  $versions Component versions.
	 * @return void
	 */
	private static function record( array $cursor, $root, $child, $path, array $versions ) {
		global $wpdb;
		$table     = Store::table( 'files' );
		$size      = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$mtime     = (int) @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$md5       = $size <= self::MAX_HASH_BYTES ? (string) @md5_file( $path ) : 'size:' . $size; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$segments  = explode( '/', $child );
		$component = count( $segments ) > 1 ? $segments[0] : ( 'plugins' === $root ? $segments[0] : '' );
		$comp_ver  = '';
		if ( isset( $versions[ $root ] ) ) {
			$comp_ver = isset( $versions[ $root ][ $component ] ) ? (string) $versions[ $root ][ $component ] : '';
		}
		$full       = $root . '/' . $child;
		$phash      = md5( $full );
		$suspicious = 0;
		if ( 'uploads' === $root ) {
			$suspicious = self::is_placeholder( $path, $size ) ? 2 : 1;
		}
		$official = -1;
		if ( 'plugins' === $root && count( $segments ) > 1 && '' !== $comp_ver ) {
			$sums = self::official_sums( $component, $comp_ver );
			if ( is_array( $sums ) ) {
				$inner = implode( '/', array_slice( $segments, 1 ) );
				if ( ! isset( $sums[ $inner ] ) ) {
					$official = 2;
				} else {
					$official = in_array( $md5, (array) $sums[ $inner ], true ) ? 1 : 0;
				}
			}
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, base_md5, comp_version, state FROM {$table} WHERE phash = %s", $phash ), ARRAY_A );
		if ( 'baseline' === $cursor['mode'] || ! $row ) {
			$fields = array(
				'phash'        => $phash,
				'path'         => substr( $full, 0, 1024 ),
				'area'         => $root,
				'component'    => substr( $component, 0, 190 ),
				'comp_version' => substr( $comp_ver, 0, 50 ),
				'base_md5'     => 'baseline' === $cursor['mode'] ? $md5 : '',
				'base_size'    => 'baseline' === $cursor['mode'] ? $size : 0,
				'cur_md5'      => $md5,
				'cur_size'     => $size,
				'cur_mtime'    => $mtime,
				'state'        => 'baseline' === $cursor['mode'] ? 'ok' : 'added',
				'official'     => $official,
				'suspicious'   => $suspicious,
				'seen_run'     => (int) $cursor['run'],
				'baseline_at'  => $now,
				'changed_at'   => 'baseline' === $cursor['mode'] ? null : $now,
			);
			if ( $row ) {
				$wpdb->update( $table, $fields, array( 'id' => (int) $row['id'] ) );
			} else {
				$wpdb->insert( $table, $fields );
			}
		} else {
			$state = $row['state'];
			if ( '' === $row['base_md5'] ) {
				$state = 'added';
			} elseif ( $row['base_md5'] !== $md5 ) {
				$state = 'modified';
			} else {
				$state = 'ok';
			}
			$fields = array(
				'cur_md5'    => $md5,
				'cur_size'   => $size,
				'cur_mtime'  => $mtime,
				'state'      => $state,
				'official'   => $official,
				'suspicious' => $suspicious,
				'seen_run'   => (int) $cursor['run'],
			);
			// An update of the component explains its changes: re-baseline instead of alerting.
			if ( 'ok' !== $state && '' !== $comp_ver && $comp_ver !== $row['comp_version'] && 1 !== $suspicious ) {
				$fields['base_md5']     = $md5;
				$fields['base_size']    = $size;
				$fields['comp_version'] = $comp_ver;
				$fields['state']        = 'ok';
				$fields['baseline_at']  = $now;
				$fields['changed_at']   = $now;
				$fields['state']        = 'ok';
				self::bump_rebaselined();
			} elseif ( $state !== $row['state'] ) {
				$fields['changed_at'] = $now;
			}
			$wpdb->update( $table, $fields, array( 'id' => (int) $row['id'] ) );
		}
		// phpcs:enable
	}

	/**
	 * Count files re-baselined because their component was updated (this run).
	 *
	 * @return void
	 */
	private static function bump_rebaselined() {
		$n = (int) get_transient( 'helix_vulns_rebaselined' );
		set_transient( 'helix_vulns_rebaselined', $n + 1, DAY_IN_SECONDS );
	}

	/**
	 * Official checksums for a plugin version (per request cache; external checks only).
	 *
	 * @param string $slug    Plugin dir.
	 * @param string $version Version.
	 * @return array|null
	 */
	private static function official_sums( $slug, $version ) {
		if ( ! Settings::get( 'external_checks' ) ) {
			return null;
		}
		$key = $slug . '|' . $version;
		if ( ! array_key_exists( $key, self::$official ) ) {
			self::$official = array( $key => Feed::plugin_checksums( strtolower( $slug ), $version ) ); // Keep one in memory.
		}
		return self::$official[ $key ];
	}

	/**
	 * Whether an uploads PHP file is a tiny "silence is golden" placeholder.
	 *
	 * @param string $path Path.
	 * @param int    $size Size.
	 * @return bool
	 */
	private static function is_placeholder( $path, $size ) {
		if ( $size > 300 ) {
			return false;
		}
		$body = (string) @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$code = trim( preg_replace( '#/\*.*?\*/|//[^\n]*|\#[^\n]*#s', '', str_replace( array( '<?php', '?>' ), '', $body ) ) );
		return '' === $code || 'exit;' === $code || 'die;' === $code || 'exit();' === $code || 'die();' === $code;
	}

	/**
	 * Finish: mark files not seen as removed, store the summary.
	 *
	 * @param array $cursor Cursor.
	 * @return array
	 */
	private static function finalize( array $cursor ) {
		global $wpdb;
		$table = Store::table( 'files' );
		$run   = (int) $cursor['run'];
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( 'baseline' === $cursor['mode'] ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE seen_run <> %d", $run ) );
		} elseif ( ! $cursor['limit'] ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = 'removed', changed_at = %s WHERE seen_run <> %d AND state <> 'removed' AND base_md5 <> ''", $now, $run ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE seen_run <> %d AND base_md5 = ''", $run ) );
		}
		// phpcs:enable
		$summary                 = self::summary_option();
		$summary['checked_at']   = gmdate( 'c' );
		$summary['files']        = (int) $cursor['files'];
		$summary['limit_hit']    = (bool) $cursor['limit'];
		$summary['skipped_dirs'] = $cursor['skipped'];
		$summary['rebaselined']  = (int) get_transient( 'helix_vulns_rebaselined' );
		delete_transient( 'helix_vulns_rebaselined' );
		if ( 'baseline' === $cursor['mode'] ) {
			$summary['baseline_at'] = gmdate( 'c' );
		}
		$core = $cursor['core'];
		if ( Http::is_wpcom() ) {
			$core = array( 'skipped' => 'wpcom' );
		} elseif ( ! Settings::get( 'external_checks' ) ) {
			$core = array( 'skipped' => 'external_disabled' );
		} else {
			$core['checked_at'] = gmdate( 'c' );
			$core['version']    = (string) get_bloginfo( 'version' );
		}
		$summary['core'] = $core;
		update_option( self::OPTION, $summary, false );
		Feature::maybe_schedule();

		$counts = self::counts();
		$alert  = $counts['modified'] + $counts['added'] + $counts['suspicious'] + $counts['official_mismatch'];
		if ( 'compare' === $cursor['mode'] && $alert > 0 ) {
			Notifications::add(
				array(
					'type'     => 'vulnerabilities.integrity',
					'severity' => $counts['suspicious'] || $counts['official_mismatch'] ? 'high' : 'medium',
					/* translators: %d: files */
					'title'    => sprintf( _n( 'File integrity: %d file needs a look', 'File integrity: %d files need a look', $alert, 'helix' ), $alert ),
					'link'     => admin_url( 'admin.php?page=helix&p=/integrity' ),
					'dedupe'   => 'vulns-integrity-' . $alert . '-' . gmdate( 'Ymd' ),
				)
			);
		}
		Events::emit(
			'vulnerabilities.integrity',
			$alert ? 'medium' : 'info',
			'baseline' === $cursor['mode'] ? __( 'File integrity baseline created', 'helix' ) : __( 'File integrity check finished', 'helix' ),
			array(
				'files'   => (int) $cursor['files'],
				'changed' => $alert,
			)
		);
		return array(
			'done'     => true,
			'progress' => (int) $cursor['files'],
			'total'    => (int) $cursor['files'],
			/* translators: %d: files */
			'message'  => sprintf( __( 'Checked %d files', 'helix' ), (int) $cursor['files'] ),
			'result'   => array(
				'mode'   => $cursor['mode'],
				'files'  => (int) $cursor['files'],
				'counts' => $counts,
			),
		);
	}

	/**
	 * Counts by state.
	 *
	 * @return array
	 */
	public static function counts() {
		$out = array(
			'total'             => 0,
			'ok'                => 0,
			'added'             => 0,
			'modified'          => 0,
			'removed'           => 0,
			'suspicious'        => 0,
			'placeholders'      => 0,
			'official_mismatch' => 0,
			'official_extra'    => 0,
			'official_match'    => 0,
		);
		if ( ! Store::ready() ) {
			return $out;
		}
		global $wpdb;
		$table = Store::table( 'files' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $wpdb->get_results( "SELECT state, COUNT(*) AS n FROM {$table} GROUP BY state", ARRAY_A ) as $r ) {
			if ( isset( $out[ $r['state'] ] ) ) {
				$out[ $r['state'] ] = (int) $r['n'];
			}
			$out['total'] += (int) $r['n'];
		}
		$out['suspicious']        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE suspicious = 1 AND state <> 'removed'" );
		$out['placeholders']      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE suspicious = 2 AND state <> 'removed'" );
		$out['official_mismatch'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE official = 0 AND state <> 'removed'" );
		$out['official_extra']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE official = 2 AND state <> 'removed' AND path NOT LIKE '%.json'" );
		$out['official_match']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE official = 1" );
		// phpcs:enable
		return $out;
	}

	/**
	 * Query files.
	 *
	 * @param array $args view changed|added|modified|removed|suspicious|official|all, area, q, page, per_page.
	 * @return array
	 */
	public static function query( array $args ) {
		global $wpdb;
		$table  = Store::table( 'files' );
		$where  = array( '1=1' );
		$params = array();
		$view   = isset( $args['view'] ) ? (string) $args['view'] : 'changed';
		switch ( $view ) {
			case 'added':
			case 'modified':
			case 'removed':
				$where[]  = 'state = %s';
				$params[] = $view;
				break;
			case 'suspicious':
				$where[] = "suspicious > 0 AND state <> 'removed'";
				break;
			case 'official':
				$where[] = "official = 0 AND state <> 'removed'";
				break;
			case 'all':
				break;
			default:
				$where[] = "( state <> 'ok' OR suspicious = 1 OR official = 0 )";
		}
		if ( ! empty( $args['area'] ) && in_array( $args['area'], array( 'plugins', 'themes', 'mu-plugins', 'uploads' ), true ) ) {
			$where[]  = 'area = %s';
			$params[] = (string) $args['area'];
		}
		if ( ! empty( $args['q'] ) ) {
			$where[]  = 'path LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $args['q'] ) . '%';
		}
		$page     = max( 1, (int) ( isset( $args['page'] ) ? $args['page'] : 1 ) );
		$per_page = min( 100, max( 1, (int) ( isset( $args['per_page'] ) ? $args['per_page'] : 50 ) ) );
		$sql_w    = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_w}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$sql_w} ORDER BY suspicious = 1 DESC, official = 0 DESC, FIELD(state,'modified','added','removed','ok'), path ASC LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = array(
				'id'           => (int) $r['id'],
				'path'         => (string) $r['path'],
				'area'         => (string) $r['area'],
				'component'    => (string) $r['component'],
				'comp_version' => (string) $r['comp_version'],
				'state'        => (string) $r['state'],
				'official'     => (int) $r['official'],
				'suspicious'   => (int) $r['suspicious'],
				'size'         => (int) $r['cur_size'],
				'base_size'    => (int) $r['base_size'],
				'md5'          => (string) $r['cur_md5'],
				'base_md5'     => (string) $r['base_md5'],
				'modified_at'  => $r['cur_mtime'] ? gmdate( 'c', (int) $r['cur_mtime'] ) : null,
				'changed_at'   => $r['changed_at'] ? mysql2date( 'c', $r['changed_at'] . '+00:00', false ) : null,
				'baseline_at'  => mysql2date( 'c', $r['baseline_at'] . '+00:00', false ),
			);
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Accept changes: the current state becomes the baseline (no file is touched).
	 *
	 * @param int[]|null $ids Ids, or null for every changed row.
	 * @return int Rows accepted.
	 */
	public static function accept( $ids ) {
		global $wpdb;
		$table = Store::table( 'files' );
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( null === $ids ) {
			$removed = (int) $wpdb->query( "DELETE FROM {$table} WHERE state = 'removed'" );
			$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET base_md5 = cur_md5, base_size = cur_size, state = 'ok', baseline_at = %s, changed_at = NULL WHERE state IN ('added','modified')", $now ) );
			return $removed + $changed;
		}
		$ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		$in      = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$removed = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE state = 'removed' AND id IN ({$in})", $ids ) );
		$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET base_md5 = cur_md5, base_size = cur_size, state = 'ok', baseline_at = %s, changed_at = NULL WHERE state IN ('added','modified') AND id IN ({$in})", array_merge( array( $now ), $ids ) ) );
		// phpcs:enable
		return $removed + $changed;
	}

	/**
	 * Summary for the REST API / dashboard.
	 *
	 * @return array
	 */
	public static function summary() {
		$s = self::summary_option();
		return array(
			'baseline_at'  => $s['baseline_at'],
			'checked_at'   => $s['checked_at'],
			'files'        => (int) $s['files'],
			'rebaselined'  => (int) $s['rebaselined'],
			'limit_hit'    => (bool) $s['limit_hit'],
			'max_files'    => (int) Feature::config()['max_files'],
			'skipped_dirs' => array_values( (array) $s['skipped_dirs'] ),
			'core'         => $s['core'],
			'counts'       => self::counts(),
			'roots'        => array_keys( self::roots() ),
			'wpcom'        => Http::is_wpcom(),
			'external'     => (bool) Settings::get( 'external_checks' ),
		);
	}
}
