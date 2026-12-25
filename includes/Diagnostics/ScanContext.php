<?php
/**
 * Per-scan context handed to every check.
 *
 * @package Helix
 */

namespace Helix\Diagnostics;

use Helix\Core\Settings;
use Helix\Helpers\Environment;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Built by ScanManager for each step. State and cursors persist between steps.
 */
final class ScanContext {

	/**
	 * Scan id.
	 *
	 * @var int
	 */
	private $scan_id;

	/**
	 * Snapshot id.
	 *
	 * @var int
	 */
	private $snapshot_id;

	/**
	 * Module slugs of this scan.
	 *
	 * @var string[]
	 */
	private $modules;

	/**
	 * Persisted key/value state.
	 *
	 * @var array
	 */
	private $state;

	/**
	 * Persisted cursors.
	 *
	 * @var array
	 */
	private $cursors;

	/**
	 * Checks asking to run again.
	 *
	 * @var array
	 */
	private $again = array();

	/**
	 * Step deadline (microtime).
	 *
	 * @var float
	 */
	private $deadline;

	/**
	 * Per-step memo cache.
	 *
	 * @var array
	 */
	private $cache = array();

	/**
	 * HTTP helper.
	 *
	 * @var Http|null
	 */
	private $http = null;

	/**
	 * Environment helper.
	 *
	 * @var Environment|null
	 */
	private $env = null;

	/**
	 * Constructor.
	 *
	 * @param int   $scan_id     Scan id.
	 * @param int   $snapshot_id Snapshot id.
	 * @param array $modules     Module slugs.
	 * @param array $state       Persisted state.
	 * @param array $cursors     Persisted cursors.
	 * @param float $deadline    Step deadline.
	 */
	public function __construct( int $scan_id, int $snapshot_id, array $modules, array $state = array(), array $cursors = array(), float $deadline = 0.0 ) {
		$this->scan_id     = $scan_id;
		$this->snapshot_id = $snapshot_id;
		$this->modules     = $modules;
		$this->state       = $state;
		$this->cursors     = $cursors;
		$this->deadline    = $deadline > 0 ? $deadline : microtime( true ) + 3.0;
	}

	/**
	 * Scan id.
	 *
	 * @return int
	 */
	public function scan_id(): int {
		return $this->scan_id;
	}

	/**
	 * Snapshot id.
	 *
	 * @return int
	 */
	public function snapshot_id(): int {
		return $this->snapshot_id;
	}

	/**
	 * Module slugs of the scan.
	 *
	 * @return array
	 */
	public function modules(): array {
		return $this->modules;
	}

	/**
	 * Memoised value for this step.
	 *
	 * @param string   $key      Key.
	 * @param callable $producer Producer.
	 * @return mixed
	 */
	public function cache( string $key, callable $producer ) {
		if ( ! array_key_exists( $key, $this->cache ) ) {
			$this->cache[ $key ] = call_user_func( $producer );
		}
		return $this->cache[ $key ];
	}

	/**
	 * Persisted state value.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public function state( string $key, $default = null ) {
		return array_key_exists( $key, $this->state ) ? $this->state[ $key ] : $default;
	}

	/**
	 * Set persisted state (JSON-serialisable only).
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return void
	 */
	public function set_state( string $key, $value ) {
		if ( null === $value ) {
			unset( $this->state[ $key ] );
			return;
		}
		$this->state[ $key ] = $value;
	}

	/**
	 * Cursor for a check.
	 *
	 * @param string $check Check slug.
	 * @return int
	 */
	public function cursor( string $check ): int {
		return isset( $this->cursors[ $check ] ) ? (int) $this->cursors[ $check ] : 0;
	}

	/**
	 * Set the cursor of a check.
	 *
	 * @param string $check Check slug.
	 * @param int    $value Value.
	 * @return void
	 */
	public function set_cursor( string $check, int $value ) {
		$this->cursors[ $check ] = $value;
	}

	/**
	 * Ask ScanManager to run this check again in the next pass.
	 *
	 * @param string $check Check slug.
	 * @return void
	 */
	public function again( string $check ) {
		$this->again[ $check ] = true;
	}

	/**
	 * Whether a check asked to run again (used by ScanManager).
	 *
	 * @param string $check Check slug.
	 * @return bool
	 */
	public function wants_again( string $check ): bool {
		return ! empty( $this->again[ $check ] );
	}

	/**
	 * Clear the again flag (used by ScanManager).
	 *
	 * @param string $check Check slug.
	 * @return void
	 */
	public function clear_again( string $check ) {
		unset( $this->again[ $check ] );
	}

	/**
	 * Step deadline (microtime).
	 *
	 * @return float
	 */
	public function deadline(): float {
		return $this->deadline;
	}

	/**
	 * Seconds left in this step.
	 *
	 * @return float
	 */
	public function time_left(): float {
		return max( 0.0, $this->deadline - microtime( true ) );
	}

	/**
	 * HTTP helper.
	 *
	 * @return Http
	 */
	public function http(): Http {
		if ( null === $this->http ) {
			$this->http = new Http( $this->scan_id );
		}
		return $this->http;
	}

	/**
	 * Environment helper.
	 *
	 * @return Environment
	 */
	public function env(): Environment {
		if ( null === $this->env ) {
			$this->env = new Environment();
		}
		return $this->env;
	}

	/**
	 * Whether external reference checks are allowed.
	 *
	 * @return bool
	 */
	public function external_allowed(): bool {
		return (bool) Settings::get( 'external_checks' );
	}

	/**
	 * Export the persisted state (used by ScanManager).
	 *
	 * @return array
	 */
	public function export_state(): array {
		return $this->state;
	}

	/**
	 * Export the cursors (used by ScanManager).
	 *
	 * @return array
	 */
	public function export_cursors(): array {
		return $this->cursors;
	}
}
