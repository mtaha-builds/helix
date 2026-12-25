<?php
/**
 * Wrapper that times one hook callback during a profiling request.
 *
 * @package Helix
 */

namespace Helix\Features\PerformanceLab;

defined( 'ABSPATH' ) || exit;

/**
 * Invokable stand-in for a hook callback. The array key in WP_Hook::$callbacks is kept, so
 * remove_action() / has_action() keep working for the original callback.
 */
final class TimedCallback {

	/**
	 * Original callback.
	 *
	 * @var callable
	 */
	public $fn;

	/**
	 * Component key (type:slug).
	 *
	 * @var string
	 */
	public $comp;

	/**
	 * Constructor.
	 *
	 * @param callable $fn   Original callback.
	 * @param string   $comp Component key.
	 */
	public function __construct( $fn, $comp ) {
		$this->fn   = $fn;
		$this->comp = (string) $comp;
	}

	/**
	 * Run and time the original callback.
	 *
	 * @param mixed ...$args Hook arguments.
	 * @return mixed
	 */
	public function __invoke( ...$args ) {
		return Profiler::call( $this, $args );
	}
}
