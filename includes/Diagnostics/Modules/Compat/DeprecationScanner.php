<?php
/**
 * Reads PHP / WordPress deprecation notices from the end of the error logs, in chunks.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Compat;

defined( 'ABSPATH' ) || exit;

use Helix\Helpers\Environment;
use Helix\Security\Redactor;

/**
 * Read-only tail reader. Works backwards from the end of each log in fixed-size chunks so
 * large logs never have to be loaded at once; the caller persists the returned cursor.
 */
final class DeprecationScanner {

	/**
	 * Bytes read per chunk.
	 */
	const CHUNK = 1048576;

	/**
	 * Candidate log files (existing, readable, de-duplicated), in a stable order.
	 *
	 * @return string[] Absolute paths (never stored or shown; use relative_path()).
	 */
	public static function log_files() {
		$candidates = array();
		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== WP_DEBUG_LOG && ! in_array( strtolower( WP_DEBUG_LOG ), array( '1', 'true' ), true ) ) {
			$candidates[] = WP_DEBUG_LOG;
		}
		$candidates[] = WP_CONTENT_DIR . '/debug.log';
		$ini          = ini_get( 'error_log' );
		if ( is_string( $ini ) && '' !== $ini && 'syslog' !== strtolower( $ini ) ) {
			$candidates[] = $ini;
		}
		$out  = array();
		$seen = array();
		foreach ( $candidates as $path ) {
			$path = (string) $path;
			if ( ! @is_file( $path ) || ! @is_readable( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				continue;
			}
			$real = realpath( $path );
			$key  = strtolower( str_replace( '\\', '/', false === $real ? $path : $real ) );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = false === $real ? $path : $real;
		}
		return $out;
	}

	/**
	 * Scan one chunk.
	 *
	 * @param array $files  Log files from log_files().
	 * @param array $cursor { fi: file index, end: byte offset to read back from (-1 = file end), read: bytes read in this file }.
	 * @param int   $max    Max bytes per file.
	 * @param array $acc    Accumulator (see empty_acc()).
	 * @return array { cursor, acc, done }
	 */
	public static function scan_chunk( array $files, array $cursor, $max, array $acc ) {
		$fi   = isset( $cursor['fi'] ) ? (int) $cursor['fi'] : 0;
		$end  = isset( $cursor['end'] ) ? (int) $cursor['end'] : -1;
		$read = isset( $cursor['read'] ) ? (int) $cursor['read'] : 0;
		if ( $fi >= count( $files ) ) {
			return array(
				'cursor' => $cursor,
				'acc'    => $acc,
				'done'   => true,
			);
		}
		$path = $files[ $fi ];
		$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $end < 0 || $end > $size ) {
			$end            = $size;
			$acc['files'][] = array(
				'file'  => Environment::relative_path( $path ),
				'size'  => $size,
				'bytes' => 0,
			);
		}
		$len   = (int) min( self::CHUNK, $end, max( 0, $max - $read ) );
		$start = $end - $len;
		$chunk = '';
		if ( $len > 0 ) {
			$fh = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( $fh ) {
				fseek( $fh, $start );
				$chunk = (string) fread( $fh, $len ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
		$consumed = strlen( $chunk );
		if ( $start > 0 && '' !== $chunk ) {
			// Drop the partial first line; it is read again with the next chunk.
			$nl = strpos( $chunk, "\n" );
			if ( false === $nl ) {
				$chunk    = '';
				$consumed = $len;
			} else {
				$chunk    = substr( $chunk, $nl + 1 );
				$consumed = $len - ( $nl + 1 );
			}
		}
		self::parse( $chunk, $acc );
		$read += $consumed;
		$end  -= $consumed;
		$last  = count( $acc['files'] ) - 1;
		if ( $last >= 0 ) {
			$acc['files'][ $last ]['bytes'] = $read;
		}

		$file_done = $end <= 0 || $read >= $max || $consumed <= 0;
		if ( $file_done ) {
			if ( $end > 0 && $last >= 0 ) {
				$acc['files'][ $last ]['truncated'] = true;
			}
			++$fi;
			$end  = -1;
			$read = 0;
		}
		return array(
			'cursor' => array(
				'fi'   => $fi,
				'end'  => $end,
				'read' => $read,
			),
			'acc'    => $acc,
			'done'   => $fi >= count( $files ),
		);
	}

	/**
	 * Empty accumulator.
	 *
	 * @return array
	 */
	public static function empty_acc() {
		return array(
			'components' => array(),
			'wp_api'     => array(
				'count'   => 0,
				'samples' => array(),
			),
			'total'      => 0,
			'files'      => array(),
		);
	}

	/**
	 * Parse deprecation lines into the accumulator.
	 *
	 * @param string $text Text.
	 * @param array  $acc  Accumulator (by ref).
	 * @return void
	 */
	private static function parse( $text, array &$acc ) {
		if ( '' === $text || false === stripos( $text, 'deprecated' ) ) {
			return;
		}
		if ( ! preg_match_all( '/PHP Deprecated:\s+(.+?)\s+in\s+(\S.*?)(?:\s+on line\s+|:)(\d+)\s*$/mi', $text, $m, PREG_SET_ORDER ) ) {
			return;
		}
		foreach ( $m as $row ) {
			$message = trim( wp_strip_all_tags( $row[1] ) );
			$file    = trim( $row[2] );
			$line    = (int) $row[3];
			++$acc['total'];

			// WordPress API deprecations are raised from core's functions.php: caller unknown.
			if ( preg_match( '/is (?:<strong>)?deprecated(?:<\/strong>)? since version|deprecated since version/i', $row[1] ) ) {
				++$acc['wp_api']['count'];
				self::sample( $acc['wp_api']['samples'], $message );
				continue;
			}
			$component = Environment::component_for_path( $file );
			$type      = isset( $component['type'] ) ? (string) $component['type'] : 'other';
			$slug      = isset( $component['slug'] ) ? (string) $component['slug'] : '';
			$key       = $type . ':' . $slug;
			if ( ! isset( $acc['components'][ $key ] ) ) {
				if ( count( $acc['components'] ) >= 200 ) {
					continue;
				}
				$acc['components'][ $key ] = array(
					'type'    => $type,
					'slug'    => $slug,
					'count'   => 0,
					'samples' => array(),
					'file'    => Environment::relative_path( $file ),
					'line'    => $line,
				);
			}
			++$acc['components'][ $key ]['count'];
			self::sample( $acc['components'][ $key ]['samples'], $message . ' (' . Environment::relative_path( $file ) . ':' . $line . ')' );
		}
	}

	/**
	 * Keep up to 3 distinct redacted samples.
	 *
	 * @param array  $samples Samples (by ref).
	 * @param string $message Message.
	 * @return void
	 */
	private static function sample( array &$samples, $message ) {
		if ( count( $samples ) >= 3 ) {
			return;
		}
		$message = Redactor::redact_string( substr( $message, 0, 300 ) );
		if ( ! in_array( $message, $samples, true ) ) {
			$samples[] = $message;
		}
	}
}
