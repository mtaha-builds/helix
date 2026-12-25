<?php
/**
 * Base class for diagnostic modules.
 *
 * @package Helix
 */

namespace Helix\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * One module per category. Each check runs independently in about 1–3 seconds.
 */
abstract class Module {

	/**
	 * Category slug, e.g. 'core'.
	 *
	 * @return string
	 */
	abstract public function slug(): string;

	/**
	 * Translated label.
	 *
	 * @return string
	 */
	abstract public function label(): string;

	/**
	 * Short translated description shown on the category card.
	 *
	 * @return string
	 */
	abstract public function description(): string;

	/**
	 * Ordered list of checks: [ 'check_slug' => 'Translated check title', ... ].
	 *
	 * @return array
	 */
	abstract public function checks(): array;

	/**
	 * Run one check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Scan context.
	 * @return CheckResult
	 */
	abstract public function run( string $check, ScanContext $ctx ): CheckResult;

	/**
	 * Optional: register hooks the module needs on every request (for example an AJAX action
	 * used by one of its checks). Called once per request by Core\Plugin::boot_modules() on
	 * admin_init (admin screens and admin-ajax.php) for each module class listed in
	 * Core\Plugin::BOOT_MODULES (add the class there when overriding this method).
	 * Must be cheap and must not run any check.
	 *
	 * @return void
	 */
	public function boot() {}

	/**
	 * Helper: a CheckResult pre-filled with this module, the check and its title.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	protected function result( string $check ): CheckResult {
		$checks = $this->checks();
		$title  = isset( $checks[ $check ] ) ? (string) $checks[ $check ] : $check;
		return CheckResult::make( $this->slug(), $check, $title );
	}

	/**
	 * Helper: a Finding in this module's category, bound to a check.
	 *
	 * @param string $check    Check slug.
	 * @param string $severity Severity.
	 * @param string $title    Title.
	 * @return Finding
	 */
	protected function finding( string $check, string $severity, string $title ): Finding {
		return Finding::make( $this->slug(), $severity, $title )->check( $check );
	}

	/**
	 * Helper: a check result for an unknown check slug.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	protected function unknown_check( string $check ): CheckResult {
		return CheckResult::make( $this->slug(), $check, $check )
			->status( 'error' )
			/* translators: %s: check slug */
			->message( sprintf( __( 'Unknown check "%s".', 'helix' ), $check ) );
	}
}
