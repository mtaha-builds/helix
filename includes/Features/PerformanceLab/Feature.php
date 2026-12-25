<?php
/**
 * Performance lab: plugin cost profiler, lab test and opt-in real-user Web Vitals.
 *
 * @package Helix
 */

namespace Helix\Features\PerformanceLab;

use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Feature entry point.
 */
class Feature extends BaseFeature {

	/**
	 * Daily cron hook (rollups + raw retention), only scheduled while RUM is on or raw rows exist.
	 */
	const CRON_HOOK = 'helix_perf_lab_daily';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'performance-lab';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Performance lab', 'helix' );
	}

	/**
	 * Tier.
	 *
	 * @return string
	 */
	public function tier() {
		return 'early-access';
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Profiles what each plugin costs a page and, when you opt in, collects real-visitor Web Vitals.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'rum_enabled'  => false,
			'rum_sample'   => 10,
			'rum_raw_days' => 7,
		);
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			'CREATE TABLE {prefix}perf_runs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL DEFAULT \'\',
  target varchar(20) NOT NULL DEFAULT \'\',
  url varchar(255) NOT NULL DEFAULT \'\',
  status varchar(12) NOT NULL DEFAULT \'\',
  total_ms float NOT NULL DEFAULT 0,
  data longtext NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY kind_created (kind,created_at)
) {charset};',
			'CREATE TABLE {prefix}perf_rum (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  path varchar(191) NOT NULL DEFAULT \'\',
  template varchar(32) NOT NULL DEFAULT \'\',
  device varchar(8) NOT NULL DEFAULT \'\',
  conn varchar(8) NOT NULL DEFAULT \'\',
  lcp int(10) unsigned NULL,
  cls decimal(7,4) NULL,
  inp int(10) unsigned NULL,
  fcp int(10) unsigned NULL,
  ttfb int(10) unsigned NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY path_created (path,created_at)
) {charset};',
			'CREATE TABLE {prefix}perf_rum_daily (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  day date NOT NULL DEFAULT \'0000-00-00\',
  path varchar(191) NOT NULL DEFAULT \'\',
  device varchar(8) NOT NULL DEFAULT \'\',
  metric varchar(6) NOT NULL DEFAULT \'\',
  samples int(10) unsigned NOT NULL DEFAULT 0,
  p75 float NOT NULL DEFAULT 0,
  good int(10) unsigned NOT NULL DEFAULT 0,
  ni int(10) unsigned NOT NULL DEFAULT 0,
  poor int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY day_path (day,path,device,metric),
  KEY path_day (path,day)
) {charset};',
		);
	}

	/**
	 * Hooks. Public pages: one isset() for the profiling token, plus the RUM snippet only when
	 * rum_enabled is on.
	 *
	 * @return void
	 */
	public function register(): void {
		// Profiling: only for a request that carries a valid one-time token.
		Profiler::maybe_start();

		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		add_action( self::CRON_HOOK, array( $this, 'daily' ) );
		add_filter( 'helix_pillar_metrics', array( Integrations::class, 'pillar_metrics' ) );
		add_filter( 'helix_report_sections', array( Integrations::class, 'report_sections' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'sync_schedule' ) );
		add_action(
			'helix_feature_settings_updated',
			function ( $id ) {
				if ( 'performance-lab' === $id ) {
					$this->sync_schedule();
				}
			}
		);

		if ( $this->setting( 'rum_enabled', false ) ) {
			Rum::register_public( $this );
		}
	}

	/**
	 * Keep the daily cron in line with the setting (or leftover raw rows to purge).
	 *
	 * @return void
	 */
	public function sync_schedule() {
		// Turning RUM off keeps the event until daily() has purged the remaining raw samples.
		if ( $this->setting( 'rum_enabled', false ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Daily cron: roll up finished days and purge old raw samples.
	 *
	 * @return void
	 */
	public function daily() {
		Repository::rollup_pending();
		Repository::purge_raw( max( 1, (int) $this->setting( 'rum_raw_days', 7 ) ) );
		Repository::trim_runs( 30 );
		if ( ! $this->setting( 'rum_enabled', false ) && ! Repository::has_raw() ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Scan module.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new Module() );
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
