<?php
/**
 * External speed tests (Google PageSpeed Insights) and visual check (screenshot before/after).
 *
 * @package Helix
 */

namespace Helix\Features\SpeedTests;

use Helix\Core\Jobs;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Feature "labs".
 *
 * Speed tests call Google PageSpeed Insights only after the owner turns them on (and only while the
 * global "external checks" setting is on). Visual check screenshots are taken in the admin's own
 * browser; the server only stores the compressed images in a protected uploads folder.
 * Nothing runs on public pages.
 */
class Feature extends BaseFeature {

	/**
	 * Weekly speed test cron hook.
	 */
	const WEEKLY_HOOK = 'helix_labs_psi_weekly';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'labs';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Speed tests and visual check', 'helix' );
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
		return __( 'Lighthouse speed tests from Google servers, and before/after screenshots of key pages around updates.', 'helix' );
	}

	/**
	 * Settings defaults. Everything that sends data off-site is off.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'psi_enabled'          => false,
			'psi_urls'             => array(),
			'psi_strategy'         => 'both',
			'psi_weekly'           => false,
			'psi_keep'             => 200,
			'visual_urls'          => array(),
			'visual_widths'        => 'both',
			'visual_threshold'     => 0.1,
			'visual_alert_percent' => 1.0,
			'visual_max_height'    => 8000,
			'visual_keep'          => 30,
		);
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			'CREATE TABLE {prefix}labs_psi (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url text NOT NULL,
  url_hash char(32) NOT NULL DEFAULT \'\',
  strategy varchar(10) NOT NULL DEFAULT \'mobile\',
  status varchar(10) NOT NULL DEFAULT \'ok\',
  perf tinyint(3) NULL DEFAULT NULL,
  a11y tinyint(3) NULL DEFAULT NULL,
  best tinyint(3) NULL DEFAULT NULL,
  seo tinyint(3) NULL DEFAULT NULL,
  lcp_ms int(10) unsigned NULL DEFAULT NULL,
  fcp_ms int(10) unsigned NULL DEFAULT NULL,
  tbt_ms int(10) unsigned NULL DEFAULT NULL,
  si_ms int(10) unsigned NULL DEFAULT NULL,
  cls_x1000 int(10) unsigned NULL DEFAULT NULL,
  field longtext NULL,
  opportunities longtext NULL,
  lighthouse varchar(20) NOT NULL DEFAULT \'\',
  error varchar(255) NOT NULL DEFAULT \'\',
  trigger_src varchar(20) NOT NULL DEFAULT \'manual\',
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY url_strategy (url_hash,strategy,created_at),
  KEY created_at (created_at)
) {charset};',
			'CREATE TABLE {prefix}labs_captures (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  label varchar(190) NOT NULL DEFAULT \'\',
  context varchar(20) NOT NULL DEFAULT \'manual\',
  ref varchar(64) NOT NULL DEFAULT \'\',
  role varchar(10) NOT NULL DEFAULT \'capture\',
  shots int(10) unsigned NOT NULL DEFAULT 0,
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY context_ref (context,ref),
  KEY created_at (created_at)
) {charset};',
			'CREATE TABLE {prefix}labs_shots (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  capture_id bigint(20) unsigned NOT NULL DEFAULT 0,
  url text NOT NULL,
  url_hash char(32) NOT NULL DEFAULT \'\',
  viewport smallint(5) unsigned NOT NULL DEFAULT 0,
  img_w smallint(5) unsigned NOT NULL DEFAULT 0,
  img_h int(10) unsigned NOT NULL DEFAULT 0,
  page_h int(10) unsigned NOT NULL DEFAULT 0,
  file varchar(190) NOT NULL DEFAULT \'\',
  mime varchar(20) NOT NULL DEFAULT \'\',
  bytes int(10) unsigned NOT NULL DEFAULT 0,
  note varchar(255) NOT NULL DEFAULT \'\',
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY capture_id (capture_id),
  KEY url_view (url_hash,viewport)
) {charset};',
			'CREATE TABLE {prefix}labs_diffs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  base_capture bigint(20) unsigned NOT NULL DEFAULT 0,
  new_capture bigint(20) unsigned NOT NULL DEFAULT 0,
  base_shot bigint(20) unsigned NOT NULL DEFAULT 0,
  new_shot bigint(20) unsigned NOT NULL DEFAULT 0,
  url text NOT NULL,
  url_hash char(32) NOT NULL DEFAULT \'\',
  viewport smallint(5) unsigned NOT NULL DEFAULT 0,
  diff_percent decimal(7,3) NOT NULL DEFAULT 0,
  diff_pixels int(10) unsigned NOT NULL DEFAULT 0,
  total_pixels int(10) unsigned NOT NULL DEFAULT 0,
  height_change int(11) NOT NULL DEFAULT 0,
  threshold decimal(4,3) NOT NULL DEFAULT 0.1,
  regions text NULL,
  file varchar(190) NOT NULL DEFAULT \'\',
  context varchar(20) NOT NULL DEFAULT \'manual\',
  ref varchar(64) NOT NULL DEFAULT \'\',
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY new_capture (new_capture),
  KEY base_capture (base_capture),
  KEY context_ref (context,ref),
  KEY created_at (created_at)
) {charset};',
		);
	}

	/**
	 * Hooks: REST, jobs and the opt-in weekly cron. Nothing on public pages.
	 *
	 * @return void
	 */
	public function register(): void {
		Jobs::register( Psi::JOB, array( Psi::class, 'handle' ) );
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		add_action( self::WEEKLY_HOOK, array( $this, 'weekly' ) );
		add_action( 'admin_init', array( $this, 'sync_schedule' ) );
		add_filter( 'helix_pillar_metrics', array( Integrations::class, 'pillar_metrics' ) );
		add_filter( 'helix_report_sections', array( Integrations::class, 'report_sections' ), 10, 2 );
		add_action(
			'helix_feature_settings_updated',
			function ( $id ) {
				if ( 'labs' === $id ) {
					$this->sync_schedule();
				}
			}
		);
	}

	/**
	 * Keep the weekly cron event in line with the settings.
	 *
	 * @return void
	 */
	public function sync_schedule() {
		$want = (bool) $this->setting( 'psi_enabled', false ) && (bool) $this->setting( 'psi_weekly', false );
		$next = wp_next_scheduled( self::WEEKLY_HOOK );
		if ( $want && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::WEEKLY_HOOK );
		} elseif ( ! $want && $next ) {
			wp_clear_scheduled_hook( self::WEEKLY_HOOK );
		}
	}

	/**
	 * Weekly cron: run the saved URLs (only while still opted in).
	 *
	 * @return void
	 */
	public function weekly() {
		if ( ! $this->setting( 'psi_enabled', false ) || ! $this->setting( 'psi_weekly', false ) ) {
			wp_clear_scheduled_hook( self::WEEKLY_HOOK );
			return;
		}
		Psi::start( $this, array(), '', 'schedule' );
	}

	/**
	 * Modules (read stored results only; no HTTP during the main scan).
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new Module( $this ) );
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
