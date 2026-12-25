<?php
/**
 * Assistant feature: Ask Helix, the built-in knowledge base and fix guides, client summary.
 *
 * Everything runs on this site. No question, answer or site data is sent anywhere.
 *
 * @package Helix
 */

namespace Helix\Features\Assistant;

use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Feature entry point.
 */
class Feature extends BaseFeature {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'assistant';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Ask Helix and guides', 'helix' );
	}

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
		return __( 'Answers questions about this site from its own Helix data and the built-in fix guides. Nothing leaves your site.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'summary_in_reports' => true,
		);
	}

	/**
	 * Hooks: REST only (admin-side), plus the report section filter. Nothing on public pages.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( new Controller(), 'register_routes' ) );
		if ( $this->setting( 'summary_in_reports', true ) ) {
			add_filter( 'helix_report_sections', array( Summary::class, 'report_section' ), 20, 2 );
		}
	}

	/**
	 * Knowledge entries: a fix guide for every core diagnostics check.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return Guides::entries();
	}
}
