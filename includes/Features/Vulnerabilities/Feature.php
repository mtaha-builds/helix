<?php
/**
 * Vulnerabilities feature: known vulnerabilities in core, plugins and themes (WPVulnerability.net),
 * closed / abandoned plugins (api.wordpress.org) and file integrity (official checksums + a local
 * baseline). Read-only: Helix never modifies, quarantines or deletes a file.
 *
 * @package Helix
 */

namespace Helix\Features\Vulnerabilities;

use Helix\Core\Jobs;
use Helix\Core\Settings;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Feature entry point.
 */
class Feature extends BaseFeature {

	/**
	 * Feature id.
	 */
	const ID = 'vulnerabilities';

	/**
	 * Daily cron hook.
	 */
	const CRON_DAILY = 'helix_vulns_daily';

	/**
	 * Weekly integrity cron hook.
	 */
	const CRON_INTEGRITY = 'helix_vulns_integrity_weekly';

	/**
	 * Settings defaults.
	 */
	const DEFAULTS = array(
		'daily_refresh'    => true,
		'abandoned_years'  => 2,
		'exclude'          => '',
		'send_unlisted'    => false,
		'integrity_weekly' => true,
		'scan_uploads'     => true,
		'max_files'        => 40000,
	);

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return self::ID;
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Vulnerabilities & file integrity', 'helix' );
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
		return __( 'Matches core, plugins and themes against the free WPVulnerability.net database, flags closed or abandoned plugins and watches files for changes. Never modifies files.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return self::DEFAULTS;
	}

	/**
	 * Feature settings (static access for helper classes).
	 *
	 * @return array
	 */
	public static function config() {
		return Settings::feature( self::ID, self::DEFAULTS );
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return Store::schema();
	}

	/**
	 * Hooks (admin / REST / cron only; nothing runs on public pages).
	 *
	 * @return void
	 */
	public function register(): void {
		Jobs::register( Refresher::JOB, array( Refresher::class, 'run' ) );
		Jobs::register( Integrity::JOB, array( Integrity::class, 'run' ) );

		add_action( 'rest_api_init', array( new RestController(), 'register_routes' ) );
		add_action( self::CRON_DAILY, array( __CLASS__, 'cron_daily' ) );
		add_action( self::CRON_INTEGRITY, array( __CLASS__, 'cron_integrity' ) );
		add_action( 'admin_init', array( __CLASS__, 'admin_init' ) );
		add_action( 'helix_settings_updated', array( __CLASS__, 'maybe_schedule' ) );
		add_action( 'helix_feature_settings_updated', array( __CLASS__, 'maybe_schedule' ), 10, 0 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'after_update' ), 20, 0 );

		add_filter( 'helix_component_vulnerabilities', array( Integrations::class, 'component_vulnerabilities' ) );
		add_filter( 'helix_pillar_metrics', array( Integrations::class, 'pillar_metrics' ) );
		add_filter( 'helix_report_sections', array( Integrations::class, 'report_sections' ), 10, 2 );
	}

	/**
	 * Check the schedule on Helix screens only (zero cost on other admin pages).
	 *
	 * @return void
	 */
	public static function admin_init() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 0 === strpos( $page, 'helix' ) ) {
			self::maybe_schedule();
		}
	}

	/**
	 * Schedule (or clear) the daily refresh and weekly integrity check. Cheap: runs on admin_init
	 * and only touches cron when the wanted state differs from the scheduled state.
	 *
	 * @return void
	 */
	public static function maybe_schedule() {
		if ( ! Store::ready() ) {
			return;
		}
		$cfg   = self::config();
		$daily = ! empty( $cfg['daily_refresh'] ) && Settings::get( 'external_checks' );
		$next  = wp_next_scheduled( self::CRON_DAILY );
		if ( $daily && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_DAILY );
		} elseif ( ! $daily && $next ) {
			wp_clear_scheduled_hook( self::CRON_DAILY );
		}
		$weekly = ! empty( $cfg['integrity_weekly'] ) && Integrity::has_baseline();
		$next   = wp_next_scheduled( self::CRON_INTEGRITY );
		if ( $weekly && ! $next ) {
			wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'weekly', self::CRON_INTEGRITY );
		} elseif ( ! $weekly && $next ) {
			wp_clear_scheduled_hook( self::CRON_INTEGRITY );
		}
	}

	/**
	 * Daily refresh (only when external checks are allowed).
	 *
	 * @return void
	 */
	public static function cron_daily() {
		if ( ! Settings::get( 'external_checks' ) ) {
			return;
		}
		Jobs::start( Refresher::JOB, array( 'trigger' => 'cron' ) );
	}

	/**
	 * Weekly integrity comparison against the baseline.
	 *
	 * @return void
	 */
	public static function cron_integrity() {
		if ( Integrity::has_baseline() ) {
			Jobs::start(
				Integrity::JOB,
				array(
					'mode' => 'compare',
					'trigger' => 'cron',
				)
			);
		}
	}

	/**
	 * After WordPress updated something, re-match stored vulnerability data against the new
	 * versions (no external request: uses the cached feed).
	 *
	 * @return void
	 */
	public static function after_update() {
		Refresher::rematch_local();
	}

	/**
	 * Scan modules.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new VulnModule() );
	}

	/**
	 * Knowledge entries.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return Knowledge::entries();
	}
}
