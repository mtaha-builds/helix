<?php
/**
 * Parser for PHP / WordPress error log text.
 *
 * Pure string handling (no file access, no database). Understands:
 * - "[23-Dec-2026 10:00:00 UTC] PHP Fatal error:  Uncaught Error: ... in /path/file.php:12"
 * - "... in /path/file.php on line 12"
 * - PHP Warning / Notice / Deprecated / Parse error / Strict Standards / Recoverable fatal error
 * - stack-trace continuation lines ("Stack trace:", "#0 ...", "  thrown in ... on line N")
 * - "WordPress database error ... for query ... made by ..." lines
 * - Apache error_log lines carrying PHP messages ("[Wed Dec 23 10:00:00.123 2026] [php:error] ...")
 *
 * @package Helix
 */

namespace Helix\Errors;

defined( 'ABSPATH' ) || exit;

/**
 * Splits log text into entries, parses them and normalises messages for grouping.
 */
final class LogParser {

	/**
	 * Entry types.
	 *
	 * @var string[]
	 */
	const TYPES = array( 'fatal', 'parse', 'exception', 'warning', 'notice', 'deprecated', 'database', 'other' );

	/**
	 * Max length of a stored message.
	 *
	 * @var int
	 */
	const MAX_MESSAGE = 600;

	/**
	 * Max stack frames kept per entry.
	 *
	 * @var int
	 */
	const MAX_FRAMES = 25;

	/**
	 * Regex: start of an entry (timestamped or bare PHP message).
	 *
	 * @var string
	 */
	const START_REGEX = '/^(?:\[(?:\d{1,2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}|(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) [A-Za-z]{3} +\d{1,2} \d{2}:\d{2}:\d{2}|\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})|\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}\S* |PHP (?:Fatal|Parse|Warning|Notice|Deprecated|Strict|Recoverable|Catchable|Core|Compile|User)|WordPress database error )/';

	/**
	 * Memo for normalised messages.
	 *
	 * @var array
	 */
	private static $norm_memo = array();

	/**
	 * Memo for timestamp conversions.
	 *
	 * @var array
	 */
	private static $time_memo = array();

	/**
	 * Whether a line starts a new log entry.
	 *
	 * @param string $line Line.
	 * @return bool
	 */
	public static function is_entry_start( $line ) {
		return 1 === preg_match( self::START_REGEX, (string) $line );
	}

	/**
	 * Byte offset of the first line in $text that starts an entry (false if none).
	 * Only line starts are considered (offset 0 or right after "\n").
	 *
	 * @param string $text Text.
	 * @return int|false
	 */
	public static function first_entry_offset( $text ) {
		$text = (string) $text;
		$pos  = 0;
		$len  = strlen( $text );
		while ( $pos < $len ) {
			$eol  = strpos( $text, "\n", $pos );
			$line = false === $eol ? substr( $text, $pos ) : substr( $text, $pos, $eol - $pos );
			if ( self::is_entry_start( $line ) ) {
				return $pos;
			}
			if ( false === $eol ) {
				break;
			}
			$pos = $eol + 1;
		}
		return false;
	}

	/**
	 * Split text into raw entries (head line + continuation lines).
	 * Leading lines before the first entry start are returned as one entry too.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function split_entries( $text ) {
		$text    = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
		$lines   = explode( "\n", $text );
		$entries = array();
		$current = null;
		foreach ( $lines as $line ) {
			if ( self::is_entry_start( $line ) ) {
				if ( null !== $current ) {
					$entries[] = $current;
				}
				$current = $line;
				continue;
			}
			if ( null === $current ) {
				if ( '' === trim( $line ) ) {
					continue;
				}
				$current = $line;
				continue;
			}
			$current .= "\n" . $line;
		}
		if ( null !== $current ) {
			$entries[] = $current;
		}
		$out = array();
		foreach ( $entries as $entry ) {
			$entry = rtrim( $entry );
			if ( '' !== $entry ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	/**
	 * Parse text into entries.
	 *
	 * @param string $text Text.
	 * @return array[]
	 */
	public static function parse( $text ) {
		$out = array();
		foreach ( self::split_entries( $text ) as $raw ) {
			$entry = self::parse_entry( $raw );
			if ( null !== $entry ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	/**
	 * Parse one raw entry.
	 *
	 * Returned keys: time (UTC Y-m-d H:i:s|null), type, level, message, file (as logged), line,
	 * frames [ {file,line,call} ], trace_text, query, caller, related_file, related_line, raw.
	 *
	 * @param string $raw Raw entry text.
	 * @return array|null
	 */
	public static function parse_entry( $raw ) {
		$raw = rtrim( (string) $raw );
		if ( '' === trim( $raw ) ) {
			return null;
		}
		$lines = explode( "\n", $raw );
		$head  = array_shift( $lines );
		$time  = null;

		// Timestamp prefixes.
		if ( preg_match( '/^\[(\d{1,2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2})(?: ([^\]]+))?\]\s?/', $head, $m ) ) {
			$time = self::to_utc( $m[1], isset( $m[2] ) ? $m[2] : '' );
			$head = substr( $head, strlen( $m[0] ) );
		} elseif ( preg_match( '/^\[((?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) ([A-Za-z]{3}) +(\d{1,2}) (\d{2}:\d{2}:\d{2})(?:\.\d+)? (\d{4}))\]\s?/', $head, $m ) ) {
			$time = self::to_utc( $m[3] . '-' . $m[2] . '-' . $m[5] . ' ' . $m[4], '' );
			$head = substr( $head, strlen( $m[0] ) );
			// Apache module prefixes: [php:error] [pid 1:tid 2] [client 127.0.0.1:123].
			$head = (string) preg_replace( '/^(?:\[[a-z_]*:[a-z0-9]+\]\s*)?(?:\[pid [^\]]*\]\s*)?(?:\[client [^\]]*\]\s*)?(?:[A-Z]{2}\d+: )?/', '', $head );
			$head = (string) preg_replace( '/, referer: \S+$/', '', $head );
		} elseif ( preg_match( '/^\[?(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.\d+)?(Z|[+\-]\d{2}:?\d{2}| [A-Za-z_\/]+)?\]?\s?/', $head, $m ) ) {
			$time = self::to_utc( $m[1] . ' ' . $m[2], isset( $m[3] ) ? trim( $m[3] ) : '' );
			$head = substr( $head, strlen( $m[0] ) );
		}
		$head = ltrim( $head );

		$entry = array(
			'time'         => $time,
			'type'         => 'other',
			'level'        => '',
			'message'      => '',
			'file'         => '',
			'line'         => 0,
			'frames'       => array(),
			'trace_text'   => '',
			'query'        => '',
			'caller'       => '',
			'related_file' => '',
			'related_line' => 0,
			'raw'          => $raw,
		);

		// WordPress database error.
		if ( 0 === strpos( $head, 'WordPress database error ' ) ) {
			$body = substr( $head, strlen( 'WordPress database error ' ) );
			if ( ! empty( $lines ) ) {
				$body .= ' ' . implode( ' ', array_map( 'trim', $lines ) );
			}
			$entry['type']  = 'database';
			$entry['level'] = 'WordPress database error';
			$message        = $body;
			if ( preg_match( '/^(.*?) for query (.*?)(?: made by (.*))?$/s', $body, $mm ) ) {
				$message         = $mm[1];
				$entry['query']  = self::cut( trim( $mm[2] ), 400 );
				$entry['caller'] = isset( $mm[3] ) ? self::cut( trim( $mm[3] ), 1500 ) : '';
			}
			$entry['message'] = self::cut( trim( $message ), self::MAX_MESSAGE );
			return $entry;
		}

		// PHP errors.
		if ( preg_match( '/^(?:PHP )?(Fatal error|Parse error|Warning|Notice|Deprecated|Strict Standards|Recoverable fatal error|Catchable fatal error|Core error|Core warning|Compile error|Compile warning|User error|User warning|User notice|User deprecated)\s*:\s*(.*)$/s', $head, $mm ) ) {
			$level          = $mm[1];
			$message        = trim( $mm[2] );
			$entry['level'] = $level;
			$entry['type']  = self::type_for_level( $level );
			$trace_lines    = array();
			$thrown_file    = '';
			$thrown_line    = 0;
			foreach ( $lines as $cont ) {
				$t = trim( $cont );
				if ( '' === $t || 'thrown' === $t ) {
					continue;
				}
				if ( preg_match( '/^thrown in (.+?) on line (\d+)$/', $t, $tm ) ) {
					$thrown_file = $tm[1];
					$thrown_line = (int) $tm[2];
					continue;
				}
				if ( preg_match( '/^#\d+ (.*)$/', $t, $fm ) ) {
					if ( count( $entry['frames'] ) < self::MAX_FRAMES ) {
						$entry['frames'][] = self::parse_frame( $fm[1] );
					}
					$trace_lines[] = $t;
					continue;
				}
				if ( 'Stack trace:' === $t || 0 === strpos( $t, 'Next ' ) ) {
					$trace_lines[] = $t;
					continue;
				}
				$trace_lines[] = $t;
			}
			$entry['trace_text'] = self::cut( implode( "\n", $trace_lines ), 4000 );

			// Location at the end of the head line.
			$loc = self::split_location( $message );
			if ( null !== $loc ) {
				$message       = $loc[0];
				$entry['file'] = $loc[1];
				$entry['line'] = $loc[2];
			}
			if ( '' !== $thrown_file ) {
				$entry['file'] = $thrown_file;
				$entry['line'] = $thrown_line;
			}
			// Uncaught throwables: classify Error subclasses as fatal, others as exceptions.
			if ( preg_match( '/^Uncaught (\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)(?::|\s|$)/', $message, $um ) ) {
				$class         = ltrim( $um[1], '\\' );
				$entry['type'] = self::is_engine_error_class( $class ) ? 'fatal' : 'exception';
				// "Uncaught X: msg in /file:12" sometimes keeps the location inside the message.
				$loc2 = self::split_location( $message );
				if ( null !== $loc2 ) {
					$message = $loc2[0];
					if ( '' === $entry['file'] ) {
						$entry['file'] = $loc2[1];
						$entry['line'] = $loc2[2];
					}
				}
			}
			// Related locations used for conflict / output hints.
			if ( preg_match( '/\(previously declared in (.+?):(\d+)\)/', $message, $rm ) ) {
				$entry['related_file'] = $rm[1];
				$entry['related_line'] = (int) $rm[2];
			} elseif ( preg_match( '/output started at (.+?):(\d+)\)/', $message, $rm ) ) {
				$entry['related_file'] = $rm[1];
				$entry['related_line'] = (int) $rm[2];
			}
			$entry['message'] = self::cut( $message, self::MAX_MESSAGE );
			return $entry;
		}

		// Anything else (custom error_log() output, notices from other software).
		$entry['message'] = self::cut( trim( $head ), self::MAX_MESSAGE );
		if ( ! empty( $lines ) ) {
			$entry['trace_text'] = self::cut( implode( "\n", array_map( 'trim', $lines ) ), 2000 );
		}
		return $entry;
	}

	/**
	 * Build an entry from a live PHP error (error handler / error_get_last()).
	 *
	 * @param int    $errno   PHP error constant.
	 * @param string $message Message (may contain "Stack trace:" for uncaught throwables).
	 * @param string $file    File.
	 * @param int    $line    Line.
	 * @return array|null
	 */
	public static function from_php_error( $errno, $message, $file, $line ) {
		$label = self::level_for_errno( (int) $errno );
		$text  = (string) $message;
		$head  = $text;
		$rest  = '';
		$nl    = strpos( $text, "\n" );
		if ( false !== $nl ) {
			$head = substr( $text, 0, $nl );
			$rest = substr( $text, $nl );
		}
		$raw = 'PHP ' . $label . ':  ' . $head;
		if ( '' === $rest && '' !== (string) $file ) {
			$raw .= ' in ' . $file . ' on line ' . (int) $line;
		} else {
			$raw .= $rest;
			if ( '' !== (string) $file && false === strpos( $rest, 'thrown in' ) ) {
				$raw .= "\n  thrown in " . $file . ' on line ' . (int) $line;
			}
		}
		$entry = self::parse_entry( $raw );
		if ( null !== $entry && '' === $entry['file'] && '' !== (string) $file ) {
			$entry['file'] = (string) $file;
			$entry['line'] = (int) $line;
		}
		return $entry;
	}

	/**
	 * Log label for an errno.
	 *
	 * @param int $errno Errno.
	 * @return string
	 */
	public static function level_for_errno( $errno ) {
		switch ( (int) $errno ) {
			case E_ERROR:
			case E_CORE_ERROR:
			case E_COMPILE_ERROR:
			case E_USER_ERROR:
				return 'Fatal error';
			case E_RECOVERABLE_ERROR:
				return 'Recoverable fatal error';
			case E_PARSE:
				return 'Parse error';
			case E_WARNING:
			case E_CORE_WARNING:
			case E_COMPILE_WARNING:
			case E_USER_WARNING:
				return 'Warning';
			case E_DEPRECATED:
			case E_USER_DEPRECATED:
				return 'Deprecated';
			case 2048: // E_STRICT (deprecated constant in PHP 8.4).
				return 'Strict Standards';
			default:
				return 'Notice';
		}
	}

	/**
	 * Entry type for a level label.
	 *
	 * @param string $level Level label.
	 * @return string
	 */
	public static function type_for_level( $level ) {
		$level = strtolower( (string) $level );
		if ( 'parse error' === $level ) {
			return 'parse';
		}
		if ( false !== strpos( $level, 'error' ) ) {
			return 'fatal';
		}
		if ( false !== strpos( $level, 'warning' ) ) {
			return 'warning';
		}
		if ( false !== strpos( $level, 'deprecated' ) ) {
			return 'deprecated';
		}
		return 'notice';
	}

	/**
	 * Whether an uncaught class is a PHP engine Error (fatal) rather than an Exception.
	 *
	 * @param string $class_name Class name.
	 * @return bool
	 */
	public static function is_engine_error_class( $class_name ) {
		$short = (string) $class_name;
		$pos   = strrpos( $short, '\\' );
		if ( false !== $pos ) {
			$short = substr( $short, $pos + 1 );
		}
		$engine = array( 'Error', 'TypeError', 'ArgumentCountError', 'ValueError', 'ParseError', 'ArithmeticError', 'DivisionByZeroError', 'UnhandledMatchError', 'CompileError', 'AssertionError', 'FiberError' );
		return in_array( $short, $engine, true ) || in_array( ltrim( (string) $class_name, '\\' ), $engine, true );
	}

	/**
	 * Split " in /file:12" or " in /file on line 12" off the end of a message.
	 *
	 * @param string $message Message.
	 * @return array|null [ message, file, line ]
	 */
	public static function split_location( $message ) {
		$message = (string) $message;
		if ( preg_match( '/^(.*) in (\S.*?) on line (\d+)\s*$/s', $message, $m ) ) {
			return array( rtrim( $m[1] ), $m[2], (int) $m[3] );
		}
		if ( preg_match( '/^(.*) in (.+?):(\d+)\s*$/s', $message, $m ) && preg_match( '#[\\\\/]|\.(?:php|inc|phtml)$#', $m[2] ) ) {
			return array( rtrim( $m[1] ), $m[2], (int) $m[3] );
		}
		return null;
	}

	/**
	 * Parse a stack frame body ("/path/file.php(12): func()").
	 *
	 * @param string $body Frame text after "#N ".
	 * @return array { file, line, call }
	 */
	public static function parse_frame( $body ) {
		$body = trim( (string) $body );
		if ( preg_match( '/^(.+?)\((\d+)\): (.*)$/', $body, $m ) ) {
			return array(
				'file' => $m[1],
				'line' => (int) $m[2],
				'call' => self::cut( $m[3], 200 ),
			);
		}
		return array(
			'file' => '',
			'line' => 0,
			'call' => self::cut( $body, 200 ),
		);
	}

	/**
	 * Absolute-looking paths in a DB "made by" chain or trace text.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function paths_in( $text ) {
		$out = array();
		if ( preg_match_all( '#((?:[A-Za-z]:)?[\\\\/][^\s\'"(),]+\.(?:php|inc))#', (string) $text, $m ) ) {
			foreach ( $m[1] as $path ) {
				$out[] = $path;
			}
		}
		return $out;
	}

	/**
	 * Request contexts visible in an entry (cron, ajax, rest, cli, admin).
	 *
	 * @param array $entry Parsed entry.
	 * @return string[]
	 */
	public static function contexts( array $entry ) {
		$hay = strtolower( $entry['trace_text'] . ' ' . $entry['caller'] . ' ' . $entry['file'] . ' ' . $entry['message'] );
		foreach ( $entry['frames'] as $frame ) {
			$hay .= ' ' . strtolower( $frame['file'] . ' ' . $frame['call'] );
		}
		$hay      = str_replace( '\\', '/', $hay );
		$contexts = array();
		if ( false !== strpos( $hay, 'wp-cron.php' ) || false !== strpos( $hay, 'doing_cron' ) || false !== strpos( $hay, 'wp_cron(' ) || false !== strpos( $hay, '_wp_cron' ) ) {
			$contexts[] = 'cron';
		}
		if ( false !== strpos( $hay, 'admin-ajax.php' ) || false !== strpos( $hay, "do_action('wp_ajax_" ) || false !== strpos( $hay, 'wp_ajax_' ) ) {
			$contexts[] = 'ajax';
		}
		if ( false !== strpos( $hay, 'wp_rest_server->dispatch' ) || false !== strpos( $hay, 'wp_rest_server->serve_request' ) || false !== strpos( $hay, 'rest_api_loaded' ) || false !== strpos( $hay, 'rest_do_request' ) || false !== strpos( $hay, 'wp_rest_server->respond_to_request' ) ) {
			$contexts[] = 'rest';
		}
		if ( false !== strpos( $hay, 'wp-cli' ) || false !== strpos( $hay, 'wp_cli' ) ) {
			$contexts[] = 'cli';
		}
		return $contexts;
	}

	/**
	 * Normalise a message for grouping: paths relative, numbers/hex → #, quoted free text → '…',
	 * whitespace collapsed, lowercase. Quoted identifiers (table, class, key names) are kept.
	 *
	 * @param string $message Message.
	 * @param string $type    Entry type.
	 * @return string
	 */
	public static function normalize_message( $message, $type = '' ) {
		$message = (string) $message;
		$memo    = $type . '|' . $message;
		if ( isset( self::$norm_memo[ $memo ] ) ) {
			return self::$norm_memo[ $memo ];
		}
		$text = str_replace( '\\', '/', wp_strip_all_tags( $message ) );
		// Paths: strip the WordPress root (and content dir) so the key is location independent.
		foreach ( self::roots() as $root ) {
			if ( '' !== $root ) {
				$text = str_ireplace( $root, '', $text );
			}
		}
		// Remaining absolute paths: keep only the last two segments.
		$text = (string) preg_replace_callback(
			'#(?:[A-Za-z]:)?/(?:[^\s/\'"()]+/)+([^\s/\'"()]+/[^\s/\'"():]+)#',
			static function ( $m ) {
				return '…/' . $m[1];
			},
			$text
		);
		// Quoted identifiers keep their name; other quoted text is collapsed.
		$text = (string) preg_replace( '/(["\'`])([A-Za-z0-9_$\\\\.\-:\/]{1,80})\1/', '$2', $text );
		$text = (string) preg_replace( '/"[^"]*"|\'[^\']*\'|`[^`]*`/', "'…'", $text );
		$text = (string) preg_replace( '/\b0x[0-9a-fA-F]+\b/', '#', $text );
		$text = (string) preg_replace( '/\b(?=[0-9a-fA-F]*\d)[0-9a-fA-F]{8,}\b/', '#', $text );
		$text = (string) preg_replace( '/\d+/', '#', $text );
		$text = (string) preg_replace( '/#(?:[.,:]#)+/', '#', $text );
		$text = (string) preg_replace( '/\s+/', ' ', $text );
		$text = strtolower( trim( $text ) );
		if ( count( self::$norm_memo ) > 5000 ) {
			self::$norm_memo = array();
		}
		self::$norm_memo[ $memo ] = $text;
		return $text;
	}

	/**
	 * Normalised roots (ABSPATH, WP_CONTENT_DIR) with trailing slash, forward slashes.
	 *
	 * @return string[]
	 */
	private static function roots() {
		static $roots = null;
		if ( null === $roots ) {
			$roots = array();
			if ( defined( 'WP_CONTENT_DIR' ) ) {
				$roots[] = rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ) . '/';
			}
			if ( defined( 'ABSPATH' ) ) {
				$roots[] = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
			}
			usort(
				$roots,
				static function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
		}
		return $roots;
	}

	/**
	 * Convert a log timestamp to UTC 'Y-m-d H:i:s'.
	 *
	 * @param string $datetime Date/time text.
	 * @param string $tz       Timezone text ('' = PHP default timezone).
	 * @return string|null
	 */
	public static function to_utc( $datetime, $tz ) {
		$key = $datetime . '|' . $tz;
		if ( isset( self::$time_memo[ $key ] ) ) {
			return self::$time_memo[ $key ];
		}
		$out = null;
		try {
			$zone = null;
			$tz   = trim( (string) $tz );
			if ( '' !== $tz ) {
				if ( 'Z' === $tz ) {
					$tz = 'UTC';
				}
				try {
					$zone = new \DateTimeZone( $tz );
				} catch ( \Exception $e ) {
					$zone = null;
				}
			}
			if ( null === $zone ) {
				$zone = new \DateTimeZone( date_default_timezone_get() );
			}
			$date = new \DateTime( $datetime, $zone );
			$date->setTimezone( new \DateTimeZone( 'UTC' ) );
			$out = $date->format( 'Y-m-d H:i:s' );
		} catch ( \Exception $e ) {
			$out = null;
		}
		if ( count( self::$time_memo ) > 20000 ) {
			self::$time_memo = array();
		}
		self::$time_memo[ $key ] = $out;
		return $out;
	}

	/**
	 * Truncate a string (multibyte safe when possible).
	 *
	 * @param string $text Text.
	 * @param int    $max  Max characters.
	 * @return string
	 */
	public static function cut( $text, $max ) {
		$text = (string) $text;
		if ( strlen( $text ) <= $max ) {
			return $text;
		}
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $max, 'UTF-8' ) . '…';
		}
		return substr( $text, 0, $max ) . '…';
	}
}
