<?php
/**
 * Finds error log sources and reads them in chunks from the end.
 *
 * @package Helix
 */

namespace Helix\Errors;

use Helix\Core\Settings;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;
use Helix\Issues\Fingerprint;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only log reader. Work state lives in the scan context so reading is resumable
 * across scan steps and shared by every module of the same scan.
 */
final class LogReader {

	/**
	 * Bytes per chunk.
	 *
	 * @var int
	 */
	const CHUNK = 524288;

	/**
	 * Max distinct groups kept.
	 *
	 * @var int
	 */
	const MAX_GROUPS = 250;

	/**
	 * Max carried bytes between chunks (one incomplete entry).
	 *
	 * @var int
	 */
	const MAX_CARRY = 262144;

	/**
	 * Scan-context state key.
	 *
	 * @var string
	 */
	const STATE_KEY = 'errors_log_work';

	/**
	 * Work format version.
	 *
	 * @var int
	 */
	const VERSION = 1;

	/**
	 * Raw (unredacted) group fields kept in memory during one process() call.
	 *
	 * @var array
	 */
	private static $raw = array();

	/**
	 * Memo of component attribution by key.
	 *
	 * @var array
	 */
	private static $component_memo = array();

	/**
	 * Candidate and found log sources.
	 *
	 * Each item: path (absolute, internal only — never stored or shown), label (relative / redacted
	 * display path), origin, exists, readable, size, modified (UTC) and key (sha1 of the path).
	 *
	 * @return array[]
	 */
	public static function sources() {
		$candidates = array();

		$debug_log = defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : false;
		$debug     = defined( 'WP_DEBUG' ) && WP_DEBUG;
		if ( is_string( $debug_log ) && '' !== $debug_log && ! in_array( strtolower( $debug_log ), array( '1', 'true', '0', 'false' ), true ) ) {
			$candidates[] = array(
				'path'   => $debug_log,
				'origin' => 'wp_debug_log_path',
				'active' => $debug,
			);
		} elseif ( true === $debug_log || 1 === $debug_log || '1' === $debug_log || 'true' === $debug_log ) {
			$candidates[] = array(
				'path'   => WP_CONTENT_DIR . '/debug.log',
				'origin' => 'wp_debug_log',
				'active' => $debug,
			);
		}

		$ini = (string) ini_get( 'error_log' );
		if ( '' !== $ini && 'syslog' !== strtolower( $ini ) && 0 !== strpos( $ini, 'php://' ) && self::is_absolute( $ini ) ) {
			$candidates[] = array(
				'path'   => $ini,
				'origin' => 'ini_error_log',
				'active' => (bool) ini_get( 'log_errors' ),
			);
		}

		$common = array(
			WP_CONTENT_DIR . '/debug.log',
			ABSPATH . 'error_log',
			ABSPATH . 'php_errorlog',
			ABSPATH . 'php_error.log',
			ABSPATH . 'wp-admin/error_log',
			WP_CONTENT_DIR . '/error_log',
			WP_CONTENT_DIR . '/php_errorlog',
		);
		foreach ( $common as $path ) {
			$candidates[] = array(
				'path'   => $path,
				'origin' => 'common',
				'active' => false,
			);
		}

		/**
		 * Filter the list of error log candidates.
		 *
		 * Each item is an absolute path string or an array { path, origin, active }.
		 *
		 * @param array $candidates Candidates.
		 */
		$candidates = apply_filters( 'helix_log_sources', $candidates );

		$out  = array();
		$seen = array();
		foreach ( (array) $candidates as $candidate ) {
			if ( is_string( $candidate ) ) {
				$candidate = array(
					'path'   => $candidate,
					'origin' => 'filter',
					'active' => true,
				);
			}
			if ( ! is_array( $candidate ) || empty( $candidate['path'] ) || ! is_string( $candidate['path'] ) ) {
				continue;
			}
			$path = $candidate['path'];
			if ( ! self::is_absolute( $path ) || false !== strpos( $path, "\0" ) || preg_match( '#(^|[\\\\/])\.\.([\\\\/]|$)#', $path ) ) {
				continue;
			}
			$exists = self::safe_is_file( $path );
			$real   = $exists ? realpath( $path ) : false;
			$id     = Environment::normalize( false !== $real ? $real : $path );
			$id     = '\\' === DIRECTORY_SEPARATOR ? strtolower( $id ) : $id;
			if ( isset( $seen[ $id ] ) ) {
				// Keep the most specific origin (first wins), but remember it is also configured.
				if ( ! empty( $candidate['active'] ) ) {
					$out[ $seen[ $id ] ]['active'] = true;
				}
				continue;
			}
			// Common locations only count when a file is there.
			if ( 'common' === $candidate['origin'] && ! $exists ) {
				continue;
			}
			$readable    = $exists && is_readable( $path );
			$size        = $exists ? (int) @filesize( $path ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$mtime       = $exists ? (int) @filemtime( $path ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$seen[ $id ] = count( $out );
			$out[]       = array(
				'path'     => $path,
				'key'      => sha1( $id ),
				'label'    => self::label( $path ),
				'origin'   => sanitize_key( (string) $candidate['origin'] ),
				'active'   => ! empty( $candidate['active'] ),
				'exists'   => $exists,
				'readable' => $readable,
				'size'     => $size,
				'modified' => $mtime > 0 ? gmdate( 'Y-m-d H:i:s', $mtime ) : null,
			);
		}
		return $out;
	}

	/**
	 * Readable, non-empty sources.
	 *
	 * @return array[]
	 */
	public static function readable_sources() {
		$out = array();
		foreach ( self::sources() as $source ) {
			if ( $source['readable'] ) {
				$out[] = $source;
			}
		}
		return $out;
	}

	/**
	 * Display label for a path (relative to the WordPress root, else "[outside-root]/name").
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function label( $path ) {
		return Environment::relative_path( $path );
	}

	/**
	 * Grouped log errors for this scan (shared by all modules; resumable).
	 *
	 * Each group: type, message, file (relative), line, count, first_seen, last_seen,
	 * component {type, slug}, sample — plus fingerprint, level, lines, contexts, via,
	 * trace_components, related {file, line, component}, query, caller, sources.
	 *
	 * @param ScanContext $ctx    Scan context.
	 * @param float       $budget Max seconds to spend reading in this call.
	 * @return array[]
	 */
	public static function groups( ScanContext $ctx, $budget = 2.0 ) {
		$result = self::result( $ctx, $budget );
		return $result['groups'];
	}

	/**
	 * Full reading result for this scan.
	 *
	 * @param ScanContext $ctx    Scan context.
	 * @param float       $budget Max seconds to spend reading in this call.
	 * @return array { complete, groups, stats, sources, limitations }
	 */
	public static function result( ScanContext $ctx, $budget = 2.0 ) {
		$work = $ctx->state( self::STATE_KEY );
		if ( ! is_array( $work ) || ! isset( $work['v'] ) || self::VERSION !== (int) $work['v'] ) {
			$work = self::start();
		}
		if ( empty( $work['complete'] ) ) {
			$until = microtime( true ) + max( 0.2, (float) $budget );
			$left  = $ctx->deadline() - 0.25;
			if ( $left > microtime( true ) + 0.2 ) {
				$until = min( $until, $left );
			}
			$work = self::process( $work, $until );
			$ctx->set_state( self::STATE_KEY, $work );
		}
		return self::view( $work );
	}

	/**
	 * Read everything in one go (outside scans, e.g. tests). Time-boxed.
	 *
	 * @param float $budget Seconds.
	 * @return array Same shape as result().
	 */
	public static function read_all( $budget = 5.0 ) {
		$work = self::process( self::start(), microtime( true ) + (float) $budget );
		return self::view( $work );
	}

	/**
	 * New work state.
	 *
	 * @return array
	 */
	public static function start() {
		$limit   = max( 1, (int) Settings::get( 'log_max_mb' ) ) * 1048576;
		$sources = array();
		foreach ( self::readable_sources() as $source ) {
			if ( $source['size'] <= 0 ) {
				continue;
			}
			$sources[] = array(
				'key'    => $source['key'],
				'label'  => $source['label'],
				'origin' => $source['origin'],
				'size'   => $source['size'],
				'pos'    => $source['size'],
				'read'   => 0,
				'limit'  => $limit,
				'done'   => false,
				'note'   => '',
			);
		}
		return array(
			'v'        => self::VERSION,
			'complete' => empty( $sources ),
			'idx'      => 0,
			'carry'    => '',
			'sources'  => $sources,
			'groups'   => array(),
			'index'    => array(),
			'stats'    => array(
				'entries'   => 0,
				'other'     => 0,
				'bytes'     => 0,
				'chunks'    => 0,
				'overflow'  => 0,
				'from'      => null,
				'to'        => null,
				'truncated' => 0,
			),
		);
	}

	/**
	 * Process chunks until done or the time limit.
	 *
	 * @param array $work  Work state.
	 * @param float $until microtime limit.
	 * @return array Work state.
	 */
	public static function process( array $work, $until ) {
		if ( ! empty( $work['complete'] ) ) {
			return $work;
		}
		$paths = array();
		foreach ( self::sources() as $source ) {
			$paths[ $source['key'] ] = $source['path'];
		}
		self::$raw = array();
		$first     = true;

		while ( $first || microtime( true ) < $until ) {
			$first = false;
			$idx   = (int) $work['idx'];
			if ( ! isset( $work['sources'][ $idx ] ) ) {
				$work['complete'] = true;
				break;
			}
			$src = $work['sources'][ $idx ];
			if ( ! isset( $paths[ $src['key'] ] ) ) {
				$src['done'] = true;
				$src['note'] = 'gone';
				self::next_source( $work, $src );
				continue;
			}
			$path = $paths[ $src['key'] ];
			clearstatcache( true, $path );
			$now_size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $now_size < (int) $src['size'] ) {
				// Rotated or truncated while reading: stop this source with what we have.
				$src['done'] = true;
				$src['note'] = 'truncated';
				self::next_source( $work, $src );
				continue;
			}
			$pos   = (int) $src['pos'];
			$floor = max( 0, (int) $src['size'] - (int) $src['limit'] );
			if ( $pos <= $floor ) {
				// Window exhausted. The carry is complete only at the file start.
				if ( 0 === $floor && '' !== $work['carry'] ) {
					self::ingest( $work, $work['carry'], $src['label'] );
				} elseif ( $floor > 0 ) {
					$src['note'] = 'limit';
				}
				$work['carry'] = '';
				$src['done']   = true;
				self::next_source( $work, $src );
				continue;
			}
			$start = max( $floor, $pos - self::CHUNK );
			$chunk = self::read_range( $path, $start, $pos - $start );
			if ( null === $chunk ) {
				$src['done']   = true;
				$src['note']   = 'unreadable';
				$work['carry'] = '';
				self::next_source( $work, $src );
				continue;
			}
			++$work['stats']['chunks'];
			$work['stats']['bytes'] += strlen( $chunk );
			$src['read']            += strlen( $chunk );
			$text                    = $chunk . $work['carry'];
			$work['carry']           = '';
			if ( $start > 0 ) {
				$offset = LogParser::first_entry_offset( $text );
				if ( false === $offset ) {
					$offset = strlen( $text );
				}
				$carry = substr( $text, 0, $offset );
				$text  = (string) substr( $text, $offset );
				if ( strlen( $carry ) > self::MAX_CARRY ) {
					$carry = '';
					++$work['stats']['truncated'];
				}
				$work['carry'] = $carry;
			}
			if ( '' !== $text ) {
				self::ingest( $work, $text, $src['label'] );
			}
			$src['pos']              = $start;
			$work['sources'][ $idx ] = $src;
		}
		self::seal( $work );
		return $work;
	}

	/**
	 * Move to the next source.
	 *
	 * @param array $work Work (by ref).
	 * @param array $src  Finished source.
	 * @return void
	 */
	private static function next_source( array &$work, array $src ) {
		$work['sources'][ (int) $work['idx'] ] = $src;
		++$work['idx'];
		$work['carry'] = '';
		if ( ! isset( $work['sources'][ (int) $work['idx'] ] ) ) {
			$work['complete'] = true;
		}
	}

	/**
	 * Read a byte range.
	 *
	 * @param string $path   Path.
	 * @param int    $start  Offset.
	 * @param int    $length Length.
	 * @return string|null
	 */
	private static function read_range( $path, $start, $length ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$fh = @fopen( $path, 'rb' );
		if ( ! $fh ) {
			return null;
		}
		$data = '';
		if ( 0 === fseek( $fh, (int) $start ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$data = (string) fread( $fh, max( 1, (int) $length ) );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $data;
	}

	/**
	 * Parse text and merge entries into groups.
	 *
	 * @param array  $work  Work (by ref).
	 * @param string $text  Complete entries.
	 * @param string $label Source label.
	 * @return void
	 */
	private static function ingest( array &$work, $text, $label ) {
		foreach ( LogParser::split_entries( $text ) as $raw ) {
			$entry = LogParser::parse_entry( $raw );
			if ( null === $entry ) {
				continue;
			}
			++$work['stats']['entries'];
			if ( null !== $entry['time'] ) {
				if ( null === $work['stats']['from'] || $entry['time'] < $work['stats']['from'] ) {
					$work['stats']['from'] = $entry['time'];
				}
				if ( null === $work['stats']['to'] || $entry['time'] > $work['stats']['to'] ) {
					$work['stats']['to'] = $entry['time'];
				}
			}
			if ( 'other' === $entry['type'] ) {
				++$work['stats']['other'];
				continue;
			}
			self::add( $work, $entry, $label );
		}
	}

	/**
	 * Group key parts for an entry (also used by ErrorCatcher so runtime and log errors match).
	 *
	 * @param array $entry Parsed entry.
	 * @return array [ type, normalised message, relative file ]
	 */
	public static function key_parts( array $entry ) {
		$file = '' !== $entry['file'] ? self::rel( $entry['file'] ) : '';
		$norm = LogParser::normalize_message( $entry['message'], $entry['type'] );
		if ( 'database' === $entry['type'] ) {
			// DB errors have no file: use the attributed caller instead.
			$file = self::db_caller_key( $entry['caller'] );
		}
		return array( $entry['type'], $norm, $file );
	}

	/**
	 * Memoised relative path.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function rel( $path ) {
		static $memo = array();
		$path        = (string) $path;
		if ( ! isset( $memo[ $path ] ) ) {
			if ( count( $memo ) > 2000 ) {
				$memo = array();
			}
			$memo[ $path ] = Environment::relative_path( $path );
		}
		return $memo[ $path ];
	}

	/**
	 * Fingerprint for an entry (shared with ErrorCatcher and ErrorsModule).
	 *
	 * @param array $entry Parsed entry.
	 * @return string
	 */
	public static function fingerprint( array $entry ) {
		$parts = self::key_parts( $entry );
		return Fingerprint::from_parts( self::fingerprint_parts( $parts ) );
	}

	/**
	 * Fingerprint parts from key parts (the message part is redacted so no secret is hashed or
	 * stored). ErrorsModule passes the same parts to Finding::fingerprint_parts().
	 *
	 * @param array $parts [ type, normalised message, file key ].
	 * @return array
	 */
	public static function fingerprint_parts( array $parts ) {
		return array( 'errors', 'log', (string) $parts[0], self::safe_norm( (string) $parts[1] ), (string) $parts[2] );
	}

	/**
	 * Redacted normalised message.
	 *
	 * @param string $norm Normalised message.
	 * @return string
	 */
	public static function safe_norm( $norm ) {
		static $memo = array();
		$norm        = (string) $norm;
		if ( ! isset( $memo[ $norm ] ) ) {
			if ( count( $memo ) > 2000 ) {
				$memo = array();
			}
			$memo[ $norm ] = strtolower( Redactor::redact_string( $norm, array( 'paths' => false ) ) );
		}
		return $memo[ $norm ];
	}

	/**
	 * Stable caller key for a DB "made by" chain: the last non-core function.
	 *
	 * @param string $caller Chain.
	 * @return string
	 */
	private static function db_caller_key( $caller ) {
		$caller = trim( (string) $caller );
		if ( '' === $caller ) {
			return '';
		}
		$items = array_map( 'trim', explode( ',', $caller ) );
		$items = array_reverse( $items );
		foreach ( $items as $item ) {
			$item = preg_replace( '/\(.*$/', '', $item );
			if ( '' === $item || preg_match( '/^(wpdb|\$wpdb|WP_Hook|WP_Query|WP_Meta_Query|WP_Tax_Query|WP_User_Query|WP_Comment_Query|WP_Term_Query|require|require_once|include|include_once|do_action|apply_filters|call_user_func|call_user_func_array|get_option|get_posts|get_post_meta|get_metadata|update_metadata|add_metadata|get_transient|set_transient|update_option|add_option|wp|WP)\b/', $item ) ) {
				continue;
			}
			return strtolower( (string) $item );
		}
		return '';
	}

	/**
	 * Merge one entry into the groups.
	 *
	 * @param array  $work  Work (by ref).
	 * @param array  $entry Entry.
	 * @param string $label Source label.
	 * @return void
	 */
	private static function add( array &$work, array $entry, $label ) {
		$parts  = self::key_parts( $entry );
		$lookup = md5( implode( "\0", $parts ) );
		$time   = $entry['time'];
		if ( isset( $work['index'][ $lookup ] ) ) {
			$fp = $work['index'][ $lookup ];
		} else {
			$fp = Fingerprint::from_parts( self::fingerprint_parts( $parts ) );
			if ( isset( $work['groups'][ $fp ] ) || count( $work['groups'] ) < self::MAX_GROUPS ) {
				$work['index'][ $lookup ] = $fp;
			}
		}

		if ( ! isset( $work['groups'][ $fp ] ) ) {
			if ( count( $work['groups'] ) >= self::MAX_GROUPS ) {
				++$work['stats']['overflow'];
				return;
			}
			$component = self::attribute( $entry );
			$related   = array();
			if ( '' !== $entry['related_file'] ) {
				$related = array(
					'file'      => Environment::relative_path( $entry['related_file'] ),
					'line'      => (int) $entry['related_line'],
					'component' => Environment::component_for_path( $entry['related_file'] ),
				);
			}
			if ( 'core' === $component['component']['type'] || 'other' === $component['component']['type'] ) {
				if ( ! empty( $related ) && in_array( $related['component']['type'], array( 'plugin', 'theme', 'mu-plugin' ), true ) && false !== strpos( $entry['message'], 'output started at' ) ) {
					$component['component'] = $related['component'];
					$component['via']       = 'output';
				} else {
					$by_domain = self::component_for_textdomain( $entry['message'] );
					if ( null !== $by_domain ) {
						$component['component'] = $by_domain;
						$component['via']       = 'textdomain';
					}
				}
			}
			$work['groups'][ $fp ] = array(
				'fingerprint'      => $fp,
				'type'             => $entry['type'],
				'level'            => $entry['level'],
				'message'          => '',
				'norm'             => self::safe_norm( $parts[1] ),
				'key_file'         => $parts[2],
				'file'             => '' !== $entry['file'] ? self::rel( $entry['file'] ) : '',
				'line'             => (int) $entry['line'],
				'lines'            => array(),
				'count'            => 0,
				'first_seen'       => $time,
				'last_seen'        => $time,
				'component'        => $component['component'],
				'via'              => $component['via'],
				'trace_components' => $component['trace'],
				'related'          => $related,
				'contexts'         => array(),
				'sample'           => '',
				'query'            => '',
				'caller'           => '',
				'sources'          => array(),
			);
		}
		$group     = $work['groups'][ $fp ];
		$prev_last = $group['last_seen'];
		++$group['count'];
		if ( null !== $time ) {
			if ( null === $group['first_seen'] || $time < $group['first_seen'] ) {
				$group['first_seen'] = $time;
			}
			if ( null === $group['last_seen'] || $time > $group['last_seen'] ) {
				$group['last_seen'] = $time;
			}
		}
		if ( $entry['line'] > 0 && count( $group['lines'] ) < 10 && ! in_array( (int) $entry['line'], $group['lines'], true ) ) {
			$group['lines'][] = (int) $entry['line'];
		}
		foreach ( LogParser::contexts( $entry ) as $context ) {
			if ( ! in_array( $context, $group['contexts'], true ) ) {
				$group['contexts'][] = $context;
			}
		}
		if ( ! in_array( $label, $group['sources'], true ) && count( $group['sources'] ) < 5 ) {
			$group['sources'][] = $label;
		}
		// Keep the latest occurrence as the sample (redacted when sealed).
		$has_current  = isset( self::$raw[ $fp ] ) || '' !== $group['sample'];
		$current_time = isset( self::$raw[ $fp ] ) ? self::$raw[ $fp ]['time'] : ( '' !== $group['sample'] ? $prev_last : null );
		if ( ! $has_current || ( null !== $time && ( null === $current_time || $time >= $current_time ) ) ) {
			self::$raw[ $fp ] = array(
				'time'  => $time,
				'entry' => $entry,
			);
			$group['line']    = (int) $entry['line'] > 0 ? (int) $entry['line'] : $group['line'];
		}
		$work['groups'][ $fp ] = $group;
	}

	/**
	 * Redact and store the raw fields touched in this call.
	 *
	 * @param array $work Work (by ref).
	 * @return void
	 */
	private static function seal( array &$work ) {
		foreach ( self::$raw as $fp => $raw ) {
			if ( ! isset( $work['groups'][ $fp ] ) ) {
				continue;
			}
			$entry                            = $raw['entry'];
			$lines                            = explode( "\n", $entry['raw'] );
			$lines                            = array_slice( $lines, 0, 14 );
			$work['groups'][ $fp ]['message'] = LogParser::cut( Redactor::redact_string( self::relativize( wp_strip_all_tags( $entry['message'] ), $entry ) ), 500 );
			$work['groups'][ $fp ]['sample']  = LogParser::cut( Redactor::redact_string( self::relativize( implode( "\n", $lines ), $entry ) ), 1800 );
			if ( 'database' === $entry['type'] ) {
				$work['groups'][ $fp ]['query']  = LogParser::cut( Redactor::redact_string( self::query_skeleton( $entry['query'] ) ), 300 );
				$work['groups'][ $fp ]['caller'] = LogParser::cut( Redactor::redact_string( $entry['caller'] ), 600 );
			}
		}
		self::$raw = array();
	}

	/**
	 * Replace the absolute paths an entry names (file, frames, related file) by relative ones
	 * before redaction. Handles paths with spaces, which generic redaction cannot delimit.
	 *
	 * @param string $text  Text.
	 * @param array  $entry Parsed entry.
	 * @return string
	 */
	public static function relativize( $text, array $entry ) {
		$paths = array();
		foreach ( array( $entry['file'], $entry['related_file'] ) as $path ) {
			if ( '' !== (string) $path ) {
				$paths[] = (string) $path;
			}
		}
		foreach ( $entry['frames'] as $frame ) {
			if ( '' !== $frame['file'] ) {
				$paths[] = $frame['file'];
			}
		}
		$paths = array_unique( $paths );
		usort(
			$paths,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		foreach ( $paths as $path ) {
			if ( preg_match( '#^(?:[A-Za-z]:)?[\\\\/]#', $path ) ) {
				$text = str_replace( $path, self::rel( $path ), (string) $text );
			}
		}
		return (string) $text;
	}

	/**
	 * Replace literal values in a SQL query with placeholders (no data values are kept).
	 *
	 * @param string $sql SQL.
	 * @return string
	 */
	public static function query_skeleton( $sql ) {
		$sql = (string) $sql;
		$sql = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/s", "'?'", $sql );
		$sql = (string) preg_replace( '/"(?:[^"\\\\]|\\\\.)*"/s', '"?"', $sql );
		$sql = (string) preg_replace( '/\b\d+(?:\.\d+)?\b/', '?', $sql );
		$sql = (string) preg_replace( '/\s+/', ' ', $sql );
		return trim( $sql );
	}

	/**
	 * Attribute an entry to a plugin / theme / core component.
	 *
	 * @param array $entry Entry.
	 * @return array { component {type, slug}, via, trace [ 'type:slug', … ] }
	 */
	public static function attribute( array $entry ) {
		$trace = array();
		$first = null;
		$files = array();
		foreach ( $entry['frames'] as $frame ) {
			if ( '' !== $frame['file'] ) {
				$files[] = $frame['file'];
			}
		}
		if ( 'database' === $entry['type'] ) {
			$files = array_merge( array_reverse( LogParser::paths_in( $entry['caller'] ) ), $files );
		}
		foreach ( $files as $file ) {
			$component = Environment::component_for_path( $file );
			if ( in_array( $component['type'], array( 'plugin', 'theme', 'mu-plugin', 'dropin' ), true ) && '' !== $component['slug'] ) {
				$id = $component['type'] . ':' . $component['slug'];
				if ( ! in_array( $id, $trace, true ) && count( $trace ) < 5 ) {
					$trace[] = $id;
				}
				if ( null === $first ) {
					$first = $component;
				}
			}
		}

		if ( '' !== $entry['file'] ) {
			$component = Environment::component_for_path( $entry['file'] );
			if ( in_array( $component['type'], array( 'plugin', 'theme', 'mu-plugin', 'dropin' ), true ) ) {
				return array(
					'component' => $component,
					'via'       => 'file',
					'trace'     => $trace,
				);
			}
			if ( null !== $first ) {
				return array(
					'component' => $first,
					'via'       => 'stack',
					'trace'     => $trace,
				);
			}
			return array(
				'component' => $component,
				'via'       => 'file',
				'trace'     => $trace,
			);
		}
		if ( null !== $first ) {
			return array(
				'component' => $first,
				'via'       => 'stack',
				'trace'     => $trace,
			);
		}
		if ( 'database' === $entry['type'] ) {
			$by_caller = self::component_for_caller( $entry['caller'] );
			if ( null !== $by_caller ) {
				return array(
					'component' => $by_caller,
					'via'       => 'caller',
					'trace'     => $trace,
				);
			}
		}
		return array(
			'component' => array(
				'type' => 'other',
				'slug' => '',
			),
			'via'       => 'none',
			'trace'     => $trace,
		);
	}

	/**
	 * Component named by a text domain in a "_load_textdomain_just_in_time" style notice.
	 *
	 * @param string $message Message.
	 * @return array|null
	 */
	private static function component_for_textdomain( $message ) {
		if ( ! preg_match( '/<code>([a-z0-9_\-]{2,100})<\/code> domain/i', (string) $message, $m ) ) {
			return null;
		}
		$domain = sanitize_key( $m[1] );
		if ( '' === $domain ) {
			return null;
		}
		if ( defined( 'WP_PLUGIN_DIR' ) && is_dir( WP_PLUGIN_DIR . '/' . $domain ) ) {
			return array(
				'type' => 'plugin',
				'slug' => $domain,
			);
		}
		if ( function_exists( 'get_theme_root' ) && is_dir( get_theme_root() . '/' . $domain ) ) {
			return array(
				'type' => 'theme',
				'slug' => $domain,
			);
		}
		return null;
	}

	/**
	 * Find the component that defines a function / method in a DB "made by" chain (Reflection).
	 *
	 * @param string $caller Chain.
	 * @return array|null
	 */
	private static function component_for_caller( $caller ) {
		$caller = trim( (string) $caller );
		if ( '' === $caller ) {
			return null;
		}
		if ( array_key_exists( $caller, self::$component_memo ) ) {
			return self::$component_memo[ $caller ];
		}
		$found = null;
		$items = array_reverse( array_map( 'trim', explode( ',', $caller ) ) );
		$tries = 0;
		foreach ( $items as $item ) {
			if ( ++$tries > 12 ) {
				break;
			}
			$item = trim( (string) preg_replace( '/\(.*$/', '', $item ) );
			if ( '' === $item ) {
				continue;
			}
			$file = '';
			try {
				if ( preg_match( '/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)(?:->|::)([A-Za-z_][A-Za-z0-9_]*)$/', $item, $m ) ) {
					if ( class_exists( $m[1], false ) && method_exists( $m[1], $m[2] ) ) {
						$ref  = new \ReflectionMethod( $m[1], $m[2] );
						$file = (string) $ref->getFileName();
					}
				} elseif ( preg_match( '/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]*$/', $item ) && function_exists( $item ) ) {
					$ref  = new \ReflectionFunction( $item );
					$file = (string) $ref->getFileName();
				}
			} catch ( \ReflectionException $e ) {
				$file = '';
			}
			if ( '' === $file ) {
				continue;
			}
			$component = Environment::component_for_path( $file );
			if ( in_array( $component['type'], array( 'plugin', 'theme', 'mu-plugin', 'dropin' ), true ) ) {
				$found = $component;
				break;
			}
		}
		if ( count( self::$component_memo ) > 500 ) {
			self::$component_memo = array();
		}
		self::$component_memo[ $caller ] = $found;
		return $found;
	}

	/**
	 * Public view of the work state.
	 *
	 * @param array $work Work.
	 * @return array
	 */
	public static function view( array $work ) {
		$groups = array_values( isset( $work['groups'] ) ? (array) $work['groups'] : array() );
		usort(
			$groups,
			static function ( $a, $b ) {
				$order = array(
					'fatal'      => 0,
					'parse'      => 0,
					'exception'  => 1,
					'database'   => 2,
					'warning'    => 3,
					'notice'     => 4,
					'deprecated' => 5,
				);
				$ra    = isset( $order[ $a['type'] ] ) ? $order[ $a['type'] ] : 9;
				$rb    = isset( $order[ $b['type'] ] ) ? $order[ $b['type'] ] : 9;
				if ( $ra !== $rb ) {
					return $ra - $rb;
				}
				return strcmp( (string) $b['last_seen'], (string) $a['last_seen'] );
			}
		);
		$limitations = array();
		$sources     = array();
		foreach ( (array) $work['sources'] as $src ) {
			$sources[] = array(
				'label'  => $src['label'],
				'origin' => $src['origin'],
				'size'   => (int) $src['size'],
				'read'   => (int) $src['read'],
				'done'   => ! empty( $src['done'] ),
				'note'   => $src['note'],
			);
			if ( 'limit' === $src['note'] ) {
				/* translators: 1: log file, 2: MB limit, 3: file size */
				$limitations[] = sprintf( __( 'Only the last %2$s of %1$s (%3$s) were read; older entries were not analysed (Settings → maximum log size).', 'helix' ), $src['label'], Environment::format_bytes( (int) $src['limit'] ), Environment::format_bytes( (int) $src['size'] ) );
			} elseif ( 'truncated' === $src['note'] ) {
				/* translators: %s: log file */
				$limitations[] = sprintf( __( '%s was rotated or truncated while it was being read; results for it are partial.', 'helix' ), $src['label'] );
			} elseif ( 'unreadable' === $src['note'] || 'gone' === $src['note'] ) {
				/* translators: %s: log file */
				$limitations[] = sprintf( __( '%s could not be read during the scan.', 'helix' ), $src['label'] );
			}
		}
		if ( ! empty( $work['stats']['overflow'] ) ) {
			/* translators: 1: max groups, 2: skipped entries */
			$limitations[] = sprintf( __( 'More than %1$d different errors were found; %2$d further entries were not grouped.', 'helix' ), self::MAX_GROUPS, (int) $work['stats']['overflow'] );
		}
		if ( empty( $work['complete'] ) ) {
			$limitations[] = __( 'The logs were not read completely in the time available; results are partial.', 'helix' );
		}
		return array(
			'complete'    => ! empty( $work['complete'] ),
			'groups'      => $groups,
			'stats'       => (array) $work['stats'],
			'sources'     => $sources,
			'limitations' => $limitations,
		);
	}

	/**
	 * Whether a path is absolute (POSIX, Windows drive or UNC).
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function is_absolute( $path ) {
		return (bool) preg_match( '#^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', (string) $path );
	}

	/**
	 * Safe is_file() that tolerates open_basedir restrictions.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function safe_is_file( $path ) {
		$basedir = (string) ini_get( 'open_basedir' );
		if ( '' !== $basedir ) {
			$allowed = false;
			$norm    = Environment::normalize( $path );
			foreach ( explode( PATH_SEPARATOR, $basedir ) as $dir ) {
				$dir = rtrim( Environment::normalize( $dir ), '/' );
				if ( '' !== $dir && 0 === stripos( $norm, $dir ) ) {
					$allowed = true;
					break;
				}
			}
			if ( ! $allowed ) {
				return false;
			}
		}
		return @is_file( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
