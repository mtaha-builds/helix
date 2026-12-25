<?php
/**
 * Uptime monitoring: hub checks, UptimeRobot, self heartbeat, incidents and alerts.
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Monitoring that does not depend on the monitored site being up: a Helix hub checks its
 * connected sites, or UptimeRobot does with the owner's key. Every outgoing check and every
 * alert channel is off until an administrator turns it on.
 */
class Feature extends BaseFeature {

	/**
	 * Monitoring tick (every minute while something is monitored).
	 */
	const TICK_HOOK = 'helix_uptime_tick';

	/**
	 * Heartbeat (every 5 minutes while the heartbeat is on).
	 */
	const HEARTBEAT_HOOK = 'helix_uptime_heartbeat';

	/**
	 * Daily housekeeping.
	 */
	const PRUNE_HOOK = 'helix_uptime_prune';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'uptime';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Uptime monitoring', 'helix' );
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
		return __( 'Checks your sites from outside every 1, 5 or 15 minutes, records incidents and uptime, and alerts you when a site goes down or a certificate is about to expire.', 'helix' );
	}

	/**
	 * Settings defaults. Everything that sends a request or a message is off.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'hub_monitoring'   => false,
			'default_interval' => 5,
			'timeout'          => 10,
			'fail_threshold'   => 2,
			'slow_ms'          => 3000,
			'ssl_warn_days'    => 14,
			'heartbeat'        => true,
			'robot_enabled'    => false,
			'alert_channels'   => false,
			'alert_email'      => false,
			'alert_emails'     => '',
			'alert_sms'        => false,
			'sms_to'           => '',
			'sms_ssl'          => false,
			'alert_recovery'   => true,
			'alert_ssl'        => true,
			'quiet_enabled'    => false,
			'quiet_start'      => '22:00',
			'quiet_end'        => '07:00',
			'status_block'     => false,
		);
	}

	/**
	 * Tables.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			"CREATE TABLE {prefix}uptime_monitors (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(10) NOT NULL DEFAULT 'url',
  hub_site_id bigint(20) unsigned NOT NULL DEFAULT 0,
  robot_id bigint(20) unsigned NOT NULL DEFAULT 0,
  name varchar(190) NOT NULL DEFAULT '',
  url varchar(255) NOT NULL DEFAULT '',
  url_hash char(32) NOT NULL DEFAULT '',
  interval_min smallint(5) unsigned NOT NULL DEFAULT 5,
  keyword varchar(190) NOT NULL DEFAULT '',
  keyword_mode varchar(10) NOT NULL DEFAULT 'none',
  enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
  is_public tinyint(1) unsigned NOT NULL DEFAULT 0,
  public_label varchar(100) NOT NULL DEFAULT '',
  status varchar(12) NOT NULL DEFAULT 'pending',
  fail_streak smallint(5) unsigned NOT NULL DEFAULT 0,
  fail_started_at datetime NULL DEFAULT NULL,
  last_check_at datetime NULL DEFAULT NULL,
  next_check_at datetime NULL DEFAULT NULL,
  last_code smallint(5) unsigned NOT NULL DEFAULT 0,
  last_ms int(10) unsigned NOT NULL DEFAULT 0,
  last_cause varchar(20) NOT NULL DEFAULT '',
  last_error varchar(255) NOT NULL DEFAULT '',
  dns_ok tinyint(1) unsigned NOT NULL DEFAULT 1,
  ssl_expires_at datetime NULL DEFAULT NULL,
  ssl_issuer varchar(190) NOT NULL DEFAULT '',
  ssl_error varchar(190) NOT NULL DEFAULT '',
  ssl_checked_at datetime NULL DEFAULT NULL,
  ssl_alerted smallint(5) unsigned NOT NULL DEFAULT 0,
  meta longtext NULL,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY source_url (source,url_hash),
  KEY hub_site_id (hub_site_id),
  KEY robot_id (robot_id),
  KEY due (enabled,next_check_at),
  KEY status (status)
) {charset};",
			'CREATE TABLE {prefix}uptime_checks (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  monitor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  checked_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  ok tinyint(1) unsigned NOT NULL DEFAULT 0,
  code smallint(5) unsigned NOT NULL DEFAULT 0,
  ms int(10) unsigned NOT NULL DEFAULT 0,
  cause varchar(20) NOT NULL DEFAULT \'\',
  PRIMARY KEY  (id),
  KEY monitor_time (monitor_id,checked_at),
  KEY checked_at (checked_at)
) {charset};',
			'CREATE TABLE {prefix}uptime_hourly (
  monitor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  hour datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  checks int(10) unsigned NOT NULL DEFAULT 0,
  up int(10) unsigned NOT NULL DEFAULT 0,
  ms_sum bigint(20) unsigned NOT NULL DEFAULT 0,
  ms_count int(10) unsigned NOT NULL DEFAULT 0,
  ms_max int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (monitor_id,hour),
  KEY hour (hour)
) {charset};',
			"CREATE TABLE {prefix}uptime_incidents (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  monitor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  started_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  ended_at datetime NULL DEFAULT NULL,
  duration_s int(10) unsigned NOT NULL DEFAULT 0,
  cause varchar(20) NOT NULL DEFAULT '',
  detail varchar(255) NOT NULL DEFAULT '',
  code smallint(5) unsigned NOT NULL DEFAULT 0,
  source varchar(10) NOT NULL DEFAULT 'helix',
  ext_id varchar(40) NOT NULL DEFAULT '',
  alert_state varchar(12) NOT NULL DEFAULT 'none',
  recovery_state varchar(12) NOT NULL DEFAULT 'none',
  PRIMARY KEY  (id),
  KEY monitor_started (monitor_id,started_at),
  KEY ended_at (ended_at),
  KEY ext_id (ext_id),
  KEY alerts (alert_state,recovery_state)
) {charset};",
		);
	}

	/**
	 * Hooks: REST, cron, scan module integrations, the opt-in status summary.
	 * Public pages only get the [helix_status] shortcode/block, which renders nothing unless enabled.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'cron_schedules', array( $this, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		add_action( self::TICK_HOOK, array( $this, 'on_tick' ) );
		add_action( self::HEARTBEAT_HOOK, array( $this, 'on_heartbeat' ) );
		add_action( self::PRUNE_HOOK, array( Repo::class, 'prune' ) );
		add_action( 'admin_init', array( $this, 'maybe_sync_schedule' ) );
		add_action(
			'helix_feature_settings_updated',
			function ( $id ) {
				if ( 'uptime' === $id ) {
					$this->sync_schedule();
					StatusBlock::flush();
				}
			}
		);
		add_filter( 'helix_pillar_metrics', array( Integrations::class, 'pillar_metrics' ) );
		add_filter( 'helix_report_sections', array( Integrations::class, 'report_sections' ), 10, 2 );
		add_filter( 'helix_hub_child_summary', array( Heartbeat::class, 'hub_summary' ) );
		StatusBlock::register( $this );
	}

	/**
	 * Cron intervals.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public function schedules( $schedules ) {
		$schedules['helix_minute']   = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (Helix uptime)', 'helix' ),
		);
		$schedules['helix_5minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (Helix heartbeat)', 'helix' ),
		);
		return $schedules;
	}

	/**
	 * Whether the minute tick is needed.
	 *
	 * @return bool
	 */
	public function needs_tick() {
		$s = $this->settings();
		if ( ! empty( $s['hub_monitoring'] ) || ! empty( $s['robot_enabled'] ) ) {
			return true;
		}
		return Repo::ready() && (bool) Repo::monitors(
			array(
				'source'  => 'url',
				'enabled' => true,
			)
		);
	}

	/**
	 * admin_init: re-check the schedule at most every 5 minutes (settings and monitor changes
	 * call sync_schedule() directly).
	 *
	 * @return void
	 */
	public function maybe_sync_schedule() {
		if ( get_transient( 'helix_uptime_sched_ok' ) ) {
			return;
		}
		set_transient( 'helix_uptime_sched_ok', 1, 5 * MINUTE_IN_SECONDS );
		$this->sync_schedule();
	}

	/**
	 * Keep cron events in line with the settings.
	 *
	 * @return void
	 */
	public function sync_schedule() {
		$s    = $this->settings();
		$tick = wp_next_scheduled( self::TICK_HOOK );
		$want = $this->needs_tick();
		if ( $want && ! $tick ) {
			wp_schedule_event( time() + 30, 'helix_minute', self::TICK_HOOK );
		} elseif ( ! $want && $tick ) {
			wp_clear_scheduled_hook( self::TICK_HOOK );
		}
		$beat = wp_next_scheduled( self::HEARTBEAT_HOOK );
		if ( ! empty( $s['heartbeat'] ) && ! $beat ) {
			wp_schedule_event( time() + 60, 'helix_5minutes', self::HEARTBEAT_HOOK );
		} elseif ( empty( $s['heartbeat'] ) && $beat ) {
			wp_clear_scheduled_hook( self::HEARTBEAT_HOOK );
		}
		if ( ! wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK );
		}
	}

	/**
	 * Tick.
	 *
	 * @return void
	 */
	public function on_tick() {
		if ( ! $this->needs_tick() ) {
			wp_clear_scheduled_hook( self::TICK_HOOK );
			return;
		}
		Engine::tick( $this );
	}

	/**
	 * Heartbeat.
	 *
	 * @return void
	 */
	public function on_heartbeat() {
		if ( ! $this->setting( 'heartbeat', true ) ) {
			wp_clear_scheduled_hook( self::HEARTBEAT_HOOK );
			return;
		}
		Heartbeat::beat();
	}

	/**
	 * Modules.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new Module( $this ) );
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
