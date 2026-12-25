<?php
/**
 * SEO suite: Search Console, keyword positions, redirects, 404 log, schema and meta editor.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

use Helix\Core\Jobs;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Everything that changes the front end (redirects, 404 logging, schema, meta tags) is off by
 * default and is switched off again by its own setting. Search Console is read-only and uses the
 * owner's own Google Cloud OAuth client.
 */
class Feature extends BaseFeature {

	/**
	 * Daily Search Console sync hook.
	 */
	const DAILY_HOOK = 'helix_seo_suite_daily';

	/**
	 * Shared instance (front-end hooks read settings through it).
	 *
	 * @var Feature|null
	 */
	public static $instance = null;

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'seo-suite';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Search and redirects', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Search Console data, keyword positions, redirects, a 404 log, structured data and meta tags.', 'helix' );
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
	 * Settings defaults. Every front-end switch is off.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'redirects_enabled'   => false,
			'redirect_hits'       => true,
			'log_404'             => false,
			'log_404_bots'        => false,
			'log_404_max'         => 5000,
			'log_404_days'        => 60,
			'schema_output'       => false,
			'meta_output'         => false,
			'override_conflicts'  => false,
			'gsc_property'        => '',
			'gsc_daily_sync'      => false,
			'rank_alert_delta'    => 3,
			'losing_clicks_ratio' => 30,
		);
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			'CREATE TABLE {prefix}seo_redirects (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(700) NOT NULL DEFAULT \'\',
  source_hash char(32) NOT NULL DEFAULT \'\',
  match_type varchar(10) NOT NULL DEFAULT \'exact\',
  query_mode varchar(10) NOT NULL DEFAULT \'ignore\',
  target varchar(1000) NOT NULL DEFAULT \'\',
  status_code smallint(5) unsigned NOT NULL DEFAULT 301,
  enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
  note varchar(255) NOT NULL DEFAULT \'\',
  hits bigint(20) unsigned NOT NULL DEFAULT 0,
  last_hit datetime NULL DEFAULT NULL,
  position int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  updated_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY source_hash (source_hash),
  KEY enabled (enabled),
  KEY match_type (match_type)
) {charset};',
			'CREATE TABLE {prefix}seo_404 (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  path_hash char(32) NOT NULL DEFAULT \'\',
  path varchar(700) NOT NULL DEFAULT \'\',
  hits bigint(20) unsigned NOT NULL DEFAULT 0,
  last_referrer varchar(500) NOT NULL DEFAULT \'\',
  last_agent varchar(200) NOT NULL DEFAULT \'\',
  is_bot tinyint(1) unsigned NOT NULL DEFAULT 0,
  ignored tinyint(1) unsigned NOT NULL DEFAULT 0,
  redirect_id bigint(20) unsigned NOT NULL DEFAULT 0,
  first_seen datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  last_seen datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  UNIQUE KEY path_hash (path_hash),
  KEY ignored (ignored),
  KEY last_seen (last_seen),
  KEY hits (hits)
) {charset};',
			'CREATE TABLE {prefix}seo_gsc_rows (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  range_days smallint(5) unsigned NOT NULL DEFAULT 28,
  dimension varchar(10) NOT NULL DEFAULT \'query\',
  item_hash char(32) NOT NULL DEFAULT \'\',
  item varchar(700) NOT NULL DEFAULT \'\',
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  impressions int(10) unsigned NOT NULL DEFAULT 0,
  ctr decimal(7,4) NOT NULL DEFAULT 0,
  position decimal(7,2) NOT NULL DEFAULT 0,
  prev_clicks int(10) unsigned NOT NULL DEFAULT 0,
  prev_impressions int(10) unsigned NOT NULL DEFAULT 0,
  prev_position decimal(7,2) NOT NULL DEFAULT 0,
  synced_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  UNIQUE KEY range_dim_item (range_days,dimension,item_hash),
  KEY clicks (clicks),
  KEY impressions (impressions)
) {charset};',
			'CREATE TABLE {prefix}seo_keywords (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  keyword varchar(190) NOT NULL DEFAULT \'\',
  target_url varchar(700) NOT NULL DEFAULT \'\',
  last_position decimal(7,2) NOT NULL DEFAULT 0,
  prev_position decimal(7,2) NOT NULL DEFAULT 0,
  best_position decimal(7,2) NOT NULL DEFAULT 0,
  last_date date NULL DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  UNIQUE KEY keyword (keyword)
) {charset};',
			'CREATE TABLE {prefix}seo_keyword_days (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  keyword_id bigint(20) unsigned NOT NULL DEFAULT 0,
  day date NOT NULL DEFAULT \'1970-01-01\',
  position decimal(7,2) NOT NULL DEFAULT 0,
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  impressions int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY keyword_day (keyword_id,day)
) {charset};',
		);
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		self::$instance = $this;
		Jobs::register( Gsc::JOB, array( Gsc::class, 'handle_job' ) );
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		add_action( 'admin_post_' . Gsc::CALLBACK_ACTION, array( Gsc::class, 'oauth_callback' ) );
		add_action( self::DAILY_HOOK, array( $this, 'daily' ) );
		add_action( 'admin_init', array( $this, 'sync_schedule' ) );
		add_action(
			'helix_feature_settings_updated',
			function ( $id ) {
				if ( 'seo-suite' === $id ) {
					$this->sync_schedule();
					Redirects::flush_cache();
				}
			}
		);

		// Front-end behaviour: each piece only when its opt-in setting is on.
		if ( ! is_admin() ) {
			if ( $this->setting( 'redirects_enabled', false ) && ! self::shield_off() ) {
				add_action( 'init', array( Redirects::class, 'maybe_redirect' ), 1 );
			}
			if ( $this->setting( 'log_404', false ) && ! self::shield_off() ) {
				add_action( 'template_redirect', array( NotFoundLog::class, 'maybe_log' ), 99 );
			}
			$schema_on = (bool) $this->setting( 'schema_output', false );
			$meta_on   = (bool) $this->setting( 'meta_output', false );
			if ( $schema_on || $meta_on ) {
				// Only look for other SEO plugins when an output switch is on.
				$free = ! Conflicts::active() || (bool) $this->setting( 'override_conflicts', false );
				if ( $schema_on && $free ) {
					add_action( 'wp_head', array( Schema::class, 'output' ), 20 );
				}
				if ( $meta_on && $free ) {
					add_filter( 'pre_get_document_title', array( Meta::class, 'filter_title' ), 20 );
					add_filter( 'jetpack_open_graph_tags', array( Meta::class, 'filter_jetpack_og' ), 20 );
					add_action( 'wp_head', array( Meta::class, 'output' ), 1 );
				}
			}
		}
	}

	/**
	 * Emergency switch: define( 'HELIX_DISABLE_SEO_SUITE_FRONTEND', true ) stops redirects and logging.
	 *
	 * @return bool
	 */
	public static function shield_off() {
		return ( defined( 'HELIX_DISABLE_SEO_SUITE_FRONTEND' ) && HELIX_DISABLE_SEO_SUITE_FRONTEND ) || ( defined( 'HELIX_DISABLE_SHIELD' ) && HELIX_DISABLE_SHIELD );
	}

	/**
	 * Keep the daily cron event in line with the setting and the connection.
	 *
	 * @return void
	 */
	public function sync_schedule() {
		// Daily work: the Search Console sync (opt-in) and pruning the 404 log while it records.
		$want = ( (bool) $this->setting( 'gsc_daily_sync', false ) && Gsc::connected() ) || (bool) $this->setting( 'log_404', false );
		$next = wp_next_scheduled( self::DAILY_HOOK );
		if ( $want && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		} elseif ( ! $want && $next ) {
			wp_clear_scheduled_hook( self::DAILY_HOOK );
		}
	}

	/**
	 * Daily cron: Search Console sync and 404 log pruning.
	 *
	 * @return void
	 */
	public function daily() {
		NotFoundLog::prune( (int) $this->setting( 'log_404_days', 60 ), (int) $this->setting( 'log_404_max', 5000 ) );
		if ( $this->setting( 'gsc_daily_sync', false ) && Gsc::connected() ) {
			Jobs::start( Gsc::JOB, array( 'trigger' => 'schedule' ) );
		}
	}

	/**
	 * Modules.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new Module() );
	}

	/**
	 * Knowledge.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return Knowledge::entries();
	}
}
