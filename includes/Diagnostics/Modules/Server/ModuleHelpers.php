<?php
/**
 * Shared helpers for the Server and Compatibility modules.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Server;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Helpers\Environment;

/**
 * Environment-aware severity, status and ini helpers.
 */
trait ModuleHelpers {

	/**
	 * Whether this is a local installation.
	 *
	 * @return bool
	 */
	protected function is_local() {
		return Environment::is_local();
	}

	/**
	 * Severity for an environment-tuning finding: production-relevant findings are lowered
	 * to "info" on local installations, where the server is not the one visitors use.
	 *
	 * @param string $severity Severity on a real server.
	 * @return string
	 */
	protected function env_severity( $severity ) {
		return $this->is_local() ? 'info' : $severity;
	}

	/**
	 * Confidence matching env_severity().
	 *
	 * @param string $confidence Confidence on a real server.
	 * @return string
	 */
	protected function env_confidence( $confidence ) {
		return $this->is_local() ? 'informational' : $confidence;
	}

	/**
	 * Local-environment note appended to descriptions.
	 *
	 * @return string
	 */
	protected function local_note() {
		return $this->is_local() ? ' ' . __( 'This is a local development installation, so this is reported for information only. Check the same setting on the live server.', 'helix' ) : '';
	}

	/**
	 * Status for a list of findings.
	 *
	 * @param Finding[] $findings Findings.
	 * @return string
	 */
	protected function status_for( array $findings ) {
		if ( empty( $findings ) ) {
			return 'pass';
		}
		$status = 'info';
		foreach ( $findings as $f ) {
			$sev = $f->get_severity();
			if ( 'critical' === $sev || 'high' === $sev ) {
				return 'fail';
			}
			if ( 'medium' === $sev || 'low' === $sev ) {
				$status = 'warn';
			}
		}
		return $status;
	}

	/**
	 * Attach findings and set the status.
	 *
	 * @param CheckResult $r        Result.
	 * @param Finding[]   $findings Findings.
	 * @return CheckResult
	 */
	protected function attach( CheckResult $r, array $findings ) {
		foreach ( $findings as $f ) {
			$r->finding( $f );
		}
		return $r->status( $this->status_for( $findings ) );
	}

	/**
	 * Raw ini value as a string ('' when unavailable).
	 *
	 * @param string $key Key.
	 * @return string
	 */
	protected function ini( $key ) {
		$v = ini_get( $key );
		return false === $v ? '' : (string) $v;
	}

	/**
	 * Boolean ini value.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	protected function ini_bool( $key ) {
		$v = strtolower( trim( $this->ini( $key ) ) );
		return in_array( $v, array( '1', 'on', 'yes', 'true', 'stdout', 'stderr' ), true );
	}

	/**
	 * Functions disabled through disable_functions.
	 *
	 * @return string[]
	 */
	protected function disabled_list() {
		$raw = $this->ini( 'disable_functions' );
		if ( '' === trim( $raw ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'strtolower', array_map( 'trim', explode( ',', $raw ) ) ) ) );
	}

	/**
	 * Whether a function exists and is not disabled.
	 *
	 * @param string $name Function.
	 * @return bool
	 */
	protected function fn_ok( $name ) {
		return function_exists( $name ) && ! in_array( strtolower( $name ), $this->disabled_list(), true );
	}

	/**
	 * Safe path for display: relative to the WordPress root, or "[outside-root]/name".
	 *
	 * @param string $path Path.
	 * @return string
	 */
	protected function display_path( $path ) {
		return '' === (string) $path ? '' : Environment::relative_path( (string) $path );
	}

	/**
	 * Active plugin slugs (directory names).
	 *
	 * @return string[]
	 */
	protected function active_plugin_slugs() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$slugs = array();
		foreach ( $active as $file ) {
			$file    = (string) $file;
			$dir     = dirname( $file );
			$slugs[] = '.' === $dir ? basename( $file, '.php' ) : $dir;
		}
		return array_values( array_unique( $slugs ) );
	}
	/**
	 * Fingerprint parts that keep digits significant.
	 *
	 * Fingerprint::normalize() turns every number into "#" (right for log messages). Identity
	 * parts such as a version branch or a plugin slug must stay distinct, so digits are
	 * spelled out first ("8.2" and "8.1" stay different issues).
	 *
	 * @param array $parts Parts.
	 * @return array
	 */
	protected function fpp( array $parts ) {
		$map = array();
		foreach ( range( 0, 9 ) as $d ) {
			$map[ (string) $d ] = '~' . chr( 97 + $d );
		}
		$out = array();
		foreach ( $parts as $part ) {
			$out[] = strtr( strtolower( (string) $part ), $map );
		}
		return $out;
	}
}
