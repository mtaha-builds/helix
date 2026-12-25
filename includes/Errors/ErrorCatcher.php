<?php
/**
 * Optional runtime capture of PHP errors into hlx_events (setting capture_php_errors).
 *
 * @package Helix
 */

namespace Helix\Errors;

use Helix\Core\Schema;
use Helix\Core\Settings;
use Helix\Helpers\Environment;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Chained error handler + shutdown hook. Errors are buffered in memory and written once at the
 * end of the request (max 50 rows per request, upsert by fingerprint with a counter). Normal PHP
 * and WordPress error handling always continues.
 */
final class ErrorCatcher {

	/**
	 * Max rows written per request.
	 *
	 * @var int
	 */
	const MAX_WRITES = 50;

	/**
	 * Event type.
	 *
	 * @var string
	 */
	const TYPE = 'php_error';

	/**
	 * Fatal error levels.
	 *
	 * @var int
	 */
	const FATAL_MASK = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	/**
	 * Booted flag.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Capture active.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * Buffered errors keyed by a cheap key.
	 *
	 * @var array
	 */
	private static $buffer = array();

	/**
	 * Errors not buffered because the buffer was full.
	 *
	 * @var int
	 */
	private static $dropped = 0;

	/**
	 * Previous error handler.
	 *
	 * @var callable|null
	 */
	private static $previous = null;

	/**
	 * Re-entrancy guard.
	 *
	 * @var bool
	 */
	private static $writing = false;

	/**
	 * Whether the fatal error of this request was already recorded.
	 *
	 * @var bool
	 */
	private static $fatal_done = false;

	/**
	 * Normalised plugin directory (to skip Helix's own errors).
	 *
	 * @var string
	 */
	private static $own_dir = '';

	/**
	 * Boot (called by Core\Plugin). Also boots the JS collector.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( class_exists( JsErrorCollector::class ) ) {
			JsErrorCollector::boot();
		}

		if ( ! Settings::get( 'capture_php_errors' ) ) {
			return;
		}
		/**
		 * Filter whether runtime PHP error capture runs for this request.
		 *
		 * @param bool $enabled Enabled.
		 */
		if ( ! apply_filters( 'helix_capture_php_errors', true ) ) {
			return;
		}
		self::start();
	}

	/**
	 * Install the handlers.
	 *
	 * @return void
	 */
	public static function start() {
		if ( self::$active ) {
			return;
		}
		self::$active  = true;
		self::$own_dir = strtolower( rtrim( Environment::normalize( HELIX_DIR ), '/' ) . '/' );
		// Chained: our handler records, then defers to the previous handler or returns false so
		// PHP's normal handling (logging, display) continues unchanged.
		self::$previous = set_error_handler( array( __CLASS__, 'handle' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		// WordPress' fatal error handler runs before ours and may end the request; record from its filter.
		add_filter( 'wp_should_handle_php_error', array( __CLASS__, 'on_wp_fatal' ), 1, 2 );
		register_shutdown_function( array( __CLASS__, 'shutdown' ) );
	}

	/**
	 * Whether capture is active in this request.
	 *
	 * @return bool
	 */
	public static function active() {
		return self::$active;
	}

	/**
	 * Error handler.
	 *
	 * @param int    $errno   Level.
	 * @param string $errstr  Message.
	 * @param string $errfile File.
	 * @param int    $errline Line.
	 * @return bool
	 */
	public static function handle( $errno, $errstr, $errfile = '', $errline = 0 ) {
		if ( ( error_reporting() & $errno ) && ! self::$writing ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting, WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting
			self::buffer( (int) $errno, (string) $errstr, (string) $errfile, (int) $errline );
		}
		if ( null !== self::$previous && is_callable( self::$previous ) ) {
			return call_user_func( self::$previous, $errno, $errstr, $errfile, $errline );
		}
		return false;
	}

	/**
	 * Filter callback of WP_Fatal_Error_Handler: record the fatal before WordPress ends the request.
	 *
	 * @param bool  $should Whether WordPress handles the error.
	 * @param array $error  error_get_last() array.
	 * @return bool Unchanged.
	 */
	public static function on_wp_fatal( $should, $error = array() ) {
		if ( is_array( $error ) && isset( $error['type'] ) ) {
			self::record_fatal( $error );
		}
		self::flush();
		return $should;
	}

	/**
	 * Shutdown: record a fatal error (if any) and write the buffer.
	 *
	 * @return void
	 */
	public static function shutdown() {
		$error = error_get_last();
		if ( is_array( $error ) && isset( $error['type'] ) ) {
			self::record_fatal( $error );
		}
		self::flush();
	}

	/**
	 * Buffer a fatal error once.
	 *
	 * @param array $error error_get_last() array.
	 * @return void
	 */
	private static function record_fatal( array $error ) {
		if ( self::$fatal_done || ! ( (int) $error['type'] & self::FATAL_MASK ) ) {
			return;
		}
		self::$fatal_done = true;
		self::buffer( (int) $error['type'], (string) $error['message'], isset( $error['file'] ) ? (string) $error['file'] : '', isset( $error['line'] ) ? (int) $error['line'] : 0 );
	}

	/**
	 * Whether a file belongs to Helix.
	 *
	 * @param string $file File.
	 * @return bool
	 */
	private static function is_own( $file ) {
		if ( '' === $file || '' === self::$own_dir ) {
			return false;
		}
		return 0 === strpos( strtolower( Environment::normalize( $file ) ), self::$own_dir );
	}

	/**
	 * Add to the in-memory buffer (cheap: no parsing here).
	 *
	 * @param int    $errno   Level.
	 * @param string $errstr  Message.
	 * @param string $errfile File.
	 * @param int    $errline Line.
	 * @return void
	 */
	private static function buffer( $errno, $errstr, $errfile, $errline ) {
		if ( self::is_own( $errfile ) ) {
			return;
		}
		$key = $errno . '|' . $errfile . '|' . $errline . '|' . substr( $errstr, 0, 200 );
		if ( isset( self::$buffer[ $key ] ) ) {
			++self::$buffer[ $key ]['count'];
			self::$buffer[ $key ]['at'] = time();
			return;
		}
		if ( count( self::$buffer ) >= self::MAX_WRITES ) {
			++self::$dropped;
			return;
		}
		self::$buffer[ $key ] = array(
			'errno' => $errno,
			'msg'   => substr( $errstr, 0, 8000 ),
			'file'  => $errfile,
			'line'  => $errline,
			'count' => 1,
			'at'    => time(),
		);
	}

	/**
	 * Request type for the context.
	 *
	 * @return string
	 */
	private static function request_type() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return 'cron';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( is_admin() ) {
			return 'admin';
		}
		return 'front';
	}

	/**
	 * Request path without query string (redacted).
	 *
	 * @return string
	 */
	private static function request_path() {
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}
		$uri  = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		return substr( Redactor::redact_string( $path ), 0, 300 );
	}

	/**
	 * Severity for an entry type.
	 *
	 * @param string $type Entry type.
	 * @return string
	 */
	public static function severity_for_type( $type ) {
		switch ( $type ) {
			case 'fatal':
			case 'parse':
				return 'critical';
			case 'exception':
			case 'database':
				return 'high';
			case 'warning':
				return 'medium';
			case 'notice':
			case 'deprecated':
				return 'low';
		}
		return 'info';
	}

	/**
	 * Write the buffer (one upsert per distinct error, at most MAX_WRITES).
	 *
	 * @return int Rows written.
	 */
	public static function flush() {
		global $wpdb;
		if ( self::$writing || empty( self::$buffer ) || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		self::$writing = true;
		$items         = self::$buffer;
		self::$buffer  = array();
		$written       = 0;
		$table         = Schema::table( 'events' );
		$suppress      = $wpdb->suppress_errors( true );
		$request       = self::request_type();
		$path          = self::request_path();

		try {
			foreach ( $items as $item ) {
				if ( $written >= self::MAX_WRITES ) {
					break;
				}
				$entry = LogParser::from_php_error( $item['errno'], $item['msg'], $item['file'], $item['line'] );
				if ( null === $entry ) {
					continue;
				}
				$parts    = LogReader::key_parts( $entry );
				$fp_parts = LogReader::fingerprint_parts( $parts );
				$fp       = LogReader::fingerprint( $entry );
				$attr     = LogReader::attribute( $entry );
				$severity = self::severity_for_type( $entry['type'] );
				$message  = LogParser::cut( Redactor::redact_string( LogReader::relativize( wp_strip_all_tags( $entry['message'] ), $entry ) ), 1000 );
				$at       = gmdate( 'Y-m-d H:i:s', (int) $item['at'] );
				$context  = array(
					'error_type' => $entry['type'],
					'level'      => $entry['level'],
					'errno'      => (int) $item['errno'],
					'file'       => '' !== $entry['file'] ? Environment::relative_path( $entry['file'] ) : '',
					'line'       => (int) $entry['line'],
					'component'  => $attr['component'],
					'via'        => $attr['via'],
					'trace'      => $attr['trace'],
					'request'    => $request,
					'path'       => $path,
					'key'        => array( $fp_parts[2], $fp_parts[3], $fp_parts[4] ),
					'stack'      => '' !== $entry['trace_text'] ? LogParser::cut( Redactor::redact_string( LogReader::relativize( $entry['trace_text'], $entry ) ), 2000 ) : '',
					'dropped'    => self::$dropped,
				);
				$json     = wp_json_encode( Redactor::redact( $context ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$ok = $wpdb->query(
					$wpdb->prepare(
						"INSERT INTO {$table} (type, severity, fingerprint, message, context, count, first_at, last_at) VALUES (%s, %s, %s, %s, %s, %d, %s, %s) ON DUPLICATE KEY UPDATE count = count + VALUES(count), last_at = VALUES(last_at), message = VALUES(message), context = VALUES(context), severity = VALUES(severity)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						self::TYPE,
						$severity,
						$fp,
						$message,
						(string) $json,
						max( 1, (int) $item['count'] ),
						$at,
						$at
					)
				);
				if ( false !== $ok ) {
					++$written;
				}
			}
		} catch ( \Throwable $e ) {
			// Never break the request because of diagnostics.
			unset( $e );
		}
		$wpdb->suppress_errors( $suppress );
		self::$writing = false;
		return $written;
	}

	/**
	 * Test helper: buffered count (no side effects).
	 *
	 * @return int
	 */
	public static function buffered() {
		return count( self::$buffer );
	}
}
