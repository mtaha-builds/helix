<?php
/**
 * Shared helpers for the plugins and themes modules.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Plugins;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;

defined( 'ABSPATH' ) || exit;

/**
 * Status mapping, version helpers and small file utilities.
 */
trait ResultHelpers {

	/**
	 * Severity rank (higher is worse).
	 *
	 * @var array
	 */
	private static $severity_rank = array(
		'info'     => 0,
		'low'      => 1,
		'medium'   => 2,
		'high'     => 3,
		'critical' => 4,
	);

	/**
	 * Set the check status from the findings it carries.
	 *
	 * Critical/high → fail, medium/low → warn, info only → info, none → pass.
	 *
	 * @param CheckResult $result   Result.
	 * @param Finding[]   $findings Findings already added.
	 * @param string      $none     Status when there are no findings.
	 * @return CheckResult
	 */
	protected function status_from( CheckResult $result, array $findings, $none = 'pass' ) {
		$worst = -1;
		foreach ( $findings as $finding ) {
			$rank  = isset( self::$severity_rank[ $finding->get_severity() ] ) ? self::$severity_rank[ $finding->get_severity() ] : 0;
			$worst = max( $worst, $rank );
		}
		if ( $worst >= 3 ) {
			return $result->status( 'fail' );
		}
		if ( $worst >= 1 ) {
			return $result->status( 'warn' );
		}
		if ( 0 === $worst ) {
			return $result->status( 'info' );
		}
		return $result->status( $none );
	}

	/**
	 * Add several findings and set the status.
	 *
	 * @param CheckResult $result   Result.
	 * @param Finding[]   $findings Findings.
	 * @param string      $none     Status when empty.
	 * @return CheckResult
	 */
	protected function with_findings( CheckResult $result, array $findings, $none = 'pass' ) {
		foreach ( $findings as $finding ) {
			$result->finding( $finding );
		}
		return $this->status_from( $result, $findings, $none );
	}

	/**
	 * Worse of two severities.
	 *
	 * @param string $a Severity.
	 * @param string $b Severity.
	 * @return string
	 */
	protected static function worse( $a, $b ) {
		$ra = isset( self::$severity_rank[ $a ] ) ? self::$severity_rank[ $a ] : 0;
		$rb = isset( self::$severity_rank[ $b ] ) ? self::$severity_rank[ $b ] : 0;
		return $ra >= $rb ? $a : $b;
	}

	/**
	 * Whether a version header value is well formed (e.g. 7.4, 6.2.1).
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	protected static function valid_version_header( $value ) {
		return (bool) preg_match( '/^\d+(\.\d+){0,3}$/', trim( (string) $value ) );
	}

	/**
	 * Running WordPress version (without -alpha/-RC suffix).
	 *
	 * @return string
	 */
	protected static function wp_version() {
		$version = (string) get_bloginfo( 'version' );
		return (string) preg_replace( '/-.*$/', '', $version );
	}

	/**
	 * Major WordPress branch of a version, e.g. 6.4.2 → 6.4.
	 *
	 * @param string $version Version.
	 * @return string
	 */
	protected static function branch( $version ) {
		$parts = explode( '.', (string) $version );
		return ( isset( $parts[0] ) ? $parts[0] : '0' ) . '.' . ( isset( $parts[1] ) ? $parts[1] : '0' );
	}

	/**
	 * Read the head of a file (bounded).
	 *
	 * @param string $file  Absolute path.
	 * @param int    $bytes Max bytes.
	 * @return string
	 */
	protected static function read_head( $file, $bytes = 8192 ) {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return '';
		}
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return '';
		}
		$data = fread( $handle, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return is_string( $data ) ? $data : '';
	}

	/**
	 * "Tested up to" value from a readme.txt in a directory.
	 *
	 * @param string $dir Absolute directory.
	 * @return string
	 */
	protected static function readme_tested( $dir ) {
		foreach ( array( 'readme.txt', 'README.txt', 'readme.md', 'README.md' ) as $name ) {
			$head = self::read_head( trailingslashit( $dir ) . $name, 8192 );
			if ( '' !== $head && preg_match( '/^[ \t\/*#@]*Tested up to:\s*([0-9.]+)/mi', $head, $m ) ) {
				return rtrim( $m[1], '.' );
			}
		}
		return '';
	}

	/**
	 * Plain text from a header value that may contain markup.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	protected static function plain( $value ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Archive / backup files and folders directly inside a directory.
	 *
	 * @param string $dir   Absolute directory.
	 * @param array  $known Names of real components to exclude from "backup folder" detection.
	 * @return array List of [ name, kind (archive|backup_file|backup_dir), size ].
	 */
	protected static function stray_entries( $dir, array $known = array() ) {
		$out = array();
		if ( ! is_dir( $dir ) || ! is_readable( $dir ) ) {
			return $out;
		}
		$entries = scandir( $dir );
		if ( ! is_array( $entries ) ) {
			return $out;
		}
		foreach ( $entries as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path  = trailingslashit( $dir ) . $name;
			$lower = strtolower( $name );
			if ( is_file( $path ) ) {
				if ( preg_match( '/\.(zip|tar|tgz|gz|bz2|rar|7z)$/', $lower ) ) {
					$out[] = array(
						'name' => $name,
						'kind' => 'archive',
						'size' => (int) filesize( $path ),
					);
				} elseif ( preg_match( '/(\.(bak|old|orig|save|swp|tmp)|~)$/', $lower ) || preg_match( '/\.php\.(bak|old|orig|save|txt|\d+)$/', $lower ) ) {
					$out[] = array(
						'name' => $name,
						'kind' => 'backup_file',
						'size' => (int) filesize( $path ),
					);
				}
			} elseif ( is_dir( $path ) && ! in_array( $name, $known, true ) ) {
				if ( preg_match( '/^(bk|bak|backup|backups|old|copy)$/', $lower ) || preg_match( '/([-_. ](bak|backup|old|copy|orig)|\(\d+\))$/', $lower ) ) {
					$out[] = array(
						'name' => $name . '/',
						'kind' => 'backup_dir',
						'size' => 0,
					);
				}
			}
		}
		return $out;
	}
}
