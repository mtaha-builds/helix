<?php
/**
 * In-request profiler. Runs only inside a loopback request that carries a valid, one-time token
 * issued by Runner; every other request pays a single isset() and nothing else.
 *
 * What it measures in that request:
 * - exclusive (self) time and net memory of every hook callback, attributed to the plugin,
 *   theme or core file that defines it;
 * - database queries, attributed through a short backtrace (SAVEQUERIES is switched on for
 *   this request only, when the site has not defined it);
 * - registered callbacks and included PHP files per component.
 *
 * @package Helix
 */

namespace Helix\Features\PerformanceLab;

use Helix\Helpers\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Profiler.
 */
final class Profiler {

	/**
	 * Query arg carrying the token.
	 */
	const PARAM = 'hlx_profile';

	/**
	 * Token lifetime (seconds).
	 */
	const TOKEN_TTL = 120;

	/**
	 * Maximum queries recorded.
	 */
	const MAX_QUERIES = 5000;

	/**
	 * Active in this request.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * Result transient key.
	 *
	 * @var string
	 */
	private static $result_key = '';

	/**
	 * Microtime when profiling started (plugins_loaded).
	 *
	 * @var float
	 */
	private static $t_boot = 0.0;

	/**
	 * Per-component callback stats: comp => [ ns, calls, mem ].
	 *
	 * @var array
	 */
	private static $stats = array();

	/**
	 * Call stack of [ comp, child_ns, child_mem ].
	 *
	 * @var array
	 */
	private static $stack = array();

	/**
	 * Query attribution in execution order: [ comp, sql prefix ].
	 *
	 * @var array
	 */
	private static $queries = array();

	/**
	 * Offset into $wpdb->queries when profiling started.
	 *
	 * @var int
	 */
	private static $q_offset = 0;

	/**
	 * Whether this request switched SAVEQUERIES on.
	 *
	 * @var bool
	 */
	private static $timed_queries = false;

	/**
	 * File => component cache.
	 *
	 * @var array
	 */
	private static $file_cache = array();

	/**
	 * Files of the profiler itself (skipped in backtraces).
	 *
	 * @var array
	 */
	private static $own_files = array();

	/**
	 * Normalised Helix directory.
	 *
	 * @var string
	 */
	private static $helix_dir = '';

	/**
	 * Transient key for a token.
	 *
	 * @param string $token Token.
	 * @param string $kind  tok|res.
	 * @return string
	 */
	public static function key( $token, $kind ) {
		return 'helix_pl_' . ( 'res' === $kind ? 'res_' : 'tok_' ) . substr( hash( 'sha256', (string) $token ), 0, 32 );
	}

	/**
	 * Issue a one-time token (admin side).
	 *
	 * @param string $target Target label.
	 * @return string
	 */
	public static function issue_token( $target ) {
		$token = wp_generate_password( 32, false, false );
		set_transient(
			self::key( $token, 'tok' ),
			array(
				't'      => time(),
				'target' => (string) $target,
			),
			self::TOKEN_TTL
		);
		return $token;
	}

	/**
	 * Whether profiling is active in this request.
	 *
	 * @return bool
	 */
	public static function active() {
		return self::$active;
	}

	/**
	 * Start profiling when the request carries a valid token. Called from Feature::register()
	 * on plugins_loaded.
	 *
	 * @return void
	 */
	public static function maybe_start() {
		if ( empty( $_GET[ self::PARAM ] ) || self::$active ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- one-time token checked below.
			return;
		}
		$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_GET[ self::PARAM ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( 32 !== strlen( $token ) ) {
			return;
		}
		$key = self::key( $token, 'tok' );
		$rec = get_transient( $key );
		if ( ! is_array( $rec ) || empty( $rec['t'] ) || time() - (int) $rec['t'] > self::TOKEN_TTL ) {
			return;
		}
		delete_transient( $key ); // One-time.

		self::$active     = true;
		self::$result_key = self::key( $token, 'res' );
		self::$t_boot     = microtime( true );
		self::$own_files  = array( self::norm( __FILE__ ), self::norm( __DIR__ . '/TimedCallback.php' ) );
		self::$helix_dir  = defined( 'HELIX_DIR' ) ? rtrim( self::norm( HELIX_DIR ), '/' ) . '/' : '';

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
			self::$timed_queries = true;
		} else {
			self::$timed_queries = (bool) SAVEQUERIES;
		}
		global $wpdb;
		self::$q_offset = ( isset( $wpdb->queries ) && is_array( $wpdb->queries ) ) ? count( $wpdb->queries ) : 0;

		add_filter( 'query', array( __CLASS__, 'on_query' ), PHP_INT_MAX );
		self::wrap_all();
		// Callbacks added later (theme functions.php, init, ...) are wrapped at these points.
		$points = array( 'after_setup_theme', 'init', 'wp_loaded', 'admin_init', 'wp', 'template_redirect', 'wp_head', 'admin_head', 'wp_footer', 'admin_footer' );
		foreach ( $points as $hook ) {
			add_action( $hook, array( __CLASS__, 'wrap_all' ), PHP_INT_MIN );
		}
		add_action( 'shutdown', array( __CLASS__, 'finish' ), PHP_INT_MAX );
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Wrap every callback that is not wrapped yet.
	 *
	 * @return void
	 */
	public static function wrap_all() {
		global $wp_filter;
		if ( ! self::$active || ! is_array( $wp_filter ) ) {
			return;
		}
		foreach ( $wp_filter as $name => $hook ) {
			if ( 'all' === $name || 'query' === $name || ! ( $hook instanceof \WP_Hook ) ) {
				continue;
			}
			foreach ( $hook->callbacks as $priority => $list ) {
				foreach ( $list as $idx => $cb ) {
					if ( ! isset( $cb['function'] ) || $cb['function'] instanceof TimedCallback ) {
						continue;
					}
					if ( is_array( $cb['function'] ) && isset( $cb['function'][0] ) && __CLASS__ === $cb['function'][0] ) {
						continue;
					}
					$hook->callbacks[ $priority ][ $idx ]['function'] = new TimedCallback( $cb['function'], self::component_of( $cb['function'] ) );
				}
			}
		}
	}

	/**
	 * Time one callback (exclusive time: nested callbacks are subtracted).
	 *
	 * @param TimedCallback $cb   Wrapper.
	 * @param array         $args Arguments.
	 * @return mixed
	 */
	public static function call( TimedCallback $cb, array $args ) {
		$start         = hrtime( true );
		$mem           = memory_get_usage();
		self::$stack[] = array( $cb->comp, 0, 0 );
		try {
			return call_user_func_array( $cb->fn, $args );
		} finally {
			$elapsed = hrtime( true ) - $start;
			$delta   = memory_get_usage() - $mem;
			$frame   = array_pop( self::$stack );
			$comp    = $cb->comp;
			if ( ! isset( self::$stats[ $comp ] ) ) {
				self::$stats[ $comp ] = array( 0, 0, 0 );
			}
			self::$stats[ $comp ][0] += max( 0, $elapsed - $frame[1] );
			++self::$stats[ $comp ][1];
			self::$stats[ $comp ][2] += $delta - $frame[2];
			$n = count( self::$stack );
			if ( $n > 0 ) {
				self::$stack[ $n - 1 ][1] += $elapsed;
				self::$stack[ $n - 1 ][2] += $delta;
			}
		}
	}

	/**
	 * Attribute a query to the first non-core file in the backtrace.
	 *
	 * @param string $sql SQL.
	 * @return string
	 */
	public static function on_query( $sql ) {
		if ( count( self::$queries ) >= self::MAX_QUERIES ) {
			return $sql;
		}
		$comp  = '';
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		foreach ( $trace as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}
			$file = self::norm( $frame['file'] );
			if ( in_array( $file, self::$own_files, true ) ) {
				continue;
			}
			$c = self::file_component( $file );
			if ( 0 === strpos( $c, 'core:' ) || 0 === strpos( $c, 'other:' ) || 0 === strpos( $c, 'dropin:' ) ) {
				continue;
			}
			$comp = $c;
			break;
		}
		if ( '' === $comp ) {
			$n    = count( self::$stack );
			$comp = $n > 0 ? self::$stack[ $n - 1 ][0] : 'core:wordpress';
		}
		self::$queries[] = array( $comp, substr( (string) $sql, 0, 120 ) );
		return $sql;
	}

	/**
	 * Component key for a callback.
	 *
	 * @param mixed $fn Callback.
	 * @return string
	 */
	public static function component_of( $fn ) {
		$file = '';
		try {
			if ( $fn instanceof \Closure ) {
				$r    = new \ReflectionFunction( $fn );
				$file = $r->getFileName();
			} elseif ( is_string( $fn ) ) {
				if ( false !== strpos( $fn, '::' ) ) {
					list( $class, $method ) = explode( '::', $fn, 2 );
					$file                   = self::class_file( $class, $method );
				} elseif ( function_exists( $fn ) ) {
					$r    = new \ReflectionFunction( $fn );
					$file = $r->getFileName();
				}
			} elseif ( is_array( $fn ) && isset( $fn[0], $fn[1] ) ) {
				$class = is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0];
				$file  = self::class_file( $class, (string) $fn[1] );
			} elseif ( is_object( $fn ) ) {
				$file = self::class_file( get_class( $fn ), '__invoke' );
			}
		} catch ( \Throwable $e ) {
			$file = '';
		}
		if ( ! $file ) {
			return 'core:wordpress'; // PHP internal function (e.g. 'trim') or unknown.
		}
		return self::file_component( self::norm( $file ) );
	}

	/**
	 * Defining file of a class method (falls back to the class file).
	 *
	 * @param string $class  Class.
	 * @param string $method Method.
	 * @return string
	 */
	private static function class_file( $class, $method ) {
		static $cache = array();
		$key = $class . '::' . $method;
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		$file = '';
		try {
			if ( class_exists( $class, false ) ) {
				if ( '' !== $method && method_exists( $class, $method ) ) {
					$r    = new \ReflectionMethod( $class, $method );
					$file = (string) $r->getFileName();
				}
				if ( '' === $file ) {
					$r    = new \ReflectionClass( $class );
					$file = (string) $r->getFileName();
				}
			}
		} catch ( \Throwable $e ) {
			$file = '';
		}
		$cache[ $key ] = $file;
		return $file;
	}

	/**
	 * Component key for a file.
	 *
	 * @param string $file Normalised file path.
	 * @return string
	 */
	public static function file_component( $file ) {
		if ( isset( self::$file_cache[ $file ] ) ) {
			return self::$file_cache[ $file ];
		}
		if ( '' !== self::$helix_dir && 0 === strpos( $file, self::$helix_dir ) ) {
			$key = 'plugin:helix';
		} else {
			$c   = Environment::component_for_path( $file );
			$key = $c['type'] . ':' . $c['slug'];
			if ( 'uploads:' === $key ) {
				$key = 'other:';
			}
		}
		self::$file_cache[ $file ] = $key;
		return $key;
	}

	/**
	 * Normalise a path (forward slashes, lowercase drive on Windows).
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function norm( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		if ( preg_match( '#^[A-Za-z]:/#', $path ) ) {
			$path = strtolower( $path[0] ) . substr( $path, 1 );
		}
		return $path;
	}

	/**
	 * Shutdown: aggregate and store the result for Runner (10 minutes).
	 *
	 * @return void
	 */
	public static function finish() {
		if ( ! self::$active ) {
			return;
		}
		self::$active = false;
		remove_filter( 'query', array( __CLASS__, 'on_query' ), PHP_INT_MAX );
		global $wpdb, $wp_filter;

		$now   = microtime( true );
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : ( isset( $GLOBALS['timestart'] ) ? (float) $GLOBALS['timestart'] : self::$t_boot );

		$comps = array();
		$touch = static function ( $key ) use ( &$comps ) {
			if ( ! isset( $comps[ $key ] ) ) {
				$comps[ $key ] = array(
					'hook_ms'   => 0.0,
					'calls'     => 0,
					'mem_kb'    => 0.0,
					'callbacks' => 0,
					'hooks'     => 0,
					'queries'   => 0,
					'query_ms'  => 0.0,
					'files'     => 0,
					'file_kb'   => 0.0,
				);
			}
		};

		$callback_ms = 0.0;
		foreach ( self::$stats as $key => $s ) {
			$touch( $key );
			$ms                         = $s[0] / 1e6;
			$comps[ $key ]['hook_ms']   = round( $ms, 2 );
			$comps[ $key ]['calls']     = (int) $s[1];
			$comps[ $key ]['mem_kb']    = round( $s[2] / 1024, 1 );
			$callback_ms               += $ms;
		}

		// Registered callbacks and hooks per component.
		if ( is_array( $wp_filter ) ) {
			foreach ( $wp_filter as $name => $hook ) {
				if ( ! ( $hook instanceof \WP_Hook ) ) {
					continue;
				}
				$seen = array();
				foreach ( $hook->callbacks as $list ) {
					foreach ( $list as $cb ) {
						if ( ! isset( $cb['function'] ) ) {
							continue;
						}
						$fn  = $cb['function'];
						$key = $fn instanceof TimedCallback ? $fn->comp : self::component_of( $fn );
						if ( is_array( $fn ) && isset( $fn[0] ) && __CLASS__ === $fn[0] ) {
							continue;
						}
						$touch( $key );
						++$comps[ $key ]['callbacks'];
						$seen[ $key ] = true;
					}
				}
				foreach ( array_keys( $seen ) as $key ) {
					++$comps[ $key ]['hooks'];
				}
			}
		}

		// Queries.
		$total_queries = 0;
		$query_ms      = 0.0;
		$slow          = array();
		$saved         = ( isset( $wpdb->queries ) && is_array( $wpdb->queries ) ) ? array_slice( $wpdb->queries, self::$q_offset ) : array();
		$si            = 0;
		$sn            = count( $saved );
		foreach ( self::$queries as $q ) {
			$key = $q[0];
			$touch( $key );
			++$comps[ $key ]['queries'];
			++$total_queries;
			// Match the timing entry (same order; skip entries that do not match the SQL prefix).
			$time = null;
			for ( $j = $si; $j < $sn && $j < $si + 5; $j++ ) {
				if ( isset( $saved[ $j ][0] ) && 0 === strpos( (string) $saved[ $j ][0], $q[1] ) ) {
					$time = (float) $saved[ $j ][1];
					$si   = $j + 1;
					break;
				}
			}
			if ( null !== $time ) {
				$ms                         = $time * 1000;
				$comps[ $key ]['query_ms'] += $ms;
				$query_ms                  += $ms;
				if ( $ms >= 2 ) {
					$slow[] = array(
						'comp' => $key,
						'ms'   => round( $ms, 2 ),
						'sql'  => self::redact_sql( isset( $saved[ $si - 1 ][0] ) ? (string) $saved[ $si - 1 ][0] : $q[1] ),
					);
				}
			}
		}
		foreach ( $comps as $key => $c ) {
			$comps[ $key ]['query_ms'] = round( $c['query_ms'], 2 );
		}
		usort(
			$slow,
			static function ( $a, $b ) {
				return $b['ms'] <=> $a['ms'];
			}
		);

		// Included files.
		$file_count = 0;
		foreach ( get_included_files() as $file ) {
			$key = self::file_component( self::norm( $file ) );
			$touch( $key );
			++$comps[ $key ]['files'];
			++$file_count;
			$size                      = @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$comps[ $key ]['file_kb'] += $size ? $size / 1024 : 0;
		}
		foreach ( $comps as $key => $c ) {
			$comps[ $key ]['file_kb'] = round( $c['file_kb'], 1 );
		}

		$total_ms     = ( $now - $start ) * 1000;
		$bootstrap_ms = max( 0, ( self::$t_boot - $start ) * 1000 );
		$result       = array(
			'version'        => 1,
			'total_ms'       => round( $total_ms, 1 ),
			'bootstrap_ms'   => round( $bootstrap_ms, 1 ),
			'callback_ms'    => round( $callback_ms, 1 ),
			'unattributed_ms' => round( max( 0, $total_ms - $bootstrap_ms - $callback_ms ), 1 ),
			'peak_mem_mb'    => round( memory_get_peak_usage() / 1048576, 1 ),
			'queries'        => $total_queries,
			'query_ms'       => round( $query_ms, 1 ),
			'timed_queries'  => self::$timed_queries,
			'files'          => $file_count,
			'status'         => (int) http_response_code(),
			'is_admin'       => is_admin(),
			'components'     => $comps,
			'slow_queries'   => array_slice( $slow, 0, 15 ),
			'php'            => PHP_VERSION,
			'object_cache'   => (bool) wp_using_ext_object_cache(),
		);
		set_transient( self::$result_key, $result, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Replace literals in SQL so no content or personal data leaves the request.
	 *
	 * @param string $sql SQL.
	 * @return string
	 */
	public static function redact_sql( $sql ) {
		$sql = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/s", "'?'", (string) $sql );
		$sql = (string) preg_replace( '/"(?:[^"\\\\]|\\\\.)*"/s', '"?"', $sql );
		$sql = (string) preg_replace( '/\b\d{2,}\b/', 'N', $sql );
		$sql = (string) preg_replace( '/\s+/', ' ', $sql );
		return substr( trim( $sql ), 0, 240 );
	}
}
