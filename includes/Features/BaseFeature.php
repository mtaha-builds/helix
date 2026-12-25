<?php
/**
 * Base feature with sensible defaults.
 *
 * @package Helix
 */

namespace Helix\Features;

use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Extend this instead of implementing Feature directly.
 */
abstract class BaseFeature implements Feature {

	/**
	 * Tier.
	 *
	 * @return string
	 */
	public function tier() {
		return 'core';
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return '';
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array();
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array();
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {}

	/**
	 * Modules.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array();
	}

	/**
	 * Knowledge.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return array();
	}

	/**
	 * Current settings merged with defaults (includes 'enabled').
	 *
	 * @return array
	 */
	public function settings() {
		return Settings::feature( $this->id(), array_merge( array( 'enabled' => true ), $this->settings_defaults() ) );
	}

	/**
	 * One setting.
	 *
	 * @param string $key      Key.
	 * @param mixed  $fallback Fallback.
	 * @return mixed
	 */
	public function setting( $key, $fallback = null ) {
		$all = $this->settings();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Save settings (unknown keys outside defaults + enabled are dropped).
	 *
	 * @param array $values Values.
	 * @return array New settings.
	 */
	public function update_settings( array $values ) {
		$allowed = array_merge( array( 'enabled' => true ), $this->settings_defaults() );
		return Settings::update_feature( $this->id(), array_intersect_key( $values, $allowed ), $allowed );
	}

	/**
	 * Whether the feature is enabled.
	 *
	 * @return bool
	 */
	public function enabled() {
		return FeatureRegistry::is_enabled( $this->id() );
	}

	/**
	 * Table name helper: {prefix}hlx_<name>.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	protected function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_' . $name;
	}
}
