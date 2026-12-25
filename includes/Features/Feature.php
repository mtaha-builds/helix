<?php
/**
 * Feature contract.
 *
 * @package Helix
 */

namespace Helix\Features;

defined( 'ABSPATH' ) || exit;

/**
 * A self-contained Helix feature living in includes/Features/<Studly>/Feature.php
 * (class Helix\Features\<Studly>\Feature). See docs/HELIX.md.
 */
interface Feature {

	/**
	 * Stable id (kebab/snake lowercase), e.g. "seo". Used in settings, REST and the JS bundle.
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Human title.
	 *
	 * @return string
	 */
	public function title();

	/**
	 * Tier: 'core' or 'early-access'.
	 *
	 * @return string
	 */
	public function tier();

	/**
	 * One-line description.
	 *
	 * @return string
	 */
	public function description();

	/**
	 * Default feature settings (stored under helix_settings['features'][id]). 'enabled' is implied (true).
	 *
	 * @return array
	 */
	public function settings_defaults(): array;

	/**
	 * CREATE TABLE statements in dbDelta format, with tokens {prefix} (= $wpdb->prefix . 'hlx_') and {charset}.
	 *
	 * @return string[]
	 */
	public function schema(): array;

	/**
	 * Register hooks. Only called when the feature is enabled.
	 *
	 * @return void
	 */
	public function register(): void;

	/**
	 * Diagnostics Module instances (Helix\Diagnostics\Module) joining the main scan.
	 *
	 * @return \Helix\Diagnostics\Module[]
	 */
	public function modules(): array;

	/**
	 * Knowledge entries: code => entry (see Helix\Knowledge\Registry::add()).
	 *
	 * @return array
	 */
	public function knowledge(): array;
}
